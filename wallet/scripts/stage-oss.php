<?php

declare(strict_types=1);

use App\Support\WalletReleaseManifest as Manifest;
use OSS\Credentials\StaticCredentialsProvider;
use OSS\OssClient;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require dirname(__DIR__, 2).'/vendor/autoload.php';

function verifyWalletObject(OssClient $oss, string $bucket, string $object, string $path): void
{
    $stream = tmpfile();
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
function stageWalletObjects(OssClient $oss, string $bucket, string $prefix, string $dir, string $version, string $key): void
{
    if (! Manifest::validVersion($version) || version_compare($version, '0.8.0', '<=')
        || ! preg_match('#^(?:[a-zA-Z0-9_-][a-zA-Z0-9_.-]*/)*$#D', $prefix)
        || ! in_array($oss->getBucketVersioning($bucket), [null, ''], true)) {
        throw new RuntimeException('版本、路径或存储桶配置无效。');
    }
    $files = $signatures = [];
    foreach (array_keys(Manifest::PLATFORMS) as $platform) {
        $file = Manifest::filename($version, $platform);
        $path = $dir.'/'.$file;
        $entry = Manifest::verify($version, $platform, file_get_contents($path.'.json'), file_get_contents($path.'.sig'), $key);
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
        $object = $prefix.'wallet-incoming/'.$version.'/'.$file;
        $path = $dir.'/'.$file;
        if ($oss->doesObjectExist($bucket, $object)) {
            verifyWalletObject($oss, $bucket, $object, $path);
        } else {
            $pending[$object] = $path;
        }
    }
    foreach ($pending as $object => $path) {
        $oss->uploadFile($bucket, $object, $path, [OssClient::OSS_HEADERS => [
            'x-oss-forbid-overwrite' => 'true',
            OssClient::OSS_OBJECT_ACL => OssClient::OSS_ACL_TYPE_PRIVATE,
        ]]);
        verifyWalletObject($oss, $bucket, $object, $path);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    try {
        $region = getenv('WALLET_OSS_REGION');
        $bucket = getenv('WALLET_OSS_BUCKET');
        if (getenv('GITHUB_ACTIONS') !== 'true' || getenv('GITHUB_EVENT_NAME') !== 'push'
            || getenv('GITHUB_REF') !== 'refs/heads/main' || getenv('GITHUB_REF_PROTECTED') !== 'true'
            || ! $region || ! preg_match('/^[a-z0-9-]+$/D', $region)
            || ! $bucket || ! preg_match('/^[a-z0-9-]+$/D', $bucket)
            || ! getenv('WALLET_OSS_ACCESS_KEY_ID') || ! getenv('WALLET_OSS_ACCESS_KEY_SECRET')) {
            throw new RuntimeException('仅允许在受保护的发布环境上传。');
        }
        $oss = new OssClient([
            'provider' => new StaticCredentialsProvider(getenv('WALLET_OSS_ACCESS_KEY_ID'), getenv('WALLET_OSS_ACCESS_KEY_SECRET')),
            'endpoint' => 'https://oss-'.$region.'.aliyuncs.com',
            'region' => $region,
            'signatureVersion' => OssClient::OSS_SIGNATURE_VERSION_V4,
        ]);
        $oss->setTimeout(300);
        $oss->setConnectTimeout(15);
        $oss->setMaxTries(2);
        $prefix = trim((string) getenv('WALLET_OSS_PREFIX'), '/');
        $version = json_decode(file_get_contents(dirname(__DIR__).'/package.json'), true, flags: JSON_THROW_ON_ERROR)['version'];
        stageWalletObjects($oss, $bucket, $prefix === '' ? '' : $prefix.'/', dirname(__DIR__).'/release/stable', $version, getenv('WALLET_RELEASE_PUBLIC_KEY'));
        echo "正式包、清单与签名已写入私有暂存区并完成回读校验。\n";
    } catch (Throwable) {
        fwrite(STDERR, "暂存失败，请核对签名、OSS 权限、版本控制和同版内容。仅可重试同一构建。\n");
        exit(1);
    }
}
