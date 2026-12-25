import { test, type TestContext } from 'node:test';
import assert from 'node:assert/strict';
import { mkdtemp, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { Transaction } from 'ethers';
import type { EvmAction, EvmPreview, Scope } from '../src/contracts.js';
import { encryptBackup } from '../src/core/backup.js';
import type { EvmNode, EvmSigned, EvmSnapshot, EvmStatus } from '../src/core/evm.js';
import { EvmRevocations, reservedForRevocations } from '../src/core/evm-revocations.js';
import { revokeGrant, signRevoke } from '../src/core/evm-revoke-sign.js';
import { revokeGas, type RevokeBatch, type RevokeNode } from '../src/core/evm-revoke.js';
import { WalletSession } from '../src/core/session.js';
import { signEvm } from '../src/core/evm-sign.js';
import { EvmSweeps } from '../src/core/evm-sweeps.js';
import { derivePublicAddress } from '../src/core/hd.js';
import { activateMainnet, clearMainnet } from '../src/core/mainnet.js';
import { contracts } from '../src/core/payment-config.js';
import { ResourceWait } from '../src/core/sweep-errors.js';
import { custodian } from '../src/core/sweep-journal.js';
import { deviceKey, hash, type Binding, type Item, type Transport } from '../src/core/sync-protocol.js';
import { scopeId, SyncStore } from '../src/core/sync-store.js';
import { WalletSync, type SecretStorage } from '../src/core/sync.js';
import { feeAccounts, newDraft } from '../src/core/wallet.js';

const setup = { name: '本地测试', environment: 'testnet', passphrase: 'test-passphrase' } as const;
const wallet = newDraft(setup);
const target = newDraft(setup).branches[2]!.addresses[0]!;
const password = 'secret test fixture';
const encrypted = await encryptBackup(wallet.payload, password);
const nodeUrl = 'https://rpc.example.test';
const origin = 'https://pay.example.test';
const contract = '0x' + 'ba'.repeat(20);
const receipt = (fee: string, failed = false): EvmStatus => ({
    state: failed ? 'failed' : 'confirmed', confirmations: 96, height: 72, blockHash: '0x' + hash(fee), fee,
});

async function fixture(t: TestContext, token = true, mainnet = false, lifetime = 3600000) {
    const currentWallet = mainnet ? newDraft({ ...setup, environment: 'mainnet' }) : wallet;
    const backup = mainnet ? await encryptBackup(currentWallet.payload, password) : encrypted;
    const { feeAddress } = feeAccounts(currentWallet);
    const tokenAddress = mainnet ? contracts('mainnet').ethereum : contract;
    const localKey = deviceKey();
    if (mainnet) t.after(() => clearMainnet());
    const dir = await mkdtemp(join(tmpdir(), 'sscpay-evm-'));
    const path = join(dir, 'evm.sqlite');
    let store = new SyncStore(path);
    t.after(async () => { store.close(); await rm(dir, { force: true, recursive: true }); });
    const branch = currentWallet.branches[token ? 3 : 2]!;
    const issued = new Map<string, { scope: Scope; item: Item }>();
    const vault = new Map<string, string>();
    const secrets: SecretStorage = {
        async available() { return true; },
        async seal(value) {
            const id = hash('local' + vault.size);
            vault.set(id, value);
            return Buffer.from(id);
        },
        async unseal(data) { return vault.get(data.toString())!; },
    };
    const register = async (index = 2, merchant = '7', owner = 'user:42', lifetime = 3600000) => {
        const binding: Binding = {
            ref: hash(owner + merchant), owner, merchant_id: mainnet && owner.startsWith('user:') ? 'channel' : merchant, method_id: '22', version: 1,
            asset: branch.asset, network: branch.network, script: branch.script, environment: currentWallet.summary.environment,
            source_fingerprint: branch.fingerprint, path: branch.path, contract_address: token ? tokenAddress : null,
        };
        const id = scopeId(currentWallet, origin, binding, false);
        const scope = { id, binding, offline: false, origin, timestamp: mainnet ? null : new Date(Date.now() + lifetime).toISOString() };
        const item: Item = {
            ...(binding.merchant_id === 'channel' ? { merchant_id: merchant, assignment_id: '45' } : {}),
            index, ref: hash('item' + index), request_ref: hash('req' + index), address: derivePublicAddress(branch, index),
            credited: true, review: false, status: 'credited', version: 1,
            evidence: [{ tx_hash: hash('tx' + index), position: token ? 'log:7' : 'native:0', units: token ? '98000001' : '100000000000000000' }],
        };
        const credential = { id, key: localKey, expires: scope.timestamp, token: hash(id) };
        const device = mainnet ? store.mainnetDevice(currentWallet, scope) ??
            await secrets.seal(JSON.stringify({ id: currentWallet.summary.id, owner: custodian(scope), key: localKey })) : undefined;
        store.register(currentWallet, scope, await secrets.seal(JSON.stringify(credential)), [], device);
        store.commit(id, [item], { reset: true, more: false, cursor: hash(id) });
        issued.set('Bearer ' + credential.token, { scope, item });
        return { scope, item };
    };
    const { scope, item } = await register(2, '7', 'user:42', lifetime);
    const state = { allowed: true, payerAllowed: true, timeout: false, replayAfterPriceDrop: false, signed: 0, approve: true, afterSign: () => {}, beforeSend: () => {},
        blockHash: '0x' + hash('block'), minimum: 3, checks: 0 };
    const rpc: EvmSnapshot = { sourceWei: token ? '0' : item.evidence[0]!.units, tokenUnits: token ? item.evidence[0]!.units : '0',
        feeWei: '100000000000000000', feeNonce: 5, sourceNonce: 0, gasLimit: token ? 90000 : 21000,
        maxFeePerGas: '10000000000', maxPriorityFeePerGas: '1000000000' };
    const transport: Transport = async req => {
        const current = issued.get(req.headers.Authorization!)!;
        const binding = current.scope.binding;
        if (req.path.endsWith('/bindings')) return { status: 200, json: JSON.stringify({ bindings: [binding] }) };
        const key = req.path.split('destination_key=')[1];
        assert.ok([target,feeAddress].map(addr => hash(branch.network + ':' + addr.toLowerCase())).includes(key!));
        assert.ok(!JSON.stringify(req).includes(target));
        assert.ok(req.path.startsWith('/wallet/v1/sweep-check/' + current.item.ref + '?'));
        state.checks++;
        const proofs = current.item.evidence.map(({ tx_hash, position }) => ({ tx_hash, position, height: 31, block_hash: state.blockHash }));
        return { status: state.allowed &&
            (state.payerAllowed || key !== hash(branch.network + ':' + feeAddress.toLowerCase())) ? 200 : 422, json: JSON.stringify({ binding, item: current.item, token_contract: tokenAddress,
            minimum_confirmations: state.minimum, proofs }) };
    };
    const sent: EvmSigned[] = [];
    const receipts = new Map<string, EvmStatus>();
    const node: EvmNode = {
        async inspect(_, locked, budget) {
            if (locked && budget && state.replayAfterPriceDrop) throw new ResourceWait('A fresh quote would no longer require a top-up.');
            return { ...rpc };
        },
        async broadcast(signed, _, beforeSend, intent) {
            assert.ok(intent);
            if (mainnet) assert.ok(intent.minimum >= 12);
            state.beforeSend();
            assert.ok(beforeSend);
            await beforeSend();
            assert.ok(store.evm.ids(currentWallet.summary.id).length);
            sent.push(signed);
            if (state.timeout) throw new Error('lost response');
        },
        async status(_intent, signed, reconcileNativeLog) {
            const status = receipts.get(signed.txid) ?? { state: 'unknown' };
            if (!status.reconciledNativeLog || reconcileNativeLog) return status;
            const { reconciledNativeLog: _, ...observation } = status;
            return observation;
        },
    };
    const create = () => new EvmSweeps(store, secrets, new WalletSync(store, secrets, async () => undefined, transport),
        async () => state.approve, async request => {
            state.signed++;
            const signed = await signEvm(request);
            state.afterSign();
            return signed;
        }, () => node);
    let service = create();
    const run = (a: EvmAction) => service.execute(currentWallet, backup, a);
    const action = { kind: 'evmPlan', id: scope.id, ref: item.ref, nodeUrl, target, maxCost: '4000000000000000', maxFunding: '2000000000000000' } as const;
    const plan = async (a: EvmAction = action) => {
        const result = await run(a);
        assert.ok(result.kind === 'evmPreview');
        return result.plan;
    };
    const sign = (p: EvmPreview) => run({ kind: 'evmConfirm', id: p.id, target, password, passphrase: setup.passphrase });
    const check = async (id: string) => {
        const result = await run({ kind: 'evmCheck', id, nodeUrl });
        assert.ok(result.kind === 'evmRecords');
        return result.records.find(r => r.id === id)!;
    };
    return { plan, sign, check, register, action, run, sent, receipts, rpc, state, item, path, scope, feeAddress, node,
        get store() { return store; }, get sweeps() { return service; },
        exportRecords: () => store.exportMigration(currentWallet, secrets), secrets,
        occupied: () => store.page(currentWallet, scope, 0).rows[0]?.reserved,
        restart() { service.lock(); store.close(); store = new SyncStore(path); service = create(); },
        remove() { store.remove(currentWallet, scope.id); }, lock() { service.lock(); } };
}

const sponsorDelegate = '0x' + '12'.repeat(20);

test('a saved destination invalidates the manual transaction preview before signature', async t => {
    const f = await fixture(t, false);
    const path = f.path + '.backup';
    await writeFile(path, encrypted);
    const sync = new WalletSync(f.store, f.secrets, async () => undefined);
    const session = new WalletSession({ async open() { return path; }, async save() { return; }, async saveConfig() { return; } },
        sync, undefined, f.sweeps);
    const passphrase = setup.passphrase;
    assert.equal((await session.request({ kind: 'open', password, passphrase })).kind, 'opened');
    const preview = await session.request({ ...f.action, maxFunding: '0' });
    assert.ok(preview.kind === 'evmPreview');
    const address = '0x' + '55'.repeat(20);
    const saved = await session.request({ kind: 'saveTarget', fingerprint: f.scope.binding.source_fingerprint,
        scope: f.scope.id, address, confirm: address, note: '', password, passphrase });
    assert.equal(saved.kind, 'walletProfile');
    const result = await session.request({ kind: 'evmConfirm', id: preview.plan.id, target, password, passphrase });
    assert.equal(result.kind, 'error');
    assert.equal(f.state.signed, 0);
    assert.equal(f.sent.length, 0);
});

test('a Sepolia sponsored sweep pays from the fee account, replays only identical bytes and restores after expiry', async t => {
    t.mock.timers.enable({ apis: ['Date'], now: Date.now() });
    const f = await fixture(t);
    f.rpc.gasLimit = 190000;
    const action = { ...f.action, sponsorDelegate, maxFunding: '0' };
    const plan = await f.plan(action);
    assert.equal(plan.step, 'token');
    assert.equal(plan.units, f.rpc.tokenUnits);
    assert.equal(plan.from, f.feeAddress);
    assert.equal(plan.nonce, f.rpc.feeNonce);
    assert.equal(plan.sourceWei, '0');
    assert.equal(plan.funded, '0');
    assert.deepEqual(plan.sponsor, { delegate: sponsorDelegate, deadline: Math.floor(Date.now() / 1000) + 900 });
    f.state.timeout = true;
    await f.sign(plan);
    const tx = Transaction.from(f.sent[0]!.raw);
    assert.equal(tx.type, 4);
    assert.equal(tx.from, f.feeAddress);
    assert.equal(tx.to, f.item.address);
    assert.equal(tx.value, 0n);
    assert.equal(tx.authorizationList![0]!.address, sponsorDelegate);
    f.restart();
    await assert.rejects(f.plan(action), /已签名|已有归集/);
    const other = await f.register(3, '8');
    await assert.rejects(f.plan({ ...action, id: other.scope.id, ref: other.item.ref }), /nonce/);
    const retry = { kind: 'evmRetry', id: plan.id, nodeUrl } as const;
    await f.sign(await f.plan(retry));
    assert.equal(f.state.signed, 1);
    assert.deepEqual(f.sent[1], f.sent[0]);
    t.mock.timers.tick(900000);
    await assert.rejects(f.plan(retry), /过期|有效期/);
    assert.equal(f.sent.length, 2);
    assert.equal(f.occupied(), true);
    f.receipts.set(tx.hash!, receipt('100000000000000'));
    const record = await f.check(plan.id);
    assert.equal(record.state, 'confirmed');
    assert.equal(record.next, null);
    assert.deepEqual(record.sponsor, plan.sponsor);
    assert.equal(record.revocation?.state, 'waiting');
    assert.equal(record.revokeReserve, '460000000000000');
    assert.ok(!JSON.stringify(record).includes('signature') && !JSON.stringify(record).includes(nodeUrl));
    assert.throws(f.exportRecords, /撤销/);
    f.store.evm.revocations.cleared(wallet.summary.id, [plan.id]);
    const data = await f.exportRecords();
    assert.ok(!JSON.stringify(data).includes(nodeUrl));
    const restored = new SyncStore(':memory:');
    t.after(() => restored.close());
    await restored.importMigration(wallet, data, f.secrets);
    assert.deepEqual(restored.evm.ids(wallet.summary.id), [plan.id]);
    const changed = structuredClone(data) as { evm: { archive: { intent: { sponsor: { deadline: number } } } }[] };
    changed.evm[0]!.archive.intent.sponsor.deadline++;
    assert.throws(() => restored.inspectMigration(wallet, changed));
    const stale = structuredClone(data) as { evm: { archive: { created: string } }[] };
    stale.evm[0]!.archive.created = new Date().toISOString();
    assert.throws(() => restored.inspectMigration(wallet, stale));
});

async function cleanupFixture(t: TestContext) {
    t.mock.timers.enable({ apis: ['Date'], now: Date.now() });
    const f = await fixture(t);
    const key = wallet.summary.id;
    const alerts: string[] = [];
    const broadcasts: RevokeBatch[] = [];
    const state = { calls: 0, lost: false, stop: false, wait: false, status: { state: 'unknown' } as EvmStatus, limit: 10 };
    f.rpc.gasLimit = 190000;
    const action = { ...f.action, sponsorDelegate, maxFunding: '0' };
    const rpc: RevokeNode = {
        async inspectRevoke(items) {
            if (state.wait) throw new ResourceWait('Waiting for lower gas prices.');
            return { plan: { items, nonce: f.rpc.feeNonce, gasLimit: revokeGas(items.length),
                maxFeePerGas: f.rpc.maxFeePerGas, maxPriorityFeePerGas: f.rpc.maxPriorityFeePerGas }, cleared: [] };
        },
        async broadcastRevoke(batch, guard) {
            guard();
            assert.equal(f.store.evm.revocations.pending(key)[0]?.txid, batch.signed.txid);
            broadcasts.push(batch);
            if (state.lost) throw new Error('lost response');
        },
        async revokeStatus(batch) {
            return { status: state.status, cleared: state.status.state === 'confirmed'
                ? batch.plan.items.slice(0, state.limit).map(item => item.id) : [] };
        },
    };
    const create = () => new EvmRevocations(f.store, f.secrets, {
        grant: revokeGrant, alert(message) { alerts.push(message); },
        async sign(request) {
            state.calls++;
            const signed = await signRevoke(request);
            if (state.stop) runner.lock();
            return signed;
        },
    }, url => { assert.equal(url, nodeUrl); return { ...rpc, status: f.node.status }; });
    let runner = create();
    const resume = () => runner.resume(wallet, encrypted, password, setup.passphrase);
    const issue = async (index: number, failed = false) => {
        const { item } = await f.register(index);
        const plan = await f.plan({ ...action, ref: item.ref });
        await f.sign(plan);
        const paid = f.sent.at(-1)!;
        assert.deepEqual(Object.keys(paid).sort(), ['raw', 'txid']);
        f.receipts.set(paid.txid, receipt('120000000000000', failed));
        f.rpc.feeNonce++;
        await f.check(plan.id);
        return plan.id;
    };
    return { f, action, alerts, broadcasts, state, issue, resume, get runner() { return runner; },
        tick: () => runner.tick(wallet),
        info: (id: string) => f.store.evm.revocations.info(key, id)!,
        restart() { runner.lock(); f.restart(); runner = create(); } };
}

test('a hidden session starts the ten minute timer at finality, then verifies the revoke before releasing the address', async t => {
    const c = await cleanupFixture(t);
    const { f, action, broadcasts, state } = c;
    const plan = await f.plan(action);
    await f.sign(plan);
    const path = f.path + '.backup';
    await writeFile(path, encrypted);
    const session = new WalletSession({ async open() { return path; }, async save() { return undefined; }, async saveConfig() { return undefined; } },
        undefined, undefined, undefined, undefined, undefined, undefined, undefined, c.runner);
    assert.equal((await session.request({ kind: 'open', password, passphrase: setup.passphrase })).kind, 'opened');
    assert.ok(session.hide() && session.cleanupOnly && session.needsScreenLock);
    const guard = await session.request({ kind: 'lockView' });
    assert.ok(guard.kind === 'guarded' && guard.running && guard.cleanupOnly && !guard.needsBackup);
    session.pauseAutomation();
    assert.deepEqual(await session.request({ kind: 'sources' }), guard);
    t.mock.timers.tick(1200000);
    f.receipts.set(f.sent[0]!.txid, { state: 'pending' });
    await session.tick();
    assert.equal(c.info(plan.id).state, 'watching');
    assert.equal(state.calls, 0);
    t.mock.timers.tick(30000);
    f.rpc.feeNonce++;
    f.receipts.set(f.sent[0]!.txid, receipt('120000000000000'));
    await session.tick();
    assert.deepEqual(c.info(plan.id), { state: 'waiting', readyAt: Date.now() });
    assert.equal(await reservedForRevocations(f.store, f.secrets, wallet), 460000000000000n);
    t.mock.timers.tick(599999);
    await session.tick();
    assert.equal(state.calls, 0);
    t.mock.timers.tick(1);
    await session.tick();
    assert.equal(broadcasts.length, 1, c.alerts.join());
    assert.equal(c.info(plan.id).state, 'pending');
    assert.equal(session.finished, false);
    const other = await f.register(3);
    await assert.rejects(f.plan({ ...action, ref: other.item.ref }), /正在撤销/);
    state.status = receipt('250000000000000');
    t.mock.timers.tick(30000);
    await session.tick();
    assert.equal(c.info(plan.id).state, 'cleared');
    assert.equal(c.info(plan.id).fee, state.status.fee);
    assert.equal(session.finished, true);
    assert.equal((await session.request({ kind: 'unlockView', password })).kind, 'opened');
    session.lock();
    assert.equal(await reservedForRevocations(f.store, f.secrets, wallet), 0n);
    assert.equal(broadcasts.length, 1);
});

test('ten final Sepolia orders include a revert in one batch and track skipped authorizations separately', async t => {
    const c = await cleanupFixture(t);
    const { f, broadcasts, state } = c;
    for (let i = 0; i < 9; i++) await c.issue(i + 2, i === 0);
    await c.resume();
    await c.tick();
    assert.equal(state.calls, 0);
    const last = await c.issue(11);
    await Promise.all([c.tick(), c.tick()]);
    assert.equal(broadcasts.length, 1, c.alerts.join());
    const batch = broadcasts[0]!;
    assert.equal(batch.plan.items.length, 10);
    assert.equal(batch.plan.items[9]!.id, last);
    assert.equal(Transaction.from(batch.signed.raw).gasLimit, 271000n);
    state.limit = 9;
    state.status = receipt('900000000000000');
    t.mock.timers.tick(30000);
    await c.tick();
    assert.equal(c.info(last).state, 'conflict');
    assert.equal(c.info(batch.plan.items[0]!.id).state, 'cleared');
    assert.equal(f.store.evm.read(wallet.summary.id, batch.plan.items[0]!.id).status.state, 'failed');
    assert.equal(await reservedForRevocations(f.store, f.secrets, wallet), 0n);
    assert.match(c.alerts.join(), /部分地址/);
    state.limit = 10;
    t.mock.timers.tick(30000);
    await c.tick();
    assert.equal(c.info(last).state, 'cleared');
    assert.equal(state.calls, 1);
    assert.equal(c.runner.active, false);
});

test('an unaffordable removal retains the original deadline and retries without signing a replacement sweep', async t => {
    const c = await cleanupFixture(t);
    const id = await c.issue(2);
    await c.resume();
    const readyAt = Date.now();
    c.state.wait = true;
    t.mock.timers.tick(600000);
    await c.tick();
    assert.deepEqual(c.info(id), { state: 'waiting', readyAt });
    assert.equal(c.state.calls, 0);
    assert.match(c.alerts.join(), /费率/);
    c.state.wait = false;
    t.mock.timers.tick(30000);
    await c.tick();
    assert.equal(c.broadcasts.length, 1);
    assert.equal(c.f.sent.length, 1);
    assert.equal(c.info(id).state, 'pending');
});

test('a lock aborts signing, restart preserves deadlines and lost responses replay only identical signed bytes', async t => {
    const c = await cleanupFixture(t);
    const { state, broadcasts, f } = c;
    const id = await c.issue(2);
    const second = await f.register(3);
    f.rpc.feeWei = '2800000000000000';
    await assert.rejects(f.plan({ ...c.action, ref: second.item.ref }), /待撤销委托/);
    await c.resume();
    state.stop = true;
    t.mock.timers.tick(600000);
    await c.tick();
    assert.equal(c.info(id).state, 'waiting');
    assert.equal(state.calls, 1);
    assert.equal(broadcasts.length, 0);
    c.restart();
    state.stop = false;
    state.lost = true;
    await c.resume();
    await c.tick();
    assert.equal(broadcasts.length, 1, c.alerts.join());
    assert.equal(c.info(id).state, 'pending');
    c.restart();
    await c.resume();
    await c.tick();
    assert.equal(broadcasts.length, 1);
    state.lost = false;
    t.mock.timers.tick(60000);
    await c.tick();
    assert.equal(broadcasts.length, 2);
    assert.deepEqual(broadcasts[0], broadcasts[1]);
    state.status = { state: 'conflict' };
    t.mock.timers.tick(60000);
    await c.tick();
    state.status = { state: 'unknown' };
    t.mock.timers.tick(60000);
    await c.tick();
    assert.equal(c.info(id).state, 'conflict');
    assert.equal(broadcasts.length, 2);
    assert.equal(state.calls, 2);
    assert.match(c.alerts.join(), /暂停重播/);
});

test('sponsorship cannot silently turn into funding or sign against a stale fee account', async t => {
    const f = await fixture(t);
    const action = { ...f.action, sponsorDelegate, maxFunding: '0' };
    await assert.rejects(f.plan({ ...f.action, sponsorDelegate }), /不能同时/);
    await assert.rejects(f.plan({ ...action, allowTopUp: false }), /不能同时/);
    for (const address of [f.item.address, f.feeAddress, target, contract, '']) {
        await assert.rejects(f.plan({ ...action, sponsorDelegate: address }), /受限归集合约/);
    }
    f.rpc.gasLimit = 190000;
    f.rpc.feeWei = '1';
    await assert.rejects(f.plan(action), ResourceWait);
    f.rpc.feeWei = '10000000000000000';
    await assert.rejects(f.plan({ ...action, maxCost: '1' }), ResourceWait);
    const plan = await f.plan(action);
    f.rpc.feeNonce++;
    await assert.rejects(f.sign(plan), /已变化/);
    assert.equal(f.state.signed, 0);
    f.state.afterSign = () => { f.rpc.feeWei = '1'; };
    await assert.rejects(f.sign(await f.plan(action)), /已变化/);
    assert.equal(f.sent.length, 0);
    assert.equal(f.occupied(), false);
    const eth = await fixture(t, false);
    await assert.rejects(eth.plan({ ...eth.action, sponsorDelegate, maxFunding: '0' }), /仅限/);
    const mainnet = await fixture(t, true, true);
    activateMainnet(mainnet.scope, { auto: false, delegate: false, fund: true });
    await assert.rejects(mainnet.plan({ ...mainnet.action, sponsorDelegate, maxFunding: '0' }), /仅限/);
});

test('mainnet ERC20 requires funding permission and rechecks the custodian, payer and grant before publication', async t => {
    const f = await fixture(t, true, true);
    await assert.rejects(f.plan(), /授权/);
    assert.equal(f.state.checks, 0);
    activateMainnet(f.scope, { auto: false, delegate: false, fund: false });
    await assert.rejects(f.plan(), /授权/);
    activateMainnet(f.scope, { auto: false, delegate: false, fund: true });
    await assert.rejects(f.register(3, '8', 'merchant:8'), /保管方/);
    const other = await f.register(3, '8');
    await assert.rejects(f.plan({ ...f.action, id: other.scope.id, ref: other.item.ref }), /授权/);
    f.state.payerAllowed = false;
    await assert.rejects(f.plan(), /拒绝/);
    f.state.payerAllowed = true;
    const plan = await f.plan();
    assert.equal(plan.from, f.feeAddress);
    assert.equal(plan.step, 'fund');
    f.state.beforeSend = () => clearMainnet();
    const result = await f.sign(plan);
    assert.ok(result.kind === 'evmRecords' && result.warning.includes('本次未发送'));
    assert.equal(f.sent.length, 0);
    assert.equal(f.occupied(), true);
    assert.equal((await f.check(plan.id)).state, 'unknown');
    await assert.rejects(f.plan({ kind: 'evmRetry', id: plan.id, nodeUrl }), /授权/);
});

test('mainnet ETH can only replay its original bytes under a renewed grant for the same source', async t => {
    const f = await fixture(t, false, true);
    const permissions = { auto: false, delegate: false, fund: false };
    activateMainnet(f.scope, permissions);
    const plan = await f.plan();
    f.state.timeout = true;
    await f.sign(plan);
    assert.equal(Transaction.from(f.sent[0]!.raw).chainId, 1n);
    f.restart();
    const renewed = await f.register(2, '7', 'user:42', 7_200_000);
    const retry = { kind: 'evmRetry', id: plan.id, nodeUrl } as const;
    await assert.rejects(f.plan(retry), /授权/);
    activateMainnet(renewed.scope, permissions);
    f.state.timeout = false;
    await f.sign(await f.plan(retry));
    assert.equal(f.state.signed, 1);
    assert.deepEqual(f.sent[1], f.sent[0]);
});

test('Sepolia transfer recovers after funding and reserves exactly one nonce per signed step', async t => {
    const f = await fixture(t);
    const fund = await f.plan();
    assert.equal(fund.step, 'fund');
    assert.equal(fund.units, '900000000000000');
    assert.equal(f.occupied(), false);
    f.state.timeout = true;
    const first = await f.sign(fund);
    assert.ok(first.kind === 'evmRecords' && first.records[0]!.state === 'unknown');
    assert.equal(JSON.stringify(first).includes(f.sent[0]!.raw), false);
    f.restart();
    assert.equal(f.occupied(), true);
    for (const value of [wallet.payload.phrase, password, f.sent[0]!.raw, target]) {
        assert.equal((await readFile(f.path)).includes(value), false);
    }
    await assert.rejects(f.plan(), /已签名/);
    const next = { kind: 'evmNext', id: fund.id, nodeUrl } as const;
    await assert.rejects(f.plan(next), /确认/);
    f.receipts.set(f.sent[0]!.txid, receipt('42000000000000'));
    assert.equal((await f.check(fund.id)).next, 'token');
    f.rpc.sourceWei = fund.units;
    f.rpc.feeNonce++;
    f.state.timeout = false;
    f.rpc.maxFeePerGas = '11000000000';
    await assert.rejects(f.plan(next), /仍不足/);
    f.rpc.maxFeePerGas = '10000000000';
    const token = await f.plan(next);
    assert.equal(token.step, 'token');
    assert.equal(token.units, '98000001');
    assert.equal(token.spent, '42000000000000');
    await f.sign(token);
    f.restart();
    f.receipts.set(f.sent[1]!.txid, receipt('100000000000000'));
    assert.equal((await f.check(token.id)).next, 'refund');
    f.rpc.sourceWei = '800000000000001';
    f.rpc.tokenUnits = '0';
    f.rpc.sourceNonce++;
    f.rpc.gasLimit = 21000;
    const refundRequest = { ...next, id: token.id };
    await assert.rejects(f.plan(refundRequest), /余费/);
    f.rpc.sourceWei = '800000000000000';
    const refund = await f.plan(refundRequest);
    assert.equal(refund.units, '590000000000000');
    assert.equal(refund.spent, '142000000000000');
    await f.sign(refund);
    f.restart();
    assert.equal(f.sent.length, 3);
    const [a,b,c] = f.sent.map(tx => Transaction.from(tx.raw));
    assert.deepEqual([a!.from,a!.to,a!.nonce], [wallet.feeAddress,f.item.address,5]);
    assert.deepEqual([b!.from,b!.to!.toLowerCase(),b!.nonce], [f.item.address,contract,0]);
    assert.deepEqual([c!.from,c!.to,c!.nonce], [f.item.address,wallet.feeAddress,1]);
    await assert.rejects(f.plan(refundRequest));
    assert.equal(f.state.signed, 3);
});

test('ETH uses the entire verified deposit minus maximum Gas and replays only its original signed bytes', async t => {
    const f = await fixture(t, false);
    const plan = await f.plan();
    assert.equal(plan.step, 'eth');
    assert.equal(BigInt(plan.units) + 21000n * BigInt(plan.maxFeePerGas), BigInt(plan.sourceWei));
    f.state.timeout = true;
    await f.sign(plan);
    f.restart();
    const retry = { kind: 'evmRetry', id: plan.id, nodeUrl } as const;
    f.state.allowed = false;
    await assert.rejects(f.plan(retry), /拒绝/);
    f.state.allowed = true;
    await f.register(2, '7', 'user:42', 7200000);
    f.state.timeout = false;
    const repeat = await f.plan(retry);
    assert.equal(repeat.replay, f.sent[0]!.txid);
    await f.sign(repeat);
    assert.equal(f.state.signed, 1);
    assert.deepEqual(f.sent[1], f.sent[0]);
    f.receipts.set(f.sent[0]!.txid, receipt('42000000000000'));
    assert.equal((await f.check(plan.id)).state, 'confirmed');
    f.remove();
    f.receipts.set(f.sent[0]!.txid, { state: 'pending' });
    assert.equal((await f.check(plan.id)).state, 'conflict');
    assert.equal((await f.check(plan.id)).state, 'conflict');
});

test('unconfirmed shared Gas payer blocks a second merchant while source selection and original owner stay isolated', async t => {
    const f = await fixture(t);
    const b = await f.register(3, '8');
    const other = { ...f.action, id: b.scope.id, ref: b.item.ref };
    await assert.rejects(f.plan({ ...f.action, ref: b.item.ref }));
    await assert.rejects(f.plan({ ...f.action, target: b.item.address }), /独立/);
    await f.sign(await f.plan());
    await assert.rejects(f.plan(other), /nonce/);
    f.receipts.set(f.sent[0]!.txid, receipt('42000000000000'));
    const records = await f.run({ kind: 'evmHistory' });
    assert.ok(records.kind === 'evmRecords');
    await f.check(records.records[0]!.id);
    f.rpc.feeNonce++;
    const second = await f.plan(other);
    assert.equal(second.scope.binding.merchant_id, '8');
    assert.equal(second.source, b.item.address);
    await f.register(4, '9', 'user:91');
    await assert.rejects(f.sign(second), /保管方/);
    assert.equal(f.sent.length, 1);
});

async function confirmedFunding(t: TestContext, limits: { allowTopUp?: boolean; maxFunding?: string; maxCost?: string }) {
    t.mock.timers.enable({ apis: ['Date'], now: Date.now() });
    const f = await fixture(t, true, false, 6 * 3_600_000);
    const fund = await f.plan({ ...f.action, ...limits });
    await f.sign(fund);
    t.mock.timers.tick(60_000);
    f.receipts.set(f.sent[0]!.txid, receipt('42000000000000'));
    await f.check(fund.id);
    f.rpc.sourceWei = fund.units;
    f.rpc.feeNonce++;
    f.rpc.maxFeePerGas = '11000000000';
    return { ...f, next: { kind: 'evmNext', id: fund.id, nodeUrl } as const };
}

test('a single opt-in top-up waits an hour from confirmation and preserves its nonce, recovery and refund history', async t => {
    const f = await confirmedFunding(t, { allowTopUp: true });
    t.mock.timers.tick(3_599_999);
    await assert.rejects(f.plan(f.next), ResourceWait);
    t.mock.timers.tick(1);
    f.restart();
    const gap = await f.plan(f.next);
    assert.equal(gap.step, 'fund');
    assert.equal(gap.allowTopUp, true);
    assert.equal(gap.funded, '900000000000000');
    assert.equal(gap.spent, '42000000000000');
    assert.equal(gap.units, '90000000000000');
    assert.equal(gap.nonce, 6);
    f.state.timeout = true;
    await f.sign(gap);
    f.restart();
    await assert.rejects(f.plan(f.next));
    await assert.rejects(f.plan({ ...f.next, id: gap.id }), /确认/);
    f.state.timeout = false;
    f.state.replayAfterPriceDrop = true;
    await f.sign(await f.plan({ kind: 'evmRetry', id: gap.id, nodeUrl }));
    f.state.replayAfterPriceDrop = false;
    assert.deepEqual(f.sent[2], f.sent[1]);
    assert.equal(f.state.signed, 2);

    f.receipts.set(f.sent[1]!.txid, receipt('55000000000000'));
    await f.check(gap.id);
    f.rpc.feeNonce++;
    f.rpc.sourceWei = '990000000000000';
    f.rpc.maxFeePerGas = '12000000000';
    t.mock.timers.tick(3_600_000);
    const onward = { ...f.next, id: gap.id };
    await assert.rejects(f.plan(onward), ResourceWait);
    f.rpc.maxFeePerGas = '11000000000';
    const token = await f.plan(onward);
    assert.equal(token.step, 'token');
    assert.equal(token.funded, '990000000000000');
    assert.equal(token.spent, '97000000000000');
    await f.sign(token);
    f.receipts.set(f.sent[3]!.txid, receipt('100000000000000'));
    f.rpc.sourceWei = '890000000000000';
    f.rpc.sourceNonce++;
    f.rpc.tokenUnits = '0';
    f.rpc.gasLimit = 21000;
    const refund = await f.plan({ ...f.next, id: token.id });
    assert.equal(refund.units, '659000000000000');
    assert.equal(refund.spent, '197000000000000');
    await f.sign(refund);

    const data = await f.exportRecords();
    const restored = new SyncStore(':memory:');
    t.after(() => restored.close());
    await restored.importMigration(wallet, data, f.secrets);
    assert.deepEqual(restored.evm.ids(wallet.summary.id), [refund.id, token.id, gap.id, f.next.id]);
    await restored.exportMigration(wallet, f.secrets);
    const changed = structuredClone(data) as { evm: { archive: { intent: { allowTopUp: boolean } } }[] };
    changed.evm[0]!.archive.intent.allowTopUp = false;
    assert.throws(() => restored.inspectMigration(wallet, changed));
});

for (const [name, limits] of [
    ['default denial', {}],
    ['cumulative funding', { allowTopUp: true, maxFunding: '989999999999999' }],
    ['combined gas', { allowTopUp: true, maxCost: '1262999999999999' }],
] as const) {
    test('an ERC20 top-up respects ' + name + ' and never blocks a later affordable transfer', async t => {
        const f = await confirmedFunding(t, limits);
        t.mock.timers.tick(3_600_000);
        await assert.rejects(f.plan(f.next), ResourceWait);
        await assert.rejects(f.plan({ ...f.next, allowTopUp: true } as EvmAction));
        assert.equal(f.sent.length, 1);
        f.rpc.maxFeePerGas = '10000000000';
        assert.equal((await f.plan(f.next)).step, 'token');
    });
}

test('funding is capped and a smaller gap, revoked permission or changed proof stops publication', async t => {
    const f = await fixture(t);
    await assert.rejects(f.plan({ ...f.action, maxFunding: '0' }), /上限/);
    await assert.rejects(f.plan({ ...f.action, maxCost: '1' }), /预算/);
    f.rpc.sourceWei = '200000000000000';
    const plan = await f.plan();
    assert.equal(plan.units, '700000000000000');
    f.state.afterSign = () => { f.rpc.gasLimit--; };
    await assert.rejects(f.sign(plan), /变化/);
    const retry = await f.plan();
    f.state.afterSign = () => { f.state.allowed = false; };
    await assert.rejects(f.sign(retry), /拒绝/);
    f.state.allowed = true;
    f.state.afterSign = () => { f.state.blockHash = '0x' + hash('reorg'); };
    await assert.rejects(f.sign(await f.plan()), /区块/);
    assert.equal(f.occupied(), false);
    assert.equal(f.sent.length, 0);
});

test('new-address funding signs the estimated gas within the original funding and total fee budgets', async t => {
    const f = await fixture(t);
    f.rpc.fundingGasLimit = 207391;
    await assert.rejects(f.plan({ ...f.action, maxCost: '2000000000000000' }), ResourceWait);
    await assert.rejects(f.plan({ ...f.action, maxFunding: '899999999999999' }), /上限/);
    const plan = await f.plan();
    assert.equal(plan.gasLimit, 207391);
    assert.equal(plan.units, '900000000000000');
    f.rpc.fundingGasLimit++;
    await assert.rejects(f.sign(plan), /变化/);
    assert.equal(f.sent.length, 0);
    await f.sign(await f.plan());
    assert.equal(Transaction.from(f.sent[0]!.raw).gasLimit, 207392n);
});

test('manual Sepolia recheck can confirm a stored native log conflict without signing again', async t => {
    const f = await fixture(t, false);
    const plan = await f.plan();
    await f.sign(plan);
    const { txid } = f.sent[0]!;
    f.receipts.set(txid, { state: 'conflict' });
    assert.equal((await f.check(plan.id)).state, 'conflict');
    f.restart();
    f.receipts.set(txid, receipt('42000000000000'));
    assert.equal((await f.check(plan.id)).state, 'conflict');
    f.receipts.set(txid, { ...receipt('42000000000000'), reconciledNativeLog: true });
    assert.equal((await f.check(plan.id)).state, 'confirmed');
    f.restart();
    assert.equal((await f.check(plan.id)).state, 'confirmed');
    assert.equal(f.sent.length, 1);
    assert.equal(f.state.signed, 1);
});

test('a reverted token transfer is charged actual Gas, never reported as success or retried', async t => {
    const f = await fixture(t);
    f.rpc.sourceWei = '900000000000000';
    const plan = await f.plan();
    assert.equal(plan.step, 'token');
    await f.sign(plan);
    f.receipts.set(f.sent[0]!.txid, receipt('85000000000000', true));
    const failed = await f.check(plan.id);
    assert.equal(failed.state, 'failed');
    assert.equal(failed.fee, '85000000000000');
    assert.equal(failed.next, null);
    await assert.rejects(f.plan());
    await assert.rejects(f.plan({ kind: 'evmNext', id: plan.id, nodeUrl }));
    assert.equal(f.sent.length, 1);
});

test('manual approval is single use, bound to the recipient and cancelled by locking the wallet', async t => {
    const f = await fixture(t);
    const plan = await f.plan();
    await assert.rejects(f.run({ kind: 'evmConfirm', id: plan.id, password, passphrase: setup.passphrase, target: f.item.address }));
    await assert.rejects(f.sign(plan), /失效/);
    f.state.approve = false;
    assert.equal((await f.sign(await f.plan())).kind, 'cancelled');
    const pending = await f.plan();
    f.lock();
    await assert.rejects(f.sign(pending), /失效/);
    assert.equal(f.state.signed, 0);
});
test('ERC20 refuses a fee account reserved by a different channel even before the first top-up', async t => {
    const f = await fixture(t);
    f.state.payerAllowed = false;
    await assert.rejects(f.plan());
    assert.equal(f.state.signed, 0);
    assert.equal(f.sent.length, 0);
});

for (const token of [true, false]) {
    test((token ? 'ERC20 top-up' : 'ETH') + ' holds the nonce if assignment changes during final node check', async t => {
        const f = await fixture(t, token);
        f.state.beforeSend = () => { f.state.allowed = false; };
        const result = await f.sign(await f.plan());
        assert.ok(result.kind === 'evmRecords' && result.warning?.includes('本次未发送'));
        assert.equal(result.records[0]?.state, 'unknown');
        assert.equal(f.sent.length, 0);
        f.restart();
        assert.equal(f.occupied(), true);
    });
}
