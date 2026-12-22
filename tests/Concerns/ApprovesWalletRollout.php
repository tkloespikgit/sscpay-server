<?php

namespace Tests\Concerns;

use App\Models\PaymentMethod;
use App\Models\PaymentMethodConfigMap;
use App\Models\SystemConfig;
use App\Models\User;
use App\Services\WalletReleaseService;
use App\Support\CryptoMainnetRollout;
use App\Support\CryptoNetworkPolicy;
use App\Support\CryptoPublicKey;
use App\Support\WalletReleaseManifest;
use Database\Factories\CryptoPublicAccountFactory;
use Database\Seeders\CryptoPaymentTemplatesSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\CryptoAddressAllocationTest;

trait ApprovesWalletRollout
{
    private function mockPlatformWalletRelease(string $version = '0.11.0'): void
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

    private function approveWalletRollout(PaymentMethod $method, int $merchantId, bool $automatic = true): void
    {
        $this->assertSame($merchantId, (int) $method->merchant_id);
        $this->mockPlatformWalletRelease();
        SystemConfig::set('crypto.mainnet_platform_automatic_enabled', $automatic);
    }

    private function unboundBitcoinMethod(): PaymentMethod
    {
        $this->createMerchantAndApplication();
        $this->seed(CryptoPaymentTemplatesSeeder::class);
        $map = PaymentMethodConfigMap::query()->where('payment_config_tag', 'crypto_bitcoin_btc')->sole();
        $addresses = CryptoAddressAllocationTest::mainnetTemplates()['BTC'][2];
        $this->setCryptoSettings([
            'app.url' => 'https://pay.example.test', 'wallet-release.public_key' => null,
            'wallet-release.channel' => 'main', 'wallet-release.branch' => 'main',
            'crypto.checkout_enabled' => true, 'crypto.subscriptions_enabled' => true, 'crypto.history_enabled' => true,
            'crypto.verification_enabled' => true, 'crypto.settlement_enabled' => true,
            'crypto.mainnet_checkout_enabled' => true, 'crypto.mainnet_checkout.btc' => true,
            'crypto.utxo_min_confirmations.bitcoin-mainnet' => '6',
            'crypto.genesis_hashes.bitcoin-mainnet' => CryptoNetworkPolicy::GENESIS['bitcoin-mainnet'],
            'crypto.webhook_base_url' => 'https://hook.example.test', 'crypto.api_key' => 'local-test-only',
            'crypto.mainnet_hmac_secret' => 'fake-mainnet-local-testing-only', 'crypto.history_max_head_age_seconds' => '3600',
        ]);

        return PaymentMethod::create([
            'merchant_id' => $this->merchant->id, 'method_code' => 'btc', 'method_name' => 'BTC', 'payment_type' => 'crypto',
            'is_active' => true, 'config_map_id' => $map->id,
            'config' => array_replace(array_column($map->fields, 'default', 'key'), [
                'extended_public_key' => CryptoPublicAccountFactory::EXAMPLE_XPUB,
                'recovery_address_0' => $addresses[0], 'recovery_address_1' => $addresses[1],
            ]),
        ]);
    }

    private function grantBitcoinScope(string $scope): void
    {
        [$merchant, $method] = explode('.', $scope);
        DB::table('crypto_btc_xpub_authorizations')->insert([
            'merchant_id' => $merchant, 'payment_method_id' => $method, 'scope' => $scope, 'created_at' => now(),
        ]);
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
        $this->mockPlatformWalletRelease();
        $this->assertTrue(CryptoNetworkPolicy::allowsCheckout($method));
    }
}
