<?php

namespace Tests\Feature;

use App\Models\PaymentMethod;
use App\Models\PaymentMethodConfigMap;
use App\Models\SystemConfig;
use App\Services\WalletReleaseService;
use App\Support\BitcoinXpubCheckout;
use App\Support\CryptoMainnetRollout;
use App\Support\CryptoNetworkPolicy;
use Database\Factories\CryptoPublicAccountFactory;
use Database\Seeders\CryptoPaymentTemplatesSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\ApprovesWalletRollout;
use Tests\Concerns\CreatesCryptoCheckout;
use Tests\TestCase;

class WalletPreflightTest extends TestCase
{
    use ApprovesWalletRollout;
    use CreatesCryptoCheckout;
    use RefreshDatabase;

    public function test_default_deployment_stays_off_and_an_invalid_rollout_never_changes_the_switches(): void
    {
        Http::preventStrayRequests();
        config(['crypto-mainnet.checkout' => [], 'crypto-mainnet.sweep' => [], 'crypto-mainnet.automatic' => [], 'crypto-mainnet.btc_xpub_scopes' => []]);
        $event = collect(app(Schedule::class)->events())->sole(fn ($task): bool => str_contains($task->command ?? '', 'wallet:preflight'));
        $this->assertFalse($event->filtersPass($this->app));
        $this->assertTrue($event->withoutOverlapping && $event->runInBackground);
        $this->artisan('wallet:preflight --deployed --verify-archives')->expectsOutputToContain('保持只读')->assertSuccessful();
        $this->artisan('wallet:preflight --asset=unknown')->assertExitCode(2);
        $this->artisan('wallet:preflight --merchant=1')->assertExitCode(2);
        config(['crypto-mainnet.automatic' => ['eth']]);
        $this->assertTrue($event->filtersPass($this->app));
        $this->artisan('wallet:preflight --deployed')->assertFailed();
        config(['crypto-mainnet.sweep' => ['eth']]);
        $this->artisan('wallet:preflight --deployed')->expectsOutputToContain('三平台发行')->assertFailed();
        $this->assertFalse(CryptoNetworkPolicy::allowsSweep('ethereum-mainnet', 'ETH', true));
        $this->assertSame('false', SystemConfig::get('crypto.mainnet_sweep_enabled'));
        Http::assertNothingSent();
    }

    public function test_bitcoin_xpub_preflight_prints_the_required_scope_and_rechecks_it_without_wallet_archives(): void
    {
        Http::preventStrayRequests();
        $method = $this->unboundBitcoinMethod();
        $args = ['--asset' => 'btc', '--merchant' => $this->merchant->id, '--method' => $method->id];
        $scope = BitcoinXpubCheckout::scope($this->merchant->id, $method->id);
        $this->assertNotNull($scope);
        $this->artisan('wallet:preflight', $args)
            ->expectsOutput('SSCPAY_MAINNET_BTC_XPUB_SCOPES='.$scope)
            ->doesntExpectOutputToContain(substr($method->config['extended_public_key'], 0, 12))
            ->assertFailed();
        $this->artisan('wallet:preflight', ['--merchant' => $this->merchant->id + 1] + $args)
            ->doesntExpectOutputToContain('SSCPAY_MAINNET_BTC_XPUB_SCOPES=')
            ->assertFailed();

        config(['crypto-mainnet.btc_xpub_scopes' => [$scope]]);
        $event = collect(app(Schedule::class)->events())->sole(fn ($task): bool => str_contains($task->command ?? '', 'wallet:preflight'));
        $this->assertTrue($event->filtersPass($this->app));
        $this->artisan('wallet:preflight', $args)->assertSuccessful();
        $this->artisan('wallet:preflight --asset=btc')->expectsOutputToContain('配置核对通过')->assertSuccessful();
        $this->artisan('wallet:preflight --deployed --verify-archives')->expectsOutputToContain('配置核对通过')->assertSuccessful();

        config(['crypto-mainnet.btc_xpub_scopes' => [$scope, 'invalid']]);
        $this->artisan('wallet:preflight --deployed')->expectsOutputToContain('收款授权范围')->assertFailed();
        config(['crypto-mainnet.btc_xpub_scopes' => [$scope]]);
        SystemConfig::set('crypto.mainnet_checkout.btc', false);
        $this->artisan('wallet:preflight', $args)->assertFailed();
        $this->artisan('wallet:preflight --deployed')->expectsOutputToContain('主网收款总开关')->assertFailed();
        SystemConfig::set('crypto.mainnet_checkout.btc', true);
        config(['app.url' => 'https://another.example.test']);
        $this->artisan('wallet:preflight --deployed')->expectsOutputToContain('收款授权范围')->assertFailed();
        $this->assertDatabaseCount('crypto_wallet_bindings', 0);
        $this->assertDatabaseCount('crypto_address_allocations', 0);
        Http::assertNothingSent();
    }

