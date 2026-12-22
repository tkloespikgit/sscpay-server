import { activateMainnet, clearMainnet, mainnetDepth } from '../src/core/mainnet.js';
import { custodian } from '../src/core/sweep-journal.js';
import { test, type TestContext } from 'node:test';
import assert from 'node:assert/strict';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { Address, NETWORK, TEST_NETWORK, OutScript, RawTx, Transaction } from '@scure/btc-signer';
import { encryptBackup } from '../src/core/backup.js';
import { derivePublicAddress } from '../src/core/hd.js';
import { ManualSweeps } from '../src/core/manual-sweeps.js';
import { signRequest } from '../src/core/sign-request.js';
import { scopeId, SyncStore } from '../src/core/sync-store.js';
import { deviceKey, hash, type Binding, type Item, type Transport } from '../src/core/sync-protocol.js';
import { type SecretStorage, WalletSync } from '../src/core/sync.js';
import type { ChainState, Signed, UtxoInput, UtxoNode } from '../src/core/utxo.js';
import { newDraft } from '../src/core/wallet.js';
import type { Scope, SweepAction } from '../src/contracts.js';

const password = 'local test material';
const setup = { name: 'Test', environment: 'testnet', passphrase: 'signed test' } as const;
const testWallet = newDraft(setup);
const testBackup = await encryptBackup(testWallet.payload, password);
const testTreasury = newDraft(setup);
const nodeUrl = 'https://node.example.test/api';
const origin = 'https://platform.example.test';

