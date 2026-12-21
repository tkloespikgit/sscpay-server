<?php

namespace App\Console\Commands;

use App\Models\PaymentMethod;
use App\Services\CryptoBlockHistoryService;
use App\Services\CryptoWalletPackageService;
use App\Services\WalletReleaseService;
use App\Support\BitcoinXpubCheckout;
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
        {--method= : 核对指定支付方式，手填 BTC xpub 渠道会显示仅收款授权配置}
        {--probe : 只读访问节点，核对网络、最新区块和最终性}
        {--deployed : 检查已开放的商户自有钱包收款及部署申请的资产}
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
            $xpubScopes = config('crypto-mainnet.btc_xpub_scopes', []);
            $channel = $scoped ? PaymentMethod::query()->forMerchant((int) $merchant)->find((int) $method) : null;
            $bound = $channel?->hasWalletBinding();
            $active = $env === 'mainnet' && ! $scoped ? CryptoMainnetRollout::activeWalletAssets() : [];
            $merchantAssets = $active['merchant'] ?? [];
            if ($deployed) {
                $merchantAssets = array_filter($merchantAssets, fn (string $slug): bool => in_array($slug, $checkout, true)
                    || CryptoNetworkPolicy::checkoutEnabled($slug, true), ARRAY_FILTER_USE_KEY);
            }
            if ($deployed && ! $requested && ! $xpubScopes && ! $merchantAssets) {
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
            $provider = CryptoNetworkPolicy::providerReady($env);
            $ok = true;
            $nodes = [];
            foreach ($assets as $pair => $slug) {
                if ($asset && $asset !== $slug) {
                    continue;
                }
                $checkXpub = $pair === 'bitcoin-mainnet:BTC' && ($scoped ? $bound === false : $xpubScopes !== []);
                $merchantWallet = $scoped ? $bound && ! $channel->isSystemLevel() : isset($merchantAssets[$slug]);
                $walletRequested = in_array($slug, $requested, true);
                if ($deployed && ! $walletRequested && ! $checkXpub && ! $merchantWallet) {
                    continue;
                }

                [$network, $symbol] = explode(':', $pair);
                $checks = ['链参数' => CryptoNetworkPolicy::validVerification($network)];
                $approvalChecks = [];
                $listed = in_array($slug, $checkout, true);
                $sharedCheckout = ! $scoped && $listed && isset($active['shared'][$slug]);
                $checkCheckout = $env === 'testnet' || $listed || ! $walletRequested
                    || ($merchantWallet && CryptoNetworkPolicy::checkoutEnabled($slug, true));
                if ($checkCheckout || $checkXpub) {
                    $checks['订阅凭据及回调配置'] = $provider;
                    $checks['收款服务'] = CryptoCheckoutGuard::enabled();
                }
                if ($checkXpub) {
                    $checks['手填 xpub 收款授权范围'] = $this->checkBitcoinXpub($xpubScopes, $scoped ? (int) $merchant : null, $scoped ? (int) $method : null);
                    $checks['主网收款总开关及 BTC 开关'] = CryptoNetworkPolicy::bitcoinXpubEnabled();
                }
                $checkWallet = $env === 'mainnet' && (! $checkXpub || (! $scoped && ($walletRequested || $merchantWallet)));
                if ($checkWallet) {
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
                    $sweepRequested = in_array($slug, $sweep, true) || $autoRequested;
                    if (! $merchantWallet || $sharedCheckout || $sweepRequested) {
                        $signed ??= $this->signedRelease($releases);
                        $approvalChecks['钱包三平台发行'] = $signed;
                        $approvalChecks['钱包验收范围'] = $scope !== null ? CryptoMainnetRollout::approved($slug, $scope, $autoRequested)
                            : CryptoMainnetRollout::hasApproval($slug, $autoRequested, $listed, $sharedCheckout);
                    }
                    if ($checkCheckout) {
                        $checks['钱包主网收款'] = CryptoMainnetRollout::origin() !== null
                            && CryptoNetworkPolicy::checkoutEnabled($slug, $merchantWallet);
                    }
                    if ($sweepRequested) {
                        $approvalChecks['主网归集'] = CryptoNetworkPolicy::allowsSweep($network, $symbol, false);
                    }
                    if ($autoRequested) {
                        $approvalChecks['自动归集许可'] = CryptoNetworkPolicy::allowsSweep($network, $symbol, true);
                    }
                } elseif ($env === 'testnet') {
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
                $label = $slug.' · '.$network;
                if ($checkXpub) {
                    $label .= $checkWallet ? ' · 手填 xpub 收款及 SSCPay Wallet' : ' · 手填 xpub 仅收款';
                } elseif ($merchantWallet && $checkCheckout) {
                    $ok = $this->reportChecks($label.' · 商户自有钱包仅收款', $checks) && $ok;
                    if ($approvalChecks === []) {
                        continue;
                    }
                    $label .= match (true) {
                        $sharedCheckout && $sweepRequested => ' · 系统级钱包及归集验收',
                        $sharedCheckout => ' · 系统级钱包验收',
                        default => ' · 归集验收',
                    };
                    $checks = [];
                } elseif ($checkWallet && ! $checkCheckout) {
                    $label .= ' · 仅检查归集';
                }
                $ok = $this->reportChecks($label, $checks + $approvalChecks) && $ok;
            }
            $this->line('检查不授予签名权限。真实到账、独立复核及本机授权须另行核实。');

            return $ok ? self::SUCCESS : self::FAILURE;
        } catch (Throwable) {
            $this->error('预检失败，请核对部署、密钥配置、网络和数据库。未更改开关。');

            return self::FAILURE;
        }
    }

    /** @param array<string, bool> $checks */
    private function reportChecks(string $label, array $checks): bool
    {
        $failed = array_keys(array_filter($checks, fn (bool $pass): bool => ! $pass));
        $this->line($label.' · '.($failed ? '未通过 '.implode('、', $failed) : '配置核对通过'));

        return $failed === [];
    }

    private function signedRelease(WalletReleaseService $releases): bool
    {
        $release = $releases->current((bool) $this->option('verify-archives'));

        return $release && ! array_diff_key(WalletReleaseManifest::PLATFORMS, $release['platforms']);
    }

    /** @param list<string> $scopes */
    private function checkBitcoinXpub(array $scopes, ?int $merchant, ?int $method): bool
    {
        if ($merchant !== null && $method !== null) {
            $scope = BitcoinXpubCheckout::scope($merchant, $method);
            if ($scope === null) {
                $this->error('请检查 HTTPS 站点、商户授权、BTC 主网渠道和模板启用状态、恢复地址与公钥来源冲突。');

                return false;
            }
            $this->line('SSCPAY_MAINNET_BTC_XPUB_SCOPES='.$scope);

            return in_array($scope, $scopes, true);
        }
        foreach ($scopes as $index => $scope) {
            if (! preg_match('/^([1-9][0-9]{0,17})\.([1-9][0-9]{0,17})\.[0-9a-f]{64}$/D', $scope, $matches)
                || BitcoinXpubCheckout::scope((int) $matches[1], (int) $matches[2]) !== $scope) {
                $this->error('SSCPAY_MAINNET_BTC_XPUB_SCOPES 第 '.($index + 1).' 项无效或已变更。');

                return false;
            }
        }

        return $scopes !== [];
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
