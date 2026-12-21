<?php

namespace App\Console\Commands;

use App\Services\CryptoBlockHistoryService;
use App\Services\CryptoWalletPackageService;
use App\Services\WalletReleaseService;
use App\Support\CryptoCheckoutGuard;
use App\Support\CryptoMainnetRollout;
use App\Support\CryptoNetworkPolicy;
use App\Support\CryptoRuntimeSettings;
use App\Support\WalletReleaseManifest;
use Illuminate\Console\Command;
use Throwable;

class WalletPreflight extends Command
{
    protected $signature = 'wallet:preflight
        {--environment=mainnet : mainnet 或 testnet}
        {--asset= : btc、ltc、eth、usdt_erc20 或 usdt_trc20}
        {--merchant= : 核对指定订单商户，需同时传入渠道}
        {--method= : 核对指定支付方式}
        {--probe : 只读访问节点，核对网络、最新区块和最终性}
        {--deployed : 只检查部署已申请开放的资产}
        {--verify-archives : 额外对本地三平台安装包逐字节验算摘要}';

    protected $description = '只读检查钱包网络、收款与归集放行条件，不创建订阅、签名或修改开关';

    public function handle(WalletReleaseService $releases, CryptoBlockHistoryService $blocks): int
    {
        $env = $this->option('environment');
        $asset = $this->option('asset');
        $merchant = $this->option('merchant');
        $method = $this->option('method');
        $deployed = $this->option('deployed');
        $scoped = $merchant !== null || $method !== null;
        $assets = $env === 'mainnet' ? CryptoNetworkPolicy::MAINNET_ASSETS : CryptoNetworkPolicy::TESTNET_ASSETS;
        if (! in_array($env, ['mainnet', 'testnet'], true) || ($asset !== null && ! in_array($asset, $assets, true))
            || ($deployed && ($env !== 'mainnet' || $asset !== null || $scoped))
            || ($scoped && ($env !== 'mainnet' || ! $asset || ! preg_match('/^[1-9][0-9]{0,17}$/D', (string) $merchant)
                || ! preg_match('/^[1-9][0-9]{0,17}$/D', (string) $method)))) {
            $this->error('无效的网络、资产或商户渠道组合。');

            return self::INVALID;
        }

        try {
            $checkout = config('crypto-mainnet.checkout');
            $sweep = config('crypto-mainnet.sweep');
            $auto = config('crypto-mainnet.automatic');
            $requested = array_unique([...$checkout, ...$sweep, ...$auto]);
            if ($deployed && ! $requested) {
                $this->info('主网未申请开放，保持只读。');

                return self::SUCCESS;
            }
            if ($env === 'mainnet' && WalletReleaseService::activeChannel() !== 'main') {
                $this->error('当前钱包发布渠道禁止主网收款和归集。');

                return self::FAILURE;
            }
            if ($deployed && (array_diff($requested, $assets) || array_diff($auto, $sweep))) {
                $this->error('主网资产名单无效，自动归集还需同资产的归集许可。');

                return self::FAILURE;
            }
            $release = $env === 'mainnet' ? $releases->current((bool) $this->option('verify-archives')) : null;
            $signed = $release && ! array_diff_key(WalletReleaseManifest::PLATFORMS, $release['platforms']);
            $provider = CryptoNetworkPolicy::providerReady($env);
            $ok = true;
            $nodes = [];
            foreach ($assets as $pair => $slug) {
                if (($asset && $asset !== $slug) || ($deployed && ! in_array($slug, $requested, true))) {
                    continue;
                }
                [$network, $symbol] = explode(':', $pair);
                $checks = ['链参数' => CryptoNetworkPolicy::validVerification($network)];
                $checkCheckout = $env === 'testnet' || in_array($slug, $checkout, true) || ! in_array($slug, $requested, true);
                if ($checkCheckout) {
                    $checks['订阅凭据及回调配置'] = $provider;
                    $checks['收款服务'] = CryptoCheckoutGuard::enabled();
                }
                if ($env === 'mainnet') {
                    $checks['三平台发行'] = $signed;
                    $scope = null;
                    if ($scoped) {
                        $scope = CryptoMainnetRollout::currentScope((int) $merchant, (int) $method, $slug, false);
                        if ($scope === null) {
                            $this->error('请检查 HTTPS 站点、保管方和商户渠道绑定。');

                            return self::FAILURE;
                        }
                        $this->line('scopeRef='.$scope);
                        $this->line('scopeDigest='.explode('.', $scope)[2]);
                        if ($checkCheckout) {
                            $checks['指定渠道'] = CryptoMainnetRollout::currentScope((int) $merchant, (int) $method, $slug, true) === $scope;
                        }
                    }
                    $autoRequested = in_array($slug, $auto, true);
                    $checks['验收范围'] = $scope !== null ? CryptoMainnetRollout::approved($slug, $scope, $autoRequested)
                        : CryptoMainnetRollout::hasApproval($slug, $autoRequested, $checkCheckout);
                    if ($checkCheckout) {
                        $checks['主网收款'] = CryptoNetworkPolicy::checkoutEnabled($slug);
                    }
                    if (! in_array($slug, $requested, true) || in_array($slug, $sweep, true)) {
                        $checks['主网归集'] = CryptoNetworkPolicy::allowsSweep($network, $symbol, false);
                    }
                    if ($autoRequested) {
                        $checks['自动归集许可'] = CryptoNetworkPolicy::allowsSweep($network, $symbol, true);
                    }
                } else {
                    $checks['测试网环境'] = CryptoNetworkPolicy::testnet($pair);
                    if ($symbol === 'USDT') {
                        try {
                            app(CryptoWalletPackageService::class)->validateContract($network, (string) CryptoRuntimeSettings::get('test_tokens.'.$network));
                        } catch (Throwable) {
                            $checks['测试合约'] = false;
                        }
                    }
                }
                if ($this->option('probe')) {
                    $nodes[$network] ??= $this->probe($blocks, $network);
                    $checks['节点只读探测'] = $nodes[$network];
                }
                $failed = array_keys(array_filter($checks, fn (bool $pass): bool => ! $pass));
                $this->line($slug.' · '.$network.' · '.($failed ? '未通过 '.implode('、', $failed) : '配置核对通过'));
                $ok = $ok && ! $failed;
            }
            $this->line('检查不授予签名权限。真实到账、独立复核及本机授权须另行核实。');

            return $ok ? self::SUCCESS : self::FAILURE;
        } catch (Throwable) {
            $this->error('预检失败，请核对部署、密钥配置、网络和数据库。未更改开关。');

            return self::FAILURE;
        }
    }

    private function probe(CryptoBlockHistoryService $blocks, string $network): bool
    {
        try {
            $blocks->assertNetwork($network, CryptoNetworkPolicy::GENESIS[$network] ?? CryptoNetworkPolicy::TESTNET_GENESIS[$network] ?? null);
            $head = $blocks->head($network);
            $heights = $blocks->confirmationHeights($network);
            $age = (int) CryptoRuntimeSettings::get('history_max_head_age_seconds');

            return $age > 0 && $age <= 86400 && $head['time']->gte(now()->subSeconds($age))
                && $heights['finalized'] > 0 && $heights['finalized'] <= $heights['tip'] && $heights['tip'] >= $head['height']
                && $blocks->canonicalHash($network, $head['height']) === $head['hash'];
        } catch (Throwable) {
            return false;
        }
    }
}
