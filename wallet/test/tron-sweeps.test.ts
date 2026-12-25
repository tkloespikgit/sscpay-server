import { test, type TestContext } from 'node:test';
import assert from 'node:assert/strict';
import { randomBytes } from 'node:crypto';
import { mkdtemp, rm } from 'node:fs/promises';
import { DatabaseSync } from 'node:sqlite';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { shastaGenesis } from '../src/core/tron.js';
import type { TronAction, TronPreview, Scope } from '../src/contracts.js';
import { encryptBackup } from '../src/core/backup.js';
import { AutoEngine } from '../src/core/auto-engine.js';
import { autoGrant, autoSign } from '../src/core/auto-grant.js';
import { makePolicy } from '../src/core/auto-policy.js';
import { activateMainnet, clearMainnet, tronMainnetGenesis } from '../src/core/mainnet.js';
import { contracts } from '../src/core/payment-config.js';
import { custodian } from '../src/core/sweep-journal.js';
import { ResourceWait } from '../src/core/sweep-errors.js';
import type { TronBudget, TronNode, TronSigned, TronSnapshot, TronStatus } from '../src/core/tron.js';
import { tronMaxCost, tronMaxDelegate } from '../src/core/tron-defaults.js';
import { signTron } from '../src/core/tron-sign.js';
import { TronSweeps } from '../src/core/tron-sweeps.js';
import { derivePublicAddress } from '../src/core/hd.js';
import { deviceKey, hash, type Binding, type Item, type Transport } from '../src/core/sync-protocol.js';
import { scopeId, SyncStore } from '../src/core/sync-store.js';
import { WalletSync, type SecretStorage } from '../src/core/sync.js';
import { feeAccounts, newDraft } from '../src/core/wallet.js';

const setup = { name: '本地测试', environment: 'testnet', passphrase: 'test-passphrase' } as const;
const wallet = newDraft(setup);
const target = newDraft(setup).branches[4]!.addresses[0]!;
const password = 'secret test fixture';
const testBackup = await encryptBackup(wallet.payload, password);
const nodeUrl = 'https://rpc.example.test';
const origin = 'https://pay.example.test';
const testContract = newDraft(setup).branches[4]!.addresses[1]!;
const receipt = (fee: string, failed = false): TronStatus => ({
    state: failed ? 'failed' : 'confirmed', confirmations: 96, height: 72, blockHash: '0000000000000048' + hash(fee).slice(16), fee, energyUsed: 50000, netUsed: 340,
});

