import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { generateKeyPairSync, sign } from 'node:crypto';
import { chmodSync, existsSync, mkdirSync, mkdtempSync, readFileSync, rmSync, symlinkSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { test, type TestContext } from 'node:test';
import { updateFile, type VerifiedUpdate } from '../src/core/update-download.js';
import { unixHandoff } from '../src/update-handoff.js';
import { prepareInstallation } from '../src/update-installer.js';

const { manifest } = await import(new URL('../../scripts/verify-release.mjs', import.meta.url).href);
const noUnix = process.platform === 'win32';
const unsupported = noUnix || process.getuid?.() === 0;
const release = generateKeyPairSync('ed25519');
const publicKey = Buffer.from(release.publicKey.export({ format: 'jwk' }).x!, 'base64url').toString('base64');
const certificate = 'a'.repeat(64);
const version = '0.9.7';

function file(path: string, value: string, mode = 0o600) {
    mkdirSync(dirname(path), { recursive: true, mode: 0o700 });
    writeFileSync(path, value, { mode });
}

function existing(resources: string): void {
    file(join(resources, 'app/dist/src/main.js'), 'previous');
    file(join(resources, 'app/package.json'), JSON.stringify({
        name: 'sscpay-wallet', version: '0.9.6', productName: 'SSCPay Wallet', main: 'dist/src/main.js',
        releaseChannel: 'main', mainnetEligible: true, updatePublicKey: publicKey, windowsCertSha256: certificate,
    }));
}

async function example(t: TestContext, changes: Record<string, unknown> = {}, badLink = false) {
    const home = mkdtempSync(join(tmpdir(), "wallet test '-' "));
    t.after(() => rmSync(home, { recursive: true, force: true }));
    const config = join(home, '.config');
    const current = join(home, '.local/opt/sscpay-wallet');
    const executable = join(current, 'sscpay-wallet');
    const host = { platform: 'linux', arch: 'x64', production: true, home, config, version: '0.9.6',
        publicKey, certificate, executable } as const;
    const payload = join(home, 'archive/sscpay-wallet');
    const unit = 'sscpay-wallet.service';
    const state = join(config, 'SSCPay Wallet/readonly-v1/addresses.sqlite');
    file(state, 'unchanged');
    file(executable, 'old');
    existing(join(current, 'resources'));
    file(join(current, unit), 'original');
    file(join(config, 'systemd/user', unit), 'original');
    file(join(payload, unit), 'original');
    file(join(payload, 'sscpay-wallet'), 'updated', 0o700);
    file(join(payload, 'resources/app/dist/src/main.js'), 'inert fixture');
    file(join(payload, 'resources/app/package.json'), JSON.stringify({
        name: 'sscpay-wallet', productName: 'SSCPay Wallet', version, main: 'dist/src/main.js',
        releaseChannel: 'main', mainnetEligible: true, updatePublicKey: publicKey, windowsCertSha256: certificate, ...changes,
    }));
    if (badLink) symlinkSync(state, join(payload, 'redirect'));
    const archive = join(home, updateFile('linux-x64', version));
    execFileSync('/usr/bin/tar', ['-czf', archive, 'sscpay-wallet'],
        { cwd: dirname(payload), env: { COPYFILE_DISABLE: '1', PATH: '/usr/bin:/bin' } });
    chmodSync(archive, 0o600);
    const bytes: Buffer = await manifest(archive, version);
    const update: VerifiedUpdate = { ...JSON.parse(bytes.toString()), path: archive, manifest: bytes.toString('base64'),
        signature: sign(null, bytes, release.privateKey).toString('base64') };
    const controller = new AbortController();
    const stage = { path: '' };
    const ready = async ({ work }: { work: string }) => { stage.path = work; file(join(work, 'ready'), ''); };
    return { update, host, ready, state, stage, controller, signal: controller.signal };
}

test('prepare validates an actual signed tar in a private sibling directory but does not replace the running wallet',
    { skip: unsupported }, async t => {
        const f = await example(t);
        const lease = await prepareInstallation(f.update, f.signal, f.host, f.ready);
        const commit = join(f.stage.path, 'commit');
        assert.equal(existsSync(commit), false);
        assert.equal(readFileSync(f.host.executable, 'utf8'), 'old');
        assert.equal(readFileSync(join(f.stage.path, 'payload/sscpay-wallet/sscpay-wallet'), 'utf8'), 'updated');
        lease.launch();
        assert.ok(existsSync(commit));
        assert.throws(() => lease.launch());
        lease.cancel();
        assert.ok(existsSync(commit));
        assert.equal(readFileSync(f.state, 'utf8'), 'unchanged');
    });

test('a cancelled confirmation, lost helper or failed handshake cannot commit the staged update',
    { skip: unsupported }, async t => {
        const f = await example(t);
        await assert.rejects(prepareInstallation(f.update, f.signal, f.host, async () => {}));
        const first = await prepareInstallation(f.update, f.signal, f.host, f.ready);
        rmSync(join(f.stage.path, 'ready'));
        assert.throws(() => first.launch());
        first.cancel();
        const second = await prepareInstallation(f.update, f.signal, f.host, f.ready);
        f.controller.abort();
        assert.throws(() => second.launch());
        assert.equal(existsSync(join(f.stage.path, 'commit')), false);
        assert.equal(readFileSync(f.host.executable, 'utf8'), 'old');
    });

test('refuses a changed release, wrong platform, wrong host, downgrade or substituted signing key before handoff',
    { skip: unsupported }, async t => {
        const f = await example(t);
        for (const host of [{ ...f.host, production: false }, { ...f.host, arch: 'arm64' }, { ...f.host, version },
            { ...f.host, executable: f.state }, { ...f.host, publicKey: Buffer.alloc(32).toString('base64') }]) {
            await assert.rejects(prepareInstallation(f.update, f.signal, host, f.ready));
        }
        await assert.rejects(prepareInstallation({ ...f.update, signature: Buffer.alloc(64).toString('base64') }, f.signal, f.host, f.ready));
        writeFileSync(f.update.path, Buffer.alloc(f.update.bytes));
        await assert.rejects(prepareInstallation(f.update, f.signal, f.host, f.ready));
        assert.equal(f.stage.path, '');
    });

test('rejects a validly signed archive containing an unrelated app, mismatched version or symlink',
    { skip: unsupported }, async t => {
        for (const changes of [{ version: '0.9.0' }, { name: 'other' }, { releaseChannel: 'dev' },
            { mainnetEligible: false }, { updatePublicKey: 'new-key' }, {}]) {
            const f = await example(t, changes, !Object.keys(changes).length);
            await assert.rejects(prepareInstallation(f.update, f.signal, f.host, f.ready));
            assert.equal(f.stage.path, '');
            assert.equal(readFileSync(f.state, 'utf8'), 'unchanged');
        }
    });

test('the Mac installer verifies the signed bundle before handing it to the restart helper',
    { skip: process.platform !== 'darwin' || unsupported }, async t => {
        const home = mkdtempSync(join(tmpdir(), 'wallet-mac-'));
        t.after(() => rmSync(home, { recursive: true, force: true }));
        const executable = join(home, 'Applications/SSCPay Wallet.app/Contents/MacOS/SSCPay Wallet');
        file(executable, 'existing program');
        existing(join(home, 'Applications/SSCPay Wallet.app/Contents/Resources'));
        const host = { platform: 'darwin', arch: 'arm64', production: true, home, config: home, executable,
            version: '0.9.6', publicKey, certificate } as const;
        const app = join(home, 'SSCPay Wallet.app');
        const binary = join(app, 'Contents/MacOS/SSCPay Wallet');
        file(binary, '#!/bin/sh\nexit 1\n', 0o700);
        file(join(app, 'Contents/Info.plist'), '<plist version="1.0"><dict>' +
            '<key>CFBundleIdentifier</key><string>com.sscpay.wallet</string>' +
            '<key>CFBundleShortVersionString</key><string>0.9.7</string>' +
            '<key>CFBundleExecutable</key><string>SSCPay Wallet</string>' +
            '<key>CFBundlePackageType</key><string>APPL</string></dict></plist>');
        const resource = join(app, 'Contents/Resources/app/dist/src/main.js');
        file(resource, 'inert');
        file(join(app, 'Contents/Resources/app/package.json'), JSON.stringify({
            name: 'sscpay-wallet', version, productName: 'SSCPay Wallet', main: 'dist/src/main.js',
            releaseChannel: 'main', mainnetEligible: true, updatePublicKey: publicKey, windowsCertSha256: certificate,
        }));
        // The temporary application is never launched. Sign a local copy to exercise the same
        // ad-hoc code-signature and ZIP checks used by the real, independently signed releases.
        writeFileSync(binary, readFileSync('/usr/bin/true'));
        execFileSync('/usr/bin/codesign', ['--force', '--sign', '-', '--timestamp=none', app], { stdio: 'pipe' });
        const archive = join(home, updateFile('darwin-arm64', version));
        const packaged = async () => {
            execFileSync('/usr/bin/ditto', ['-c', '-k', '--norsrc', '--noextattr', '--noacl', '--keepParent', app, archive]);
            chmodSync(archive, 0o600);
            const data = await manifest(archive, version);
            return { ...JSON.parse(data), path: archive, manifest: data.toString('base64'),
                signature: sign(null, data, release.privateKey).toString('base64') };
        };
        const signal = new AbortController().signal;
        const standby = async ({ work }: { work: string }) => file(join(work, 'ready'), '');
        const control = await prepareInstallation(await packaged(), signal, host, standby);
        control.cancel();
        rmSync(archive);
        writeFileSync(resource, 'changed after app signing');
        await assert.rejects(prepareInstallation(await packaged(), signal, host, standby));
        assert.equal(readFileSync(executable, 'utf8'), 'existing program');
    });

// Run the exact two-rename path in private fixture directories. No bundled or real application
// is invoked: both the system verifier and the launcher are replaced with fixed test commands.
test('handoff replaces only the app after exit and restores it if the restart fails', { skip: noUnix }, t => {
    for (const scenario of ['success', 'unknown', 'failed-restart', 'failed-validation']) {
        const dir = mkdtempSync(join(tmpdir(), "wallet ' & test "));
        t.after(() => rmSync(dir, { recursive: true, force: true }));
        const name = 'SSCPay Wallet.app';
        const current = join(dir, name);
        const work = join(dir, 'stage');
        file(join(current, 'version'), 'old');
        file(join(dir, 'original.backup'), 'unchanged');
        if (scenario === 'unknown') {
            file(join(current, 'local.backup'), 'untouched');
            symlinkSync(dir, join(current, 'nested'));
        }
        file(join(work, 'payload', name, 'version'), 'new');
        file(join(work, 'commit'), '');
        const fake = unixHandoff.replace('/usr/bin/open "$current"', scenario === 'failed-restart' ?
            'test "$(cat "$current/version")" = old' : 'true').replace('/usr/bin/codesign --verify --deep --strict "$next"',
            scenario === 'failed-validation' ? 'false' : 'true');
        const run = () => execFileSync('/bin/sh', ['-c', fake, 'fixture', work, current, '2147483647', 'darwin', name],
            { timeout: 3000, stdio: 'pipe' });
        const success = scenario === 'success' || scenario === 'unknown';
        if (success) run(); else assert.throws(run);
        assert.equal(readFileSync(join(current, 'version'), 'utf8'), success ? 'new' : 'old');
        if (scenario === 'success') assert.equal(existsSync(work), false);
        if (scenario === 'unknown') {
            assert.equal(existsSync(join(work, 'previous/version')), false);
            assert.equal(readFileSync(join(work, 'previous/local.backup'), 'utf8'), 'untouched');
        }
        assert.equal(readFileSync(join(dir, 'original.backup'), 'utf8'), 'unchanged');
    }
});
