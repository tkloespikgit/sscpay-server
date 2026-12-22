import { sha256 } from '@noble/hashes/sha2.js';
import { bytesToHex, hexToBytes } from '@noble/hashes/utils.js';
import { nodeReader } from './balances.js';
import type { LocalObservation, LocalPayment } from './local-scan.js';
import { previousReceipts, type LocalBoundary } from './previous-sweep.js';
import { sweepEligible } from './sync-protocol.js';
import type { TronAccount, TronBlock, TronContext, TronIntent, TronNode, TronSigned, TronSnapshot, TronStatus } from './tron.js';
import { tronAddressBytes, tronWire } from './tron-codec.js';
import { assertTronAuthority, assertTronProfile } from './tron-policy.js';
import { verifyTron } from './tron-sign.js';
import { InputError } from './wallet.js';

type Json = Record<string, unknown>;
type View = 'wallet' | 'walletsolidity';
type Rpc = (view: View, method: string, body?: Json) => Promise<Json>;
const full = 'wallet';
const solid = 'walletsolidity';
const transfer = 'ddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef';
const emptyRoot = '0'.repeat(64);
const hex = (address: string) => bytesToHex(tronAddressBytes(address));
const topic = (address: string) => hex(address).slice(2).padStart(64, '0');
const empty = (value: Json) => Object.keys(value).length === 0;

class Conflict extends InputError {}

function check(value: unknown, message = '无法核实 TRON 节点的区块、账户或交易数据。'): asserts value {
    if (!value) throw new InputError(message);
}

function matches(value: unknown): asserts value {
    if (!value) throw new Conflict('TRON 区块、交易或回执与原记录不一致。');
}

function obj(value: unknown): Json {
    check(value && typeof value === 'object' && !Array.isArray(value));
    return value as Json;
}

function hash(value: unknown): string {
    check(typeof value === 'string' && /^[a-f0-9]{64}$/.test(value));
    return value;
}

// java-tron emits int64 as JSON numbers and omits zero-valued protobuf fields.
// Preserve the original decimal digits before converting any amount to bigint.
function parse(_key: string, value: unknown, context?: { source?: string }): unknown {
    if (typeof value !== 'number') return value;
    if (context?.source) return context.source;
    check(Number.isSafeInteger(value));
    return String(value);
}

function amount(value: unknown): bigint {
    check(typeof value === 'string' && /^(0|[1-9]\d{0,18})$/.test(value) && BigInt(value) < 1n << 63n);
    return BigInt(value);
}

function integer(value: unknown): number {
    const result = Number(amount(value));
    check(Number.isSafeInteger(result));
    return result;
}

function zero(value: unknown): number {
    return value === undefined ? 0 : integer(value);
}

function validate(context: TronContext): bigint {
    const { item, proofs } = context;
    assertTronProfile(context);
    check(sweepEligible(item) && Number.isSafeInteger(item.index) && item.index >= 2 &&
        proofs.length > 0 && proofs.length <= 20 && proofs.length === item.evidence.length);
    let sum = 0n;
    const seen = new Set<string>();
    for (const [i, proof] of proofs.entries()) {
        const event = item.evidence[i]!;
        const key = hash(proof.tx_hash) + ':' + proof.position;
        check(!seen.has(key) && proof.tx_hash === event.tx_hash && proof.position === event.position &&
            /^log:(0|[1-9]\d{0,3})$/.test(proof.position) && /^[1-9]\d{0,77}$/.test(event.units) &&
            Number.isSafeInteger(proof.height) && proof.height > 0 &&
            hash(proof.block_hash).startsWith(proof.height.toString(16).padStart(16, '0')));
        seen.add(key);
        sum += BigInt(event.units);
    }
    check(sum < 1n << 256n);
    return sum;
}

