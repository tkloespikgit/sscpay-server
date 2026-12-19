<?php

namespace App\Services;

use App\Support\Permissions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

final readonly class CryptoWalletDeviceService
{
    public function __construct(private CryptoWalletAccessService $access, private CryptoWalletSyncService $sync) {}

    /**
     * @param  array{method:string,origin:string,uri:string,time:string,nonce:string,signature:string,body:string,token:string,key:string}  $signed
     * @param  array<string,string|bool>  $params
     * @return array<string,mixed>
     */
    public function respond(string $operation, #[SensitiveParameter] array $signed, array $params): array
    {
        $pairing = $operation === 'pair';
        $column = $pairing ? 'code_hash' : 'token_hash';
        $digest = hash('sha256', $signed['token']);
        $device = DB::table('crypto_wallet_devices')->where($column, $digest)
            ->whereNull('revoked_at')->where('expires_at', '>', now())->first();
        abort_unless($device && $signed['origin'] === $this->access->origin(), 401);
        $this->authenticate($signed, $pairing ? $signed['key'] : $device->public_key, $pairing);

        $result = DB::transaction(function () use ($device, $operation, $signed, $column, $digest, $params): array|int {
            try {
                $scope = $this->access->scope($device->actor_id, $device->payment_method_id, $device->merchant_id, Permissions::CRYPTO_WALLET_PAIR);
            } catch (AuthorizationException|ValidationException) {
                $scope = null;
            }
            $locked = DB::table('crypto_wallet_devices')->where('id', $device->id)->where($column, $digest)
                ->whereNull('revoked_at')->where('expires_at', '>', now())->lockForUpdate()->first();
            abort_unless($locked, 401);
            if (! $scope || $scope['id'] !== $locked->binding_id || $scope['assignment_id'] !== $locked->assignment_id
                || ! hash_equals($locked->binding_hash, $this->access->scopeHash($scope['binding']))) {
                $this->access->revokeDevice($locked);

                return 403;
            }

            $nonce = hash('sha256', $locked->id.':'.$signed['nonce']);
            abort_if(DB::table('crypto_wallet_access_logs')->where('nonce_hash', $nonce)->lockForUpdate()->exists(), 401);
            $binding = $scope['binding'];
            $automatic = $operation === 'sweep-check' && ($params['automatic'] ?? false) === true;
            if ($operation === 'addresses') {
                abort_unless(hash_equals($binding['ref'], $params['binding']), 404);
            }
            try {
                if ($operation === 'sweep-check' && $binding['environment'] === 'mainnet') {
                    $this->requireExclusiveDevice($locked);
                }
                $result = match ($operation) {
                    'pair' => $this->activate($locked, $binding, $signed['key']),
                    'bindings' => ['bindings' => [$binding]],
                    'addresses' => $this->sync->page($scope, $locked->id, $params['cursor'] ?? null, (int) $params['limit']),
                    'address' => $this->sync->single($scope, $params['ref']),
                    'sweep-check' => $this->sync->single($scope, $params['ref'], $params['destination_key'], $automatic),
                };
            } catch (ValidationException $error) {
                if ($operation !== 'sweep-check') {
                    throw $error;
                }
                $this->access->audit($automatic ? 'auto-sweep-denied' : 'sweep-denied', $locked->actor_id, $locked->payment_method_id, $locked->merchant_id,
                    $locked->id, 0, $nonce);

                return 422;
            }
            $this->access->audit($automatic ? 'auto-sweep-check' : $operation, $locked->actor_id, $locked->payment_method_id, $locked->merchant_id,
                $locked->id, count($result['items'] ?? $result['bindings'] ?? []) + (int) isset($result['item']), $nonce);

            return $result;
        }, 3);
        if (is_int($result)) {
            abort($result);
        }

        return $result;
    }

    /**
     * The binding lock serializes pairing and proof issuance. A shared payment method can serve
     * multiple merchants, but its fee account must have one signing device across all operators.
     */
    private function requireExclusiveDevice(object $device): void
    {
        $siblings = DB::table('crypto_wallet_devices')->where('binding_id', $device->binding_id)
            ->where('id', '!=', $device->id)->whereNotNull('paired_at')
            ->whereNull('revoked_at')->where('expires_at', '>', now())->sharedLock()->get(['public_key']);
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
            ->update(['token_hash' => null, 'code_hash' => null, 'revoked_at' => now()]);
        $token = bin2hex(random_bytes(32));
        $expires = now()->addDays(30)->startOfSecond();
        DB::table('crypto_wallet_devices')->where('id', $device->id)->update([
            'public_key' => $key, 'code_hash' => null, 'token_hash' => hash('sha256', $token),
            'paired_at' => now(), 'expires_at' => $expires,
        ]);

        return ['token' => $token, 'expires_at' => $expires->utc()->format('Y-m-d\TH:i:s.v\Z'), 'binding' => $binding];
    }
}