    public function test_deployed_preflight_checks_both_bitcoin_modes_even_if_one_is_already_approved(): void
    {
        Http::preventStrayRequests();
        $method = $this->unboundBitcoinMethod();
        $scope = BitcoinXpubCheckout::scope($this->merchant->id, $method->id);
        $this->assertNotNull($scope);
        config(['crypto-mainnet.btc_xpub_scopes' => [$scope], 'crypto-mainnet.checkout' => ['btc']]);
        $this->artisan('wallet:preflight --deployed')->expectsOutputToContain('三平台发行')->assertFailed();

        config(['crypto-mainnet.btc_xpub_scopes' => []]);
        $this->enableMainnet($method);
        $this->artisan('wallet:preflight --deployed')->assertSuccessful();
        config(['crypto-mainnet.btc_xpub_scopes' => [$scope]]);
        $this->artisan('wallet:preflight --deployed')->expectsOutputToContain('收款授权范围')->assertFailed();
        Http::assertNothingSent();
    }

    public function test_existing_merchant_wallet_preflights_without_release_or_approval_until_sweeps_are_requested(): void
    {
        Http::preventStrayRequests();
        $method = $this->unboundBitcoinMethod();
        $this->enableMainnet($method);
        config(['crypto-mainnet.checkout' => [], 'crypto-mainnet.approvals' => []]);
        $this->mock(WalletReleaseService::class)->shouldNotReceive('current');
        $args = ['--asset' => 'btc', '--merchant' => $this->merchant->id, '--method' => $method->id];

        $this->artisan('wallet:preflight', $args)->expectsOutputToContain('scopeRef=')
            ->expectsOutputToContain('商户自有钱包仅收款 · 配置核对通过')->assertSuccessful();
        $event = collect(app(Schedule::class)->events())->sole(fn ($task): bool => str_contains($task->command ?? '', 'wallet:preflight'));
        $this->assertTrue($event->filtersPass($this->app));
        $this->artisan('wallet:preflight --deployed --verify-archives')
            ->expectsOutputToContain('商户自有钱包仅收款 · 配置核对通过')->assertSuccessful();
        config(['crypto-mainnet.checkout' => ['btc']]);
        $this->artisan('wallet:preflight --deployed')->expectsOutputToContain('商户自有钱包仅收款')->assertSuccessful();
        SystemConfig::set('crypto.mainnet_checkout.btc', false);
        $this->artisan('wallet:preflight', $args)->expectsOutputToContain('未通过 钱包主网收款')->assertFailed();
        $this->artisan('wallet:preflight --deployed')->expectsOutputToContain('商户自有钱包仅收款 · 未通过 钱包主网收款')
            ->doesntExpectOutputToContain('钱包验收范围')->assertFailed();
        SystemConfig::set('crypto.mainnet_checkout.btc', true);
        config(['crypto-mainnet.checkout' => ['eth']]);
        $this->artisan('wallet:preflight', $args)->expectsOutputToContain('未通过 钱包主网收款')->assertFailed();

        config(['crypto-mainnet.checkout' => [], 'crypto-mainnet.sweep' => ['btc']]);
        $this->mock(WalletReleaseService::class)->shouldReceive('current')->once()->andReturnNull();
        $this->artisan('wallet:preflight', $args)->expectsOutputToContain('商户自有钱包仅收款 · 配置核对通过')
            ->expectsOutputToContain('归集验收 · 未通过 钱包三平台发行、钱包验收范围、主网归集')->assertFailed();
        $this->assertTrue(CryptoNetworkPolicy::allowsCheckout($method));
        Http::assertNothingSent();
    }