function header(block: Json, height?: number): TronBlock {
    const raw = obj(obj(block.block_header).raw_data);
    const number = height === 0 ? zero(raw.number) : integer(raw.number);
    const id = hash(block.blockID);
    matches((height === undefined || height === number) && id.startsWith(number.toString(16).padStart(16, '0')));
    return { hash: id, height: number, timestamp: height === 0 ? 0 : integer(raw.timestamp) };
}

async function block(rpc: Rpc, view: View, height?: number) {
    return header(await rpc(view, 'getblock', height === undefined ? { detail: false } :
        { detail: false, id_or_num: String(height) }), height);
}

function sameBlock(a: TronBlock, b: TronBlock): void {
    matches(a.height === b.height && a.hash === b.hash && a.timestamp === b.timestamp);
}

async function heads(rpc: Rpc, expectedGenesis: string) {
    const [genesis, confirmedGenesis, latest, confirmed] = await Promise.all([
        block(rpc, full, 0), block(rpc, solid, 0), block(rpc, full), block(rpc, solid),
    ]);
    check(genesis.hash === expectedGenesis && confirmedGenesis.hash === expectedGenesis, 'TRON 节点与当前钱包网络不一致。');
    const now = Date.now();
    check(latest.height >= confirmed.height && latest.timestamp >= confirmed.timestamp && confirmed.height > 0 &&
        latest.timestamp <= now + 60_000 && confirmed.timestamp >= now - 300_000, 'TRON 节点尚未同步，请稍后再试。');
    sameBlock(confirmed, await block(rpc, full, confirmed.height));
    return { latest, confirmed };
}

type Heads = Awaited<ReturnType<typeof heads>>;

async function recheck(rpc: Rpc, tip: Heads): Promise<void> {
    const [latest, confirmed] = await Promise.all([block(rpc, full, tip.latest.height), block(rpc, solid, tip.confirmed.height)]);
    sameBlock(tip.latest, latest);
    sameBlock(tip.confirmed, confirmed);
}

function transaction(tx: Json, id: string, signed?: TronSigned): void {
    const data = tx.raw_data_hex;
    check(typeof data === 'string' && /^(?:[0-9a-f]{2})+$/.test(data));
    matches(hash(tx.txID) === id && bytesToHex(sha256(hexToBytes(data))) === id);
    if (signed) matches(data === signed.rawData && Array.isArray(tx.signature) && tx.signature.length === 1 &&
        tx.signature[0] === signed.raw.slice(-130));
}

function included(data: Json, id: string, signed?: TronSigned): Json {
    check(Array.isArray(data.transactions));
    const found = data.transactions.filter(tx => obj(tx).txID === id);
    matches(found.length === 1);
    const tx = obj(found[0]);
    transaction(tx, id, signed);
    return tx;
}

function event(log: Json, contract: string, to: string, units: string, from?: string): void {
    const topics = log.topics;
    const address = hex(contract);
    matches((log.address === address || log.address === address.slice(2)) && Array.isArray(topics) && topics.length === 3 &&
        topics[0] === transfer && /^0{24}[0-9a-f]{40}$/.test(hash(topics[1])) && topics[1] !== topic(to) &&
        (!from || topics[1] === topic(from)) && topics[2] === topic(to) && BigInt('0x' + hash(log.data)) === BigInt(units));
}

function outgoing(logs: unknown, context: TronContext, units: string): void {
    check(Array.isArray(logs));
    const expected = hex(context.contract);
    const events = logs.filter(log => {
        const { topics, address } = obj(log);
        return (address === expected || address === expected.slice(2)) && Array.isArray(topics) && topics[0] === transfer;
    });
    matches(events.length === 1);
    event(obj(events[0]), context.contract, context.target, units, context.item.address);
}

