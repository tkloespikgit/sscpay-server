import assert from 'node:assert/strict';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { DatabaseSync } from 'node:sqlite';
import { test, type TestContext } from 'node:test';
import { encryptBackup } from '../src/core/backup.js';
import { localSource } from '../src/core/local-source.js';
import { activateMainnet, clearMainnet, tronMainnetGenesis } from '../src/core/mainnet.js';
import type { SecretStorage } from '../src/core/sync.js';
import { custodian } from '../src/core/sweep-journal.js';
import { hash } from '../src/core/sync-protocol.js';
import { SyncStore } from '../src/core/sync-store.js';
import { tronAddressBytes } from '../src/core/tron-codec.js';
import { checkStakeIdle } from '../src/core/tron-stake-journal.js';
import { signStake, TronStake, type StakeAction, type StakePreview, type StakeSignRequest } from '../src/core/tron-stake.js';
import type { TronSigned } from '../src/core/tron.js';
import { feeAccounts, newDraft } from '../src/core/wallet.js';

const wallet = newDraft({ name: '资源专户测试', environment: 'mainnet', passphrase: '' });
const feeAddress = feeAccounts(wallet).tronFeeAddress;
const address = Buffer.from(tronAddressBytes(feeAddress)).toString('hex');
const password = 'local test only';
const backup = await encryptBackup(wallet.payload, password);
const nodeUrl = 'https://rpc.example.test';
const scope = localSource(wallet, { kind: 'scanLocal', fingerprint: wallet.branches[4]!.fingerprint, first: 2,
    last: 2, nodeUrl, contractAddress: '' });
const grants = { auto: true, fund: true, delegate: true, bandwidth: true };
const action = { kind: 'tronStakePlan', id: scope.id, step: 'stake', resource: 'energy', units: '1000000',
    nodeUrl, maxCost: '1000000' } as const;

async function fixture(t: TestContext) {
    const dir = await mkdtemp(join(tmpdir(), 'sscpay-tron-stake-'));
    const path = join(dir, 's.sqlite');
    let store = new SyncStore(path);
    store.commitLocal(wallet, scope, []);
    const db = new DatabaseSync(path);
    t.after(async () => {
        clearMainnet();
        db.close();
        store.close();
        await rm(dir, { force: true, recursive: true });
    });
    const vault = new Map<string, string>();
    const secrets: SecretStorage = {
        async available() { return true; },
        async seal(content) {
            const id = hash(content);
            vault.set(id, content);
            return Buffer.from(id);
        },
        async unseal(buffer) { return vault.get(buffer.toString())!; },
    };
    const now = Date.now();
    const state = {
        now, sent: 0, mined: false, timeout: false, available: true, approve: true,
        active: true, genesis: tronMainnetGenesis, pending: false, price: 1000,
        signed: undefined as TronSigned | undefined, mutate: (_request: StakeSignRequest) => {},
        afterSign: () => {}, balance: 90_000_000, free: 600, net: 300, omitStake: false, delay: 14,
        withdrawal: 123, fullExtra: 0, slots: 1,
        energyStake: 20_000_000, energyAvailable: 16_000_000, netStake: 10_000_000, netAvailable: 9_000_000,
        totals: {} as Record<string, number>, fees: {} as Record<string, number>,
    };
    const timestamp = (height: number) => now + (height - 120) * 3000;
    const reply = (view: string, method: string, body: Record<string, unknown>) => {
        const solid = view === 'walletsolidity';
        const { signed, mined } = state;
        const tx = !mined || !signed ? {} : { txID: signed.txid, raw_data_hex: signed.rawData,
            signature: [signed.raw.slice(-130)], ret: [{ contractRet: 'SUCCESS' }] };
        switch (method) {
            case 'getblock': {
                const height = Number(body.id_or_num ?? (solid ? 100 : 120) + (mined ? 40 : 0));
                return { blockID: height ? height.toString(16).padStart(16, '0') + 'c'.repeat(48) : state.genesis,
                    block_header: { raw_data: { number: height, timestamp: timestamp(height) } },
                    transactions: height === 121 && mined ? [tx] : [] };
            }
            case 'getaccount':
                assert.deepEqual(body, { address });
                if (!state.active) return {};
                if (state.omitStake) return { address, balance: state.balance, frozenV2: [{}, { type: 'ENERGY' }] };
                return { address, balance: state.balance + Number(!solid && state.pending),
                    frozenV2: [{ amount: state.netStake }, { type: 'ENERGY', amount: state.energyStake }, { type: 'TRON_POWER' }],
                    unfrozenV2: [...(state.slots < 32 ? [{ unfreeze_amount: 123, unfreeze_expire_time: now - 86400000 }] : []),
                        ...Array.from({ length: state.slots }, () => ({ unfreeze_amount: 5000000, unfreeze_expire_time: now + 86400000 }))] };
            case 'getaccountresource':
                return { EnergyLimit: 9000, EnergyUsed: 1000, NetLimit: state.net, NetUsed: 20,
                    freeNetLimit: state.free, freeNetUsed: 123, ...state.totals };
            case 'getcandelegatedmaxsize':
                return state.omitStake ? {} : { max_size: (body.type ? state.energyAvailable : state.netAvailable) + Number(!solid) };
            case 'getchainparameters':
                return { chainParameter: [{ key: 'getTransactionFee', value: state.price }, { key: 'getUnfreezeDelayDays', value: state.delay },
                    ...Object.entries(state.fees).map(([key, value]) => ({ key, value }))] };
            case 'broadcasthex':
                assert.deepEqual(body, { transaction: signed?.raw });
                assert.equal(store.stake.hasPending(), true);
                state.sent++;
                if (state.timeout) throw new Error('timeout');
                return { result: true, txid: signed?.txid };
            case 'gettransactionbyid': return tx;
            case 'gettransactioninfobyid':
                return mined ? { id: signed?.txid, blockNumber: 121, blockTimeStamp: timestamp(121), receipt: {},
                    withdraw_expire_amount: state.withdrawal + (solid ? 0 : state.fullExtra) } : {};
            default: throw new Error(method);
        }
    };
    t.mock.method(Date, 'now', () => state.now);
    t.mock.method(globalThis, 'fetch', async (url: string, request: RequestInit) => {
        assert.ok(url.startsWith(nodeUrl + '/wallet'));
        const [, view, method] = url.slice(nodeUrl.length).split('/');
        return new Response(JSON.stringify(reply(view!, method!, JSON.parse(String(request.body)))));
    });
    const create = () => new TronStake(store, secrets, async () => state.approve, async request => {
        state.mutate(request);
        state.signed = await signStake(request);
        assert.ok(!request.backup.some(Boolean));
        state.afterSign();
        return state.signed;
    }, {
        async approvalScope() {
            if (!state.available) throw new Error('paused');
            return scope;
        },
    });
    let service = create();
    const run = (request: StakeAction) => service.execute(wallet, backup, request);
    const plan = async (request: StakeAction = action) => {
        const preview = await run(request);
        assert.equal(preview.kind, 'tronStakePreview');
        return preview.plan;
    };
    const resources = async () => {
        const response = await run({ kind: 'tronResources', id: scope.id, nodeUrl });
        assert.equal(response.kind, 'tronResources');
        return response.resources;
    };
    const confirm = (view: StakePreview) => run({ kind: 'tronStakeConfirm', id: view.id, feeAddress, password, passphrase: '' });
    activateMainnet(scope, { ...grants, stake: true });
    return { db, state, plan, resources, confirm, get store() { return store; },
        restart() { service.lock(); store.close(); store = new SyncStore(path); service = create(); } };
}

