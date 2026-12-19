<?php

namespace App\Console\Commands;

use App\Services\WalletReleaseService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class SyncWalletRelease extends Command
{
    protected $signature = 'wallet:sync {--dry-run : 只检查钱包版本、发行签名和制品大小，不下载或发布安装包}';

    protected $description = '从私有存储同步当前代码版本对应的正式钱包安装包';

    public function handle(WalletReleaseService $releases): int
    {
        try {
            $result = $releases->sync((bool) $this->option('dry-run'));
        } catch (Throwable $e) {
            // OSS errors can contain private object URLs and request signatures.
            Log::warning('钱包同步未通过，未切换发布版本。', ['exception' => $e::class]);
            $this->error('钱包同步失败，保留原版本。请检查版本号、制品、公钥、签名和存储权限。');

            return self::FAILURE;
        }

        $message = match ($result['status']) {
            'disabled' => '未配置发布公钥或仍为验收版本，跳过发布。',
            'pending' => '尚未收到全部平台的正式签名，保留原版本，等待自动重试。',
            'unchanged' => '已发布，无需更新。',
            'older' => '低于已发布版本，禁止自动降级。',
            'busy' => '已有发布任务运行，跳过本次同步。',
            'deferred' => '站点维护中或代码版本已变化，等待自动重试。',
            'ready' => '发布预检通过。',
            'published' => '全部平台已验签并自动发布。',
        };
        $this->info("SSCPay Wallet {$result['version']} ".$message);

        return self::SUCCESS;
    }
}
