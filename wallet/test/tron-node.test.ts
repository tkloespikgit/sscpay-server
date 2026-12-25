import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { test, type TestContext } from 'node:test';
import { encryptBackup } from '../src/core/backup.js';
import { derivePublicAddress } from '../src/core/hd.js';
import { activateMainnet, clearMainnet, tronMainnetGenesis } from '../src/core/mainnet.js';
import { contracts } from '../src/core/payment-config.js';
import { ResourceWait } from '../src/core/sweep-errors.js';
import { scopeId } from '../src/core/sync-store.js';
import { shastaGenesis, type TronContext, type TronSigned } from '../src/core/tron.js';
import { tronAddressBytes } from '../src/core/tron-codec.js';
import { tronMaxDelegate } from '../src/core/tron-defaults.js';
import { TronRpcNode } from '../src/core/tron-node.js';
import { buildTronIntent } from '../src/core/tron-policy.js';
import { signTron } from '../src/core/tron-sign.js';
import { feeAccounts, InputError, newDraft } from '../src/core/wallet.js';

const endpoint = 'https://node.invalid/shasta';
const origin = 'https://shop.example.test';
const password = 'test-only password';
const testWallet = newDraft({ environment: 'testnet', name: 'Shasta RPC', passphrase: '' });
const testBackup = await encryptBackup(testWallet.payload, password);
const source = derivePublicAddress(testWallet.branches[4]!, 8);
const payer = testWallet.tronFeeAddress!;
const target = 'TMe2V9iefa91zZ2uuCGbXv7Zg4XdEQaAiR';
const testContract = 'TBaMsCRNTxUD6jdncyoSaLRggXJfPSYyX5';
const units = 9_007_199_254_740_993n;
const digest = (raw: string) => createHash('sha256').update(raw, 'hex').digest('hex');
const incoming = { txID: digest('aa'), raw_data_hex: 'aa', ret: [{ contractRet: 'SUCCESS' }] };
const blockHash = (n: number) => !n ? shastaGenesis : n.toString(16).padStart(16, '0') + 'a'.repeat(48);
const hex = (address: string) => Buffer.from(tronAddressBytes(address)).toString('hex');
const word = (n: bigint) => n.toString(16).padStart(64, '0');
const topic = (address: string) => hex(address).slice(2).padStart(64, '0');
const event = (from: string, to: string, token = testContract) => ({
    address: hex(token).slice(2), data: word(units),
    topics: ['ddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef', topic(from), topic(to)],
});
type Json = Record<string, unknown>;

