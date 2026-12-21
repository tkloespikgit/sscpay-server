<?php

namespace Tests\Feature;

use App\Services\WalletArtifactDownload;
use App\Services\WalletArtifactPublisher;
use App\Support\WalletReleaseManifest as Manifest;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

class WalletArtifactPublisherTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/wallet-ingest-'.bin2hex(random_bytes(12)).'/stage';
        File::makeDirectory($this->directory, 0700, true);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(dirname($this->directory));
        parent::tearDown();
    }

    public function test_stages_only_three_platforms_with_their_manifests_and_signatures(): void
    {
        $this->fakeBundle();

        $this->assertTrue(app(WalletArtifactPublisher::class)->stage($this->directory, '0.9.1', 'main'));

        $this->assertFileDoesNotExist($this->directory.'/bundle.zip');
        $this->assertCount(9, File::files($this->directory, true));
        foreach (array_keys(Manifest::PLATFORMS) as $platform) {
            $path = $this->directory.'/'.Manifest::filename('0.9.1', $platform);
            $this->assertSame('test-'.$platform, File::get($path));
            $this->assertSame('{"test":true}', File::get($path.'.json'));
            $this->assertSame(str_repeat('s', SODIUM_CRYPTO_SIGN_BYTES), File::get($path.'.sig'));
        }
    }

    public function test_missing_artifact_leaves_the_staging_directory_empty(): void
    {
        $this->mock(WalletArtifactDownload::class)->shouldReceive('download')->once()->andReturnFalse();

        $this->assertFalse(app(WalletArtifactPublisher::class)->stage($this->directory, '0.9.1', 'main'));

        $this->assertSame(['.', '..'], scandir($this->directory));
    }

    #[TestWith(['existing'])]
    #[TestWith(['symlink'])]
    #[TestWith(['wrong-channel'])]
    public function test_rejects_invalid_staging_target_before_downloading(string $fault): void
    {
        $target = $this->directory;
        if ($fault === 'existing') {
            File::put($target.'/.existing', 'keep');
        }
        if ($fault === 'symlink') {
            $target = dirname($this->directory).'/link';
            symlink($this->directory, $target);
        }
        $this->mock(WalletArtifactDownload::class)->shouldNotReceive('download');

        $this->expectException(RuntimeException::class);
        app(WalletArtifactPublisher::class)->stage($target, '0.9.1', $fault === 'wrong-channel' ? 'dev' : 'main');
    }

    #[TestWith(['bad-zip'])]
    #[TestWith(['missing'])]
    #[TestWith(['extra'])]
    #[TestWith(['traversal'])]
    #[TestWith(['symlink'])]
    #[TestWith(['empty'])]
    #[TestWith(['oversize'])]
    #[TestWith(['short-signature'])]
    #[TestWith(['long-signature'])]
    public function test_rejects_incomplete_or_malformed_bundles_and_removes_temporary_zip(string $fault): void
    {
        $this->fakeBundle($fault);

        $this->expectException(RuntimeException::class);
        try {
            app(WalletArtifactPublisher::class)->stage($this->directory, '0.9.1', 'main');
        } finally {
            $this->assertFileDoesNotExist($this->directory.'/bundle.zip');
            $this->assertFileDoesNotExist(dirname($this->directory).'/outside');
        }
    }

    private function fakeBundle(?string $fault = null): void
    {
        $this->mock(WalletArtifactDownload::class)->shouldReceive('download')->once()
            ->with('0.9.1', 'main', $this->directory.'/bundle.zip')
            ->andReturnUsing(function (string $version, string $channel, string $path) use ($fault): bool {
                if ($fault === 'bad-zip') {
                    File::put($path, 'not a zip');

                    return true;
                }
                $zip = new ZipArchive;
                $this->assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::EXCL));
                foreach (array_keys(Manifest::PLATFORMS) as $platform) {
                    $file = Manifest::filename($version, $platform);
                    $payload = 'test-'.$platform;
                    $json = '{"test":true}';
                    $sig = str_repeat('s', SODIUM_CRYPTO_SIGN_BYTES);
                    if ($platform === 'win32-x64') {
                        match ($fault) {
                            'extra' => $zip->addFromString('extra', 'unexpected'),
                            'traversal' => $file = '../outside',
                            'empty' => $payload = '',
                            'oversize' => $json = str_repeat('a', Manifest::MAX_MANIFEST + 1),
                            'short-signature' => $sig = substr($sig, 1),
                            'long-signature' => $sig .= 's',
                            default => null,
                        };
                    }
                    $zip->addFromString($file, $payload);
                    $zip->addFromString($file.'.json', $json);
                    if ($fault !== 'missing' || $platform !== 'win32-x64') {
                        $zip->addFromString($file.'.sig', $sig);
                    }
                    if ($fault === 'symlink' && $platform === 'win32-x64') {
                        $zip->setExternalAttributesName($file, ZipArchive::OPSYS_UNIX, 0120777 << 16);
                    }
                }

                return $zip->close();
            });
    }
}
