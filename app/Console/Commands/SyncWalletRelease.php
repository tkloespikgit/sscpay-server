<?php

namespace App\Console\Commands;

use App\Services\WalletBuildRequest;
use App\Services\WalletReleaseService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class SyncWalletRelease extends Command
{
    protected $signature = 'wallet:sync {--dry-run : 只检查本地版本和配置，不访问 GitHub、发布或清理安装包}';

    protected $description = '同步当前发布渠道的签名钱包安装包，缺包时按配置请求构建';

    public function handle(WalletReleaseService $releases): int
    {
        try {
            $result = $releases->sync((bool) $this->option('dry-run'));
        } catch (Throwable $e) {
            // Network errors may include signed URLs, private object paths or request credentials.
            Log::warning('钱包同步未通过，未切换发布版本。', ['exception' => $e::class]);
            $this->error('钱包同步失败，保留原版本。请检查发布渠道、源码版本、GitHub 制品读取权限、签名、公钥和存储权限。');

            return self::FAILURE;
        }

        $message = match ($result['status']) {
            'disabled' => '未配置发布公钥或仍为验收版本，跳过发布。',
            'download' => '本地尚无目标版本，正式同步时将从 GitHub 下载签名包。',
            'pending' => '尚未取得完整签名包，保留原版本，等待自动重试。',
            'unchanged' => '已发布，无需更新。',
            'older' => '低于已发布版本，禁止自动降级。',
            'busy' => '已有发布任务运行，跳过本次同步。',
            'deferred' => '站点维护中或代码版本已变化，等待自动重试。',
            'ready' => '发布预检通过。',
            'published' => '全部平台已验签并自动发布到本机。',
        };
        if ($result['status'] === 'pending' && ! $this->option('dry-run')) {
            $message .= ' '.app(WalletBuildRequest::class)->request($result['version']);
        }
        $channel = config('wallet-release.channel') === 'dev' ? '测试版' : '正式版';
        $this->info(trim('SSCPay Wallet '.$result['version'])." {$channel} ".$message);

        return self::SUCCESS;
    }
}
