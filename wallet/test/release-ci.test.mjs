import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { generateKeyPairSync } from 'node:crypto';
import { existsSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { isUpgrade, prepareManifests, releaseUi, sealRelease } from '../scripts/release-ci.mjs';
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

const mockOss = String.raw`
    require 'scripts/stage-oss.php';
    [$dir, $version, $key] = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
    $oss = new class extends OSS\OssClient {
        public array $objects = [];
        public ?string $versioning = null;
        public bool $interrupt = true;
        public function __construct() {}
        public function getBucketVersioning($bucket, $options = null) { return $this->versioning; }
        public function doesObjectExist($bucket, $object, $options = null) { return isset($this->objects[$object]); }
        public function getObject($bucket, $object, $options = null) {
            fwrite($options[self::OSS_FILE_DOWNLOAD], $this->objects[$object]);
        }
        public function uploadFile($bucket, $object, $file, $options = null) {
            if ($this->interrupt && count($this->objects) === 3) throw new RuntimeException('interrupted');
            if ($options[self::OSS_HEADERS] !== ['x-oss-forbid-overwrite' => 'true', 'x-oss-object-acl' => 'private']
                || isset($this->objects[$object])) throw new LogicException('invalid write');
            $this->objects[$object] = file_get_contents($file);
        }
    };
    $upload = fn () => stageWalletObjects($oss, 'bucket', 'private/', $dir, $version, $key);
    $reject = function () use ($upload) {
        try { $upload(); } catch (RuntimeException $e) { return; }
        throw new LogicException('expected failure');
    };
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

test('all three archives are required to seal, and interrupted private uploads resume without overwrites', async t => {
    const dir = mkdtempSync(join(tmpdir(), 'sscpay-staging-'));
    t.after(() => rmSync(dir, { recursive: true, force: true }));
    const version = '0.9.1';
    const { privateKey, publicKey } = generateKeyPairSync('ed25519');
    const key = Buffer.from(publicKey.export({ format: 'jwk' }).x, 'base64url').toString('base64');
    const secret = privateKey.export({ type: 'pkcs8', format: 'der' }).toString('base64');
    const mac = join(dir, releaseName('darwin-arm64', version));
    const linux = join(dir, releaseName('linux-x64', version));
    const windows = join(dir, releaseName('win32-x64', version));
    writeFileSync(join(dir, archiveName('darwin-arm64', version)), 'synthetic candidate');
    await assert.rejects(prepareManifests(dir, version), { code: 'ENOENT' });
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
        input: JSON.stringify([dir, version, key]), encoding: 'utf8', timeout: 10000,
    }));
    assert.equal(objects.length, 9);
    assert.ok(objects.every(object => object.startsWith('private/wallet-incoming/' + version + '/')));
    assert.deepEqual(objects.map(object => object.endsWith('.sig')), [false, false, false, false, false, false, true, true, true]);
});
