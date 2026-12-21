import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { createHash, createPublicKey, X509Certificate } from 'node:crypto';
import { existsSync, lstatSync, mkdirSync, mkdtempSync, readFileSync, readdirSync, realpathSync,
    rmSync, symlinkSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { parseEnv } from 'node:util';
import { buildVersion, prepareManifests, sealRelease } from '../scripts/release-ci.mjs';
import { platforms, releaseName, verifyRelease } from '../scripts/verify-release.mjs';

const options = { skip: process.platform === 'win32' };
const wallet = realpathSync(new URL('../', import.meta.url));
const read = (...path) => readFileSync(join(...path), 'utf8');

function sandbox(t) {
    const parent = mkdtempSync(join(realpathSync(tmpdir()), 'sscpay-key-test-'));
    t.after(() => rmSync(parent, { recursive: true, force: true }));
    return parent;
}

function run(...args) {
    return spawnSync(process.execPath, ['scripts/init-signing.mjs', ...args], {
        cwd: wallet, env: { PATH: process.env.PATH }, encoding: 'utf8', timeout: 60000,
    });
}

test('initialization produces isolated and usable signing keys for each channel without logging secrets', options, async t => {
    const dest = join(sandbox(t), 'Signing material');
    const output = run(dest);
    assert.equal(output.status, 0, output.stderr);
    for (const name of ['', ...readdirSync(dest, { recursive: true })]) {
        const file = lstatSync(join(dest, name));
        assert.equal(file.mode & 0o777, file.isDirectory() ? 0o700 : 0o600);
    }
    const publicKeys = new Set();
    const pins = new Set();
    const passwords = new Set();
    for (const channel of ['dev', 'main']) {
        const dir = join(dest, channel);
        const variable = channel === 'dev' ? 'WALLET_DEV_' : 'WALLET_';
        const env = channel === 'dev' ? 'wallet-dev-' : 'wallet-';
        const vars = parseEnv(read(dir, 'github-variables.env'));
        const server = parseEnv(read(dir, 'server.env.example'));
        assert.equal(vars[variable + 'RELEASE_ENABLED'], 'false');
        assert.equal(server.WALLET_RELEASE_CHANNEL, channel);
        assert.equal(server.WALLET_RELEASE_DISK, 'github');
        assert.deepEqual(Object.keys(vars).sort(), ['RELEASE_ENABLED', 'RELEASE_PUBLIC_KEY', 'WINDOWS_CERT_SHA256']
            .map(name => variable + name));
        assert.equal(server.WALLET_BUILD_REPOSITORY, 'tkloespikgit/sscpay-server');
        assert.equal(server.WALLET_ARTIFACT_TOKEN, '');
        assert.equal(server.WALLET_BUILD_TOKEN, '');
        assert.deepEqual(Object.keys(server).filter(name => name.includes('OSS_')), []);
        assert.deepEqual(readdirSync(join(dir, 'github-secrets', env + 'publish')), ['WALLET_RELEASE_SIGNING_KEY']);
        const secret = (job, key) => read(dir, 'github-secrets', env + job, key);
        const pkcs8 = secret('publish', 'WALLET_RELEASE_SIGNING_KEY');
        const publicKey = createPublicKey(read(dir, 'release-public.pem'));
        assert.equal(publicKey.asymmetricKeyType, 'ed25519');
        const raw = Buffer.from(publicKey.export({ format: 'jwk' }).x, 'base64url').toString('base64');
        assert.equal(server.WALLET_RELEASE_PUBLIC_KEY, raw);
        assert.equal(vars[variable + 'RELEASE_PUBLIC_KEY'], raw);
        publicKeys.add(raw);
        assert.equal(read(dir, 'release-public.sha256').trim(),
            createHash('sha256').update(publicKey.export({ type: 'spki', format: 'der' })).digest('hex'));

        const version = buildVersion(JSON.parse(read(wallet, 'package.json')).version, channel, 'a'.repeat(40));
        const archives = platforms.map(platform => join(dir, releaseName(platform, version)));
        for (const file of archives) writeFileSync(file, 'synthetic archive');
        await prepareManifests(dir, version);
        await sealRelease(dir, version, pkcs8, vars[variable + 'RELEASE_PUBLIC_KEY']);
        const otherKey = join(dest, channel === 'dev' ? 'main' : 'dev', 'release-public.pem');
        for (const file of archives) {
            assert.equal(await verifyRelease(file, join(dir, 'release-public.pem'), version),
                channel === 'dev' ? 'sscpay-wallet-dev-v1' : 'sscpay-wallet-release-v1');
            await assert.rejects(verifyRelease(file, otherKey, version), /签名不匹配/);
        }

        const password = secret('windows', 'WALLET_WINDOWS_PFX_PASSWORD');
        const pfx = secret('windows', 'WALLET_WINDOWS_PFX');
        assert.ok(readFileSync(join(dir, 'windows/windows.pfx')).equals(Buffer.from(pfx, 'base64')));
        passwords.add(password);
        const extracted = spawnSync('openssl', ['pkcs12', '-in', join(dir, 'windows/windows.pfx'),
            '-passin', 'stdin', '-clcerts', '-nokeys'], { input: password + '\n' });
        assert.equal(extracted.status, 0);
        const cert = new X509Certificate(extracted.stdout);
        assert.ok(cert.raw.equals(new X509Certificate(read(dir, 'windows/windows.pem')).raw));
        assert.equal(cert.subject, channel === 'dev' ? 'CN=SSCPay Wallet Dev' : 'CN=SSCPay Wallet');
        assert.ok(!cert.ca && cert.keyUsage.includes('1.3.6.1.5.5.7.3.3') && cert.verify(cert.publicKey));
        const pin = cert.fingerprint256.replaceAll(':', '').toLowerCase();
        pins.add(pin);
        assert.equal(vars[variable + 'WINDOWS_CERT_SHA256'], pin);
        assert.equal(read(dir, 'windows/windows.sha256').trim(), pin);
        assert.equal(existsSync(join(dir, 'windows/intermediate.pem')), false);
        const exposed = output.stdout + output.stderr + JSON.stringify([vars, server]);
        for (const value of [pkcs8, pfx, password]) assert.ok(!exposed.includes(value));
    }
    assert.equal(publicKeys.size, 2);
    assert.equal(pins.size, 2);
    assert.equal(passwords.size, 2);
    assert.notEqual(run(dest).status, 0);
    assert.ok(publicKeys.has(parseEnv(read(dest, 'main/server.env.example')).WALLET_RELEASE_PUBLIC_KEY));
});

test('legacy OSS options do not appear in signing materials or logs', options, t => {
    const dest = join(sandbox(t), 'Signing material');
    const output = run(dest, '--bucket', 'wallet-example', '--region', 'cn-hangzhou');
    assert.equal(output.status, 0, output.stderr);
    assert.match(output.stdout, /已忽略/);
    assert.doesNotMatch(output.stdout + output.stderr, /wallet-example|cn-hangzhou/);
    for (const channel of ['dev', 'main']) {
        const vars = parseEnv(read(dest, channel, 'github-variables.env'));
        const server = parseEnv(read(dest, channel, 'server.env.example'));
        assert.doesNotMatch(JSON.stringify([vars, server]), /OSS_|wallet-example|cn-hangzhou/);
    }
});

test('initialization rejects symlinks, Git directories and unsafe OSS settings before writing', options, t => {
    const root = sandbox(t);
    const link = join(root, 'link');
    const repo = join(root, 'repo');
    mkdirSync(repo);
    writeFileSync(join(repo, '.git'), 'gitdir: elsewhere');
    symlinkSync(root, link);
    const target = join(root, 'new-keys');
    for (const args of [[link], [join(link, 'new-keys')], [join(repo, 'new-keys')], ['relative/path'],
        [target, '--prefix', 'foo/../bar'], [target, '--from-site'], [target, '--region', 'cn-hangzhou'],
        [target, '--bucket', 'wallet', '--region', 'cn-ab\nOTHER=true']]) {
        assert.notEqual(run(...args).status, 0);
    }
    assert.equal(existsSync(target), false);
    assert.equal(existsSync(join(repo, 'new-keys')), false);
    assert.ok(lstatSync(link).isSymbolicLink());
});
