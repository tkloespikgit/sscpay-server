import assert from 'node:assert/strict';
import { execFileSync, spawnSync } from 'node:child_process';
import { generateKeyPairSync } from 'node:crypto';
import { existsSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { buildVersion, isUpgrade, prepareManifests, releaseChannel, releaseUi, sealRelease } from '../scripts/release-ci.mjs';
import { archiveName, releaseName } from '../scripts/verify-release.mjs';

test('only increasing stable versions are eligible, with an explicit read-only mainnet label', () => {
    assert.equal(isUpgrade('0.8.0', null), false);
    assert.equal(isUpgrade('0.9.0', '0.9.0'), false);
    assert.equal(isUpgrade('0.9.0', '0.10.0'), false);
    assert.equal(isUpgrade('0.10.0', '0.9.0'), true);
    for (const bad of ['0.9.0-rc.1', '00.9.1', '1.2.3\n', '1.0.1000000']) {
        assert.throws(() => isUpgrade(bad, null));
    }
    assert.throws(() => releaseName('darwin-arm64', '0.8.0'));
    for (const path of ['ui/index.html', 'dist/src/renderer.js']) {
        const source = readFileSync(path, 'utf8');
        const stable = releaseUi(path, source, '0.10.0', true);
        assert.match(stable, /正式发布版 · 主网默认只读/);
        assert.doesNotMatch(stable, /验收候选版/);
        if (path.endsWith('.html')) assert.match(stable, /v0\.10\.0/);
        assert.match(releaseUi(path, source, '0.10.0', false), /验收候选版/);
    }
});

test('Windows signing stops before opening files when the caller omits an environment secret', () => {
    const { version } = JSON.parse(readFileSync('package.json'));
    for (const missing of ['WALLET_WINDOWS_PFX', 'WALLET_WINDOWS_PFX_PASSWORD']) {
        const result = spawnSync(process.execPath, ['scripts/sign-windows.mjs'], {
            encoding: 'utf8',
            env: {
                PATH: process.env.PATH, GITHUB_ACTIONS: 'true', GITHUB_EVENT_NAME: 'push',
                GITHUB_REF: 'refs/heads/dev', GITHUB_REF_PROTECTED: 'true',
                WALLET_RELEASE_CHANNEL: 'dev', VERSION: version, PHASE: 'payload',
                WALLET_WINDOWS_PFX: 'dummy-cert', WALLET_WINDOWS_PFX_PASSWORD: 'dummy-password', [missing]: '',
            },
        });
        assert.equal(result.status, 1);
        assert.match(result.stderr, /Windows 签名凭据未传入/);
        assert.doesNotMatch(result.stdout + result.stderr, /dummy-/);
    }
});

const mockOss = String.raw`
    require '../vendor/autoload.php';
    [$dir, $version, $key, $channel] = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
    $oss = new class extends OSS\OssClient {
        public array $objects = [];
        public ?string $versioning = null;
        public bool $interrupt = true;
        public bool $timeoutAfterPut = true;
        public bool $timeoutDuringRead = true;
        public function __construct() {}
        public string $acl = 'private';
        public function getBucketAcl($bucket, $options = null) { return $this->acl; }
        public function getBucketVersioning($bucket, $options = null) { return $this->versioning; }
        public function doesObjectExist($bucket, $object, $options = null) { return isset($this->objects[$object]); }
        public function getObject($bucket, $object, $options = null) {
            if ($this->timeoutDuringRead) {
                $this->timeoutDuringRead = false;
                fwrite($options[self::OSS_FILE_DOWNLOAD], 'partial');
                throw new OSS\Core\OssException('RequestCoreException: cURL error: timeout (28)');
            }
            fwrite($options[self::OSS_FILE_DOWNLOAD], $this->objects[$object]);
        }
        public function uploadFile($bucket, $object, $file, $options = null) {
            if ($this->interrupt && count($this->objects) === 3) throw new RuntimeException('interrupted');
            if ($options[self::OSS_HEADERS] !== ['x-oss-forbid-overwrite' => 'true', 'x-oss-object-acl' => 'private']
                || isset($this->objects[$object])) throw new LogicException('invalid write');
            $this->objects[$object] = file_get_contents($file);
            if ($this->timeoutAfterPut) {
                $this->timeoutAfterPut = false;
                throw new OSS\Core\OssException('RequestCoreException: cURL error: timeout (28)');
            }
        }
    };
    $download = new class($dir) extends App\Services\WalletArtifactDownload {
        public function __construct(private string $dir) {}
        public function download(string $version, string $channel, string $destination): bool {
            $zip = new ZipArchive;
            if ($zip->open($destination, ZipArchive::CREATE | ZipArchive::EXCL) !== true) throw new LogicException('zip');
            foreach (glob($this->dir.'/SSCPay-Wallet-'.$version.'-*') as $file) $zip->addFile($file, basename($file));
            return $zip->close();
        }
    };
    $publisher = new App\Services\WalletArtifactPublisher($download, new Illuminate\Filesystem\Filesystem);
    $publish = function ($prefix) use ($oss, $publisher, $dir, $version, $key, $channel) {
        $adapter = new AlphaSnow\Flysystem\Aliyun\AliyunAdapter($oss, 'bucket', $prefix);
        $disk = new Illuminate\Filesystem\FilesystemAdapter(new League\Flysystem\Filesystem($adapter), $adapter);
        if (!$publisher->publish($disk, $dir, $version, $key, $channel)) throw new LogicException('not published');
    };
    $upload = fn () => $publish("sscpay-wallet/$channel/");
    foreach (['', 'private/', $channel === 'dev' ? 'sscpay-wallet/main/' : 'sscpay-wallet/dev/'] as $wrongPrefix) {
        try {
            $publish($wrongPrefix);
            throw new LogicException('wrong prefix accepted');
        } catch (RuntimeException $e) {
            if ($oss->objects) throw new LogicException('wrong prefix written');
        }
    }
    $reject = function () use ($upload) {
        try { $upload(); } catch (RuntimeException $e) { return; }
        throw new LogicException('expected failure');
    };
    $oss->acl = 'public-read';
    $reject();
    if ($oss->objects) throw new LogicException('public write');
    $oss->acl = 'private';
    $oss->versioning = 'Suspended';
    $reject();
    if ($oss->objects) throw new LogicException('versioned write');
    $oss->versioning = null;
    $reject();
    if (count($oss->objects) !== 3) throw new LogicException('missing partial upload');
    $oss->interrupt = false;
    $upload();
    $upload();
    $keys = array_keys($oss->objects);
    unset($oss->objects[$keys[0]]);
    $oss->objects[$keys[8]] = 'conflict';
    $reject();
    if (count($oss->objects) !== 8) throw new LogicException('write before preflight');
    echo json_encode($keys, JSON_THROW_ON_ERROR);
`;

test('only protected matching channels can sign and dev builds have a distinct source identity', () => {
    const dev = { GITHUB_ACTIONS: 'true', GITHUB_REF: 'refs/heads/dev', GITHUB_REF_PROTECTED: 'true',
        WALLET_RELEASE_CHANNEL: 'dev', GITHUB_EVENT_NAME: 'push' };
    assert.equal(releaseChannel(dev), 'dev');
    assert.equal(releaseChannel({ ...dev, GITHUB_REF: 'refs/heads/main', WALLET_RELEASE_CHANNEL: 'main',
        GITHUB_EVENT_NAME: 'workflow_dispatch' }), 'main');
    for (const delta of [{ GITHUB_REF_PROTECTED: 'false' }, { WALLET_RELEASE_CHANNEL: 'main' },
        { GITHUB_REF: 'refs/tags/dev' }, { GITHUB_EVENT_NAME: 'pull_request' }, { GITHUB_ACTIONS: 'false' }]) {
        assert.throws(() => releaseChannel({ ...dev, ...delta }));
    }
    const testUi = releaseUi('ui/index.html', readFileSync('ui/index.html', 'utf8'), '0.9.1', true, 'dev');
    assert.match(testUi, /测试发布版 · 禁止主网转出/);
    assert.match(testUi, /data-channel="dev"/);
    assert.doesNotMatch(testUi, /正式发布版/);
    for (const tree of ['', '0'.repeat(40), 'a'.repeat(39), '../../data']) {
        assert.throws(() => buildVersion('0.9.1', 'dev', tree));
    }
    assert.throws(() => buildVersion('0.9.65536', 'main'));
    assert.notEqual(buildVersion('0.9.1', 'dev', 'a'.repeat(40)), buildVersion('0.9.1', 'dev', 'b'.repeat(40)));
});

test('dispatch checks the deployed commit and exact version before enabling any build jobs', t => {
    if (!existsSync('../.git')) return t.skip('requires a Git checkout');
    const rev = ref => execFileSync('git', ['rev-parse', ref], { encoding: 'utf8' }).trim();
    const commit = rev('HEAD');
    const tree = rev('HEAD:wallet');
    const { version } = JSON.parse(readFileSync('package.json'));
    const dir = mkdtempSync(join(tmpdir(), 'sscpay-check-'));
    t.after(() => rmSync(dir, { recursive: true, force: true }));
    for (const channel of ['dev', 'main']) {
        const release = buildVersion(version, channel, tree);
        const output = join(dir, channel);
        const check = change => execFileSync(process.execPath, ['scripts/release-ci.mjs', 'check'], {
            stdio: 'pipe',
            env: {
                PATH: process.env.PATH, GITHUB_ACTIONS: 'true', GITHUB_EVENT_NAME: 'workflow_dispatch',
                GITHUB_SHA: commit, GITHUB_REF: 'refs/heads/' + channel, GITHUB_REF_PROTECTED: 'true',
                WALLET_RELEASE_CHANNEL: channel, GITHUB_OUTPUT: output, EXPECTED_COMMIT: commit,
                EXPECTED_RELEASE: release, ...change,
            },
        });
        assert.throws(() => check({ EXPECTED_COMMIT: 'f'.repeat(40) }));
        assert.throws(() => check({ EXPECTED_RELEASE: channel === 'dev' ? version : version + '-dev.' + tree }));
        assert.equal(existsSync(output), false);
        check({});
        assert.equal(readFileSync(output, 'utf8'), 'version=' + version + '\nrelease=' + release + '\n');
    }
});

for (const channel of ['dev', 'main']) test(channel + ' seals three archives and resumes private uploads without overwrites', async t => {
    const dir = mkdtempSync(join(tmpdir(), 'sscpay-staging-'));
    t.after(() => rmSync(dir, { recursive: true, force: true }));
    const version = buildVersion('0.9.1', channel, 'c'.repeat(40));
    const { privateKey, publicKey } = generateKeyPairSync('ed25519');
    const key = Buffer.from(publicKey.export({ format: 'jwk' }).x, 'base64url').toString('base64');
    const secret = privateKey.export({ type: 'pkcs8', format: 'der' }).toString('base64');
    const mac = join(dir, releaseName('darwin-arm64', version));
    const linux = join(dir, releaseName('linux-x64', version));
    const windows = join(dir, releaseName('win32-x64', version));
    writeFileSync(join(dir, archiveName('darwin-arm64', '0.9.1')), 'synthetic candidate');
    await assert.rejects(prepareManifests(dir, version), { code: 'ENOENT' });
    rmSync(join(dir, archiveName('darwin-arm64', '0.9.1')));
    writeFileSync(mac, 'synthetic mac');
    writeFileSync(linux, 'synthetic linux');
    await prepareManifests(dir, version, ['darwin-arm64', 'linux-x64']);
    await assert.rejects(sealRelease(dir, version, secret, key), { code: 'ENOENT' });
    assert.equal(existsSync(mac + '.sig'), false);
    writeFileSync(windows, 'synthetic signed windows');
    await prepareManifests(dir, version, ['win32-x64']);
    await assert.rejects(sealRelease(dir, version, secret, 'untrusted'), /公钥不匹配/);
    writeFileSync(windows, 'replaced');
    await assert.rejects(sealRelease(dir, version, secret, key), /清单不一致/);
    assert.equal(existsSync(mac + '.sig'), false);
    writeFileSync(windows, 'synthetic signed windows');
    await sealRelease(dir, version, secret, key);
    const objects = JSON.parse(execFileSync('php', ['-r', mockOss], {
        input: JSON.stringify([dir, version, key, channel]), encoding: 'utf8', timeout: 10000,
    }));
    assert.equal(objects.length, 9);
    const prefix = channel === 'dev' ? 'sscpay-wallet/dev/wallet-incoming/dev/' : 'sscpay-wallet/main/wallet-incoming/';
    assert.ok(objects.every(object => object.startsWith(prefix + version + '/')));
    assert.deepEqual(objects.map(object => object.endsWith('.sig')), [false, false, false, false, false, false, true, true, true]);
});
