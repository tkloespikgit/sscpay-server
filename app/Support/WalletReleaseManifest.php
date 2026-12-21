<?php

namespace App\Support;

use UnexpectedValueException;

final class WalletReleaseManifest
{
    public const PLATFORMS = ['darwin-arm64' => 'zip', 'linux-x64' => 'tar.gz', 'win32-x64' => 'exe'];

    public const MAX_MANIFEST = 2048;

    private const BASE_VERSION = '(?:0|[1-9][0-9]{0,5})(?:\.(?:0|[1-9][0-9]{0,5})){2}';

    private const DEV_SUFFIX = '-dev\.[0-9a-f]{40}';

    public const DOWNLOAD_VERSION = self::BASE_VERSION.'(?:'.self::DEV_SUFFIX.')?';

    /** The site reads and writes wallet objects independently of the business disk prefix. */
    public static function ossPrefix(string $channel): string
    {
        if (! in_array($channel, ['dev', 'main'], true)) {
            throw new UnexpectedValueException('无效的钱包发布渠道。');
        }

        return 'sscpay-wallet/'.$channel;
    }

    public static function incomingPath(string $channel, string $version): string
    {
        if (! self::validVersion($version, $channel)) {
            throw new UnexpectedValueException('钱包发布版本与渠道不匹配。');
        }

        return ($channel === 'dev' ? 'wallet-incoming/dev/' : 'wallet-incoming/').$version.'/';
    }

    public static function validVersion(mixed $version, string $channel = 'main'): bool
    {
        return is_string($version) && in_array($channel, ['main', 'dev'], true)
            && preg_match('/^'.self::BASE_VERSION.($channel === 'dev' ? self::DEV_SUFFIX : '').'$/D', $version) === 1;
    }

    public static function filename(string $version, string $platform): string
    {
        if (! preg_match('/^'.self::DOWNLOAD_VERSION.'$/D', $version) || ! isset(self::PLATFORMS[$platform])) {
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
    public static function verify(string $version, string $platform, string $json, string $signature, string $publicKey, string $channel = 'main'): array
    {
        if (! self::validVersion($version, $channel)
            || strlen($json) > self::MAX_MANIFEST || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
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
            'format' => $channel === 'dev' ? 'sscpay-wallet-dev-v1' : 'sscpay-wallet-release-v1',
            'version' => $version,
            'platform' => $platform,
            'file' => $file,
            'bytes' => $bytes,
            'sha256' => $sha256,
        ];
        $canonical = str_replace("\n    ", "\n  ", json_encode($expected, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT))."\n";
        if (! hash_equals($canonical, $json)) {
            throw new UnexpectedValueException('仅接受与发布渠道、版本、平台和文件名一致的发行清单。');
        }

        return compact('file', 'bytes', 'sha256');
    }
}