test('TRX resource lookup uses the dedicated account and the smaller confirmed delegation capacity without staking permission', async t => {
    const f = await fixture(t);
    activateMainnet(scope, grants);
    assert.deepEqual(await f.resources(), {
        feeAddress, active: true, sun: '90000000', energy: 8000, bandwidth: 280, freeBandwidth: 477,
        energyStaked: '20000000', bandwidthStaked: '10000000', energyAvailable: '16000000', bandwidthAvailable: '9000000',
        withdrawing: '5000000', withdrawable: '123', delayDays: 14, latest: null,
        capacity: { count: null, reason: '节点费率或全网资源数据不完整', energyPerOrder: 156000 },
    });
    await assert.rejects(f.plan(), /授权/);
    f.state.pending = true;
    await assert.rejects(f.resources(), /未固化/);
    f.state.pending = false;
    f.state.genesis = '0'.repeat(64);
    await assert.rejects(f.resources(), /网络/);
    assert.equal(f.state.sent, 0);
});

async function capacityFixture(t: TestContext) {
    const { state, resources } = await fixture(t);
    state.energyStake = 20_000_000_000;
    state.energyAvailable = 15_600_000_000;
    state.totals = { TotalEnergyLimit: 80_000_000_000, TotalEnergyWeight: 2_000_000_000,
        TotalNetLimit: 40_000_000_000, TotalNetWeight: 4_000_000_000 };
    state.fees = { getEnergyFee: 100, getMaxFeeLimit: 15_000_000_000, getCreateNewAccountFeeInSystemContract: 1_000_000,
        getCreateAccountFee: 100_000, getCreateNewAccountBandwidthRate: 1 };
    const check = async (count: number | null, reason: RegExp) => {
        const { capacity } = await resources();
        assert.equal(capacity?.energyPerOrder, 156_000);
        assert.equal(capacity.count, count);
        assert.match(capacity.reason, reason);
        assert.equal(state.signed, undefined);
        assert.equal(state.sent, 0);
    };
    return { state, check };
}

