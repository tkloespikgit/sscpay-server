<?php

namespace App\Support;

use App\Models\PaymentMethod;
use App\Services\CryptoWalletAccessService;
use App\Services\WalletReleaseService;
use Illuminate\Support\Facades\DB;

/** Platform channels use owner authorization. Deployment evidence applies only to merchant-owned wallets. */
final class CryptoMainnetRollout
{
    private const PLATFORM_RELEASE_MINIMUM = '0.9.5';

    public static function origin(): ?string
    {
        return self::validatedOrigin((string) config('app.url'));
    }

    /** Device requests may use a separate host. Checkout and deployment approvals stay pinned to APP_URL. */
    public static function walletOrigin(): ?string
    {
        $url = config('app.wallet_base_url');

        return $url === null || $url === '' ? self::origin() : self::validatedOrigin((string) $url);
    }

    private static function validatedOrigin(string $url): ?string
    {
        $url = rtrim($url, '/');
        if (strlen($url) > 255 || ! function_exists('sodium_crypto_sign_verify_detached')
            || ! preg_match('~^https://([a-z0-9.-]+)(?::([1-9][0-9]{0,4}))?$~D', $url, $matches)
            || str_ends_with($matches[1], '.') || ! filter_var($url, FILTER_VALIDATE_URL)
            || (isset($matches[2]) && ($matches[2] === '443' || (int) $matches[2] > 65535))
            || (preg_match('/(?:^|\.)(?:[0-9]+|0x[a-f0-9]+)$/D', $matches[1]) && ! filter_var($matches[1], FILTER_VALIDATE_IP))) {
            return null;
        }

        return $url;
    }

    public static function scope(int $merchant, int $method, string $owner, int $version, string $fingerprint, string $slug): string
    {
        return $merchant.'.'.$method.'.'.hash('sha256', json_encode(['wallet-rollout-v1', self::origin(),
            $merchant, $method, $owner, $version, $fingerprint, $slug], JSON_THROW_ON_ERROR));
    }

    public static function platformReleaseReady(bool $verifyArchives = false): bool
    {
        if (WalletReleaseService::activeChannel() !== 'main' || self::origin() === null) {
            return false;
        }
        $release = app(WalletReleaseService::class)->current($verifyArchives);

        return $release !== null && WalletReleaseManifest::validVersion($release['version'])
            && version_compare($release['version'], self::PLATFORM_RELEASE_MINIMUM, '>=')
            && ! array_diff_key(WalletReleaseManifest::PLATFORMS, $release['platforms']);
    }

    /** @param array<string,mixed> $binding */
    public static function allowsBinding(array $binding, bool $automatic, bool $channelAuthorized = false): bool
    {
        if ($binding['environment'] !== 'mainnet') {
            return ! $channelAuthorized && ! str_ends_with($binding['network'], '-mainnet');
        }
        // Even a channel device must prove a real order merchant. Merchant-level readers cannot promote themselves.
        $merchant = (int) $binding['merchant_id'];
        if ($merchant < 1 || (string) $merchant !== (string) $binding['merchant_id'] || ($channelAuthorized
            ? ! preg_match('/^user:[1-9][0-9]{0,17}$/D', $binding['owner'])
            : $binding['owner'] !== 'merchant:'.$merchant)) {
            return false;
        }
        $slug = CryptoNetworkPolicy::MAINNET_ASSETS[$binding['network'].':'.$binding['asset']] ?? null;
        if ($channelAuthorized) {
            if ($slug === null || ! self::platformReleaseReady()) {
                return false;
            }
            $channel = self::platformBinding((int) $binding['method_id'], $slug, $merchant, true);

            return $channel && $channel->ownership_scope === $binding['owner']
                && $channel->binding_version === $binding['version'] && $channel->source_fingerprint === $binding['source_fingerprint'];
        }

        return $slug !== null && self::approved($slug, self::scope($merchant, (int) $binding['method_id'],
            $binding['owner'], $binding['version'], $binding['source_fingerprint'], $slug), $automatic);
    }

    /**
     * Site-wide preflight only needs the active asset types, never another merchant's credentials.
     * This inventory cannot authorize an individual payment or sweep.
     *
     * @return array{merchant: array<string, true>, shared: array<string, true>}
     */
    public static function activeWalletAssets(): array
    {
        $assets = ['merchant' => [], 'shared' => []];
        $pairs = DB::table('crypto_wallet_bindings as b')
            ->join('payment_methods as m', 'm.id', '=', 'b.payment_method_id')
            ->where('b.environment', 'mainnet')->where('b.binding_version', 1)
            ->where('m.payment_type', 'crypto')->where('m.is_active', true)->whereNull('m.deleted_at')
            ->select('m.config->network as network', 'm.config->asset as asset')
            ->selectRaw('m.merchant_id IS NULL AS is_shared')->distinct()->get();

        foreach ($pairs as $pair) {
            $slug = CryptoNetworkPolicy::MAINNET_ASSETS[$pair->network.':'.$pair->asset] ?? null;
            if ($slug !== null) {
                $assets[$pair->is_shared ? 'shared' : 'merchant'][$slug] = true;
            }
        }

        return $assets;
    }

