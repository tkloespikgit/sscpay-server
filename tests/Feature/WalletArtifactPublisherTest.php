<?php

namespace Tests\Feature;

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
        $path = $this->bundle();

        app(WalletArtifactPublisher::class)->stage($path, $this->directory, '0.9.1', 'main');

        $this->assertFileExists($path);
        $this->assertFileDoesNotExist($this->directory.'/bundle.zip');
        $this->assertCount(9, File::files($this->directory, true));
        foreach (array_keys(Manifest::PLATFORMS) as $platform) {
            $path = $this->directory.'/'.Manifest::filename('0.9.1', $platform);
            $this->assertSame('test-'.$platform, File::get($path));
            $this->assertSame('{"test":true}', File::get($path.'.json'));
            $this->assertSame(str_repeat('s', SODIUM_CRYPTO_SIGN_BYTES), File::get($path.'.sig'));
        }
    }

    #[TestWith(['missing'])]
    #[TestWith(['symlink'])]
    #[TestWith(['oversize'])]
    public function test_rejects_invalid_upload_before_writing_any_files(string $fault): void
    {
        $path = dirname($this->directory).'/upload.zip';
        if ($fault === 'symlink') {
            symlink($this->bundle(), $path);
        } elseif ($fault === 'oversize') {
            $file = fopen($path, 'xb');
            $this->assertTrue(ftruncate($file, WalletArtifactPublisher::MAX_BUNDLE_BYTES + 1));
            fclose($file);
        }
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('钱包签名包路径或大小无效');
        try {
            app(WalletArtifactPublisher::class)->stage($path, $this->directory, '0.9.1', 'main');
        } finally {
            $this->assertSame(['.', '..'], scandir($this->directory));
        }
    }

    #[TestWith(['existing'])]
    #[TestWith(['symlink'])]
    #[TestWith(['wrong-channel'])]
    public function test_rejects_invalid_staging_target_before_extracting(string $fault): void
    {
        $target = $this->directory;
        if ($fault === 'existing') {
            File::put($target.'/.existing', 'keep');
        }
        if ($fault === 'symlink') {
            $target = dirname($this->directory).'/link';
            symlink($this->directory, $target);
        }
        $path = $this->bundle();

        $this->expectException(RuntimeException::class);
        app(WalletArtifactPublisher::class)->stage($path, $target, '0.9.1', $fault === 'wrong-channel' ? 'dev' : 'main');
    }

    #[TestWith(['bad-zip'])]
    #[TestWith(['missing'])]
    #[TestWith(['extra'])]
    #[TestWith(['traversal'])]
    #[TestWith(['symlink'])]
    #[TestWith(['empty'])]
    #[TestWith(['oversize'])]
    #[TestWith(['compression-ratio'])]
    #[TestWith(['short-signature'])]
    #[TestWith(['long-signature'])]
    public function test_rejects_incomplete_or_malformed_bundles_before_extraction(string $fault): void
    {
        $path = $this->bundle($fault);

        $this->expectException(RuntimeException::class);
        try {
            app(WalletArtifactPublisher::class)->stage($path, $this->directory, '0.9.1', 'main');
        } finally {
            $this->assertSame(['.', '..'], scandir($this->directory));
            $this->assertFileDoesNotExist(dirname($this->directory).'/outside');
        }
    }

    private function bundle(?string $fault = null): string
    {
        $path = dirname($this->directory).'/bundle.zip';
        if ($fault === 'bad-zip') {
            File::put($path, 'not a zip');

            return $path;
        }
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::EXCL));
        foreach (array_keys(Manifest::PLATFORMS) as $platform) {
            $file = Manifest::filename('0.9.1', $platform);
            $payload = 'test-'.$platform;
            $json = '{"test":true}';
            $sig = str_repeat('s', SODIUM_CRYPTO_SIGN_BYTES);
            if ($platform === 'win32-x64') {
                match ($fault) {
                    'extra' => $zip->addFromString('extra', 'unexpected'),
                    'traversal' => $file = '../outside',
                    'empty' => $payload = '',
                    'compression-ratio' => $payload = str_repeat('a', 65536),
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

        $this->assertTrue($zip->close());

        return $path;
    }
}