function success(info: Json, tx: Json, token: boolean): boolean {
    const receipt = obj(info.receipt);
    check(Array.isArray(tx.ret) && tx.ret.length === 1);
    const { contractRet: result, ret } = obj(tx.ret[0]);
    check(typeof result === 'string' && result.length > 0 && (info.result === undefined ||
        ['SUCCESS', 'SUCESS', 'FAILED'].includes(String(info.result))));
    if (token || receipt.result !== undefined) matches(receipt.result === result);
    if (result === 'SUCCESS') matches(info.result !== 'FAILED' && (ret === undefined || ret === 'SUCCESS' || ret === 'SUCESS'));
    else matches(info.result === 'FAILED');
    return result === 'SUCCESS';
}

async function verifiedLogs(rpc: Rpc, tip: Heads, info: Json, txid: string, height: number) {
    const data = await rpc(solid, 'getblock', { detail: true, id_or_num: String(height) });
    const at = header(data, height);
    matches(at.timestamp <= tip.confirmed.timestamp && hash(info.id) === txid &&
        integer(info.blockNumber) === height && integer(info.blockTimeStamp) === at.timestamp);
    matches(success(info, included(data, txid), true) && Array.isArray(info.log));
    return { logs: info.log.map(obj), blockHash: at.hash, at };
}

async function verifyPrevious(rpc: Rpc, tip: Heads, source: string, contract: string, previous: LocalBoundary) {
    matches(previous.height <= tip.confirmed.height);
    const info = await rpc(solid, 'gettransactioninfobyid', { value: previous.txid });
    const { logs, blockHash, at } = await verifiedLogs(rpc, tip, info, previous.txid, previous.height);
    const expected = hex(contract);
    const outgoing = logs.filter(log => (log.address === expected || log.address === expected.slice(2)) &&
        Array.isArray(log.topics) && log.topics[0] === transfer);
    const log = outgoing[0];
    matches(blockHash === previous.blockHash && outgoing.length === 1 && log && Array.isArray(log.topics) &&
        log.topics.length === 3 && log.topics[1] === topic(source) && log.topics[2] !== topic(source) &&
        BigInt('0x' + hash(log.data)) > 0n);
    sameBlock(at, await block(rpc, full, previous.height));
}

async function verifyIncome(rpc: Rpc, tip: Heads, context: TronContext): Promise<void> {
    if (context.previousSweep) await verifyPrevious(rpc, tip, context.item.address, context.contract, context.previousSweep);
    for (const [i, proof] of context.proofs.entries()) {
        check(tip.confirmed.height - proof.height + 1 >= context.minimum,
            '来款尚未固化或确认数不足。');
        const info = await rpc(solid, 'gettransactioninfobyid', { value: proof.tx_hash });
        const { logs, blockHash } = await verifiedLogs(rpc, tip, info, proof.tx_hash, proof.height);
        matches(blockHash === proof.block_hash);
        event(obj(logs[Number(proof.position.slice(4))]), context.contract, context.item.address, context.item.evidence[i]!.units);
    }
}

function balance(data: Json, address: string): string | null {
    if (empty(data)) return null;
    check(data.address === address && (data.type === undefined || data.type === 'Normal'));
    const permissions = data.active_permission === undefined ? [] : data.active_permission;
    check(Array.isArray(permissions));
    for (const entry of [data.owner_permission, ...permissions]) {
        if (entry === undefined) continue;
        const permission = obj(entry);
        check(integer(permission.threshold) === 1 && Array.isArray(permission.keys) && permission.keys.length === 1 &&
            obj(permission.keys[0]).address === address && integer(obj(permission.keys[0]).weight) === 1,
        'TRON 账户权限已变更，无法按单签钱包处理。');
    }
    return data.balance === undefined ? '0' : String(amount(data.balance));
}