function fixture(t: TestContext, mainnet = false) {
    const wallet = mainnet ? newDraft({ environment: 'mainnet', name: 'Mock RPC', passphrase: '' }) : testWallet;
    const branch = wallet.branches[4]!;
    const source = derivePublicAddress(branch, 8);
    const payer = feeAccounts(wallet).tronFeeAddress;
    const contract = mainnet ? contracts('mainnet').tron : testContract;
    const genesis = mainnet ? tronMainnetGenesis : shastaGenesis;
    const now = Date.now();
    const timestamp = (n: number) => now + (n - 120) * 3000;
    const binding: TronContext['scope']['binding'] = { ref: '1'.repeat(64), version: 1, owner: 'merchant:3', merchant_id: '3', method_id: '5',
        environment: wallet.summary.environment, network: branch.network, asset: branch.asset, source_fingerprint: branch.fingerprint,
        path: branch.path, script: branch.script, contract_address: contract };
    const context: TronContext = {
        scope: { id: scopeId(wallet, origin, binding, false), binding, origin, offline: false,
            timestamp: mainnet ? null : new Date(now + 3600_000).toISOString() },
        item: { ref: 'a'.repeat(64), request_ref: 'b'.repeat(64), index: 8, address: source, status: 'credited',
            credited: true, review: false, version: 1, evidence: [{ tx_hash: incoming.txID, position: 'log:1', units: String(units) }] },
        proofs: [{ tx_hash: incoming.txID, position: 'log:1', height: 70, block_hash: blockHash(70) }],
        minimum: mainnet ? 20 : 5, genesis, feeAddress: payer, target, contract, transferred: false, cleanup: false,
    };
    const state = {
        now, latest: 120, confirmed: 100, active: true, sun: 9_000_000, unconfirmed: 0, capacity: 0, tokens: units,
        delegated: [] as Json[], transfer: event(target, source, contract), energy: 60000, result: 1n, penalty: 11000,
        fees: { getEnergyFee: 100, getTransactionFee: 1000, getCreateNewAccountFeeInSystemContract: 1000000,
            getCreateAccountFee: 100000, getCreateNewAccountBandwidthRate: 1, getMaxFeeLimit: 15_000_000_000 },
        signed: null as TronSigned | null, tx: {} as Json, info: {} as Json, mined: false, broadcasts: 0, simulations: 0,
        mutate: (_view: string, _method: string, _body: Json, _reply: Json) => {},
    };
    function reply(view: string, method: string, body: Json): Json {
        const solid = view === 'walletsolidity';
        const outgoing = state.mined && (!solid || state.confirmed >= 121);
        switch (method) {
            case 'getblock': {
                const n = Number(body.id_or_num ?? (solid ? state.confirmed : state.latest));
                const rows = n === 70 ? [incoming] : n === 121 && outgoing ? [state.tx] : [];
                const data = n === 0 ? {} : { number: n, timestamp: timestamp(n), parentHash: blockHash(n - 1),
                    txTrieRoot: (rows.length ? 'b' : '0').repeat(64) };
                return { blockID: n === 0 ? genesis : blockHash(n), block_header: { raw_data: data },
                    ...(body.detail && rows.length ? { transactions: rows } : {}) };
            }
            case 'gettransactioncountbyblocknum': return { count: body.num === 121 && outgoing ? 1 : 0 };
            case 'gettransactionbyid': return outgoing || !solid ? state.tx : {};
            case 'gettransactioninfobyid':
                if (body.value === incoming.txID) return { id: incoming.txID, blockNumber: 70, blockTimeStamp: timestamp(70),
                    receipt: { result: 'SUCCESS' }, log: [{}, state.transfer] };
                return outgoing ? state.info : {};
            case 'getaccount': {
                const address = body.address;
                if (address === hex(source) && !state.active) return {};
                const balance = address === hex(payer) ? '9007199254740993' : state.sun + (solid ? 0 : state.unconfirmed);
                return { address, balance, owner_permission: { threshold: 1, keys: [{ address, weight: 1 }] } };
            }
            case 'getaccountresource':
                return { EnergyLimit: 12000, EnergyUsed: 2000, NetLimit: 1000, NetUsed: 1500, freeNetLimit: 600,
                    TotalNetLimit: 43_200_000_000, TotalNetWeight: 1_000_000_000,
                    freeNetUsed: 40, TotalEnergyLimit: 80_000_000_000, TotalEnergyWeight: 2_000_000_000 };
            case 'getdelegatedresourcev2':
                assert.deepEqual(body, { fromAddress: hex(payer), toAddress: hex(source) });
                return state.delegated.length ? { delegatedResource: state.delegated } : {};
            case 'getcandelegatedmaxsize':
                if (body.type === 0) {
                    assert.equal(body.owner_address, hex(payer));
                    return { max_size: solid ? 45_000_000 : 50_000_000 };
                }
                assert.deepEqual(body, { owner_address: hex(payer), type: 1 });
                return state.capacity ? { max_size: state.capacity } : {};
            case 'getchainparameters':
                return { chainParameter: Object.entries(state.fees).map(([key, value]) => ({ key, value })) };
            case 'triggerconstantcontract': {
                assert.equal(body.owner_address, hex(state.active || body.function_selector === 'transfer(address,uint256)' ? source : payer));
                assert.equal(body.contract_address, hex(contract));
                const base = { result: { result: true }, transaction: { ret: [{}] } };
                if (body.function_selector === 'decimals()') return { ...base, constant_result: [word(6n)] };
                if (body.function_selector === 'balanceOf(address)') {
                    assert.equal(body.parameter, topic(source));
                    return { ...base, constant_result: [word(state.tokens)] };
                }
                assert.equal(body.function_selector, 'transfer(address,uint256)');
                assert.equal(body.parameter, topic(target) + word(units));
                state.simulations++;
                return { ...base, constant_result: [word(state.result)], logs: [event(source, target, contract)],
                    energy_used: state.energy, energy_penalty: state.penalty };
            }
            case 'broadcasthex':
                state.broadcasts++;
                assert.deepEqual(body, { transaction: state.signed?.raw });
                return { result: true, code: 'SUCCESS', message: '', txid: state.signed?.txid };
            default: throw Error('Unexpected method');
        }
    }

    t.mock.method(Date, 'now', () => state.now);
    t.mock.method(globalThis, 'fetch', async (url: string, request: RequestInit) => {
        assert.ok(url.startsWith(endpoint + '/wallet'));
        assert.equal(request.method, 'POST');
        const [, view, method] = url.slice(endpoint.length).split('/');
        const body: Json = JSON.parse(String(request.body));
        const data = structuredClone(reply(view!, method!, body));
        state.mutate(view!, method!, body, data);
        // Emit the payer balance as a real protobuf int64 JSON number, beyond Number.MAX_SAFE_INTEGER.
        return new Response(JSON.stringify(data).replace('"balance":"9007199254740993"', '"balance":9007199254740993'));
    });
    const node = new TronRpcNode(endpoint, new AbortController().signal);
    const plan = async (allowCreate = false) => {
        const snapshot = await node.inspect(context);
        return buildTronIntent(context, snapshot, { maxCost: '80000000', maxFunding: '50000000', maxDelegate: '2000000000',
            ...(allowCreate ? { allowCreate } : {}) }, {
            spent: '0', funded: '0', delegated: '0', didActivate: false, didFund: false, didDelegate: false, didReclaim: false,
            didRefund: false, initialSun: snapshot.source.sun, tokenFee: '0',
        }, state.now);
    };
    const sign = async (allowCreate = false) => {
        const intent = await plan(allowCreate);
        const backup = mainnet ? await encryptBackup(wallet.payload, password) : testBackup;
        const signed = await signTron({ kind: 'tron', intent, expires: state.now + 100_000, backup: Uint8Array.from(backup), password, passphrase: '' });
        state.signed = signed;
        return { intent, signed };
    };
    const mine = (token = true, fail = false) => {
        state.latest = 130;
        state.now = timestamp(state.latest);
        const signed = state.signed!;
        const result = fail ? 'REVERT' : 'SUCCESS';
        state.mined = true;
        state.tx = { txID: signed.txid, raw_data_hex: signed.rawData, signature: [signed.raw.slice(-130)], ret: [{ contractRet: result }] };
        state.info = { id: signed.txid, blockNumber: 121, blockTimeStamp: timestamp(121),
            ...(fail ? { result: 'FAILED' } : {}),
            ...(token ? { contract_address: hex(contract), contractResult: fail ? [''] : [word(1n)],
                fee: 5000000, log: fail ? [] : [event(source, target, contract)],
                receipt: { result, net_usage: 345, energy_fee: 5000000, energy_usage_total: 60000 } } : { receipt: { net_usage: 270 } }) };
    };
    return { state, context, node, plan, sign, mine, timestamp };
}

