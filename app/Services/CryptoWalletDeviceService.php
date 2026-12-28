<?php

namespace App\Services;

use App\Support\CryptoMainnetRollout;
use App\Support\CryptoNetworkPolicy;
use App\Support\Permissions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

final readonly class CryptoWalletDeviceService
{
    public function __construct(
        private CryptoWalletAccessService $access,
        private CryptoWalletSyncService $sync,
        private CryptoWalletChannelService $channels,
        private CryptoWalletSweepService $reports,
    ) {}

    /**
     * @param  array{method:string,origin:string,uri:string,time:string,nonce:string,signature:string,body:string,token:string,key:string}  $signed
     * @param  array<string,string|bool|int>  $params
     * @return array<string,mixed>
     */
    public function respond(string $operation, #[SensitiveParameter] array $signed, array $params): array
    {
        $pairing = $operation === 'pair';
        $column = $pairing ? 'code_hash' : 'token_hash';
        $digest = $pairing
            ? CryptoWalletAccessService::pairingCodeHash($signed['token'], isset($params['binding']))
            : hash('sha256', $signed['token']);
        $device = CryptoWalletAccessService::activeDevices()->where($column, $digest)->first();
        abort_unless($device && ($device->paired_at === null) === $pairing
            && ($pairing || is_string($device->public_key)) && $signed['origin'] === $this->access->origin(), 401);
        $this->authenticate($signed, $pairing ? $signed['key'] : $device->public_key, $pairing);

        $result = DB::transaction(function () use ($device, $operation, $signed, $column, $digest, $params): array|int {
            $sweepGrant = $device->merchant_id === null || $device->sweep_mode !== null;
            try {
                $scope = $sweepGrant
                    ? $this->access->channelScope($device->actor_id, $device->payment_method_id)
                    : $this->access->scope($device->actor_id, $device->payment_method_id, $device->merchant_id, Permissions::CRYPTO_WALLET_PAIR);
            } catch (AuthorizationException|ValidationException) {
                $scope = null;
            }
            $locked = CryptoWalletAccessService::activeDevices()->where('id', $device->id)->where($column, $digest)
                ->lockForUpdate()->first();
            abort_unless($locked, 401);
            if (! $scope || $locked->merchant_id !== $device->merchant_id || $locked->actor_id !== $device->actor_id
                || $locked->payment_method_id !== $device->payment_method_id || $locked->public_key !== $device->public_key
                || $locked->paired_at !== $device->paired_at || $locked->sweep_mode !== $device->sweep_mode
                || ($locked->merchant_id === null ? 'channel' : (string) $locked->merchant_id) !== $scope['binding']['merchant_id']
                || ($sweepGrant && (! in_array($locked->sweep_mode, ['manual', 'automatic'], true)
                    || ($locked->expires_at === null) !== ($locked->paired_at !== null)
                    || ($operation === 'pair' && $scope['paused'])))
                || $scope['id'] !== $locked->binding_id || $scope['assignment_id'] !== $locked->assignment_id
                || ! hash_equals($locked->binding_hash, $this->access->deviceHash($scope['binding'], $locked))) {
                $this->access->revokeDevice($locked);

                return 403;
            }

            if ($operation === 'pair' && isset($params['binding'])) {
                abort_unless(hash_equals($scope['binding']['ref'], $params['binding'])
                    && ($locked->sweep_mode ?? 'readonly') === $params['mode'], 403);
            }

            $nonce = hash('sha256', $locked->id.':'.$signed['nonce']);
            abort_if(DB::table('crypto_wallet_access_logs')->where('nonce_hash', $nonce)->lockForUpdate()->exists(), 401);
            $binding = $scope['binding'];
            $automatic = $operation === 'sweep-check' && ($params['automatic'] ?? false) === true;
            if ($operation === 'addresses') {
                abort_unless(hash_equals($binding['ref'], $params['binding']), 404);
            }
            $merchantId = $locked->merchant_id;
            if ($operation === 'sweeps') {
                $merchantId = $this->reports->record($scope, $locked, $params);
                $this->access->audit('sweeps', $locked->actor_id, $locked->payment_method_id, $merchantId, $locked->id, 1, $nonce);

                return ['recorded' => true];
            }
            if ($operation === 'bindings' && ($params['automatic'] ?? false) === true) {
                $status = $this->automaticStatus($scope, $locked);
                $this->access->audit('auto-status-'.$status, $locked->actor_id, $locked->payment_method_id, $merchantId, $locked->id, 1, $nonce);

                return ['bindings' => [$binding], 'automatic' => $status];
            }
            try {
                if ($merchantId === null && $operation === 'addresses') {
                    $scope['assignments'] = $this->channels->assignments($scope, $locked->actor_id);
                } elseif ($merchantId === null && in_array($operation, ['address', 'sweep-check'], true)) {
                    $scope = $this->channels->forAddress($scope, $locked->actor_id, $params['ref']);
                    $merchantId = (int) $scope['binding']['merchant_id'];
                }
                if ($operation === 'sweep-check' && $binding['environment'] === 'mainnet') {
                    if ($automatic && $locked->sweep_mode !== 'automatic') {
                        $scope['can_sweep_check'] = false;
                    }
                    $this->requireExclusiveDevice($locked);
                }
                $result = match ($operation) {
                    // Commit the device check and nonce before hashing or sending a large archive.
                    'update-check', 'update-archive' => [],
                    'pair' => $this->activate($locked, $binding, $signed['key']),
                    'bindings' => ['bindings' => [$binding]],
                    'addresses' => $this->sync->page($scope, $locked->id, $params['cursor'] ?? null, (int) $params['limit']),
                    'address' => ['binding' => $binding] + $this->sync->single($scope, $params['ref']),
                    'sweep-check' => ['binding' => $binding] + $this->sync->single($scope, $params['ref'], $params['destination_key'], $automatic),
                };
            } catch (ValidationException $error) {
                if ($operation !== 'sweep-check') {
                    throw $error;
                }
                $this->access->audit($automatic ? 'auto-sweep-denied' : 'sweep-denied', $locked->actor_id, $locked->payment_method_id, $merchantId,
                    $locked->id, 0, $nonce);

                return 422;
            }
            $this->access->audit($automatic ? 'auto-sweep-check' : $operation, $locked->actor_id, $locked->payment_method_id, $merchantId,
                $locked->id, count($result['items'] ?? $result['bindings'] ?? []) + (int) isset($result['item']), $nonce);

            return $result;
        }, 3);
        if (is_int($result)) {
            abort($result);
        }

        return $result;
    }

    /**
     * Device readiness does not grant a transfer. Each order still needs its own sweep check.
     *
     * @param  array<string,mixed>  $scope
     * @return 'ready'|'paused'|'denied'
     */
    private function automaticStatus(array $scope, object $device): string
    {
        $binding = $scope['binding'];
        if ($device->expires_at !== null || $device->sweep_mode !== 'automatic' || $binding['environment'] !== 'mainnet') {
            return 'denied';
        }
        try {
            $this->requireExclusiveDevice($device);
        } catch (ValidationException) {
            return 'denied';
        }

        $channel = $device->merchant_id === null;
        if ($scope['paused'] || ! CryptoNetworkPolicy::allowsSweep($binding['network'], $binding['asset'], automatic: true, channel: $channel)
            || ! CryptoMainnetRollout::platformReleaseReady(merchantOwned: ! $channel)) {
            return 'paused';
        }
        $slug = CryptoNetworkPolicy::MAINNET_ASSETS[$binding['network'].':'.$binding['asset']] ?? null;

        if (! $scope['can_sweep_check'] || $slug === null) {
            return 'denied';
        }
        $ready = $channel
            ? CryptoMainnetRollout::platformChannelReady($device->payment_method_id, $slug)
            : CryptoMainnetRollout::merchantReady($device->payment_method_id, $slug, $device->merchant_id);

        return $ready ? 'ready' : 'denied';
    }

    /**
     * The binding lock serializes pairing and proof issuance. A shared payment method can serve
     * multiple merchants, but its fee account must have one signing device across all operators.
     */
    private function requireExclusiveDevice(object $device): void
    {
        $siblings = CryptoWalletAccessService::activeDevices()->where('binding_id', $device->binding_id)
            ->where('id', '!=', $device->id)->whereNotNull('paired_at')
            ->sharedLock()->get(['public_key']);
        foreach ($siblings as $sibling) {
            // Base64 is case-sensitive even on a case-insensitive MySQL collation.
            if (! is_string($sibling->public_key) || ! hash_equals($device->public_key, $sibling->public_key)) {
                throw ValidationException::withMessages(['ref' => __('wallet_access.unverified')]);
            }
        }
    }

    /** @param array<string,string> $signed */
    private function authenticate(#[SensitiveParameter] array $signed, string $publicKey, bool $pairing): void
    {
        $key = base64_decode($publicKey, true);
        $signature = base64_decode($signed['signature'], true);
        abort_unless($key !== false && strlen($key) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            && $signature !== false && strlen($signature) === SODIUM_CRYPTO_SIGN_BYTES
            && preg_match('/^\d{10}$/D', $signed['time']) && abs(now()->timestamp - (int) $signed['time']) <= 120
            && preg_match('/^[a-f0-9]{32}$/D', $signed['nonce']), 401);
        $message = implode("\n", [$signed['method'], $signed['origin'], $signed['uri'], $signed['time'], $signed['nonce'],
            hash('sha256', $signed['body']), hash('sha256', $pairing ? '' : $signed['token'])]);
        abort_unless(sodium_crypto_sign_verify_detached($signature, $message, $key), 401);
    }

    /** @param array<string,mixed> $binding
     * @return array<string,mixed>
     */
    private function activate(object $device, array $binding, string $key): array
    {
        DB::table('crypto_wallet_devices')->where('actor_id', $device->actor_id)->where('merchant_id', $device->merchant_id)
            ->where('binding_id', $device->binding_id)->where('id', '!=', $device->id)->whereNull('revoked_at')
            ->whereNull('sweep_mode', not: $device->sweep_mode !== null)
            ->update(['token_hash' => null, 'code_hash' => null, 'revoked_at' => now()]);
        $token = bin2hex(random_bytes(32));
        $expires = $device->sweep_mode !== null ? null : now()->addDays(30)->startOfSecond();
        $changes = [
            'public_key' => $key, 'code_hash' => null, 'token_hash' => hash('sha256', $token),
            'paired_at' => now(), 'expires_at' => $expires?->toDateTimeString(),
        ];
        $changes['binding_hash'] = $this->access->deviceHash($binding, (object) ($changes + (array) $device));
        DB::table('crypto_wallet_devices')->where('id', $device->id)->update($changes);

        return ['token' => $token, 'expires_at' => $expires?->utc()->format('Y-m-d\TH:i:s.v\Z'), 'binding' => $binding];
    }
}