async function account(rpc: Rpc, address: string) {
    const body = { address };
    const [latest, confirmed] = await Promise.all([rpc(full, 'getaccount', body), rpc(solid, 'getaccount', body)]);
    const sun = balance(confirmed, address);
    check(sun === balance(latest, address), 'TRX 余额或账户激活状态有未固化变化。');
    const active = sun !== null;
    const resources = active ? await rpc(full, 'getaccountresource', body) : {};
    const remaining = (limit: unknown, used: unknown) => Math.max(0, zero(limit) - zero(used));
    const state: TronAccount = { active, sun: sun ?? '0',
        energy: remaining(resources.EnergyLimit, resources.EnergyUsed),
        bandwidth: remaining(resources.NetLimit, resources.NetUsed),
        freeBandwidth: remaining(resources.freeNetLimit, resources.freeNetUsed) };
    const totals = active ? {
        totalEnergyLimit: String(amount(resources.TotalEnergyLimit)),
        totalEnergyWeight: String(amount(resources.TotalEnergyWeight)),
    } : undefined;
    return { state, totals };
}

async function delegated(rpc: Rpc, payer: string, source: string): Promise<string> {
    const read = async (view: View) => {
        const data = await rpc(view, 'getdelegatedresourcev2', { fromAddress: payer, toAddress: source });
        if (empty(data)) return '0';
        const entries = data.delegatedResource;
        check(Array.isArray(entries) && entries.length <= 1, '委托记录不唯一，请先核对锁定状态。');
        if (!entries.length) return '0';
        const entry = obj(entries[0]);
        check(entry.from === payer && entry.to === source && !zero(entry.expire_time_for_energy) &&
            !zero(entry.expire_time_for_bandwidth) && !zero(entry.frozen_balance_for_bandwidth),
        '存在锁定、混合资源或归属不符的委托。');
        return String(amount(entry.frozen_balance_for_energy));
    };
    const [latest, confirmed] = await Promise.all([read(full), read(solid)]);
    check(latest === confirmed, '能量委托有尚未固化的变化。');
    return latest;
}

async function capacity(rpc: Rpc, payer: string): Promise<string> {
    const read = async (view: View) => {
        const data = await rpc(view, 'getcandelegatedmaxsize', { owner_address: payer, type: 1 });
        return empty(data) ? 0n : amount(data.max_size);
    };
    const [latest, confirmed] = await Promise.all([read(full), read(solid)]);
    return String(latest < confirmed ? latest : confirmed);
}

async function prices(rpc: Rpc) {
    const values = (await rpc(full, 'getchainparameters')).chainParameter;
    check(Array.isArray(values));
    const price = (key: string) => {
        const found = values.filter(v => obj(v).key === key);
        check(found.length === 1, '缺少必要的 TRON 费率或限制。');
        const value = integer(obj(found[0]).value);
        check(value > 0);
        return value;
    };
    return {
        energyPrice: price('getEnergyFee'),
        bandwidthPrice: price('getTransactionFee'),
        activationFee: price('getCreateNewAccountFeeInSystemContract'),
        activationBandwidthFee: price('getCreateAccountFee'),
        activationBandwidthRate: price('getCreateNewAccountBandwidthRate'),
        maxFeeLimit: String(price('getMaxFeeLimit')),
    };
}

async function constant(rpc: Rpc, view: View, owner: string, contract: string, selector: string, args: string) {
    const result = await rpc(view, 'triggerconstantcontract', {
        owner_address: hex(owner), contract_address: hex(contract),
        function_selector: selector, parameter: args, visible: false,
    });
    const ret = obj(result.transaction).ret;
    check(obj(result.result).result === true && !obj(result.result).message &&
        (ret === undefined || (Array.isArray(ret) && ret.every(entry =>
            (obj(entry).ret === undefined || obj(entry).ret === 'SUCESS' || obj(entry).ret === 'SUCCESS') &&
            (obj(entry).contractRet === undefined || obj(entry).contractRet === 'SUCCESS')))),
    'TRC20 合约模拟执行失败。');
    check(Array.isArray(result.constant_result) && result.constant_result.length === 1);
    return { result, value: BigInt('0x' + hash(result.constant_result[0])) };
}

