<?php

namespace Tests\Feature;

use AlphaSnow\Flysystem\Aliyun\AliyunAdapter;
use App\Services\WalletArtifactDownload;
use App\Services\WalletArtifactPublisher;
use App\Support\WalletOssRetry;
use App\Support\WalletReleaseManifest as Manifest;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\File;
use League\Flysystem\Filesystem;
use League\Flysystem\UnableToReadFile;
use OSS\Core\OssException;
use OSS\OssClient;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

class WalletArtifactPublisherTest extends TestCase
{
    #[TestWith(['RequestCoreException: cURL error: timed out (28)', 3])]
    #[TestWith(['AccessDenied', 1])]
    #[TestWith(['RequestCoreException: cURL error: SSL failure (60)', 1])]
    public function test_only_wrapped_oss_timeouts_receive_bounded_retries(string $message, int $expected): void
    {
        $count = 0;
        $error = UnableToReadFile::fromLocation('package', 'read failed', new OssException($message));
        try {
            WalletOssRetry::run(static function () use (&$count, $error): never {
                $count++;
                throw $error;
            });
            $this->fail('The final error must propagate.');
        } catch (UnableToReadFile $exception) {
            $this->assertSame($error, $exception);
            $this->assertSame($expected, $count);
        }
    }

    #[TestWith(['missing'])]
    #[TestWith(['bad-zip'])]
    #[TestWith(['extra'])]
    #[TestWith(['traversal'])]
    #[TestWith(['symlink'])]
    #[TestWith(['oversize'])]
    #[TestWith(['signature'])]
    #[TestWith(['payload'])]
    public function test_incomplete_or_malformed_bundles_never_write_to_oss_and_leave_no_files(string $fault): void
    {
        $root = sys_get_temp_dir().'/wallet-ingest-'.bin2hex(random_bytes(12));
        File::makeDirectory($root, 0700);
        $oss = $this->createMock(OssClient::class);
        $oss->method('getBucketAcl')->willReturn('private');
        $oss->expects($this->never())->method('uploadFile');
        $oss->expects($this->never())->method('doesObjectExist');
        $adapter = new AliyunAdapter($oss, 'test-bucket', Manifest::ossPrefix('main'));
        $source = new FilesystemAdapter(new Filesystem($adapter), $adapter);
        $pair = sodium_crypto_sign_keypair();
        $key = base64_encode(sodium_crypto_sign_publickey($pair));
        $signer = sodium_crypto_sign_secretkey($pair);
        $this->mock(WalletArtifactDownload::class)->shouldReceive('download')->once()
            ->andReturnUsing(function (string $version, string $channel, string $path) use ($fault, $signer): bool {
                if ($fault === 'missing') {
                    return false;
                }
                if ($fault === 'bad-zip') {
                    File::put($path, 'not a zip');

                    return true;
                }
                $zip = new ZipArchive;
                $this->assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::EXCL));
                foreach (array_keys(Manifest::PLATFORMS) as $platform) {
                    $file = Manifest::filename($version, $platform);
                    $payload = 'test-'.$platform;
                    $json = str_replace("\n    ", "\n  ", json_encode([
                        'format' => 'sscpay-wallet-release-v1', 'version' => $version,
                        'platform' => $platform, 'file' => $file, 'bytes' => strlen($payload),
                        'sha256' => hash('sha256', $payload),
                    ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR))."\n";
                    $sig = sodium_crypto_sign_detached($json, $signer);
                    if ($platform === 'win32-x64') {
                        match ($fault) {
                            'extra' => $zip->addFromString('extra', 'unexpected'),
                            'traversal' => $file = '../outside',
                            'oversize' => $json = str_repeat('a', Manifest::MAX_MANIFEST + 1),
                            'signature' => $sig = random_bytes(SODIUM_CRYPTO_SIGN_BYTES),
                            'payload' => $payload = strrev($payload),
                            default => null,
                        };
                    }
                    $zip->addFromString($file, $payload);
                    $zip->addFromString($file.'.json', $json);
                    $zip->addFromString($file.'.sig', $sig);
                    if ($fault === 'symlink' && $platform === 'win32-x64') {
                        $zip->setExternalAttributesName($file, ZipArchive::OPSYS_UNIX, 0120777 << 16);
                    }
                }

                return $zip->close();
            });

        try {
            $service = app(WalletArtifactPublisher::class);
            if ($fault !== 'missing') {
                $this->expectException(RuntimeException::class);
            }
            $this->assertFalse($service->publish($source, $root, '0.9.1', $key, 'main'));
        } finally {
            $remaining = scandir($root);
            File::deleteDirectory($root);
            $this->assertSame(['.', '..'], $remaining);
        }
    }
}
