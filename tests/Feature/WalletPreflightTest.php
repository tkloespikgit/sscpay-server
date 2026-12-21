<?php

namespace Tests\Feature;

use App\Models\PaymentMethod;
use App\Models\SystemConfig;
use App\Support\CryptoMainnetRollout;
use App\Support\CryptoNetworkPolicy;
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
        config(['crypto-mainnet.checkout' => [], 'crypto-mainnet.sweep' => [], 'crypto-mainnet.automatic' => []]);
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
            $this->assertFalse(CryptoNetworkPolicy::allowsCheckout($method));
        }
        config(['crypto-mainnet.approvals' => [$pin, $pin]]);
        $this->assertFalse(CryptoNetworkPolicy::allowsCheckout($method));
        config(['crypto-mainnet.approvals' => [$pin]]);
        $this->assertTrue(CryptoNetworkPolicy::allowsCheckout($method));
        config(['crypto-mainnet.checkout' => []]);
        SystemConfig::set('crypto.mainnet_checkout_enabled', false);
        $this->artisan('wallet:preflight', $args)->assertSuccessful();
        config(['crypto-mainnet.checkout' => ['eth']]);
        SystemConfig::set('crypto.mainnet_checkout_enabled', true);
        foreach (['http://wallet.test', 'https://wallet.test:443', 'https://wallet.test.', 'https://wallet.test:70001'] as $invalid) {
            config(['app.url' => $invalid]);
            $this->assertNull(CryptoMainnetRollout::origin());
        }
        config(['app.url' => 'https://another.example.test']);
        $this->artisan('wallet:preflight --deployed')->expectsOutputToContain('验收范围')->assertFailed();
        $this->assertFalse(CryptoNetworkPolicy::allowsCheckout($method));
        Http::assertNothingSent();
    }
}
