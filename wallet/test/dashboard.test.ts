import assert from 'node:assert/strict';
import { test, type TestContext } from 'node:test';
import type { Scope } from '../src/contracts.js';
import { signEvm } from '../src/core/evm-sign.js';
import { derivePublicAddress } from '../src/core/hd.js';
import { localSource } from '../src/core/local-source.js';
import { signRequest } from '../src/core/sign-request.js';
import { WalletSync, type SecretStorage } from '../src/core/sync.js';
import { deviceKey, hash, type Item } from '../src/core/sync-protocol.js';
import { scopeId, SyncStore } from '../src/core/sync-store.js';
import { signTron } from '../src/core/tron-sign.js';
import { verifiedBackup } from '../src/core/wallet.js';
import { fixture } from './auto-grant-fixture.js';

const { backup, password, passphrase } = fixture(2).grant;
const wallet = await verifiedBackup(backup, password, passphrase);
const walletId = wallet.summary.id;
const credentials = () => ({ backup: Buffer.from(backup), password, passphrase });
const secrets: SecretStorage = {
    async available() { return true; },
    async seal(value) { return Buffer.from(value); },
    async unseal(value) { return value.toString(); },
};
const noFile = async () => undefined;
const page = { cursor: hash('complete'), more: false, reset: true };
const confirmed = { state: 'confirmed', height: 123, blockHash: '0x' + 'b'.repeat(64), fee: '42000', confirmations: 20 } as const;
const eth = wallet.branches[2]!;

function setup(t: TestContext) {
    const store = new SyncStore(':memory:');
    const sync = new WalletSync(store, secrets, noFile);
    t.after(() => store.close());
    return { store, sync };
}

function pair(store: SyncStore, scope: Scope, items: Item[]) {
    const sealed = Buffer.from(JSON.stringify({ id: scope.id, expires: scope.timestamp, token: hash('device'), key: deviceKey() }));
    store.register(wallet, scope, sealed, []);
    store.commit(scope.id, items, page);
}

async function snapshot(sync: WalletSync, branch = eth, refresh = false) {
    const result = await sync.execute(wallet, { kind: 'dashboard', fingerprint: branch.fingerprint, refresh });
    assert.equal(result.kind, 'dashboard');
    return result.data;
}

function receipt(index: number, status: string, units = '10') {
    const item: Item = {
        ref: hash('local' + index), request_ref: hash('request' + index), index,
        address: derivePublicAddress(eth, index), credited: false, review: false, status, version: 1,
        evidence: status === 'confirmed' ? [{ tx_hash: hash('event' + index), position: 'native:0', units }] : [],
    };
    return { item, minimum: 10, proofs: [] };
}

test('the dashboard combines complete pages and deduplicates shared events, excluding unconfirmed and unsafe funds', async t => {
    const { store, sync } = setup(t);
    const noData = await snapshot(sync);
    assert.equal(noData.pendingUnits, null);
    assert.equal(noData.complete, false);
    const scope = localSource(wallet, { kind: 'scanLocal', fingerprint: eth.fingerprint, first: 2, last: 24,
        contractAddress: '', nodeUrl: '' });
    const rows = Array.from({ length: 23 }, (_, i) => receipt(i + 2, 'empty'));
    rows[0] = receipt(2, 'confirmed', '9007199254740993');
    rows[1] = receipt(3, 'pending');
    rows[2] = receipt(4, 'unsupported');
    rows[22] = receipt(24, 'confirmed');
    store.commitLocal(wallet, scope, rows);
    const { scope: paired, item } = fixture(2).ethereum().intent;
    const event = rows[0]!.item.evidence[0]!;
    pair(store, paired, [{ ...item, evidence: [{ ...event, tx_hash: '0x' + event.tx_hash.toUpperCase() }] }]);

    const data = await snapshot(sync);
    assert.equal(data.total, 23);
    assert.equal(data.checked, 23);
    assert.equal(data.complete, true);
    assert.equal(data.pendingUnits, '9007199254741003');
    assert.equal(data.pendingCount, 2);
    assert.equal(data.unconfirmedCount, 1);
    assert.equal(data.reviewCount, 1);
    assert.deepEqual(data.rows.map(r => r.index), [2, 3, 4, 24]);
    assert.equal(data.rows[0]?.reference, item.request_ref);
    assert.equal(data.rows[0]?.merchant, '7');
    assert.equal((await snapshot(sync, wallet.branches[3]!)).pendingUnits, null);
    store.commit(paired.id, [{ ...item, version: 2, evidence: [{ ...event, units: '1' }] }]);
    const conflict = await snapshot(sync);
    assert.equal(conflict.pendingUnits, '10');
    assert.equal(conflict.reviewCount, 2);
    await assert.rejects(sync.execute(wallet, { kind: 'dashboard', fingerprint: 'not-my-wallet', refresh: true }));
    await assert.rejects(sync.forAutomation().execute(wallet, { kind: 'dashboard', fingerprint: eth.fingerprint, refresh: true }));
});