    public function test_bitcoin_xpub_scope_rejects_test_keys_changed_recovery_addresses_and_duplicate_sources(): void
    {
        Http::preventStrayRequests();
        $method = $this->unboundBitcoinMethod();
        $merchant = $this->merchant->id;
        $scope = BitcoinXpubCheckout::scope($merchant, $method->id);
        $this->assertNotNull($scope);
        config(['crypto-mainnet.btc_xpub_scopes' => [$scope]]);
        $this->assertTrue(CryptoNetworkPolicy::allowsCheckout($method));
        $original = $method->config;
        foreach (['extended_public_key' => CryptoPublicAccountFactory::EXAMPLE_TPUB,
            'recovery_address_1' => CryptoAddressAllocationTest::mainnetTemplates()['BTC'][2][2]] as $field => $value) {
            $method->update(['config' => array_replace($original, [$field => $value])]);
            $this->assertNull(BitcoinXpubCheckout::scope($merchant, $method->id));
            $this->assertFalse(CryptoNetworkPolicy::allowsCheckout($method));
        }

        $method->update(['config' => $original]);
        $this->assertTrue(CryptoNetworkPolicy::allowsCheckout($method));
        $duplicate = $method->replicate();
        $duplicate->method_code = 'btc-historical';
        $duplicate->save();
        $this->assertFalse(CryptoNetworkPolicy::allowsCheckout($method));
        $duplicate->delete();
        $this->assertNull(BitcoinXpubCheckout::scope($merchant, $method->id));
        $this->assertFalse(CryptoNetworkPolicy::allowsCheckout($method));
        Http::assertNothingSent();
    }

