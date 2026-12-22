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
        {--method= : 指定支付方式。平台钱包可省略商户，商户自有钱包和手填 BTC xpub 需指定商户}
        {--probe : 只读访问节点，核对网络、最新区块和最终性}
        {--deployed : 检查已开启的平台钱包收款及归集、商户自有钱包及手填 BTC}
        {--verify-archives : 验收归集时额外核对本地三平台安装包摘要}';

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
            || ($scoped && ($env !== 'mainnet' || ! $asset || ($merchant !== null && ! preg_match('/^[1-9][0-9]{0,17}$/D', (string) $merchant))
                || ! preg_match('/^[1-9][0-9]{0,17}$/D', (string) $method)))) {
            $this->error('无效的网络、资产或商户渠道组合。');

            return self::INVALID;
        }

        if (! in_array(config('app.wallet_base_url'), [null, ''], true) && CryptoMainnetRollout::walletOrigin() === null) {
            $this->error('请检查 WALLET_BASE_URL 是否为有效的 HTTPS 站点根地址，并确认 PHP 已启用 Sodium。');

            return self::FAILURE;
        }

        try {
            $xpubScopes = config('crypto-mainnet.btc_xpub_scopes', []);
            $channel = $merchant !== null ? PaymentMethod::query()->forMerchant((int) $merchant)->find((int) $method) : null;
            $bound = $channel?->hasWalletBinding();
            $platform = $scoped && ($merchant === null || ($bound && $channel->isSystemLevel()));
            $active = $env === 'mainnet' && ! $scoped ? CryptoMainnetRollout::activeWalletAssets() : [];
            if ($platform || $bound) {
                $active[$platform ? 'shared' : 'merchant'][$asset] = true;
            }
            $shared = $active['shared'] ?? [];
            $platformSweeps = $shared ? array_intersect_key(CryptoNetworkPolicy::platformSweepRequests(), $shared) : [];
            // Only check merchant evidence for a shared asset if a merchant also has its own wallet for it.
            $checkMerchants = ! $shared || ! empty($active['merchant']);
            $platformOnly = array_keys(array_diff_key($shared, $active['merchant'] ?? []));
            $checkout = $checkMerchants ? config('crypto-mainnet.checkout') : [];
            $sweep = $checkMerchants ? array_diff(config('crypto-mainnet.sweep'), $platformOnly) : [];
            $auto = $checkMerchants ? array_diff(config('crypto-mainnet.automatic'), $platformOnly) : [];
            if ($deployed && (array_diff([...$checkout, ...$sweep], $assets) || array_diff($auto, $sweep))) {
                $this->error('主网资产名单无效，自动归集还需同资产的归集许可。');

                return self::FAILURE;
            }
            $walletCheckouts = $this->checkoutChecks($active, $checkout, $deployed);
            if ($deployed && ! $sweep && ! $xpubScopes && ! $walletCheckouts && ! $platformSweeps) {
                $this->info('主网未申请开放，保持只读。');

                return self::SUCCESS;
            }
            if ($env === 'mainnet' && WalletReleaseService::activeChannel() !== 'main') {
                $this->error('当前钱包发布渠道禁止主网收款和归集。');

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
                $wallets = $walletCheckouts[$slug] ?? [];
                $autoRequested = in_array($slug, $auto, true);
                $merchantSweep = $autoRequested || in_array($slug, $sweep, true);
                $platformSweep = isset($platformSweeps[$slug]);
                $sweepRequested = $merchantSweep || $platformSweep;
                if ($deployed && ! $sweepRequested && ! $checkXpub && ! $wallets) {
                    continue;
                }

                [$network, $symbol] = explode(':', $pair);
                $checks = ['链参数' => CryptoNetworkPolicy::validVerification($network)];
                $approvalChecks = [];
                $listed = in_array($slug, $checkout, true);
                $checkCheckout = $env === 'testnet' || ! $sweepRequested || in_array(true, $wallets, true)
                    || ($listed && isset($active['merchant'][$slug]));
                if ($checkCheckout || $checkXpub) {
                    $checks['订阅凭据及回调配置'] = $provider;
                    $checks['收款服务'] = CryptoCheckoutGuard::enabled();
                }
                $checkWallet = $env === 'mainnet' && (! $checkXpub || (! $scoped && ($sweepRequested || $wallets)));
                if ($checkWallet) {
                    $scope = null;
                    if ($platform) {
                        $merchantId = $merchant === null ? null : (int) $merchant;
                        if (! CryptoMainnetRollout::platformChannelReady((int) $method, $slug, $merchantId, sweep: false)) {
                            $this->error('请检查 HTTPS 站点、平台钱包渠道、归属人和商户分配。仅平台统一钱包可省略商户。');

                            return self::FAILURE;
                        }
                    } elseif ($scoped) {
                        $scope = CryptoMainnetRollout::currentScope((int) $merchant, (int) $method, $slug, false);
                        if ($scope === null) {
                            $this->error('请检查 HTTPS 站点、渠道绑定、归属人权限和商户分配。仅平台统一钱包可省略商户。');

                            return self::FAILURE;
                        }
                        $this->line('scopeRef='.$scope);
                        $this->line('scopeDigest='.explode('.', $scope)[2]);
                        if ($checkCheckout) {
                            $checks['指定渠道'] = CryptoMainnetRollout::currentScope((int) $merchant, (int) $method, $slug, true) === $scope;
                        }
                    }
                    if ($platformSweep) {
                        $platformSigned ??= CryptoMainnetRollout::platformReleaseReady((bool) $this->option('verify-archives'));
                        $approvalChecks['钱包正式版三平台验签'] = $platformSigned;
                        if ($platform) {
                            $approvalChecks['渠道归属人权限或暂停状态'] = CryptoMainnetRollout::platformChannelReady((int) $method, $slug, $merchantId);
                        }
                        $approvalChecks['平台钱包主网归集'] = CryptoNetworkPolicy::allowsSweep($network, $symbol, false, channel: true);
                        if ($platformSweeps[$slug]) {
                            $approvalChecks['平台钱包自动归集'] = CryptoNetworkPolicy::allowsSweep($network, $symbol, true, channel: true);
                        }
                    }
                    if ($merchantSweep) {
                        $signed ??= $this->signedRelease($releases);
                        $approvalChecks['钱包三平台发行'] = $signed;
                        $approvalChecks['钱包验收范围'] = $scope === null
                            ? CryptoMainnetRollout::hasApproval($slug, $autoRequested, $listed)
                            : CryptoMainnetRollout::approved($slug, $scope, $autoRequested);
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
                    $ok = $this->reportChecks($label.' · 手填 xpub 仅收款', $checks + [
                        '手填 xpub 收款授权范围' => $this->checkBitcoinXpub($xpubScopes, $scoped ? (int) $merchant : null, $scoped ? (int) $method : null),
                        '主网收款总开关及 BTC 开关' => CryptoNetworkPolicy::bitcoinXpubEnabled(),
                    ]) && $ok;
                    if (! $checkWallet) {
                        continue;
                    }
                }
                if ($checkWallet && $checkCheckout && ! $wallets) {
                    $checks['钱包主网收款'] = CryptoMainnetRollout::origin() !== null && CryptoNetworkPolicy::checkoutEnabled($slug);
                } elseif ($wallets && $checkCheckout) {
                    foreach ($wallets as $mode => $enabled) {
                        $ok = $this->reportChecks($label.' · '.$mode, $checks + [
                            '钱包主网收款' => CryptoMainnetRollout::origin() !== null && $enabled,
                        ]) && $ok;
                    }
                    if ($approvalChecks === []) {
                        continue;
                    }
                    $label .= ' · 归集验收';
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

    /**
     * One asset may be active in both modes, but only merchant-owned wallets follow the deployment list.
     *
     * @param  array<string,array<string,true>>  $active
     * @param  list<string>  $checkout
     * @return array<string,array<string,bool>>
     */
    private function checkoutChecks(array $active, array $checkout, bool $deployed): array
    {
        $checks = [];
        foreach (['merchant' => '商户自有钱包仅收款', 'shared' => '平台钱包后台收款'] as $mode => $label) {
            foreach (array_keys($active[$mode] ?? []) as $slug) {
                $enabled = CryptoNetworkPolicy::checkoutEnabled($slug, merchantOwned: $mode === 'merchant');
                if (! $deployed || $enabled || ($mode === 'merchant' && in_array($slug, $checkout, true))) {
                    $checks[$slug][$label] = $enabled;
                }
            }
        }

        return $checks;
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