test('mainnet binds both RPC views to the official TRC20 contract and genesis and rechecks authorization immediately before send', async t => {
    const { node, state, context, sign, mine, timestamp } = fixture(t, true);
    const authorize = () => activateMainnet(context.scope, { auto: false, fund: false, delegate: false });
    t.after(() => clearMainnet());
    await assert.rejects(sign(), InputError);
    authorize();
    await assert.rejects(node.inspect({ ...context, contract: testContract }), InputError);
    await assert.rejects(node.inspect({ ...context, minimum: 19 }), InputError);
    await assert.rejects(node.inspect({ ...context, genesis: shastaGenesis }), InputError);
    const { intent, signed } = await sign();
    const send = (automatic = false, before = async () => {}) => node.broadcast(signed, intent.tx.expiration, before, intent, automatic);
    for (const view of ['wallet', 'walletsolidity']) {
        state.mutate = (type, method, body, data) => {
            if (type === view && method === 'getblock' && body.id_or_num === '0') data.blockID = shastaGenesis;
        };
        await assert.rejects(node.inspect(context), InputError);
        await assert.rejects(send(), InputError);
    }
    state.mutate = () => {};
    await assert.rejects(send(true), InputError);
    await assert.rejects(send(false, async () => clearMainnet()), InputError);
    assert.equal(state.broadcasts, 0);
    authorize();
    await send();
    assert.equal(state.broadcasts, 1);
    clearMainnet();
    mine();
    state.latest = 160;
    state.now = timestamp(160);
    state.confirmed = 139;
    assert.equal((await node.status(intent, signed)).state, 'pending');
    state.confirmed++;
    assert.equal((await node.status(intent, signed)).state, 'confirmed');
});

