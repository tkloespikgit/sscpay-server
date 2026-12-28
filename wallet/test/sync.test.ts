import assert from 'node:assert/strict';
import { createHash, createPublicKey, verify } from 'node:crypto';
import { mkdtemp, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test, type TestContext } from 'node:test';
import { entropyToMnemonic } from '@scure/bip39';
import { wordlist } from '@scure/bip39/wordlists/english.js';
import type { Scope } from '../src/contracts.js';
import { syncPaired } from '../src/pairing.js';
import { derivePublicAddress } from '../src/core/hd.js';
import { networkGenesis } from '../src/core/mainnet.js';
import { networkPreset } from '../src/core/network-presets.js';
import { walletCredentials } from '../src/core/node-credentials.js';
import { networkReader } from '../src/core/balances.js';
import { contracts } from '../src/core/payment-config.js';
import { WalletSession } from '../src/core/session.js';
import { WalletSync, type SecretStorage } from '../src/core/sync.js';
import { scopeId, SyncStore } from '../src/core/sync-store.js';
import {
    deviceKey, hash, signedRequest, trustedOrigin, verifyBinding, verifyItem, type Binding, type Item, type SyncRequest, type Transport,
} from '../src/core/sync-protocol.js';
import { newDraft, type PublicWallet } from '../src/core/wallet.js';

const origin = 'https://pay.example.test';
const code = 'b'.repeat(64);
const token = 'c'.repeat(64);
const expires = '2100-01-01T00:00:00.000Z';
const cursor = 'd'.repeat(64);
const otherCursor = 'e'.repeat(64);
const setup = { environment: 'testnet', name: 'Public test', passphrase: 'TREZOR' } as const;
const phrase = entropyToMnemonic(new Uint8Array(32), wordlist);
const { summary, branches } = newDraft(setup, { phrase, expectedId: '' });
const wallet = { summary, branches };
const branch = branches[2]!;
const binding: Binding = {
    ref: 'a'.repeat(64), owner: 'user:31', merchant_id: '12', method_id: '1', version: 1, environment: 'testnet',
    network: branch.network, asset: branch.asset, source_fingerprint: branch.fingerprint, path: branch.path,
    script: branch.script, contract_address: null,
};

function item(index = 2, version = 1): Item {
    return {
        ref: String(index).padStart(64, '0'), request_ref: String(index).padStart(64, 'f'), version, index,
        address: derivePublicAddress(branch, index), status: 'ready', credited: false, review: false, evidence: [],
    };
}

function pairing(b = binding, site = origin) {
    return { kind: 'pairPreview', origin: site, package: JSON.stringify({ code, origin: site, binding: b }) } as const;
}

function batchEntries(source: PublicWallet, merchant = 'channel', owner = 'user:31') {
    return source.branches.map(({ fingerprint, network, asset, path, script }, i) => ({
        code: hash('code' + i),
        binding: {
            ...binding, environment: source.summary.environment, owner, merchant_id: merchant,
            method_id: String(i + 1), ref: hash('binding' + i), source_fingerprint: fingerprint, network, asset, path, script,
            contract_address: asset === 'USDT' ? contracts('mainnet')[network.startsWith('tron') ? 'tron' : 'ethereum'] : null,
        },
    }));
}

function batch(pairings: unknown[], mode = 'readonly') {
    return { kind: 'pairPreview', origin, package: JSON.stringify({ origin, mode, pairings }) } as const;
}

function secureStore(): SecretStorage {
    const vault = new Map<string, string>();
    return {
        available: async () => true,
        async seal(value) {
            const ref = 'local-storage-' + vault.size;
            vault.set(ref, value);
            return Buffer.from(ref);
        },
        async unseal(value) { return vault.get(value.toString())!; },
    };
}

function reply(body: unknown, status = 200) {
    return { status, json: JSON.stringify(body) };
}

async function pair(sync: WalletSync, b = binding, site = origin): Promise<string> {
    const preview = await sync.execute(wallet, pairing(b, site));
    assert.ok(preview.kind === 'scopePreview');
    const id = preview.scope.id;
    assert.ok(!JSON.stringify(preview).includes(code));
    const confirmed = await sync.execute(wallet, { kind: 'confirmScope', id });
    assert.ok(confirmed.kind === 'sources' && !JSON.stringify(confirmed).includes(token));
    return id;
}

async function database(t: TestContext) {
    const dir = await mkdtemp(join(tmpdir(), 'sscpay-readonly-'));
    const path = join(dir, 'data.sqlite');
    const store = new SyncStore(path);
    t.after(async () => {
        store.close();
        await rm(dir, { recursive: true, force: true });
    });
    return { dir, path, store };
}

const noFile = async () => undefined;
const paired = () => reply({ token, expires_at: expires, binding });
const grants = () => reply({ bindings: [binding] });
const refresh = (id: string) => ({ kind: 'syncPage', id, refresh: true, page: 0 } as const);

const networkSettings = { kind: 'networkSettings' } as const;
const saveNetwork = (network: string, nodeUrl: string) => ({ kind: 'saveNetwork', network, nodeUrl } as const);

test('node URLs persist encrypted per wallet and network and stay out of migrations', async t => {
    const { path, store } = await database(t);
    const secrets = secureStore();
    const sync = new WalletSync(store, secrets, noFile);
    const other = newDraft({ ...setup, passphrase: 'other wallet' }, { phrase, expectedId: '' });
    const rpc = 'https://rpc.example.test/private-path';
    const btc = 'http://127.0.0.1:3000/api';
    const endpoint = 'https://new.example.test/rpc';
    const eth = branch.network;
    const bitcoin = branches[0]!.network;
    const empty = { ...networkSettings, nodes: {} };
    const request = t.mock.method(globalThis, 'fetch', async () => assert.fail('saving settings must not contact a node'));
    assert.deepEqual(await sync.execute(wallet, networkSettings), empty);
    assert.deepEqual(await sync.execute(wallet, saveNetwork(eth, rpc)), { ...networkSettings, nodes: { [eth]: rpc } });
    const both = { ...networkSettings, nodes: { [eth]: rpc, [bitcoin]: btc } };
    assert.deepEqual(await sync.execute(wallet, saveNetwork(bitcoin, btc)), both);
    assert.deepEqual(await sync.execute(other, networkSettings), empty);
    await sync.execute(other, saveNetwork(eth, endpoint));
    assert.ok(!(await readFile(path)).includes(rpc));
    const records = JSON.stringify(await store.exportMigration(wallet, secrets));
    assert.ok(!records.includes(rpc) && !records.includes('local-storage-'));
    const reopened = new SyncStore(path);
    try {
        const next = new WalletSync(reopened, secrets, noFile);
        assert.deepEqual(await next.execute(wallet, networkSettings), both);
        assert.deepEqual(await next.execute(wallet, saveNetwork(branches[3]!.network, endpoint)),
            { ...networkSettings, nodes: { [eth]: endpoint, [bitcoin]: btc } });
        assert.deepEqual(await next.execute(wallet, saveNetwork(eth, '')), { ...networkSettings, nodes: { [bitcoin]: btc } });
        assert.deepEqual(await sync.execute(other, networkSettings), { ...networkSettings, nodes: { [eth]: endpoint } });
        assert.deepEqual(await sync.execute(wallet, saveNetwork(bitcoin, '')), empty);
        assert.equal(request.mock.callCount(), 0);
    } finally { reopened.close(); }
});