async function fixture(t: TestContext, coin = 0, owner = 'user:10', mainnet = false) {
    const options = { ...setup, environment: 'mainnet' } as const;
    const wallet = mainnet ? newDraft(options) : testWallet;
    const backup = mainnet ? await encryptBackup(wallet.payload, password) : testBackup;
    const treasury = mainnet ? newDraft(options) : testTreasury;
    const params = mainnet ? (coin ? { ...NETWORK, pubKeyHash: 0x30 } : NETWORK) : TEST_NETWORK;
    const branch = wallet.branches[coin]!;
    const target = treasury.branches[coin]!.addresses[0]!;
    const folder = await mkdtemp(join(tmpdir(), 'wallet-journal-'));
    const db = join(folder, 'records.sqlite');
    let store = new SyncStore(db);
    t.after(async () => { store.close(); await rm(folder, { recursive: true, force: true }); });
    const vault = new Map<string,string>();
    const secrets: SecretStorage = {
        async available() { return true; },
        async seal(data) {
            const key = 'sealed-' + vault.size;
            vault.set(key, data);
            return Buffer.from(key);
        },
        async unseal(data) { return vault.get(data.toString())!; },
    };
    const inputs = new Map<string,UtxoInput>();
    const items = new Map<string,Item>();
    const scopes = new Map<string,Scope>();
    const add = async (index: number, owner: string, merchant: string, offline = false) => {
        const binding: Binding = {
            ref: hash(merchant + owner), owner, version: 1, merchant_id: merchant, method_id: '32',
            network: branch.network, environment: wallet.summary.environment, asset: branch.asset,
            source_fingerprint: branch.fingerprint, path: branch.path, script: branch.script, contract_address: null,
        };
        const id = scopeId(wallet, origin, binding, offline);
        const scope: Scope = { id, origin, offline, binding, timestamp: mainnet ? null : new Date(Date.now() + 3600000).toISOString() };
        const address = derivePublicAddress(branch, index);
        const tx = Transaction.fromRaw(RawTx.encode({
            version: 2, lockTime: 0, segwitFlag: false, witnesses: undefined,
            inputs: [{ txid: Buffer.alloc(32,index), index: 0, finalScriptSig: Uint8Array.of(1), sequence: 0xffffffff }],
            outputs: [{ amount: 100000n, script: OutScript.encode(Address(params).decode(address)) }],
        }));
        const input = { index, address, units: '100000', txid: tx.id, vout: 0, raw: tx.hex };
        const item: Item = {
            ref: hash('ref' + index), request_ref: hash('request' + index), index, address,
            status: 'credited', version: index, credited: true, review: false,
            evidence: [{ tx_hash: tx.id, position: 'vout:0', units: input.units }],
        };
        const token = hash('token-' + id);
        const key = deviceKey();
        const identity = mainnet ? await secrets.seal(JSON.stringify({ id: wallet.summary.id, owner: custodian(scope), key })) : undefined;
        const credential = JSON.stringify({ id, token, expires: scope.timestamp, key });
        store.register(wallet, scope, offline ? null : await secrets.seal(credential), offline ? [item] : [], identity);
        if (!offline) store.commit(id, [item], { reset: true, more: false, cursor: hash(id) });
        scopes.set('Bearer ' + token, scope);
        items.set(item.ref, item);
        inputs.set(item.ref, input);
        return { scope, item };
    };
    const { scope, item } = await add(2, owner, '7');
    const flags = { approval: true, attempts: 0, checks: 0, revoked: false, fee: 3, timeout: false, permitted: true,
        minimum: 4, confirmations: 6, blockHash: hash('funding'),
        afterSign: () => {}, beforeSend: () => {}, onBroadcast: () => {}, chain: { state: 'unknown' } as ChainState };
    const transport: Transport = async req => {
        const current = scopes.get(req.headers.Authorization!)!;
        if (flags.revoked || !current) return { status: 403, json: '' };
        if (req.path.endsWith('bindings')) return { status: 200, json: JSON.stringify({ bindings: [current.binding] }) };
        flags.checks++;
        const key = hash(branch.network + ':' + target);
        const requested = items.get(req.path.split('/').at(-1)!.split('?')[0]!)!;
        assert.equal(req.path, '/wallet/v1/sweep-check/' + requested.ref + '?destination_key=' + key);
        assert.equal(req.body, '');
        assert.ok(!JSON.stringify(req.headers).includes(target));
        return { status: flags.permitted ? 200 : 422, json: JSON.stringify({ binding: current.binding, item: requested,
            minimum_confirmations: flags.minimum, proofs: requested.evidence.map(event => ({ tx_hash: event.tx_hash,
                position: event.position, height: 36, block_hash: hash('funding') })) }) };
    };
    const sent: Signed[] = [];
    const node: UtxoNode = {
        async inspect(rows) { return { inputs: rows.map(row => inputs.get(row.ref)!), rate: flags.fee,
            blocks: rows.map(() => ({ height: 36, blockHash: flags.blockHash, confirmations: flags.confirmations })) }; },
        async status() { return flags.chain; },
        async broadcast(signed, _, beforeSend) {
            flags.beforeSend();
            assert.ok(beforeSend);
            await beforeSend();
            assert.ok(store.journal.ids(wallet.summary.id).length > 0);
            sent.push(signed);
            flags.onBroadcast();
            if (flags.timeout) throw new Error('simulated outage');
        },
    };
    const create = () => new ManualSweeps(store, secrets, new WalletSync(store, secrets, async () => undefined, transport),
        async () => flags.approval, async request => {
            flags.attempts++;
            const result = await signRequest(request);
            flags.afterSign();
            return result;
        }, () => node);
    let service = create();
    const run = (a: SweepAction) => service.execute(wallet, backup, a);
    const setupPlan = { kind: 'planSweep', id: scope.id, refs: [item.ref], nodeUrl, target, maxFee: '1200', maxRate: '6' } as const;
    const action = { ...setupPlan, refs: [item.ref] };
    const plan = async () => {
        const result = await run(action);
        assert.ok(result.kind === 'sweepPreview');
        assert.ok(!JSON.stringify(result).includes(inputs.get(item.ref)!.raw));
        return result.plan;
    };
    const auth = { target, password, passphrase: setup.passphrase };
    const confirm = (id: string) => run({ kind: 'confirmSweep', id, ...auth });
    const restart = () => { service.lock(); store.close(); store = new SyncStore(db); service = create(); };
    return { add, db, flags, item, items, inputs, scope, target, sent, secrets, auth, action, run, plan, confirm, restart, vault,
        rows: (source = scope) => store.page(wallet, source, 0).rows,
        lock: () => service.lock(), remove: () => store.remove(wallet, scope.id) };
}

for (const [coin, owner] of [[0, 'merchant:7'], [1, 'user:42']] as const) {
    test(owner + ' performs one exact sweep, keeps inputs reserved after restart, then detects a reorg', async t => {
        const f = await fixture(t, coin, owner);
        const plan = await f.plan();
        assert.equal(plan.total, '100000');
        assert.equal(f.rows()[0]?.reserved, false);
        assert.equal(plan.fee, coin ? '576' : '330');
        assert.equal(f.sent.length, 0);
        const output = await f.confirm(plan.id);
        assert.ok(output.kind === 'sweepRecords');
        assert.equal(output.records[0]?.state, 'pending');
        assert.equal(f.flags.checks, 4);
        assert.equal(f.sent.length, 1);
        assert.equal(f.sent[0]?.txid, output.records[0]?.txid);
        assert.equal(JSON.stringify(output).includes(f.sent[0]!.raw), false);
        f.restart();
        assert.equal(f.rows()[0]?.reserved, true);
        for (const sensitive of [f.sent[0]!.raw, password, testWallet.payload.phrase, f.target]) {
            assert.ok(!(await readFile(f.db)).includes(sensitive));
        }
        await assert.rejects(f.plan(), /占用/);
        const check = { kind: 'checkSweep', id: plan.id, nodeUrl } as const;
        f.flags.chain = { state: 'confirmed', height: 42, blockHash: 'c'.repeat(64), confirmations: 3 };
        f.remove();
        const confirmed = await f.run(check);
        assert.ok(confirmed.kind === 'sweepRecords' && confirmed.records[0]?.state === 'confirmed');
        f.flags.chain = { ...f.flags.chain, blockHash: 'd'.repeat(64) };
        const reorg = await f.run(check);
        assert.ok(reorg.kind === 'sweepRecords' && reorg.records[0]?.state === 'conflict');
        assert.equal(f.flags.attempts, 1);
    });
}

