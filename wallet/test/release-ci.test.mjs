import assert from 'node:assert/strict';
import { execFileSync, spawnSync } from 'node:child_process';
import { generateKeyPairSync } from 'node:crypto';
import { existsSync, mkdtempSync, readdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { buildVersion, isUpgrade, prepareManifests, releaseChannel, releaseUi, sealRelease, updateTrust } from '../scripts/release-ci.mjs';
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

test('only main embeds canonical update verification pins from the build, never from the update host', () => {
    const key = generateKeyPairSync('ed25519').publicKey.export({ format: 'der', type: 'spki' }).subarray(-32).toString('base64');
    const pins = { WALLET_RELEASE_PUBLIC_KEY: key, WALLET_WINDOWS_CERT_SHA256: 'AB'.repeat(32) };
    assert.deepEqual(updateTrust('main', pins), { updatePublicKey: key, windowsCertSha256: 'ab'.repeat(32) });
    for (const channel of ['dev', 'candidate']) assert.deepEqual(updateTrust(channel, pins), {});
    for (const invalid of [{}, { ...pins, WALLET_WINDOWS_CERT_SHA256: 'invalid' },
        { ...pins, WALLET_RELEASE_PUBLIC_KEY: Buffer.alloc(32).toString('base64') }]) {
        assert.throws(() => updateTrust('main', invalid));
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

const syncGitHubArtifact = String.raw`
    require 'vendor/autoload.php';
    [$dir, $key, $channel, $tree] = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
    $app = new Illuminate\Foundation\Application(getcwd());
    $app->useStoragePath($dir);
    $app->bind(Illuminate\Contracts\Foundation\MaintenanceMode::class, Illuminate\Foundation\FileBasedMaintenanceMode::class);
    $app->instance('config', new Illuminate\Config\Repository([
        'app.env' => $channel === 'dev' ? 'staging' : 'production',
        'services' => ['wallet_build' => ['branch' => $channel, 'repository' => 'example/pay', 'artifact_token' => 'test-read']],
        'wallet-release' => [
            'channel' => $channel, 'tree' => $tree, 'disk' => 'github',
            'package' => $dir.'/package.json', 'directory' => $dir.'/published', 'public_key' => $key,
        ],
    ]));
    Illuminate\Support\Facades\Facade::setFacadeApplication($app);
    $app->register(Illuminate\Filesystem\FilesystemServiceProvider::class);
    $download = new class($dir) extends App\Services\WalletArtifactDownload {
        public bool $available = false;
        public array $requests = [];

        public function __construct(private string $dir) {}

        public function download(string $version, string $channel, string $destination): bool {
            $this->requests[] = [$version, $channel];
            if (! $this->available) {
                return false;
            }

            $zip = new ZipArchive;
            if ($zip->open($destination, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
                throw new LogicException('zip');
            }
            foreach (glob($this->dir.'/SSCPay-Wallet-'.$version.'-*') as $file) {
                $zip->addFile($file, basename($file));
            }

            return $zip->close();
        }
    };
    $app->instance(App\Services\WalletArtifactDownload::class, $download);
    $wallet = $app->make(App\Services\WalletReleaseService::class);
    $preview = $wallet->sync(true);
    $missing = $wallet->sync();
    $download->available = true;
    $first = $wallet->sync();
    $second = $wallet->sync();
    echo json_encode([$preview, $missing, $first, $second, $wallet->current(true), $download->requests], JSON_THROW_ON_ERROR);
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

for (const channel of ['dev', 'main']) test(channel + ' publishes the signed GitHub artifact locally once it is available', async t => {
    const dir = mkdtempSync(join(tmpdir(), 'sscpay-staging-'));
    t.after(() => rmSync(dir, { recursive: true, force: true }));
    const tree = 'c'.repeat(40);
    const version = buildVersion('0.9.1', channel, tree);
    writeFileSync(join(dir, 'package.json'), JSON.stringify({ name: 'sscpay-wallet', version: '0.9.1' }));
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
    const result = execFileSync('php', ['-r', syncGitHubArtifact], {
        cwd: new URL('../../', import.meta.url), input: JSON.stringify([dir, key, channel, tree]), encoding: 'utf8', timeout: 10000,
    });
    const [preview, missing, first, second, current, requests] = JSON.parse(result);
    assert.deepEqual([preview.status, missing.status, first.status, second.status], ['download', 'pending', 'published', 'unchanged']);
    assert.deepEqual(requests, [[version, channel], [version, channel]]);
    assert.equal(current.version, version);
    assert.deepEqual(Object.keys(current.platforms), ['darwin-arm64', 'linux-x64', 'win32-x64']);
    const published = join(dir, 'published', channel === 'dev' ? 'dev' : '', version);
    const expected = readdirSync(dir).filter(file => file.startsWith('SSCPay-Wallet-'));
    assert.equal(expected.length, 9);
    assert.deepEqual(readdirSync(published).sort(), [...expected, 'platforms.json'].sort());
    for (const file of expected) {
        assert.deepEqual(readFileSync(join(published, file)), readFileSync(join(dir, file)));
    }
});
