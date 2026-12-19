<?php

namespace Tests\Feature;

use App\Services\WalletReleaseService;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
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
            'wallet-release.disk' => 'local',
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
        $path = "wallet-incoming/{$version}/".$file;
        $contents = "test data {$version} {$platform}";
        $bytes = strlen($contents);
        $sha = hash('sha256', $contents);
        $document = array_replace([
            'format' => 'sscpay-wallet-release-v1', 'version' => $version, 'platform' => $platform,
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
        $this->artisan('wallet:sync')->assertFailed();
        File::put($path.'.sig', str_repeat('x', 64));
        $this->assertNull($this->wallet->current());
        $this->assertNull($this->wallet->downloadPath('0.9.0', $platform, 'manifest'));
        $this->artisan('wallet:sync')->assertFailed();
    }

    public function test_oss_uses_bounded_requests_and_cannot_publish_after_a_checkout_change(): void
    {
        $this->complete('0.9.0');
        config(['wallet-release.disk' => 'oss', 'wallet-release.oss.bucket' => '', 'filesystems.disks.oss.use_ssl' => true]);
        Storage::shouldReceive('build')->once()->withArgs(function (array $config): bool {
            $this->checkout('0.8.0');

            return $config['driver'] === 'oss' && $config['timeout'] === 180
                && $config['connect_timeout'] === 5 && $config['max_retries'] === 0;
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