test('a different paired merchant claiming the same child address cannot inherit its funds or order reference', async t => {
    const { store, sync } = setup(t);
    const { scope, item } = fixture(2).ethereum().intent;
    const binding = { ...scope.binding, merchant_id: '8', method_id: '44' };
    const other = { ...scope, binding, id: scopeId(wallet, scope.origin, binding, false) };
    pair(store, scope, [item]);
    pair(store, other, [{ ...item, request_ref: hash('other order') }]);

    const data = await snapshot(sync);
    assert.equal(data.pendingCount, 0);
    assert.equal(data.reviewCount, 1);
    assert.equal(data.rows[0]!.reference, '');
    assert.equal(data.rows[0]!.merchant, null);
});

test('all pages contribute even when the first fifty entries only need review', async t => {
    const { store, sync } = setup(t);
    const { scope, item } = fixture(2).ethereum().intent;
    const review = Array.from({ length: 50 }, (_, i) => ({ ...receipt(i + 2, 'review').item, review: true }));
    pair(store, scope, [...review, { ...item, index: 52, address: derivePublicAddress(eth, 52) }]);

    const data = await snapshot(sync);
    assert.equal(data.pendingCount, 1);
    assert.equal(data.reviewCount, 50);
    assert.equal(data.pendingUnits, '1000000000000000000');
    assert.equal(data.rows.at(-1)!.index, 52);
});

test('refresh reuses the saved network, preserves the last complete scan on failure and never falls back from an unreadable URL', async t => {
    const { store } = setup(t);
    const urls: string[] = [];
    const endpoint = 'https://node.example.test/rpc';
    const other = new WalletSync(store, secrets, noFile, undefined, undefined, false, undefined,
        async (_wallet, _scope, url) => {
            urls.push(url);
            if (urls.length > 1) throw new Error('node unavailable');
            return [receipt(2, 'confirmed', '456')];
        });
    const local = localSource(wallet, { kind: 'scanLocal', fingerprint: eth.fingerprint,
        first: 2, last: 2, contractAddress: '', nodeUrl: '' });
    store.commitLocal(wallet, local, [receipt(2, 'empty')]);
    assert.equal((await snapshot(other)).pendingUnits, '0');
    const unconfigured = await snapshot(other, eth, true);
    assert.equal(unconfigured.pendingUnits, null);
    assert.match(unconfigured.warning, /未发送本机地址/);
    assert.deepEqual(urls, []);
    await other.execute(wallet, { kind: 'saveNetwork', network: eth.network, nodeUrl: endpoint });
    assert.equal((await snapshot(other)).warning, unconfigured.warning);
    assert.deepEqual(urls, []);
    const fresh = await snapshot(other, eth, true);
    assert.equal(fresh.pendingUnits, '456');
    assert.equal(fresh.complete, true);
    assert.equal(fresh.warning, '');
    assert.ok(fresh.updated > 0);
    const old = await snapshot(other, eth, true);
    assert.equal(old.updated, fresh.updated);
    assert.equal(old.pendingUnits, '456');
    assert.equal(old.complete, false);
    assert.match(old.warning, /刷新失败/);
    assert.equal((await snapshot(other)).warning, old.warning);
    store.saveNetwork(walletId, eth.network, Buffer.from('damaged'));
    assert.equal((await snapshot(other, eth, true)).complete, false);
    assert.deepEqual(urls, [endpoint, endpoint]);
});

test('testnet token contracts never share balances or suppress each other’s details', async t => {
    const { store, sync } = setup(t);
    const { scope, item } = fixture(3).ethereum().intent;
    const branch = wallet.branches[3]!;
    const binding = { ...scope.binding, contract_address: derivePublicAddress(eth, 18), method_id: '22' };
    const other = { ...scope, binding, id: scopeId(wallet, scope.origin, binding, false) };
    pair(store, scope, [item]);
    pair(store, other, [item]);

    const data = await snapshot(sync, branch);
    assert.equal(data.pendingUnits, null);
    assert.equal(data.inFlightUnits, null);
    assert.equal(data.historyComplete, false);
    assert.equal(data.rows.length, 2);
    assert.deepEqual(new Set(data.rows.map(row => row.contract)), new Set([scope.binding.contract_address, binding.contract_address]));
    assert.match(data.warning, /不同代币合约/);
});