async function fixture(t: TestContext, mainnet = false, automatic = false, settings: Partial<TronBudget> = {}) {
    const active = mainnet ? newDraft({ ...setup, environment: 'mainnet' }) : wallet;
    const encrypted = mainnet ? await encryptBackup(active.payload, password) : testBackup;
    const payer = feeAccounts(active).tronFeeAddress;
    const contract = mainnet ? contracts('mainnet').tron : testContract;
    const genesis = mainnet ? tronMainnetGenesis : shastaGenesis;
    if (mainnet) t.after(() => clearMainnet());
    const dir = await mkdtemp(join(tmpdir(), 'sscpay-tron-'));
    const path = join(dir, 'tron.sqlite');
    let store = new SyncStore(path);
    t.after(async () => { store.close(); await rm(dir, { force: true, recursive: true }); });
    const branch = active.branches[4]!;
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
    const key = deviceKey();
    const register = async (index = 2, merchant = '7', owner = 'user:42', lifetime = 3600000) => {
        const binding: Binding = {
            ref: hash(owner + merchant), owner, merchant_id: mainnet && owner.startsWith('user:') ? 'channel' : merchant, method_id: '22', version: 1,
            asset: branch.asset, network: branch.network, script: branch.script, environment: active.summary.environment,
            source_fingerprint: branch.fingerprint, path: branch.path, contract_address: contract,
        };
        const id = scopeId(active, origin, binding, false);
        const scope = { id, binding, offline: false, origin, timestamp: mainnet ? null : new Date(Date.now() + lifetime).toISOString() };
        const item: Item = {
            ...(binding.merchant_id === 'channel' ? { merchant_id: merchant, assignment_id: '45' } : {}),
            index, ref: hash('item' + index), request_ref: hash('req' + index), address: derivePublicAddress(branch, index),
            credited: true, review: false, status: 'credited', version: 1,
            evidence: [{ tx_hash: hash('tx' + index), position: 'log:7', units: '98000001' }],
        };
        const credential = { id, key, expires: scope.timestamp, token: hash(id) };
        const device = mainnet && !store.mainnetDevice(active, scope)
            ? await secrets.seal(JSON.stringify({ id: active.summary.id, owner: custodian(scope), key })) : undefined;
        store.register(active, scope, await secrets.seal(JSON.stringify(credential)), [], device);
        store.commit(id, [item], { reset: true, more: false, cursor: hash(id) });
        issued.set('Bearer ' + credential.token, { scope, item });
        return { scope, item };
    };
    const { scope, item } = await register();
    const state = { allowed: true, payerAllowed: true, beforePost: () => {}, timeout: false, signed: 0, approve: true, afterSign: () => {},
        blockHash: '000000000000001f' + hash('block').slice(16), minimum: 3, checks: 0 };
    const rpc: TronSnapshot = {
        block: { height: 70, hash: '0000000000000046' + 'a'.repeat(48), timestamp: Date.now() - 50000 },
        source: { active: true, sun: '0', energy: 0, bandwidth: 0, freeBandwidth: 600 },
        payer: { active: true, sun: '90000000', energy: 0, bandwidth: 0, freeBandwidth: 600 },
        tokenUnits: '98000001', energyRequired: 60000, energyPrice: 100, bandwidthPrice: 1000,
        activationFee: 1000000, activationBandwidthFee: 100000, activationBandwidthRate: 1,
        maxFeeLimit: '15000000000', delegatableSun: '0', delegatedSun: '0',
        totalEnergyLimit: '80000000000', totalEnergyWeight: '2000000000',
    };
    const transport: Transport = async req => {
        const current = issued.get(req.headers.Authorization!)!;
        const binding = current.scope.binding;
        if (req.path.endsWith('/bindings')) return { status: 200, json: JSON.stringify({ bindings: [binding] }) };
        const key = req.path.split('destination_key=')[1];
        assert.ok([target, payer].map(addr => hash(branch.network + ':' + addr)).includes(key!));
        assert.ok(!JSON.stringify(req).includes(target));
        assert.ok(req.path.startsWith('/wallet/v1/sweep-check/' + current.item.ref + '?'));
        assert.equal(req.path.includes('?automatic=1&'), automatic);
        state.checks++;
        const proofs = current.item.evidence.map(({ tx_hash, position }) => ({ tx_hash, position, height: 31, block_hash: state.blockHash }));
        return { status: state.allowed && (state.payerAllowed || key !== hash(branch.network + ':' + payer)) ? 200 : 422,
            json: JSON.stringify({ binding, item: current.item, token_contract: contract,
                minimum_confirmations: state.minimum, genesis_hash: genesis, proofs }) };
    };
    const sent: TronSigned[] = [];
    const receipts = new Map<string, TronStatus>();
    const node: TronNode = {
        async inspect() { return structuredClone(rpc); },
        async broadcast(signed, _, beforeSend, intent, auto) {
            state.beforePost();
            await beforeSend();
            assert.equal(intent.genesis, genesis);
            assert.equal(intent.contract, contract);
            assert.equal(auto, automatic);
            if (mainnet) assert.ok(intent.minimum >= 20);
            assert.ok(store.tron.ids(active.summary.id).length);
            sent.push(signed);
            if (state.timeout) throw new Error('lost response');
        },
        async status(_, signed) { return receipts.get(signed.txid) ?? { state: 'unknown' }; },
    };
    const limits = { maxCost: '40000000', maxFunding: '20000000', maxDelegate: '1000000000', ...settings };
    const makeGrant = async () => {
        activateMainnet(scope, { auto: true, fund: true, delegate: true, bandwidth: !!settings.maxBandwidth });
        const policy = makePolicy(active, scope, { ...limits, nodeUrl, target, minimum: '1', maxAmount: '100000000',
            dailyAmount: '500000000', dailyCost: '100000000', dailyFunding: '100000000', nativePrice: '100000',
            maxFeeBps: 500, maxRate: 0, confirmations: 20, intervalMinutes: 5, durationMinutes: 30 });
        const key = randomBytes(32);
        t.after(() => { key.fill(0); });
        const { sealed } = await autoGrant({ kind: 'autoGrant', key: Buffer.from(key), policy, backup: Buffer.from(encrypted),
            password, passphrase: setup.passphrase });
        return { policy, key, sealed };
    };
    const grant = automatic ? await makeGrant() : null;
    const engine = () => new AutoEngine(store, secrets, new WalletSync(store, secrets, async () => undefined, transport),
        { tron: () => node });
    const create = () => {
        const sync = new WalletSync(store, secrets, async () => undefined, transport);
        return new TronSweeps(store, secrets, automatic ? sync.forAutomation() : sync,
            async () => state.approve, async request => {
                state.signed++;
                const signed = grant ? await autoSign({ kind: 'autoSign', key: Buffer.from(grant.key),
                    policy: grant.policy, sealed: grant.sealed, request }) : await signTron(request);
                assert.ok('rawData' in signed);
                state.afterSign();
                return signed;
            }, () => node, grant ? { version: grant.policy.version, confirmations: grant.policy.confirmations, guard() {} } : undefined);
    };
    let service = create();
    const run = (a: TronAction) => service.execute(active, automatic ? Buffer.alloc(0) : encrypted, a);
    const action = { kind: 'tronPlan', id: scope.id, ref: item.ref, nodeUrl, target, ...limits } as const;
    const plan = async (a: TronAction = action) => {
        const result = await run(a);
        assert.ok(result.kind === 'tronPreview');
        return result.plan;
    };
    const sign = (p: TronPreview) => run({ kind: 'tronConfirm', id: p.id, target,
        password: automatic ? '' : password, passphrase: automatic ? '' : setup.passphrase });
    const check = async (id: string) => {
        const result = await run({ kind: 'tronCheck', id, nodeUrl });
        assert.ok(result.kind === 'tronRecords');
        return result.records.find(r => r.id === id)!;
    };
    const settle = async (p: TronPreview, fee = '0', failed = false) => {
        const result = await sign(p);
        assert.ok(result.kind === 'tronRecords');
        assert.equal(result.records[0]!.state, 'pending');
        receipts.set(sent.at(-1)!.txid, receipt(fee, failed));
        return check(p.id);
    };
    return { plan, sign, settle, check, register, action, run, sent, receipts, rpc, state, item, path, scope, payer, engine, grant, active,
        dashboard: () => store.dashboard.read(store, active, branch, secrets, new AbortController().signal),
        occupied: () => store.page(active, scope, 0).rows[0]?.reserved,
        restart() { service.lock(); store.close(); store = new SyncStore(path); service = create(); },
        remove() { store.remove(active, scope.id); }, lock() { service.lock(); } };
}
const next = (id: string) => ({ kind: 'tronNext', id, nodeUrl } as const);
const cleanup = (id: string) => ({ kind: 'tronCleanup', id, nodeUrl } as const);