test('Tatum tests the supplied key before replacement and never returns it, exports it or uses it for another wallet', async t => {
    const { path, store } = await database(t);
    const secrets = secureStore();
    const sync = new WalletSync(store, secrets, noFile);
    const other = newDraft({ ...setup, passphrase: 'other wallet' }, { phrase, expectedId: '' });
    const network = branch.network;
    const nodeUrl = networkPreset(network)!.tatumUrl!;
    const saved = { ...networkSettings, nodes: { [network]: nodeUrl } };
    const save = (apiKey: string) => sync.execute(wallet, { ...saveNetwork(network, nodeUrl), apiKey });
    const probe = { kind: 'testNetwork', network, nodeUrl } as const;
    const seen: (string | null)[] = [];
    let reject = false;
    const requests = t.mock.method(globalThis, 'fetch', async (url: string, options: RequestInit) => {
        assert.equal(url, nodeUrl + '/');
        assert.equal(options.redirect, 'error');
        assert.equal(options.credentials, 'omit');
        assert.equal(options.referrerPolicy, 'no-referrer');
        assert.deepEqual(JSON.parse(String(options.body)), { jsonrpc: '2.0', id: 1, method: 'eth_chainId', params: [] });
        const key = new Headers(options.headers).get('x-api-key');
        seen.push(key);
        return reject ? new Response(key, { status: 403 }) : Response.json({ jsonrpc: '2.0', id: 1, result: '0xaa36a7' });
    });
    const old = 'fixture-testnet-one';
    const next = 'fixture-testnet-two';
    assert.deepEqual(await sync.execute(wallet, { ...probe, apiKey: old }), { kind: 'networkChecked' });
    assert.equal(store.networkNodes(summary.id).length, 0);
    assert.deepEqual(await save(old), saved);
    const [row] = store.networkNodes(summary.id);
    assert.ok(row && !row.sealed.includes(old));
    assert.ok(!(await readFile(path)).includes(old));
    assert.ok(!JSON.stringify(await store.exportMigration(wallet, secrets)).includes(old));
    const reopened = new WalletSync(store, secrets, noFile);
    assert.deepEqual(await reopened.execute(wallet, networkSettings), saved);
    store.saveNetwork(other.summary.id, network, row.sealed);
    await assert.rejects(reopened.execute(other, probe), /Tatum/);
    await assert.rejects(walletCredentials(store, secrets, summary.id)('tron-shasta'), /Tatum/);
    assert.equal(requests.mock.callCount(), 2);
    reject = true;
    await assert.rejects(save(next), (err: Error) => err.message.includes('拒绝访问') && !err.message.includes(next));
    reject = false;
    const seal = secrets.seal;
    secrets.seal = async () => Buffer.from('unreadable');
    await assert.rejects(save(next), /安全保存节点/);
    secrets.seal = seal;
    assert.deepEqual(store.networkNodes(summary.id)[0]?.sealed, row.sealed);
    assert.deepEqual(await reopened.execute(wallet, probe), { kind: 'networkChecked' });
    assert.deepEqual(await save(next), saved);
    assert.deepEqual(await reopened.execute(wallet, probe), { kind: 'networkChecked' });
    assert.deepEqual(seen, [old, old, next, next, old, next, next]);
    secrets.available = async () => false;
    await assert.rejects(reopened.execute(wallet, probe), /密钥库/);
    secrets.available = async () => true;
    await sync.execute(wallet, saveNetwork(network, ''));
    await assert.rejects(reopened.execute(wallet, probe), /Tatum/);
    assert.equal(requests.mock.callCount(), 7);
});

for (const environment of ['mainnet', 'testnet'] as const) {
    test(environment + ' BTC and LTC keep separate sealed Tatum keys across restarts and failed replacements', async t => {
        const { path, store } = await database(t);
        const secrets = secureStore();
        const sync = new WalletSync(store, secrets, noFile);
        const source = environment === 'testnet' ? wallet : newDraft({ ...setup, environment }, { phrase, expectedId: '' });
        const { id } = source.summary;
        const networks = [`bitcoin-${environment}`, `litecoin-${environment}`] as const;
        const node = (network: string) => networkPreset(network)!.tatumUrl!;
        const data = (network: string) => 'https://api.tatum.io/v4/data/blockchains/block/hash?chain=' + network + '&blockNumber=0';
        const saved: Record<string, string> = {};
        const requests = t.mock.method(globalThis, 'fetch', async (url: string, options: RequestInit) => {
            const network = networks.find(name => node(name) + '/' === url || data(name) === url);
            assert.ok(network);
            const key = new Headers(options.headers).get('x-api-key');
            const other = networks[network === networks[0] ? 1 : 0];
            if (url === data(network)) {
                if (key === 'rejected-key') return new Response(key, { status: 403 });
                assert.equal(key, 'fixture-' + network);
                return Response.json({ hash: networkGenesis[network] });
            }
            if (key === 'wrong-chain-key') return Response.json({ jsonrpc: '2.0', id: 1, result: networkGenesis[other] });
            // A public Core gateway may succeed even if the key has no Data API access.
            assert.ok(key === 'fixture-' + network || key === 'rejected-key');
            return Response.json({ jsonrpc: '2.0', id: 1, result: networkGenesis[network] });
        });
        for (const network of networks) {
            const action = saveNetwork(network, node(network));
            const apiKey = 'fixture-' + network;
            const other = networks[network === networks[0] ? 1 : 0];
            const calls = requests.mock.callCount();
            await assert.rejects(sync.execute(source, action), /API Key/);
            await assert.rejects(sync.execute(source, { ...action, kind: 'testNetwork' }), /API Key/);
            await assert.rejects(sync.execute(source, { ...action, nodeUrl: node(other), apiKey }), /其他网络/);
            assert.equal(requests.mock.callCount(), calls);
            saved[network] = node(network);
            assert.deepEqual(await sync.execute(source, { ...action, apiKey }), { ...networkSettings, nodes: saved });

            const sealed = () => store.networkNodes(id).find(row => row.network === network)!.sealed;
            const original = sealed();
            assert.ok(!original.includes(apiKey));
            assert.ok(!JSON.stringify(await store.exportMigration(source, secrets)).includes(apiKey));
            await assert.rejects(sync.execute(source, { ...action, apiKey: 'wrong-chain-key' }), /所选网络/);
            assert.deepEqual(sealed(), original);
            await assert.rejects(sync.execute(source, { ...action, apiKey: 'rejected-key' }),
                (error: Error) => error.message.includes('拒绝访问') && !error.message.includes('rejected-key'));
            assert.deepEqual(sealed(), original);
            assert.deepEqual(requests.mock.calls.slice(calls).map(call => call.arguments[0]),
                [node(network) + '/', data(network), node(network) + '/', node(network) + '/', data(network)]);
        }

        const reopened = new SyncStore(path);
        try {
            const next = new WalletSync(reopened, secrets, noFile);
            assert.deepEqual(await next.execute(source, networkSettings), { ...networkSettings, nodes: saved });
            requests.mock.resetCalls();
            for (const network of networks) {
                const probe = { kind: 'testNetwork', network, nodeUrl: node(network) } as const;
                assert.deepEqual(await next.execute(source, probe), { kind: 'networkChecked' });
            }
            assert.deepEqual(requests.mock.calls.map(call => call.arguments[0]),
                networks.flatMap(network => [node(network) + '/', data(network)]));
            requests.mock.resetCalls();
            const [btc, ltc] = networks;
            reopened.saveNetwork(id, btc, reopened.networkNodes(id).find(row => row.network === ltc)!.sealed);
            await assert.rejects(next.execute(source, { kind: 'testNetwork', network: btc, nodeUrl: node(btc) }), /API Key/);
            assert.deepEqual(await next.execute(source, networkSettings), { ...networkSettings, nodes: { [ltc]: node(ltc) } });
            assert.equal(requests.mock.callCount(), 0);
        } finally { reopened.close(); }
    });
}

