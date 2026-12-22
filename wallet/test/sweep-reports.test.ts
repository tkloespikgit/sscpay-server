import assert from 'node:assert/strict';
import { createPrivateKey, createPublicKey, verify } from 'node:crypto';
import { mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { Address, OutScript, RawTx, TEST_NETWORK, Transaction } from '@scure/btc-signer';
import type { Scope } from '../src/contracts.js';
import { signEvm } from '../src/core/evm-sign.js';
import { derivePublicAddress } from '../src/core/hd.js';
import { localSource } from '../src/core/local-source.js';
import { WalletSession } from '../src/core/session.js';
import { signRequest } from '../src/core/sign-request.js';
import { custodian } from '../src/core/sweep-journal.js';
import { reportSweeps } from '../src/core/sweep-reports.js';
import { WalletSync, type SecretStorage } from '../src/core/sync.js';
import { deviceKey, hash, signedRequest, type Item, type SyncRequest } from '../src/core/sync-protocol.js';
import { scopeId, SyncStore } from '../src/core/sync-store.js';
import { signTron } from '../src/core/tron-sign.js';
import { quoteSpend } from '../src/core/utxo-sign.js';
import { verifiedBackup } from '../src/core/wallet.js';
import { fixture } from './auto-grant-fixture.js';

const { backup, password, passphrase } = fixture(2).grant;
const wallet = await verifiedBackup(backup, password, passphrase);
const walletId = wallet.summary.id;
const recover = () => ({ backup: Buffer.from(backup), password, passphrase });
const key = deviceKey();
const token = hash('paired device');
const signal = new AbortController().signal;
const accepted = { status: 200, json: '{"recorded":true}' };
const secrets: SecretStorage = {
    async available() { return true; },
    async seal(value) { return Buffer.from(value); },
    async unseal(value) { return value.toString(); },
};
const page = { cursor: hash('complete'), more: false, reset: true };
const confirmed = { state: 'confirmed', height: 123, blockHash: '0x' + 'b'.repeat(64), fee: '42000', confirmations: 20 } as const;

function pair(store: SyncStore, scope: Scope, items: Item[]) {
    const sealed = Buffer.from(JSON.stringify({ id: scope.id, expires: scope.timestamp, token, key }));
    store.register(wallet, scope, sealed, []);
    store.commit(scope.id, items, page);
}

function verifyRequest(request: SyncRequest) {
    const { origin, path, method, body, headers } = request;
    assert.equal(origin, 'https://pay.example.test');
    assert.equal(path, '/wallet/v1/sweeps');
    assert.equal(method, 'POST');
    assert.equal(headers.Authorization, 'Bearer ' + token);
    assert.equal(headers['Content-Type'], 'application/json');
    const payload = [method, origin, path, headers['X-Wallet-Time'], headers['X-Wallet-Nonce'], hash(body), hash(token)].join('\n');
    const publicKey = createPublicKey(createPrivateKey({ key: Buffer.from(key, 'base64'), format: 'der', type: 'pkcs8' }));
    assert.ok(verify(null, Buffer.from(payload), publicKey, Buffer.from(headers['X-Wallet-Signature']!, 'base64')));
}

test('local ETH waits for confirmation and pairing, signs the actual output and retries after restart', async t => {
    const folder = await mkdtemp(join(tmpdir(), 'wallet-reports-'));
    const path = join(folder, 'wallet.sqlite');
    let store = new SyncStore(path);
    t.after(async () => { store.close(); await rm(folder, { recursive: true, force: true }); });
    const request = fixture(2).ethereum();
    const { intent } = request;
    const destination = intent.scope;
    const address = { ...intent.item, status: 'review', review: true, credited: false, evidence: [] };
    intent.scope = localSource(wallet, { kind: 'scanLocal', fingerprint: destination.binding.source_fingerprint,
        first: 2, last: 20, contractAddress: '', nodeUrl: 'https://node.example.test' });
    intent.item = { ...intent.item, ref: hash('local'), request_ref: hash('local request'), status: 'confirmed', credited: false };
    store.commitLocal(wallet, intent.scope, [{ item: intent.item, proofs: intent.proofs, minimum: intent.minimum }]);
    const id = hash('ETH');
    const signed = await signEvm({ ...request, ...recover() });
    const archive = { id, job: id, intent, signed, created: new Date().toISOString() };
    store.evm.save(walletId, archive, await secrets.seal(JSON.stringify(archive)), null, Date.now() + 60_000);
    const calls: SyncRequest[] = [];
    const flush = (response = accepted) => reportSweeps(store, wallet, secrets,
        async sent => { calls.push(sent); return response; }, signal);
    store.evm.record(walletId, id, 'broadcast', { state: 'pending' });
    assert.equal(await flush(), 0);
    store.evm.record(walletId, id, 'observed', confirmed);
    assert.equal(await flush(), 0);
    store.close();
    store = new SyncStore(path);
    pair(store, destination, []);
    assert.equal(await flush(), 0);
    store.commit(destination.id, [address], { ...page, more: true });
    assert.equal(await flush(), 0);
    store.commit(destination.id, [address], page);
    const other = 'https://other.example.test';
    const conflict = { ...destination, origin: other, id: scopeId(wallet, other, destination.binding, false) };
    pair(store, conflict, [address]);
    assert.equal(await flush(), 0);
    assert.equal(calls.length, 0);
    store.remove(wallet, conflict.id);
    const binding = { ...destination.binding, owner: 'user:43' };
    const another = { ...destination, binding, id: scopeId(wallet, destination.origin, binding, false) };
    pair(store, another, [address]);
    assert.equal(await flush(), 0);
    assert.equal(calls.length, 0);
    store.remove(wallet, another.id);
    assert.equal(await flush({ status: 503, json: '' }), 0);
    assert.equal(calls.length, 1);
    const first = calls[0]!;
    verifyRequest(first);
    const time = JSON.parse(first.body).confirmed_at;
    assert.equal(new Date(time).toISOString(), time);
    assert.equal(first.body, JSON.stringify({ index: 2, address: address.address, tx_hash: signed.txid.slice(2),
        amount_units: '999958000000000000', confirmed_at: time }));
    store.close();
    store = new SyncStore(path);
    store.evm.record(walletId, id, 'observed', { ...confirmed, confirmations: 30 });
    store.remove(wallet, destination.id);
    pair(store, another, [address]);
    assert.equal(await flush(), 0);
    assert.equal(calls.length, 1);
    store.remove(wallet, another.id);
    pair(store, destination, [address]);
    assert.equal(await flush({ status: 200, json: '{"recorded":false}' }), 0);
    assert.equal(await flush(), 1);
    assert.equal(calls[2]!.body, first.body);
    assert.notEqual(calls[2]!.headers['X-Wallet-Nonce'], first.headers['X-Wallet-Nonce']);
    store.close();
    store = new SyncStore(path);
    store.evm.record(walletId, id, 'observed', { ...confirmed, confirmations: 40 });
    assert.equal(await flush(), 0);
    assert.equal(calls.length, 3);
    // The migration carries the event history but no active device credentials or delivery acknowledgements.
    const migration = await store.exportMigration(wallet, secrets);
    store.close();
    store = new SyncStore(':memory:');
    await store.importMigration(wallet, migration, secrets);
    assert.equal(await flush(), 0);
    pair(store, destination, []);
    const paths: string[] = [];
    const sync = new WalletSync(store, secrets, async () => undefined, async req => {
        paths.push(req.path);
        if (req.path === '/wallet/v1/bindings') return { status: 200, json: JSON.stringify({ bindings: [destination.binding] }) };
        if (req.path.startsWith('/wallet/v1/addresses?')) return { status: 200, json: JSON.stringify({
            binding: destination.binding, items: [address], cursor: hash('next'), has_more: false, snapshot: false,
        }) };
        calls.push(req);
        return accepted;
    });
    await sync.report(wallet, true);
    assert.deepEqual(paths, ['/wallet/v1/bindings',
        '/wallet/v1/addresses?binding=' + destination.binding.ref + '&limit=100&cursor=' + page.cursor, '/wallet/v1/sweeps']);
    verifyRequest(calls[3]!);
    assert.equal(calls[3]!.body, first.body);
});

test('session ticks retry in the background once per minute and abort on lock without a new transaction', async t => {
    t.mock.timers.enable({ apis: ['Date'], now: Date.now() });
    const folder = await mkdtemp(join(tmpdir(), 'wallet-report-session-'));
    const path = join(folder, 'wallet.backup');
    const store = new SyncStore(':memory:');
    t.after(async () => { store.close(); await rm(folder, { recursive: true, force: true }); });
    await writeFile(path, backup);
    const request = fixture(2).ethereum();
    const { intent } = request;
    const id = hash('ETH session');
    const signed = await signEvm({ ...request, ...recover() });
    const archive = { id, job: id, intent, signed, created: new Date().toISOString() };
    pair(store, intent.scope, [intent.item]);
    store.evm.save(walletId, archive, await secrets.seal(JSON.stringify(archive)), null, Date.now() + 60000);
    store.evm.record(walletId, id, 'observed', confirmed);
    const calls: SyncRequest[] = [];
    const sync = new WalletSync(store, secrets, async () => undefined, async request => {
        calls.push(request);
        if (calls.length === 1) throw new Error('offline');
        if (calls.length === 2) await new Promise(resolve => request.signal.addEventListener('abort', resolve, { once: true }));
        return accepted;
    });
    const session = new WalletSession({
        open: async () => path, save: async () => undefined, saveConfig: async () => undefined,
    }, sync);
    const open = { kind: 'open', password, passphrase } as const;
    const tick = async () => {
        await session.tick();
        await new Promise<void>(resolve => setImmediate(resolve));
    };
    assert.equal((await session.request(open)).kind, 'opened');
    await tick();
    t.mock.timers.tick(59000);
    await tick();
    assert.equal(calls.length, 1);
    t.mock.timers.tick(1000);
    await tick();
    assert.equal(calls.length, 2);
    assert.equal(session.working, false);
    session.lock();
    assert.ok(calls[1]!.signal.aborted);
    t.mock.timers.tick(60000);
    await tick();
    assert.equal(calls.length, 2);
    assert.equal((await session.request(open)).kind, 'opened');
    await tick();
    assert.equal(calls.length, 3);
    assert.equal(calls[2]!.body, calls[0]!.body);
    assert.deepEqual(store.evm.ids(walletId), [id]);
    session.lock();
});

for (const coin of [0, 1]) {
    test(`${coin ? 'LTC' : 'BTC'} divides the net output across addresses and retries only the missing order`, async t => {
        const store = new SyncStore(':memory:');
        t.after(() => store.close());
        const request = fixture(coin).bitcoin();
        const { spend, items, scope } = request;
        const address = derivePublicAddress(spend.branch, 3);
        const tx = Transaction.fromRaw(RawTx.encode({
            version: 2, lockTime: 0, segwitFlag: false, witnesses: undefined,
            inputs: [{ txid: Buffer.alloc(32, 3), index: 0, finalScriptSig: Uint8Array.of(1), sequence: 0xffffffff }],
            outputs: [{ amount: 200000n, script: OutScript.encode(Address(TEST_NETWORK).decode(address)) }],
        }));
        spend.inputs.push({ index: 3, address, units: '200000', txid: tx.id, vout: 0, raw: tx.hex });
        spend.maxFee = '2000';
        items.push({ ...items[0]!, index: 3, address, ref: hash('third'), request_ref: hash('third request'),
            evidence: [{ tx_hash: tx.id, position: 'vout:0', units: '200000' }] });
        const id = hash('batch');
        const signed = await signRequest({ ...request, ...recover(), quote: quoteSpend(spend) });
        const archive = { id, scope, items, spend, signed, created: new Date().toISOString() };
        pair(store, scope, items);
        store.journal.reserve(walletId, scope, id, spend, Date.now() + 60_000);
        store.journal.save(walletId, scope, id, spend, signed.txid, await secrets.seal(JSON.stringify(archive)));
        const mined = { state: 'confirmed', height: 123, confirmations: 20, blockHash: hash('block') } as const;
        store.journal.record(walletId, id, 'observed', mined);
        const firstConfirmation = store.journal.read(walletId, id).updated;
        const calls: SyncRequest[] = [];
        const flush = () => reportSweeps(store, wallet, secrets, async request => {
            calls.push(request);
            return calls.length === 2 ? { status: 404, json: '' } : accepted;
        }, signal);
        assert.equal(await flush(), 1);
        store.journal.record(walletId, id, 'observed', { ...mined, confirmations: 30 });
        assert.equal(await flush(), 1);
        store.journal.record(walletId, id, 'observed', { ...mined, confirmations: 40 });
        assert.equal(await flush(), 0);
        const rows = calls.map(request => JSON.parse(request.body));
        assert.deepEqual(rows.map(row => row.index), [2, 3, 3]);
        assert.deepEqual(rows[1], rows[2]);
        assert.ok(rows.every(row => row.confirmed_at === firstConfirmation));
        assert.ok(rows.every(row => row.tx_hash === signed.txid));
        assert.equal(rows[0].amount_units, coin ? '99660' : '99822');
        assert.equal(BigInt(rows[0].amount_units) + BigInt(rows[1].amount_units), BigInt(signed.output));
    });
}

test('a channel only receives reports for its original merchant, order and sealed custodian key', async t => {
    const store = new SyncStore(':memory:');
    t.after(() => store.close());
    const setup = fixture(2, true);
    const { backup, password, passphrase } = setup.grant;
    const wallet = await verifiedBackup(backup, password, passphrase);
    const walletId = wallet.summary.id;
    const request = setup.ethereum();
    const { intent } = request;
    const { scope, item } = intent;
    const id = hash('channel');
    const signed = await signEvm({ ...request, backup: Buffer.from(backup), password, passphrase });
    const archive = { id, job: id, intent, signed, created: new Date().toISOString() };
    store.evm.save(walletId, archive, await secrets.seal(JSON.stringify(archive)), null, Date.now() + 60000);
    store.evm.record(walletId, id, 'observed', confirmed);
    const identity = Buffer.from(JSON.stringify({ id: walletId, owner: custodian(scope), key }));
    const calls: SyncRequest[] = [];
    const renew = async (address: Item, signingKey = key) => {
        store.remove(wallet, scope.id);
        const sealed = Buffer.from(JSON.stringify({ id: scope.id, token, key: signingKey, expires: scope.timestamp }));
        store.register(wallet, scope, sealed, [], identity);
        store.commit(scope.id, [address], page);
        return reportSweeps(store, wallet, secrets, async request => { calls.push(request); return accepted; }, signal);
    };
    assert.equal(await renew({ ...item, merchant_id: '8' }), 0);
    assert.equal(await renew({ ...item, request_ref: hash('different order') }), 0);
    assert.equal(await renew(item, deviceKey()), 0);
    assert.equal(calls.length, 0);
    assert.equal(await renew({ ...item, assignment_id: '32', ref: hash('renewed assignment') }), 1);
    assert.equal(calls.length, 1);
    verifyRequest(calls[0]!);
});

for (const coin of [3, 4]) {
    test(`${coin === 3 ? 'ERC20' : 'TRC20'} only reports the successful token transfer`, async t => {
        const store = new SyncStore(':memory:');
        t.after(() => store.close());
        const setup = fixture(coin);
        const id = hash('token');
        const created = new Date().toISOString();
        const calls: SyncRequest[] = [];
        const flush = () => reportSweeps(store, wallet, secrets, async request => { calls.push(request); return accepted; }, signal);
        let txid: string;
        if (coin === 3) {
            const { intent } = setup.ethereum();
            pair(store, intent.scope, [intent.item]);
            const fund = setup.ethereum(true);
            const funding = { id, job: id, intent: fund.intent, signed: await signEvm({ ...fund, ...recover() }), created };
            store.evm.save(walletId, funding, await secrets.seal(JSON.stringify(funding)), null, Date.now() + 60000);
            store.evm.record(walletId, id, 'observed', confirmed);
            assert.equal(await flush(), 0);
            intent.spent = confirmed.fee;
            intent.funded = fund.intent.units;
            const signed = await signEvm({ ...setup.ethereum(), intent, ...recover() });
            txid = signed.txid.slice(2);
            const transfer = { id: hash('erc20'), job: id, intent, signed, created };
            store.evm.save(walletId, transfer, await secrets.seal(JSON.stringify(transfer)), id, Date.now() + 60000);
            store.evm.record(walletId, transfer.id, 'observed', confirmed);
        } else {
            const request = setup.shasta();
            const { intent } = request;
            pair(store, intent.scope, [intent.item]);
            const signed = await signTron({ ...request, ...recover() });
            txid = signed.txid;
            const transfer = { id, job: id, intent, signed, parent: null };
            store.tron.save(walletId, transfer, await secrets.seal(JSON.stringify(transfer)), Date.now() + 10000);
            store.tron.record(walletId, id, 'observed', { ...confirmed, blockHash: '000000000000007b' + 'b'.repeat(48),
                energyUsed: 50000, netUsed: 100 });
        }
        assert.equal(await flush(), 1);
        assert.equal(calls.length, 1);
        verifyRequest(calls[0]!);
        assert.equal(JSON.parse(calls[0]!.body).tx_hash, txid);
        assert.equal(JSON.parse(calls[0]!.body).amount_units, '100000000');
        assert.equal(await flush(), 0);
    });
}

test('the signing transport refuses arbitrary report fields, empty reads and alternate routes', async () => {
    const report = { index: 2, address: 'T'.repeat(34), tx_hash: hash('signed'), amount_units: '1',
        confirmed_at: new Date().toISOString(), forbidden: true };
    let calls = 0;
    const args = [async () => { calls++; return accepted; }, signal, 'https://pay.example.test', key] as const;
    await assert.rejects(signedRequest(...args, '/wallet/v1/sweeps', { token, report }));
    await assert.rejects(signedRequest(...args, '/wallet/v1/sweeps', { token }));
    await assert.rejects(signedRequest(...args, '/wallet/v1/bindings', { token, report }));
    assert.equal(calls, 0);
});
