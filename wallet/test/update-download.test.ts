import assert from 'node:assert/strict';
import { createPrivateKey, createPublicKey, generateKeyPairSync, sign, verify } from 'node:crypto';
import { chmod, link, mkdir, mkdtemp, readFile, readdir, rm, stat, symlink, unlink, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test, type TestContext } from 'node:test';
import { deviceKey, hash, signedRequest, type SyncRequest } from '../src/core/sync-protocol.js';
import { UpdateDownload, updateFile, updateVersion } from '../src/core/update-download.js';

const { manifest, releaseName } = await import(new URL('../../scripts/verify-release.mjs', import.meta.url).href);
const device = { origin: 'https://pay.example.test', token: hash('fixture'), key: deviceKey() };
const publicDevice = createPublicKey(createPrivateKey({ key: Buffer.from(device.key, 'base64'), type: 'pkcs8', format: 'der' }));

async function setup(t: TestContext, platform = 'darwin-arm64', version = '0.10.0') {
    const root = await mkdtemp(join(tmpdir(), 'sscpay-update-'));
    t.after(() => rm(root, { recursive: true, force: true }));
    const directory = join(root, 'updates');
    const name = releaseName(platform, version);
    const data = Buffer.alloc(300_000, 0x41);
    const file = join(root, name);
    await writeFile(file, data, { mode: 0o600 });
    const bytes: Buffer = await manifest(file, version);
    const release = generateKeyPairSync('ed25519');
    const publicKey = Buffer.from(release.publicKey.export({ format: 'jwk' }).x!, 'base64url').toString('base64');
    const options = { directory, version: '0.9.6', publicKey, platform };
    function signed(source: Buffer) {
        return { manifest: source.toString('base64'), signature: sign(null, source, release.privateKey).toString('base64') };
    }
    const requests: SyncRequest[] = [];
    const response = {
        statusCode: 200,
        complete: true,
        headers: { 'content-length': String(data.length), 'content-type': 'application/octet-stream' } as Record<string, string>,
        chunks: [data.subarray(0, 10), data.subarray(10)],
        closed: false,
        destroy() { this.closed = true; },
        async *[Symbol.asyncIterator]() { yield* this.chunks; },
    };
    const metadata = { status: 200, json: JSON.stringify(signed(bytes)) };
    const create = (config = options) => new UpdateDownload(config,
        async req => { requests.push(req); return metadata; },
        async req => { requests.push(req); return response; });
    const client = create();
    const controller = new AbortController();
    const { signal } = controller;
    async function check() {
        const info = await client.check(device, signal);
        assert.ok(info);
        return info;
    }
    return { root, directory, name, data, bytes, platform, version, requests, metadata, response, options,
        client, signal, controller, check, create, signed };
}

for (const platform of ['darwin-arm64', 'linux-x64', 'win32-x64']) {
    test(platform + ' signs two same-origin device requests and checks actual release manifests and streamed bytes', async t => {
        const f = await setup(t, platform);
        const metadata = await f.check();
        assert.equal(metadata.file, f.name);
        assert.equal(metadata.bytes, f.data.length);
        assert.equal(metadata.version, f.version);
        const seen: number[] = [];
        const update = await f.client.download(device, metadata, f.signal, (received, total) => {
            seen.push(received);
            assert.equal(total, f.data.length);
        });
        assert.deepEqual(seen, [10, f.data.length]);
        assert.equal(update.path, join(f.directory, f.name));
        assert.deepEqual(await readFile(update.path), f.data);
        assert.deepEqual(await readdir(f.directory), [f.name]);
        if (process.platform !== 'win32') assert.equal((await stat(update.path)).mode & 0o077, 0);
        assert.equal(f.response.closed, true);
        await f.client.verify(update, f.signal);

        const base = '/wallet/v1/updates/' + platform;
        assert.deepEqual(f.requests.map(req => req.path), [base, base + '/' + f.version + '/archive']);
        const nonces = new Set<string>();
        for (const { path, method, body, origin, headers } of f.requests) {
            assert.equal(origin, device.origin);
            assert.equal(method, 'GET');
            assert.equal(body, '');
            assert.equal(headers.Authorization, 'Bearer ' + device.token);
            const nonce = headers['X-Wallet-Nonce']!;
            nonces.add(nonce);
            const payload = [method, origin, path, headers['X-Wallet-Time'], nonce, hash(''), hash(device.token)].join('\n');
            assert.ok(verify(null, Buffer.from(payload), publicDevice, Buffer.from(headers['X-Wallet-Signature']!, 'base64')));
        }
        assert.equal(nonces.size, 2);
    });
}