test('only the selected Tatum gateway accepts a key and normal connections never request one', async t => {
    const { store } = await database(t);
    const sync = new WalletSync(store, secureStore(), noFile);
    const network = branch.network;
    const nodeUrl = networkPreset(network)!.tatumUrl!;
    const apiKey = 'fixture-private-value';
    const signal = new AbortController().signal;
    const requests = t.mock.method(globalThis, 'fetch', async (_url: string, options: RequestInit) => {
        assert.equal(new Headers(options.headers).has('x-api-key'), false);
        return new Response('ok');
    });
    for (const url of [nodeUrl + '/secret', nodeUrl + '/x/..', nodeUrl + ':444', nodeUrl + '.invalid', nodeUrl + '?token=test',
        'https://api.tatum.io', 'https://custom.example.test', networkPreset('ethereum-mainnet')!.tatumUrl!,
        networkPreset('tron-shasta')!.tatumUrl!, networkPreset(network)!.url, '']) {
        await assert.rejects(sync.execute(wallet, { ...saveNetwork(network, url), apiKey }));
        await assert.rejects(sync.execute(wallet, { kind: 'testNetwork', network, nodeUrl: url, apiKey }));
    }
    for (const key of ['', 'invalid\r\nheader', 'x'.repeat(513)]) {
        await assert.rejects(sync.execute(wallet, { ...saveNetwork(network, nodeUrl), apiKey: key }), /API Key/);
    }
    await assert.rejects(sync.execute(wallet, saveNetwork(network, nodeUrl)), /API Key/);
    await assert.rejects(networkReader(network, nodeUrl, signal), /API Key/);
    for (const chain of [network, 'tron-shasta']) {
        const read = await networkReader(chain, networkPreset(chain)!.tatumUrl!, signal, async () => apiKey);
        for (const path of ['//unknown.invalid', '/wallet/getblock?secret', '/wallet/getunknown', '/wallet/../wallet/getblock',
            '/v3/tron/transaction/account/invalid/trc20', '/v3/tatum/version', '/rpc']) {
            await assert.rejects(read(path, {}));
            await assert.rejects(read(path));
        }
    }
    assert.equal(requests.mock.callCount(), 0);
    for (const url of [nodeUrl + '.invalid', networkPreset(network)!.url]) {
        const read = await networkReader(network, url, signal, async () => assert.fail('must not resolve credentials'));
        assert.equal(await read('', {}), 'ok');
    }
    assert.equal(requests.mock.callCount(), 2);
});

test('bad node settings, swapped sealed entries and unavailable storage preserve manual operation', async t => {
    const { store } = await database(t);
    const secrets = secureStore();
    const sync = new WalletSync(store, secrets, noFile);
    const url = 'https://node.example.test/private-path';
    const network = branch.network;
    const action = saveNetwork(network, url);
    const saved = await sync.execute(wallet, action);
    const btc = branches[0]!.network;
    const [row] = store.networkNodes(summary.id);
    store.saveNetwork(summary.id, btc, row!.sealed);
    store.saveNetwork(summary.id, branches[1]!.network, Buffer.from('unreadable'));
    assert.deepEqual(await sync.execute(wallet, networkSettings), saved);
    for (const invalid of [saveNetwork('ethereum-mainnet', url), saveNetwork('__proto__', url),
        { ...action, wallet: summary.id }, { ...networkSettings, network }, saveNetwork(network, 'not-a-url'),
        saveNetwork(network, 'http://public.example.test/private-path'), saveNetwork(network, 'https://user:private-path@node.test'),
        saveNetwork(network, url + '?token=private-path'), saveNetwork(network, url + '#part')]) {
        await assert.rejects(sync.execute(wallet, invalid), error => error instanceof Error && !error.message.includes('private-path'));
    }
    for (const denied of [networkSettings, action]) await assert.rejects(sync.forAutomation().execute(wallet, denied));
    secrets.seal = async () => { throw new Error(url); };
    await assert.rejects(sync.execute(wallet, saveNetwork(network, url + '/new')), /系统密钥库/);
    assert.deepEqual(await sync.execute(wallet, networkSettings), saved);
    secrets.available = async () => false;
    const empty = { ...networkSettings, nodes: {} };
    assert.deepEqual(await sync.execute(wallet, networkSettings), empty);
    await assert.rejects(sync.execute(wallet, action), /系统密钥库/);
    secrets.available = async () => { throw new Error(url); };
    assert.deepEqual(await sync.execute(wallet, networkSettings), empty);
    assert.deepEqual(await sync.execute(wallet, saveNetwork(network, '')), empty);
    secrets.available = async () => true;
    assert.deepEqual(await sync.execute(wallet, networkSettings), empty);
});

