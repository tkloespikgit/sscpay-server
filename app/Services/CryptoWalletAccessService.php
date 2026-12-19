<?php

namespace App\Services;

use App\Exceptions\BalanceOperationException;
use App\Filament\Support\FinanceSecurity;
use App\Models\Merchant;
use App\Models\PaymentMethod;
use App\Models\Scopes\MerchantScope;
use App\Models\User;
use App\Support\CryptoMainnetRollout;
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
            $origin = $this->origin();
            $secret = bin2hex(random_bytes(32));
            $identity = ['actor_id' => $actor->id, 'merchant_id' => $merchantId, 'payment_method_id' => $method->id];
            DB::table('crypto_wallet_devices')->where($identity)->whereNull('revoked_at')->whereNull('paired_at')
                ->update(['revoked_at' => now(), 'code_hash' => null]);
            $id = DB::table('crypto_wallet_devices')->insertGetId($identity + [
                'binding_id' => $scope['id'], 'assignment_id' => $scope['assignment_id'],
                'binding_hash' => $this->scopeHash($scope['binding']), 'code_hash' => hash('sha256', $secret),
                'created_at' => now(), 'expires_at' => now()->addMinutes(5),
            ]);
            $this->audit('issue', $actor->id, $method->id, $merchantId, $id);

            return json_encode(['origin' => $origin, 'code' => $secret, 'binding' => $scope['binding']], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        });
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
            ->whereNull('revoked_at')->where('expires_at', '>', now())->distinct()->pluck('merchant_id')
            ->mapWithKeys(fn (int $id) => [$id => __('wallet_access_ui.merchant').' #'.$id])->all();
    }

    public function revoke(User $actor, PaymentMethod $method, #[SensitiveParameter] string $code, ?int $merchantId = null): int
    {
        return DB::transaction(function () use ($actor, $method, $code, $merchantId): int {
            $actor = User::query()->lockForUpdate()->find($actor->id);
            $method = PaymentMethod::query()->withoutGlobalScope(MerchantScope::class)->withTrashed()->lockForUpdate()->find($method->id);
            if (! $actor || ! $method || ! $this->canRevoke($actor, $method)) {
                throw new AuthorizationException;
            }
            if ($merchantId !== null && ! isset($this->revocationTargets($actor, $method)[$merchantId])) {
                throw ValidationException::withMessages(['merchant_id' => __('wallet_access.invalid')]);
            }
            $this->verify($actor, $code);
            $count = DB::table('crypto_wallet_devices')->where('payment_method_id', $method->id)
                ->when($merchantId !== null, fn ($query) => $query->where('merchant_id', $merchantId))
                ->whereNull('revoked_at')->where('expires_at', '>', now())
                ->update(['revoked_at' => now(), 'code_hash' => null, 'token_hash' => null]);
            $this->audit('revoke', $actor->id, $method->id, $merchantId, count: $count);

            return $count;
        });
    }

    public function revokeActor(int $actorId): void
    {
        $this->invalidateDevices(DB::table('crypto_wallet_devices')->where('actor_id', $actorId));
    }

    /** 离线设备可能错过停用或软删除，恢复时旧凭证必须仍然无效。 */
    public function revokeFor(Merchant|PaymentMethod $scope): void
    {
        if (! DB::getSchemaBuilder()->hasTable('crypto_wallet_devices')) {
            return;
        }

        $column = $scope instanceof Merchant ? 'merchant_id' : 'payment_method_id';
        $this->invalidateDevices(DB::table('crypto_wallet_devices')->where($column, $scope->getKey())
            ->where('expires_at', '>', now()));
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
     * @return array{id:int,assignment_id:?int,binding:array<string,mixed>,config:array<string,string>,template_tag:string,can_sweep_check:bool}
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
        $owner = $method->isSystemLevel() ? 'user:'.$actorId : 'merchant:'.$merchantId;
        $row = DB::table('crypto_wallet_bindings')->where('payment_method_id', $methodId)
            ->where('ownership_scope', $owner)->lockForUpdate()->first();
        $config = $method->config ?? [];
        ksort($config);
        if (! $row || $row->binding_version !== 1 || $row->config_map_id !== $method->config_map_id
            || $row->config_hash !== hash('sha256', json_encode($config, JSON_THROW_ON_ERROR))
            || $row->source_fingerprint !== CryptoPublicKey::fingerprint(explode('-', $config['network'])[0], $config['extended_public_key'])) {
            throw new AuthorizationException;
        }
        if ($code !== null) {
            $this->verify($actor, $code);
        }
        $binding = [
            'ref' => hash_hmac('sha256', "binding:$row->id:$merchantId:$row->binding_version", config('app.key')),
            'version' => $row->binding_version, 'owner' => $owner, 'merchant_id' => (string) $merchantId, 'method_id' => (string) $methodId,
            'environment' => $row->environment, 'network' => $config['network'], 'asset' => $config['asset'],
            'source_fingerprint' => $row->source_fingerprint, 'path' => $row->path, 'script' => $row->script,
            'contract_address' => $config['contract_address'] ?? null,
        ];

        $sweepPermission = match ($binding['network']) {
            'ethereum-mainnet', 'ethereum-sepolia' => Permissions::CRYPTO_WALLET_EVM_SWEEP_CHECK,
            'tron-mainnet', 'tron-shasta' => Permissions::CRYPTO_WALLET_TRON_SWEEP_CHECK,
            'bitcoin-mainnet', 'bitcoin-testnet', 'litecoin-mainnet', 'litecoin-testnet' => Permissions::CRYPTO_WALLET_SWEEP_CHECK,
            default => throw new AuthorizationException,
        };
        if ($binding['environment'] !== (str_ends_with($binding['network'], '-mainnet') ? 'mainnet' : 'testnet')) {
            throw new AuthorizationException;
        }

        // 解除分配后的历史配对只用于对账，不能为手动或自动签名提供归集凭证。
        $maySweep = ! $method->isSystemLevel() || $assignment !== null;

        return ['id' => $row->id, 'assignment_id' => $assignment, 'binding' => $binding, 'config' => $config,
            'template_tag' => $row->template_tag, 'can_sweep_check' => $maySweep && $actor->can($sweepPermission)];
    }

    public function origin(): string
    {
        $origin = CryptoMainnetRollout::origin();
        if ($origin === null) {
            throw ValidationException::withMessages(['merchant_id' => __('wallet_access.origin')]);
        }

        return $origin;
    }

    /** @param array<string,mixed> $binding */
    public function scopeHash(array $binding): string
    {
        return hash('sha256', $this->origin()."\n".json_encode($binding, JSON_THROW_ON_ERROR));
    }

    public function audit(string $operation, int $actorId, int $methodId, ?int $merchantId = null, ?int $deviceId = null, int $count = 0, ?string $nonceHash = null): void
    {
        DB::table('crypto_wallet_access_logs')->insert([
            'actor_id' => $actorId, 'payment_method_id' => $methodId, 'merchant_id' => $merchantId,
            'device_id' => $deviceId, 'nonce_hash' => $nonceHash, 'operation' => $operation, 'item_count' => $count, 'created_at' => now(),
        ]);
    }
}
