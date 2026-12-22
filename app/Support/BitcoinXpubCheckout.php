<?php

namespace App\Support;

use App\Models\PaymentMethod;
use App\Services\CryptoAddressAllocationService;
use App\Services\CryptoPaymentConfigurationService;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/** A super administrator may authorize one public branch per merchant for receipts only. */
final class BitcoinXpubCheckout
{
    /** Authorization and preflight derive the two recovery addresses here. Allocation rechecks them on its frozen snapshot. */
    public static function scope(int $merchantId, int $methodId): ?string
    {
        $method = CryptoNetworkPolicy::currentMethods($merchantId, [$methodId])->get($methodId);
        if (! $method || ! self::eligibleSource($method)) {
            return null;
        }

        try {
            $data = app(CryptoPaymentConfigurationService::class)->validate($method->only(['payment_type', 'config_map_id', 'config']), $method);
            app(CryptoAddressAllocationService::class)->assertRecoveryAddresses('bitcoin-mainnet', $data['config']);
        } catch (DomainException|InvalidArgumentException|ValidationException) {
            return null;
        }

        return self::reference($merchantId, $method);
    }

    public static function configuredScope(int $merchantId, PaymentMethod $method): ?string
    {
        $granted = self::grantsForMerchant($merchantId, [$method->id])[$method->id] ?? null;

        return self::matchesScope($merchantId, $method, $granted) ? $granted : null;
    }

    /**
     * @param  list<int>  $methodIds
     * @return array<int,string>
     */
    public static function grantsForMerchant(int $merchantId, array $methodIds): array
    {
        if ($methodIds === []) {
            return [];
        }

        return DB::table('crypto_btc_xpub_authorizations')->useWritePdo()
            ->where('merchant_id', $merchantId)->whereIn('payment_method_id', $methodIds)->whereNull('revoked_at')
            ->orderBy('payment_method_id')->when(DB::transactionLevel() > 0, fn ($query) => $query->sharedLock())
            ->pluck('scope', 'payment_method_id')->all();
    }

    public static function matchesScope(int $merchantId, PaymentMethod $method, ?string $scope): bool
    {
        return $scope !== null && self::reference($merchantId, $method) === $scope;
    }

    /** @return list<int> */
    public static function authorizedMerchantIds(int $methodId): array
    {
        return DB::table('crypto_btc_xpub_authorizations')->useWritePdo()->where('payment_method_id', $methodId)
            ->whereNull('revoked_at')->pluck('merchant_id')->all();
    }

    /** No desktop binding (including a damaged or obsolete one) can fall back to this path. */
    public static function eligibleSource(PaymentMethod $method): bool
    {
        $config = $method->config;
        if (! $method->is_active || $method->payment_type !== 'crypto'
            || ($config['network'] ?? null) !== 'bitcoin-mainnet' || ($config['asset'] ?? null) !== 'BTC'
            || ! is_string($config['extended_public_key'] ?? null) || ! str_starts_with($config['extended_public_key'], 'xpub')
            || ! $method->configMap?->is_active || $method->configMap->payment_type !== 'crypto') {
            return false;
        }
        try {
            $fingerprint = CryptoPublicKey::fingerprint('bitcoin', $config['extended_public_key']);
        } catch (InvalidArgumentException) {
            return false;
        }

        return CryptoNetworkPolicy::exclusiveBitcoinXpub($method->id, $fingerprint);
    }

    private static function reference(int $merchantId, PaymentMethod $method): ?string
    {
        $origin = CryptoMainnetRollout::origin();
        $config = $method->config;
        if ($origin === null || ($config['network'] ?? null) !== 'bitcoin-mainnet' || ($config['asset'] ?? null) !== 'BTC') {
            return null;
        }
        ksort($config);
        $owner = $method->isSystemLevel() ? 'user:'.$method->owner_id : 'merchant:'.$method->merchant_id;
        $digest = hash('sha256', json_encode(['btc-xpub-checkout-v1', $origin, $merchantId, $method->id,
            $owner, $method->config_map_id, $config], JSON_THROW_ON_ERROR));

        return $merchantId.'.'.$method->id.'.'.$digest;
    }
}