test('locking during keychain access interrupts a node change before it can replace a saved endpoint', async t => {
    const { store } = await database(t);
    const secrets = secureStore();
    const sync = new WalletSync(store, secrets, noFile);
    const initial = await sync.execute(wallet, saveNetwork(branch.network, 'https://old.example.test'));
    const start = Promise.withResolvers<void>();
    const finish = Promise.withResolvers<Buffer>();
    secrets.seal = async () => { start.resolve(); return finish.promise; };
    const pending = sync.execute(wallet, saveNetwork(branch.network, 'https://new.example.test'));
    await start.promise;
    sync.lock();
    finish.resolve(Buffer.from('uncommitted'));
    await assert.rejects(pending);
    assert.deepEqual(await sync.execute(wallet, networkSettings), initial);
});

test('only a network in the opened wallet can be probed and a successful probe never saves the URL', async t => {
    const { store } = await database(t);
    const secrets = secureStore();
    secrets.available = async () => false;
    const sync = new WalletSync(store, secrets, noFile);
    const probe = { kind: 'testNetwork', network: branch.network, nodeUrl: 'https://rpc.example.test/demo' } as const;
    const fetch = t.mock.method(globalThis, 'fetch', async () => Response.json({ jsonrpc: '2.0', id: 1, result: '0xaa36a7' }));
    for (const network of ['ethereum-mainnet', 'tron-mainnet', 'ETH', 'ethereum', '']) {
        await assert.rejects(sync.execute(wallet, { ...probe, network }));
    }
    await assert.rejects(sync.forAutomation().execute(wallet, probe));
    assert.equal(fetch.mock.callCount(), 0);
    assert.deepEqual(await sync.execute(wallet, probe), { kind: 'networkChecked' });
    assert.equal(fetch.mock.callCount(), 1);
    assert.deepEqual(store.networkNodes(summary.id), []);
});

test('a preset for another chain or environment cannot be saved, probed or restored as a custom URL', async t => {
    const { store } = await database(t);
    const secrets = secureStore();
    const sync = new WalletSync(store, secrets, noFile);
    const network = branch.network;
    const own = networkPreset(network)!.url;
    const fetch = t.mock.method(globalThis, 'fetch', async () => assert.fail('must reject before connecting'));
    const saved = { ...networkSettings, nodes: { [network]: own } };
    assert.deepEqual(await sync.execute(wallet, saveNetwork(network, own)), saved);
    for (const other of ['bitcoin-testnet', 'ethereum-mainnet']) {
        const nodeUrl = networkPreset(other)!.url + '/';
        await assert.rejects(sync.execute(wallet, saveNetwork(network, nodeUrl)), /其他网络/);
        await assert.rejects(sync.execute(wallet, { kind: 'testNetwork', network, nodeUrl }), /其他网络/);
    }
    assert.deepEqual(await sync.execute(wallet, networkSettings), saved);
    const nodeUrl = networkPreset('ethereum-mainnet')!.url;
    store.saveNetwork(summary.id, network, await secrets.seal(JSON.stringify({ wallet: summary.id, network, nodeUrl })));
    assert.deepEqual(await sync.execute(wallet, networkSettings), { ...networkSettings, nodes: {} });
    assert.equal(fetch.mock.callCount(), 0);
});

test('every online call uses a fresh signed nonce with an independent device key and exact URL, body and token digests', async t => {
    const { path, store } = await database(t);
    const nonces = new Set<string>();
    const paths: string[] = [];
    const digest = (value: string) => createHash('sha256').update(value).digest('hex');
    let device = '';
    const transport: Transport = async request => {
        const { headers, method, path, body } = request;
        assert.equal(request.origin, origin);
        paths.push(path);
        if (method === 'POST') {
            assert.equal(headers.Authorization, undefined);
            device = JSON.parse(body).public_key;
            assert.equal(body, JSON.stringify({ code, public_key: device }));
            assert.equal(Buffer.from(device, 'base64').length, 32);
        } else {
            assert.equal(headers.Authorization, 'Bearer ' + token);
            assert.equal(body, '');
        }
        const nonce = headers['X-Wallet-Nonce']!;
        const time = headers['X-Wallet-Time']!;
        assert.match(nonce, /^[a-f0-9]{32}$/);
        assert.match(time, /^\d+$/);
        assert.ok(!nonces.has(nonce));
        nonces.add(nonce);
        const publicKey = createPublicKey({ format: 'jwk', key: {
            kty: 'OKP', crv: 'Ed25519', x: Buffer.from(device, 'base64').toString('base64url'),
        } });
        const message = [method, origin, path, time, nonce, digest(body), digest(method === 'POST' ? '' : token)].join('\n');
        assert.ok(verify(null, Buffer.from(message), publicKey, Buffer.from(headers['X-Wallet-Signature']!, 'base64')));
        if (method === 'POST') return paired();
        if (path.endsWith('/bindings')) return grants();
        if (path.endsWith(item().ref)) return reply({ binding, item: { ...item(2, 2), review: true } });
        return reply({ binding, items: [item()], cursor, snapshot: true, has_more: false });
    };
    const sync = new WalletSync(store, secureStore(), noFile, transport);
    const id = await pair(sync);
    await sync.execute(wallet, refresh(id));
    const result = await sync.execute(wallet, { kind: 'syncItem', id, ref: item().ref, page: 0 });
    assert.ok(result.kind === 'addresses' && result.data.rows[0]?.item.review);
    assert.deepEqual(paths, ['/wallet/v1/pair', '/wallet/v1/bindings', '/wallet/v1/addresses?binding=' +
        binding.ref + '&limit=100', '/wallet/v1/bindings', '/wallet/v1/addresses/' + item().ref]);
    const local = await readFile(path);
    for (const secret of [token, code, phrase, branch.xpub]) assert.ok(!local.includes(secret));
});