async function completeCycle(f: Awaited<ReturnType<typeof fixture>>) {
    const { source } = f.rpc;
    source.active = false;
    source.freeBandwidth = 0;
    f.rpc.delegatableSun = '1300000000';
    const activate = await f.plan();
    assert.equal(activate.step, 'activate');
    assert.equal(activate.units, '1');
    assert.equal(activate.cost, '1100000');
    assert.equal(activate.from, f.payer);
    assert.equal((await f.settle(activate, activate.cost)).next, true);
    f.restart();
    assert.equal(f.occupied(), true);
    await assert.rejects(f.plan(), /已签名/);
    source.active = true;
    source.sun = '1';
    source.freeBandwidth = 600;
    const delegate = await f.plan(next(activate.id));
    assert.equal(delegate.step, 'delegate');
    assert.equal(delegate.units, '1000000000');
    assert.equal(delegate.to, f.item.address);
    await f.settle(delegate);
    const waiting = await f.dashboard();
    assert.equal(waiting.pendingCount, 0);
    assert.equal(waiting.inFlightCount, 0);
    assert.match(waiting.rows[0]!.reason, /资源委托/);
    f.rpc.delegatedSun = delegate.units;
    source.energy = 40000;
    const fund = await f.plan(next(delegate.id));
    assert.equal(fund.step, 'fund');
    assert.equal(fund.units, '3199999');
    assert.equal(fund.funded, '1');
    await f.settle(fund);
    source.sun = '3200000';
    source.energy--;
    await assert.rejects(f.plan(next(fund.id)), /仍不足/);
    source.energy++;
    const token = await f.plan(next(fund.id));
    assert.equal(token.feeLimit, '7200000');
    assert.equal(token.cost, '3200000');
    assert.equal(token.from, f.item.address);
    assert.equal(token.to, target);
    assert.equal(token.units, '98000001');
    const confirmed = await f.settle(token, '2000000');
    assert.equal(confirmed.cleanup, true);
    assert.equal(confirmed.next, false);
    const received = await f.dashboard();
    assert.equal(received.last?.units, '98000001');
    assert.equal(received.pendingUnits, '0');
    assert.equal(received.reports.all.fee, '3100000');
    source.sun = '1200000';
    f.rpc.tokenUnits = '0';
    f.rpc.delegatedSun = '2000000000';
    await assert.rejects(f.plan(cleanup(token.id)), /其他委托/);
    f.rpc.delegatedSun = delegate.units;
    const reclaim = await f.plan(cleanup(token.id));
    assert.equal(reclaim.step, 'reclaim');
    assert.equal(reclaim.units, delegate.units);
    assert.equal(reclaim.spent, '3100000');
    await f.settle(reclaim);
    f.rpc.delegatedSun = '0';
    source.sun = '1200001';
    await assert.rejects(f.plan(cleanup(reclaim.id)), /余额/);
    source.sun = '1200000';
    const refund = await f.plan(cleanup(reclaim.id));
    assert.equal(refund.step, 'refund');
    assert.equal(refund.units, '1200000');
    assert.equal(refund.to, f.payer);
    const last = await f.settle(refund);
    assert.ok(!last.next && !last.cleanup && !last.retry);
    await assert.rejects(f.plan(next(refund.id)));
    await assert.rejects(f.plan(cleanup(token.id)));
    assert.equal(f.sent.length, 6);
    assert.deepEqual((await f.dashboard()).last, received.last);
}

test('Shasta activation, partial delegation, one shortfall payment, USDT, undelegation and attributable change', async t => {
    await completeCycle(await fixture(t));
});

test('mainnet runs all six legs with the isolated automatic grant and a simulated TRON node', async t => {
    const f = await fixture(t, true, true);
    assert.notEqual(f.payer, wallet.tronFeeAddress);
    await completeCycle(f);
    assert.equal(f.state.signed, 6);
});

const resourceOnly = { allowCreate: true, maxFunding: '0', waitForResources: true, maxDelegate: '1800000000', maxBandwidth: '1000000' };