test('Shasta snapshots preserve atomic units, separate resource pools, simulate the exact transfer and pin TAPOS', async t => {
    const { node, context, state, plan } = fixture(t);
    const snapshot = await node.inspect(context);
    assert.deepEqual(snapshot.source, { active: true, sun: '9000000', bandwidth: 0, freeBandwidth: 560, energy: 10000 });
    assert.equal(snapshot.payer.sun, '9007199254740993');
    assert.equal(snapshot.tokenUnits, String(units));
    assert.equal(snapshot.energyRequired, 60000);
    assert.equal(snapshot.energyPrice, 100);
    assert.equal(snapshot.activationBandwidthFee, 100000);
    assert.equal(snapshot.totalEnergyWeight, '2000000000');
    assert.equal((await plan()).tx.step, 'token');
    state.confirmed++;
    state.fees.getEnergyFee = 130;
    const refreshed = await node.inspect(context, snapshot);
    assert.deepEqual(refreshed.block, snapshot.block);
    assert.equal(refreshed.energyPrice, 130);
    const changed = structuredClone(snapshot);
    changed.block.hash = changed.block.hash.slice(0, -1) + 'b';
    await assert.rejects(node.inspect(context, changed), InputError);
});

test('resource decisions use activated accounts, same-pair Stake 2.0 principal and no estimate during cleanup', async t => {
    const { node, context, state, plan } = fixture(t);
    state.active = false;
    const activation = await plan();
    assert.equal(activation.tx.step, 'activate');
    assert.equal(activation.cost, '1100000');
    assert.equal(state.simulations, 0);
    state.active = true;
    state.sun = 0;
    assert.equal((await plan()).tx.step, 'fund');
    state.capacity = 2_000_000_000;
    assert.equal((await plan()).tx.step, 'delegate');
    state.tokens = 0n;
    context.transferred = context.cleanup = true;
    const record = { from: hex(payer), to: hex(source), frozen_balance_for_energy: 250_000_000 };
    state.delegated = [record];
    const snapshot = await node.inspect(context);
    assert.equal(snapshot.delegatedSun, '250000000');
    assert.equal(snapshot.energyRequired, 0);
    assert.equal(state.simulations, 2);
    state.tokens = units + 1n;
    assert.equal((await node.inspect(context)).tokenUnits, '0');
    assert.equal(state.simulations, 2);
    for (const delegated of [[{ ...record, from: hex(target) }], [record, record], [{ ...record, expire_time_for_energy: 1 }]]) {
        state.delegated = delegated;
        await assert.rejects(node.inspect(context), InputError);
    }
});