test('unsafe storage, insecure origins, forged bindings, wrong wallet or scope and redirects never unlock data', async t => {
    const { store } = await database(t);
    let calls = 0;
    const transport: Transport = async () => { calls++; return reply({}, 302); };
    const secrets = secureStore();
    secrets.available = async () => false;
    const sync = new WalletSync(store, secrets, noFile, transport);
    await assert.rejects(sync.execute(wallet, pairing()), /安全存储/);
    secrets.available = async () => true;
    for (const url of ['http://example.test', origin + '/sub', origin + '?token', origin + '#', origin + '@example.test',
        'https://example.test\\redirect', 'https://name:secret@example.test']) assert.throws(() => trustedOrigin(url));
    await assert.rejects(sync.execute(wallet, { ...pairing(), origin: 'https://other.example.test' }));
    for (const change of [{ owner: 'merchant:19' }, { source_fingerprint: cursor }, { script: 'other' },
        { path: 'm/0' }, { contract_address: 'fake' }, { environment: 'mainnet' }, { token }]) {
        assert.throws(() => verifyBinding(wallet, { ...binding, ...change }));
    }
    assert.equal(calls, 0);
    await assert.rejects(pair(sync));
    assert.equal(calls, 1);
    const merchant = { ...binding, owner: 'merchant:' + binding.merchant_id };
    for (const expires_at of [null, '', undefined]) {
        const invalid = new WalletSync(store, secrets, noFile, async () => reply({ token, expires_at, binding: merchant }));
        await assert.rejects(pair(invalid, merchant));
    }
    assert.deepEqual(store.sources(wallet), []);
    const validSync = new WalletSync(store, secrets, noFile, async () => paired());
    const id = await pair(validSync);
    const other: PublicWallet = { ...wallet, summary: { ...summary, id: 'different' } };
    await assert.rejects(validSync.execute(other, refresh(id)));
    for (const [key, value] of Object.entries({ owner: 'user:2', merchant_id: '32', method_id: '9', ref: token })) {
        assert.notEqual(scopeId(wallet, origin, { ...binding, [key]: value }, false), id);
    }
    assert.notEqual(scopeId(wallet, 'https://other.example.test', binding, false), id);
    assert.notEqual(scopeId(wallet, origin, binding, true), id);
});

test('the pairing transport refuses incomplete or unknown batch scope fields before sending a code', async () => {
    const key = deviceKey();
    const requests: SyncRequest[] = [];
    const transport: Transport = async request => { requests.push(request); return paired(); };
    for (const auth of [
        { code, mode: 'readonly' }, { code, binding: binding.ref }, { code, mode: 'unknown', binding: binding.ref },
        { code, mode: 'manual', binding: 'invalid' }, { code, binding: binding.ref, mode: 'automatic', token },
    ]) {
        await assert.rejects(signedRequest(transport, new AbortController().signal, origin, key, '/wallet/v1/pair', auth));
    }
    assert.deepEqual(requests, []);
});

test('initial address sync gives each asset a turn and resumes long histories within site limits', async t => {
    t.mock.timers.enable({ apis: ['Date', 'setTimeout'], now: 1000 });
    const sources = batchEntries(wallet, '12').map(({ binding }) => ({
        id: binding.ref, origin, binding, offline: false, timestamp: expires,
    }));
    const response = { kind: 'batchPaired' as const, sources, pairedIds: sources.map(s => s.id), failures: [] };
    const progress = { isConnected: true, textContent: '' };
    const first = sources[0]!;
    const calls: string[] = [];
    let pages = 0;
    const done = syncPaired(sources, response, progress, async action => {
        assert.ok(action.kind === 'syncPage' && action.refresh);
        const scope = sources.find(s => s.id === action.id)!;
        calls.push(scope.id);
        const next = scope === first && ++pages < 21;
        return { kind: 'addresses', data: { scope, next, page: 0, total: scope === first ? pages * 100 : 1,
            checked: 0, fresh: 0, subtotal: '0', oldest: null, rows: [] } };
    });
    await new Promise<void>(resolve => setImmediate(resolve));
    assert.deepEqual(calls.slice(0, 5), response.pairedIds);
    assert.equal(calls.length, 24);
    assert.match(progress.textContent, /稍后自动继续同步/);
    t.mock.timers.tick(61000);
    const report = await done;
    assert.ok(report?.length === 5 && report.every(r => !r.warning));
    assert.equal(calls.length, 25);
    assert.match(report[0]!.message, /2100 个地址/);
});

test('one mainnet batch previews five verified assets locally and pairs them in order with the same device', async t => {
    const main = newDraft({ ...setup, environment: 'mainnet' }, { phrase, expectedId: '' });
    const entries = batchEntries(main);
    const { store, path } = await database(t);
    const requests: SyncRequest[] = [];
    const sync = new WalletSync(store, secureStore(), noFile, async request => {
        const entry = entries[requests.length]!;
        requests.push(request);
        return reply({ binding: entry.binding, expires_at: null, token: hash(entry.code) });
    });
    const action = batch(entries, 'manual');
    const preview = await sync.execute(main, action);
    assert.ok(preview.kind === 'batchPreview' && preview.mode === 'manual');
    assert.match(preview.id, /^[a-f0-9]{64}$/);
    assert.deepEqual(preview.scopes.map(scope => scope.binding), entries.map(entry => entry.binding));
    assert.deepEqual(store.sources(main), []);
    assert.equal(requests.length, 0);
    const ids = preview.scopes.map(scope => scope.id);
    preview.scopes[0]!.binding = entries[1]!.binding;
    const confirm = { kind: 'confirmScope', id: preview.id } as const;
    const result = await sync.execute(main, confirm);
    assert.ok(result.kind === 'batchPaired');
    assert.deepEqual(result.pairedIds, ids);
    assert.deepEqual(result.failures, []);
    assert.equal(result.sources.length, 5);
    const device = JSON.parse(requests[0]!.body).public_key;
    const publicKey = createPublicKey({ format: 'jwk', key: {
        kty: 'OKP', crv: 'Ed25519', x: Buffer.from(device, 'base64').toString('base64url'),
    } });
    const local = await readFile(path);
    for (const [index, entry] of entries.entries()) {
        const { method, origin: site, path, headers, body } = requests[index]!;
        assert.deepEqual([method, site, path], ['POST', origin, '/wallet/v1/pair']);
        assert.equal(body, JSON.stringify({ code: entry.code, public_key: device, binding: entry.binding.ref, mode: 'manual' }));
        const message = [method, site, path, headers['X-Wallet-Time'], headers['X-Wallet-Nonce'], hash(body), hash('')].join('\n');
        assert.ok(verify(null, Buffer.from(message), publicKey, Buffer.from(headers['X-Wallet-Signature']!, 'base64')));
        const saved = store.load(main, ids[index]!);
        assert.ok(saved.sealed && saved.scope.timestamp === null);
        assert.deepEqual(saved.scope.binding, entry.binding);
        for (const secret of [entry.code, hash(entry.code)]) {
            assert.ok(!JSON.stringify([preview, result]).includes(secret));
            assert.ok(!local.includes(secret));
        }
    }
    await assert.rejects(sync.execute(main, confirm));
    await assert.rejects(sync.execute(main, batch(batchEntries(main, '12', 'merchant:12'), 'automatic')), /保管方/);
    assert.equal(requests.length, 5);
});