test('ambiguous POST keeps the original bytes, requires fresh authorization and never signs a replacement', async t => {
    const f = await fixture(t);
    f.flags.timeout = true;
    const plan = await f.plan();
    const result = await f.confirm(plan.id);
    assert.ok(result.kind === 'sweepRecords' && result.records[0]?.state === 'unknown');
    f.restart();
    const retry = { kind: 'retrySweep', id: plan.id, nodeUrl, ...f.auth } as const;
    f.flags.permitted = false;
    await assert.rejects(f.run(retry), /平台拒绝/);
    assert.equal(f.sent.length, 1);
    f.flags.permitted = true;
    f.flags.timeout = false;
    f.flags.fee = 2;
    await f.run(retry);
    assert.equal(f.flags.attempts, 1);
    assert.equal(f.sent.length, 2);
    assert.equal(f.sent[0]?.raw, f.sent[1]?.raw);
    f.flags.chain = { state: 'conflict' };
    await f.run(retry);
    assert.equal(f.sent.length, 2);
});

test('requires the order confirmation floor and checks the funding block again after signing', async t => {
    const f = await fixture(t);
    f.flags.minimum = 7;
    await assert.rejects(f.plan(), /确认深度/);
    f.flags.minimum = 6;
    const plan = await f.plan();
    f.flags.afterSign = () => { f.flags.blockHash = hash('reorganized'); };
    await assert.rejects(f.confirm(plan.id), /区块/);
    assert.equal(f.sent.length, 0);
    assert.equal(f.flags.attempts, 1);
});

test('shared channel merchant isolation and custody pin survive removing the pairing', async t => {
    const f = await fixture(t);
    const second = await f.add(3, 'user:10', '8');
    await assert.rejects(f.run({ ...f.action, refs: [f.item.ref, second.item.ref] }));
    await assert.rejects(f.run({ ...f.action, target: second.item.address }), /订单地址/);
    const offline = await f.add(4, 'user:10', '9', true);
    await assert.rejects(f.run({ ...f.action, id: offline.scope.id, refs: [offline.item.ref] }), /本机扫描或配对/);
    const plan = await f.plan();
    await f.confirm(plan.id);
    f.remove();
    const rival = await f.add(5, 'user:24', '10');
    await assert.rejects(f.run({ ...f.action, id: rival.scope.id, refs: [rival.item.ref] }), /保管方/);
    assert.equal(f.sent.length, 1);
});

test('changed platform, fee, local target, expiry or cancellation invalidates the single-use preview', async t => {
    const f = await fixture(t);
    let plan = await f.plan();
    await assert.rejects(f.run({ kind: 'confirmSweep', ...f.auth, id: plan.id, target: f.item.address }), /不一致/);
    await assert.rejects(f.confirm(plan.id), /失效/);
    plan = await f.plan();
    f.flags.fee++;
    await assert.rejects(f.confirm(plan.id), /费率/);
    plan = await f.plan();
    f.items.set(f.item.ref, { ...f.item, version: 8 });
    await assert.rejects(f.confirm(plan.id), /证据/);
    f.items.set(f.item.ref, f.item);
    plan = await f.plan();
    f.flags.approval = false;
    assert.deepEqual(await f.confirm(plan.id), { kind: 'cancelled' });
    plan = await f.plan();
    f.flags.approval = true;
    const time = t.mock.method(Date, 'now', () => Date.parse(plan.expires) + 1);
    await assert.rejects(f.confirm(plan.id), /过期/);
    time.mock.restore();
    assert.equal(f.flags.attempts, 0);
    assert.equal(f.sent.length, 0);
});

