<?php

namespace App\Services;

use App\Exceptions\BalanceOperationException;
use App\Filament\Support\FinanceSecurity;
use App\Models\Merchant;
use App\Models\PaymentMethod;
use App\Models\Scopes\MerchantScope;
use App\Models\User;
use App\Support\CryptoMainnetRollout;
use App\Support\CryptoNetworkPolicy;
use App\Support\CryptoPublicKey;
use App\Support\Permissions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

final readonly class CryptoWalletAccessService
{
    public function __construct(private CryptoWalletSyncService $sync) {}

    public function canAccess(User $actor, PaymentMethod $method, string $permission): bool
    {
        return $actor->status && $actor->can(Permissions::PAYMENT_METHODS_MANAGE)
            && in_array($permission, [Permissions::CRYPTO_WALLET_PAIR, Permissions::CRYPTO_WALLET_EXPORT], true)
            && $actor->can($permission) && ! $method->trashed() && $this->owns($actor, $method)
            && $method->hasWalletBinding(usePreloaded: true);
    }

    private function owns(User $actor, PaymentMethod $method): bool
    {
        return $method->isSystemLevel()
            ? $actor->isPlatformStaff() && $actor->id === $method->owner_id
            : ! $actor->isPlatformStaff() && $actor->merchant_id === $method->merchant_id;
    }

    public function canRevoke(User $actor, PaymentMethod $method): bool
    {
        return $actor->status && $actor->can(Permissions::PAYMENT_METHODS_MANAGE)
            && ($actor->is_super_admin || $this->owns($actor, $method)) && $method->hasWalletBinding(usePreloaded: true);
    }

    public function canAuthorizeChannel(User $actor, PaymentMethod $method): bool
    {
        return $method->is_active && $this->mainnetMethod($method)
            && $this->canAccess($actor, $method, Permissions::CRYPTO_WALLET_PAIR)
            && $actor->can($this->sweepPermission($method->config['network']));
    }

    public function canStopChannel(User $actor, PaymentMethod $method): bool
    {
        return ($method->isSystemLevel() || $this->owns($actor, $method))
            && $this->mainnetMethod($method) && $this->canRevoke($actor, $method);
    }

    /** Only a redeemed, explicitly authorized mainnet grant can remain active without a deadline. */
    public static function activeDevices(): Builder
    {
        return DB::table('crypto_wallet_devices')->whereNull('revoked_at')
            ->where(fn (Builder $query) => $query->where('expires_at', '>', now())
                ->orWhere(fn (Builder $paired) => $paired->whereNull('expires_at')
                    ->whereIn('sweep_mode', ['manual', 'automatic'])->whereNotNull('paired_at')));
    }

    public function canResumeChannel(User $actor, PaymentMethod $method): bool
    {
        if (! $this->canAuthorizeChannel($actor, $method)) {
            return false;
        }
        if (array_key_exists('wallet_channel_actor_id', $method->getAttributes())) {
            return $method->wallet_sweep_paused_at !== null
                && $method->wallet_channel_actor_id === $actor->id
                && in_array($method->wallet_channel_pairing, ['manual', 'automatic'], true);
        }

        return self::activeDevices()->where('actor_id', $actor->id)->where('payment_method_id', $method->id)
            ->where('merchant_id', $method->merchant_id)->whereNotNull('paired_at')->whereNull('expires_at')
            ->whereIn('binding_id', DB::table('crypto_wallet_bindings')->select('id')
                ->where('payment_method_id', $method->id)->where('ownership_scope', $this->owner($actor, $method))
                ->whereNotNull('sweep_paused_at'))->exists();
    }

    public function canViewDevices(User $actor, PaymentMethod $method): bool
    {
        return $this->canStopChannel($actor, $method) && $this->owns($actor, $method);
    }

    /** @return list<array<string,mixed>> */
    public function channelDevices(User $actor, PaymentMethod $method): array
    {
        if (! $this->canViewDevices($actor, $method)) {
            throw new AuthorizationException;
        }

        $now = now()->toDateTimeString();
        $query = DB::table('crypto_wallet_devices as d')
            ->join('crypto_wallet_bindings as b', 'b.id', '=', 'd.binding_id')
            ->where('b.payment_method_id', $method->id)->where('d.payment_method_id', $method->id)
            ->where('b.ownership_scope', $this->owner($actor, $method))
            ->when($method->isSystemLevel(), fn (Builder $q) => $q->where('d.actor_id', $actor->id),
                fn (Builder $q) => $q->where('d.merchant_id', $method->merchant_id))
            ->where('b.environment', 'mainnet')
            ->select(['d.id', 'd.device_name', 'd.merchant_id', 'd.sweep_mode', 'd.public_key', 'd.paired_at', 'd.expires_at', 'd.revoked_at', 'b.sweep_paused_at'])
            ->selectSub(DB::table('crypto_wallet_access_logs as l')->select('l.created_at')
                ->whereColumn('l.device_id', 'd.id')->whereNotNull('l.nonce_hash')
                ->orderByDesc('l.id')->limit(1), 'last_seen_at')->orderByDesc('d.id');
        $active = (clone $query)->whereIn('d.id', self::activeDevices()->where('payment_method_id', $method->id)->select('id'))->get();
        $history = $query->whereNotNull('d.sweep_mode')
            ->where(fn (Builder $q) => $q->whereNotNull('d.revoked_at')->orWhere('d.expires_at', '<=', $now))
            ->limit(10)->get();

        return $active->concat($history)->map(function (object $device) use ($now): array {
            $key = base64_decode($device->public_key ?? '', true);

            return [
                'id' => $device->id, 'device_name' => $device->device_name, 'merchant_id' => $device->merchant_id, 'mode' => $device->sweep_mode,
                'fingerprint' => $key ? hash('sha256', $key) : null,
                'paired_at' => $device->paired_at, 'expires_at' => $device->expires_at, 'last_seen_at' => $device->last_seen_at,
                'status' => match (true) {
                    $device->revoked_at !== null => 'revoked',
                    $device->expires_at !== null && $device->expires_at <= $now => 'expired',
                    $device->paired_at === null => 'pending',
                    $device->sweep_mode !== null && $device->sweep_paused_at !== null => 'paused',
                    default => 'paired',
                },
            ];
        })->all();
    }

    private function mainnetMethod(PaymentMethod $method): bool
    {
        $config = $method->config;

        return $method->payment_type === 'crypto' && is_string($config['network'] ?? null) && is_string($config['asset'] ?? null)
            && isset(CryptoNetworkPolicy::MAINNET_ASSETS[$config['network'].':'.$config['asset']]);
    }

    private function owner(User $actor, PaymentMethod $method): string
    {
        return $method->isSystemLevel() ? 'user:'.$actor->id : 'merchant:'.$method->merchant_id;
    }

    /** @return array<int,string> */
    public function merchants(User $actor, PaymentMethod $method): array
    {
        if (! $this->canAccess($actor, $method, Permissions::CRYPTO_WALLET_PAIR)
            && ! $this->canAccess($actor, $method, Permissions::CRYPTO_WALLET_EXPORT)) {
            throw new AuthorizationException;
        }
        if (! $method->isSystemLevel()) {
            return Merchant::query()->whereKey($actor->merchant_id)->where('status', true)->pluck('name', 'id')->all();
        }

        $assigned = DB::table('merchant_payment_methods')->where('payment_method_id', $method->id)->select('merchant_id');
        $history = DB::table('crypto_addresses')->where('payment_method_id', $method->id)->select('merchant_id');
        $options = [];
        foreach (Merchant::query()->where('status', true)->whereIn('id', $assigned->union($history))->get() as $merchant) {
            $options[$merchant->id] = $method->canAssignToMerchant($merchant)
                ? $merchant->name.' (#'.$merchant->id.')'
                : __('wallet_access.historical', ['id' => $merchant->id]);
        }

        return $options;
    }

    public function pair(User $actor, PaymentMethod $method, int $merchantId, #[SensitiveParameter] string $code): string
    {
        return DB::transaction(function () use ($actor, $method, $merchantId, $code): string {
            $scope = $this->scope($actor->id, $method->id, $merchantId, Permissions::CRYPTO_WALLET_PAIR, $code);

            return $this->issue($scope, $actor->id, $method->id, $merchantId);
        });
    }

    public function pairChannel(
        User $actor, PaymentMethod $method, #[SensitiveParameter] string $code,
        bool $confirmed, bool $allowAutomatic = false, bool $replaceDevice = false,
        ?string $deviceName = null,
    ): string {
        if (! $confirmed) {
            throw ValidationException::withMessages($method->isSystemLevel()
                ? ['include_future_merchants' => __('wallet_access_ui.channel_confirm')]
                : ['confirm_merchant' => __('wallet_access_ui.merchant_confirm')]);
        }

        if ($deviceName !== null && ! preg_match('/\A[^\p{Cc}\p{Cf}\p{Zl}\p{Zp}]{0,64}\z/u', $deviceName)) {
            throw ValidationException::withMessages(['device_name' => __('wallet_access.device_name_invalid')]);
        }
        $deviceName = filled($deviceName) ? trim($deviceName) : null;

        return DB::transaction(function () use ($actor, $method, $code, $allowAutomatic, $replaceDevice, $deviceName): string {
            $scope = $this->resolveChannel($actor->id, $method->id, $code);
            $merchantId = $scope['binding']['merchant_id'] === 'channel' ? null : (int) $scope['binding']['merchant_id'];

            if ($scope['paused'] && ! $replaceDevice && self::activeDevices()->where('binding_id', $scope['id'])
                ->whereNotNull('sweep_mode')->whereNotNull('paired_at')->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['mfa_code' => __('wallet_access.resume_invalid')]);
            }
            if ($replaceDevice || ! $allowAutomatic) {
                // Replacement invalidates every device on the channel before the new code leaves the server.
                // A downgrade to manual also has to take effect before the new code is redeemed.
                $count = self::activeDevices()->where('binding_id', $scope['id'])
                    ->when(! $replaceDevice, fn (Builder $q) => $q->where('sweep_mode', 'automatic'))
                    ->update(['revoked_at' => now(), 'code_hash' => null, 'token_hash' => null]);
                if ($replaceDevice || $count > 0) {
                    $this->audit($replaceDevice ? 'replace-device' : 'disable-automatic', $actor->id, $method->id, $merchantId, count: $count);
                }
            }
            if ($scope['paused']) {
                $this->clearPause($scope['id'], $actor->id, $method->id, $merchantId);
            }

            return $this->issue($scope, $actor->id, $method->id, $merchantId, $allowAutomatic ? 'automatic' : 'manual', $deviceName);
        }, 3);
    }

    public function resumeChannel(User $actor, PaymentMethod $method, #[SensitiveParameter] string $code): void
    {
        DB::transaction(function () use ($actor, $method, $code): void {
            $scope = $this->resolveChannel($actor->id, $method->id, $code);
            $devices = self::activeDevices()->where('binding_id', $scope['id'])->whereNotNull('sweep_mode')
                ->whereNotNull('paired_at')->lockForUpdate()->get();
            $device = $devices->first();
            if (! $scope['paused'] || $devices->count() !== 1 || $device->actor_id !== $actor->id
                || ($device->merchant_id === null ? 'channel' : (string) $device->merchant_id) !== $scope['binding']['merchant_id']
                || $device->payment_method_id !== $method->id || $device->assignment_id !== null
                || $device->expires_at !== null || $device->code_hash !== null || ! $device->token_hash || ! $device->public_key
                || ! in_array($device->sweep_mode, ['manual', 'automatic'], true)
                || ! hash_equals($device->binding_hash, $this->deviceHash($scope['binding'], $device))) {
                throw ValidationException::withMessages(['mfa_code' => __('wallet_access.resume_invalid')]);
            }

            $this->clearPause($scope['id'], $actor->id, $method->id, $device->merchant_id, $device->id);
        }, 3);
    }

    private function clearPause(int $bindingId, int $actorId, int $methodId, ?int $merchantId, ?int $deviceId = null): void
    {
        DB::table('crypto_wallet_bindings')->where('id', $bindingId)->update(['sweep_paused_at' => null]);
        $this->audit('resume-channel', $actorId, $methodId, $merchantId, $deviceId);
    }

    /** @param array{id:int,assignment_id:?int,binding:array<string,mixed>} $scope */
    private function issue(array $scope, int $actorId, int $methodId, ?int $merchantId, ?string $mode = null, ?string $deviceName = null): string
    {
        $origin = $this->origin($mode === null ? 'merchant_id' : ($merchantId === null ? 'include_future_merchants' : 'confirm_merchant'));
        $secret = bin2hex(random_bytes(32));
        $identity = ['actor_id' => $actorId, 'merchant_id' => $merchantId, 'payment_method_id' => $methodId];
        DB::table('crypto_wallet_devices')->where($identity)->whereNull('revoked_at')->whereNull('paired_at')
            ->whereNull('sweep_mode', not: $mode !== null)
            ->update(['revoked_at' => now(), 'code_hash' => null]);
        $device = $identity + [
            'binding_id' => $scope['id'], 'assignment_id' => $scope['assignment_id'],
            'sweep_mode' => $mode, 'device_name' => $deviceName, 'code_hash' => hash('sha256', $secret),
            'created_at' => now(), 'expires_at' => now()->addMinutes(5)->toDateTimeString(),
        ];
        $device['binding_hash'] = $this->deviceHash($scope['binding'], (object) $device);
        $id = DB::table('crypto_wallet_devices')->insertGetId($device);
        $this->audit($mode !== null ? 'issue-channel' : 'issue', $actorId, $methodId, $merchantId, $id);

        return json_encode(['origin' => $origin, 'code' => $secret, 'binding' => $scope['binding']], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    public function export(User $actor, PaymentMethod $method, int $merchantId, #[SensitiveParameter] string $code): string
    {
        return DB::transaction(function () use ($actor, $method, $merchantId, $code): string {
            $scope = $this->scope($actor->id, $method->id, $merchantId, Permissions::CRYPTO_WALLET_EXPORT, $code);
            $items = $this->sync->export($scope);
            $json = json_encode(['origin' => $this->origin(), 'binding' => $scope['binding'], 'items' => $items,
                'exported_at' => now()->utc()->format('Y-m-d\TH:i:s.v\Z')], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            if (strlen($json) > 8 * 1024 * 1024) {
                throw ValidationException::withMessages(['merchant_id' => __('wallet_access.large')]);
            }
            $this->audit('export', $actor->id, $method->id, $merchantId, count: count($items));

            return $json;
        });
    }

    /** @return array<int,string> */
    public function revocationTargets(User $actor, PaymentMethod $method): array
    {
        if (! $this->canRevoke($actor, $method) || ! $this->owns($actor, $method) || ! $method->isSystemLevel()) {
            return [];
        }

        return DB::table('crypto_wallet_devices')->where('payment_method_id', $method->id)
            ->whereNotNull('merchant_id')->whereNull('revoked_at')->where('expires_at', '>', now())->distinct()->pluck('merchant_id')
            ->mapWithKeys(fn (int $id) => [$id => __('wallet_access_ui.merchant').' #'.$id])->all();
    }

    public function revoke(User $actor, PaymentMethod $method, #[SensitiveParameter] string $code, ?int $merchantId = null): int
    {
        return $this->stop($actor, $method, $code, 'revoke', $merchantId);
    }

    public function revokeChannel(User $actor, PaymentMethod $method, #[SensitiveParameter] string $code): int
    {
        return $this->stop($actor, $method, $code, 'revoke-channel');
    }

    public function pauseChannel(User $actor, PaymentMethod $method, #[SensitiveParameter] string $code): int
    {
        return $this->stop($actor, $method, $code, 'pause-channel');
    }

    private function stop(User $actor, PaymentMethod $method, #[SensitiveParameter] string $code, string $operation, ?int $merchantId = null): int
    {
        return DB::transaction(function () use ($actor, $method, $code, $merchantId, $operation): int {
            $actor = User::query()->lockForUpdate()->find($actor->id);
            $method = PaymentMethod::query()->withoutGlobalScope(MerchantScope::class)->withTrashed()->lockForUpdate()->find($method->id);
            $channelOnly = $operation !== 'revoke';
            if (! $actor || ! $method || ! ($channelOnly ? $this->canStopChannel($actor, $method) : $this->canRevoke($actor, $method))) {
                throw new AuthorizationException;
            }
            $binding = DB::table('crypto_wallet_bindings')->where('payment_method_id', $method->id)->lockForUpdate()->first();
            if (! $binding || ($channelOnly && $binding->environment !== 'mainnet')) {
                throw new AuthorizationException;
            }
            if ($merchantId !== null && ! isset($this->revocationTargets($actor, $method)[$merchantId])) {
                throw ValidationException::withMessages(['merchant_id' => __('wallet_access.invalid')]);
            }
            $this->verify($actor, $code);
            if ($operation === 'pause-channel') {
                DB::table('crypto_wallet_bindings')->where('id', $binding->id)->update(['sweep_paused_at' => now()]);
            }
            $count = self::activeDevices()->where('payment_method_id', $method->id)
                ->when($channelOnly, fn (Builder $query) => $query->whereNotNull('sweep_mode')->where('merchant_id', $method->merchant_id))
                ->when($operation === 'pause-channel', fn (Builder $query) => $query->whereNull('paired_at'))
                ->when($merchantId !== null, fn ($query) => $query->where('merchant_id', $merchantId))
                ->update(['revoked_at' => now(), 'code_hash' => null, 'token_hash' => null]);
            $this->audit($operation, $actor->id, $method->id, $merchantId ?? $method->merchant_id, count: $count);

            return $count;
        });
    }

    public function revokeActor(int $actorId): void
    {
        $this->invalidateDevices(DB::table('crypto_wallet_devices')->where('actor_id', $actorId));
    }

    /**
     * Re-granting a network permission must never reactivate an old device. The caller locks the account.
     *
     * @param  list<string>|null  $permissions  Fresh effective permissions when synchronizing role pivots.
     */
    public function revokeUnauthorizedChannels(User $actor, ?array $permissions = null): void
    {
        $devices = self::activeDevices()->where('actor_id', $actor->id)->whereNotNull('sweep_mode');
        $methods = PaymentMethod::query()->withoutGlobalScope(MerchantScope::class)->withTrashed()
            ->whereIn('id', (clone $devices)->select('payment_method_id'))->orderBy('id')->lockForUpdate()->get();
        $disallowed = $methods->reject(function (PaymentMethod $method) use ($actor, $permissions): bool {
            if (! $this->owns($actor, $method) || ! $this->mainnetMethod($method)) {
                return false;
            }
            $required = $this->sweepPermission($method->config['network']);

            return $permissions === null ? $actor->can($required) : in_array($required, $permissions, true);
        });
        if ($disallowed->isNotEmpty()) {
            $this->invalidateDevices($devices->whereIn('payment_method_id', $disallowed->modelKeys()));
        }
    }

    /** 离线设备可能错过停用或软删除，恢复时旧凭证必须仍然无效。 */
    public function revokeFor(Merchant|PaymentMethod $scope): void
    {
        if (! DB::getSchemaBuilder()->hasTable('crypto_wallet_devices')) {
            return;
        }

        $column = $scope instanceof Merchant ? 'merchant_id' : 'payment_method_id';
        $this->invalidateDevices(self::activeDevices()->where($column, $scope->getKey()));
    }

    private function invalidateDevices(Builder $devices): void
    {
        DB::transaction(function () use ($devices): void {
            foreach ($devices->whereNull('revoked_at')->orderBy('id')->lockForUpdate()->get() as $device) {
                $this->revokeDevice($device);
            }
        });
    }

    public function revokeDevice(object $device): void
    {
        DB::table('crypto_wallet_devices')->where('id', $device->id)
            ->update(['revoked_at' => now(), 'code_hash' => null, 'token_hash' => null]);
        $this->audit('invalidated', $device->actor_id, $device->payment_method_id, $device->merchant_id, $device->id);
    }

    private function verify(User $actor, #[SensitiveParameter] string $code): void
    {
        try {
            FinanceSecurity::assertVerified($actor, $code);
        } catch (BalanceOperationException $exception) {
            throw ValidationException::withMessages(['mfa_code' => $exception->getMessage()]);
        }
    }

    /** Caller must hold a transaction. Only the authenticated device or a step-up verified operator uses this scope.
     * @return array{id:int,assignment_id:?int,binding:array<string,mixed>,config:array<string,string>,template_tag:string,paused:bool,can_sweep_check:bool}
     */
    public function scope(int $actorId, int $methodId, int $merchantId, string $permission, #[SensitiveParameter] ?string $code = null): array
    {
        $actor = User::query()->lockForUpdate()->find($actorId);
        $merchant = Merchant::query()->whereKey($merchantId)->where('status', true)->sharedLock()->first();
        $method = PaymentMethod::query()->withoutGlobalScope(MerchantScope::class)->lockForUpdate()->find($methodId);
        if (! $actor || ! $method || ! $this->canAccess($actor, $method, $permission)) {
            throw new AuthorizationException;
        }
        $assignment = null;
        if ($method->isSystemLevel()) {
            $assignment = DB::table('merchant_payment_methods')->where('merchant_id', $merchantId)
                ->where('payment_method_id', $methodId)->sharedLock()->value('id');
            $eligible = $assignment !== null
                ? $merchant && $method->canAssignToMerchant($merchant)
                : DB::table('crypto_addresses')->where('merchant_id', $merchantId)->where('payment_method_id', $methodId)->exists();
        } else {
            $eligible = $method->merchant_id === $merchantId;
        }
        if (! $merchant || ! $eligible) {
            throw ValidationException::withMessages(['merchant_id' => __('wallet_access.invalid')]);
        }

        return $this->bindingScope($actor, $method, $merchantId, $assignment, $code);
    }

    /** Caller holds a transaction and will validate the device against the returned scope.
     * @return array{id:int,assignment_id:null,binding:array<string,mixed>,config:array<string,string>,template_tag:string,paused:bool,can_sweep_check:bool}
     */
    public function channelScope(int $actorId, int $methodId): array
    {
        return $this->resolveChannel($actorId, $methodId, null);
    }

    /** @return array{id:int,assignment_id:null,binding:array<string,mixed>,config:array<string,string>,template_tag:string,paused:bool,can_sweep_check:bool} */
    private function resolveChannel(int $actorId, int $methodId, #[SensitiveParameter] ?string $code): array
    {
        $actor = User::query()->lockForUpdate()->find($actorId);
        if (! $actor || (! $actor->isPlatformStaff() && ! Merchant::query()
            ->whereKey($actor->merchant_id)->where('status', true)->sharedLock()->first(['id']))) {
            throw new AuthorizationException;
        }
        $method = PaymentMethod::query()->withoutGlobalScope(MerchantScope::class)->lockForUpdate()->find($methodId);
        if (! $method || ! $this->canAuthorizeChannel($actor, $method)) {
            throw new AuthorizationException;
        }

        return $this->bindingScope($actor, $method, $method->merchant_id, null, $code, sweepGrant: true);
    }

    /** @return array{id:int,assignment_id:?int,binding:array<string,mixed>,config:array<string,string>,template_tag:string,paused:bool,can_sweep_check:bool} */
    private function bindingScope(User $actor, PaymentMethod $method, ?int $merchantId, ?int $assignment, #[SensitiveParameter] ?string $code, bool $sweepGrant = false): array
    {
        $owner = $this->owner($actor, $method);
        $row = DB::table('crypto_wallet_bindings')->where('payment_method_id', $method->id)
            ->where('ownership_scope', $owner)->lockForUpdate()->first();
        $config = $method->config ?? [];
        ksort($config);
        if (! $row || $row->binding_version !== 1 || $row->config_map_id !== $method->config_map_id
            || $row->config_hash !== hash('sha256', json_encode($config, JSON_THROW_ON_ERROR))
            || $row->source_fingerprint !== CryptoPublicKey::fingerprint(explode('-', $config['network'])[0], $config['extended_public_key'])) {
            throw new AuthorizationException;
        }
        if ($row->environment !== (str_ends_with($config['network'], '-mainnet') ? 'mainnet' : 'testnet')) {
            throw new AuthorizationException;
        }
        $scopeId = $merchantId === null ? 'channel' : (string) $merchantId;
        $binding = [
            'ref' => hash_hmac('sha256', "binding:$row->id:$scopeId:$row->binding_version", config('app.key')),
            'version' => $row->binding_version, 'owner' => $owner, 'merchant_id' => $scopeId, 'method_id' => (string) $method->id,
            'environment' => $row->environment, 'network' => $config['network'], 'asset' => $config['asset'],
            'source_fingerprint' => $row->source_fingerprint, 'path' => $row->path, 'script' => $row->script,
            'contract_address' => $config['contract_address'] ?? null,
        ];

        $sweepPermission = $this->sweepPermission($binding['network']);
        if ($sweepGrant) {
            $template = $method->configMap()->where('payment_type', 'crypto')->where('is_active', true)
                ->sharedLock()->value('payment_config_tag');
            if ($template !== $row->template_tag) {
                throw new AuthorizationException;
            }
        }
        if ($code !== null) {
            $this->verify($actor, $code);
        }

        // 普通主网配对仅用于查账。测试网仍按原归属及分配核查。
        $paused = $sweepGrant && $row->sweep_paused_at !== null;
        $maySweep = $sweepGrant || ($row->environment === 'testnet' && (! $method->isSystemLevel() || $assignment !== null));

        return ['id' => $row->id, 'assignment_id' => $assignment, 'binding' => $binding, 'config' => $config,
            'template_tag' => $row->template_tag, 'paused' => $paused, 'can_sweep_check' => ! $paused && $maySweep && $actor->can($sweepPermission)];
    }

    private function sweepPermission(string $network): string
    {
        return match ($network) {
            'ethereum-mainnet', 'ethereum-sepolia' => Permissions::CRYPTO_WALLET_EVM_SWEEP_CHECK,
            'tron-mainnet', 'tron-shasta' => Permissions::CRYPTO_WALLET_TRON_SWEEP_CHECK,
            'bitcoin-mainnet', 'bitcoin-testnet', 'litecoin-mainnet', 'litecoin-testnet' => Permissions::CRYPTO_WALLET_SWEEP_CHECK,
            default => throw new AuthorizationException,
        };
    }

    public function origin(string $field = 'merchant_id'): string
    {
        $origin = CryptoMainnetRollout::walletOrigin();
        if ($origin === null) {
            throw ValidationException::withMessages([$field => __('wallet_access.origin')]);
        }

        return $origin;
    }

    /** @param array<string,mixed> $binding */
    public function deviceHash(array $binding, #[SensitiveParameter] object $device): string
    {
        $context = $this->origin()."\n".json_encode($binding, JSON_THROW_ON_ERROR);
        if ($binding['merchant_id'] !== 'channel' && $device->sweep_mode === null) {
            return hash('sha256', $context);
        }

        if ($binding['merchant_id'] !== 'channel') {
            // A merchant wallet can have several operators with different permissions.
            $context .= "\nmerchant-operator:".$device->actor_id;
        }

        // The grant is authenticated separately from the payment database, first
        // for the one-time code and then for the exact paired device and token.
        return hash_hmac('sha256', json_encode([
            'wallet-channel-device-v2', $context, $device->sweep_mode, $device->expires_at,
            $device->code_hash ?? null, $device->token_hash ?? null, $device->public_key ?? null,
        ], JSON_THROW_ON_ERROR), config('app.key'));
    }

    public function audit(string $operation, int $actorId, int $methodId, ?int $merchantId = null, ?int $deviceId = null, int $count = 0, ?string $nonceHash = null): void
    {
        DB::table('crypto_wallet_access_logs')->insert([
            'actor_id' => $actorId, 'payment_method_id' => $methodId, 'merchant_id' => $merchantId,
            'device_id' => $deviceId, 'nonce_hash' => $nonceHash, 'operation' => $operation, 'item_count' => $count, 'created_at' => now(),
        ]);
    }
}