test('dual Stake 2.0 leases must match both views and exclude locked or unrelated resources', async t => {
    const { node, context, state } = fixture(t);
    const record = { from: hex(payer), to: hex(source), frozen_balance_for_energy: 250_000_000, frozen_balance_for_bandwidth: 9_000_000 };
    state.delegated = [record];
    const limits = { maxBandwidth: '50000000' };
    const snapshot = await node.inspect(context, undefined, limits);
    assert.equal(snapshot.bandwidthDebt, 500);
    assert.equal(snapshot.delegatedSun, '250000000');
    assert.equal(snapshot.delegatedBandwidthSun, '9000000');
    assert.equal(snapshot.delegatableBandwidthSun, '45000000');
    assert.equal(snapshot.totalNetLimit, '43200000000');
    assert.equal(snapshot.totalNetWeight, '1000000000');
    state.delegated = [{ ...record, expire_time_for_bandwidth: 123 }];
    await assert.rejects(node.inspect(context, undefined, limits), /锁定/);
    state.delegated = [record];
    state.mutate = (view, method, _body, data) => {
        if (view === 'wallet' && method === 'getdelegatedresourcev2') data.delegatedResource = [
            { ...record, frozen_balance_for_bandwidth: 8_000_000 },
        ];
    };
    await assert.rejects(node.inspect(context, undefined, limits), /尚未固化/);
    state.mutate = (_view, method, body, data) => {
        if (method === 'getaccountresource' && body.address === hex(source)) data.TotalNetWeight = 1;
    };
    await assert.rejects(node.inspect(context, undefined, limits), /带宽权重/);
});

test('a sponsored account creation has no transferred principal and its receipt includes the activation fee', async t => {
    const { state, node, sign, mine, context } = fixture(t);
    state.active = false;
    const estimate = await node.inspect(context, undefined, { waitForResources: true });
    assert.equal(estimate.energyRequired, 60000);
    assert.equal(estimate.newAccountFreeBandwidth, 600);
    const { intent, signed } = await sign(true);
    assert.equal(intent.tx.step, 'create');
    assert.equal(intent.tx.units, '0');
    mine(false);
    state.confirmed = 126;
    state.info.fee = 1_100_000;
    state.info.receipt = { net_fee: 100_000 };
    assert.equal((await node.status(intent, signed)).state, 'confirmed');
    state.info.fee = 90_000;
    assert.deepEqual(await node.status(intent, signed), { state: 'conflict' });
});

test('an inactive or unsettled TRX payer waits without signing and inspection resumes after activation', async t => {
    const { state, node, context } = fixture(t);
    const inspect = () => node.inspect(context, undefined, { waitForResources: true, maxBandwidth: tronMaxDelegate });
    state.active = false;
    let credited = false;
    state.mutate = (view, method, body, data) => {
        if (method === 'getaccount' && body.address === hex(payer) && (!credited || view === 'walletsolidity')) {
            for (const key of Object.keys(data)) delete data[key];
        }
    };
    await assert.rejects(inspect(), ResourceWait);
    credited = true;
    await assert.rejects(inspect(), ResourceWait);
    assert.equal(state.simulations, 0);
    state.mutate = () => {};
    assert.equal((await inspect()).energyRequired, 60000);
    assert.equal(state.broadcasts, 0);
});

test('only an explicit missing owner before activation allows a provisional energy check', async t => {
    const { state, node, context } = fixture(t);
    const inspect = () => node.inspect(context, undefined, { waitForResources: true, maxBandwidth: tronMaxDelegate });
    state.active = false;
    const rejected = (message: string, code = 'CONTRACT_VALIDATE_ERROR') => ({ result: { code, message } });
    const absent = rejected(Buffer.from('contract validate error : account [' + hex(source) + '] does not exist').toString('hex'));
    let reply: Json = absent;
    state.mutate = (_view, method, body, data) => {
        if (method !== 'triggerconstantcontract' || body.function_selector !== 'transfer(address,uint256)') return;
        for (const key of Object.keys(data)) delete data[key];
        Object.assign(data, reply);
    };
    assert.equal((await inspect()).energyRequired, 0);
    reply = rejected('Owner account does not exist.');
    assert.equal((await inspect()).energyRequired, 0);
    state.tokens--;
    await assert.rejects(inspect(), /余额/);
    state.tokens++;
    for (reply of [
        rejected('Account does not exist'), rejected('Account [' + hex(target) + '] does not exist'),
        rejected('Owner account does not exist', 'CONTRACT_EXE_ERROR'), rejected('REVERT'),
        { ...absent, transaction: { ret: [{ contractRet: 'REVERT' }] } }, { ...absent, energy_used: 1 },
    ]) await assert.rejects(inspect(), InputError);
    reply = absent;
    state.active = true;
    await assert.rejects(inspect(), /未找到/);
    state.mutate = () => {};
    assert.equal((await inspect()).energyRequired, 60000);
    assert.equal(state.broadcasts, 0);
});

