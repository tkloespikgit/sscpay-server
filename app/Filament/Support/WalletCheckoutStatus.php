<?php

namespace App\Filament\Support;

use App\Models\Merchant;
use App\Models\PaymentMethod;
use App\Support\CryptoCheckoutGuard;
use App\Support\CryptoMainnetRollout;
use App\Support\CryptoNetworkPolicy;

final class WalletCheckoutStatus
{
    public static function describe(PaymentMethod $method, ?Merchant $merchant): ?string
    {
        if (! $method->isSystemLevel() || $method->wallet_binding_environment !== 'mainnet'
            || ! auth()->user()?->isPlatformStaff() || $method->trashed()) {
            return null;
        }

        $network = $method->config['network'] ?? '';
        $asset = $method->config['asset'] ?? '';
        $slug = CryptoNetworkPolicy::MAINNET_ASSETS[$network.':'.$asset] ?? null;
        $status = match (true) {
            ! $method->is_active => 'disabled',
            ! $method->assigned_merchants_count => 'empty',
            ! $slug || ! $method->configMap?->is_active => 'template',
            ! CryptoCheckoutGuard::enabled() => 'services',
            ! CryptoNetworkPolicy::checkoutEnabled($slug) => 'switches',
            ! CryptoMainnetRollout::origin() || ! CryptoNetworkPolicy::providerReady('mainnet') => 'provider',
            ! CryptoNetworkPolicy::validVerification($network) => 'chain',
            $merchant && ! CryptoNetworkPolicy::allowsCheckout($method, $merchant->id) => 'unavailable',
            $merchant !== null => 'ready',
            default => 'filter',
        };
        $details = [__('crypto.wallet_checkout.managed'), __('crypto.wallet_checkout.'.$status)];
        $paused = $method->wallet_sweep_paused_at !== null;
        if ($slug && $method->is_active && ! $paused) {
            if (! CryptoNetworkPolicy::allowsSweep($network, $asset, false, true)) {
                $details[] = __('crypto.wallet_checkout.sweep_off');
            } else {
                $details[] = match (true) {
                    ! CryptoMainnetRollout::platformChannelReady($method->id, $slug) => __('crypto.wallet_checkout.channel_invalid'),
                    ! CryptoMainnetRollout::platformReleaseReady() => __('crypto.wallet_checkout.sweep_pending'),
                    default => __('crypto.wallet_checkout.sweep_approved'),
                };
            }
        }
        if ($paused) {
            $details[] = __('crypto.wallet_checkout.channel_paused');
        }
        $details[] = match (true) {
            $paused && $method->wallet_channel_pairing === 'manual' => __('crypto.wallet_checkout.resume_manual'),
            $paused && $method->wallet_channel_pairing === 'automatic' => __('crypto.wallet_checkout.resume_automatic'),
            $method->wallet_channel_pairing === 'manual' => __('crypto.wallet_checkout.channel_paired'),
            $method->wallet_channel_pairing === 'automatic' => __('crypto.wallet_checkout.channel_automatic'),
            $method->wallet_channel_pairing === 'pending' => __('crypto.wallet_checkout.channel_pending'),
            default => __('crypto.wallet_checkout.channel_unpaired'),
        };
        if (! $paused && $slug && $method->wallet_channel_pairing === 'automatic' && ! CryptoNetworkPolicy::allowsSweep($network, $asset, true, true)) {
            $details[] = __('crypto.wallet_checkout.automatic_off');
        }

        return implode(' · ', $details);
    }
}