async function discoverAddress(read: ReturnType<typeof nodeReader>, rpc: Rpc, tip: Heads, source: string,
    contract: string, minimum: number, previous?: LocalBoundary): Promise<LocalObservation> {
    // Constant reads do not need the fee account. Use an existing account even for an unactivated recipient.
    const [confirmed, latest] = await Promise.all(([solid, full] as const).map(view =>
        constant(rpc, view, contract, contract, 'balanceOf(address)', topic(source))));
    check(confirmed && latest);
    if (confirmed.value !== latest.value) return 'pending';
    if (confirmed.value === 0n) return 'empty';
    const spent = previous && previousReceipts(previous, 'trc20');
    if (previous) await verifyPrevious(rpc, tip, source, contract, previous);
    // TronGrid is only an index. Never use its amounts, recipients or confirmation flags as evidence.
    const path = '/v1/accounts/' + source + '/transactions/trc20?only_confirmed=true&only_to=true&limit=100&contract_address=' + contract;
    const indexed = obj(JSON.parse(await read(path)));
    check(indexed.success === true && Array.isArray(indexed.data) && indexed.data.length <= 100, '无法读取 TronGrid 转账索引。');
    const ids = new Set(indexed.data.map(obj).filter(row => row.type === 'Transfer' && row.to === source &&
        obj(row.token_info).address === contract && row.value !== '0').map(row => hash(row.transaction_id)));
    const payments: LocalPayment[] = [];
    let units = 0n;
    const expected = hex(contract);
    for (const txid of ids) {
        const info = await rpc(solid, 'gettransactioninfobyid', { value: txid });
        const height = integer(info.blockNumber);
        check(height > 0);
        if (previous && height < (previous.startHeight ?? previous.height)) continue;
        if (tip.confirmed.height - height + 1 < minimum) return 'pending';
        const { logs, blockHash } = await verifiedLogs(rpc, tip, info, txid, height);
        for (const [index, log] of logs.entries()) {
            if ((log.address !== expected && log.address !== expected.slice(2)) || !Array.isArray(log.topics)
                || log.topics[0] !== transfer || log.topics[2] !== topic(source)) continue;
            if (spent?.has(txid + ':log:' + index)) continue;
            const amount = BigInt('0x' + hash(log.data));
            if (amount === 0n) continue;
            if (index > 9999 || payments.length === 20) return 'unsupported';
            event(log, contract, source, String(amount));
            units += amount;
            payments.push({ tx_hash: txid, position: 'log:' + index, units: String(amount), height, block_hash: blockHash });
        }
        if (units === confirmed.value) break;
    }
    if (units > confirmed.value) return 'unsupported';
    check(units === confirmed.value, 'TRC20 余额与已核验来款不一致，请确认 TronGrid 索引已同步。');
    return payments;
}

async function token(rpc: Rpc, context: TronContext, expected: bigint, active: boolean) {
    const { contract, item, target, cleanup } = context;
    let heldDuringCleanup: bigint | undefined;
    const call = async (view: View, selector: string, args: string, value: bigint) => {
        const response = await constant(rpc, view, active ? item.address : context.feeAddress, contract, selector, args);
        // After a confirmed transfer the only permitted steps are resource
        // reclamation and a TRX refund. New USDT cannot be spent in this round.
        if (context.transferred && cleanup && selector === 'balanceOf(address)') {
            heldDuringCleanup ??= response.value;
            value = heldDuringCleanup;
        }
        check(response.value === value, 'USDT 合约精度、余额或转账模拟结果与预期不符。');
        return response.result;
    };
    for (const view of [solid, full] as const) {
        await Promise.all([call(view, 'decimals()', '', 6n),
            call(view, 'balanceOf(address)', topic(item.address), expected)]);
    }
    if (!active || cleanup) return 0;
    check(expected > 0n);
    const simulation = await call(full, 'transfer(address,uint256)', topic(target) + expected.toString(16).padStart(64, '0'), 1n);
    if (simulation.logs !== undefined) outgoing(simulation.logs, context, String(expected));
    // triggerconstantcontract already includes the dynamic energy penalty in energy_used.
    const required = integer(simulation.energy_used);
    check(required > 0 && zero(simulation.energy_penalty) <= required);
    return required;
}