function dualResources(snapshot: TronSnapshot) {
    snapshot.source.freeBandwidth = 0;
    snapshot.totalNetLimit = '10000000000';
    snapshot.totalNetWeight = '10000000';
    snapshot.delegatableBandwidthSun = '1000000';
    snapshot.delegatedBandwidthSun = '0';
    snapshot.delegatableSun = '1800000000';
}

test('default AutoEngine waits for the payer, reserves both leases before activation and recovers both resources', async t => {
    const f = await fixture(t, true, true, { ...resourceOnly, maxCost: tronMaxCost,
        maxDelegate: tronMaxDelegate, maxBandwidth: tronMaxDelegate });
    const { policy, key, sealed } = f.grant!;
    const engine = f.engine();
    const signal = new AbortController().signal;
    let prior: string | null = null;
    const prepare = () => engine.prepare(f.active, policy, f.item.ref, prior, signal);
    const step = async (name: string, expected: 'next' | 'cleanup' | null) => {
        const { quote, confirm } = await prepare();
        assert.equal(quote.step, name);
        await confirm(request => autoSign({ kind: 'autoSign', key: Buffer.from(key), policy, sealed, request }), () => {});
        const txid = f.sent.at(-1)!.txid;
        f.receipts.set(txid, receipt(quote.cost));
        const status = await engine.observe(f.active, policy, f.item.ref, quote.id, signal);
        assert.equal(status.state, 'confirmed');
        assert.equal(status.next, expected);
        prior = quote.id;
        return quote.units;
    };
    const { source, payer } = f.rpc;
    dualResources(f.rpc);
    source.active = false;
    f.rpc.energyRequired = 0;
    f.rpc.newAccountFreeBandwidth = 0;
    payer.active = false;
    payer.freeBandwidth = 0;
    payer.sun = '0';
    await assert.rejects(prepare(), ResourceWait);
    payer.active = true;
    payer.sun = '10000000';
    f.rpc.totalEnergyWeight = '8000000000';
    await assert.rejects(prepare(), error => error instanceof ResourceWait && /15600 TRX.*上限 10000 TRX/.test(error.message));
    f.rpc.totalEnergyWeight = '2000000000';
    f.rpc.delegatableSun = '3899999999'; // Just below the 156,000 energy preflight at 40 energy per TRX.
    await assert.rejects(prepare(), ResourceWait);
    f.rpc.delegatableSun = '3900000000';
    f.rpc.delegatableBandwidthSun = '0';
    await assert.rejects(prepare(), ResourceWait);
    f.rpc.delegatableBandwidthSun = '1000000';
    payer.sun = '1200000';
    await assert.rejects(prepare(), ResourceWait);
    payer.sun = '10000000';
    f.rpc.bandwidthPrice = 3000;
    await assert.rejects(prepare(), ResourceWait);
    assert.equal(f.sent.length, 0);
    assert.equal(f.occupied(), false);
    f.rpc.bandwidthPrice = 1000;
    assert.equal(await step('create', 'next'), '0');
    source.active = true;
    delete f.rpc.newAccountFreeBandwidth;
    await assert.rejects(prepare(), /账户、资源或预算无效/);
    f.rpc.energyRequired = 60000;
    f.rpc.delegatableSun = '0';
    await assert.rejects(prepare(), ResourceWait);
    assert.equal(f.sent.length, 1);
    f.rpc.delegatableSun = '1800000000';
    f.rpc.delegatedSun = await step('delegate', 'next');
    assert.equal(f.rpc.delegatedSun, '1800000000');
    source.energy = 72000;
    f.rpc.delegatedBandwidthSun = await step('delegateBandwidth', 'next');
    source.bandwidth = 1000;
    assert.equal(await step('token', 'cleanup'), '98000001');
    f.rpc.tokenUnits = '0';
    assert.equal(await step('reclaimBandwidth', 'cleanup'), f.rpc.delegatedBandwidthSun);
    f.rpc.delegatedBandwidthSun = '0';
    assert.equal(await step('reclaim', null), f.rpc.delegatedSun);
    assert.equal(f.sent.length, 6);
});

test('a missing-owner estimate cannot silently replace a successful preflight after preview', async t => {
    const f = await fixture(t, false, false, { ...resourceOnly, maxCost: tronMaxCost, maxDelegate: tronMaxDelegate });
    dualResources(f.rpc);
    f.rpc.source.active = false;
    f.rpc.newAccountFreeBandwidth = 600;
    f.rpc.delegatableSun = '3900000000';
    const measured = await f.plan();
    assert.equal(measured.step, 'create');
    f.rpc.energyRequired = 0;
    await assert.rejects(f.sign(measured), /变化/);
    const estimated = await f.plan();
    assert.equal(estimated.step, 'create');
    assert.equal(estimated.energyRequired, 0);
    f.rpc.energyRequired = 60000;
    await assert.rejects(f.sign(estimated), /变化/);
    assert.equal(f.state.signed, 0);
    assert.equal(f.occupied(), false);
});

