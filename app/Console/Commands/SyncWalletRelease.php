<?php

namespace App\Console\Commands;

use App\Services\WalletReleaseService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class SyncWalletRelease extends Command
{
    protected $signature = 'wallet:sync {--dry-run : 只检查本地版本、配置和签名清单，不发布或清理安装包}';

    protected $description = '核对已发布的钱包版本，同步私有目录中的签名安装包';

    public function handle(WalletReleaseService $releases): int
    {
        try {
            $result = $releases->sync((bool) $this->option('dry-run'));
        } catch (Throwable $e) {
            Log::warning('钱包同步未通过，未切换发布版本。', ['exception' => $e::class]);
            $this->error('钱包同步失败，保留原版本。请检查发布渠道、源码版本、安装包、签名、公钥和存储权限。');

            return self::FAILURE;
        }

        $message = match ($result['status']) {
            'disabled' => '未配置发布公钥或仍为验收版本，跳过发布。',
            'pending' => '等待上传对应版本的完整签名包，保留原版本，等待自动重试。',
            'unchanged' => '已发布，无需更新。',
            'older' => '低于已发布版本，禁止自动降级。',
            'busy' => '已有发布任务运行，跳过本次同步。',
            'deferred' => '站点维护中或代码版本已变化，等待自动重试。',
            'ready' => '发布预检通过。',
            'published' => '全部平台已验签并自动发布到本机。',
        };
        $channel = config('wallet-release.channel') === 'dev' ? '测试版' : '正式版';
        $this->info(trim('SSCPay Wallet '.$result['version'])." {$channel} ".$message);

        return self::SUCCESS;
    }
}