test('the same administrator signs separate merchant batches and a damaged archive leaves other records usable', async t => {
    const f = await fixture(t);
    const other = await f.add(3, 'user:10', '8');
    const first = await f.plan();
    await f.confirm(first.id);
    assert.equal(f.rows()[0]?.reserved, true);
    assert.equal(f.rows(other.scope)[0]?.reserved, false);
    const next = await f.run({ ...f.action, id: other.scope.id, refs: [other.item.ref] });
    assert.ok(next.kind === 'sweepPreview' && next.plan.previous === f.target);
    assert.deepEqual(next.plan.inputs.map(i => i.address), [other.item.address]);
    const history = await f.confirm(next.plan.id);
    assert.ok(history.kind === 'sweepRecords');
    assert.deepEqual(history.records.map(r => r.scope.binding.merchant_id), ['8','7']);
    assert.equal(new Set(f.sent.map(s => s.txid)).size, 2);
    const entry = [...f.vault.entries()].find(([,data]) => JSON.parse(data).id === first.id)!;
    f.vault.delete(entry[0]);
    f.restart();
    const result = await f.run({ kind: 'sweepHistory' });
    assert.ok(result.kind === 'sweepRecords' && result.warning?.includes('无法解密'));
    assert.deepEqual(result.records.map(r => r.id), [next.plan.id]);
    await assert.rejects(f.plan(), /占用/);
});

test('an unavailable secret store, revocation after signing or wallet lock prevents publication', async t => {
    const f = await fixture(t);
    const original = f.secrets.available;
    f.secrets.available = async () => false;
    await assert.rejects(f.plan(), /安全存储/);
    f.secrets.available = original;
    let plan = await f.plan();
    f.flags.afterSign = () => f.lock();
    await assert.rejects(f.confirm(plan.id));
    plan = await f.plan();
    f.flags.afterSign = () => { f.flags.revoked = true; };
    await assert.rejects(f.confirm(plan.id), /授权/);
    assert.equal(f.sent.length, 0);
    assert.deepEqual(await f.run({ kind: 'sweepHistory' }), { kind: 'sweepRecords', records: [] });
});
for (const coin of [0, 1]) {
    test(['BTC', 'LTC'][coin] + ' holds the signed inputs if the binding is revoked during the final node check', async t => {
        const f = await fixture(t, coin);
        f.flags.beforeSend = () => { f.flags.revoked = true; };
        const result = await f.confirm((await f.plan()).id);
        assert.ok(result.kind === 'sweepRecords' && result.warning?.includes('本次未发送'));
        assert.equal(result.records[0]?.state, 'unknown');
        assert.equal(f.sent.length, 0);
        f.restart();
        assert.equal(f.rows().length, 0);
        const history = await f.run({ kind: 'sweepHistory' });
        assert.ok(history.kind === 'sweepRecords');
        assert.equal(history.records[0]?.txid, result.records[0]?.txid);
        f.flags.revoked = false;
        await f.add(2, f.scope.binding.owner, f.scope.binding.merchant_id);
        assert.equal(f.rows()[0]?.reserved, true);
        await assert.rejects(f.plan(), /占用/);
    });
}


for (const coin of [0, 1]) {
    test((coin ? 'LTC' : 'BTC') + ' mainnet requires exact approval and confirmation depth, then preserves read-only recovery', async t => {
        t.after(() => clearMainnet());
        const f = await fixture(t, coin, 'merchant:7', true);
        await assert.rejects(f.plan(), /主网/);
        const grant = { auto: false, fund: false, delegate: false };
        activateMainnet({ ...f.scope, id: hash('other') }, grant);
        await assert.rejects(f.plan(), /主网/);
        activateMainnet(f.scope, grant);
        const minimum = mainnetDepth(f.scope.binding.network);
        assert.equal(minimum, coin ? 12 : 6);
        f.flags.confirmations = minimum - 1;
        await assert.rejects(f.plan(), /确认深度/);
        f.flags.confirmations = minimum;
        const preview = await f.plan();
        clearMainnet();
        await assert.rejects(f.confirm(preview.id), /主网/);
        assert.equal(f.flags.attempts, 0);
        activateMainnet(f.scope, grant);
        const plan = await f.plan();
        const output = await f.confirm(plan.id);
        assert.ok(output.kind === 'sweepRecords' && output.records[0]?.state === 'pending');
        assert.equal(f.sent.length, 1);
        clearMainnet();
        f.restart();
        assert.equal(f.rows()[0]?.reserved, true);
        const records = await f.run({ kind: 'checkSweep', id: plan.id, nodeUrl });
        assert.ok(records.kind === 'sweepRecords' && records.records[0]?.txid === f.sent[0]?.txid);
        await assert.rejects(f.run({ kind: 'retrySweep', id: plan.id, nodeUrl, ...f.auth }), /主网/);
        assert.equal(f.sent.length, 1);
    });
}