for (const failed of [false, true]) {
    test('TRON creates the source without dust, then releases both resource leases after ' +
        (failed ? 'a failed manual transfer' : 'a confirmed automatic transfer'), async t => {
        const f = await fixture(t, true, !failed, resourceOnly);
        if (failed) activateMainnet(f.scope, { auto: false, fund: true, delegate: true, bandwidth: true });
        const { source } = f.rpc;
        dualResources(f.rpc);
        source.active = false;
        const create = await f.plan();
        assert.equal(create.step, 'create');
        assert.equal(create.units, '0');
        assert.equal(create.cost, '1100000');
        assert.ok((await f.settle(create, create.cost)).next);
        source.active = true;
        const energy = await f.plan(next(create.id));
        assert.equal(energy.step, 'delegate');
        assert.equal(energy.units, '1800000000');
        assert.equal(energy.funded, '0');
        await f.settle(energy);
        source.energy = 72000;
        f.rpc.delegatedSun = energy.units;
        const net = await f.plan(next(energy.id));
        assert.equal(net.step, 'delegateBandwidth');
        assert.equal(net.units, '1000000');
        await f.settle(net);
        f.restart();
        await assert.rejects(f.plan(next(net.id)), /其他委托/);
        f.rpc.delegatedBandwidthSun = net.units;
        source.bandwidth = 1000;
        const token = await f.plan(next(net.id));
        assert.equal(token.step, 'token');
        assert.equal(token.cost, '0');
        assert.equal(token.delegatedBandwidth, net.units);
        assert.equal(token.sourceSun, '0');
        const settled = await f.settle(token, '0', failed);
        assert.equal(settled.cleanup, true);
        assert.equal(settled.next, false);
        if (!failed) f.rpc.tokenUnits = '0';
        const releaseNet = await f.plan(cleanup(token.id));
        assert.equal(releaseNet.step, 'reclaimBandwidth');
        assert.equal(releaseNet.units, net.units);
        assert.ok((await f.settle(releaseNet)).cleanup);
        f.rpc.delegatedBandwidthSun = '0';
        const releaseEnergy = await f.plan(cleanup(releaseNet.id));
        assert.equal(releaseEnergy.step, 'reclaim');
        assert.equal(releaseEnergy.units, energy.units);
        assert.equal((await f.settle(releaseEnergy)).cleanup, false);
        assert.equal(f.state.signed, 6);
    });
}

test('bandwidth delegation is authorized independently and preserves enough TRX to unwind both leases', async t => {
    const f = await fixture(t, true, false, resourceOnly);
    dualResources(f.rpc);
    activateMainnet(f.scope, { auto: false, fund: false, delegate: true });
    f.rpc.source.active = false;
    await assert.rejects(f.plan(), /未授权/);
    f.rpc.source.active = true;
    f.rpc.source.energy = 72000;
    await assert.rejects(f.plan(), /未授权/);
    activateMainnet(f.scope, { auto: false, fund: false, delegate: true, bandwidth: true });
    const net = await f.plan();
    assert.equal(net.step, 'delegateBandwidth');
    activateMainnet(f.scope, { auto: false, fund: false, delegate: true });
    await assert.rejects(f.sign(net), /未授权/);
    assert.equal(f.state.signed, 0);
    activateMainnet(f.scope, { auto: false, fund: false, delegate: true, bandwidth: true });
    f.rpc.source.energy = 0;
    const energy = await f.plan();
    await f.settle(energy);
    f.rpc.delegatedSun = energy.units;
    f.rpc.source.energy = 72000;
    f.rpc.payer.sun = '700000';
    await assert.rejects(f.plan(next(energy.id)), /撤回/);
    assert.equal((await f.plan(cleanup(energy.id))).step, 'reclaim');
});

test('resource-only sweeps wait without burning an existing balance or leasing insufficient resources', async t => {
    const f = await fixture(t, false, false, resourceOnly);
    dualResources(f.rpc);
    f.rpc.source.sun = '10000000';
    f.rpc.source.freeBandwidth = 250;
    f.rpc.source.bandwidth = 250;
    f.rpc.delegatableBandwidthSun = '0';
    await assert.rejects(f.plan(), ResourceWait);
    f.rpc.delegatableBandwidthSun = '1000000';
    f.rpc.delegatableSun = '1799000000';
    await assert.rejects(f.plan(), ResourceWait);
    f.rpc.source.energy = 72000;
    assert.equal((await f.plan()).step, 'delegateBandwidth');
    f.rpc.source.freeBandwidth = 600;
    assert.equal((await f.plan()).step, 'token');
    for (const maxBandwidth of ['10000000001', '999999', '-1']) {
        await assert.rejects(f.plan({ ...f.action, maxBandwidth }));
    }
    assert.equal(f.state.signed, 0);
});

