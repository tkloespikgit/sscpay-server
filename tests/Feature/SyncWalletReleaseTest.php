<?php

namespace Tests\Feature;

use App\Services\WalletArtifactPublisher;
use App\Services\WalletReleaseService;
use App\Support\WalletReleaseManifest;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

class SyncWalletReleaseTest extends TestCase
{
    private string $directory;

    private string $key;

    private FilesystemAdapter $disk;

    private WalletReleaseService $wallet;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->directory = sys_get_temp_dir().'/sscpay-wallet-release-'.Str::uuid();
        File::ensureDirectoryExists($this->directory);
        $keys = sodium_crypto_sign_keypair();
        $this->key = sodium_crypto_sign_secretkey($keys);
        config([
            'wallet-release.package' => $this->directory.'/package.json',
            'wallet-release.directory' => $this->directory.'/releases',
            'wallet-release.public_key' => base64_encode(sodium_crypto_sign_publickey($keys)),
            'wallet-release.channel' => 'main',
            'wallet-release.disk' => 'local',
            'wallet-release.oss' => [],
            'filesystems.disks.oss' => [
                'driver' => 'oss', 'bucket' => 'site-artifacts', 'endpoint' => 'oss-cn-hangzhou.aliyuncs.com',
                'access_key_id' => 'example-id', 'access_key_secret' => 'example-key',
                'prefix' => 'business/attachments', 'use_ssl' => true,
            ],
            'services.wallet_build.branch' => null,
            'services.wallet_build.repository' => null,
            'services.wallet_build.artifact_token' => null,
            'services.wallet_build.token' => null,
        ]);
        $this->disk = Storage::build(['driver' => 'local', 'root' => $this->directory.'/incoming', 'throw' => true]);
        Storage::set('local', $this->disk);
        $this->wallet = app(WalletReleaseService::class);
        $this->checkout('0.9.0');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);
        parent::tearDown();
    }

    private function checkout(string $version): void
    {
        File::put($this->directory.'/package.json', json_encode(['name' => 'sscpay-wallet', 'version' => $version], JSON_THROW_ON_ERROR));
    }

    /** @param array<string, mixed> $changes */
    private function upload(string $version, string $platform, array $changes = []): string
    {
        $extension = match ($platform) {
            'darwin-arm64' => 'zip',
            'linux-x64' => 'tar.gz',
            'win32-x64' => 'exe',
        };
        $file = "SSCPay-Wallet-{$version}-{$platform}.{$extension}";
        $dev = str_contains($version, '-dev.');
        $path = ($dev ? 'wallet-incoming/dev/' : 'wallet-incoming/').$version.'/'.$file;
        $contents = "test data {$version} {$platform}";
        $bytes = strlen($contents);
        $sha = hash('sha256', $contents);
        $document = array_replace([
            'format' => $dev ? 'sscpay-wallet-dev-v1' : 'sscpay-wallet-release-v1', 'version' => $version, 'platform' => $platform,
            'file' => $file, 'bytes' => $bytes, 'sha256' => $sha,
        ], $changes);
        $json = "{\n  ".implode(",\n  ", array_map(
            static fn (string $name): string => '"'.$name.'": '.json_encode($document[$name], JSON_THROW_ON_ERROR),
            array_keys($document),
        ))."\n}\n";
        $this->disk->put($path, $contents);
        $this->disk->put($path.'.json', $json);
        $this->disk->put($path.'.sig', sodium_crypto_sign_detached($json, $this->key));

        return $path;
    }

    private function complete(string $version): void
    {
        $this->upload($version, 'darwin-arm64');
        $this->upload($version, 'linux-x64');
        $this->upload($version, 'win32-x64');
    }

    public function test_dev_builds_follow_the_deployed_tree_and_keep_the_previous_complete_release_on_failure(): void
    {
        $this->complete('0.9.0');
        $this->wallet->sync();
        $oldTree = str_repeat('f', 40);
        $tree = str_repeat('1', 40);
        $old = '0.9.0-dev.'.$oldTree;
        $next = '0.9.0-dev.'.$tree;
        config(['wallet-release.channel' => 'dev', 'wallet-release.tree' => $oldTree]);
        $this->assertNull($this->wallet->current());
        $this->assertSame('waiting', $this->wallet->buildStatus(null));
        $this->assertSame('pending', $this->wallet->sync(true)['status']);
        $this->complete($old);
        $this->assertSame(['status' => 'ready', 'version' => $old], $this->wallet->sync(true));
        $this->assertNull($this->wallet->current());
        $this->assertSame('published', $this->wallet->sync()['status']);
        $this->assertSame('unchanged', $this->wallet->sync()['status']);

        config(['wallet-release.tree' => $tree]);
        $this->upload($next, 'darwin-arm64');
        $this->upload($next, 'linux-x64');
        $this->assertSame('pending', $this->wallet->sync()['status']);
        $this->assertSame($old, $this->wallet->current(true)['version']);
        $this->upload($next, 'win32-x64', ['format' => 'sscpay-wallet-release-v1']);
        $this->artisan('wallet:sync')->assertFailed();
        $this->assertSame('sync_failed', $this->wallet->buildStatus($old));
        $this->assertFileExists($this->wallet->downloadPath($old, 'win32-x64', 'archive'));
        $this->upload($next, 'win32-x64');
        $this->assertSame('published', $this->wallet->sync()['status']);
        $this->assertSame($next, $this->wallet->current(true)['version']);
        $this->assertSame('published', $this->wallet->buildStatus($next));
        $this->assertNull($this->wallet->downloadPath($old, 'linux-x64', 'archive'));
        $this->assertNull($this->wallet->downloadPath('0.9.0', 'linux-x64', 'archive'));
        $this->disk->deleteDirectory('wallet-incoming');
        config(['wallet-release.tree' => $oldTree]);
        $this->assertSame('published', $this->wallet->sync()['status']);
        $this->assertSame($old, $this->wallet->current(true)['version']);
        config(['wallet-release.channel' => 'main']);
        $this->assertSame('0.9.0', $this->wallet->current(true)['version']);
        $this->assertNull($this->wallet->downloadPath($old, 'linux-x64', 'archive'));
        Http::assertNothingSent();
    }

    public function test_dev_cannot_be_published_on_production_or_without_the_deployed_wallet_tree(): void
    {
        $tree = str_repeat('b', 40);
        $this->complete('0.9.0-dev.'.$tree);
        config(['wallet-release.channel' => 'dev', 'wallet-release.tree' => '../bad']);
        $this->artisan('wallet:sync --dry-run')->assertFailed();
        config(['wallet-release.tree' => $tree]);
        $this->assertSame('published', $this->wallet->sync()['status']);
        config(['app.env' => 'production']);
        $this->artisan('wallet:sync')->assertFailed();
        $this->assertNull($this->wallet->current());
        config(['wallet-release.channel' => 'invalid']);
        $this->artisan('wallet:sync')->assertFailed();
    }

    #[TestWith(['dev', 'main'])]
    #[TestWith(['main', 'dev'])]
    public function test_a_channel_override_cannot_cross_the_deployed_branch(string $channel, string $wrongBranch): void
    {
        $tree = str_repeat('e', 40);
        $version = $channel === 'dev' ? '0.9.0-dev.'.$tree : '0.9.0';
        config(['wallet-release.channel' => $channel, 'wallet-release.tree' => $tree, 'services.wallet_build.branch' => $channel]);
        $this->complete($version);
        $this->assertSame('published', $this->wallet->sync()['status']);
        config(['services.wallet_build.branch' => $wrongBranch]);
        $this->artisan('wallet:sync --dry-run')->assertFailed();
        $this->artisan('wallet:sync')->assertFailed();
        $this->assertNull($this->wallet->downloadPath($version, 'linux-x64', 'archive'));
        $this->assertSame('sync_failed', $this->wallet->buildStatus(null));
        config(['wallet-release.public_key' => '']);
        $this->artisan('wallet:sync')->expectsOutputToContain('跳过发布')->assertSuccessful();
        $this->assertSame('disabled', $this->wallet->buildStatus(null));
        Http::assertNothingSent();
    }

    public function test_dev_pointer_and_layout_cannot_expose_the_wrong_channel_or_an_incomplete_download(): void
    {
        $tree = str_repeat('a', 40);
        $version = '0.9.0-dev.'.$tree;
        config(['wallet-release.channel' => 'dev', 'wallet-release.tree' => $tree]);
        $this->complete($version);
        $this->wallet->sync();
        $root = $this->directory.'/releases/dev';
        File::put($root.'/.current', '../0.9.0');
        $this->assertNull($this->wallet->current());
        $this->artisan('wallet:sync')->assertFailed();
        File::put($root.'/.current', $version);
        File::delete($root.'/'.$version.'/platforms.json');
        foreach (['', '.json', '.sig'] as $suffix) {
            File::delete($root.'/'.$version.'/SSCPay-Wallet-'.$version.'-win32-x64.exe'.$suffix);
        }
        $this->assertNull($this->wallet->current());
        $this->assertSame('sync_failed', $this->wallet->buildStatus(null));
        $this->assertNull($this->wallet->downloadPath($version, 'linux-x64', 'archive'));
    }

    public function test_in_flight_dev_publish_never_switches_the_active_tree_after_another_deployment(): void
    {
        $bootstrap = $this->app->bootstrapPath();
        $this->app->useBootstrapPath($this->directory);
        try {
            $before = str_repeat('1', 40);
            $after = str_repeat('2', 40);
            File::ensureDirectoryExists($this->directory.'/cache');
            File::put($this->directory.'/cache/config.php', $before);
            config(['wallet-release.channel' => 'dev', 'wallet-release.tree' => $before]);
            $this->complete('0.9.0-dev.'.$before);
            $this->wallet->sync();

            config(['wallet-release.tree' => $after, 'wallet-release.disk' => 'oss', 'wallet-release.oss' => [
                'bucket' => 'test', 'region' => 'cn-hangzhou', 'access_key_id' => 'reader', 'access_key_secret' => 'example',
            ]]);
            $this->complete('0.9.0-dev.'.$after);
            Storage::shouldReceive('build')->once()->andReturnUsing(function (): FilesystemAdapter {
                File::put($this->directory.'/cache/config.php', str_repeat('3', 40));

                return $this->disk;
            });
            $this->assertSame('deferred', $this->wallet->sync()['status']);
            $this->assertSame('0.9.0-dev.'.$before, $this->wallet->current(true)['version']);
        } finally {
            $this->app->useBootstrapPath($bootstrap);
        }
    }

    #[TestWith(['dev', 'oss-cn-hangzhou.aliyuncs.com', null, 'oss-cn-hangzhou.aliyuncs.com'])]
    #[TestWith(['main', 'https://oss-cn-hangzhou-internal.aliyuncs.com/', null, 'oss-cn-hangzhou-internal.aliyuncs.com'])]
    #[TestWith(['dev', 'https://oss-cn-hangzhou.aliyuncs.com', 'oss-cn-hangzhou-internal.aliyuncs.com', 'oss-cn-hangzhou-internal.aliyuncs.com'])]
    public function test_shared_oss_uses_a_private_channel_prefix_and_v4_without_changing_the_business_disk(
        string $channel, string $endpoint, ?string $internal, string $host
    ): void {
        $tree = str_repeat('a', 40);
        $version = $channel === 'dev' ? '0.9.0-dev.'.$tree : '0.9.0';
        config([
            'wallet-release.channel' => $channel, 'wallet-release.tree' => $tree, 'wallet-release.disk' => 'oss',
            'filesystems.disks.oss.endpoint' => $endpoint, 'filesystems.disks.oss.internal' => $internal,
        ]);
        $this->complete($version);
        $original = config('filesystems.disks.oss');
        $manager = Storage::getFacadeRoot();
        Storage::shouldReceive('build')->twice()->andReturnUsing(function (array $config) use ($manager, $host, $channel): FilesystemAdapter {
            $adapter = $manager->build($config)->getAdapter();
            $object = $adapter->getPrefixer()->prefixPath('probe.sig');
            $url = $adapter->getClient()->signUrl($adapter->getBucket(), $object, 60);
            parse_str(parse_url($url, PHP_URL_QUERY), $query);
            $this->assertSame('https', parse_url($url, PHP_URL_SCHEME));
            $this->assertSame('site-artifacts.'.$host, parse_url($url, PHP_URL_HOST));
            $this->assertSame('/sscpay-wallet/'.$channel.'/probe.sig', parse_url($url, PHP_URL_PATH));
            $this->assertSame('OSS4-HMAC-SHA256', $query['x-oss-signature-version']);
            $this->assertMatchesRegularExpression('~^example-id/\d{8}/cn-hangzhou/oss/aliyun_v4_request$~', $query['x-oss-credential']);

            return $this->disk;
        });

        $this->assertSame('ready', $this->wallet->sync(true)['status']);
        $this->assertSame('published', $this->wallet->sync()['status']);
        $this->assertSame($version, $this->wallet->current(true)['version']);
        $this->assertSame($original, config('filesystems.disks.oss'));
    }

    private function useSiteOss(string $channel = 'main', string $token = 'artifact_token'): void
    {
        config([
            'wallet-release.disk' => 'oss',
            'wallet-release.channel' => $channel,
            'wallet-release.tree' => str_repeat('a', 40),
            'services.wallet_build.branch' => $channel,
            'services.wallet_build.repository' => 'example/pay',
            'services.wallet_build.commit' => str_repeat('c', 40),
            'services.wallet_build.'.$token => 'example-token',
        ]);
        Storage::shouldReceive('build')->andReturn($this->disk);
    }

    #[TestWith(['main', 'artifact_token'])]
    #[TestWith(['dev', 'token'])]
    public function test_sync_pulls_missing_signatures_once_and_publishes_the_verified_site_oss_release(string $channel, string $token): void
    {
        $this->useSiteOss($channel, $token);
        $version = $channel === 'dev' ? '0.9.0-dev.'.config('wallet-release.tree') : '0.9.0';
        $root = $this->directory.'/releases'.($channel === 'dev' ? '/dev' : '');
        $this->upload($version, 'darwin-arm64');
        $this->upload($version, 'linux-x64');
        $missing = $this->upload($version, 'win32-x64').'.sig';
        $this->disk->delete($missing);
        $this->mock(WalletArtifactPublisher::class)->shouldReceive('publish')->once()
            ->with($this->disk, $root, $version, config('wallet-release.public_key'), $channel)
            ->andReturnUsing(function () use ($version): bool {
                $this->upload($version, 'win32-x64');

                return true;
            });

        $this->artisan('wallet:sync --dry-run')->expectsOutputToContain('等待自动重试')->assertSuccessful();
        $this->assertNull($this->wallet->current());
        $this->assertFalse($this->disk->fileExists($missing));
        $this->artisan('wallet:sync')->expectsOutputToContain('自动发布')->assertSuccessful();
        $this->assertSame($version, $this->wallet->current(true)['version']);
        Http::assertNothingSent();
    }

    #[TestWith(['pending'])]
    #[TestWith(['exception'])]
    #[TestWith(['incomplete'])]
    #[TestWith(['changed-signature'])]
    public function test_sync_preserves_the_previous_release_until_every_signature_is_rechecked_after_pull(string $outcome): void
    {
        $this->complete('0.9.0');
        $this->wallet->sync();
        $this->checkout('0.9.1');
        $this->useSiteOss();
        $mac = $this->upload('0.9.1', 'darwin-arm64');
        $this->mock(WalletArtifactPublisher::class)->shouldReceive('publish')->once()
            ->andReturnUsing(function () use ($outcome, $mac): bool {
                if ($outcome === 'pending') {
                    return false;
                }
                if ($outcome === 'exception') {
                    throw new RuntimeException('artifact download failed');
                }
                if ($outcome === 'incomplete') {
                    return true;
                }
                $this->disk->put($mac.'.sig', random_bytes(SODIUM_CRYPTO_SIGN_BYTES));
                $this->upload('0.9.1', 'linux-x64');
                $this->upload('0.9.1', 'win32-x64');

                return true;
            });

        if ($outcome === 'pending') {
            $this->artisan('wallet:sync')->expectsOutputToContain('等待自动重试')->assertSuccessful();
        } else {
            $this->artisan('wallet:sync')->expectsOutputToContain('保留原版本')->assertFailed();
        }
        $this->assertSame('0.9.0', $this->wallet->current(true)['version']);
        $this->assertDirectoryDoesNotExist($this->directory.'/releases/0.9.1');
        Http::assertNothingSent();
    }

    #[TestWith(['missing-token'])]
    #[TestWith(['missing-branch'])]
    #[TestWith(['dedicated-oss'])]
    #[TestWith(['local'])]
    #[TestWith(['complete'])]
    public function test_sync_skips_artifact_pull_unless_site_oss_needs_a_configured_build(string $scenario): void
    {
        $this->useSiteOss();
        $this->mock(WalletArtifactPublisher::class)->shouldNotReceive('publish');
        match ($scenario) {
            'missing-token' => config(['services.wallet_build.artifact_token' => null]),
            'missing-branch' => config(['services.wallet_build.branch' => null]),
            'dedicated-oss' => config(['wallet-release.oss' => [
                'bucket' => 'test-artifacts', 'region' => 'cn-hangzhou', 'access_key_id' => 'reader', 'access_key_secret' => 'example',
            ]]),
            'local' => config(['wallet-release.disk' => 'local']),
            'complete' => $this->complete('0.9.0'),
        };
        if ($scenario === 'local') {
            Storage::shouldReceive('disk')->with('local')->andReturn($this->disk);
        }
        $this->artisan('wallet:sync')->expectsOutputToContain($scenario === 'complete' ? '自动发布' : '等待自动重试')->assertSuccessful();
        Http::assertNothingSent();
    }

    #[TestWith(['filesystems.disks.oss.endpoint', 'http://oss-cn-hangzhou.aliyuncs.com'])]
    #[TestWith(['filesystems.disks.oss.endpoint', 'https://oss-cn-hangzhou.aliyuncs.com.example.org'])]
    #[TestWith(['filesystems.disks.oss.internal', 'oss-cn-shanghai-internal.aliyuncs.com'])]
    #[TestWith(['filesystems.disks.oss.internal', 'https://example.org'])]
    #[TestWith(['filesystems.disks.oss.is_cname', true])]
    #[TestWith(['filesystems.disks.oss.use_ssl', false])]
    #[TestWith(['filesystems.disks.oss.visibility', 'public'])]
    #[TestWith(['filesystems.disks.oss.bucket', 'other.example.com'])]
    #[TestWith(['filesystems.disks.oss.access_key_secret', ''])]
    #[TestWith(['wallet-release.oss.access_key_id', 'partial'])]
    #[TestWith(['wallet-release.oss.region', 'cn-shanghai'])]
    #[TestWith(['wallet-release.oss.prefix', 'sscpay-wallet/main'])]
    public function test_insecure_or_partial_oss_settings_do_not_send_site_credentials(string $setting, mixed $value): void
    {
        config(['wallet-release.channel' => 'dev', 'wallet-release.tree' => str_repeat('a', 40),
            'wallet-release.disk' => 'oss', $setting => $value]);
        Storage::shouldReceive('build')->never();
        $this->artisan('wallet:sync --dry-run')->assertFailed();
        $this->artisan('wallet:sync')->assertFailed();
    }

    #[TestWith(['dev', 'main'])]
    #[TestWith(['main', 'dev'])]
    public function test_signatures_cannot_be_reused_across_channels_even_with_the_same_key(string $from, string $to): void
    {
        $version = $from === 'dev' ? '0.9.0-dev.'.str_repeat('b', 40) : '0.9.0';
        $path = $this->upload($version, 'linux-x64');
        $manifest = $this->disk->get($path.'.json');
        $signature = $this->disk->get($path.'.sig');
        $key = config('wallet-release.public_key');
        $this->assertSame(basename($path), WalletReleaseManifest::verify($version, 'linux-x64', $manifest, $signature, $key, $from)['file']);
        $this->expectException(\UnexpectedValueException::class);
        WalletReleaseManifest::verify($version, 'linux-x64', $manifest, $signature, $key, $to);
    }

    public function test_deployment_detects_the_checked_out_version_and_exposes_only_a_complete_verified_release(): void
    {
        $this->complete('0.9.0');
        $this->complete('0.10.0');
        $this->artisan('wallet:sync --dry-run')->expectsOutputToContain('预检通过')->assertSuccessful();
        $this->assertDirectoryDoesNotExist($this->directory.'/releases');
        $this->assertNull($this->wallet->current());

        $this->artisan('wallet:sync')->expectsOutputToContain('自动发布')->assertSuccessful();
        $published = $this->wallet->current();
        $this->assertSame('0.9.0', $published['version']);
        $this->assertSame(['darwin-arm64', 'linux-x64', 'win32-x64'], array_keys($published['platforms']));
        $this->assertSame('SSCPay-Wallet-0.9.0-win32-x64.exe', $published['platforms']['win32-x64']['file']);
        foreach ($published['platforms'] as $platform => $entry) {
            foreach (['archive' => '', 'manifest' => '.json', 'signature' => '.sig'] as $part => $suffix) {
                $path = $this->wallet->downloadPath('0.9.0', $platform, $part);
                $this->assertSame($entry['file'].$suffix, basename($path));
                $this->assertSame($this->disk->get('wallet-incoming/0.9.0/'.$entry['file'].$suffix), File::get($path));
            }
        }

        $this->checkout('0.10.0');
        $this->artisan('wallet:sync')->assertSuccessful();
        $this->assertSame('0.10.0', $this->wallet->current()['version']);
        $this->assertNull($this->wallet->downloadPath('0.9.0', 'linux-x64', 'archive'));
        $this->assertNull($this->wallet->downloadPath('0.10.0', '../foo', 'archive'));
        $this->assertNull($this->wallet->downloadPath('0.10.0', 'linux-x64', '../foo'));

        $this->disk->deleteDirectory('wallet-incoming');
        $this->artisan('wallet:sync')->expectsOutputToContain('无需更新')->assertSuccessful();
        $this->checkout('0.9.0');
        $this->artisan('wallet:sync')->expectsOutputToContain('禁止自动降级')->assertSuccessful();
        $this->assertSame('0.10.0', $this->wallet->current()['version']);
    }

    public function test_late_builds_retry_without_exposing_half_a_release_or_replacing_the_previous_download(): void
    {
        $this->complete('0.9.0');
        $this->artisan('wallet:sync')->assertSuccessful();
        $this->checkout('1.0.0');
        $this->upload('1.0.0', 'darwin-arm64');
        $this->artisan('wallet:sync')->expectsOutputToContain('等待自动重试')->assertSuccessful();
        $this->assertSame('0.9.0', $this->wallet->current()['version']);

        $this->upload('1.0.0', 'linux-x64');
        $this->artisan('wallet:sync --dry-run')->expectsOutputToContain('等待自动重试')->assertSuccessful();
        $this->artisan('wallet:sync')->expectsOutputToContain('等待自动重试')->assertSuccessful();
        $this->assertSame('0.9.0', $this->wallet->current()['version']);

        $path = $this->upload('1.0.0', 'win32-x64');
        $original = $this->disk->get($path);
        $this->disk->put($path, str_repeat('x', strlen($original)));
        $this->artisan('wallet:sync')->assertFailed();
        $this->assertSame('0.9.0', $this->wallet->current()['version']);
        $this->assertDirectoryDoesNotExist($this->directory.'/releases/1.0.0');
        $this->assertSame([], glob($this->directory.'/releases/.pending-*'));

        $this->disk->put($path, $original);
        $this->artisan('wallet:sync')->assertSuccessful();
        $this->assertSame('1.0.0', $this->wallet->current()['version']);
    }

    public function test_existing_verified_two_platform_release_stays_available_until_new_three_platform_release_arrives(): void
    {
        $this->upload('0.9.0', 'darwin-arm64');
        $this->upload('0.9.0', 'linux-x64');
        $this->artisan('wallet:sync')->expectsOutputToContain('等待自动重试')->assertSuccessful();
        $this->assertNull($this->wallet->current());

        File::copyDirectory($this->disk->path('wallet-incoming/0.9.0'), $this->directory.'/releases/0.9.0');
        $this->artisan('wallet:sync')->expectsOutputToContain('无需更新')->assertSuccessful();
        $this->assertSame(['darwin-arm64', 'linux-x64'], array_keys($this->wallet->current()['platforms']));
        $this->assertFileExists($this->wallet->downloadPath('0.9.0', 'darwin-arm64', 'archive'));
        $this->assertNull($this->wallet->downloadPath('0.9.0', 'win32-x64', 'archive'));

        $this->checkout('0.10.0');
        $this->complete('0.10.0');
        $this->artisan('wallet:sync')->expectsOutputToContain('自动发布')->assertSuccessful();
        $this->assertFileExists($this->wallet->downloadPath('0.10.0', 'win32-x64', 'archive'));
        $this->assertNull($this->wallet->downloadPath('0.9.0', 'darwin-arm64', 'archive'));
    }

    #[TestWith(['windows'])]
    #[TestWith(['marker'])]
    #[TestWith(['invalid-marker'])]
    public function test_local_corruption_never_reclassifies_a_three_platform_release_as_legacy(string $lost): void
    {
        $this->complete('0.9.0');
        $this->artisan('wallet:sync')->assertSuccessful();
        $folder = $this->directory.'/releases/0.9.0';
        $windows = $folder.'/SSCPay-Wallet-0.9.0-win32-x64.exe';
        match ($lost) {
            'windows' => File::delete([$windows, $windows.'.json', $windows.'.sig']),
            'marker' => File::delete($folder.'/platforms.json'),
            'invalid-marker' => File::put($folder.'/platforms.json', '["darwin-arm64","linux-x64"]'),
        };

        $this->assertNull($this->wallet->current());
        $this->assertNull($this->wallet->downloadPath('0.9.0', 'linux-x64', 'archive'));
        $this->artisan('wallet:sync')->assertFailed();
    }

    #[TestWith(['format', 'sscpay-wallet-candidate-v1'])]
    #[TestWith(['version', '1.2.0'])]
    #[TestWith(['platform', 'darwin-arm64'])]
    #[TestWith(['file', '../fake.exe'])]
    #[TestWith(['file', 'SSCPay-Wallet-0.9.0-win32-x64-candidate.exe'])]
    #[TestWith(['bytes', 1073741825])]
    #[TestWith(['bytes', 1])]
    #[TestWith(['url', 'https://example.invalid'])]
    public function test_even_valid_signatures_cannot_relabel_a_candidate_or_substitute_metadata(string $field, mixed $value): void
    {
        $this->upload('0.9.0', 'darwin-arm64');
        $this->upload('0.9.0', 'linux-x64');
        $this->upload('0.9.0', 'win32-x64', [$field => $value]);
        $this->artisan('wallet:sync --dry-run')->assertFailed();
        $this->artisan('wallet:sync')->assertFailed();
        $this->assertNull($this->wallet->current());
    }

    #[TestWith(['linux-x64'])]
    #[TestWith(['win32-x64'])]
    public function test_invalid_public_keys_and_tampered_sidecars_fail_closed_at_publish_and_download(string $platform): void
    {
        $this->complete('0.9.0');
        $trusted = config('wallet-release.public_key');
        config(['wallet-release.public_key' => base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair()))]);
        $this->artisan('wallet:sync')->assertFailed();
        $this->assertNull($this->wallet->current());
        config(['wallet-release.public_key' => $trusted]);
        $this->artisan('wallet:sync')->assertSuccessful();

        $path = $this->wallet->downloadPath('0.9.0', $platform, 'archive');
        $this->assertSame('0.9.0', $this->wallet->current(verifyArchives: true)['version']);
        File::put($path, str_repeat('x', filesize($path)));
        $this->assertNull($this->wallet->current(verifyArchives: true));
        $this->assertNull($this->wallet->downloadPath('0.9.0', $platform, 'archive'));
        $this->assertSame('sync_failed', $this->wallet->buildStatus('0.9.0'));
        $this->artisan('wallet:sync')->assertFailed();
        File::put($path.'.sig', str_repeat('x', 64));
        $this->assertNull($this->wallet->current());
        $this->assertNull($this->wallet->downloadPath('0.9.0', $platform, 'manifest'));
        $this->artisan('wallet:sync')->assertFailed();
    }

    public function test_oss_uses_bounded_requests_and_cannot_publish_after_a_checkout_change(): void
    {
        $this->complete('0.9.0');
        config(['wallet-release.disk' => 'oss']);
        Storage::shouldReceive('build')->once()->withArgs(function (array $config): bool {
            $this->checkout('0.8.0');

            return $config['driver'] === 'oss' && $config['timeout'] === 180
                && $config['connect_timeout'] === 20 && $config['max_retries'] === 0;
        })->andReturn($this->disk);
        $this->artisan('wallet:sync')->expectsOutputToContain('代码版本已变化')->assertSuccessful();
        $this->assertNull($this->wallet->current());
        $this->assertSame([], glob($this->directory.'/releases/.pending-*'));
    }

    public function test_dedicated_bucket_never_borrows_the_site_credentials_or_changes_its_disk(): void
    {
        $this->complete('0.9.0');
        config([
            'wallet-release.disk' => 'oss',
            'wallet-release.oss' => ['bucket' => 'test-artifacts', 'region' => 'cn-hangzhou', 'prefix' => 'apps', 'access_key_id' => '', 'access_key_secret' => ''],
            'filesystems.disks.oss.access_key_id' => 'site',
        ]);
        Storage::shouldReceive('build')->once()->withArgs(static function (array $config): bool {
            return $config['bucket'] === 'test-artifacts' && $config['access_key_id'] === 'reader'
                && $config['endpoint'] === 'https://oss-cn-hangzhou.aliyuncs.com'
                && $config['signatureVersion'] === 'v4' && $config['prefix'] === 'apps';
        })->andReturn($this->disk);
        $this->artisan('wallet:sync')->assertFailed();
        config(['wallet-release.oss.access_key_id' => 'reader', 'wallet-release.oss.access_key_secret' => 'example']);
        $this->artisan('wallet:sync')->assertSuccessful();
        $this->assertSame('site', config('filesystems.disks.oss.access_key_id'));
    }

    public function test_maintenance_prevents_both_starting_and_finishing_a_release(): void
    {
        $this->complete('0.9.0');
        $this->mock(MaintenanceMode::class)->shouldReceive('active')->times(3)->andReturn(true, false, true);
        $this->artisan('wallet:sync')->expectsOutputToContain('站点维护中')->assertSuccessful();
        $this->assertDirectoryDoesNotExist($this->directory.'/releases');
        $this->artisan('wallet:sync')->expectsOutputToContain('站点维护中')->assertSuccessful();
        $this->assertNull($this->wallet->current());
        $this->assertSame([], glob($this->directory.'/releases/.pending-*'));
    }

    public function test_concurrent_publishers_cannot_interleave_switches(): void
    {
        $this->complete('0.9.0');
        File::ensureDirectoryExists($this->directory.'/releases');
        $lock = fopen($this->directory.'/releases/.sync.lock', 'c');
        try {
            $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));
            $this->artisan('wallet:sync')->expectsOutputToContain('已有发布任务')->assertSuccessful();
            $this->assertNull($this->wallet->current());
        } finally {
            fclose($lock);
        }

        $this->artisan('wallet:sync')->assertSuccessful();
        $this->assertSame('0.9.0', $this->wallet->current()['version']);
    }

    public function test_missing_key_or_local_acceptance_build_does_not_publish_and_invalid_version_is_rejected(): void
    {
        $this->checkout('0.8.0');
        $this->complete('0.8.0');
        $this->artisan('wallet:sync')->expectsOutputToContain('跳过发布')->assertSuccessful();
        $this->checkout('../0.9.0');
        $this->artisan('wallet:sync')->assertFailed();
        $this->checkout('0.9.0');
        $this->complete('0.9.0');
        config(['wallet-release.public_key' => '']);
        $this->artisan('wallet:sync')->expectsOutputToContain('跳过发布')->assertSuccessful();
        $this->assertDirectoryDoesNotExist($this->directory.'/releases');
    }
}