test('an invalid batch, wrong wallet, partial confirmation or superseded preview cannot send any pairing code', async t => {
    const { store } = await database(t);
    const requests: SyncRequest[] = [];
    const sync = new WalletSync(store, secureStore(), noFile, async request => { requests.push(request); return paired(); });
    const [first, second] = batchEntries(wallet, '12');
    assert.ok(first && second);
    const action = batch([first, second]);
    const original = await sync.execute(wallet, action);
    const current = await sync.execute(wallet, action);
    assert.ok(original.kind === 'batchPreview' && current.kind === 'batchPreview');
    assert.notEqual(original.id, current.id);
    await assert.rejects(sync.execute(wallet, { kind: 'confirmScope', id: original.id }));
    await sync.execute(wallet, action);
    await assert.rejects(sync.execute(wallet, { kind: 'confirmScope', id: current.scopes[0]!.id }));
    const other = newDraft({ ...setup, passphrase: 'other' }, { phrase, expectedId: '' });
    const preview = await sync.execute(wallet, action);
    assert.ok(preview.kind === 'batchPreview');
    await assert.rejects(sync.execute(other, { kind: 'confirmScope', id: preview.id }));
    for (const malformed of [
        { ...action, origin: 'https://other.example.test' }, { ...action, package: 'x'.repeat(8193) },
        batch([]), batch([first]), batch(Array(6).fill(first)), batch([first, second], 'manual'), batch([first, second], 'other'),
    ]) await assert.rejects(sync.execute(wallet, malformed));
    const changed = (values: Partial<Binding>) => ({ ...second, binding: { ...second.binding, ...values } });
    for (const invalid of [
        { ...second, code: first.code }, { ...second, origin }, { ...second, code: 'invalid' },
        changed({ ref: first.binding.ref }), changed({ method_id: first.binding.method_id }),
        changed({ owner: 'user:32' }), changed({ merchant_id: '13' }), changed({ environment: 'mainnet' }),
        changed({ ...first.binding, method_id: '3', ref: hash('duplicate-asset') }),
        batchEntries(other, '12')[1],
    ]) await assert.rejects(sync.execute(wallet, batch([first, invalid])), /第 2 项/);
    assert.deepEqual(requests, []);
    assert.deepEqual(store.sources(wallet), []);
});

test('batch failures preserve previous credentials, do not expose raw errors and do not prevent later pairings', async t => {
    const { store } = await database(t);
    const entries = batchEntries(wallet, '12').slice(0, 3);
    const requests: SyncRequest[] = [];
    const sync = new WalletSync(store, secureStore(), noFile, async request => {
        const index = requests.length;
        requests.push(request);
        if (index === 1) return reply({}, 401);
        if (index === 2) throw new Error(request.body);
        return reply({ binding: entries[index === 0 ? 0 : 2]!.binding, token, expires_at: expires });
    });
    const previous = await pair(sync, entries[0]!.binding);
    const credentials = store.load(wallet, previous).sealed;
    const preview = await sync.execute(wallet, batch(entries));
    assert.ok(preview.kind === 'batchPreview' && preview.mode === 'readonly');
    const [a, b, c] = preview.scopes.map(s => s.id);
    const result = await sync.execute(wallet, { kind: 'confirmScope', id: preview.id });
    assert.ok(result.kind === 'batchPaired');
    assert.deepEqual(result.pairedIds, [c]);
    assert.deepEqual(result.failures.map(f => f.id), [a, b]);
    assert.match(result.failures[0]!.message, /配对码有效期/);
    assert.match(result.failures[1]!.message, /站点连接/);
    assert.deepEqual(result.sources.map(s => s.id), [c, previous]);
    assert.deepEqual(store.load(wallet, previous).sealed, credentials);
    assert.ok(!JSON.stringify(result).includes(entries[1]!.code));
    assert.equal(requests.length, 4);
    assert.deepEqual(requests.slice(1).map(request => JSON.parse(request.body).mode), ['readonly', 'readonly', 'readonly']);
});

test('merchant batch rejects both promoted readers and temporary sweep grants, including swapped channel replies', async t => {
    const main = newDraft({ ...setup, environment: 'mainnet' }, { phrase, expectedId: '' });
    const entries = batchEntries(main, '12', 'merchant:12').slice(0, 2);
    const { store } = await database(t);
    for (const mode of ['readonly', 'automatic']) {
        let calls = 0;
        const sync = new WalletSync(store, secureStore(), noFile, async () => {
            const first = calls++ === 0;
            const permanent = first ? mode === 'readonly' : mode !== 'readonly';
            return reply({ binding: entries[0]!.binding, expires_at: permanent ? null : expires, token });
        });
        const preview = await sync.execute(main, batch(entries, mode));
        assert.ok(preview.kind === 'batchPreview');
        const result = await sync.execute(main, { kind: 'confirmScope', id: preview.id });
        assert.ok(result.kind === 'batchPaired' && result.failures.length === 2);
        for (const failure of result.failures) assert.match(failure.message, /渠道或授权/);
        assert.equal(calls, 2);
        assert.deepEqual(result.sources, []);
        assert.deepEqual(result.pairedIds, []);
    }
});

test('locking during a batch keeps completed registrations but discards the in-flight response and remaining codes', async t => {
    const { store } = await database(t);
    const entries = batchEntries(wallet, '12').slice(0, 3);
    const start = Promise.withResolvers<SyncRequest>();
    const finish = Promise.withResolvers<ReturnType<typeof reply>>();
    let calls = 0;
    const sync = new WalletSync(store, secureStore(), noFile, async request => {
        if (++calls === 1) return reply({ binding: entries[0]!.binding, token, expires_at: expires });
        start.resolve(request);
        return finish.promise;
    });
    const preview = await sync.execute(wallet, batch(entries));
    assert.ok(preview.kind === 'batchPreview');
    const confirm = { kind: 'confirmScope', id: preview.id } as const;
    const response = sync.execute(wallet, confirm);
    const request = await start.promise;
    sync.lock();
    assert.ok(request.signal.aborted);
    finish.resolve(reply({ binding: entries[1]!.binding, token, expires_at: expires }));
    await assert.rejects(response);
    await assert.rejects(sync.execute(wallet, confirm));
    assert.equal(calls, 2);
    assert.deepEqual(store.sources(wallet).map(s => s.id), [preview.scopes[0]!.id]);
});

