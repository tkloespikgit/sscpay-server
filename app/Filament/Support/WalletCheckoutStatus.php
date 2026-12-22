<?php

namespace App\Filament\Support;

use App\Models\Merchant;
use App\Models\PaymentMethod;
use App\Support\BitcoinXpubCheckout;
use App\Support\CryptoCheckoutGuard;
use App\Support\CryptoMainnetRollout;
use App\Support\CryptoNetworkPolicy;

/** Request-local display hints only. The order and wallet services recheck the full policy. */
final class WalletCheckoutStatus
{
    /** @var array<string,bool> */
    private array $checks = [];

    public function checkout(PaymentMethod $method, ?Merchant $merchant): string
    {
        $network = $method->config['network'] ?? '';
        $pair = $network.':'.($method->config['asset'] ?? '');
        $slug = CryptoNetworkPolicy::MAINNET_ASSETS[$pair] ?? null;
        $merchant ??= $method->merchant;
        $shared = $method->isSystemLevel();
        $xpub = BitcoinXpubAuthorizationAction::manualBitcoin($method);

        return match (true) {
            $method->trashed(), ! $method->is_active => 'disabled',
            ! $method->configMap?->is_active, $method->configMap->payment_type !== 'crypto' => 'template',
            $shared && ! $method->assigned_merchants_count && ! $merchant => 'empty',
            ! $shared && ! $merchant?->status => 'unavailable',
            ! ($this->checks['services'] ??= CryptoCheckoutGuard::enabled()) => 'services',
            CryptoNetworkPolicy::testnet($pair) => 'testnet',
            isset(CryptoNetworkPolicy::TESTNET_ASSETS[$pair]) => 'testnet_off',
            ! $slug => 'template',
            ! $xpub && $method->wallet_binding_environment !== 'mainnet' => 'unbound',
            $shared && (! $method->owner?->status || ! $method->owner->isPlatformStaff()) => 'unavailable',
            $shared && $merchant && ($merchant->owner_id !== null
                ? $merchant->owner_id !== $method->owner_id
                : ! $method->owner->is_super_admin) => 'unavailable',
            ! ($this->checks['asset:'.$slug] ??= CryptoNetworkPolicy::checkoutEnabled($slug)) => 'switches',
            ! $shared && ! $xpub && ! ($this->checks['own:'.$slug] ??= CryptoNetworkPolicy::checkoutEnabled($slug, true)) => 'merchant_switch',
            ! ($this->checks['provider'] ??= CryptoMainnetRollout::origin() && CryptoNetworkPolicy::providerReady('mainnet')) => 'provider',
            ! ($this->checks['network:'.$network] ??= CryptoNetworkPolicy::validVerification($network)) => 'chain',
            ! $merchant => 'filter',
            $xpub && ! BitcoinXpubCheckout::matchesScope($merchant->id, $method, $method->wallet_xpub_scope) => 'xpub_required',
            default => 'ready',
        };
    }

    public function pairing(PaymentMethod $method): string
    {
        $actor = auth()->user();

        return match (true) {
            $method->trashed() => 'disabled',
            BitcoinXpubAuthorizationAction::manualBitcoin($method) => 'xpub',
            ! $method->wallet_binding_id => 'unbound',
            $method->wallet_binding_environment !== 'mainnet' => 'testnet',
            ! $actor->is_super_admin && ! $method->isSystemLevel() && $actor->merchant_id !== $method->merchant_id => 'merchant_managed',
            ! $actor->is_super_admin && $method->isSystemLevel() && $actor->id !== $method->owner_id => 'owner_managed',
            $method->wallet_sweep_paused_at !== null => 'channel_paused',
            $method->wallet_channel_pairing === 'manual' => 'channel_paired',
            $method->wallet_channel_pairing === 'automatic' => 'channel_automatic',
            $method->wallet_channel_pairing === 'pending' => 'channel_pending',
            default => 'channel_unpaired',
        };
    }

    /** Check source conflicts on demand, never while rendering every row on a page. */
    public function verify(PaymentMethod $method, ?Merchant $merchant): string
    {
        $merchant ??= $method->merchant;
        $state = $this->checkout($method, $merchant);
        if (! $merchant || ! in_array($state, ['ready', 'testnet'], true)) {
            return __('crypto.wallet_checkout.'.$state);
        }

        return CryptoNetworkPolicy::allowsCheckout($method, $merchant->id)
            ? __('crypto.methods.verified', ['merchant' => $merchant->name, 'code' => $method->method_code])
            : __('crypto.wallet_checkout.unavailable');
    }

    public function sweep(PaymentMethod $method): ?string
    {
        $state = $this->pairing($method);
        if ($state === 'channel_paused') {
            return match ($method->wallet_channel_pairing) {
                'manual' => __('crypto.wallet_checkout.resume_manual'),
                'automatic' => __('crypto.wallet_checkout.resume_automatic'),
                default => null,
            };
        }
        if (! str_starts_with($state, 'channel_')) {
            return null;
        }
        $network = $method->config['network'] ?? '';
        $asset = $method->config['asset'] ?? '';
        $slug = CryptoNetworkPolicy::MAINNET_ASSETS[$network.':'.$asset] ?? null;
        $detail = match (true) {
            ! $method->is_active => 'disabled',
            ! $slug, ! $method->configMap?->is_active, $method->isSystemLevel() && ! $method->owner?->status => 'channel_invalid',
            ! ($this->checks['sweep:'.$slug] ??= CryptoNetworkPolicy::allowsSweep($network, $asset, false, true)) => 'sweep_off',
            ! ($this->checks[$method->isSystemLevel() ? 'release:shared' : 'release:merchant'] ??= CryptoMainnetRollout::platformReleaseReady(merchantOwned: ! $method->isSystemLevel())) => 'sweep_pending',
            $state === 'channel_automatic' && ! ($this->checks['auto:'.$slug] ??= CryptoNetworkPolicy::allowsSweep($network, $asset, true, true)) => 'automatic_off',
            default => 'sweep_approved',
        };

        return __('crypto.wallet_checkout.'.$detail);
    }
}
