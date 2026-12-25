// Only inspect locally built installers. Run installation on a separate, clean Windows runner.
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { existsSync, mkdtempSync, readFileSync, readdirSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { archiveName, manifest, releaseName, sha256 } from '../scripts/verify-release.mjs';
import { releaseUi, releaseUiFiles, updateTrust } from '../scripts/release.mjs';

const { version, productName, devDependencies } = JSON.parse(readFileSync('package.json'));
const stable = process.env.WALLET_RELEASE_TEST === '1';
const channel = stable ? process.env.WALLET_RELEASE_CHANNEL ?? 'main' : 'candidate';
const dev = channel === 'dev';
const product = dev ? 'SSCPay Wallet Dev' : productName;
const file = stable ? join('release/stable', releaseName('win32-x64', version))
    : join('release', archiveName('win32-x64', version));

function pe(path) {
    const bytes = readFileSync(path);
    assert.equal(bytes.toString('ascii', 0, 2), 'MZ');
    const start = bytes.readUInt32LE(60);
    assert.equal(bytes.readUInt32LE(start), 0x4550);
    assert.equal(bytes.readUInt16LE(start + 24 + 68), 2, 'Windows GUI executable');
    return { bytes, machine: bytes.readUInt16LE(start + 4) };
}

test('NSIS contains the correct Windows x64 wallet, hardened runtime and independent uninstaller', async t => {
    const tmp = mkdtempSync(join(tmpdir(), 'sscpay-nsis-'));
    t.after(() => rmSync(tmp, { recursive: true, force: true }));
    if (!stable) assert.deepEqual(await manifest(file, version), readFileSync(file + '.json'));
    const info = execFileSync('7zz', ['l', '-slt', file], { encoding: 'utf8', maxBuffer: 8 * 1024 * 1024 });
    assert.match(info, /Type = Nsis/);
    assert.match(info, /SubType = NSIS-3 Unicode/);
    execFileSync('7zz', ['x', '-y', '-o' + tmp, file]);
    const installer = pe(file);
    assert.ok(installer.bytes.includes(Buffer.from(product + '\0', 'utf16le')));
    assert.ok(installer.bytes.includes(Buffer.from(version + '\0', 'utf16le')));
    pe(join(tmp, 'Uninstall.exe'));
    const { machine, bytes } = pe(join(tmp, productName + '.exe'));
    assert.equal(machine, 0x8664);
    const marker = Buffer.from('dL7pKGdnNz796PbbjQWNKmHXBZaB9tsX');
    const start = bytes.indexOf(marker);
    assert.ok(start >= 0);
    for (const index of [0, 2, 3, 7]) assert.equal(bytes[start + marker.length + 2 + index], 0x30);
    assert.equal(readFileSync(join(tmp, 'wallet.ico')).readUInt16LE(2), 1);
    for (const name of ['electron.exe', 'resources/default_app.asar']) assert.ok(!existsSync(join(tmp, name)));
    const app = join(tmp, 'resources/app');
    assert.deepEqual(readdirSync(app).sort(), ['components.json', 'dist', 'node_modules', 'package.json', 'ui']);
    const pkg = JSON.parse(readFileSync(join(app, 'package.json')));
    assert.equal(pkg.name, dev ? 'sscpay-wallet-dev' : 'sscpay-wallet');
    assert.equal(pkg.productName, product);
    assert.equal(pkg.releaseChannel, channel);
    assert.equal(pkg.mainnetEligible, channel === 'main');
    const pins = updateTrust(channel);
    assert.equal(pkg.updatePublicKey, pins.updatePublicKey);
    assert.equal(pkg.windowsCertSha256, pins.windowsCertSha256);
    assert.equal(pkg.version, version);
    const components = JSON.parse(readFileSync(join(app, 'components.json')));
    assert.equal(components.zip, 'electron-v' + devDependencies.electron + '-win32-x64.zip');
    assert.equal(components.checksum, JSON.parse(readFileSync('node_modules/electron/checksums.json'))[components.zip]);
    const sources = readdirSync('src', { recursive: true }).filter(path => /\.(ts|cts)$/.test(path))
        .map(path => 'dist/src/' + path.replaceAll('\\', '/').replace(/ts$/, 'js'));
    for (const path of [...sources, 'ui/index.html', 'ui/styles.css', 'ui/logo.png', 'ui/qr.js']) {
        if (releaseUiFiles.includes(path)) {
            assert.equal(readFileSync(join(app, path), 'utf8'), releaseUi(path, readFileSync(path, 'utf8'), version, stable, channel));
        } else {
            assert.equal(await sha256(join(app, path)), await sha256(path), path);
        }
    }
    for (const dev of ['typescript', 'playwright-core', 'electron']) {
        assert.equal(existsSync(join(app, 'node_modules', dev)), false);
    }
    if (stable) {
        for (const name of ['Uninstall.exe', 'SSCPay Wallet.exe']) {
            const path = name === 'Uninstall.exe' ? name : join('app', name);
            assert.equal(await sha256(join(tmp, name)), await sha256(join('release/windows', path)));
        }
    }
});