test('pagination commits valid pages and cursors together, resumes after restart, and rebuilds an expired cursor', async t => {
    const { store, path } = await database(t);
    const secrets = secureStore();
    let page = 0;
    const pages: string[] = [];
    const transport: Transport = async r => {
        if (r.method === 'POST') return paired();
        if (r.path.endsWith('bindings')) return grants();
        pages.push(r.path);
        switch (++page) {
            case 1: return reply({ binding, items: [item()], cursor, snapshot: true, has_more: true });
            case 2: return reply({ binding, items: [item(3), { ...item(4), address: item(5).address }],
                cursor: otherCursor, snapshot: false, has_more: false });
            case 3: return reply({ binding, items: [item(3)], cursor: otherCursor, snapshot: false, has_more: false });
            case 4: return reply({ binding, items: [item(3)], cursor: otherCursor, snapshot: false, has_more: false });
            case 5: return reply({}, 409);
            default: return reply({ binding, items: [item(4)], cursor, snapshot: true, has_more: false });
        }
    };
    const first = new WalletSync(store, secrets, noFile, transport);
    const id = await pair(first);
    const result = await first.execute(wallet, refresh(id));
    assert.ok(result.kind === 'addresses' && result.data.total === 1 && result.data.next);
    await assert.rejects(first.execute(wallet, refresh(id)));
    assert.equal(store.load(wallet, id).cursor, cursor);
    assert.equal(store.page(wallet, result.data.scope, 0).total, 1);
    const reopened = new SyncStore(path);
    try {
        const second = new WalletSync(reopened, secrets, noFile, transport);
        for (let i = 0; i < 2; i++) {
            const next = await second.execute(wallet, refresh(id));
            assert.ok(next.kind === 'addresses' && next.data.total === 2 && !next.data.next);
        }
        const rebuilt = await second.execute(wallet, refresh(id));
        assert.ok(rebuilt.kind === 'addresses' && rebuilt.data.total === 1 && rebuilt.data.rows[0]?.item.index === 4);
        assert.deepEqual(pages.map(p => new URL(origin + p).searchParams.get('cursor')),
            [null, cursor, cursor, otherCursor, otherCursor, null]);
    } finally { reopened.close(); }
});

test('simultaneous grants isolate device credentials and records by origin, owner, channel and order merchant', async t => {
    const { store } = await database(t);
    const grantsByToken = new Map<string, { site: string; grant: Binding }>();
    const devices = new Set<string>();
    const choices: [string, Binding][] = [
        [origin, binding], ['https://different.example.test', binding],
        [origin, { ...binding, owner: 'merchant:12' }],
        [origin, { ...binding, merchant_id: '33' }], [origin, { ...binding, method_id: '8' }],
    ];
    const sync = new WalletSync(store, secureStore(), noFile, async request => {
        if (request.method === 'POST') {
            const [site, grant] = choices[devices.size]!;
            devices.add(JSON.parse(request.body).public_key);
            const nextToken = String(devices.size).padStart(64, 'a');
            grantsByToken.set('Bearer ' + nextToken, { site, grant });
            return reply({ binding: grant, token: nextToken, expires_at: expires });
        }
        const { site, grant } = grantsByToken.get(request.headers.Authorization!)!;
        assert.equal(site, request.origin);
        if (request.path.endsWith('bindings')) return reply({ bindings: [grant] });
        return reply({ binding: grant, cursor, items: [item()], has_more: false, snapshot: true });
    });
    const ids: string[] = [];
    for (const [site, grant] of choices) ids.push(await pair(sync, grant, site));
    assert.equal(devices.size, choices.length);
    assert.equal(store.sources(wallet).length, choices.length);
    for (const [i, id] of ids.entries()) {
        const result = await sync.execute(wallet, refresh(id));
        assert.ok(result.kind === 'addresses');
        assert.equal(result.data.scope.origin, choices[i]![0]);
        assert.deepEqual(result.data.scope.binding, choices[i]![1]);
        assert.equal(result.data.total, 1);
    }
    await sync.execute(wallet, { kind: 'forgetScope', id: ids[0]! });
    assert.equal(store.sources(wallet).length, 4);
    assert.throws(() => store.load(wallet, ids[0]!));
    assert.equal(store.load(wallet, ids[1]!).cursor, cursor);
});

test('the same receiving branch cannot relabel cached records, approvals or review holds across merchants', async t => {
    const { store } = await database(t);
    const timestamp = expires;
    const scope = { id: scopeId(wallet, origin, binding, false), binding, origin, offline: false, timestamp };
    const credited = { ...item(), credited: true, status: 'credited',
        evidence: [{ tx_hash: 'a'.repeat(64), position: 'native:0', units: '75000' }] };
    store.register(wallet, scope, Buffer.from('test-device'), []);
    store.commit(scope.id, [credited], { cursor, reset: true, more: false });
    for (const change of [{ owner: 'merchant:12' }, { owner: 'user:99' }, { merchant_id: '83' }, { method_id: '99' }]) {
        const changed = { ...binding, ...change };
        const forged = { ...scope, binding: changed };
        assert.throws(() => store.register(wallet, forged, Buffer.from('new-device'), []));
        assert.throws(() => store.page(wallet, forged, 0));
        assert.throws(() => store.candidates(wallet, forged));
        assert.throws(() => store.selected(wallet, forged, [credited.ref]));
        assert.throws(() => [...store.automaticReceipts(wallet, forged)]);
        const other = { ...forged, id: scopeId(wallet, origin, changed, false) };
        store.register(wallet, other, Buffer.from('other-device'), []);
        store.commit(other.id, [{ ...item(3), review: true }], { cursor, reset: true, more: false });
        assert.throws(() => [...store.automaticReceipts(wallet, other)], /待复核/);
    }
    assert.deepEqual([...store.automaticReceipts(wallet, scope)], [credited]);
    store.commit(scope.id, [{ ...item(4), review: true }]);
    assert.throws(() => store.automaticReceipts(wallet, scope).next(), /待复核/);
});

test('a rate-limited or timed-out node invalidates the last observation without losing local evidence', async t => {
    const { store } = await database(t);
    const scope = { id: scopeId(wallet, origin, binding, true), binding, origin, offline: true, timestamp: expires };
    const original = item();
    store.register(wallet, scope, null, [original]);
    const sync = new WalletSync(store, secureStore(), noFile, async () => { throw new Error('Unexpected sync request'); });
    const request = { kind: 'checkBalances', id: scope.id, page: 0,
        nodeUrl: 'https://rpc.example.test', contractAddress: '' } as const;
    let timedOut = false;
    const fetch = t.mock.method(globalThis, 'fetch', async () => {
        if (timedOut) throw new DOMException('timeout-marker', 'TimeoutError');
        return new Response('limit-marker', { status: 429 });
    });
    for (timedOut of [false, true]) {
        store.observe(scope, [original], [{ address: original.address, units: '123456', blockHash: cursor,
            height: 11, observedAt: new Date().toISOString() }]);
        const result = await sync.execute(wallet, request);
        assert.ok(result.kind === 'addresses' && result.data.warning);
        assert.doesNotMatch(result.data.warning, /marker/);
        assert.equal(result.data.subtotal, '0');
        assert.equal(result.data.rows[0]?.balance?.units, '123456');
        assert.ok(result.data.rows[0]?.stale);
        assert.deepEqual(result.data.rows[0]?.item, original);
    }
    assert.equal(fetch.mock.callCount(), 2);
});