test('no release and matching version are quiet, older versions and development releases cannot install', async t => {
    const f = await setup(t);
    const current = f.create({ ...f.options, version: f.version });
    assert.equal(await current.check(device, f.signal), undefined);
    await assert.rejects(current.download(device, await f.check(), f.signal));
    await assert.rejects(f.create({ ...f.options, version: '1.0.0' }).check(device, f.signal));
    f.metadata.status = 204;
    assert.equal(await f.client.check(device, f.signal), undefined);
    assert.ok(f.requests.every(req => !req.path.endsWith('/archive')));
    assert.ok(updateVersion('1.0.0') > updateVersion('0.999999.999999'));
    for (const version of ['v1.0.0', '1.00.0', '1.0.1-dev.abc', '1000000.0.0', '1.0', '1.0.0/../x']) {
        assert.throws(() => updateVersion(version));
    }
    assert.throws(() => updateFile('linux-arm64', '1.0.0'));
});

test('only exact stable manifests signed with the embedded key can authorize this platform', async t => {
    const f = await setup(t);
    const other = await setup(t, 'linux-x64');
    await assert.rejects(f.create({ ...f.options, publicKey: other.options.publicKey }).check(device, f.signal));
    const original = JSON.parse(f.bytes.toString());
    for (const patch of [
        { file: '../app.zip' }, { bytes: 0 }, { bytes: 1024 ** 3 + 1 }, { bytes: '300000' },
        { sha256: 'f'.repeat(63) }, { format: 'sscpay-wallet-candidate-v1' }, { format: 'sscpay-wallet-dev-v1' },
        { version: '0.10.0-dev.' + 'a'.repeat(40) }, { url: 'https://other.example.test/' }, { extra: '' },
        { platform: other.platform, file: other.name },
    ]) {
        const bytes = Buffer.from(JSON.stringify({ ...original, ...patch }, null, 2) + '\n');
        f.metadata.json = JSON.stringify(f.signed(bytes));
        await assert.rejects(f.client.check(device, f.signal));
    }
    const valid = f.signed(f.bytes);
    for (const value of [f.signed(Buffer.concat([f.bytes, Buffer.from(' ')])),
        { ...valid, signature: valid.signature + '\n' }, { ...valid, signature: other.signed(other.bytes).signature },
        { ...valid, manifest: ' ' + valid.manifest }, { ...valid, publicKey: f.options.publicKey }]) {
        f.metadata.json = JSON.stringify(value);
        await assert.rejects(f.client.check(device, f.signal));
    }
    assert.equal(f.requests.some(req => req.path.endsWith('/archive')), false);
});

test('redirects, truncated archives, content transformations and digest changes do not publish a cache file', async t => {
    const f = await setup(t);
    for (const status of [301, 302, 401, 403, 404, 503]) {
        f.metadata.status = status;
        await assert.rejects(f.client.check(device, f.signal));
    }
    f.metadata.status = 200;
    const metadata = await f.check();
    const archive = { ...f.response };
    for (const patch of [
        { statusCode: 302 }, { statusCode: 206 }, { complete: false }, { chunks: [] },
        { chunks: [Buffer.alloc(f.data.length)] }, { chunks: [f.data, Buffer.from('x')] },
        { headers: { ...archive.headers, 'content-type': 'text/html' } },
        { headers: { ...archive.headers, 'content-length': '42' } },
        { headers: { ...archive.headers, 'content-encoding': 'gzip' } },
    ]) {
        Object.assign(f.response, archive, patch);
        await assert.rejects(f.client.download(device, metadata, f.signal));
        assert.ok(f.response.closed);
        assert.deepEqual(await readdir(f.directory), []);
    }
    Object.assign(f.response, archive);
    await assert.rejects(f.client.download(device, metadata, f.signal, () => f.controller.abort()), { name: 'AbortError' });
    assert.deepEqual(await readdir(f.directory), []);
});

