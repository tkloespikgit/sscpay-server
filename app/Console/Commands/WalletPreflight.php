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
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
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

    public function handle(CryptoBlockHistoryService $blocks): int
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
            $channel = $merchant !== null ? PaymentMethod::query()->forMerchant((int) $merchant)->find((int) $method) : null;
            $bound = $channel?->hasWalletBinding();
            $platform = $scoped && ($merchant === null || ($bound && $channel->isSystemLevel()));
            $active = $env === 'mainnet' && ! $scoped ? CryptoMainnetRollout::activeWalletAssets() : [];
            $xpub = $env === 'mainnet' && ($scoped ? $bound === false && $asset === 'btc'
                : DB::table('crypto_btc_xpub_authorizations')->whereNull('revoked_at')->exists());
            if ($scoped && ! $xpub) {
                $merchantId = $merchant === null ? null : (int) $merchant;
                $ready = $platform
                    ? CryptoMainnetRollout::platformChannelReady((int) $method, $asset, $merchantId, sweep: false)
                    : CryptoMainnetRollout::merchantReady((int) $method, $asset, $merchantId, sweep: false);
                if (! $ready) {
                    $this->error('请检查 HTTPS 站点、渠道绑定、归属人和商户分配。仅平台统一钱包可省略商户。');

                    return self::FAILURE;
                }
                $active[$platform ? 'shared' : 'merchant'][$asset] = true;
            }
            $sweeps = array_intersect_key(CryptoNetworkPolicy::sweepRequests(), ($active['shared'] ?? []) + ($active['merchant'] ?? []));
            $walletCheckouts = $this->checkoutChecks($active, $deployed);
            if ($deployed && ! $sweeps && ! $xpub && ! $walletCheckouts) {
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
            $signed = [];
            foreach ($assets as $pair => $slug) {
                if ($asset && $asset !== $slug) {
                    continue;
                }
                $checkXpub = $pair === 'bitcoin-mainnet:BTC' && $xpub;
                $wallets = $walletCheckouts[$slug] ?? [];
                $sweepRequested = isset($sweeps[$slug]);
                if ($deployed && ! $sweepRequested && ! $checkXpub && ! $wallets) {
                    continue;
                }

                [$network, $symbol] = explode(':', $pair);
                $checks = ['链参数' => CryptoNetworkPolicy::validVerification($network)];
                $approvalChecks = [];
                $checkCheckout = ! $sweepRequested || in_array(true, $wallets, true);
                if ($checkCheckout || $checkXpub) {
                    $checks['订阅凭据及回调配置'] = $provider;
                    $checks['收款服务'] = CryptoCheckoutGuard::enabled();
                }
                $checkWallet = $env === 'mainnet' && (! $checkXpub || (! $scoped && ($sweepRequested || $wallets)));
                if ($sweepRequested) {
                    $merchantOwned = isset($active['merchant'][$slug]);
                    $releaseType = $merchantOwned ? 'merchant' : 'shared';
                    $signed[$releaseType] ??= CryptoMainnetRollout::platformReleaseReady((bool) $this->option('verify-archives'), $merchantOwned);
                    $approvalChecks[$merchantOwned ? '钱包正式版三平台验签（商户归集需 0.11.0 及以上）' : '钱包正式版三平台验签'] = $signed[$releaseType];
                    if ($scoped) {
                        $approvalChecks['渠道归属人权限或暂停状态'] = $platform
                            ? CryptoMainnetRollout::platformChannelReady((int) $method, $slug, $merchantId)
                            : CryptoMainnetRollout::merchantReady((int) $method, $slug, $merchantId);
                    }
                    $approvalChecks['主网归集'] = CryptoNetworkPolicy::allowsSweep($network, $symbol, false);
                    if ($sweeps[$slug]) {
                        $approvalChecks['自动归集'] = CryptoNetworkPolicy::allowsSweep($network, $symbol, true);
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
                        '手填 xpub 收款授权范围' => $this->checkBitcoinXpub($scoped ? (int) $merchant : null, $scoped ? (int) $method : null),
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
     * @param  array<string,array<string,true>>  $active
     * @return array<string,array<string,bool>>
     */
    private function checkoutChecks(array $active, bool $deployed): array
    {
        $checks = [];
        foreach (['merchant' => '商户自有钱包后台收款', 'shared' => '平台钱包后台收款'] as $mode => $label) {
            foreach (array_keys($active[$mode] ?? []) as $slug) {
                $enabled = CryptoNetworkPolicy::checkoutEnabled($slug, merchantOwned: $mode === 'merchant');
                if (! $deployed || $enabled) {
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

    private function checkBitcoinXpub(?int $merchant, ?int $method): bool
    {
        $grants = DB::table('crypto_btc_xpub_authorizations')->whereNull('revoked_at')
            ->when($merchant !== null, fn ($query) => $query->where('merchant_id', $merchant)->where('payment_method_id', $method))
            ->get(['scope', 'merchant_id', 'payment_method_id']);

        return $grants->isNotEmpty() && $grants->every(fn (object $grant): bool => BitcoinXpubCheckout::scope($grant->merchant_id, $grant->payment_method_id) === $grant->scope);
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