test('wrong chain, forged payment evidence, pending balances, failed simulation and incomplete resources stop inspection', async t => {
    const { node, context, state } = fixture(t);
    for (const change of [
        (c: TronContext) => c.contract = target,
        (c: TronContext) => c.genesis = 'b'.repeat(64),
        (c: TronContext) => c.proofs[0]!.position = c.item.evidence[0]!.position = 'log:0',
        (c: TronContext) => c.minimum = 32,
        (c: TronContext) => c.proofs[0]!.block_hash = blockHash(71),
        (c: TronContext) => c.scope.offline = true,
    ]) {
        const modified = structuredClone(context);
        change(modified);
        await assert.rejects(node.inspect(modified), InputError);
    }
    for (const mutate of [
        { unconfirmed: 1 }, { penalty: 999999 }, { result: 0n }, { tokens: units + 1n },
        { transfer: event(target, payer) }, { transfer: { ...state.transfer, address: hex(payer) } },
        { transfer: { ...state.transfer, data: word(units + 1n) } },
    ]) {
        const original = { ...state };
        Object.assign(state, mutate);
        await assert.rejects(node.inspect(context), InputError);
        Object.assign(state, original);
    }
    for (const method of ['getblock', 'getaccount', 'getaccountresource', 'getchainparameters', 'triggerconstantcontract']) {
        state.mutate = (view, name, body, data) => {
            if (name !== method || view !== 'wallet') return;
            if (name === 'getblock' && body.id_or_num === '0') data.blockID = '0'.repeat(64);
            if (name === 'getaccount') data.owner_permission = { threshold: 1, keys: [{ address: hex(target), weight: 1 }] };
            if (name === 'getaccountresource') delete data.TotalEnergyWeight;
            if (name === 'getchainparameters') data.chainParameter = [];
            if (name === 'triggerconstantcontract') data.transaction = { ret: [{ contractRet: 'REVERT' }] };
        };
        await assert.rejects(node.inspect(context), InputError);
    }
    state.mutate = (_view, method, body, data) => {
        if (method === 'triggerconstantcontract' && body.function_selector === 'transfer(address,uint256)') {
            data.logs = [event(source, payer)];
        }
    };
    await assert.rejects(node.inspect(context), InputError);
    assert.equal(state.broadcasts, 0);
});

test('broadcast rejects foreign networks before sending and treats a different transaction id as unknown', async t => {
    const { node, state, sign } = fixture(t);
    const { intent, signed } = await sign();
    state.mutate = (view, method, body, data) => {
        if (view === 'walletsolidity' && method === 'getblock' && body.id_or_num === '0') data.blockID = '0'.repeat(64);
    };
    await assert.rejects(node.broadcast(signed, intent.tx.expiration, async () => {}, intent), /查链/);
    assert.equal(state.broadcasts, 0);
    state.mutate = (_view, method, _body, data) => {
        if (method === 'broadcasthex') data.txid = incoming.txID;
    };
    await assert.rejects(node.broadcast(signed, intent.tx.expiration, async () => {}, intent), /查链/);
    assert.equal(state.broadcasts, 1);
});

test('TRC20 inspection rechecks the previous outgoing transfer before sweeping an overlapping deposit', async t => {
    const { node, state, sign, mine, context } = fixture(t);
    const { signed } = await sign();
    mine();
    state.confirmed = 125;
    context.previousSweep = { txid: signed.txid, height: 121, blockHash: blockHash(121), startHeight: 60,
        consumed: [digest('ff') + ':log:0'] };
    assert.equal((await node.inspect(context)).tokenUnits, String(units));
    state.info.log = [event(target, source)];
    await assert.rejects(node.inspect(context), /回执与原记录不一致/);
});

