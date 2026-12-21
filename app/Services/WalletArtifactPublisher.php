<?php

namespace App\Services;

use AlphaSnow\LaravelFilesystem\Aliyun\OssClientAdapter;
use App\Support\WalletOssRetry;
use App\Support\WalletReleaseManifest as Manifest;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemAdapter;
use OSS\OssClient;
use RuntimeException;
use ZipArchive;

class WalletArtifactPublisher
{
    public function __construct(private WalletArtifactDownload $download, private Filesystem $files) {}

    /** Only called by wallet:sync with its local publish lock held. */
    public function publish(FilesystemAdapter $source, string $root, string $version, string $key, string $channel): bool
    {
        $storage = new OssClientAdapter($source);
        if ($storage->path() !== Manifest::ossPrefix($channel).'/' || ! Manifest::validVersion($version, $channel)) {
            throw new RuntimeException('钱包制品路径与渠道不符。');
        }

        $dir = $root.'/.fetch-'.bin2hex(random_bytes(16));
        if (! mkdir($dir, 0700)) {
            throw new RuntimeException('无法创建私有制品目录。');
        }
        try {
            if (! $this->download->download($version, $channel, $dir.'/bundle.zip')) {
                return false;
            }

            $this->unpack($dir, $version);
            $this->upload($storage->client(), $storage->bucket(), $storage->path(), $dir, $version, $key, $channel);

            return true;
        } finally {
            $this->files->deleteDirectory($dir);
        }
    }

    /** Stream exact basenames into new regular files. Archive paths and permissions are never applied. */
    private function unpack(string $dir, string $version): void
    {
        $expected = [];
        foreach (array_keys(Manifest::PLATFORMS) as $platform) {
            $name = Manifest::filename($version, $platform);
            $expected[$name] = 1_073_741_824;
            $expected[$name.'.json'] = Manifest::MAX_MANIFEST;
            $expected[$name.'.sig'] = SODIUM_CRYPTO_SIGN_BYTES;
        }

        $zip = new ZipArchive;
        if ($zip->open($dir.'/bundle.zip', ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('GitHub 签名包不是有效 ZIP。');
        }

        try {
            if ($zip->numFiles !== count($expected)) {
                throw new RuntimeException('签名包必须包含三套完整安装文件。');
            }
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $entry = $zip->statIndex($index);
                $name = $entry['name'] ?? '';
                if (! isset($expected[$name]) || $entry['size'] < 1 || $entry['size'] > $expected[$name]
                    || ! $zip->getExternalAttributesIndex($index, $os, $attributes)
                    || ($os === ZipArchive::OPSYS_UNIX && ! in_array(($attributes >> 16) & 0170000, [0, 0100000], true))) {
                    throw new RuntimeException('签名包文件名、类型或大小不符合要求。');
                }
                unset($expected[$name]);
                $this->extractFile($zip, $index, $dir.'/'.$name, $entry['size']);
            }
        } finally {
            $zip->close();
        }
    }

    private function extractFile(ZipArchive $zip, int $index, string $path, int $size): void
    {
        $input = $zip->getStreamIndex($index);
        if (! $input) {
            throw new RuntimeException('无法读取签名包。');
        }
        try {
            $output = fopen($path, 'xb');
            if (! $output || stream_copy_to_stream($input, $output, $size + 1) !== $size || ! fflush($output)) {
                throw new RuntimeException('签名包文件写入不完整。');
            }
        } finally {
            fclose($input);
            if (is_resource($output ?? null)) {
                fclose($output);
            }
        }
    }

    private function verifyWalletObject(OssClient $oss, string $bucket, string $object, string $path): void
    {
        $stream = tmpfile();
        if (! $stream) {
            throw new RuntimeException('无法创建 OSS 回读缓存。');
        }
        try {
            $oss->getObject($bucket, $object, [OssClient::OSS_FILE_DOWNLOAD => $stream]);
            rewind($stream);
            $hash = hash_init('sha256');
            if (hash_update_stream($hash, $stream) !== filesize($path)
                || ! hash_equals(hash_file('sha256', $path), hash_final($hash))) {
                throw new RuntimeException('同版文件不一致，禁止覆盖。');
            }
        } finally {
            fclose($stream);
        }
    }

    /** OSS ignores x-oss-forbid-overwrite on versioned and suspended buckets. */
    private function upload(OssClient $oss, string $bucket, string $prefix, string $dir, string $version, string $key, string $channel): void
    {
        if (! Manifest::validVersion($version, $channel) || version_compare($version, '0.8.0', '<=')
            || $prefix !== Manifest::ossPrefix($channel).'/'
            || WalletOssRetry::run(fn () => $oss->getBucketAcl($bucket)) !== 'private'
            || ! in_array(WalletOssRetry::run(fn () => $oss->getBucketVersioning($bucket)), [null, ''], true)) {
            throw new RuntimeException('版本、路径或存储桶配置无效。');
        }
        $files = $signatures = [];
        foreach (array_keys(Manifest::PLATFORMS) as $platform) {
            $file = Manifest::filename($version, $platform);
            $path = $dir.'/'.$file;
            $entry = Manifest::verify($version, $platform, file_get_contents($path.'.json'), file_get_contents($path.'.sig'), $key, $channel);
            if ($entry['bytes'] !== filesize($path) || ! hash_equals($entry['sha256'], hash_file('sha256', $path))) {
                throw new RuntimeException('归档文件与签名清单不匹配。');
            }
            $files[] = $file;
            $files[] = $file.'.json';
            $signatures[] = $file.'.sig';
        }

        // Check every existing object before resuming. Publish signatures last, after read-back.
        $pending = [];
        foreach ([...$files, ...$signatures] as $file) {
            $object = $prefix.Manifest::incomingPath($channel, $version).$file;
            $path = $dir.'/'.$file;
            if (WalletOssRetry::run(fn () => $oss->doesObjectExist($bucket, $object))) {
                WalletOssRetry::run(fn () => $this->verifyWalletObject($oss, $bucket, $object, $path));
            } else {
                $pending[$object] = $path;
            }
        }
        foreach ($pending as $object => $path) {
            WalletOssRetry::run(static function (int $attempt) use ($oss, $bucket, $object, $path): void {
                // A timeout may follow a successful PUT. Read back any such object instead of replacing it.
                if ($attempt > 1 && $oss->doesObjectExist($bucket, $object)) {
                    return;
                }
                $oss->uploadFile($bucket, $object, $path, [OssClient::OSS_HEADERS => [
                    'x-oss-forbid-overwrite' => 'true',
                    OssClient::OSS_OBJECT_ACL => OssClient::OSS_ACL_TYPE_PRIVATE,
                ]]);
            });
            WalletOssRetry::run(fn () => $this->verifyWalletObject($oss, $bucket, $object, $path));
        }
    }
}
