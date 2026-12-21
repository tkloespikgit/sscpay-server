// Exercise real NSIS and Authenticode against local builds with disposable keys only.
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { generateKeyPairSync, randomBytes, sign } from 'node:crypto';
import { closeSync, copyFileSync, existsSync, mkdirSync, mkdtempSync, openSync, readFileSync,
    renameSync, rmSync, writeFileSync, writeSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { basename, join } from 'node:path';
import test from 'node:test';
import { archiveName, manifest, releaseName, sha256, verifyRelease } from '../scripts/verify-release.mjs';
import { signWindows, verifyWindows } from '../scripts/sign-windows.mjs';
import { assembleWindows } from '../scripts/windows-installer.mjs';

test('private certificate signs all three PE files and Ed25519 binds the finished installer', async t => {
    const dir = mkdtempSync(join(tmpdir(), 'sscpay-win-test-'));
    t.after(() => rmSync(dir, { recursive: true, force: true }));
    const { version } = JSON.parse(readFileSync('package.json'));
    const staged = process.env.WALLET_RELEASE_TEST === '1';
    const channel = staged ? process.env.WALLET_RELEASE_CHANNEL : 'candidate';
    const dev = channel === 'dev';
    const mode = process.env.WALLET_EXPORT_TEST;
    if (staged) {
        assert.ok(dev || channel === 'main');
        assert.ok(!mode, '仅允许导出本地候选包');
    }
    const release = dev ? version + '-dev.' + 'a'.repeat(40) : version;
    const name = staged ? releaseName('win32-x64', release) : archiveName('win32-x64', version);
    const source = staged ? join('release/stable', releaseName('win32-x64', version)) : join('release', name);
    assert.deepEqual(await manifest(source, version), readFileSync(source + '.json'));
    const password = randomBytes(24).toString('hex');
    const create = path => execFileSync('bash', ['scripts/create-windows-certificate.sh', path, dev ? 'dev' : 'main'],
        { input: password + '\n', stdio: 'pipe' });
    const keys = join(dir, 'keys');
    create(keys);
    const cert = join(keys, 'windows.pem');
    const pin = readFileSync(join(keys, 'windows.sha256'), 'utf8').trim();
    const pfx = readFileSync(join(keys, 'windows.pfx'));
    assert.equal(existsSync(join(keys, 'intermediate.pem')), false);
    assert.throws(() => create(keys));
    assert.deepEqual(readFileSync(join(keys, 'windows.pfx')), pfx);

    const extract = (path, folder) => execFileSync('7zz', ['x', '-y', '-o' + folder, path, '-x!$PLUGINSDIR/*']);
    const payload = join(dir, 'app');
    extract(source, payload);
    const app = join(payload, 'SSCPay Wallet.exe');
    const uninstall = join(dir, 'Uninstall.exe');
    renameSync(join(payload, 'Uninstall.exe'), uninstall);
    assert.equal(existsSync(join(payload, '$PLUGINSDIR')), false);
    const before = await sha256(uninstall);
    const wrong = '0'.repeat(64);
    assert.throws(() => verifyWindows(uninstall, cert, pin));
    assert.throws(() => signWindows([uninstall], pfx, password, wrong));
    assert.throws(() => signWindows([uninstall], pfx, 'wrong', pin));
    assert.throws(() => signWindows([uninstall, join(dir, 'missing')], pfx, password, pin));
    assert.equal(await sha256(uninstall), before);

    signWindows([app, uninstall], pfx, password, pin);
    const installer = join(dir, name);
    assert.throws(() => assembleWindows(dir, installer, dev ? 'main' : 'dev'), /发布通道/);
    assembleWindows(dir, installer, channel);
    signWindows([installer], pfx, password, pin);
    const installed = join(dir, 'installed');
    extract(installer, installed);
    for (const [file, packed] of [[app, 'SSCPay Wallet.exe'], [uninstall, 'Uninstall.exe']]) {
        const copy = join(installed, packed);
        assert.equal(await sha256(copy), await sha256(file));
        verifyWindows(copy, cert, pin);
    }
    verifyWindows(installer, cert, pin);
    const { publicKey, privateKey } = generateKeyPairSync('ed25519');
    const json = await manifest(installer, release);
    writeFileSync(installer + '.json', json);
    writeFileSync(installer + '.sig', sign(null, json, privateKey));
    const trusted = join(dir, 'test-ed25519.pem');
    writeFileSync(trusted, publicKey.export({ format: 'pem', type: 'spki' }));
    const expected = dev ? 'sscpay-wallet-dev-v1' : staged ? 'sscpay-wallet-release-v1' : 'sscpay-wallet-candidate-v1';
    assert.equal(await verifyRelease(installer, trusted, release), expected);

    const samples = [installer];
    if (mode === 'all') {
        for (const platform of ['darwin-arm64', 'linux-x64']) {
            const file = archiveName(platform, version);
            const archive = join(dir, file);
            copyFileSync(join('release', file), archive);
            const data = readFileSync(join('release', file + '.json'));
            assert.deepEqual(data, await manifest(archive, version));
            writeFileSync(archive + '.json', data);
            writeFileSync(archive + '.sig', sign(null, data, privateKey));
            assert.equal(await verifyRelease(archive, trusted, version), 'sscpay-wallet-candidate-v1');
            samples.push(archive);
        }
    }
    const modified = join(dir, 'modified', name);
    mkdirSync(join(dir, 'modified'));
    for (const suffix of ['', '.json', '.sig']) copyFileSync(installer + suffix, modified + suffix);
    const fd = openSync(modified, 'r+');
    try { writeSync(fd, Buffer.from('modified'), 0, 8, 4096); } finally { closeSync(fd); }
    assert.throws(() => verifyWindows(modified, cert, pin));
    await assert.rejects(verifyRelease(modified, trusted, release), /清单不符/);
    if (mode === '1' || mode === 'all') {
        const output = mkdtempSync(join('release', 'self-signed-test-'));
        for (const file of samples) {
            for (const suffix of ['', '.json', '.sig']) copyFileSync(file + suffix, join(output, basename(file) + suffix));
        }
        copyFileSync(trusted, join(output, 'test-ed25519.pem'));
        copyFileSync(cert, join(output, 'windows.pem'));
        console.log('仅供本机验收，非发布密钥。', output);
    }
});