    private function unboundBitcoinMethod(): PaymentMethod
    {
        $this->createMerchantAndApplication();
        $this->seed(CryptoPaymentTemplatesSeeder::class);
        $map = PaymentMethodConfigMap::query()->where('payment_config_tag', 'crypto_bitcoin_btc')->sole();
        $addresses = CryptoAddressAllocationTest::mainnetTemplates()['BTC'][2];
        $this->setCryptoSettings([
            'app.url' => 'https://pay.example.test', 'wallet-release.public_key' => null,
            'wallet-release.channel' => 'main', 'services.wallet_build.branch' => 'main',
            'crypto-mainnet.checkout' => [], 'crypto-mainnet.sweep' => [], 'crypto-mainnet.automatic' => [],
            'crypto-mainnet.approvals' => [], 'crypto-mainnet.btc_xpub_scopes' => [],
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

    public function test_testnet_probe_reads_only_the_selected_chain_and_detects_wrong_network(): void
    {
        [, , $rpc] = $this->checkoutFixture();
        $this->fakeHistoryRpc($rpc);
        $command = 'wallet:preflight --environment=testnet --asset=eth';
        $this->artisan($command)->assertSuccessful();
        Http::assertNothingSent();
        $this->artisan($command.' --probe')->expectsOutputToContain('配置核对通过')->assertSuccessful();
        $rpc['chain'] = '0x1';
        $this->artisan($command.' --probe')->expectsOutputToContain('节点只读探测')->assertFailed();
        $this->artisan('wallet:preflight --environment=testnet --asset=usdt_erc20')->expectsOutputToContain('测试合约')->assertFailed();
        config(['app.env' => 'production']);
        $this->artisan($command)->expectsOutputToContain('测试网环境')->assertFailed();
        Http::assertSentCount(6);
        Http::assertNotSent(fn (Request $request): bool => ! in_array($request['method'], ['eth_chainId', 'eth_getBlockByNumber'], true));
    }

    public function test_dev_channel_rejects_even_previously_approved_mainnet_operations(): void
    {
        Http::preventStrayRequests();
        [$checkout] = $this->checkoutFixture();
        $method = PaymentMethod::findOrFail($checkout->payment_method_id);
        $method->update(['config' => array_replace($method->config, ['network' => 'ethereum-mainnet'])]);
        $this->enableMainnet($method);
        $scope = $this->approveWalletRollout($method, $this->merchant->id);
        $this->setCryptoSettings(['crypto.mainnet_sweep_enabled' => true, 'crypto.mainnet_sweep.eth' => true,
            'crypto-mainnet.sweep' => ['eth'], 'crypto-mainnet.automatic' => ['eth']]);
        $this->assertTrue(CryptoMainnetRollout::approved('eth', $scope, true));
        $this->assertTrue(CryptoNetworkPolicy::allowsCheckout($method));
        $this->assertTrue(CryptoNetworkPolicy::allowsSweep('ethereum-mainnet', 'ETH', true));

        config(['wallet-release.channel' => 'dev']);
        $this->assertFalse(CryptoMainnetRollout::approved('eth', $scope, false));
        $this->assertFalse(CryptoNetworkPolicy::allowsCheckout($method));
        $this->assertFalse(CryptoNetworkPolicy::allowsSweep('ethereum-mainnet', 'ETH', false));
        $this->assertFalse(CryptoNetworkPolicy::allowsSweep('ethereum-mainnet', 'ETH', true));
        $this->assertTrue(CryptoNetworkPolicy::allowsSweep('ethereum-sepolia', 'ETH', true));
        $this->artisan('wallet:preflight --deployed --verify-archives')->expectsOutputToContain('发布渠道')->assertFailed();
        config(['wallet-release.channel' => 'main', 'services.wallet_build.branch' => 'dev']);
        $this->assertFalse(CryptoMainnetRollout::approved('eth', $scope, true));
        $this->assertFalse(CryptoNetworkPolicy::allowsCheckout($method));
        $this->assertFalse(CryptoNetworkPolicy::allowsSweep('ethereum-mainnet', 'ETH', true));
        $this->artisan('wallet:preflight --deployed')->expectsOutputToContain('发布渠道')->assertFailed();
        Http::assertNothingSent();
    }

    public function test_release_and_scope_pins_separate_manual_trial_from_automatic_and_never_follow_a_changed_site(): void
    {
        Http::preventStrayRequests();
        [$checkout] = $this->checkoutFixture();
        $method = PaymentMethod::findOrFail($checkout->payment_method_id);
        $method->update(['config' => array_replace($method->config, ['network' => 'ethereum-mainnet'])]);
        $this->enableMainnet($method);
        $id = $this->merchant->id;
        $args = ['--asset' => 'eth', '--merchant' => $id, '--method' => $method->id];
        $scope = $this->approveWalletRollout($method, $id, false);
        $this->setCryptoSettings(['crypto.mainnet_sweep_enabled' => true, 'crypto.mainnet_sweep.eth' => true,
            'crypto-mainnet.sweep' => ['eth']]);
        $this->artisan('wallet:preflight', $args)->expectsOutputToContain($scope)->assertSuccessful();
        $this->assertFalse(CryptoMainnetRollout::approved('eth', $scope, true));
        config(['crypto-mainnet.automatic' => ['eth']]);
        $this->artisan('wallet:preflight --deployed')->expectsOutputToContain('验收范围')->assertFailed();
        $this->approveWalletRollout($method, $id);
        $this->artisan('wallet:preflight --deployed --verify-archives')->assertSuccessful();
        $this->artisan('wallet:preflight', ['--merchant' => $id + 1] + $args)->doesntExpectOutputToContain($scope)->assertFailed();
        $this->assertFalse(CryptoMainnetRollout::approved('usdt_erc20', $scope, true));
        $pin = config('crypto-mainnet.approvals')[$scope];
        foreach ([$pin.':extra', str_replace('0.9.0', '0.9.1', $pin), str_replace(hash('sha256', 'mocked wallet release'), hash('sha256', 'other'), $pin)] as $invalid) {
            config(['crypto-mainnet.approvals' => [$invalid]]);
            $this->assertFalse(CryptoMainnetRollout::approved('eth', $scope, false));
            $this->assertTrue(CryptoNetworkPolicy::allowsCheckout($method));
        }
        config(['crypto-mainnet.approvals' => [$pin, $pin]]);
        $this->assertFalse(CryptoMainnetRollout::approved('eth', $scope, false));
        $this->assertTrue(CryptoNetworkPolicy::allowsCheckout($method));
        config(['crypto-mainnet.approvals' => [$pin]]);
        $this->assertTrue(CryptoNetworkPolicy::allowsCheckout($method));
        config(['crypto-mainnet.checkout' => []]);
        SystemConfig::set('crypto.mainnet_checkout_enabled', false);
        $this->artisan('wallet:preflight', $args)->expectsOutputToContain('仅检查归集')->assertSuccessful();
        config(['crypto-mainnet.checkout' => ['eth']]);
        SystemConfig::set('crypto.mainnet_checkout_enabled', true);
        foreach (['http://wallet.test', 'https://wallet.test:443', 'https://wallet.test.', 'https://wallet.test:70001'] as $invalid) {
            config(['app.url' => $invalid]);
            $this->assertNull(CryptoMainnetRollout::origin());
            $this->assertFalse(CryptoNetworkPolicy::allowsCheckout($method));
        }
        config(['app.url' => 'https://another.example.test']);
        $this->artisan('wallet:preflight --deployed')->expectsOutputToContain('验收范围')->assertFailed();
        $this->assertTrue(CryptoNetworkPolicy::allowsCheckout($method));
        Http::assertNothingSent();
    }
}