async function snapshot(rpc: Rpc, context: TronContext, block: TronBlock, sum: bigint): Promise<TronSnapshot> {
    const sourceAddress = hex(context.item.address);
    const payerAddress = hex(context.feeAddress);
    const [source, payer, fees] = await Promise.all([account(rpc, sourceAddress), account(rpc, payerAddress), prices(rpc)]);
    const totals = payer.totals ?? source.totals;
    check(totals && totals.totalEnergyLimit !== '0' && totals.totalEnergyWeight !== '0' &&
        (!source.totals || (source.totals.totalEnergyLimit === totals.totalEnergyLimit &&
            source.totals.totalEnergyWeight === totals.totalEnergyWeight)), '全网能量权重无效或已变化。');
    const expected = context.transferred ? 0n : sum;
    const [energyRequired, delegatedSun, delegatableSun] = await Promise.all([
        token(rpc, context, expected, source.state.active), delegated(rpc, payerAddress, sourceAddress),
        payer.state.active ? capacity(rpc, payerAddress) : '0',
    ]);
    check((source.state.active && payer.state.active) || delegatedSun === '0');
    return { block, source: source.state, payer: payer.state, tokenUnits: String(expected),
        energyRequired, delegatedSun, delegatableSun, ...totals, ...fees };
}

function checkWire({ rawData, raw, txid }: TronSigned): void {
    check(typeof rawData === 'string' && /^(?:[0-9a-f]{2}){64,512}$/.test(rawData) &&
        typeof raw === 'string' && raw.length <= 1200 && /^[0-9a-f]+$/.test(raw));
    const bytes = hexToBytes(rawData);
    matches(bytesToHex(sha256(bytes)) === txid && bytesToHex(tronWire(bytes, hexToBytes(raw.slice(-130)))) === raw);
}

async function lookup(rpc: Rpc, view: View, signed: TronSigned) {
    const body = { value: signed.txid };
    const [tx, info] = await Promise.all([rpc(view, 'gettransactionbyid', body), rpc(view, 'gettransactioninfobyid', body)]);
    if (!empty(tx)) transaction(tx, signed.txid, signed);
    if (!empty(info)) matches(hash(info.id) === signed.txid);
    return { tx, info, absent: empty(tx) && empty(info) };
}

function receipt(tx: Json, info: Json, intent: TronIntent) {
    const token = intent.tx.step === 'token';
    const ok = success(info, tx, token);
    const logs = info.log === undefined ? [] : info.log;
    check(Array.isArray(logs));
    if (token && ok) {
        const results = info.contractResult;
        matches(info.contract_address === hex(intent.contract) && Array.isArray(results) && results.length === 1 &&
            hash(results[0]) === '1'.padStart(64, '0'));
        outgoing(logs, intent, intent.tx.units);
    } else matches(logs.length === 0);
    const resource = obj(info.receipt);
    const fee = info.fee === undefined ? 0n : amount(info.fee);
    const energyUsed = zero(resource.energy_usage_total);
    const netUsed = zero(resource.net_usage);
    const resourceCost = BigInt(zero(resource.energy_fee)) + BigInt(zero(resource.net_fee));
    matches((intent.tx.step === 'activate' ? fee >= resourceCost : fee === resourceCost) &&
        (token ? !ok || energyUsed > 0 : energyUsed === 0));
    return { ok, fee: String(fee), energyUsed, netUsed };
}

