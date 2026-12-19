<?php

namespace App\Support;

use UnexpectedValueException;

final class WalletReleaseManifest
{
    public const PLATFORMS = ['darwin-arm64' => 'zip', 'linux-x64' => 'tar.gz', 'win32-x64' => 'exe'];

    public const MAX_MANIFEST = 2048;

    public static function validVersion(mixed $version): bool
    {
        return is_string($version) && preg_match('/^(?:0|[1-9]\d{0,5})(?:\.(?:0|[1-9]\d{0,5})){2}$/D', $version) === 1;
    }

    public static function filename(string $version, string $platform): string
    {
        if (! self::validVersion($version) || ! isset(self::PLATFORMS[$platform])) {
            throw new UnexpectedValueException('钱包版本或系统不受支持。');
        }

        return 'SSCPay-Wallet-'.$version.'-'.$platform.'.'.self::PLATFORMS[$platform];
    }

    public static function decodePublicKey(string $publicKey): string
    {
        $key = base64_decode($publicKey, true);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || base64_encode($key) !== $publicKey) {
            throw new UnexpectedValueException('钱包发布公钥无效。');
        }

        return $key;
    }

    /** @return array{file:string,bytes:int,sha256:string} */
    public static function verify(string $version, string $platform, string $json, string $signature, string $publicKey): array
    {
        if (strlen($json) > self::MAX_MANIFEST || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
            || ! sodium_crypto_sign_verify_detached($signature, $json, self::decodePublicKey($publicKey))) {
            throw new UnexpectedValueException('钱包发布签名无效。');
        }

        $data = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
        $bytes = $data['bytes'] ?? null;
        $sha256 = $data['sha256'] ?? null;
        if (! is_int($bytes) || $bytes < 1 || $bytes > 1073741824
            || ! is_string($sha256) || ! preg_match('/^[a-f0-9]{64}$/D', $sha256)) {
            throw new UnexpectedValueException('钱包文件大小或摘要无效。');
        }

        // Match the exact bytes emitted by the release signer, including order and trailing LF.
        $file = self::filename($version, $platform);
        $expected = [
            'format' => 'sscpay-wallet-release-v1',
            'version' => $version,
            'platform' => $platform,
            'file' => $file,
            'bytes' => $bytes,
            'sha256' => $sha256,
        ];
        $canonical = str_replace("\n    ", "\n  ", json_encode($expected, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT))."\n";
        if (! hash_equals($canonical, $json)) {
            throw new UnexpectedValueException('仅接受与当前版本、平台和文件名一致的正式发行清单。');
        }

        return compact('file', 'bytes', 'sha256');
    }
}