test('paired refresh uses authenticated pages, hides incomplete snapshots and discards revoked assignments', async t => {
    const { store } = setup(t);
    const { scope, item } = fixture(2).ethereum().intent;
    const { binding } = scope;
    pair(store, scope, []);
    store.commit(scope.id, [item], { ...page, more: true });
    let denied = false;
    let calls = 0;
    const sync = new WalletSync(store, secrets, noFile, async ({ method, path }) => {
        assert.equal(method, 'GET');
        if (denied) return { status: 403, json: '{}' };
        if (path === '/wallet/v1/bindings') return { status: 200, json: JSON.stringify({ bindings: [binding] }) };
        calls++;
        return { status: 200, json: JSON.stringify({ binding, items: [], has_more: calls === 1,
            cursor: hash('page' + calls), snapshot: false }) };
    });
    const partial = await snapshot(sync);
    assert.equal(partial.pendingUnits, null);
    assert.equal(partial.checked, 0);
    assert.equal(partial.total, 1);
    assert.equal((await snapshot(sync, eth, true)).pendingUnits, '1000000000000000000');
    assert.equal(calls, 2);
    denied = true;
    const revoked = await snapshot(sync, eth, true);
    assert.equal(revoked.total, 0);
    assert.equal(revoked.pendingUnits, null);
    assert.equal(revoked.rows.length, 0);
});

test('in-flight ETH is never counted twice, late deposits remain eligible and later checks preserve first confirmation time', async t => {
    const { store, sync } = setup(t);
    const request = fixture(2).ethereum();
    const { intent } = request;
    const { scope, item } = intent;
    const id = hash('transfer');
    const signed = await signEvm({ ...request, ...credentials() });
    const archive = { id, job: id, intent, signed, created: new Date().toISOString(), autoPolicy: hash('automatic') };
    const now = Date.now();
    t.mock.timers.enable({ apis: ['Date'], now });
    pair(store, { ...scope, timestamp: new Date(now + 45 * 86400000).toISOString() }, [item]);
    store.evm.save(walletId, archive, await secrets.seal(JSON.stringify(archive)), null, now + 10000);

    const sending = await snapshot(sync);
    assert.equal(sending.pendingUnits, '0');
    assert.equal(sending.inFlightUnits, '1000000000000000000');
    assert.equal(sending.inFlightCount, 1);
    assert.equal(sending.last, null);
    store.remove(wallet, scope.id);
    const unpaired = await snapshot(sync);
    assert.equal(unpaired.inFlightCount, 1);
    assert.deepEqual(unpaired.rows, []);
    pair(store, { ...scope, timestamp: new Date(now + 45 * 86400000).toISOString() }, [item]);
    store.evm.record(walletId, id, 'observed', confirmed);
    const paid = await snapshot(sync);
    assert.deepEqual(paid.recent, [{ at: now, indices: [2], units: '999958000000000000' }]);
    assert.deepEqual(paid.last, { at: now, indices: [2], txid: signed.txid, units: '999958000000000000',
        automatic: true, target: intent.target, fee: '42000' });
    const report = { success: 1, failed: 0, fee: '42000', units: '999958000000000000' };
    assert.deepEqual(paid.reports.today, report);
    assert.equal(paid.inFlightCount, 0);
    assert.equal(paid.rows.length, 0);
    t.mock.timers.tick(25 * 3600000);
    store.evm.record(walletId, id, 'observed', { ...confirmed, confirmations: 42 });
    store.commit(scope.id, [{ ...item, version: 2, evidence: [...item.evidence, ...receipt(7, 'confirmed', '890').item.evidence] }]);
    const later = await snapshot(sync);
    assert.equal(later.pendingUnits, '890');
    assert.deepEqual(later.last, paid.last);
    assert.equal(later.reports.today.success, 0);
    assert.equal(later.reports.day.success, 0);
    assert.deepEqual(later.reports.week, report);
    t.mock.timers.tick(7 * 86400000);
    assert.equal((await snapshot(sync)).reports.week.success, 0);
    assert.deepEqual((await snapshot(sync)).reports.month, report);
    t.mock.timers.tick(30 * 86400000);
    assert.equal((await snapshot(sync)).reports.month.success, 0);
    assert.deepEqual((await snapshot(sync)).reports.all, report);
    store.evm.record(walletId, id, 'observed', { state: 'conflict' });
    const conflict = await snapshot(sync);
    assert.deepEqual(conflict.recent, []);
    assert.equal(conflict.last, null);
    assert.equal(conflict.reports.all.success, 0);
    assert.equal(conflict.reviewCount, 1);
});

