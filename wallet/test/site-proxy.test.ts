import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { once } from 'node:events';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { createServer } from 'node:http';
import { createServer as httpsServer } from 'node:https';
import { createServer as tcpServer, type Server } from 'node:net';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test, type TestContext } from 'node:test';
import { getCACertificates, setDefaultCACertificates } from 'node:tls';
import { deviceKey, hash, httpsTransport, signedRequest, type SyncRequest } from '../src/core/sync-protocol.js';
import { siteAgent } from '../src/core/site-proxy.js';
import { archiveTransport } from '../src/core/update-download.js';
import { InputError } from '../src/core/wallet.js';

const origin = 'https://pay.example.test';
const key = deviceKey();
const code = hash('fixture pairing');
const token = hash('fixture authorization');

async function listen(t: TestContext, server: Server) {
    server.listen(0, '127.0.0.1');
    t.after(() => { server.close(); });
    await once(server, 'listening');
    const address = server.address();
    assert.ok(address && typeof address !== 'string');
    return '127.0.0.1:' + address.port;
}

test('system routing honors DIRECT and rejects unsupported proxy settings without falling back to a direct request', async () => {
    const signal = new AbortController().signal;
    assert.equal(await siteAgent(origin, async () => 'DIRECT; PROXY localhost:3128', signal), false);
    for (const route of ['SOCKS5 127.0.0.1:1080; DIRECT', 'PROXY user:private@proxy:1080', 'PROXY proxy:99999',
        'PROXY proxy:0', 'PROXY proxy:80/path', 'PROXY proxy:80\r\nHost: x', '']) {
        await assert.rejects(siteAgent(origin, async () => route, signal), /系统代理配置不受支持/);
    }
    await assert.rejects(siteAgent(origin, async () => { throw new Error(token); }, signal),
        (error: Error) => error instanceof InputError && error.message.includes('无法读取') && !error.message.includes(token));
});

test('locking while proxy discovery is pending cancels the signed request', async () => {
    const controller = new AbortController();
    const waiting = Promise.withResolvers<string>();
    const pending = signedRequest(options => httpsTransport(options, () => waiting.promise),
        controller.signal, origin, key, '/wallet/v1/pair', { code });
    controller.abort();
    await assert.rejects(pending, { name: 'AbortError' });
    waiting.resolve('DIRECT');
});

test('a connection reset during TLS setup reports a network issue instead of a storage failure', async t => {
    const site = 'https://' + await listen(t, tcpServer(socket => socket.destroy()));
    await assert.rejects(signedRequest(options => httpsTransport(options, async () => 'DIRECT'),
        new AbortController().signal, site, key, '/wallet/v1/pair', { code }), /连接被重置/);
});

test('locking cancels a pending tunnel without sending a signed request', { timeout: 3000 }, async t => {
    const proxy = createServer();
    const connected = Promise.withResolvers<void>();
    proxy.on('connect', (_req, socket) => {
        t.after(() => { socket.destroy(); });
        connected.resolve();
    });
    const address = await listen(t, proxy);
    const controller = new AbortController();
    const pending = signedRequest(options => httpsTransport(options, async () => 'PROXY ' + address),
        controller.signal, origin, key, '/wallet/v1/pair', { code });
    await connected.promise;
    controller.abort();
    await assert.rejects(pending, { name: 'AbortError' });
});

test('a denied tunnel never reveals the pairing payload, reflects proxy text or retries directly', async t => {
    const proxy = createServer();
    const requests: string[] = [];
    proxy.on('connect', (req, socket, head) => {
        requests.push(req.url!);
        assert.equal(head.length, 0);
        assert.ok(Object.keys(req.headers).every(header => ['host', 'proxy-connection', 'connection'].includes(header)));
        socket.end('HTTP/1.1 407 ' + token + '\r\nContent-Length: 0\r\n\r\n');
    });
    const address = await listen(t, proxy);
    await assert.rejects(signedRequest(options => httpsTransport(options, async () => 'PROXY ' + address + '; DIRECT'),
        new AbortController().signal, origin, key, '/wallet/v1/pair', { code }), (error: Error) =>
        error instanceof InputError && error.message.includes('系统代理') && !error.message.includes(token));
    assert.deepEqual(requests, ['pay.example.test:443']);
});

