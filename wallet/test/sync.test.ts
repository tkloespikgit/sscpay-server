import assert from 'node:assert/strict';
import { createHash, createPublicKey, verify } from 'node:crypto';
import { mkdtemp, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test, type TestContext } from 'node:test';
import { entropyToMnemonic } from '@scure/bip39';
import { wordlist } from '@scure/bip39/wordlists/english.js';
import type { Scope } from '../src/contracts.js';
import { derivePublicAddress } from '../src/core/hd.js';
import { WalletSession } from '../src/core/session.js';
import { WalletSync, type SecretStorage } from '../src/core/sync.js';
import { scopeId, SyncStore } from '../src/core/sync-store.js';
import {
    trustedOrigin, verifyBinding, verifyItem, type Binding, type Item, type SyncRequest, type Transport,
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
        nodeUrl: 'https://rpc.example.test', genesisHash: '', contractAddress: '' } as const;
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
    const check = { kind: 'checkBalances', id, page: 0, nodeUrl: 'https://rpc.example.test', genesisHash: '', contractAddress: '' } as const;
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