test('TRX capacity estimates new orders from current delegation weight, stake, activation fees and full lease reserves', async t => {
    const { state, check } = await capacityFixture(t);
    activateMainnet(scope, grants);
    // 40 energy per TRX, so each order requires exactly 3,900 TRX of delegatable principal.
    await check(4, /能量/);
    state.energyAvailable--;
    await check(3, /能量/);
    state.energyAvailable++;
    state.totals.TotalEnergyWeight = 2_000_000_001;
    await check(3, /能量/);
    state.energyStake = 8_000_000_000;
    await check(2, /能量/);
    state.balance = 3_000_000;
    await check(1, /余额/);
    state.balance = 1_500_000;
    await check(0, /余额/);
    state.balance = 90_000_000;
    state.fees.getCreateAccountFee = 1_600_000;
    await check(0, /3 TRX/);
    state.fees.getCreateAccountFee = 100_000;
    state.price = 4_000;
    await check(0, /3 TRX/);
});

test('TRX capacity separates free and delegated bandwidth, enforces per-resource limits and handles missing data', async t => {
    const { state, check } = await capacityFixture(t);
    state.totals.freeNetUsed = 600;
    await check(4, /能量/);
    state.free = 300;
    await check(0, /带宽/);
    state.netStake = state.netAvailable = 90_000_000;
    await check(2, /带宽/);
    state.totals.TotalNetWeight = 2_000_000_000_000;
    await check(0, /带宽委托超过/);
    state.free = 600;
    state.totals.TotalEnergyWeight = 6_000_000_000;
    await check(0, /能量委托超过/);
    state.totals.TotalEnergyWeight = 0;
    await check(null, /数据不完整/);
    state.fees.getMaxFeeLimit = 10_000_000;
    await check(0, /交易上限/);
    state.omitStake = true;
    await check(0, /暂无可委托能量/);
    state.active = false;
    await check(0, /激活/);
});

test('Stake 2.0 saves a verified owner-only transaction before broadcast, blocks spending on timeout and checks it after restart', async t => {
    const f = await fixture(t);
    f.state.timeout = true;
    const view = await f.plan();
    const response = await f.confirm(view);
    assert.equal(response.kind, 'tronResources');
    assert.equal(response.resources.latest?.state, 'unknown');
    assert.equal(f.state.sent, 1);
    const signed = f.state.signed!;
    assert.ok(signed.rawData.includes(Buffer.from('type.googleapis.com/protocol.FreezeBalanceV2Contract').toString('hex')));
    assert.ok(signed.rawData.includes('0a15' + address + '10c0843d1801'));
    assert.ok(!JSON.stringify(response).includes(signed.raw));
    f.restart();
    assert.equal(f.store.waitingForSettlement(), true);
    await assert.rejects(f.plan(), /未决/);
    assert.throws(() => checkStakeIdle(f.db, feeAddress), /未决/);
    assert.throws(() => f.store.exportMigration(wallet, {} as SecretStorage), /质押/);
    clearMainnet();
    assert.equal((await f.resources()).latest?.state, 'unknown');
    f.state.mined = true;
    f.state.withdrawal = 0;
    f.state.now += 120000;
    assert.equal((await f.resources()).latest?.state, 'confirmed');
    assert.equal(f.state.sent, 1);
    assert.equal(f.store.waitingForSettlement(), false);
    checkStakeIdle(f.db, feeAddress);
});

test('unstaking bandwidth and withdrawing matured TRX only encode the explicit owner contract', async t => {
    const f = await fixture(t);
    const view = await f.plan({ ...action, step: 'unstake', resource: 'bandwidth' });
    assert.equal(view.delayDays, 14);
    await f.confirm(view);
    assert.ok(f.state.signed!.rawData.includes(Buffer.from('protocol.UnfreezeBalanceV2Contract').toString('hex')));
    assert.ok(f.state.signed!.rawData.includes('0a15' + address + '10c0843d70'));
    f.state.mined = true;
    f.state.now += 120000;
    await f.resources();
    f.state.mined = false;
    f.state.now -= 120000;
    const withdrawal = await f.plan({ ...action, step: 'withdraw', units: '0' });
    assert.equal(withdrawal.units, '123');
    await f.confirm(withdrawal);
    assert.ok(f.state.signed!.rawData.includes(Buffer.from('protocol.WithdrawExpireUnfreezeContract').toString('hex')));
    assert.ok(f.state.signed!.rawData.includes('0a15' + address + '70'));
    assert.equal(f.state.sent, 2);
});

