<?php

namespace App\Services;

use App\Support\WalletReleaseManifest as Manifest;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class WalletReleaseService
{
    private function packageVersion(): string
    {
        $package = json_decode(File::get(config('wallet-release.package')), true, 32, JSON_THROW_ON_ERROR);
        $version = $package['version'] ?? null;
        if (($package['name'] ?? null) !== 'sscpay-wallet' || ! Manifest::validVersion($version)) {
            throw new RuntimeException('无法识别钱包版本。');
        }

        return $version;
    }

    /** @return array{version:string,status:string} */
    public function sync(bool $dryRun = false): array
    {
        $version = $this->packageVersion();
        if (! filled(config('wallet-release.public_key')) || version_compare($version, '0.8.0', '<=')) {
            return ['status' => 'disabled', 'version' => $version];
        }
        if (app()->isDownForMaintenance()) {
            return ['status' => 'deferred', 'version' => $version];
        }
        Manifest::decodePublicKey(config('wallet-release.public_key'));
        if ($dryRun) {
            return ['status' => $this->publish($version, true), 'version' => $version];
        }

        $root = $this->root();
        File::ensureDirectoryExists($root, 0700);
        $lock = fopen($root.'/.sync.lock', 'c');
        if (! $lock) {
            throw new RuntimeException('钱包发布目录不可用。');
        }

        try {
            if (! flock($lock, LOCK_EX | LOCK_NB)) {
                return ['status' => 'busy', 'version' => $version];
            }

            return ['status' => $this->publish($version, false), 'version' => $version];
        } finally {
            fclose($lock);
        }
    }

    private function publish(string $version, bool $dryRun): string
    {
        $current = $this->latestVersion();
        if ($current !== null && version_compare($version, $current, '<=')) {
            $this->inspect($current, ! $dryRun);

            return $version === $current ? 'unchanged' : 'older';
        }

        $source = $this->source();
        $prefix = 'wallet-incoming/'.$version.'/';
        $files = [];
        foreach (array_keys(Manifest::PLATFORMS) as $platform) {
            $file = Manifest::filename($version, $platform);
            if (! $source->fileExists($prefix.$file.'.sig')) {
                return 'pending';
            }
            $json = $this->metadata($source, $prefix.$file.'.json', Manifest::MAX_MANIFEST);
            $signature = $this->metadata($source, $prefix.$file.'.sig', SODIUM_CRYPTO_SIGN_BYTES);
            $entry = Manifest::verify($version, $platform, $json, $signature, config('wallet-release.public_key'));
            $this->checkSource($source, $prefix.$file);
            if ($source->size($prefix.$file) !== $entry['bytes']) {
                throw new RuntimeException('安装包大小与签名清单不符。');
            }
            $files[] = compact('file', 'entry', 'json', 'signature');
        }
        if ($dryRun) {
            return 'ready';
        }

        // Readers see either complete version. A crash before rename leaves only a hidden staging directory.
        $root = $this->root();
        $stage = $root.'/.pending-'.bin2hex(random_bytes(16));
        if (! mkdir($stage, 0700)) {
            throw new RuntimeException('无法创建临时发布目录。');
        }

        try {
            foreach ($files as ['file' => $file, 'entry' => $entry, 'json' => $json, 'signature' => $signature]) {
                $target = $stage.'/'.$file;
                $this->copyArchive($source, $prefix.$file, $target, $entry['bytes']);
                if (! hash_equals($entry['sha256'], hash_file('sha256', $target))
                    || File::put($target.'.json', $json) !== strlen($json)
                    || File::put($target.'.sig', $signature) !== strlen($signature)) {
                    throw new RuntimeException('钱包制品校验或写入失败。');
                }
            }
            $layout = json_encode(array_keys(Manifest::PLATFORMS), JSON_THROW_ON_ERROR);
            if (File::put($stage.'/platforms.json', $layout) !== strlen($layout)) {
                throw new RuntimeException('无法保存钱包发布平台记录。');
            }
            if (app()->isDownForMaintenance() || $version !== $this->packageVersion()) {
                return 'deferred';
            }
            if (file_exists($root.'/'.$version) || ! rename($stage, $root.'/'.$version)) {
                throw new RuntimeException('无法切换钱包发布目录。');
            }
        } finally {
            if (is_dir($stage)) {
                File::deleteDirectory($stage);
            }
        }

        return 'published';
    }

    private function source(): FilesystemAdapter
    {
        $disk = config('wallet-release.disk');
        if ($disk === 'local' && config('filesystems.disks.local.visibility') !== 'public') {
            return Storage::disk('local');
        }
        if ($disk !== 'oss') {
            throw new RuntimeException('钱包制品存储必须是本地私有目录或 HTTPS OSS。');
        }

        $config = config('filesystems.disks.oss');
        $dedicated = config('wallet-release.oss');
        if (filled($dedicated['bucket'] ?? null)) {
            if (! preg_match('/^[a-z0-9-]+$/D', (string) $dedicated['region'])
                || ! filled($dedicated['access_key_id']) || ! filled($dedicated['access_key_secret'])) {
                throw new RuntimeException('请配置钱包独立存储的地域及只读凭据。');
            }
            $config = $dedicated + [
                'driver' => 'oss', 'endpoint' => 'https://oss-'.$dedicated['region'].'.aliyuncs.com',
                'signatureVersion' => 'v4', 'use_ssl' => true, 'internal' => null, 'domain' => null, 'is_cname' => false,
            ];
        }
        if (! $config['use_ssl'] || ($config['visibility'] ?? null) === 'public') {
            throw new RuntimeException('请使用 HTTPS 私有 OSS。');
        }

        return Storage::build(array_replace($config, [
            'connect_timeout' => 5, 'timeout' => 180, 'max_retries' => 0, 'throw' => true,
        ]));
    }

    private function copyArchive(FilesystemAdapter $disk, string $path, string $target, int $bytes): void
    {
        $input = $disk->readStream($path);
        if (! is_resource($input)) {
            throw new RuntimeException('钱包制品读取失败。');
        }
        try {
            $output = fopen($target, 'xb');
            if (! $output) {
                throw new RuntimeException('无法暂存钱包制品。');
            }
            try {
                if (stream_copy_to_stream($input, $output, $bytes + 1) !== $bytes || ! fsync($output)) {
                    throw new RuntimeException('钱包制品写入不完整。');
                }
            } finally {
                fclose($output);
            }
        } finally {
            fclose($input);
        }
    }

    private function checkSource(FilesystemAdapter $disk, string $path): void
    {
        if (config('wallet-release.disk') === 'local' && (is_link($disk->path($path)) || ! is_file($disk->path($path)))) {
            throw new RuntimeException('钱包制品必须是常规文件。');
        }
    }

    private function metadata(FilesystemAdapter $disk, string $path, int $limit): string
    {
        $this->checkSource($disk, $path);
        $size = $disk->size($path);
        if ($size < 1 || $size > $limit) {
            throw new RuntimeException('钱包清单或签名长度无效。');
        }
        $data = $disk->get($path);
        if (! is_string($data) || strlen($data) !== $size) {
            throw new RuntimeException('钱包清单或签名读取失败。');
        }

        return $data;
    }

    private function root(): string
    {
        $path = config('wallet-release.directory');
        if (! is_string($path) || $path === '' || is_link($path)) {
            throw new RuntimeException('钱包发布目录无效。');
        }

        return $path;
    }

    private function latestVersion(): ?string
    {
        $root = $this->root();
        if (! is_dir($root)) {
            return null;
        }
        $latest = null;
        foreach (new \DirectoryIterator($root) as $entry) {
            $version = $entry->getFilename();
            if (Manifest::validVersion($version) && $entry->isDir() && ($latest === null || version_compare($version, $latest, '>'))) {
                $latest = $version;
            }
        }

        return $latest;
    }

    /** @return list<string> */
    private function installedPlatforms(string $folder, string $version): array
    {
        // Only pre-Windows local releases lack the layout marker and all three Windows files.
        $marker = $folder.'/platforms.json';
        if (! is_link($marker) && ! file_exists($marker)) {
            $windows = $folder.'/'.Manifest::filename($version, 'win32-x64');
            foreach (['', '.sig', '.json'] as $suffix) {
                if (is_link($windows.$suffix) || file_exists($windows.$suffix)) {
                    throw new RuntimeException('本地钱包发布平台记录缺失。');
                }
            }

            return ['darwin-arm64', 'linux-x64'];
        }

        $platforms = array_keys(Manifest::PLATFORMS);
        $layout = json_encode($platforms, JSON_THROW_ON_ERROR);
        if (is_link($marker) || ! is_file($marker) || filesize($marker) !== strlen($layout) || File::get($marker) !== $layout) {
            throw new RuntimeException('本地钱包发布平台记录无效。');
        }

        return $platforms;
    }

    /** @return array{version:string,platforms:array<string,array{file:string,bytes:int,sha256:string}>} */
    private function inspect(string $version, bool $verifyArchives = false): array
    {
        $folder = $this->root().'/'.$version;
        if (is_link($folder) || version_compare($version, '0.8.0', '<=')) {
            throw new RuntimeException('无效的钱包发布版本。');
        }

        $platforms = [];
        foreach ($this->installedPlatforms($folder, $version) as $platform) {
            $path = $folder.'/'.Manifest::filename($version, $platform);
            foreach (['' => 1073741824, '.sig' => SODIUM_CRYPTO_SIGN_BYTES, '.json' => Manifest::MAX_MANIFEST] as $suffix => $max) {
                $file = $path.$suffix;
                if (is_link($file) || ! is_file($file) || filesize($file) > $max) {
                    throw new RuntimeException('本地钱包版本不完整。');
                }
            }
            $entry = Manifest::verify($version, $platform, File::get($path.'.json'), File::get($path.'.sig'), config('wallet-release.public_key'));
            if (filesize($path) !== $entry['bytes'] || ($verifyArchives && hash_file('sha256', $path) !== $entry['sha256'])) {
                throw new RuntimeException('本地钱包制品与清单不符。');
            }
            $platforms[$platform] = $entry;
        }

        return compact('version', 'platforms');
    }

    /** @return array{version:string,platforms:array<string,array{file:string,bytes:int,sha256:string}>}|null */
    public function current(bool $verifyArchives = false): ?array
    {
        if (! filled(config('wallet-release.public_key'))) {
            return null;
        }

        try {
            $version = $this->latestVersion();

            return $version !== null ? $this->inspect($version, $verifyArchives) : null;
        } catch (Throwable) {
            return null;
        }
    }

    public function downloadPath(string $version, string $platform, string $part): ?string
    {
        $suffix = ['archive' => '', 'manifest' => '.json', 'signature' => '.sig'][$part] ?? null;
        $release = $this->current();
        if ($suffix === null || $release === null || $release['version'] !== $version || ! isset($release['platforms'][$platform])) {
            return null;
        }
        $entry = $release['platforms'][$platform];
        $path = $this->root().'/'.$version.'/'.$entry['file'];
        if ($part === 'archive' && hash_file('sha256', $path) !== $entry['sha256']) {
            return null;
        }

        return $path.$suffix;
    }
}