test('new evidence marks a previous observation stale, and replay cannot roll back evidence or advance a conflicting page', async t => {
    const { store } = await database(t);
    const id = scopeId(wallet, origin, binding, true);
    const scope = { id, binding, origin, offline: true, timestamp: new Date().toISOString() };
    const original = item();
    store.register(wallet, scope, null, [original]);
    store.observe(scope, [original], [{ address: original.address, units: '0', blockHash: cursor,
        height: 10, observedAt: new Date().toISOString() }]);
    const current = () => store.page(wallet, scope, 0).rows[0]!;
    assert.equal(current().stale, false);
    const late = { ...original, version: 2, review: true };
    store.commit(id, [late]);
    assert.equal(current().stale, true);
    store.commit(id, [original]);
    assert.deepEqual(current().item, late);
    assert.throws(() => store.commit(id, [item(5), { ...late, credited: true }], { cursor, more: false, reset: false }));
    assert.equal(store.page(wallet, scope, 0).total, 1);
    assert.equal(store.load(wallet, id).cursor, null);
    assert.deepEqual(current().item, late);
    store.observe(scope, [late], [{ address: late.address, units: '1', blockHash: cursor,
        height: 11, observedAt: new Date().toISOString() }]);
    store.commit(id, [{ ...original, version: 3 }]);
    assert.equal(current().stale, true);
});

test('revocation and changed scopes remove access, and pending network work cannot outlive a wallet lock', async t => {
    const { store } = await database(t);
    const secrets = secureStore();
    for (const denied of [reply({}, 401), reply({}, 403), reply({}, 404), reply({ bindings: [{ ...binding, merchant_id: '88' }] })]) {
        const sync = new WalletSync(store, secrets, noFile, async r => r.method === 'POST' ? paired() : denied);
        const id = await pair(sync);
        await assert.rejects(sync.execute(wallet, refresh(id)), /授权已失效/);
        assert.deepEqual(store.sources(wallet), []);
    }
    const start = Promise.withResolvers<SyncRequest>();
    const finish = Promise.withResolvers<ReturnType<typeof reply>>();
    const sync = new WalletSync(store, secrets, noFile, request => { start.resolve(request); return finish.promise; });
    const process = pair(sync);
    const request = await start.promise;
    sync.lock();
    assert.ok(request.signal.aborted);
    finish.resolve(paired());
    await assert.rejects(process);
    assert.deepEqual(store.sources(wallet), []);
    const session = new WalletSession({ open: noFile, save: noFile, saveConfig: noFile }, sync);
    assert.equal((await session.request(pairing())).kind, 'error');
    await session.request({ kind: 'recover', setup, phrase, expectedId: '' });
    assert.equal((await session.request({ kind: 'sources' })).kind, 'error');
});

test('offline manifests are rederived, separate from online sources, and historical rotation preserves exact balance evidence', async t => {
    const { dir, store } = await database(t);
    const path = join(dir, 'manifest.json');
    const manifest = {
        origin, binding, items: Array.from({ length: 7 }, (_, i) => item(i + 2)), exported_at: '2026-12-18T10:00:00.000Z',
    };
    const last = manifest.items[6]!;
    last.credited = true;
    last.evidence = [{ tx_hash: 'a'.repeat(64), position: 'native:0', units: '999999999999999999999' }];
    for (const change of [{ index: 1 }, { index: 2147483648 }, { address: item(5).address }, { evidence: [...last.evidence, ...last.evidence] },
        { evidence: [{ ...last.evidence[0], units: 1.23 }] }, { review: 'false' }, { signature: 'invalid' }]) {
        assert.throws(() => verifyItem(wallet, binding, { ...last, ...change }));
    }
    const offline = { kind: 'manifestPreview', origin } as const;
    const queried: string[][] = [];
    const sync = new WalletSync(store, secureStore(), async () => path, async () => { throw new Error(); },
        async (config, addresses) => {
            assert.equal(config.network, 'ethereum-sepolia');
            if (addresses.includes(last.address)) assert.deepEqual(config.evidence?.[last.address], last.evidence);
            queried.push(addresses);
            if (queried.length === 3) throw new Error('sensitive-marker');
            return addresses.map(address => ({ address, units: '12345678901234567890', blockHash: token,
                height: 100, observedAt: new Date().toISOString() }));
        });
    await writeFile(path, JSON.stringify({ ...manifest, items: [item(), { ...last, index: 10 }] }));
    await assert.rejects(sync.execute(wallet, offline));
    await writeFile(path, JSON.stringify(manifest));
    const preview = await sync.execute(wallet, offline);
    assert.ok(preview.kind === 'scopePreview' && preview.count === 7);
    assert.deepEqual(store.sources(wallet), []);
    const scope: Scope = preview.scope;
    const id = scope.id;
    await sync.execute(wallet, { kind: 'confirmScope', id });
    const check = { kind: 'checkBalances', id, page: 0, nodeUrl: 'https://rpc.example.test', contractAddress: '' } as const;
    const first = await sync.execute(wallet, check);
    assert.ok(first.kind === 'addresses' && first.data.checked === 5);
    assert.equal(queried[0]![0], last.address);
    const second = await sync.execute(wallet, check);
    assert.ok(second.kind === 'addresses' && second.data.checked === 7);
    assert.equal(second.data.fresh, 7);
    assert.equal(second.data.subtotal, (7n * 12345678901234567890n).toString());
    const row = second.data.rows.find(record => record.item.credited);
    assert.equal(row?.balance?.units, '12345678901234567890');
    assert.equal(row?.item.evidence[0]?.units, '999999999999999999999');
    const third = await sync.execute(wallet, check);
    assert.ok(third.kind === 'addresses' && third.data.warning && !third.data.warning.includes('sensitive-marker'));
    assert.equal(third.data.fresh, 2);
    assert.equal(third.data.subtotal, (2n * 12345678901234567890n).toString());
    assert.ok(third.data.rows.some(record => record.stale && record.balance));
    await sync.execute(wallet, { kind: 'forgetScope', id });
    assert.deepEqual(store.sources(wallet), []);
});