test('a deferred installer revalidates cached bytes and the original signed metadata even after a restart', async t => {
    const f = await setup(t);
    const metadata = await f.check();
    const update = await f.client.download(device, metadata, f.signal);
    const reopened = f.create();
    assert.deepEqual(await reopened.download(device, await reopened.check(device, f.signal).then(value => value!), f.signal), update);
    assert.equal(f.requests.filter(req => req.path.endsWith('/archive')).length, 1);
    for (const patch of [
        { file: '../other.zip' }, { sha256: hash('changed') }, { path: join(f.root, f.name) },
        { signature: 'tampered' }, { bytes: 0 }, { platform: 'linux-x64' }, { version: '2.0.0' },
    ]) await assert.rejects(reopened.verify({ ...update, ...patch }, f.signal));
    await writeFile(update.path, Buffer.alloc(update.bytes));
    await assert.rejects(reopened.verify(update, f.signal));
    await reopened.download(device, metadata, f.signal);
    assert.equal(f.requests.filter(req => req.path.endsWith('/archive')).length, 2);
    assert.deepEqual(await readFile(update.path), f.data);
});

test('private cache refuses aliases and cleanup only removes its own completed and partial downloads', async t => {
    const f = await setup(t);
    await f.client.clean();
    assert.deepEqual(await readdir(f.root), [f.name]);
    const metadata = await f.check();
    const update = await f.client.download(device, metadata, f.signal);
    const temp = join(f.directory, '.sscpay-update-' + 'a'.repeat(32) + '.tmp');
    const unrelated = join(f.directory, 'private.backup');
    await writeFile(temp, 'old download', { mode: 0o600 });
    await writeFile(unrelated, 'keep');
    await f.client.clean(f.name);
    assert.deepEqual((await readdir(f.directory)).sort(), [f.name, 'private.backup']);
    const alias = join(f.directory, 'linked');
    await link(update.path, alias);
    await assert.rejects(f.client.verify(update, f.signal));
    await assert.rejects(f.client.download(device, metadata, f.signal));
    await f.client.clean();
    assert.deepEqual(await readFile(alias), f.data);
    await unlink(alias);
    await f.client.clean();
    assert.deepEqual(await readdir(f.directory), ['private.backup']);
    if (process.platform !== 'win32') {
        await symlink(join(f.root, f.name), update.path);
        await assert.rejects(f.client.download(device, metadata, f.signal));
        await f.client.clean();
        assert.deepEqual(await readFile(update.path), f.data);
        const target = join(f.root, 'alias');
        await symlink(f.directory, target, 'dir');
        const client = f.create({ ...f.options, directory: target });
        await assert.rejects(client.clean());
        await assert.rejects(client.download(device, metadata, f.signal));
        const shared = join(f.root, 'shared');
        await mkdir(shared);
        await chmod(shared, 0o755);
        await assert.rejects(f.create({ ...f.options, directory: shared }).download(device, metadata, f.signal));
    }
    assert.equal(await readFile(unrelated, 'utf8'), 'keep');
});

test('non-HTTPS origins, embedded credentials and unrecognized update paths cannot reach a transport', async t => {
    const f = await setup(t);
    for (const origin of ['http://pay.example.test', 'https://user@pay.example.test', device.origin + '/bad']) {
        await assert.rejects(f.client.check({ ...device, origin }, f.signal));
    }
    let calls = 0;
    for (const path of ['/wallet/v1/updates/win32-x64?file=x', '/wallet/v1/updates/other', '/wallet/v1/updates/../archive',
        '/wallet/v1/updates/linux-x64/1.00.0/archive', '/wallet/v1/updates/linux-x64/1.0.0/archive?query=1']) {
        await assert.rejects(signedRequest(async () => { calls++; return { status: 204, json: '' }; },
            f.signal, device.origin, device.key, path, { token: device.token }));
    }
    assert.equal(calls, 0);
    assert.equal(f.requests.length, 0);
});
