import assert from 'node:assert/strict';
import { mkdtemp, rm, stat } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { DatabaseSync } from 'node:sqlite';
import { test } from 'node:test';
import { isMainThread, parentPort, Worker, workerData } from 'node:worker_threads';
import { derivePublicAddress, type Branch } from '../src/core/hd.js';
import { custodian } from '../src/core/sweep-journal.js';
import { deviceKey, hash, type Binding, type Item, type Transport } from '../src/core/sync-protocol.js';
import { scopeId, SyncStore } from '../src/core/sync-store.js';
import { WalletSync, type SecretStorage } from '../src/core/sync.js';
import { newDraft } from '../src/core/wallet.js';

// Run separately with node --test dist/test/capacity.acceptance.js. The workers get only a test public branch.
const history = 366 * 1000;
const peak = 2000;
const pageSize = 100;
const workers = 4;

function receipt(index: number, address: string): Item {
    const credited = index % 10 === 0;
    return {
        ref: hash('receipt-' + index), request_ref: hash('request-' + index), version: index, index, address,
        credited, status: credited ? 'credited' : 'ready', review: false,
        evidence: credited ? [{ tx_hash: '0x' + hash('transaction-' + index), position: 'native:0', units: '50000000000000000' }] : [],
    };
}

if (!isMainThread) {
    const { branch, start }: { branch: Branch; start: number } = workerData;
    const addresses = Array.from({ length: history / workers }, (_, i) => derivePublicAddress(branch, start + i));
    parentPort!.postMessage(addresses);
} else test('one year of addresses and a peak day retain exact cursors, balances and unreserved receipts', async t => {
    const dir = await mkdtemp(join(tmpdir(), 'sscpay-capacity-'));
    const path = join(dir, 'capacity.sqlite');
    let store = new SyncStore(path);
    t.after(async () => { store.close(); await rm(dir, { recursive: true, force: true }); });
    const { summary, branches } = newDraft({ name: 'Capacity', environment: 'testnet', passphrase: '' });
    const wallet = { summary, branches };
    const branch = branches[2]!;
    const origin = 'https://capacity.example.test';
    const binding: Binding = {
        ref: hash('binding'), owner: 'user:42', merchant_id: '33', method_id: '9', version: 1, environment: 'testnet',
        network: branch.network, asset: branch.asset, source_fingerprint: branch.fingerprint, path: branch.path,
        script: branch.script, contract_address: null,
    };
    const id = scopeId(wallet, origin, binding, false);
    const scope = { id, origin, binding, timestamp: '2100-01-01T00:00:00.000Z', offline: false };
    const device = JSON.stringify({ id, key: deviceKey(), token: hash('device'), expires: scope.timestamp });
    const secrets: SecretStorage = {
        async available() { return true; },
        async seal() { throw new Error(); },
        async unseal() { return device; },
    };
    store.register(wallet, scope, Buffer.from('test-vault-id'), []);

    const start = performance.now();
    const addresses = (await Promise.all(Array.from({ length: workers }, (_, i) =>
        new Promise<string[]>((resolve, reject) => {
            const worker = new Worker(new URL(import.meta.url), { workerData: { branch, start: 2 + i * history / workers } });
            worker.once('error', reject);
            worker.once('message', resolve);
            worker.once('exit', code => { if (code) reject(new Error('Worker exited with ' + code)); });
        })))).flat();
    assert.equal(new Set(addresses).size, history);
    const derived = performance.now();
    for (let offset = 0; offset < history; offset += pageSize) {
        const items = addresses.slice(offset, offset + pageSize).map((address, i) => receipt(2 + offset + i, address));
        const end = offset + items.length;
        store.commit(id, items, { reset: !offset, more: end < history, cursor: hash('cursor-' + end) });
    }
    const imported = performance.now();
    const db = new DatabaseSync(path);
    try {
        // Simulate existing receipt locks at scale. No signed transactions or fees are created in this test.
        const result = db.prepare(`INSERT INTO evm_jobs(id,wallet,owner,scope,receipt,source,target,payer)
            SELECT ref,?,?,scope,ref,ref,?,? FROM addresses WHERE scope=? AND json_extract(item,'$.credited')=1`)
            .run(summary.id, custodian(scope), hash('target'), hash('payer'), id);
        assert.equal(result.changes, history / 10);
    } finally { db.close(); }
    const beforeRead = performance.now();
    assert.equal(store.isOrderAddress(addresses.at(-1)!), true);
    assert.equal(store.isOrderAddress(branch.addresses[0]!), false);
    const lastPage = store.page(wallet, scope, history / 20 - 1);
    assert.equal(lastPage.total, history);
    assert.equal(lastPage.rows.at(-1)?.item.address, addresses.at(-1));
    assert.ok(lastPage.rows.some(row => row.reserved));
    const selection = store.candidates(wallet, scope);
    assert.deepEqual(selection.map(item => item.index), [10, 20, 30, 40, 2]);
    store.observe(scope, selection, selection.map(item => ({
        address: item.address, units: '10000000000000000', height: 50, observedAt: new Date().toISOString(), blockHash: hash('block'),
    })));
    assert.equal(store.page(wallet, scope, 0).subtotal, '50000000000000000');
    const beforeDiscovery = performance.now();
    assert.deepEqual([...store.automaticReceipts(wallet, scope)], []);
    const afterDiscovery = performance.now();

    let offset = history;
    let outage: 'limit' | 'timeout' | null = null;
    const transport: Transport = async request => {
        if (request.path.endsWith('/bindings')) return { status: 200, json: JSON.stringify({ bindings: [binding] }) };
        assert.equal(new URL(request.path, origin).searchParams.get('cursor'), hash('cursor-' + offset));
        if (outage === 'limit') return { status: 429, json: '' };
        if (outage === 'timeout') throw new DOMException('Timed out', 'TimeoutError');
        const items = Array.from({ length: pageSize }, (_, i) => {
            const index = 2 + offset + i;
            return receipt(index, derivePublicAddress(branch, index));
        });
        offset += pageSize;
        return { status: 200, json: JSON.stringify({ binding, items, cursor: hash('cursor-' + offset),
            has_more: offset < history + peak, snapshot: false }) };
    };
    let sync = new WalletSync(store, secrets, async () => undefined, transport);
    const refresh = () => sync.execute(wallet, { kind: 'syncPage', page: 0, id, refresh: true });
    for (let i = 0; i < peak / pageSize; i++) {
        if (i === 5) {
            store.close();
            store = new SyncStore(path);
            sync = new WalletSync(store, secrets, async () => undefined, transport);
            for (outage of ['limit', 'timeout'] as const) {
                await assert.rejects(refresh(), outage === 'limit' ? /过于频繁/ : /无法完成/);
                assert.equal(store.load(wallet, id).cursor, hash('cursor-366500'));
                assert.throws(() => [...store.automaticReceipts(wallet, scope)], /同步/);
            }
            outage = null;
        }
        const result = await refresh();
        assert.ok(result.kind === 'addresses');
        assert.equal(result.data.total, history + pageSize * (i + 1));
        assert.equal(result.data.next, i < peak / pageSize - 1);
    }
    const pending = [...store.automaticReceipts(wallet, scope)];
    assert.equal(pending.length, peak / 10);
    assert.equal(pending[0]!.index, 366010);
    assert.equal(pending.at(-1)!.index, 368000);
    assert.equal(store.load(wallet, id).cursor, hash('cursor-368000'));
    t.diagnostic(JSON.stringify({
        history, peak, workers, deriveMs: Math.round(derived - start), insertMs: Math.round(imported - derived),
        readMs: Math.round(beforeDiscovery - beforeRead), discoveryMs: Math.round(afterDiscovery - beforeDiscovery),
        catchupMs: Math.round(performance.now() - afterDiscovery), databaseBytes: (await stat(path)).size,
    }));
});