test('staking enforces balance, resource, amount, activation and fee bounds, including confirmation-time changes', async t => {
    const f = await fixture(t);
    await assert.rejects(f.plan({ ...action, step: 'unstake', resource: 'bandwidth', units: '11000000' }), /质押余额/);
    await assert.rejects(f.plan({ ...action, units: '90000000' }), /余额不足/);
    await assert.rejects(f.plan({ ...action, units: '1' }), /整数/);
    await assert.rejects(f.plan({ ...action, maxCost: '1' }), /费用/);
    f.state.active = false;
    await assert.rejects(f.plan(), /激活/);
    f.state.active = true;
    const view = await f.plan();
    f.state.price++;
    await assert.rejects(f.confirm(view), /重新预览/);
    assert.equal(f.state.signed, undefined);
    await assert.rejects(f.confirm(view), /失效/);
    f.state.approve = false;
    assert.deepEqual(await f.confirm(await f.plan()), { kind: 'cancelled' });
    f.state.approve = true;
    f.state.mutate = request => request.intent.feeAddress = wallet.branches[4]!.addresses[0]!;
    await assert.rejects(f.confirm(await f.plan()));
    f.state.mutate = () => {};
    f.state.afterSign = () => clearMainnet();
    await assert.rejects(f.confirm(await f.plan()), /授权/);
    assert.equal(f.state.sent, 0);
    assert.equal(f.store.stake.hasPending(), false);
});

test('Stake 2.0 treats omitted zero fields as zero and enforces the network unstake delay and slot limit', async t => {
    const f = await fixture(t);
    f.state.omitStake = true;
    const empty = await f.resources();
    assert.equal(empty.energyStaked, '0');
    assert.equal(empty.bandwidthStaked, '0');
    assert.equal(empty.energyAvailable, '0');
    await assert.rejects(f.plan({ ...action, step: 'withdraw', units: '0' }), /没有可操作/);
    f.state.omitStake = false;
    f.state.slots = 32;
    await assert.rejects(f.plan({ ...action, step: 'unstake' }), /笔数已达上限/);
    f.state.slots = 2;
    f.state.delay = 7;
    const plan = await f.plan({ ...action, step: 'unstake' });
    assert.equal(plan.delayDays, 7);
    f.state.delay = 8;
    await assert.rejects(f.confirm(plan), /重新预览/);
    assert.equal(f.state.sent, 0);
});

test('withdrawing with zero liquid TRX requires sufficient bandwidth and reconciles matured amounts on both nodes', async t => {
    const f = await fixture(t);
    f.state.balance = f.state.free = f.state.net = 0;
    const withdrawal = { ...action, step: 'withdraw', units: '0' } as const;
    await assert.rejects(f.plan(withdrawal), /余额不足/);
    f.state.free = 600;
    await f.confirm(await f.plan(withdrawal));
    f.state.mined = true;
    f.state.now += 120000;
    f.state.fullExtra = 1;
    assert.equal((await f.resources()).latest?.state, 'conflict');
    assert.equal(f.store.waitingForSettlement(), true);
    await assert.rejects(f.plan(), /未决/);
});

test('a missing matured withdrawal in the unstake receipt cannot release the TRX account lock', async t => {
    const f = await fixture(t);
    await f.confirm(await f.plan({ ...action, step: 'unstake' }));
    f.state.mined = true;
    f.state.now += 120000;
    f.state.withdrawal = 0;
    assert.equal((await f.resources()).latest?.state, 'conflict');
    assert.throws(() => checkStakeIdle(f.db, feeAddress), /未决/);
});

test('staking waits for the same fee payer’s pending sweep and both resource leases to clear', async t => {
    const f = await fixture(t);
    const id = hash('sweep');
    f.db.prepare('INSERT INTO tron_jobs(id,wallet,owner,scope,receipt,source,target,payer) VALUES(?,?,?,?,?,?,?,?)')
        .run(id, wallet.summary.id, custodian(scope), scope.id, hash('r'), hash('s'), hash('d'), hash(feeAddress));
    const confirmed = JSON.stringify({ state: 'confirmed', height: 100, blockHash: '0000000000000064' + 'c'.repeat(48),
        confirmations: 21, fee: '0', energyUsed: 0, netUsed: 25 });
    const add = (step: string, status = confirmed) => f.db.prepare(
        'INSERT INTO tron_legs(id,job,sender,step,txid,expires,sealed,status) VALUES(?,?,?,?,?,?,?,?)')
        .run(hash(step), id, hash(feeAddress), step, hash('tx' + step), Date.now(), Buffer.from('x'), status);
    add('delegate', JSON.stringify({ state: 'pending' }));
    await assert.rejects(f.plan(), /归集有未决/);
    f.db.prepare('UPDATE tron_legs SET status=?').run(confirmed);
    add('delegateBandwidth');
    add('reclaim');
    await assert.rejects(f.plan(), /资源委托/);
    add('reclaimBandwidth');
    assert.equal((await f.plan()).step, 'stake');
    assert.equal(f.state.sent, 0);
});
