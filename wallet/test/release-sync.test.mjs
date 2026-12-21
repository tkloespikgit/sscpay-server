import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createHash, generateKeyPairSync } from 'node:crypto';
import { mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { buildVersion, finalizeTestedFiles, prepareManifests, sealRelease } from '../scripts/release-ci.mjs';
import { releaseName, verifyRelease } from '../scripts/verify-release.mjs';

// Mount the real publisher on an isolated local filesystem without loading a site, .env or database.
const publish = String.raw`
    require 'vendor/autoload.php';
    [$dir, $key, $pins, $tree] = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
    $app = new Illuminate\Foundation\Application(getcwd());
    $app->useStoragePath($dir);
    $app->bind(Illuminate\Contracts\Foundation\MaintenanceMode::class, Illuminate\Foundation\FileBasedMaintenanceMode::class);
    $app->instance('config', new Illuminate\Config\Repository([
        'app.url' => 'https://wallet.example.test',
        'app.env' => $tree ? 'staging' : 'production',
        'crypto-mainnet.approvals' => $pins,
        'wallet-release' => [
            'channel' => $tree ? 'dev' : 'main', 'tree' => $tree,
            'package' => $dir.'/package.json', 'disk' => 'local',
            'directory' => $dir.'/published', 'public_key' => $key,
        ],
        'filesystems.disks.local' => ['driver' => 'local', 'root' => $dir, 'throw' => true],
    ]));
    Illuminate\Support\Facades\Facade::setFacadeApplication($app);
    $app->register(Illuminate\Filesystem\FilesystemServiceProvider::class);
    $wallet = $app->make(App\Services\WalletReleaseService::class);
    $result = [$wallet->sync(true), $wallet->sync(), $wallet->sync(), $wallet->current(true)];
    foreach ($pins as $pin) {
        [, , $slug, $scope] = explode(':', $pin);
        $result[] = [App\Support\CryptoMainnetRollout::approved($slug, $scope, false),
            App\Support\CryptoMainnetRollout::approved($slug, $scope, true)];
    }
    echo json_encode($result, JSON_THROW_ON_ERROR);
`;

test('CI signing, PHP promotion and end-user verification agree on all three archives and exact sidecar bytes', async t => {
    const dir = mkdtempSync(join(tmpdir(), 'sscpay-release-interop-'));
    t.after(() => rmSync(dir, { recursive: true, force: true }));
    const version = JSON.parse(readFileSync(new URL('../package.json', import.meta.url), 'utf8')).version;
    const incoming = join(dir, 'wallet-incoming', version);
    mkdirSync(incoming, { recursive: true });
    writeFileSync(join(dir, 'package.json'), JSON.stringify({ name: 'sscpay-wallet', version }));
    const platforms = ['darwin-arm64', 'linux-x64', 'win32-x64'];
    for (const platform of platforms) {
        writeFileSync(join(incoming, releaseName(platform, version)), 'synthetic archive ' + platform);
    }
    const { privateKey, publicKey } = generateKeyPairSync('ed25519');
    const key = Buffer.from(publicKey.export({ format: 'jwk' }).x, 'base64url').toString('base64');
    const trusted = join(dir, 'trusted.pem');
    writeFileSync(trusted, publicKey.export({ format: 'pem', type: 'spki' }));
    await prepareManifests(incoming, version);
    await sealRelease(incoming, version, privateKey.export({ format: 'der', type: 'pkcs8' }).toString('base64'), key);
    // Exercise the actual offline review CLI against this build and PHP's signed release check.
    const hash = text => createHash('sha256').update(text).digest('hex');
    const archive = hash('synthetic archive linux-x64');
    const run = (...args) => execFileSync(process.execPath, ['dist/test/evidence.js', ...args], {
        cwd: new URL('../', import.meta.url), encoding: 'utf8', timeout: 15000,
    }).trim();
    const report = (type, scopeDigest) => {
        const data = JSON.parse(run(type, 'ETH', archive));
        for (const name of Object.keys(data)) if (name.endsWith('Digest')) data[name] = hash(type + name);
        const id = name => '0x' + hash(type + name);
        const file = join(dir, type + '.json');
        writeFileSync(file, JSON.stringify({ ...data, scopeDigest, receiptTx: id('receipt'), receiptBlock: id('first'),
            sweepTx: id('sweep'), sweepBlock: id('second'), withdrawalTx: id('withdrawal'), receiptHeight: '100',
            sweepHeight: '120', networkFee: '2', sourceBefore: '100', sourceAfter: '0', treasuryBefore: '0', treasuryAfter: '98',
            ledgerAfterDigest: data.ledgerBeforeDigest, notificationsBefore: '1', notificationsAfter: '1',
            result: 'reviewed', unresolvedFindings: '0' }));
        return file;
    };
    const baseline = report('template', hash('testnet'));
    const live = report('canary-template', hash('reviewed mainnet scope'));
    const pins = [
        run('approve', 'ETH', archive, '1.2.' + hash('manual only'), baseline),
        run('approve', 'ETH', archive, '3.4.' + hash('reviewed mainnet scope'), baseline, live),
    ];
    const result = execFileSync('php', ['-r', publish], {
        cwd: new URL('../../', import.meta.url), input: JSON.stringify([dir, key, pins, null]), encoding: 'utf8', timeout: 15000,
    });
    const [preflight, first, second, current, ...permissions] = JSON.parse(result);
    assert.deepEqual(permissions, [[true, false], [true, true]]);
    assert.deepEqual([preflight.status, first.status, second.status], ['ready', 'published', 'unchanged']);
    assert.equal(current.version, version);
    assert.deepEqual(Object.keys(current.platforms), platforms);
    for (const platform of platforms) {
        const file = join(dir, 'published', version, current.platforms[platform].file);
        assert.equal(readFileSync(file, 'utf8'), 'synthetic archive ' + platform);
        assert.equal(await verifyRelease(file, trusted, version), 'sscpay-wallet-release-v1');
    }
});

test('tested dev bytes retain their own tree, channel and download path through PHP promotion', async t => {
    const dir = mkdtempSync(join(tmpdir(), 'sscpay-dev-release-'));
    t.after(() => rmSync(dir, { recursive: true, force: true }));
    const base = JSON.parse(readFileSync(new URL('../package.json', import.meta.url), 'utf8')).version;
    const tree = 'f'.repeat(40);
    const version = buildVersion(base, 'dev', tree);
    const incoming = join(dir, 'wallet-incoming/dev', version);
    mkdirSync(incoming, { recursive: true });
    writeFileSync(join(dir, 'package.json'), JSON.stringify({ name: 'sscpay-wallet', version: base }));
    const { privateKey, publicKey } = generateKeyPairSync('ed25519');
    const key = Buffer.from(publicKey.export({ format: 'jwk' }).x, 'base64url').toString('base64');
    const trusted = join(dir, 'trusted.pem');
    writeFileSync(trusted, publicKey.export({ format: 'pem', type: 'spki' }));
    for (const group of [['darwin-arm64', 'linux-x64'], ['win32-x64']]) {
        for (const platform of group) writeFileSync(join(incoming, releaseName(platform, base)), 'test ' + platform);
        await prepareManifests(incoming, base, group);
        await finalizeTestedFiles(incoming, base, version, group);
    }
    await sealRelease(incoming, version, privateKey.export({ format: 'der', type: 'pkcs8' }).toString('base64'), key);
    const upload = (tree, pins = []) => JSON.parse(execFileSync('php', ['-r', publish], {
        cwd: new URL('../../', import.meta.url), input: JSON.stringify([dir, key, pins, tree]), encoding: 'utf8',
    }));
    const [preview, first, second, current] = upload(tree);
    assert.deepEqual([preview.status, first.status, second.status], ['ready', 'published', 'unchanged']);
    assert.equal(current.version, version);
    for (const platform of ['darwin-arm64', 'linux-x64', 'win32-x64']) {
        const archive = join(dir, 'published/dev', version, current.platforms[platform].file);
        assert.equal(await verifyRelease(archive, trusted, version), 'sscpay-wallet-dev-v1');
        await assert.rejects(verifyRelease(archive, trusted, base));
    }
    assert.equal(upload(null)[3], null);
    assert.equal(upload('e'.repeat(40))[0].status, 'pending');
});
