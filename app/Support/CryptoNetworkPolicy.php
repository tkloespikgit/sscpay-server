<?php

namespace App\Support;

use App\Models\Merchant;
use App\Models\PaymentMethod;
use App\Models\SystemConfig;
use App\Services\TatumSubscriptionClient;
use App\Services\WalletReleaseService;
use DomainException;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class CryptoNetworkPolicy
{
    public const MAINNET_ASSETS = [
        'bitcoin-mainnet:BTC' => 'btc',
        'litecoin-mainnet:LTC' => 'ltc',
        'ethereum-mainnet:ETH' => 'eth',
        'ethereum-mainnet:USDT' => 'usdt_erc20',
        'tron-mainnet:USDT' => 'usdt_trc20',
    ];

    public const GENESIS = [
        'bitcoin-mainnet' => '000000000019d6689c085ae165831e934ff763ae46a2a6c172b3f1b60a8ce26f',
        'litecoin-mainnet' => '12a765e31ffd4059bada1e25190f6e98c99d9714d334efa41a195a7e7e04bfe2',
        'tron-mainnet' => '00000000000000001ebf88508a03865c71d452e25f4d51194196a1d22b6653dc',
    ];

    public const MINIMUM = ['bitcoin-mainnet' => 6, 'litecoin-mainnet' => 12, 'ethereum-mainnet' => 12, 'tron-mainnet' => 20];

    public const USDT = [
        'ethereum-mainnet' => '0xdac17f958d2ee523a2206206994597c13d831ec7',
        'tron-mainnet' => 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t',
    ];

    public const TESTNET_ASSETS = [
        'bitcoin-testnet:BTC' => 'btc',
        'litecoin-testnet:LTC' => 'ltc',
        'ethereum-sepolia:ETH' => 'eth',
        'ethereum-sepolia:USDT' => 'usdt_erc20',
        'tron-shasta:USDT' => 'usdt_trc20',
    ];

    public const TESTNET_GENESIS = [
        'bitcoin-testnet' => '000000000933ea01ad0ee984209779baaec3ced90fa3f408719526f8d77f4943',
        'litecoin-testnet' => '4966625a4b2851d9fdee139e56211a0d88575f59ed816ff5e6a63deb4e3e29a0',
        'tron-shasta' => '0000000000000000de1aa88295e1fcf982742f773e0419c5a9c134c994a9059e',
    ];

    public static function allowsSweep(string $network, string $asset, bool $automatic, bool $channel = false): bool
    {
        $flags = self::flags('sweep');
        if (($flags['crypto.sweep_paused'] ?? null) !== 'false') {
            return false;
        }

        $pair = $network.':'.$asset;
        if (self::testnet($pair)) {
            return ! $channel;
        }
        $slug = self::MAINNET_ASSETS[$pair] ?? null;

        if ($channel) {
            return $slug !== null && WalletReleaseService::activeChannel() === 'main'
                && self::switchesEnabled('sweep', $slug, $flags)
                && (! $automatic || ($flags['crypto.mainnet_platform_automatic_enabled'] ?? null) === 'true');
        }

        return $slug !== null && self::enabled('sweep', $slug, $flags)
            && (! $automatic || self::deployed('automatic', $slug));
    }

    /**
     * Site preflight must also detect missing releases or an emergency pause.
     *
     * @return array<string,bool> Asset slug => whether automatic execution was requested.
     */
    public static function platformSweepRequests(): array
    {
        $flags = self::flags('sweep');
        $requests = [];
        foreach (self::MAINNET_ASSETS as $slug) {
            if (self::switchesEnabled('sweep', $slug, $flags)) {
                $requests[$slug] = ($flags['crypto.mainnet_platform_automatic_enabled'] ?? null) === 'true';
            }
        }

        return $requests;
    }

    /**
     * Recheck the current manager even if a stale assignment still exists.
     *
     * @param  list<int>  $methodIds
     * @return EloquentCollection<int,PaymentMethod>
     */
    public static function currentMethods(int $merchantId, array $methodIds): EloquentCollection
    {
        $merchant = Merchant::query()->where('status', true)->find($merchantId);
        if (! $merchant) {
            return new EloquentCollection;
        }

        return PaymentMethod::query()->forMerchant($merchantId)->whereKey($methodIds)->where('payment_type', 'crypto')
            ->with('owner:id,merchant_id,status,is_super_admin')->get()->filter(fn (PaymentMethod $method): bool => ! $method->isSystemLevel()
                || ($method->owner?->status && $method->owner->isPlatformStaff() && $method->canAssignToMerchant($merchant)))
            ->keyBy('id');
    }

    public static function allowsCheckout(PaymentMethod $method, ?int $merchantId = null): bool
    {
        return self::eligible(collect([$method]), $merchantId ?? (int) $method->merchant_id)->isNotEmpty();
    }

    /** Filter before ranking. The caller must already have applied forMerchant and the global checkout guard.
     * @param  Collection<int,PaymentMethod>  $methods
     * @return Collection<int,PaymentMethod>
     */
    public static function eligible(Collection $methods, int $merchantId): Collection
    {
        $accepted = [];
        $mainnet = [];
        $xpubScopes = [];
        foreach ($methods as $method) {
            if ($method->payment_type === 'fiat') {
                $accepted[$method->id] = true;

                continue;
            }
            $config = $method->config;
            if ($method->payment_type !== 'crypto' || ! is_string($config['network'] ?? null) || ! is_string($config['asset'] ?? null)) {
                continue;
            }
            $pair = $config['network'].':'.$config['asset'];
            if ($merchantId < 1 || ($method->merchant_id !== null && (int) $method->merchant_id !== $merchantId)) {
                continue;
            }
            if (self::testnet($pair)) {
                $accepted[$method->id] = true;
            } elseif ($pair === 'bitcoin-mainnet:BTC' && ($scope = BitcoinXpubCheckout::configuredScope($merchantId, $method)) !== null) {
                $xpubScopes[$method->id] = $scope;
                $mainnet[$method->id] = $method;
            } elseif (isset(self::MAINNET_ASSETS[$pair])) {
                $mainnet[$method->id] = $method;
            }
        }
        if ($mainnet !== [] && CryptoMainnetRollout::origin() !== null && self::providerReady('mainnet')) {
            $current = self::currentMethods($merchantId, array_keys($mainnet))
                ->loadMissing('configMap:id,is_active,payment_type');
            $flags = self::flags('checkout');
            $networks = [];
            if ($xpubScopes !== [] && self::bitcoinXpubEnabled($flags) && self::validVerification('bitcoin-mainnet')) {
                $networks['bitcoin-mainnet'] = true;
                $manual = $current->only(array_keys($xpubScopes));
                foreach ($manual as $method) {
                    if (BitcoinXpubCheckout::configuredScope($merchantId, $method) === $xpubScopes[$method->id]
                        && BitcoinXpubCheckout::eligibleSource($method)) {
                        $accepted[$method->id] = true;
                    }
                }
            }
            $bindings = DB::table('crypto_wallet_bindings as b')->whereIn('b.payment_method_id', array_keys($mainnet))
                ->where('b.environment', 'mainnet')->where('b.binding_version', 1)
                ->get();
            foreach ($bindings as $binding) {
                $method = $mainnet[$binding->payment_method_id];
                $config = $method->config;
                $network = $config['network'];
                $slug = self::MAINNET_ASSETS[$network.':'.$config['asset']];
                $channel = $current->get($method->id);
                if (! $channel?->is_active || ! $channel->configMap?->is_active || $channel->configMap->payment_type !== 'crypto'
                    || ! self::matchesBinding($method, $binding) || ! self::matchesBinding($channel, $binding)) {
                    continue;
                }
                $merchantOwned = (int) $channel->merchant_id === $merchantId;
                if (! self::checkoutEnabled($slug, $merchantOwned, $flags)) {
                    continue;
                }
                $networks[$network] ??= self::validVerification($network);
                $accepted[$method->id] = $networks[$network]
                    && self::exclusiveSource(['source_fingerprint' => $binding->source_fingerprint, 'owner' => $binding->ownership_scope,
                        'method_id' => $method->id, 'network' => $network]);
            }
        }

        return $methods->filter(fn (PaymentMethod $method): bool => $accepted[$method->id] ?? false);
    }

    /**
     * Check for conflicting custodians across all tenants without exposing their records.
     * Unbound historical methods, including soft-deleted ones, have no immutable ownership proof.
     *
     * @param  array<string,mixed>  $binding
     */
    public static function exclusiveSource(array $binding): bool
    {
        $fingerprint = $binding['source_fingerprint'];
        $owner = $binding['owner'];
        $conflicts = DB::table('crypto_wallet_bindings')->where('source_fingerprint', $fingerprint);
        if (str_starts_with($binding['network'], 'ethereum-') || str_starts_with($binding['network'], 'tron-')) {
            // A fee-paying account must remain exclusive to one method, even for the same custodian.
            $conflicts->where('payment_method_id', '!=', $binding['method_id']);
        } else {
            $conflicts->where('ownership_scope', '!=', $owner);
        }
        $methods = DB::table('crypto_wallet_bindings')->where('ownership_scope', $owner)
            ->where('source_fingerprint', $fingerprint)->select('payment_method_id');

        return ! $conflicts->exists() && self::sourceUsedOnlyBy(explode('-', $binding['network'])[0], $fingerprint, $methods);
    }

    public static function exclusiveBitcoinXpub(int $methodId, string $fingerprint): bool
    {
        return ! DB::table('crypto_wallet_bindings')->where('payment_method_id', $methodId)
            ->orWhere('source_fingerprint', $fingerprint)->exists()
            && self::sourceUsedOnlyBy('bitcoin', $fingerprint, [$methodId], $methodId);
    }

    /** @param Builder|list<int> $methods */
    private static function sourceUsedOnlyBy(string $family, string $fingerprint, Builder|array $methods, ?int $manualMethodId = null): bool
    {
        if (DB::table('crypto_addresses')->where('source_fingerprint', $fingerprint)->whereNotIn('payment_method_id', $methods)->exists()
            || DB::table('crypto_address_allocations')->whereIn('crypto_public_account_id',
                DB::table('crypto_public_accounts')->where('fingerprint', $fingerprint)->select('id'))
                ->whereNotIn('payment_method_id', $methods)->exists()) {
            return false;
        }

        $legacy = DB::table('payment_methods as m')->leftJoin('crypto_wallet_bindings as b', 'b.payment_method_id', '=', 'm.id')
            ->where('m.payment_type', 'crypto')->whereNull('b.id')->where('m.config->network', 'like', $family.'-%')
            ->when($manualMethodId !== null, fn (Builder $query) => $query->where('m.id', '!=', $manualMethodId))
            ->select('m.config->extended_public_key as public_key')->distinct()->cursor();
        foreach ($legacy as $method) {
            try {
                if (is_string($method->public_key) && CryptoPublicKey::fingerprint($family, $method->public_key) === $fingerprint) {
                    return false;
                }
            } catch (InvalidArgumentException) {
                // Invalid Base58 data cannot constitute another active public branch. Historical allocations were checked above.
            }
        }

        return true;
    }

    public static function providerReady(string $environment): bool
    {
        try {
            CryptoRuntimeSettings::webhookBase();
            app(TatumSubscriptionClient::class)->assertCredentialsConfigured($environment);
            $age = CryptoRuntimeSettings::get('history_max_head_age_seconds');

            return is_string($age) && preg_match('/^[1-9][0-9]{0,4}$/D', $age) && (int) $age <= 86400;
        } catch (DomainException) {
            return false;
        }
    }

    public static function validVerification(string $network): bool
    {
        if (! isset(self::MINIMUM[$network]) && ! isset(self::TESTNET_GENESIS[$network]) && $network !== 'ethereum-sepolia') {
            return false;
        }
        $policy = CryptoVerificationPolicy::snapshot($network);
        $depth = $policy['minimum_confirmations'];
        $genesis = self::GENESIS[$network] ?? self::TESTNET_GENESIS[$network] ?? null;

        return is_string($depth) && preg_match('/^[1-9][0-9]{0,5}$/D', $depth) && (int) $depth >= (self::MINIMUM[$network] ?? 1) && (int) $depth <= 100000
            && ($genesis === null || strtolower((string) ($policy['genesis_hash'] ?? '')) === $genesis);
    }

    /** @param array<string,string|null>|null $flags */
    public static function checkoutEnabled(string $slug, bool $merchantOwned = false, ?array $flags = null): bool
    {
        // Platform wallets use the current merchant assignment. Only merchant-owned wallets have an optional asset list.
        if ($merchantOwned) {
            $list = config('crypto-mainnet.checkout');
            if (! is_array($list) || ($list !== [] && ! in_array($slug, $list, true))) {
                return false;
            }
        }

        return in_array($slug, self::MAINNET_ASSETS, true) && WalletReleaseService::activeChannel() === 'main'
            && self::switchesEnabled('checkout', $slug, $flags ?? self::flags('checkout'));
    }

    /** @param array<string,string|null>|null $flags */
    public static function bitcoinXpubEnabled(?array $flags = null): bool
    {
        return WalletReleaseService::activeChannel() === 'main'
            && self::switchesEnabled('checkout', 'btc', $flags ?? self::flags('checkout'));
    }

    public static function matchesBinding(PaymentMethod $method, object $binding): bool
    {
        $owner = $method->isSystemLevel() ? 'user:'.$method->owner_id : 'merchant:'.$method->merchant_id;
        $config = $method->config;
        if (! is_string($config['network'] ?? null) || ! is_string($config['asset'] ?? null)
            || ! isset(self::MAINNET_ASSETS[$config['network'].':'.$config['asset']])) {
            return false;
        }
        ksort($config);
        if (($method->isSystemLevel() && ! $method->owner_id) || $binding->ownership_scope !== $owner
            || $binding->config_map_id !== $method->config_map_id || ! is_string($config['extended_public_key'] ?? null)
            || $binding->config_hash !== hash('sha256', json_encode($config, JSON_THROW_ON_ERROR))) {
            return false;
        }
        try {
            return $binding->source_fingerprint === CryptoPublicKey::fingerprint(explode('-', $config['network'])[0], $config['extended_public_key']);
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    public static function testnet(string $pair): bool
    {
        return in_array(config('app.env'), ['local', 'testing', 'staging'], true) && isset(self::TESTNET_ASSETS[$pair]);
    }

    private static function deployed(string $operation, string $slug): bool
    {
        $list = config('crypto-mainnet.'.$operation);

        return WalletReleaseService::activeChannel() === 'main' && is_array($list) && in_array($slug, $list, true);
    }

    /** @param array<string,string|null> $flags */
    private static function enabled(string $operation, string $slug, array $flags): bool
    {
        return self::deployed($operation, $slug) && self::switchesEnabled($operation, $slug, $flags);
    }

    /** @param array<string,string|null> $flags */
    private static function switchesEnabled(string $operation, string $slug, array $flags): bool
    {
        return ($flags['crypto.mainnet_'.$operation.'_enabled'] ?? null) === 'true'
            && ($flags['crypto.mainnet_'.$operation.'.'.$slug] ?? null) === 'true';
    }

    /** Read current switches from the primary, including when a worker has a stale cache.
     * @return array<string,string|null>
     */
    private static function flags(string $operation): array
    {
        $keys = ['crypto.mainnet_'.$operation.'_enabled', ...array_map(fn (string $slug): string => 'crypto.mainnet_'.$operation.'.'.$slug, array_values(self::MAINNET_ASSETS))];
        if ($operation === 'sweep') {
            $keys[] = 'crypto.sweep_paused';
            $keys[] = 'crypto.mainnet_platform_automatic_enabled';
        }

        return SystemConfig::query()->useWritePdo()->where('value_type', SystemConfig::TYPE_BOOLEAN)->whereIn('config_key', $keys)
            ->orderBy('id')->when(DB::transactionLevel() > 0, fn ($query) => $query->sharedLock())->pluck('config_value', 'config_key')->all();
    }
}