    /** Resolve the current assignment again. A saved scope cannot establish its own validity. */
    public static function currentScope(int $merchant, int $method, string $slug, bool $checkout): ?string
    {
        $channel = CryptoNetworkPolicy::currentMethods($merchant, [$method])->get($method);

        if (! $channel || $channel->isSystemLevel()) {
            return null;
        }
        $binding = self::matchingBinding($channel, $slug, $checkout);

        return $binding ? self::scope($merchant, $channel->id, $binding->ownership_scope, $binding->binding_version,
            $binding->source_fingerprint, $slug) : null;
    }

    /** Read-only channel diagnostics can run before the first merchant is assigned. */
    public static function platformChannelReady(int $methodId, string $slug, ?int $merchantId = null, bool $sweep = true): bool
    {
        return self::platformBinding($methodId, $slug, $merchantId, $sweep) !== null;
    }

    private static function platformBinding(int $methodId, string $slug, ?int $merchantId, bool $sweep): ?object
    {
        $channel = $merchantId === null
            ? PaymentMethod::query()->whereNull('merchant_id')->where('payment_type', 'crypto')
                ->with(['owner:id,merchant_id,status,is_super_admin', 'configMap:id,payment_type,payment_config_tag,is_active'])->find($methodId)
            : CryptoNetworkPolicy::currentMethods($merchantId, [$methodId])->get($methodId);
        if (! $channel?->isSystemLevel() || ! $channel->owner?->status || ! $channel->owner->isPlatformStaff()
            || ($sweep && ! app(CryptoWalletAccessService::class)->canAuthorizeChannel($channel->owner, $channel))) {
            return null;
        }
        $binding = self::matchingBinding($channel, $slug, true);

        return $sweep && $binding?->sweep_paused_at !== null ? null : $binding;
    }

    private static function matchingBinding(PaymentMethod $channel, string $slug, bool $checkout): ?object
    {
        $binding = DB::table('crypto_wallet_bindings')->where('payment_method_id', $channel->id)
            ->where('environment', 'mainnet')->where('binding_version', 1)->first();
        if (! self::origin() || ! $binding || ! CryptoNetworkPolicy::matchesBinding($channel, $binding)
            || ($channel->isSystemLevel() && $channel->configMap?->payment_config_tag !== $binding->template_tag)
            || ($checkout && (! $channel->is_active || ! $channel->configMap?->is_active || $channel->configMap->payment_type !== 'crypto'))) {
            return null;
        }
        $network = $channel->config['network'];
        $asset = $channel->config['asset'];
        if ((CryptoNetworkPolicy::MAINNET_ASSETS[$network.':'.$asset] ?? null) !== $slug
            || ! CryptoNetworkPolicy::exclusiveSource(['method_id' => $channel->id, 'network' => $network,
                'owner' => $binding->ownership_scope, 'source_fingerprint' => $binding->source_fingerprint])) {
            return null;
        }

        return $binding;
    }

    public static function hasApproval(string $slug, bool $automatic, bool $checkout): bool
    {
        $ready = false;
        foreach (config('crypto-mainnet.approvals', []) as $pin) {
            $parts = explode(':', $pin);
            if (($parts[2] ?? null) !== $slug) {
                continue;
            }
            $scope = $parts[3] ?? '';
            if (! self::approved($slug, $scope, false)) {
                return false;
            }
            [$merchant, $method] = explode('.', $scope);
            $current = self::currentScope((int) $merchant, (int) $method, $slug, $checkout);
            if ($current !== $scope) {
                return false;
            }
            $ready = $ready || ! $automatic || $parts[6] !== '-';
        }

        return $ready;
    }

    public static function approved(string $slug, string $scope, bool $automatic): bool
    {
        $pins = config('crypto-mainnet.approvals');
        if (WalletReleaseService::activeChannel() !== 'main' || self::origin() === null || ! is_array($pins) || $pins === []) {
            return false;
        }
        $match = null;
        foreach ($pins as $pin) {
            if (! is_string($pin)) {
                return false;
            }
            $parts = explode(':', $pin);
            if (count($parts) !== 7 || $parts[0] !== 'v1' || ! WalletReleaseManifest::validVersion($parts[1])
                || ! in_array($parts[2], CryptoNetworkPolicy::MAINNET_ASSETS, true)
                || ! preg_match('/^[1-9][0-9]{0,17}\.[1-9][0-9]{0,17}\.[0-9a-f]{64}$/D', $parts[3])
                || ! self::digest($parts[4]) || ! self::digest($parts[5])
                || ($parts[6] !== '-' && (! self::digest($parts[6]) || $parts[5] === $parts[6]))) {
                return false;
            }
            if ($parts[3] === $scope) {
                if ($match !== null || $parts[2] !== $slug || ($automatic && $parts[6] === '-')) {
                    return false;
                }
                $match = $parts;
            }
        }
        if ($match === null || version_compare($match[1], '0.9.0', '<')) {
            return false;
        }
        $release = app(WalletReleaseService::class)->current();

        return $release !== null && $match[1] === $release['version']
            && ! array_diff_key(WalletReleaseManifest::PLATFORMS, $release['platforms'])
            && in_array($match[4], array_column($release['platforms'], 'sha256'), true);
    }

    private static function digest(string $value): bool
    {
        return preg_match('/^[0-9a-f]{64}$/D', $value) && $value !== str_repeat('0', 64);
    }
}
