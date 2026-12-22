<?php

namespace Tests\Feature;

use App\Models\Merchant;
use App\Models\PaymentMethod;
use App\Models\PaymentMethodConfigMap;
use App\Models\SystemConfig;
use App\Models\User;
use App\Services\WalletReleaseService;
use App\Support\BitcoinXpubCheckout;
use App\Support\CryptoMainnetRollout;
use App\Support\CryptoNetworkPolicy;
use App\Support\CryptoPublicKey;
use Database\Factories\CryptoPublicAccountFactory;
use Database\Seeders\CryptoPaymentTemplatesSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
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
        $this->artisan('wallet:preflight --asset=btc --method=0')->assertExitCode(2);
        $this->artisan('wallet:preflight --asset=btc --method=1 --deployed')->assertExitCode(2);
        $this->artisan('wallet:preflight --asset=btc --method=1 --environment=testnet')->assertExitCode(2);
        config(['crypto-mainnet.checkout' => ['eth']]);
        $this->artisan('wallet:preflight --deployed --verify-archives')->expectsOutputToContain('保持只读')->assertSuccessful();
        config(['crypto-mainnet.checkout' => [], 'crypto-mainnet.automatic' => ['eth']]);
        $this->assertTrue($event->filtersPass($this->app));
        $this->artisan('wallet:preflight --deployed')->assertFailed();
        config(['crypto-mainnet.sweep' => ['eth']]);
        $this->artisan('wallet:preflight --deployed')->expectsOutputToContain('三平台发行')->assertFailed();
        $this->assertFalse(CryptoNetworkPolicy::allowsSweep('ethereum-mainnet', 'ETH', true));
        $this->assertSame('false', SystemConfig::get('crypto.mainnet_sweep_enabled'));
        Http::assertNothingSent();
    }

    public function test_preflight_reports_an_invalid_wallet_base_url_even_before_mainnet_is_enabled(): void
    {
        config(['app.url' => 'https://pay.example.test', 'app.wallet_base_url' => 'https://api.example.test/wallet/v1']);
        $this->artisan('wallet:preflight --deployed')->expectsOutputToContain('WALLET_BASE_URL')->assertFailed();
    }

    public function test_bitcoin_xpub_preflight_prints_the_required_scope_and_rechecks_it_without_wallet_archives(): void
    {
        Http::preventStrayRequests();
        $method = $this->unboundBitcoinMethod();
        $args = ['--asset' => 'btc', '--merchant' => $this->merchant->id, '--method' => $method->id];
        $scope = BitcoinXpubCheckout::scope($this->merchant->id, $method->id);
        $this->assertNotNull($scope);
        $this->artisan('wallet:preflight', ['--asset' => 'btc', '--method' => $method->id])
            ->doesntExpectOutputToContain('SSCPAY_MAINNET_BTC_XPUB_SCOPES=')->assertFailed();
        $this->artisan('wallet:preflight', $args)
            ->expectsOutput('SSCPAY_MAINNET_BTC_XPUB_SCOPES='.$scope)
            ->doesntExpectOutputToContain(substr($method->config['extended_public_key'], 0, 12))
            ->assertFailed();
        $this->artisan('wallet:preflight', ['--merchant' => $this->merchant->id + 1] + $args)
            ->doesntExpectOutputToContain('SSCPAY_MAINNET_BTC_XPUB_SCOPES=')
            ->assertFailed();

        config(['crypto-mainnet.btc_xpub_scopes' => [$scope], 'app.wallet_base_url' => 'https://api.example.test']);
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
        $this->artisan('wallet:preflight --deployed')->expectsOutputToContain('手填 xpub 仅收款 · 配置核对通过')
            ->doesntExpectOutputToContain('三平台发行')->assertSuccessful();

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

        $this->artisan('wallet:preflight', ['--asset' => 'btc', '--method' => $method->id])
            ->doesntExpectOutputToContain('scopeRef=')->assertFailed();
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

    public function test_platform_wallet_is_checked_without_deployment_settings_or_release_archives(): void
    {
        Http::preventStrayRequests();
        $method = $this->unboundBitcoinMethod();
        $this->bindPlatformBitcoin($method);
        $this->mock(WalletReleaseService::class)->shouldNotReceive('current');
        $args = ['--asset' => 'btc', '--merchant' => $this->merchant->id, '--method' => $method->id];

        $this->artisan('wallet:preflight --deployed --verify-archives')
            ->expectsOutputToContain('平台钱包后台收款 · 配置核对通过')->assertSuccessful();
        config(['crypto-mainnet.checkout' => ['eth']]);
        $this->artisan('wallet:preflight --deployed')->expectsOutputToContain('平台钱包后台收款 · 配置核对通过')
            ->doesntExpectOutputToContain('ethereum-mainnet')->assertSuccessful();
        $this->artisan('wallet:preflight', $args)->doesntExpectOutputToContain('scopeRef=')
            ->expectsOutputToContain('平台钱包后台收款 · 配置核对通过')->assertSuccessful();
        SystemConfig::set('crypto.mainnet_checkout.btc', false);
        $this->artisan('wallet:preflight', $args)->expectsOutputToContain('未通过 钱包主网收款')->assertFailed();
        SystemConfig::set('crypto.mainnet_checkout.btc', true);
        config(['crypto-mainnet.checkout' => []]);
        SystemConfig::set('crypto.history_enabled', false);
        $this->artisan('wallet:preflight --deployed')->expectsOutputToContain('平台钱包后台收款 · 未通过 收款服务')->assertFailed();
        SystemConfig::set('crypto.history_enabled', true);
        $method->assignedMerchants()->detach($this->merchant->id);
        $this->artisan('wallet:preflight', $args)->doesntExpectOutputToContain('scopeRef=')->assertFailed();
        Http::assertNothingSent();
    }

    public function test_platform_checkout_remains_available_if_the_release_or_archive_verification_fails(): void
    {
        Http::preventStrayRequests();
        $method = $this->unboundBitcoinMethod();
        $this->bindPlatformBitcoin($method);
        $args = ['--asset' => 'btc', '--merchant' => $this->merchant->id, '--method' => $method->id];
        $this->setCryptoSettings(['crypto.mainnet_sweep_enabled' => true, 'crypto.mainnet_sweep.btc' => true]);

        $this->artisan('wallet:preflight', $args)->expectsOutputToContain('平台钱包后台收款 · 配置核对通过')
            ->expectsOutputToContain('归集验收 · 未通过 钱包正式版三平台验签')->assertFailed();
        $this->mockPlatformWalletRelease();
        $this->artisan('wallet:preflight', $args)->doesntExpectOutputToContain('scopeRef=')
            ->expectsOutputToContain('归集验收 · 配置核对通过')->assertSuccessful();
        $this->mock(WalletReleaseService::class)->shouldReceive('current')->with(true)->once()->andReturnNull();
        $this->artisan('wallet:preflight --deployed --verify-archives')->expectsOutputToContain('平台钱包后台收款 · 配置核对通过')
            ->expectsOutputToContain('归集验收 · 未通过 钱包正式版三平台验签')->assertFailed();
        $this->assertTrue(CryptoNetworkPolicy::allowsCheckout($method, $this->merchant->id));
        Http::assertNothingSent();
    }

    public function test_platform_sweeps_use_live_switches_and_ignore_merchant_deployment_records(): void
    {
        Http::preventStrayRequests();
        $method = $this->unboundBitcoinMethod();
        $this->bindPlatformBitcoin($method);
        $this->mockPlatformWalletRelease();
        $scope = 'channel.'.$method->id.'.'.hash('sha256', 'previous scope');
        $pin = implode(':', ['v1', '0.9.5', 'btc', $scope, hash('sha256', 'mocked wallet release'), hash('sha256', 'testnet'), hash('sha256', 'canary')]);
        config(['crypto-mainnet.sweep' => ['btc'], 'crypto-mainnet.automatic' => ['btc'], 'crypto-mainnet.approvals' => [$pin]]);
        $this->assertFalse(CryptoMainnetRollout::approved('btc', $scope, false));
        $this->assertFalse(CryptoNetworkPolicy::allowsSweep('bitcoin-mainnet', 'BTC', false, channel: true));
        SystemConfig::set('crypto.mainnet_sweep_enabled', true);
        $this->assertFalse(CryptoNetworkPolicy::allowsSweep('bitcoin-mainnet', 'BTC', false, channel: true));
        SystemConfig::set('crypto.mainnet_sweep.btc', true);
        $this->assertTrue(CryptoNetworkPolicy::allowsSweep('bitcoin-mainnet', 'BTC', false, channel: true));
        $this->assertFalse(CryptoNetworkPolicy::allowsSweep('bitcoin-mainnet', 'BTC', true, channel: true));
        $this->artisan('wallet:preflight --deployed')->expectsOutputToContain('归集验收 · 配置核对通过')->assertSuccessful();
        config(['crypto-mainnet.sweep' => [], 'crypto-mainnet.automatic' => [], 'crypto-mainnet.approvals' => []]);
        SystemConfig::set('crypto.mainnet_platform_automatic_enabled', true);
        $this->assertTrue(CryptoNetworkPolicy::allowsSweep('bitcoin-mainnet', 'BTC', true, channel: true));
        $this->assertFalse(CryptoNetworkPolicy::allowsSweep('bitcoin-mainnet', 'BTC', true));
        SystemConfig::set('crypto.mainnet_checkout_enabled', false);
        $event = collect(app(Schedule::class)->events())->sole(fn ($task): bool => str_contains($task->command ?? '', 'wallet:preflight'));
        $this->assertTrue($event->filtersPass($this->app));
        $this->artisan('wallet:preflight --deployed')->expectsOutputToContain('仅检查归集 · 配置核对通过')->assertSuccessful();
        SystemConfig::set('crypto.sweep_paused', true);
        $this->assertFalse(CryptoNetworkPolicy::allowsSweep('bitcoin-mainnet', 'BTC', true, channel: true));
        $this->artisan('wallet:preflight --deployed')->expectsOutputToContain('未通过 平台钱包主网归集、平台钱包自动归集')->assertFailed();
        Http::assertNothingSent();
    }

    public function test_platform_channel_preflight_covers_new_assignments_without_a_deployment_pin(): void
    {
        Http::preventStrayRequests();
        $method = $this->unboundBitcoinMethod();
        $this->bindPlatformBitcoin($method);
        $method->assignedMerchants()->detach($this->merchant->id);
        $args = ['--asset' => 'btc', '--method' => $method->id];
        $this->artisan('wallet:preflight', $args)->doesntExpectOutputToContain('scopeRef=')
            ->doesntExpectOutputToContain($method->config['extended_public_key'])->assertSuccessful();
        $this->artisan('wallet:preflight', ['--asset' => 'eth'] + $args)->doesntExpectOutputToContain('scopeRef=')->assertFailed();

        $this->mockPlatformWalletRelease();
        $this->setCryptoSettings(['crypto.mainnet_sweep_enabled' => true, 'crypto.mainnet_sweep.btc' => true,
            'crypto.mainnet_platform_automatic_enabled' => true]);
        $this->artisan('wallet:preflight --deployed --verify-archives')->assertSuccessful();
        $this->artisan('wallet:preflight', $args)->expectsOutputToContain('归集验收 · 配置核对通过')->assertSuccessful();
        $other = Merchant::create(['name' => 'New merchant', 'status' => true]);
        $method->assignedMerchants()->attach([$this->merchant->id, $other->id]);
        foreach ([$this->merchant, $other] as $merchant) {
            $this->artisan('wallet:preflight', ['--merchant' => $merchant->id] + $args)
                ->doesntExpectOutputToContain('scopeRef=')->expectsOutputToContain('归集验收 · 配置核对通过')->assertSuccessful();
        }
        $other->update(['status' => false]);
        $this->artisan('wallet:preflight', ['--merchant' => $other->id] + $args)->assertFailed();
        $this->artisan('wallet:preflight --deployed')->assertSuccessful();
        $this->assertSame([], config('crypto-mainnet.approvals'));
        Http::assertNothingSent();
    }

    public function test_platform_preflight_rejects_inactive_owners_changed_templates_invalid_sites_and_paused_channels(): void
    {
        Http::preventStrayRequests();
        $method = $this->unboundBitcoinMethod();
        $this->bindPlatformBitcoin($method);
        $this->mockPlatformWalletRelease();
        $this->setCryptoSettings(['crypto.mainnet_sweep_enabled' => true, 'crypto.mainnet_sweep.btc' => true]);
        $args = ['--asset' => 'btc', '--method' => $method->id];
        config(['app.url' => 'http://pay.example.test']);
        $this->assertFalse(CryptoMainnetRollout::platformReleaseReady());
        $this->artisan('wallet:preflight', $args)->assertFailed();
        config(['app.url' => 'https://pay.example.test']);
        $method->configMap->update(['is_active' => false]);
        $this->artisan('wallet:preflight', $args)->assertFailed();
        $method->configMap->update(['is_active' => true]);
        $method->owner->update(['status' => false]);
        $this->artisan('wallet:preflight', $args)->assertFailed();
        $method->owner->update(['status' => true]);
        $this->artisan('wallet:preflight', $args)->assertSuccessful();
        $binding = DB::table('crypto_wallet_bindings')->where('payment_method_id', $method->id);
        $binding->update(['sweep_paused_at' => now()]);
        $this->artisan('wallet:preflight', $args)->expectsOutputToContain('平台钱包后台收款 · 配置核对通过')
            ->expectsOutputToContain('归集验收 · 未通过 渠道归属人权限或暂停状态')->assertFailed();
        $binding->update(['sweep_paused_at' => null]);
        $replacement = User::factory()->create(['is_super_admin' => true, 'status' => true]);
        DB::table('payment_methods')->where('id', $method->id)->update(['owner_id' => $replacement->id]);
        $this->artisan('wallet:preflight', $args)->assertFailed();
        Http::assertNothingSent();
    }

    public function test_platform_sweeps_require_all_three_current_main_release_archives_at_or_above_095(): void
    {
        Http::preventStrayRequests();
        $method = $this->unboundBitcoinMethod();
        $this->bindPlatformBitcoin($method);
        $this->setCryptoSettings(['crypto.mainnet_sweep_enabled' => true, 'crypto.mainnet_sweep.btc' => true]);
        $this->mockPlatformWalletRelease('0.9.4');
        $this->assertFalse(CryptoMainnetRollout::platformReleaseReady());
        $this->artisan('wallet:preflight --deployed')->expectsOutputToContain('归集验收 · 未通过 钱包正式版三平台验签')->assertFailed();
        $this->mockPlatformWalletRelease();
        $this->assertTrue(CryptoMainnetRollout::platformReleaseReady());
        config(['wallet-release.channel' => 'dev', 'wallet-release.branch' => 'dev']);
        $this->assertFalse(CryptoMainnetRollout::platformReleaseReady());
        $this->assertFalse(CryptoNetworkPolicy::allowsSweep('bitcoin-mainnet', 'BTC', false, channel: true));
        config(['wallet-release.channel' => 'main', 'wallet-release.branch' => 'main']);
        $release = app(WalletReleaseService::class)->current();
        array_pop($release['platforms']);
        $this->mock(WalletReleaseService::class)->shouldReceive('current')->andReturn($release);
        $this->assertFalse(CryptoMainnetRollout::platformReleaseReady());
        Http::assertNothingSent();
    }

    public function test_platform_release_requires_authorized_channel_device_and_actual_order_merchant(): void
    {
        Http::preventStrayRequests();
        $method = $this->unboundBitcoinMethod();
        $this->bindPlatformBitcoin($method);
        $this->mockPlatformWalletRelease();
        $binding = [
            'environment' => 'mainnet', 'network' => 'bitcoin-mainnet', 'asset' => 'BTC',
            'merchant_id' => (string) $this->merchant->id, 'method_id' => (string) $method->id, 'version' => 1,
            'owner' => 'user:'.$method->owner_id,
            'source_fingerprint' => CryptoPublicKey::fingerprint('bitcoin', $method->config['extended_public_key']),
        ];

        $this->assertTrue(CryptoMainnetRollout::allowsBinding($binding, true, true));
        $this->assertFalse(CryptoMainnetRollout::allowsBinding($binding, false));
        foreach (['channel', '0', $this->merchant->id.'x'] as $invalid) {
            $this->assertFalse(CryptoMainnetRollout::allowsBinding(['merchant_id' => $invalid] + $binding, false, true));
        }
        $this->assertFalse(CryptoMainnetRollout::allowsBinding(['source_fingerprint' => hash('sha256', 'other')] + $binding, true, true));
        $this->assertFalse(CryptoMainnetRollout::allowsBinding(['version' => 2] + $binding, true, true));
        $this->mockPlatformWalletRelease('0.9.4');
        $this->assertFalse(CryptoMainnetRollout::allowsBinding($binding, false, true));
        $this->mockPlatformWalletRelease();
        $method->assignedMerchants()->detach($this->merchant->id);
        $this->assertFalse(CryptoMainnetRollout::allowsBinding($binding, false, true));
        Http::assertNothingSent();
    }

    public function test_receipts_survive_loss_of_the_channel_owners_sweep_permission(): void
    {
        Http::preventStrayRequests();
        $method = $this->unboundBitcoinMethod();
        $this->bindPlatformBitcoin($method);
        $this->mockPlatformWalletRelease();
        $this->merchant->update(['owner_id' => $method->owner_id]);
        $method->owner->update(['is_super_admin' => false]);
        $args = ['--asset' => 'btc', '--merchant' => $this->merchant->id, '--method' => $method->id];

        $this->artisan('wallet:preflight', $args)->expectsOutputToContain('平台钱包后台收款 · 配置核对通过')->assertSuccessful();
        $this->setCryptoSettings(['crypto.mainnet_sweep_enabled' => true, 'crypto.mainnet_sweep.btc' => true]);
        $this->artisan('wallet:preflight', $args)->expectsOutputToContain('平台钱包后台收款 · 配置核对通过')
            ->expectsOutputToContain('归集验收 · 未通过 渠道归属人权限或暂停状态')->assertFailed();
        $this->assertFalse(CryptoMainnetRollout::platformChannelReady($method->id, 'btc'));
        Http::assertNothingSent();
    }

    public function test_a_merchant_wallet_for_a_different_asset_does_not_require_approval_for_platform_bitcoin(): void
    {
        Http::preventStrayRequests();
        $platform = $this->unboundBitcoinMethod();
        $own = $platform->replicate(['method_code_uniq']);
        $this->bindPlatformBitcoin($platform);
        $entries = json_decode(file_get_contents(base_path('wallet/test/fixtures/mainnet.json')), true)['entries'];
        $own->method_code = 'own_eth';
        $own->config_map_id = PaymentMethodConfigMap::query()->where('payment_config_tag', 'crypto_ethereum_eth')->sole()->id;
        $own->config = collect($entries)->firstWhere('template_tag', 'crypto_ethereum_eth')['config'];
        $own->saveOrFail();
        $this->enableMainnet($own);
        $this->setCryptoSettings(['crypto-mainnet.sweep' => ['btc'], 'crypto-mainnet.automatic' => ['btc'],
            'crypto-mainnet.approvals' => [], 'crypto.mainnet_sweep_enabled' => true, 'crypto.mainnet_sweep.btc' => true]);
        $this->artisan('wallet:preflight --deployed')->expectsOutputToContain('归集验收 · 配置核对通过')
            ->expectsOutputToContain('商户自有钱包仅收款 · 配置核对通过')->assertSuccessful();
        Http::assertNothingSent();
    }

    public function test_platform_checkout_does_not_hide_other_bitcoin_checkout_or_sweep_restrictions(): void
    {
        Http::preventStrayRequests();
        $own = $this->unboundBitcoinMethod();
        $entries = json_decode(file_get_contents(base_path('wallet/test/fixtures/mainnet.json')), true)['entries'];
        $method = $own->replicate(['method_code_uniq']);
        $method->method_code = 'platform_btc';
        $method->config = collect($entries)->firstWhere('template_tag', 'crypto_bitcoin_btc')['config'];
        $this->bindPlatformBitcoin($method);
        config(['crypto-mainnet.btc_xpub_scopes' => ['invalid']]);

        $this->artisan('wallet:preflight --deployed')->expectsOutputToContain('手填 xpub 仅收款 · 未通过 手填 xpub 收款授权范围')
            ->expectsOutputToContain('平台钱包后台收款 · 配置核对通过')->assertFailed();
        config(['crypto-mainnet.btc_xpub_scopes' => []]);
        $this->enableMainnet($own);
        config(['crypto-mainnet.checkout' => ['eth']]);
        $this->artisan('wallet:preflight --asset=btc')->expectsOutputToContain('商户自有钱包仅收款 · 未通过 钱包主网收款')
            ->expectsOutputToContain('平台钱包后台收款 · 配置核对通过')->assertFailed();

        $this->setCryptoSettings(['crypto-mainnet.checkout' => [], 'crypto-mainnet.sweep' => ['btc'],
            'crypto.mainnet_sweep_enabled' => true, 'crypto.mainnet_sweep.btc' => true]);
        $this->artisan('wallet:preflight --deployed --verify-archives')->expectsOutputToContain('归集验收 · 配置核对通过')->assertSuccessful();
        config(['crypto-mainnet.approvals' => []]);
        $this->artisan('wallet:preflight --deployed')->expectsOutputToContain('归集验收 · 未通过 钱包验收范围')->assertFailed();
        $this->artisan('wallet:preflight', ['--asset' => 'btc', '--method' => $method->id])
            ->expectsOutputToContain('归集验收 · 配置核对通过')->assertSuccessful();
        $this->artisan('wallet:preflight', ['--asset' => 'btc', '--method' => $own->id, '--merchant' => $this->merchant->id])
            ->expectsOutputToContain('归集验收 · 未通过 钱包验收范围')->assertFailed();
        Http::assertNothingSent();
    }

    private function bindPlatformBitcoin(PaymentMethod $method): void
    {
        $owner = User::factory()->create(['is_super_admin' => true, 'status' => true]);
        $method->forceFill(['merchant_id' => null, 'owner_id' => $owner->id])->saveOrFail();
        $method->assignedMerchants()->attach($this->merchant->id);
        $config = $method->config;
        ksort($config);
        DB::table('crypto_wallet_bindings')->insert([
            'payment_method_id' => $method->id, 'config_map_id' => $method->config_map_id,
            'ownership_scope' => 'user:'.$owner->id, 'environment' => 'mainnet',
            'template_tag' => 'crypto_bitcoin_btc', 'path' => "m/84'/0'/0'/0", 'script' => 'p2wpkh',
            'source_fingerprint' => CryptoPublicKey::fingerprint('bitcoin', $config['extended_public_key']),
            'config_hash' => hash('sha256', json_encode($config, JSON_THROW_ON_ERROR)),
            'created_by' => $owner->id, 'created_at' => now(), 'binding_version' => 1,
        ]);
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
            'wallet-release.channel' => 'main', 'wallet-release.branch' => 'main',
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
        config(['wallet-release.channel' => 'main', 'wallet-release.branch' => 'dev']);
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
        config(['app.wallet_base_url' => 'https://api.example.test']);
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
        foreach ([$pin.':extra', str_replace('0.9.5', '0.9.1', $pin), str_replace(hash('sha256', 'mocked wallet release'), hash('sha256', 'other'), $pin)] as $invalid) {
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