// A missing transaction index alone cannot release the payer for a second top-up.
// Walk canonical solid blocks from the TAPOS reference past expiration, including
// one extra minute. Missing detail, discontinuity or a timeout keeps the leg locked.
async function expired(rpc: Rpc, tip: Heads, intent: TronIntent, signed: TronSigned): Promise<boolean> {
    const cutoff = intent.tx.expiration + 60_000;
    if (Date.now() <= cutoff || tip.confirmed.timestamp <= cutoff) return false;
    let previous = intent.tx.block;
    sameBlock(previous, await block(rpc, solid, previous.height));
    const end = Math.min(tip.confirmed.height, previous.height + 256);
    while (previous.height < end) {
        const height = previous.height + 1;
        const data = await rpc(solid, 'getblock', { detail: true, id_or_num: String(height) });
        const at = header(data, height);
        const raw = obj(obj(data.block_header).raw_data);
        matches(hash(raw.parentHash) === previous.hash && at.timestamp > previous.timestamp && at.timestamp <= tip.confirmed.timestamp);
        const transactions = data.transactions === undefined ? [] : data.transactions;
        check(Array.isArray(transactions));
        // java-tron uses a zero Merkle root for an empty block. If a proxy strips
        // the root, require an explicit, independent zero transaction count.
        const missingRoot = raw.txTrieRoot === undefined || raw.txTrieRoot === '';
        check(missingRoot ? transactions.length === 0 : (hash(raw.txTrieRoot) === emptyRoot) === (transactions.length === 0));
        if (transactions.length || missingRoot) {
            const count = await rpc(solid, 'gettransactioncountbyblocknum', { num: height });
            check(integer(count.count) === transactions.length);
            const ids = new Set<string>();
            for (const row of transactions) {
                const tx = obj(row);
                const id = hash(tx.txID);
                transaction(tx, id);
                matches(id !== signed.txid && !ids.has(id));
                ids.add(id);
            }
        }
        if (at.timestamp > cutoff) {
            sameBlock(at, await block(rpc, full, height));
            return true;
        }
        previous = at;
    }
    return false;
}

async function observe(rpc: Rpc, tip: Heads, intent: TronIntent, signed: TronSigned): Promise<TronStatus> {
    const [latest, confirmed] = await Promise.all([lookup(rpc, full, signed), lookup(rpc, solid, signed)]);
    if (latest.absent && confirmed.absent) {
        return { state: await expired(rpc, tip, intent, signed) ? 'expired' : 'unknown' };
    }
    check(!empty(latest.tx), '节点交易索引不完整，请稍后重查。');
    if (empty(latest.info)) {
        check(confirmed.absent);
        return { state: 'pending' };
    }
    const height = integer(latest.info.blockNumber);
    if (height > tip.latest.height) return { state: 'pending' };
    const final = height <= tip.confirmed.height;
    const data = await rpc(final ? solid : full, 'getblock', { detail: true, id_or_num: String(height) });
    const at = header(data, height);
    matches(height > intent.tx.block.height && at.timestamp > intent.tx.block.timestamp &&
        at.timestamp <= tip.latest.timestamp && at.timestamp === integer(latest.info.blockTimeStamp));
    const inBlock = included(data, signed.txid, signed);
    const { ok, fee, energyUsed, netUsed } = receipt(latest.tx, latest.info, intent);
    matches(success(latest.info, inBlock, intent.tx.step === 'token') === ok);
    if (final) {
        check(!empty(confirmed.tx) && !empty(confirmed.info), '节点固化回执尚不可用，请稍后重查。');
        sameBlock(at, await block(rpc, full, height));
        const previous = receipt(confirmed.tx, confirmed.info, intent);
        matches(integer(confirmed.info.blockNumber) === height && integer(confirmed.info.blockTimeStamp) === at.timestamp &&
            previous.ok === ok && previous.fee === fee && previous.energyUsed === energyUsed && previous.netUsed === netUsed);
    }
    const confirmations = tip.latest.height - height + 1;
    const enough = final && tip.confirmed.height - height + 1 >= intent.minimum;
    return { state: enough ? ok ? 'confirmed' : 'failed' : 'pending', height, blockHash: at.hash,
        confirmations, fee, energyUsed, netUsed };
}

export class TronRpcNode implements TronNode {
    constructor(private readonly url: string, private readonly signal: AbortSignal) {}

