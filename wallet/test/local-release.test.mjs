import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { generateKeyPairSync } from 'node:crypto';
import { existsSync, mkdirSync, mkdtempSync, readdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { buildVersion, isUpgrade, prepareManifests, releaseSource, releaseUi, sealRelease, updateTrust } from '../scripts/release.mjs';
import { bundle } from '../scripts/local-release.mjs';
import { signWindows } from '../scripts/sign-windows.mjs';
import { archiveName, releaseName } from '../scripts/verify-release.mjs';
import { networkPreset } from '../dist/src/core/network-presets.js';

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

test('Windows signing refuses missing credentials before opening payload files', () => {
    for (const [pfx, password] of [[Buffer.alloc(0), 'pass'], [Buffer.from('dummy'), '']]) {
        assert.throws(() => signWindows(['unreadable'], pfx, password, 'unused'), /Windows 签名凭据缺失/);
    }
});

const uploadBundle = String.raw`
    require 'vendor/autoload.php';
    [$dir, $key, $channel, $tree, $zip] = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
    $app = new Illuminate\Foundation\Application(getcwd());
    $app->useStoragePath($dir);
    $app->bind(Illuminate\Contracts\Foundation\MaintenanceMode::class, Illuminate\Foundation\FileBasedMaintenanceMode::class);
    $app->instance('config', new Illuminate\Config\Repository([
        'app.env' => $channel === 'dev' ? 'staging' : 'production',
        'wallet-release' => [
            'channel' => $channel, 'tree' => $tree, 'branch' => $channel,
            'package' => $dir.'/package.json', 'directory' => $dir.'/published', 'public_key' => $key,
        ],
    ]));
    Illuminate\Support\Facades\Facade::setFacadeApplication($app);
    $app->register(Illuminate\Filesystem\FilesystemServiceProvider::class);
    $wallet = $app->make(App\Services\WalletReleaseService::class);
    $version = $wallet->targetVersion();
    $first = $wallet->publishBundle($zip, $version);
    $second = $wallet->publishBundle($zip, $version);
    echo json_encode([$first, $second, $wallet->current(true)], JSON_THROW_ON_ERROR);
`;

test('dev builds have a distinct label and source identity', () => {
    const testUi = releaseUi('ui/index.html', readFileSync('ui/index.html', 'utf8'), '0.9.1', true, 'dev');
    assert.match(testUi, /测试发布版 · 仅限测试网/);
    assert.match(testUi, /data-channel="dev"/);
    assert.doesNotMatch(testUi, /正式发布版/);
    for (const tree of ['', '0'.repeat(40), 'a'.repeat(39), '../../data']) {
        assert.throws(() => buildVersion('0.9.1', 'dev', tree));
    }
    assert.throws(() => buildVersion('0.9.65536', 'main'));
    assert.notEqual(buildVersion('0.9.1', 'dev', 'a'.repeat(40)), buildVersion('0.9.1', 'dev', 'b'.repeat(40)));
});

for (const channel of ['candidate', 'dev', 'main']) test(channel + ' packages contain only the selected network presets and labels', async () => {
    const stamp = path => releaseUi(path, readFileSync(path, 'utf8'), '1.0.0', channel !== 'candidate', channel);
    const main = channel === 'main';
    const html = stamp('ui/index.html');
    assert.doesNotMatch(readFileSync('ui/index.html', 'utf8'), /data-channel=/);
    assert.match(html, main ? /data-channel="main"/ : /data-channel="dev"/);
    assert.doesNotMatch(html, main ? /测试网|测试发布版|验收候选版/ : /主网|正式发布版/);
    assert.match(html, /id="networks"[^>]*>支持的币种</);
    const label = { main: '正式发布版 · 主网默认只读', dev: '测试发布版 · 仅限测试网', candidate: '验收候选版 · 仅限测试网' }[channel];
    assert.ok(html.includes(label));
    assert.ok(stamp('dist/src/renderer.js').includes(label));

    const path = 'dist/src/core/network-presets.js';
    const source = stamp(path);
    const stage = await import('data:text/javascript;base64,' + Buffer.from(source).toString('base64'));
    const chosen = main ? 'ethereum-mainnet' : 'ethereum-sepolia';
    for (const network of ['bitcoin-mainnet', 'litecoin-mainnet', 'ethereum-mainnet', 'tron-mainnet',
        'bitcoin-testnet', 'litecoin-testnet', 'ethereum-sepolia', 'tron-shasta']) {
        const original = networkPreset(network);
        const allowed = main === network.endsWith('-mainnet');
        assert.deepEqual(stage.networkPreset(network), allowed ? original : undefined);
        assert.equal(source.includes(original.url), allowed, network);
        const tatumUrl = 'https://' + network + '.gateway.tatum.io';
        assert.equal(original.tatumUrl, tatumUrl);
        assert.equal(source.includes(tatumUrl), allowed, network);
        assert.equal(await stage.isOtherPreset(chosen, tatumUrl), network !== chosen, network);
        assert.equal(await stage.isOtherPreset(network, tatumUrl + '/'), !allowed, network);
        assert.equal(source.includes(network), allowed, network);
        const { hostname, pathname } = new URL(original.url);
        const equivalent = 'https://' + hostname.toUpperCase() + ':443' + pathname + '/';
        assert.equal(await stage.isOtherPreset(chosen, equivalent), network !== chosen, network);
    }
    assert.doesNotMatch(source, /bitcoin-testnet4\.gateway\.tatum\.io/);
    assert.equal(await stage.isOtherPreset(chosen, 'https://custom.example.test/node'), false);
    assert.throws(() => releaseUi(path, source, '1.0.0', true, 'main'), /网络预设/);
});

test('only a clean, committed wallet on its matching branch can be released', t => {
    const dir = mkdtempSync(join(tmpdir(), 'sscpay-check-'));
    t.after(() => rmSync(dir, { recursive: true, force: true }));
    const project = join(dir, 'wallet');
    mkdirSync(project);
    const git = (...args) => execFileSync('git', ['-c', 'core.hooksPath=/dev/null', '-c', 'commit.gpgsign=false',
        '-c', 'user.name=Wallet Test', '-c', 'user.email=test@example.test', ...args], { cwd: dir, encoding: 'utf8' }).trim();
    git('init', '--quiet', '--initial-branch=main');
    const pkg = { name: 'sscpay-wallet', version: '0.9.6' };
    writeFileSync(join(project, 'package.json'), JSON.stringify(pkg));
    writeFileSync(join(project, 'package-lock.json'), JSON.stringify({ ...pkg, packages: { '': pkg } }));
    git('add', 'wallet');
    git('commit', '-qm', 'fixture');
    const tree = git('rev-parse', 'HEAD:wallet');
    writeFileSync(join(dir, 'unrelated'), 'ignored');
    assert.equal(releaseSource(project, 'main').release, pkg.version);
    assert.throws(() => releaseSource(project, 'dev'), /分支/);
    assert.throws(() => releaseSource(project, 'candidate'), /分支/);
    git('switch', '-q', '-c', 'dev');
    assert.equal(releaseSource(project, 'dev').release, pkg.version + '-dev.' + tree);
    const extra = join(project, 'extra');
    writeFileSync(extra, 'untracked');
    assert.throws(() => releaseSource(project, 'dev'), /提交/);
    rmSync(extra);
    writeFileSync(join(project, 'package.json'), JSON.stringify({ ...pkg, version: '0.9.7' }));
    assert.throws(() => releaseSource(project, 'dev'), /提交/);
    git('add', 'wallet');
    assert.throws(() => releaseSource(project, 'dev'), /提交/);
    git('commit', '-qm', 'bad lock');
    assert.throws(() => releaseSource(project, 'dev'), /锁文件/);
});

for (const channel of ['dev', 'main']) test(channel + ' uploads only nine verified files from the local bundle', async t => {
    const dir = mkdtempSync(join(tmpdir(), 'sscpay-staging-'));
    t.after(() => rmSync(dir, { recursive: true, force: true }));
    const tree = 'c'.repeat(40);
    const pkg = JSON.parse(readFileSync('package.json'));
    const version = buildVersion(pkg.version, channel, tree);
    writeFileSync(join(dir, 'package.json'), JSON.stringify(pkg));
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
    const trusted = join(dir, 'trusted.pem');
    writeFileSync(trusted, publicKey.export({ format: 'pem', type: 'spki' }));
    const zip = join(dir, 'sscpay-wallet-signed-' + version + '.zip');
    writeFileSync(windows, 'tampered');
    await assert.rejects(bundle(dir, version, trusted, zip), /清单不符/);
    assert.equal(existsSync(zip), false);
    writeFileSync(windows, 'synthetic signed windows');
    await bundle(dir, version, trusted, zip);
    await assert.rejects(bundle(dir, version, trusted, zip), /拒绝覆盖/);
    const result = execFileSync('php', ['-r', uploadBundle], {
        cwd: new URL('../../', import.meta.url), input: JSON.stringify([dir, key, channel, tree, zip]), encoding: 'utf8', timeout: 10000,
    });
    const [first, second, current] = JSON.parse(result);
    assert.deepEqual([first.status, second.status], ['published', 'unchanged']);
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
