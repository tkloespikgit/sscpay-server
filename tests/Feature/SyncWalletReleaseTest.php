<?php

namespace Tests\Feature;

use App\Services\WalletArtifactDownload;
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
use ZipArchive;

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
        $this->assertNull($this->wallet->signedUpdateManifest('linux-x64'));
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

            config(['wallet-release.tree' => $after]);
            $next = '0.9.0-dev.'.$after;
            $this->complete($next);
            $this->useGithub('dev');
            $this->fakeArtifact($next, 'dev', function (): void {
                File::put($this->directory.'/cache/config.php', str_repeat('3', 40));
            });
            $this->assertSame('deferred', $this->wallet->sync()['status']);
            $this->assertSame('0.9.0-dev.'.$before, $this->wallet->current(true)['version']);
        } finally {
            $this->app->useBootstrapPath($bootstrap);
        }
    }

    private function useGithub(string $channel = 'main', string $token = 'artifact_token'): void
    {
        config([
            'wallet-release.disk' => 'github',
            'wallet-release.channel' => $channel,
            'services.wallet_build.branch' => $channel,
            'services.wallet_build.repository' => 'example/pay',
            'services.wallet_build.commit' => str_repeat('c', 40),
            'services.wallet_build.'.$token => 'example-token',
        ]);
    }

    private function fakeArtifact(string $version, string $channel, ?\Closure $duringDownload = null): void
    {
        $directory = $this->disk->path(WalletReleaseManifest::incomingPath($channel, $version));
        $this->mock(WalletArtifactDownload::class)->shouldReceive('download')->once()
            ->with($version, $channel, \Mockery::type('string'))
            ->andReturnUsing(function (string $version, string $channel, string $destination) use ($directory, $duringDownload): bool {
                $zip = new ZipArchive;
                $this->assertTrue($zip->open($destination, ZipArchive::CREATE | ZipArchive::EXCL));
                foreach (File::files($directory) as $file) {
                    $zip->addFile($file->getPathname(), $file->getFilename());
                }
                $this->assertTrue($zip->close());
                if ($duringDownload !== null) {
                    $duringDownload();
                }

                return true;
            });
    }

    #[TestWith(['main', 'artifact_token'])]
    #[TestWith(['dev', 'token'])]
    public function test_publishes_a_github_bundle_directly_once_without_accessing_a_storage_disk(string $channel, string $token): void
    {
        $this->useGithub($channel, $token);
        config(['wallet-release.tree' => str_repeat('a', 40)]);
        $version = $channel === 'dev' ? '0.9.0-dev.'.config('wallet-release.tree') : '0.9.0';
        $root = $this->directory.'/releases'.($channel === 'dev' ? '/dev' : '');
        $this->complete($version);
        $this->fakeArtifact($version, $channel);
        Storage::shouldReceive('build', 'disk')->never();

        $this->artisan('wallet:sync --dry-run')->expectsOutputToContain('将从 GitHub 下载')->assertSuccessful();
        $this->assertDirectoryDoesNotExist($root);
        $this->artisan('wallet:sync')->expectsOutputToContain('自动发布到本机')->assertSuccessful();
        $this->assertSame($version, $this->wallet->current(true)['version']);
        $this->assertCount(10, File::files($root.'/'.$version));
        $this->assertFileDoesNotExist($root.'/'.$version.'/bundle.zip');
        $this->assertSame([], glob($root.'/.pending-*'));
        $this->artisan('wallet:sync')->expectsOutputToContain('无需更新')->assertSuccessful();
        Http::assertNothingSent();
    }

    #[TestWith(['pending'])]
    #[TestWith(['exception'])]
    #[TestWith(['incomplete'])]
    #[TestWith(['changed-signature'])]
    #[TestWith(['changed-payload'])]
    public function test_sync_preserves_the_previous_release_until_every_signature_and_digest_is_verified(string $outcome): void
    {
        $this->complete('0.9.0');
        $this->wallet->sync();
        $this->checkout('0.9.1');
        $this->useGithub();
        if ($outcome === 'pending') {
            $this->mock(WalletArtifactDownload::class)->shouldReceive('download')->once()->andReturn(false);
        } elseif ($outcome === 'exception') {
            $this->mock(WalletArtifactDownload::class)->shouldReceive('download')->once()->andThrow(new RuntimeException('temporary failure'));
        } else {
            $mac = $this->upload('0.9.1', 'darwin-arm64');
            if ($outcome !== 'incomplete') {
                $this->upload('0.9.1', 'linux-x64');
                $this->upload('0.9.1', 'win32-x64');
                $file = $outcome === 'changed-signature' ? $mac.'.sig' : $mac;
                $this->disk->put($file, str_repeat('x', $this->disk->size($file)));
            }
            $this->fakeArtifact('0.9.1', 'main');
        }

        if ($outcome === 'pending') {
            $this->artisan('wallet:sync')->expectsOutputToContain('等待自动重试')->assertSuccessful();
        } else {
            $this->artisan('wallet:sync')->expectsOutputToContain('保留原版本')->assertFailed();
        }
        $this->assertSame('0.9.0', $this->wallet->current(true)['version']);
        $this->assertDirectoryDoesNotExist($this->directory.'/releases/0.9.1');
        $this->assertSame([], glob($this->directory.'/releases/.pending-*'));
        Http::assertNothingSent();
    }

    #[TestWith(['artifact_token'])]
    #[TestWith(['branch'])]
    public function test_does_not_pull_without_a_matching_deployment_and_token(string $missing): void
    {
        $this->useGithub();
        config(['services.wallet_build.'.$missing => null]);
        $this->mock(WalletArtifactDownload::class)->shouldNotReceive('download');
        $this->artisan('wallet:sync')->expectsOutputToContain('等待自动重试')->assertSuccessful();
        $this->assertNull($this->wallet->current());
        Http::assertNothingSent();
    }

    #[TestWith(['driver', 'oss'])]
    #[TestWith(['visibility', 'public'])]
    public function test_offline_delivery_requires_a_private_local_disk(string $setting, string $value): void
    {
        config(['filesystems.disks.local.'.$setting => $value]);
        Storage::shouldReceive('disk')->never();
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

    public function test_github_download_cannot_publish_after_a_checkout_change(): void
    {
        $this->complete('0.9.0');
        $this->useGithub();
        $this->fakeArtifact('0.9.0', 'main', function (): void {
            $this->checkout('0.8.0');
        });

        $this->artisan('wallet:sync')->expectsOutputToContain('代码版本已变化')->assertSuccessful();
        $this->assertNull($this->wallet->current());
        $this->assertSame([], glob($this->directory.'/releases/.pending-*'));
    }

    public function test_keeps_the_last_four_complete_numeric_versions_only_after_successful_promotion(): void
    {
        $root = $this->directory.'/releases';
        foreach (['0.9.8', '0.9.9', '0.9.10', '0.10.0'] as $version) {
            $this->checkout($version);
            $this->complete($version);
            $this->assertSame('published', $this->wallet->sync()['status']);
        }
        touch($root.'/0.9.8', time() + 3600);
        $this->checkout('0.10.1');
        $this->complete('0.10.1');
        $this->useGithub();
        $this->fakeArtifact('0.10.1', 'main');

        $this->wallet->sync(true);
        $this->assertDirectoryExists($root.'/0.9.8');
        $this->assertSame('published', $this->wallet->sync()['status']);
        $this->assertDirectoryDoesNotExist($root.'/0.9.8');
        foreach (['0.9.9', '0.9.10', '0.10.0', '0.10.1'] as $retained) {
            $this->assertCount(10, File::files($root.'/'.$retained));
        }
        $this->assertSame('0.10.1', $this->wallet->current(true)['version']);
        $this->assertNull($this->wallet->downloadPath('0.10.0', 'win32-x64', 'archive'));
    }

    public function test_first_successful_sync_prunes_existing_history_but_does_not_touch_unmanaged_paths(): void
    {
        $root = $this->directory.'/releases';
        foreach (['0.9.0', '0.9.1', '0.9.2', '0.9.3', '0.9.4'] as $version) {
            $this->complete($version);
            File::copyDirectory($this->disk->path('wallet-incoming/'.$version), $root.'/'.$version);
            File::put($root.'/'.$version.'/platforms.json', '["darwin-arm64","linux-x64","win32-x64"]');
        }
        $this->checkout('0.9.4');
        foreach (['dev', '.pending-other', '.fetch-other', '0.9.0-backup', '0.8.8'] as $directory) {
            File::ensureDirectoryExists($root.'/'.$directory);
            File::put($root.'/'.$directory.'/unrelated', 'keep');
        }
        symlink($root.'/dev', $root.'/0.8.7');
        $this->assertSame('unchanged', $this->wallet->sync(true)['status']);
        $this->assertDirectoryExists($root.'/0.9.0');

        $this->assertSame('unchanged', $this->wallet->sync()['status']);
        $this->assertDirectoryDoesNotExist($root.'/0.9.0');
        $this->assertDirectoryExists($root.'/0.9.1');
        $this->assertFileExists($root.'/.sync.lock');
        $this->assertTrue(is_link($root.'/0.8.7'));
        foreach (['dev', '.pending-other', '.fetch-other', '0.9.0-backup', '0.8.8'] as $directory) {
            $this->assertFileExists($root.'/'.$directory.'/unrelated');
        }
    }

    public function test_failed_and_pending_updates_do_not_evict_an_existing_version(): void
    {
        $root = $this->directory.'/releases';
        foreach (['0.9.0', '0.9.1', '0.9.2', '0.9.3'] as $version) {
            $this->checkout($version);
            $this->complete($version);
            $this->wallet->sync();
        }
        $this->checkout('0.9.4');
        $this->assertSame('pending', $this->wallet->sync()['status']);
        $this->assertDirectoryExists($root.'/0.9.0');
        $this->complete('0.9.4');
        $this->disk->put('wallet-incoming/0.9.4/SSCPay-Wallet-0.9.4-win32-x64.exe.sig', str_repeat('x', 64));
        $this->useGithub();
        $this->fakeArtifact('0.9.4', 'main');
        $this->artisan('wallet:sync')->assertFailed();
        $this->assertSame('0.9.3', $this->wallet->current(true)['version']);
        $this->assertCount(4, File::directories($root));
        $this->assertDirectoryExists($root.'/0.9.0');
    }

    public function test_a_damaged_historical_archive_does_not_displace_a_complete_version(): void
    {
        $root = $this->directory.'/releases';
        foreach (['0.9.0', '0.9.1', '0.9.2', '0.9.3'] as $version) {
            $this->checkout($version);
            $this->complete($version);
            $this->wallet->sync();
        }
        $file = $root.'/0.9.2/SSCPay-Wallet-0.9.2-win32-x64.exe';
        File::put($file, str_repeat('x', filesize($file)));
        $this->checkout('0.9.4');
        $this->complete('0.9.4');

        $this->assertSame('published', $this->wallet->sync()['status']);
        $this->assertDirectoryExists($root.'/0.9.0');
        $this->assertSame('0.9.4', $this->wallet->current(true)['version']);
    }

    public function test_dev_retention_tracks_activation_order_across_switches_without_pruning_main(): void
    {
        $this->complete('0.9.0');
        $this->wallet->sync();
        $root = $this->directory.'/releases/dev';
        config(['wallet-release.channel' => 'dev']);
        foreach (['f', '1', 'a', 'b', 'f', '3', '4'] as $tree) {
            $hash = str_repeat($tree, 40);
            config(['wallet-release.tree' => $hash]);
            $this->complete('0.9.0-dev.'.$hash);
            $this->assertSame('published', $this->wallet->sync()['status']);
        }

        $this->assertSame('0.9.0-dev.'.str_repeat('4', 40), $this->wallet->current(true)['version']);
        $this->assertCount(4, File::directories($root));
        foreach (['4', '3', 'f', 'b'] as $tree) {
            $this->assertDirectoryExists($root.'/0.9.0-dev.'.str_repeat($tree, 40));
        }
        config(['wallet-release.channel' => 'main']);
        $this->assertSame('0.9.0', $this->wallet->current(true)['version']);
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
