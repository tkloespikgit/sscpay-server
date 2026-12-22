<?php

namespace App\Services;

use App\Support\WalletReleaseManifest;
use Closure;
use Illuminate\Support\Facades\File;
use RuntimeException;
use UnexpectedValueException;
use ZipArchive;

final readonly class WalletReleaseUpload
{
    public const CHUNK_BYTES = 896 * 1024;

    public function __construct(private WalletReleaseService $releases) {}

    public function availableVersion(): ?string
    {
        if (! class_exists(ZipArchive::class) || ! extension_loaded('sodium') || blank(config('wallet-release.public_key'))) {
            return null;
        }

        WalletReleaseManifest::decodePublicKey(config('wallet-release.public_key'));
        $version = $this->releases->targetVersion();

        return version_compare(explode('-', $version, 2)[0], '0.8.0', '>') ? $version : null;
    }

    public function alreadyPublished(?string $current, string $version): bool
    {
        return $current === $version || ($current !== null && WalletReleaseService::activeChannel() === 'main'
            && version_compare($current, $version, '>'));
    }

    /** @return array{status: string, version?: string, offset?: int} */
    public function append(int $userId, string $upload, string $version, int $size, int $offset, string $chunk): array
    {
        if ($this->availableVersion() !== $version) {
            return ['status' => 'deferred'];
        }

        if ($size < 1 || $size > WalletArtifactPublisher::MAX_BUNDLE_BYTES || $offset < 0 || $offset >= $size
            || $offset % self::CHUNK_BYTES !== 0 || strlen($chunk) !== min(self::CHUNK_BYTES, $size - $offset)
            || ($offset === 0 && ! str_starts_with($chunk, "PK\x03\x04"))) {
            throw new UnexpectedValueException('Invalid wallet ZIP chunk.');
        }

        return $this->locked(function (string $directory) use ($userId, $upload, $version, $size, $offset, $chunk): array {
            $prefix = $directory.'/'.$userId.'-';
            $path = $prefix.hash('sha256', $version.':'.$size.':'.$upload).'.part';

            if ($offset === 0) {
                $current = $this->releases->current()['version'] ?? null;
                if ($this->alreadyPublished($current, $version)) {
                    return ['status' => $current === $version ? 'unchanged' : 'older'];
                }

                // Each administrator can hold at most one incomplete bundle on this node.
                foreach (glob($prefix.'*.part') ?: [] as $previous) {
                    unlink($previous);
                }
            } elseif (is_link($path) || ! is_file($path)) {
                return ['status' => 'out_of_order'];
            } elseif (filesize($path) !== $offset) {
                // The previous response may have been lost after a successful write.
                $next = $offset + strlen($chunk);
                if ($next < $size && filesize($path) === $next && file_get_contents($path, false, null, $offset) === $chunk) {
                    return ['status' => 'uploading', 'offset' => $next];
                }

                return ['status' => 'out_of_order'];
            }

            $file = fopen($path, $offset === 0 ? 'xb' : 'ab');
            if (! $file) {
                throw new RuntimeException('Wallet upload storage unavailable.');
            }

            try {
                if (fwrite($file, $chunk) !== strlen($chunk) || ! fflush($file)) {
                    throw new RuntimeException('Incomplete wallet upload write.');
                }
            } finally {
                fclose($file);
            }

            $next = $offset + strlen($chunk);
            if ($next < $size) {
                return ['status' => 'uploading', 'offset' => $next];
            }

            $remove = true;
            try {
                clearstatcache(true, $path);
                $result = $this->releases->publishBundle($path, $version);
                if ($result['status'] === 'busy' && $offset > 0) {
                    // A scheduled integrity check owns the release lock. Retry only this last chunk.
                    $file = fopen($path, 'r+b');
                    if ($file) {
                        $remove = ! ftruncate($file, $offset);
                        fclose($file);
                    }
                }

                return $result;
            } finally {
                if ($remove) {
                    rescue(fn () => unlink($path), report: false);
                }
            }
        });
    }

    public function prune(): void
    {
        if (! is_dir($this->directory())) {
            return;
        }

        $this->locked(function (string $directory): array {
            $cutoff = now()->subHours(2)->getTimestamp();
            foreach (glob($directory.'/*.part') ?: [] as $path) {
                if (! is_link($path) && is_file($path) && filemtime($path) < $cutoff) {
                    unlink($path);
                }
            }

            return ['status' => 'pruned'];
        });
    }

    private function directory(): string
    {
        $root = config('wallet-release.directory');
        if (! is_string($root) || $root === '' || is_link($root)) {
            throw new RuntimeException('Invalid wallet release root.');
        }

        return $root.'/.uploads';
    }

    private function locked(Closure $operation): array
    {
        $directory = $this->directory();
        File::ensureDirectoryExists($directory, 0700);
        if (is_link($directory) || is_link($directory.'/.lock')) {
            throw new RuntimeException('Invalid wallet upload directory.');
        }

        $lock = fopen($directory.'/.lock', 'c');
        if (! $lock) {
            throw new RuntimeException('Wallet upload lock unavailable.');
        }

        try {
            if (! flock($lock, LOCK_EX | LOCK_NB)) {
                return ['status' => 'busy'];
            }

            return $operation($directory);
        } finally {
            fclose($lock);
        }
    }
}
