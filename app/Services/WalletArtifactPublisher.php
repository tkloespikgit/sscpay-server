<?php

namespace App\Services;

use App\Support\WalletReleaseManifest as Manifest;
use Illuminate\Filesystem\Filesystem;
use RuntimeException;
use ZipArchive;

class WalletArtifactPublisher
{
    public function __construct(private WalletArtifactDownload $download, private Filesystem $files) {}

    /** The caller holds the release lock, verifies the extracted files and owns the private staging directory. */
    public function stage(string $directory, string $version, string $channel): bool
    {
        if (! Manifest::validVersion($version, $channel) || is_link($directory)
            || ! is_dir($directory) || ! $this->files->isEmptyDirectory($directory)) {
            throw new RuntimeException('钱包版本或暂存目录无效。');
        }

        $bundle = $directory.'/bundle.zip';
        if (! $this->download->download($version, $channel, $bundle)) {
            return false;
        }

        try {
            $this->unpack($directory, $version);
        } finally {
            if (! $this->files->delete($bundle)) {
                throw new RuntimeException('无法移除临时签名包。');
            }
        }

        return true;
    }

    /** Stream exact basenames into new regular files. Archive paths and permissions are never applied. */
    private function unpack(string $directory, string $version): void
    {
        $expected = [];
        foreach (array_keys(Manifest::PLATFORMS) as $platform) {
            $name = Manifest::filename($version, $platform);
            $expected[$name] = 1_073_741_824;
            $expected[$name.'.json'] = Manifest::MAX_MANIFEST;
            $expected[$name.'.sig'] = SODIUM_CRYPTO_SIGN_BYTES;
        }

        $zip = new ZipArchive;
        if ($zip->open($directory.'/bundle.zip', ZipArchive::RDONLY) !== true) {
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
                    || (str_ends_with($name, '.sig') && $entry['size'] !== SODIUM_CRYPTO_SIGN_BYTES)
                    || ! $zip->getExternalAttributesIndex($index, $os, $attributes)
                    || ($os === ZipArchive::OPSYS_UNIX && ! in_array(($attributes >> 16) & 0170000, [0, 0100000], true))) {
                    throw new RuntimeException('签名包文件名、类型或大小不符合要求。');
                }
                unset($expected[$name]);
                $this->extractFile($zip, $index, $directory.'/'.$name, $entry['size']);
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
            if (! $output || stream_copy_to_stream($input, $output, $size + 1) !== $size || ! fsync($output)) {
                throw new RuntimeException('签名包文件写入不完整。');
            }
        } finally {
            fclose($input);
            if (is_resource($output ?? null)) {
                fclose($output);
            }
        }
    }
}