for (const coin of [0, 1]) {
    test((coin ? 'LTC' : 'BTC') + ' reports inputs before signing and only the net confirmed output afterwards', async t => {
        const { store, sync } = setup(t);
        const request = fixture(coin).bitcoin();
        const { scope, items, spend } = request;
        const id = hash('batch');
        const signed = await signRequest({ ...request, ...credentials() });
        const archive = { id, scope, items, spend, signed, created: new Date().toISOString() };
        pair(store, scope, items);
        const initial = await snapshot(sync, spend.branch);
        assert.equal(initial.rows[0]?.inputCount, 1);
        assert.equal(initial.pendingUnits, '100000');
        store.journal.reserve(walletId, scope, id, spend, Date.now() + 60000);
        store.journal.save(walletId, scope, id, spend, signed.txid, await secrets.seal(JSON.stringify(archive)));
        store.journal.record(walletId, id, 'observed', { state: 'confirmed', height: 123, confirmations: 20, blockHash: hash('block') });
        const data = await snapshot(sync, spend.branch);
        assert.equal(data.last?.units, signed.output);
        assert.equal(data.last?.automatic, false);
        assert.equal(data.reports.all.fee, signed.fee);
        assert.equal(data.pendingUnits, '0');
        assert.equal(data.reports.all.success, 1);
    });
}

test('ERC20 funding and failed token transfers cost ETH but do not inflate receipts or successful transfers', async t => {
    const { store, sync } = setup(t);
    const f = fixture(3);
    const id = hash('fund');
    const created = new Date().toISOString();
    const fund = f.ethereum(true);
    const { intent } = f.ethereum();
    pair(store, intent.scope, [intent.item]);
    const funding = { id, job: id, intent: fund.intent, signed: await signEvm({ ...fund, ...credentials() }), created };
    store.evm.save(walletId, funding, await secrets.seal(JSON.stringify(funding)), null, Date.now() + 60000);
    const preparing = await snapshot(sync, wallet.branches[3]!);
    assert.equal(preparing.pendingCount, 0);
    assert.equal(preparing.inFlightCount, 0);
    assert.match(preparing.rows[0]!.reason, /等待补费确认/);
    store.evm.record(walletId, id, 'observed', confirmed);
    intent.spent = confirmed.fee;
    intent.funded = fund.intent.units;
    const signed = await signEvm({ ...f.ethereum(), intent, ...credentials() });
    const transfer = { id: hash('token'), job: id, intent, signed, created };
    store.evm.save(walletId, transfer, await secrets.seal(JSON.stringify(transfer)), id, Date.now() + 60000);
    store.evm.record(walletId, transfer.id, 'observed', { ...confirmed, state: 'failed' });

    const data = await snapshot(sync, wallet.branches[3]!);
    assert.equal(data.last, null);
    assert.deepEqual(data.reports.all, { success: 0, failed: 1, units: '0', fee: '84000' });
    assert.equal(data.reviewCount, 1);
    assert.equal((await snapshot(sync)).reports.all.fee, '0');
});

test('TRC20 historical transfers remain available after removing a source, without disclosing sealed transactions', async t => {
    const { store, sync } = setup(t);
    const request = fixture(4).shasta();
    const { intent } = request;
    const id = hash('tron');
    const signed = await signTron({ ...request, ...credentials() });
    const archive = { id, job: id, intent, signed, parent: null };
    pair(store, intent.scope, [intent.item]);
    store.tron.save(walletId, archive, await secrets.seal(JSON.stringify(archive)), Date.now() + 10000);
    store.tron.record(walletId, id, 'observed', { ...confirmed, blockHash: '000000000000007b' + 'b'.repeat(48),
        energyUsed: 50000, netUsed: 100 });
    store.remove(wallet, intent.scope.id);

    const data = await snapshot(sync, wallet.branches[4]!);
    assert.equal(data.pendingUnits, null);
    assert.equal(data.last?.txid, signed.txid);
    assert.deepEqual(data.reports.all, { success: 1, failed: 0, units: '100000000', fee: '42000' });
    assert.equal(JSON.stringify(data).includes(intent.item.address), false);
    sync.lock();
    const inaccessible = new WalletSync(store, { ...secrets, unseal: async () => { throw new Error('keyring locked'); } }, noFile);
    const missing = await snapshot(inaccessible, wallet.branches[4]!);
    assert.equal(missing.historyComplete, false);
    assert.equal(missing.last, null);
});