test('insufficient bandwidth can use one authorized shortfall payment or wait for resources', async t => {
    const f = await fixture(t);
    dualResources(f.rpc);
    f.rpc.source.energy = 72000;
    f.rpc.totalNetWeight = f.rpc.totalNetLimit!;
    const action = { ...f.action, maxBandwidth: '1000000' };
    await assert.rejects(f.plan({ ...action, maxFunding: '0' }), ResourceWait);
    const fund = await f.plan(action);
    assert.equal(fund.step, 'fund');
    await f.settle(fund);
    f.rpc.source.sun = fund.units;
    f.rpc.bandwidthPrice++;
    await assert.rejects(f.plan(next(fund.id)), ResourceWait);
    f.rpc.source.freeBandwidth = 600;
    assert.equal((await f.plan(next(fund.id))).step, 'token');
    assert.equal(f.state.signed, 1);
});

test('a costly bandwidth lease falls back to an affordable transfer only if resource-only mode is off', async t => {
    const f = await fixture(t);
    dualResources(f.rpc);
    f.rpc.source.energy = 72000;
    f.rpc.source.sun = '500000';
    const action = { ...f.action, maxBandwidth: '1000000', maxCost: '500000' };
    await assert.rejects(f.plan({ ...action, waitForResources: true }), ResourceWait);
    const token = await f.plan({ ...action, waitForResources: false });
    assert.equal(token.step, 'token');
    assert.equal(token.cost, String(token.bandwidthRequired * f.rpc.bandwidthPrice));
});

test('mainnet manual signing checks funding, delegation and live approval independently', async t => {
    const f = await fixture(t, true);
    assert.deepEqual(await f.run({ kind: 'tronFeeAddress' }), { kind: 'tronFeeAddress', address: f.payer });
    await assert.rejects(f.plan(), /未授权/);
    activateMainnet(f.scope, { auto: false, delegate: false, fund: false });
    await assert.rejects(f.plan(), /未授权/);
    f.rpc.delegatableSun = '100000000';
    activateMainnet(f.scope, { auto: false, delegate: false, fund: true });
    await assert.rejects(f.plan(), /未授权/);
    f.rpc.delegatableSun = '0';
    const plan = await f.plan();
    assert.equal(plan.step, 'fund');
    clearMainnet();
    await assert.rejects(f.sign(plan), /未授权/);
    assert.equal(f.state.signed, 0);
    activateMainnet(f.scope, { auto: false, delegate: false, fund: true });
    f.state.beforePost = () => clearMainnet();
    const result = await f.sign(await f.plan());
    assert.ok(result.kind === 'tronRecords');
    assert.equal(result.records[0]!.state, 'unknown');
    assert.equal(f.state.signed, 1);
    assert.equal(f.sent.length, 0);
    assert.equal(f.occupied(), true);
    await assert.rejects(f.register(9, '8', 'merchant:8'), /其他站点或保管方/);
});

test('no double-funding after lost POST, same bytes on replay, block reorg is sticky even after restart', async t => {
    const f = await fixture(t);
    f.state.timeout = true;
    const fund = await f.plan();
    const result = await f.sign(fund);
    assert.ok(result.kind === 'tronRecords' && result.warning && result.records[0]?.retry);
    assert.ok(!JSON.stringify(result).includes(f.sent[0]!.raw));
    f.restart();
    await assert.rejects(f.plan(next(fund.id)));
    f.state.timeout = false;
    const retry = await f.plan({ kind: 'tronRetry', nodeUrl, id: fund.id });
    assert.equal(retry.replay, f.sent[0]!.txid);
    await f.sign(retry);
    assert.deepEqual(f.sent[0], f.sent[1]);
    assert.equal(f.state.signed, 1);
    f.receipts.set(retry.replay!, receipt('0'));
    assert.equal((await f.check(fund.id)).state, 'confirmed');
    f.rpc.source.sun = fund.units;
    const token = await f.plan(next(fund.id));
    f.receipts.clear();
    await assert.rejects(f.sign(token), /冲突/);
    f.restart();
    f.receipts.set(retry.replay!, receipt('0'));
    assert.equal((await f.check(fund.id)).state, 'conflict');
    await assert.rejects(f.plan(next(fund.id)));
    assert.equal(f.state.signed, 1);
});

test('expired attempts require explicit replacement and a second proof of expiry; no funding is counted twice', async t => {
    const f = await fixture(t);
    const p = await f.plan();
    await f.sign(p);
    const old = f.sent[0]!.txid;
    f.receipts.set(old, { state: 'expired' });
    await assert.rejects(f.check(p.id));
    t.mock.timers.enable({ apis: ['Date'], now: p.expiration + 61000 });
    f.rpc.block.timestamp = Date.now() - 55000;
    const expired = await f.check(p.id);
    assert.ok(expired.next && !expired.retry);
    const rebuilt = await f.plan(next(p.id));
    assert.equal(rebuilt.replaces, old);
    assert.equal(rebuilt.funded, '0');
    assert.equal(rebuilt.units, p.units);
    f.receipts.set(old, receipt('0'));
    await assert.rejects(f.sign(rebuilt), /冲突/);
    assert.equal(f.sent.length, 1);
});