    private rpc(timeout = 60_000): Rpc {
        const read = nodeReader(this.url, AbortSignal.any([this.signal, AbortSignal.timeout(timeout)]));
        return async (view, method, body = {}) => {
            const value = obj(JSON.parse(await read('/' + view + '/' + method, body, method === 'getblock' && body.detail === true), parse));
            check(!('Error' in value || 'error' in value) &&
                (method === 'broadcasthex' || !('code' in value || 'message' in value)), 'TRON 节点请求失败。');
            return value;
        };
    }

    async discover(addresses: string[], contract: string, genesis: string, minimum: number,
        previous: (LocalBoundary | undefined)[] = []): Promise<LocalObservation[]> {
        const rpc = this.rpc();
        const tip = await heads(rpc, genesis);
        const decimals = await constant(rpc, solid, contract, contract, 'decimals()', '');
        check(decimals.value === 6n, 'TRC20 合约精度不符。');
        const read = nodeReader(this.url, AbortSignal.any([this.signal, AbortSignal.timeout(60_000)]));
        const results = await Promise.all(addresses.map((source, i) => discoverAddress(read, rpc, tip, source, contract, minimum, previous[i])));
        await recheck(rpc, tip);
        return results;
    }

    async inspect(context: TronContext, locked?: TronSnapshot): Promise<TronSnapshot> {
        try {
            const sum = validate(context);
            const rpc = this.rpc();
            const tip = await heads(rpc, context.genesis);
            if (locked) {
                check(locked.block.height <= tip.confirmed.height);
                sameBlock(locked.block, await block(rpc, solid, locked.block.height));
            }
            await verifyIncome(rpc, tip, context);
            const result = await snapshot(rpc, context, locked?.block ?? tip.confirmed, sum);
            await recheck(rpc, tip);
            return result;
        } catch (error) {
            this.signal.throwIfAborted();
            if (error instanceof InputError) throw error;
            throw new InputError('暂时无法核实 TRON 来款、资源和费用。');
        }
    }

    async broadcast(signed: TronSigned, expires: number, beforeSend: () => Promise<void>, intent: TronIntent, automatic = false): Promise<void> {
        try {
            const { raw, txid } = signed;
            assertTronAuthority(intent, automatic);
            verifyTron(intent, signed);
            checkWire(signed);
            const rpc = this.rpc();
            const tip = await heads(rpc, intent.genesis);
            check(intent.tx.block.height <= tip.confirmed.height);
            sameBlock(intent.tx.block, await block(rpc, solid, intent.tx.block.height));
            const now = Date.now();
            check(Number.isSafeInteger(expires) && expires > Math.max(now, tip.latest.timestamp) &&
                expires <= Math.min(intent.tx.expiration, now + 180_000));
            await beforeSend();
            this.signal.throwIfAborted();
            assertTronAuthority(intent, automatic);
            check(Date.now() < expires);
            const reply = await rpc(full, 'broadcasthex', { transaction: raw });
            check(reply.result === true && (reply.code === undefined || reply.code === 'SUCCESS') &&
                reply.txid === txid && !reply.message);
        } catch {
            this.signal.throwIfAborted();
            throw new InputError('无法确认 TRON 广播结果，请按原交易哈希查链，切勿重新签名。');
        }
    }

    async status(intent: TronIntent, signed: TronSigned): Promise<TronStatus> {
        try {
            validate(intent);
            verifyTron(intent, signed);
            const rpc = this.rpc(120_000);
            const tip = await heads(rpc, intent.genesis);
            const result = await observe(rpc, tip, intent, signed);
            await recheck(rpc, tip);
            return result;
        } catch (error) {
            this.signal.throwIfAborted();
            if (error instanceof Conflict) return { state: 'conflict' };
            if (error instanceof InputError) throw error;
            throw new InputError('暂时无法核实 TRON 交易，请稍后重查。');
        }
    }
}
