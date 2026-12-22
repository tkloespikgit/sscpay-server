<?php

namespace App\Services;

use App\Support\WalletReleaseManifest as Manifest;
use Illuminate\Filesystem\Filesystem;
use RuntimeException;
use ZipArchive;

class WalletArtifactPublisher
{
    public const MAX_BUNDLE_BYTES = 1_073_741_824;

    public function __construct(private Filesystem $files) {}

    /** The caller owns the ZIP and staging directory, holds the release lock and verifies the extracted files. */
    public function stage(string $bundle, string $directory, string $version, string $channel): void
    {
        if (! Manifest::validVersion($version, $channel) || is_link($directory)
            || ! is_dir($directory) || ! $this->files->isEmptyDirectory($directory)) {
            throw new RuntimeException('钱包版本或暂存目录无效。');
        }
        if (realpath($bundle) === false || is_link($bundle) || ! is_file($bundle)
            || filesize($bundle) < 1 || filesize($bundle) > self::MAX_BUNDLE_BYTES) {
            throw new RuntimeException('钱包签名包路径或大小无效。');
        }

        $expected = [];
        foreach (array_keys(Manifest::PLATFORMS) as $platform) {
            $name = Manifest::filename($version, $platform);
            $expected[$name] = self::MAX_BUNDLE_BYTES;
            $expected[$name.'.json'] = Manifest::MAX_MANIFEST;
            $expected[$name.'.sig'] = SODIUM_CRYPTO_SIGN_BYTES;
        }

        $zip = new ZipArchive;
        if ($zip->open($bundle, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            throw new RuntimeException('钱包签名包不是有效 ZIP。');
        }

        try {
            if ($zip->numFiles !== count($expected)) {
                throw new RuntimeException('签名包必须包含三套完整安装文件。');
            }
            $entries = [];
            $remaining = self::MAX_BUNDLE_BYTES;
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $entry = $zip->statIndex($index);
                $name = $entry['name'] ?? '';
                if (! isset($expected[$name]) || $entry['size'] < 1 || $entry['size'] > min($remaining, $expected[$name])
                    || (str_ends_with($name, '.sig') && $entry['size'] !== SODIUM_CRYPTO_SIGN_BYTES)
                    || $entry['encryption_method'] !== ZipArchive::EM_NONE
                    || ! in_array($entry['comp_method'], [ZipArchive::CM_STORE, ZipArchive::CM_DEFLATE], true)
                    || $entry['size'] > $entry['comp_size'] * 100
                    || ! $zip->getExternalAttributesIndex($index, $os, $attributes)
                    || ($attributes & 0x10) || ! in_array(($attributes >> 16) & 0170000, [0, 0100000], true)) {
                    throw new RuntimeException('签名包文件名、类型或大小不符合要求。');
                }
                unset($expected[$name]);
                $remaining -= $entry['size'];
                $entries[$index] = $entry;
            }
            foreach ($entries as $index => $entry) {
                $this->extractFile($zip, $index, $directory.'/'.$entry['name'], $entry['size']);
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