test('signed token transaction goes to broadcasthex once and requires canonical, matching solid receipts and Transfer', async t => {
    const { node, state, sign, mine } = fixture(t);
    const { intent, signed } = await sign();
    assert.equal(intent.tx.step, 'token');
    await assert.rejects(node.broadcast({ ...signed, raw: signed.raw + '00' }, intent.tx.expiration, async () => {}, intent), InputError);
    await assert.rejects(node.broadcast(signed, state.now, async () => {}, intent), InputError);
    await assert.rejects(node.broadcast(signed, intent.tx.expiration, async () => { throw new Error('revoked'); }, intent), InputError);
    assert.equal(state.broadcasts, 0);
    await node.broadcast(signed, intent.tx.expiration, async () => {}, intent);
    assert.deepEqual(await node.status(intent, signed), { state: 'unknown' });
    mine();
    const detail = { blockHash: blockHash(121), height: 121, confirmations: 10, fee: '5000000', energyUsed: 60000, netUsed: 345 };
    assert.deepEqual(await node.status(intent, signed), { state: 'pending', ...detail });
    state.confirmed = 125;
    assert.deepEqual(await node.status(intent, signed), { state: 'confirmed', ...detail });
    for (const change of [
        { log: [event(source, payer)] }, { log: [] }, { contractResult: [word(0n)] }, { contract_address: hex(payer) },
        { fee: 1 }, { blockTimeStamp: state.now },
    ]) {
        const info = state.info;
        state.info = { ...info, ...change };
        assert.deepEqual(await node.status(intent, signed), { state: 'conflict' });
        state.info = info;
    }
    mine(true, true);
    assert.deepEqual(await node.status(intent, signed), { state: 'failed', ...detail });
    state.tx.signature = ['00'.repeat(65)];
    assert.deepEqual(await node.status(intent, signed), { state: 'conflict' });
    assert.equal(state.broadcasts, 1);
});

test('native funding receipt, absent indexes and expired transactions never trigger an automatic broadcast', async t => {
    const { node, state, sign, mine, timestamp } = fixture(t);
    state.sun = 0;
    const { intent, signed } = await sign();
    assert.equal(intent.tx.step, 'fund');
    mine(false);
    state.confirmed = 126;
    assert.deepEqual(await node.status(intent, signed), { state: 'confirmed', height: 121, blockHash: blockHash(121),
        confirmations: 10, fee: '0', energyUsed: 0, netUsed: 270 });
    state.latest = 225;
    state.now = timestamp(state.latest);
    state.confirmed = 200;
    state.mutate = (_view, method, _body, data) => {
        if (method === 'gettransactionbyid' || method === 'gettransactioninfobyid') {
            for (const key of Object.keys(data)) delete data[key];
        }
    };
    assert.deepEqual(await node.status(intent, signed), { state: 'unknown' });
    state.confirmed = 205;
    assert.deepEqual(await node.status(intent, signed), { state: 'conflict' });
    state.mined = false;
    assert.deepEqual(await node.status(intent, signed), { state: 'expired' });
    state.tx = {};
    state.mutate = (_view, method, body, data) => {
        if (method === 'getblock' && body.id_or_num === '109') {
            data.block_header = { raw_data: { number: 109, timestamp: timestamp(109), parentHash: blockHash(108) } };
        }
    };
    assert.deepEqual(await node.status(intent, signed), { state: 'expired' });
    const missingRoot = state.mutate;
    state.mutate = (view, method, body, data) => {
        missingRoot(view, method, body, data);
        if (method === 'gettransactioncountbyblocknum' && body.num === 109) data.count = 1;
    };
    await assert.rejects(node.status(intent, signed), InputError);
    state.mutate = (_view, method, body, data) => {
        if (method === 'getblock' && body.id_or_num === '109') {
            data.block_header = { raw_data: { number: 109, timestamp: timestamp(109), parentHash: blockHash(107), txTrieRoot: '0'.repeat(64) } };
        }
    };
    assert.deepEqual(await node.status(intent, signed), { state: 'conflict' });
    assert.equal(state.broadcasts, 0);
});