test('receipt, fee account and custodian are pinned across merchants, agent and platform operator', async t => {
    const f = await fixture(t);
    const b = await f.register(3, '8');
    const other = { ...f.action, id: b.scope.id, ref: b.item.ref };
    await assert.rejects(f.plan({ ...f.action, ref: b.item.ref }));
    for (const address of [wallet.tronFeeAddress!, b.item.address, testContract, target.toLowerCase()]) {
        await assert.rejects(f.plan({ ...f.action, target: address }), /独立/);
    }
    const p = await f.plan();
    await f.sign(p);
    await assert.rejects(f.plan(other), /未决/);
    f.receipts.set(f.sent[0]!.txid, receipt('0'));
    await f.check(p.id);
    const otherPlan = await f.plan(other);
    assert.equal(otherPlan.scope.binding.merchant_id, '8');
    assert.equal(otherPlan.source, b.item.address);
    await f.register(4, '9', 'user:91');
    await assert.rejects(f.sign(otherPlan), /保管方/);
    await f.register(5, '7', 'merchant:7');
    await assert.rejects(f.plan(next(p.id)), /保管方/);
    assert.equal(f.sent.length, 1);
});

for (const owner of ['merchant:7', 'user:98']) {
    test('removing pairing never frees a prior payer for ' + owner, async t => {
        const f = await fixture(t);
        const fund = await f.plan();
        await f.sign(fund);
        f.remove();
        f.restart();
        f.receipts.set(f.sent[0]!.txid, receipt('0'));
        assert.equal((await f.check(fund.id)).state, 'confirmed');
        const b = await f.register(3, '7', owner);
        await assert.rejects(f.plan({ ...f.action, id: b.scope.id, ref: b.item.ref }), /归属/);
        await assert.rejects(f.plan(next(fund.id)));
    });
}
test('fee, stake and TRX caps are independent; two insufficient bandwidth pools cannot be combined', async t => {
    const f = await fixture(t);
    for (const limits of [{ maxCost: '1' }, { maxFunding: '0' }, { maxDelegate: '1' }, { maxFunding: '100000001' },
        { maxCost: '200000001' }, { maxDelegate: '10000000001' }]) {
        await assert.rejects(f.plan({ ...f.action, ...limits }));
    }
    const { source } = f.rpc;
    source.freeBandwidth = 250;
    source.bandwidth = 250;
    source.sun = '500000';
    f.rpc.delegatableSun = '3000000000';
    const fund = await f.plan({ ...f.action, maxDelegate: '0' });
    assert.equal(fund.step, 'fund');
    const token = await f.plan();
    assert.equal(token.step, 'delegate');
    source.sun = '9000000';
    source.energy = 72000;
    const direct = await f.plan();
    assert.equal(direct.step, 'token');
    assert.equal(direct.cost, String(direct.bandwidthRequired * f.rpc.bandwidthPrice));
    assert.equal(BigInt(fund.units), 7200000n + BigInt(direct.cost) - 500000n);
    source.freeBandwidth = 600;
    await assert.rejects(f.plan({ ...f.action, maxCost: '1' }), /预算/);
    const minimal = await f.plan();
    assert.equal(minimal.cost, '0');
    assert.equal((await f.settle(minimal)).cleanup, false);
    await assert.rejects(f.plan(cleanup(minimal.id)));
});

test('fee changes, altered source, permission revocation and session lock all stop before publication', async t => {
    const f = await fixture(t);
    const first = await f.plan();
    await assert.rejects(f.run({ kind: 'tronConfirm', id: first.id, target: f.item.address, password, passphrase: setup.passphrase }), /总钱包/);
    f.state.approve = false;
    assert.equal((await f.sign(await f.plan())).kind, 'cancelled');
    f.state.approve = true;
    const p = await f.plan();
    f.rpc.tokenUnits = '98000002';
    await assert.rejects(f.sign(p), /余额/);
    assert.equal(f.state.signed, 0);
    f.rpc.tokenUnits = '98000001';
    f.state.afterSign = () => { f.rpc.energyRequired -= 100; };
    await assert.rejects(f.sign(await f.plan()), /变化/);
    f.state.afterSign = () => { f.state.allowed = false; };
    await assert.rejects(f.sign(await f.plan()), /拒绝/);
    f.state.allowed = true;
    f.state.afterSign = () => f.lock();
    await assert.rejects(f.sign(await f.plan()));
    assert.equal(f.sent.length, 0);
    assert.equal(f.occupied(), false);
});

test('failed contract consumes energy fees, permits only return of attributable TRX', async t => {
    const f = await fixture(t);
    const fund = await f.plan();
    await f.settle(fund);
    f.rpc.source.sun = fund.units;
    const token = await f.plan(next(fund.id));
    const failed = await f.settle(token, '7000000', true);
    assert.equal(failed.state, 'failed');
    assert.ok(failed.cleanup && !failed.next);
    await assert.rejects(f.plan(next(token.id)));
    f.rpc.source.sun = '200000';
    f.rpc.source.freeBandwidth = 0;
    await assert.rejects(f.plan(cleanup(token.id)), /经济回收/);
    f.rpc.source.freeBandwidth = 600;
    const refund = await f.plan(cleanup(token.id));
    assert.equal(refund.to, wallet.tronFeeAddress);
    assert.equal(refund.spent, '7000000');
    assert.equal(refund.units, '200000');
    await f.settle(refund);
    assert.equal(f.sent.length, 3);
});