if (isMainThread) test('indexed UTXO history matches the exact transaction output across many signed receipts', async t => {
    const dir = await mkdtemp(join(tmpdir(), 'sscpay-utxo-capacity-'));
    const path = join(dir, 'utxo.sqlite');
    const store = new SyncStore(path);
    t.after(async () => { store.close(); await rm(dir, { recursive: true, force: true }); });
    const { summary, branches } = newDraft({ name: 'UTXO history', environment: 'testnet', passphrase: '' });
    const wallet = { summary, branches };
    const branch = branches[0]!;
    const origin = 'https://capacity.example.test';
    const binding: Binding = {
        ref: hash('channel'), owner: 'merchant:33', merchant_id: '33', method_id: '9', version: 1, environment: 'testnet',
        network: branch.network, asset: branch.asset, source_fingerprint: branch.fingerprint, path: branch.path,
        script: branch.script, contract_address: null,
    };
    const id = scopeId(wallet, origin, binding, false);
    const scope = { id, origin, binding, timestamp: '2100-01-01T00:00:00.000Z', offline: false };
    store.register(wallet, scope, Buffer.from('test-vault-id'), []);
    const count = 4000;
    for (let offset = 0; offset < count; offset += pageSize) {
        const items = Array.from({ length: pageSize }, (_, i) => {
            const index = offset + i + 2;
            const tx = hash('pair-' + Math.floor(index / 2));
            return { ...receipt(index, derivePublicAddress(branch, index)), status: 'credited', credited: true,
                evidence: [{ tx_hash: tx, position: 'vout:' + index % 2, units: '100000' }] };
        });
        store.commit(id, items, { reset: !offset, more: offset + pageSize < count, cursor: hash('page-' + offset) });
    }
    const db = new DatabaseSync(path);
    try {
        db.prepare(`INSERT INTO sweep_jobs(id,wallet,scope,owner,network,destination,txid,sealed,state,updated)
            SELECT ref,?,scope,?,?,?,ref,?,?,? FROM addresses WHERE scope=? AND idx<=?`)
            .run(summary.id, custodian(scope), branch.network, hash('target'), Buffer.from('mock vault pointer'),
                '{"state":"unknown"}', new Date().toISOString(), id, count);
        db.prepare(`INSERT INTO sweep_inputs(network,txid,vout,job)
            SELECT ?,json_extract(item,'$.evidence[0].tx_hash'),idx%2,ref FROM addresses WHERE scope=? AND idx<=?`)
            .run(branch.network, id, count);
    } finally { db.close(); }
    const before = performance.now();
    const pending = [...store.automaticReceipts(wallet, scope)];
    assert.deepEqual(pending.map(item => item.index), [count + 1]);
    assert.equal(pending[0]!.evidence[0]!.position, 'vout:1');
    t.diagnostic(JSON.stringify({ utxoRows: count, pending: pending.length, discoveryMs: Math.round(performance.now() - before) }));
});
