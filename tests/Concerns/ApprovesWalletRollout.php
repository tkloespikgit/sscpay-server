<?php

namespace Tests\Concerns;

use App\Models\PaymentMethod;
use App\Models\SystemConfig;
use App\Models\User;
use App\Services\WalletReleaseService;
use App\Support\CryptoMainnetRollout;
use App\Support\CryptoNetworkPolicy;
use App\Support\CryptoPublicKey;
use App\Support\WalletReleaseManifest;
use Illuminate\Support\Facades\DB;

trait ApprovesWalletRollout
{
    private function mockPlatformWalletRelease(string $version = '0.9.5'): void
    {
        if (! CryptoMainnetRollout::origin()) {
            config(['app.url' => 'https://pay.example.test']);
        }
        if (! CryptoNetworkPolicy::providerReady('mainnet')) {
            $this->setCryptoSettings([
                'crypto.webhook_base_url' => 'https://hook.example.test', 'crypto.api_key' => 'local-test-only',
                'crypto.mainnet_hmac_secret' => 'fake-mainnet-local-testing-only', 'crypto.history_max_head_age_seconds' => '3600',
            ]);
        }
        $platforms = array_fill_keys(array_keys(WalletReleaseManifest::PLATFORMS), ['sha256' => hash('sha256', 'mocked wallet release')]);
        $this->mock(WalletReleaseService::class)->shouldReceive('current')->andReturn(compact('version', 'platforms'));
    }

    private function approveWalletRollout(PaymentMethod $method, int $merchantId, bool $automatic = true): string
    {
        $this->assertFalse($method->isSystemLevel(), 'Platform wallets use the channel owner authorization.');
        $this->mockPlatformWalletRelease();
        $slug = CryptoNetworkPolicy::MAINNET_ASSETS[$method->config['network'].':'.$method->config['asset']];
        $row = DB::table('crypto_wallet_bindings')->where('payment_method_id', $method->id)->sole();
        $scope = CryptoMainnetRollout::scope($merchantId, $method->id, $row->ownership_scope, $row->binding_version, $row->source_fingerprint, $slug);
        $archive = hash('sha256', 'mocked wallet release');
        $pin = implode(':', ['v1', '0.9.5', $slug, $scope, $archive, hash('sha256', 'testnet'), $automatic ? hash('sha256', 'canary') : '-']);
        $pins = config('crypto-mainnet.approvals', []);
        $pins[$scope] = $pin;
        config(['crypto-mainnet.approvals' => $pins]);

        return $scope;
    }

    private function enableMainnet(PaymentMethod $method): void
    {
        $config = $method->config;
        ksort($config);
        $network = $config['network'];
        $slug = CryptoNetworkPolicy::MAINNET_ASSETS[$network.':'.$config['asset']];
        $prefix = match ($network) {
            'ethereum-mainnet' => 'evm',
            'tron-mainnet' => 'tron',
            default => 'utxo',
        };
        $this->setCryptoSettings([
            'crypto-mainnet.checkout' => [$slug],
            'crypto.mainnet_checkout_enabled' => true,
            'crypto.mainnet_checkout.'.$slug => true,
            'crypto.'.$prefix.'_min_confirmations.'.$network => (string) CryptoNetworkPolicy::MINIMUM[$network],
        ]);
        if (isset(CryptoNetworkPolicy::GENESIS[$network])) {
            SystemConfig::set('crypto.genesis_hashes.'.$network, CryptoNetworkPolicy::GENESIS[$network]);
        }
        $this->assertFalse(CryptoNetworkPolicy::allowsCheckout($method));
        $entries = json_decode(file_get_contents(base_path('wallet/test/fixtures/mainnet.json')), true)['entries'];
        $tag = 'crypto_'.explode('-', $network)[0].'_'.strtolower($config['asset']);
        $entry = collect($entries)->firstWhere('template_tag', $tag);
        DB::table('crypto_wallet_bindings')->insert([
            'payment_method_id' => $method->id, 'config_map_id' => $method->config_map_id,
            'ownership_scope' => 'merchant:'.$method->merchant_id, 'environment' => 'mainnet',
            'template_tag' => $tag, 'path' => $entry['path'], 'script' => $entry['script'],
            'source_fingerprint' => CryptoPublicKey::fingerprint(explode('-', $network)[0], $config['extended_public_key']),
            'config_hash' => hash('sha256', json_encode($config, JSON_THROW_ON_ERROR)),
            'created_by' => User::factory()->create()->id, 'created_at' => now(), 'binding_version' => 1,
        ]);
        $this->approveWalletRollout($method, (int) $method->merchant_id);
        $this->assertTrue(CryptoNetworkPolicy::allowsCheckout($method));
    }
}