test('pairing, authenticated sync and archive downloads retain HTTPS and credentials inside CONNECT', async t => {
    const directory = await mkdtemp(join(tmpdir(), 'sscpay-proxy-'));
    const previous = getCACertificates();
    t.after(async () => {
        setDefaultCACertificates(previous);
        await rm(directory, { recursive: true, force: true });
    });
    const path = join(directory, 'test-key.pem');
    const cert = execFileSync('openssl', [
        'req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '1', '-subj', '/CN=pay.example.test',
        '-addext', 'subjectAltName=DNS:pay.example.test,IP:127.0.0.1', '-keyout', path,
    ], { stdio: ['ignore', 'pipe', 'ignore'] });
    const tls = { key: await readFile(path), cert };
    const visited: string[] = [];
    const site = httpsServer(tls, async (req, res) => {
        visited.push(req.method + ' ' + req.url);
        assert.ok(req.headers['x-wallet-signature']);
        assert.equal(req.headers.cookie, undefined);
        res.setHeader('Set-Cookie', 'session=unused');
        if (req.method === 'POST') {
            let body = '';
            for await (const chunk of req) body += chunk;
            assert.equal(JSON.parse(body).code, code);
            assert.equal(req.headers.authorization, undefined);
        } else assert.equal(req.headers.authorization, 'Bearer ' + token);
        if (req.url!.endsWith('/archive')) {
            assert.equal(req.headers['accept-encoding'], 'identity');
            res.writeHead(200, { 'Content-Type': 'application/octet-stream' }).end('archive');
        } else if (req.url!.includes('?')) {
            res.writeHead(302, { Location: '/elsewhere' }).end();
        } else res.writeHead(200, { 'Content-Type': 'application/json' }).end('{}');
    });
    const direct = 'https://' + await listen(t, site);
    const proxy = createServer();
    const secureProxy = httpsServer(tls);
    const targets: string[] = [];
    for (const server of [proxy, secureProxy]) {
        server.on('connect', (req, socket, head) => {
            targets.push(req.url!);
            assert.equal(head.length, 0);
            assert.equal(req.headers.authorization, undefined);
            assert.equal(req.headers['x-wallet-signature'], undefined);
            socket.write('HTTP/1.1 200 Connection Established\r\n\r\n');
            site.emit('connection', socket);
        });
    }
    const plain = 'PROXY ' + await listen(t, proxy);
    const secure = 'HTTPS ' + await listen(t, secureProxy);
    const signal = new AbortController().signal;
    const resolve = async (url: string) => {
        assert.equal(url, origin + '/');
        return plain;
    };
    const send = (options: SyncRequest) => httpsTransport(options, resolve);
    await assert.rejects(signedRequest(send, signal, origin, key, '/wallet/v1/pair', { code }), /证书/);
    assert.deepEqual(visited, []);
    setDefaultCACertificates([cert]);
    assert.deepEqual(await signedRequest(send, signal, origin, key, '/wallet/v1/pair', { code }), { status: 200, json: '{}' });
    assert.equal((await signedRequest(options => httpsTransport(options, async () => secure),
        signal, origin, key, '/wallet/v1/bindings', { token })).status, 200);
    assert.equal((await signedRequest(send, signal, origin, key, '/wallet/v1/bindings?automatic=1', { token })).status, 302);
    const archive = '/wallet/v1/updates/win32-x64/1.1.3/archive';
    const download = await signedRequest(async options => {
        const response = await archiveTransport(options, resolve);
        let bytes = '';
        for await (const part of response) bytes += part;
        return { status: response.statusCode!, json: bytes };
    }, signal, origin, key, archive, { token });
    assert.equal(download.json, 'archive');
    assert.deepEqual(targets, Array(5).fill('pay.example.test:443'));
    assert.equal((await signedRequest(options => httpsTransport(options, async () => 'DIRECT'),
        signal, direct, key, '/wallet/v1/bindings', { token })).status, 200);
    assert.deepEqual(visited, ['POST /wallet/v1/pair', 'GET /wallet/v1/bindings', 'GET /wallet/v1/bindings?automatic=1',
        'GET ' + archive, 'GET /wallet/v1/bindings']);
});