test('operator can stop and reclaim a confirmed delegation before USDT transfer without funding', async t => {
    const f = await fixture(t);
    f.rpc.delegatableSun = '1000000000';
    const delegate = await f.plan();
    const result = await f.settle(delegate);
    assert.ok(result.next && result.cleanup);
    f.rpc.delegatedSun = delegate.units;
    const reclaim = await f.plan(cleanup(delegate.id));
    assert.equal(reclaim.step, 'reclaim');
    const stopped = await f.settle(reclaim);
    assert.ok(!stopped.cleanup && !stopped.next);
    await assert.rejects(f.plan(next(reclaim.id)));
    assert.equal(f.sent.length, 2);
});
test('delegation reserves both the budget and payer balance for later undelegation', async t => {
    const f = await fixture(t);
    f.rpc.payer.freeBandwidth = 0;
    f.rpc.delegatableSun = '1000000000';
    await assert.rejects(f.plan({ ...f.action, maxCost: '400000' }), /预算/);
    f.rpc.payer.sun = '400000';
    await assert.rejects(f.plan(), /撤回/);
    f.rpc.payer.sun = '10000000';
    const delegation = await f.plan({ ...f.action, maxCost: '4000000' });
    assert.equal(delegation.step, 'delegate');
    await f.settle(delegation, delegation.cost);
    f.rpc.source.energy = 40000;
    f.rpc.delegatedSun = delegation.units;
    await assert.rejects(f.plan(next(delegation.id)), /预算/);
    assert.equal((await f.plan(cleanup(delegation.id))).step, 'reclaim');
});
test('server rejects a reserved payer and late revocation stops POST while preserving the signed leg', async t => {
    const f = await fixture(t);
    f.state.payerAllowed = false;
    await assert.rejects(f.plan(), /拒绝/);
    f.state.payerAllowed = true;
    f.state.beforePost = () => { f.state.allowed = false; };
    const result = await f.sign(await f.plan());
    assert.ok(result.kind === 'tronRecords' && result.warning.includes('未发送'));
    assert.equal(result.records[0]?.state, 'unknown');
    assert.equal(f.occupied(), true);
    assert.equal(f.sent.length, 0);
    assert.equal(f.state.signed, 1);
});
test('renewing the exact pairing after an expired top-up counts only the confirmed replacement', async t => {
    const f = await fixture(t);
    const old = await f.plan();
    await f.sign(old);
    const original = f.sent[0]!.txid;
    t.mock.timers.enable({ apis: ['Date'], now: old.expiration + 61000 });
    f.rpc.block.timestamp = Date.now() - 56000;
    f.receipts.set(original, { state: 'expired' });
    f.remove();
    f.restart();
    await f.check(old.id);
    await assert.rejects(f.plan(next(old.id)));
    await f.register();
    const retry = await f.plan(next(old.id));
    assert.equal(retry.replaces, original);
    await f.settle(retry, '100');
    assert.notEqual(original, f.sent[1]!.txid);
    f.rpc.source.sun = retry.units;
    const token = await f.plan(next(retry.id));
    assert.equal(token.step, 'token');
    assert.equal(token.spent, '100');
    assert.equal(token.funded, retry.units);
    await assert.rejects(f.plan(next(old.id)));
});

test('a prior stake alone pins the custodian and keeps the resource address out of sweep destinations', async t => {
    const f = await fixture(t);
    const db = new DatabaseSync(f.path);
    try {
        db.prepare('INSERT INTO tron_stakes(txid,wallet,payer,owner,sealed,status) VALUES(?,?,?,?,?,?)')
            .run(hash('stake'), wallet.summary.id, hash(f.payer), hash('other'), Buffer.from('sealed'), JSON.stringify(receipt('100')));
        await assert.rejects(f.plan(), /另一保管方/);
        db.prepare('UPDATE tron_stakes SET owner=?,payer=?').run(custodian(f.scope), hash(target));
        await assert.rejects(f.plan(), /地址用途冲突/);
        db.prepare('UPDATE tron_stakes SET payer=?').run(hash(f.payer));
        assert.equal((await f.plan()).feeAddress, f.payer);
        assert.equal(f.state.signed, 0);
    } finally {
        db.close();
    }
});

test('a substituted journal target or ciphertext cannot authorize a replacement payment', async t => {
    const f = await fixture(t);
    const p = await f.plan();
    await f.settle(p);
    const db = new DatabaseSync(f.path);
    try {
        db.prepare('UPDATE tron_jobs SET target=?').run(hash(f.item.address));
        await assert.rejects(f.plan(next(p.id)));
        db.prepare('UPDATE tron_jobs SET target=?').run(hash(target));
        db.prepare('UPDATE tron_legs SET sealed=?').run(Buffer.from('missing'));
    } finally {
        db.close();
    }
    f.restart();
    const history = await f.run({ kind: 'tronHistory' });
    assert.ok(history.kind === 'tronRecords' && history.warning && history.records.length === 0);
    assert.equal(f.occupied(), true);
    await assert.rejects(f.plan(), /已签名/);
    await assert.rejects(f.plan(next(p.id)));
    assert.equal(f.sent.length, 1);
});
