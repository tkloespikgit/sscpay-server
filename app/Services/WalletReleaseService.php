<?php

namespace App\Services;

use App\Support\WalletReleaseManifest as Manifest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class WalletReleaseService
{
    private const RETAINED_VERSIONS = 4;

    public function __construct(private WalletArtifactPublisher $publisher) {}

    /** A server-side override may pin a channel, but must never cross deployment branches. */
    public static function activeChannel(): ?string
    {
        $channel = config('wallet-release.channel', 'main');
        $branch = config('wallet-release.branch');
        if ($branch !== null && $branch !== $channel) {
            return null;
        }
        if ($channel === 'main' || ($channel === 'dev' && in_array(config('app.env'), ['local', 'testing', 'staging'], true))) {
            return $channel;
        }

        return null;
    }

    private function channel(): string
    {
        return self::activeChannel() ?? throw new RuntimeException('钱包发布渠道与部署分支或站点环境不匹配。');
    }

    public function targetVersion(): string
    {
        $package = json_decode(File::get(config('wallet-release.package')), true, 32, JSON_THROW_ON_ERROR);
        $version = $package['version'] ?? null;
        if (($package['name'] ?? null) !== 'sscpay-wallet' || ! Manifest::validVersion($version)) {
            throw new RuntimeException('无法识别钱包版本。');
        }

        if ($this->channel() === 'main') {
            return $version;
        }

        $tree = config('wallet-release.tree');
        if (! is_string($tree) || ! Manifest::validVersion($version.'-dev.'.$tree, 'dev')) {
            throw new RuntimeException('无法确认钱包测试版的源码版本。');
        }

        return $version.'-dev.'.$tree;
    }

    /** Read-only status for the download dialog. */
    public function buildStatus(?string $installed): string
    {
        try {
            if (! filled(config('wallet-release.public_key'))) {
                return 'disabled';
            }
            $version = $this->targetVersion();
            Manifest::decodePublicKey(config('wallet-release.public_key'));
            if (($installed === null && $this->latestVersion() !== null)
                || ($installed && $installed !== $version && Cache::has($this->failureKey($installed)))
                || Cache::has($this->failureKey($version))) {
                return 'sync_failed';
            }
            if ($installed === $version || ($this->channel() === 'main' && $installed && version_compare($installed, $version, '>'))) {
                return 'published';
            }

            return 'waiting';
        } catch (Throwable) {
            return 'sync_failed';
        }
    }

    private function failureKey(string $version): string
    {
        return 'wallet-sync-failed:'.hash('sha256', gethostname().':'.$this->root().':'.$version);
    }

    private function recordFailure(string $version, bool $failed): void
    {
        if (app()->bound('cache')) {
            rescue(fn () => $failed
                ? Cache::put($this->failureKey($version), true, 86400)
                : Cache::forget($this->failureKey($version)), report: false);
        }
    }

    /** @return array{version:string,status:string} */
    public function sync(bool $dryRun = false): array
    {
        return $this->synchronize($dryRun);
    }

    /**
     * The caller must remove its private upload in all outcomes. The scheduler only reads offline deliveries.
     *
     * @return array{version:string,status:string}
     */
    public function publishBundle(string $path, string $expectedVersion): array
    {
        return $this->synchronize(false, $path, $expectedVersion);
    }

    /** @return array{version:string,status:string} */
    private function synchronize(bool $dryRun, ?string $bundle = null, ?string $expectedVersion = null): array
    {
        if (! filled(config('wallet-release.public_key'))) {
            return ['status' => 'disabled', 'version' => ''];
        }
        $version = $this->targetVersion();
        if ($bundle !== null && $expectedVersion !== $version) {
            throw new RuntimeException('钱包上传版本与当前部署目标不符。');
        }
        if (version_compare(explode('-', $version, 2)[0], '0.8.0', '<=')) {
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
        if (is_link($root.'/.sync.lock')) {
            throw new RuntimeException('钱包发布锁无效。');
        }
        $lock = fopen($root.'/.sync.lock', 'c');
        if (! $lock) {
            throw new RuntimeException('钱包发布目录不可用。');
        }

        try {
            if (! flock($lock, LOCK_EX | LOCK_NB)) {
                return ['status' => 'busy', 'version' => $version];
            }

            $status = $this->publish($version, false, $bundle);
            if (in_array($status, ['published', 'unchanged', 'older'], true)) {
                $this->recordFailure($version, false);
                try {
                    $this->retainRecentReleases();
                } catch (Throwable $exception) {
                    Log::warning('钱包发布已核验，历史版本清理未完成，下次同步重试。', ['exception' => $exception::class]);
                }
            }

            return compact('status', 'version');
        } catch (Throwable $exception) {
            $this->recordFailure($version, true);
            throw $exception;
        } finally {
            fclose($lock);
        }
    }

    private function publish(string $version, bool $dryRun, ?string $bundle = null): string
    {
        $channel = $this->channel();
        $dev = $channel === 'dev';
        $snapshot = $dryRun ? null : $this->configurationSnapshot();
        $current = $this->latestVersion();
        if ($current === $version || (! $dev && $current !== null && version_compare($version, $current, '<'))) {
            $this->inspect($current, ! $dryRun);

            return $version === $current ? 'unchanged' : 'older';
        }

        $root = $this->root();
        if ($dev && is_dir($root.'/'.$version)) {
            // A previously deployed tree may be checked out again. Revalidate before switching back.
            $this->inspect($version, ! $dryRun);
            if ($bundle !== null) {
                throw new RuntimeException('已保留的开发版需通过同步重新启用，不允许覆盖。');
            }

            return $dryRun ? 'ready' : $this->activateDev($version, $snapshot);
        }

        $source = $bundle ?? $this->localIncoming($version, $channel);
        if ($source === null) {
            return 'pending';
        }
        if ($dryRun) {
            $this->inspect($version, false, $source);

            return 'ready';
        }

        // Readers see either complete version. A crash before rename leaves only a hidden staging directory.
        $stage = $root.'/.pending-'.bin2hex(random_bytes(16));
        if (! mkdir($stage, 0700)) {
            throw new RuntimeException('无法创建临时发布目录。');
        }

        try {
            if ($bundle === null) {
                $this->stageLocalFiles($source, $stage, $version);
            } else {
                $this->publisher->stage($bundle, $stage, $version, $channel);
            }

            $this->inspect($version, true, $stage);
            $layout = json_encode(array_keys(Manifest::PLATFORMS), JSON_THROW_ON_ERROR);
            if (File::put($stage.'/platforms.json', $layout) !== strlen($layout)) {
                throw new RuntimeException('无法保存钱包发布平台记录。');
            }
            if (app()->isDownForMaintenance() || $version !== $this->targetVersion() || $snapshot !== $this->configurationSnapshot()) {
                return 'deferred';
            }
            if (is_link($root.'/'.$version) || file_exists($root.'/'.$version) || ! rename($stage, $root.'/'.$version)) {
                throw new RuntimeException('无法切换钱包发布目录。');
            }
        } finally {
            if (is_dir($stage)) {
                File::deleteDirectory($stage);
            }
        }

        return $dev ? $this->activateDev($version, $snapshot) : 'published';
    }

    /** A new deployment can replace the cached wallet tree without changing package.json. */
    private function configurationSnapshot(): ?string
    {
        $path = app()->getCachedConfigPath();
        clearstatcache(true, $path);

        return is_file($path) ? (hash_file('sha256', $path) ?: throw new RuntimeException('无法确认部署配置。')) : null;
    }

    private function activateDev(string $version, ?string $snapshot): string
    {
        if (app()->isDownForMaintenance() || $version !== $this->targetVersion() || $snapshot !== $this->configurationSnapshot()) {
            return 'deferred';
        }

        // Trees have no ordering. Only the last fully verified deployment changes this pointer.
        $pointer = $this->root().'/.current';
        $temp = $pointer.'-'.bin2hex(random_bytes(16));
        try {
            if (File::put($temp, $version) !== strlen($version) || ! rename($temp, $pointer)) {
                throw new RuntimeException('无法切换钱包测试版本。');
            }
        } finally {
            if (is_file($temp)) {
                File::delete($temp);
            }
        }

        return 'published';
    }

    /** Offline delivery must never use the site's default storage disk. */
    private function localIncoming(string $version, string $channel): ?string
    {
        $disk = config('filesystems.disks.local');
        if (($disk['driver'] ?? null) !== 'local' || ($disk['visibility'] ?? null) === 'public') {
            throw new RuntimeException('钱包制品必须来自本地私有目录。');
        }

        $directory = Storage::disk('local')->path(rtrim(Manifest::incomingPath($channel, $version), '/'));
        if (is_link($directory) || is_link(dirname($directory)) || ($channel === 'dev' && is_link(dirname($directory, 2)))) {
            throw new RuntimeException('钱包投递目录无效。');
        }
        foreach (array_keys(Manifest::PLATFORMS) as $platform) {
            if (! is_file($directory.'/'.Manifest::filename($version, $platform).'.sig')) {
                return null;
            }
        }

        return $directory;
    }

    private function stageLocalFiles(string $source, string $stage, string $version): void
    {
        $release = $this->inspect($version, false, $source);
        foreach ($release['platforms'] as ['file' => $file, 'bytes' => $bytes]) {
            $input = fopen($source.'/'.$file, 'rb');
            $output = null;
            try {
                $output = fopen($stage.'/'.$file, 'xb');
                if (! $input || ! $output || stream_copy_to_stream($input, $output, $bytes + 1) !== $bytes || ! fsync($output)
                    || ! File::copy($source.'/'.$file.'.json', $stage.'/'.$file.'.json')
                    || ! File::copy($source.'/'.$file.'.sig', $stage.'/'.$file.'.sig')) {
                    throw new RuntimeException('钱包制品写入不完整。');
                }
            } finally {
                if (is_resource($input)) {
                    fclose($input);
                }
                if (is_resource($output)) {
                    fclose($output);
                }
            }
        }
    }

    private function root(): string
    {
        $path = config('wallet-release.directory');
        if (! is_string($path) || $path === '' || is_link($path)) {
            throw new RuntimeException('钱包发布目录无效。');
        }

        if ($this->channel() === 'dev') {
            $path .= '/dev';
            if (is_link($path)) {
                throw new RuntimeException('钱包测试版目录无效。');
            }
        }

        return $path;
    }

    /** Called under the channel's publish lock, only after verifying the active release. */
    private function retainRecentReleases(): void
    {
        $root = $this->root();
        $channel = $this->channel();
        $active = $this->latestVersion();
        if ($active === null) {
            return;
        }

        $versions = [];
        foreach (new \FilesystemIterator($root) as $entry) {
            $version = $entry->getFilename();
            if (Manifest::validVersion($version, $channel) && ! $entry->isLink() && $entry->isDir()) {
                $versions[$version] = $entry->getMTime();
            }
        }

        $history = $root.'/.recent';
        $previous = '';
        if ($channel === 'dev') {
            // Tree hashes have no chronological order. Use directory times only for pre-upgrade history.
            if (is_link($history) || (file_exists($history) && (! is_file($history) || filesize($history) > 512))) {
                throw new RuntimeException('钱包测试版历史记录无效。');
            }
            $previous = is_file($history) ? File::get($history) : '';
            arsort($versions, SORT_NUMERIC);
            $priority = array_flip(explode("\n", $previous));
            $versions = array_intersect_key($priority, $versions) + $versions;
        } else {
            if (count($versions) <= self::RETAINED_VERSIONS) {
                return;
            }
            uksort($versions, static fn (string $a, string $b): int => version_compare($b, $a));
        }

        $keep = [$active];
        $needsPruning = count($versions) > self::RETAINED_VERSIONS;
        foreach (array_keys($versions) as $version) {
            if ($version === $active) {
                continue;
            }
            try {
                $release = $this->inspect($version, $needsPruning && count($keep) < self::RETAINED_VERSIONS);
            } catch (Throwable) {
                // An unknown or incomplete directory must neither displace a good release nor be deleted.
                continue;
            }
            if (count($keep) < self::RETAINED_VERSIONS) {
                $keep[] = $version;

                continue;
            }

            $folder = $root.'/'.$version;
            $files = count($release['platforms']) * 3 + (int) is_file($folder.'/platforms.json');
            if (is_link($folder) || iterator_count(new \FilesystemIterator($folder)) !== $files) {
                continue;
            }
            File::deleteDirectory($folder);
            if (is_dir($folder)) {
                throw new RuntimeException('无法清理钱包历史版本。');
            }
        }

        if ($channel === 'dev' && $previous !== implode("\n", $keep)) {
            File::replace($history, implode("\n", $keep), 0600);
        }
    }

    private function latestVersion(): ?string
    {
        $root = $this->root();
        if (! is_dir($root)) {
            return null;
        }
        if ($this->channel() === 'dev') {
            $pointer = $root.'/.current';
            if (! is_link($pointer) && ! file_exists($pointer)) {
                return null;
            }
            $version = ! is_link($pointer) && is_file($pointer) && filesize($pointer) <= 80 ? File::get($pointer) : null;
            if (! Manifest::validVersion($version, 'dev')) {
                throw new RuntimeException('当前钱包测试版本无效。');
            }

            return $version;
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
        if ($this->channel() === 'main' && ! is_link($marker) && ! file_exists($marker)) {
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
    private function inspect(string $version, bool $verifyArchives = false, ?string $incoming = null): array
    {
        $folder = $incoming ?? $this->root().'/'.$version;
        if (is_link($folder) || version_compare(explode('-', $version, 2)[0], '0.8.0', '<=')) {
            throw new RuntimeException('无效的钱包发布版本。');
        }

        $platforms = [];
        $expected = $incoming === null ? $this->installedPlatforms($folder, $version) : array_keys(Manifest::PLATFORMS);
        foreach ($expected as $platform) {
            $path = $folder.'/'.Manifest::filename($version, $platform);
            foreach (['' => 1073741824, '.sig' => SODIUM_CRYPTO_SIGN_BYTES, '.json' => Manifest::MAX_MANIFEST] as $suffix => $max) {
                $file = $path.$suffix;
                if (is_link($file) || ! is_file($file) || filesize($file) > $max) {
                    throw new RuntimeException('本地钱包版本不完整。');
                }
            }
            $entry = Manifest::verify($version, $platform, File::get($path.'.json'), File::get($path.'.sig'), config('wallet-release.public_key'), $this->channel());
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

    /** @return array{manifest:string,signature:string}|null */
    public function signedUpdateManifest(string $platform): ?array
    {
        if (self::activeChannel() !== 'main') {
            return null;
        }
        $release = $this->current();
        $entry = $release['platforms'][$platform] ?? null;
        if ($entry === null) {
            return null;
        }

        try {
            $path = $this->root().'/'.$release['version'].'/'.$entry['file'];
            $json = File::get($path.'.json');
            $signature = File::get($path.'.sig');
            // Verify the exact bytes returned to the client, including whitespace and final LF.
            if (Manifest::verify($release['version'], $platform, $json, $signature, config('wallet-release.public_key')) !== $entry) {
                return null;
            }

            return ['manifest' => base64_encode($json), 'signature' => base64_encode($signature)];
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
            $this->recordFailure($version, true);

            return null;
        }

        return $path.$suffix;
    }
}
