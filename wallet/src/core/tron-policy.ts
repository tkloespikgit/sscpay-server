import { isDeepStrictEqual } from 'node:util';
import { assertNetworkAllowed, assertScopeAllowed, mainnetDepth, tronMainnetGenesis } from './mainnet.js';
import { contracts } from './payment-config.js';
import { previousReceipts } from './previous-sweep.js';
import type { TronAccount, TronBudget, TronContext, TronIntent, TronProgress, TronSnapshot, TronStep, TronTx } from './tron.js';
import { shastaGenesis } from './tron.js';
import { tronAddressBytes, tronSize } from './tron-codec.js';
import { tronEnergyEstimate } from './tron-defaults.js';
import { ResourceWait, UneconomicRefund } from './sweep-errors.js';
import { InputError } from './wallet.js';

const trx = 1_000_000n;
const maxLong = (1n << 63n) - 1n;

function check(ok: unknown, message = 'TRON 账户、资源或预算无效。'): asserts ok {
    if (!ok) throw new InputError(message);
}

function units(value: string, maximum = maxLong): bigint {
    check(typeof value === 'string' && /^(0|[1-9]\d{0,77})$/.test(value) && BigInt(value) <= maximum);
    return BigInt(value);
}

function integer(value: number, minimum = 0): bigint {
    check(Number.isSafeInteger(value) && value >= minimum);
    return BigInt(value);
}

function heightId(value: string, height: number): boolean {
    return /^[a-f0-9]{64}$/.test(value) && value.startsWith(height.toString(16).padStart(16, '0'));
}

export function validateBudget(budget: TronBudget): void {
    check(units(budget.maxCost, 200n * trx) > 0n, '请设置大于零的 TRX 手续费预算。');
    units(budget.maxFunding, 100n * trx);
    check(units(budget.maxDelegate, 10_000n * trx) % trx === 0n, '委托上限请填写整数 TRX。');
    if ('maxBandwidth' in budget) check(units(budget.maxBandwidth, 10_000n * trx) % trx === 0n, '带宽委托上限请填写整数 TRX。');
    if ('allowCreate' in budget) check(typeof budget.allowCreate === 'boolean');
    if ('waitForResources' in budget) check(typeof budget.waitForResources === 'boolean');
}

// Do not add defaults to older signed records. The signer reconstructs their original shape.
export function tronBudget(source: TronBudget): TronBudget {
    const { maxCost, maxFunding, maxDelegate } = source;
    return { maxCost, maxFunding, maxDelegate,
        ...('maxBandwidth' in source ? { maxBandwidth: source.maxBandwidth } : {}),
        ...('allowCreate' in source ? { allowCreate: source.allowCreate } : {}),
        ...('waitForResources' in source ? { waitForResources: source.waitForResources } : {}) };
}

function checkAccount(account: TronAccount): void {
    check(typeof account.active === 'boolean');
    units(account.sun);
    integer(account.bandwidth);
    integer(account.freeBandwidth);
    integer(account.energy);
    check(account.active || (account.sun === '0' && !account.bandwidth && !account.freeBandwidth && !account.energy));
}

// Ordinary transactions cannot combine two insufficient bandwidth pools.
function netCost(sender: TronAccount, bytes: number, price: number): bigint {
    return Math.max(sender.bandwidth, sender.freeBandwidth) >= bytes ? 0n : BigInt(bytes) * integer(price, 1);
}

export function bytes(tx: TronTx): number {
    // Reserve 64 more bytes for the transaction result, in addition to the signed protobuf.
    return tronSize(tx) + 64;
}

export function bufferedEnergy(required: number): bigint {
    return (integer(required, 1) * 120n + 99n) / 100n;
}

export function stakeRequired(gap: bigint, totalLimit: string, totalWeight: string): bigint {
    const limit = units(totalLimit);
    const weight = units(totalWeight);
    check(gap >= 0n && limit > 0n && weight > 0n);
    return ((gap * weight + limit - 1n) / limit) * trx;
}

function stakeForGap(gap: bigint, cap: string, availableSun: string, totalLimit: string, totalWeight: string,
    resource: 'energy' | 'bandwidth', waitForResources = false): bigint {
    if (!gap || cap === '0') return 0n;
    const available = units(availableSun) / trx * trx;
    if (!available && !waitForResources) return 0n;
    const need = stakeRequired(gap, totalLimit, totalWeight);
    if (waitForResources && need > BigInt(cap)) {
        const name = resource === 'energy' ? '能量' : '带宽';
        throw new ResourceWait(name + '需要委托 ' + need / trx + ' TRX，超过单笔授权上限 ' + BigInt(cap) / trx + ' TRX。等待资源需求下降。');
    }
    if ((waitForResources || resource === 'bandwidth') && (need > available || need > BigInt(cap))) return 0n;
    const stake = need < available ? need : available;
    return stake < BigInt(cap) ? stake : BigInt(cap);
}

// Archived transactions remain verifiable when the live authorization has expired or was revoked.
export function assertTronProfile(context: TronContext): void {
    const { scope, genesis, contract, minimum, item, target, feeAddress } = context;
    const { binding } = scope;
    const mainnet = binding.environment === 'mainnet';
    if (context.previousSweep) previousReceipts(context.previousSweep, 'trc20', context.proofs);
    check(scope.offline === false && (mainnet || binding.environment === 'testnet') &&
        binding.network === (mainnet ? 'tron-mainnet' : 'tron-shasta') &&
        genesis === (mainnet ? tronMainnetGenesis : shastaGenesis) &&
        binding.asset === 'USDT' && binding.script === 'tron-base58check' &&
        binding.path === (mainnet ? "m/44'/195'/0'/0" : "m/44'/195'/1'/0") &&
        binding.contract_address === contract && Boolean(contract) &&
        contract === (mainnet ? contracts('mainnet').tron : contracts('testnet', { shasta: contract, sepolia: '' }).tron) &&
        Number.isSafeInteger(minimum) && minimum >= Math.max(1, mainnetDepth(binding.network)) && minimum <= 100000,
    'TRON 网络、合约、派生路径或确认数不符合要求。');
    const parties = [item.address, target, feeAddress, contract];
    if (!mainnet) parties.push(contracts('mainnet').tron);
    for (const address of parties) tronAddressBytes(address);
    check(new Set(parties).size === parties.length, '收款、总钱包、手续费和合约地址不得混用。');
}

export function assertTronAuthority({ scope, tx }: TronIntent, automatic = false): void {
    assertScopeAllowed(scope, automatic ? 'auto' : 'sweep');
    assertNetworkAllowed(scope.binding.network, 'USDT');
    if (tx.step === 'create' || tx.step === 'activate' || tx.step === 'fund' || tx.step === 'refund') assertScopeAllowed(scope, 'fund');
    if (tx.step === 'delegate' || tx.step === 'reclaim') assertScopeAllowed(scope, 'delegate');
    if (tx.step === 'delegateBandwidth' || tx.step === 'reclaimBandwidth') assertScopeAllowed(scope, 'bandwidth');
}

export function buildTronIntent(context: TronContext, snapshot: TronSnapshot, budget: TronBudget,
    progress: TronProgress, timestamp: number): TronIntent {
    const intent = calculateTronIntent(context, snapshot, budget, progress, timestamp);
    assertTronAuthority(intent);
    return intent;
}

function calculateTronIntent(context: TronContext, snapshot: TronSnapshot, budget: TronBudget,
    progress: TronProgress, timestamp: number): TronIntent {
    const { source, payer, block } = snapshot;
    const { feeAddress, item, target, contract, cleanup, transferred } = context;
    const { didFund, didDelegate, didActivate, didReclaim, didRefund, didDelegateBandwidth = false, didReclaimBandwidth = false } = progress;
    const { energyPrice, bandwidthPrice } = snapshot;
    assertTronProfile(context);
    check([cleanup, transferred, didFund, didDelegate, didActivate, didReclaim, didRefund, didDelegateBandwidth, didReclaimBandwidth]
        .every(v => typeof v === 'boolean'));
    check(!didRefund && (!transferred || cleanup));
    validateBudget(budget);
    checkAccount(source);
    checkAccount(payer);
    integer(timestamp, 1);
    integer(block.height, 1);
    integer(block.timestamp, 1);
    check(heightId(block.hash, block.height) && timestamp - block.timestamp <= 300000 && block.timestamp <= timestamp + 60000,
        '引用区块时间异常，请核对 TRON 节点及系统时钟。');
    const spent = units(progress.spent);
    const funded = units(progress.funded);
    const delegated = units(progress.delegated);
    const delegatedBandwidth = units(progress.delegatedBandwidth ?? '0');
    const initial = units(progress.initialSun);
    const tokenFee = units(progress.tokenFee);
    const funds = units(source.sun);
    check(spent <= BigInt(budget.maxCost) && funded <= BigInt(budget.maxFunding) && delegated <= BigInt(budget.maxDelegate) &&
        delegatedBandwidth <= BigInt(budget.maxBandwidth ?? '0'));
    check((didDelegate && !didReclaim) === (delegated > 0n) && (!didReclaim || didDelegate) &&
        (didDelegateBandwidth && !didReclaimBandwidth) === (delegatedBandwidth > 0n) && (!didReclaimBandwidth || didDelegateBandwidth) &&
        (didFund || (didActivate && !budget.allowCreate)) === (funded > 0n) && (!didActivate || initial === 0n));
    check(delegated === units(snapshot.delegatedSun) && delegatedBandwidth === units(snapshot.delegatedBandwidthSun ?? '0'),
        '链上委托与本任务不符，不能动用其他委托。');
    check(funds + tokenFee === initial + funded && (!tokenFee || cleanup), 'TRX 余额无法由原余额、补费及已消耗费用解释。');
    const expected = item.evidence.reduce((sum, e) => sum + units(e.units, (1n << 256n) - 1n), 0n);
    check(expected > 0n && expected < 1n << 256n && units(snapshot.tokenUnits, (1n << 256n) - 1n) === (transferred ? 0n : expected),
        'USDT 余额与已核准的来款不符。');
    const txFor = (step: TronStep, amount: bigint, feeLimit = 0n): TronTx => ({
        step, from: step === 'token' || step === 'refund' ? item.address : feeAddress,
        to: step === 'token' ? target : step === 'refund' ? feeAddress : item.address,
        units: String(amount), contract, feeLimit: String(feeLimit), block, timestamp, expiration: timestamp + 180000,
    });
    const finish = (tx: TronTx, energyBudget: number, cost: bigint, reserve = 0n): TronIntent => {
        // Available resources may shrink during propagation. Budget for a full bandwidth burn at the quoted price.
        const price = integer(bandwidthPrice, 1);
        const network = BigInt(bytes(tx)) * price;
        let exposure = network + BigInt(tx.feeLimit);
        if (tx.step === 'create' || tx.step === 'activate') exposure = integer(snapshot.activationFee, 1) + integer(snapshot.activationBandwidthFee);
        if (tx.from === item.address && funds < exposure) exposure = funds;
        const outstanding = tx.step === 'delegate' ? BigInt(tx.units) : delegated;
        const netOutstanding = tx.step === 'delegateBandwidth' ? BigInt(tx.units) : delegatedBandwidth;
        const releaseEnergy = outstanding && tx.step !== 'reclaim' ? BigInt(bytes(txFor('reclaim', outstanding))) * price : 0n;
        const releaseNet = netOutstanding && tx.step !== 'reclaimBandwidth' ? BigInt(bytes(txFor('reclaimBandwidth', netOutstanding))) * price : 0n;
        const release = releaseEnergy + releaseNet;
        check(cost >= 0n && cost <= exposure);
        if (spent + exposure + reserve + release > BigInt(budget.maxCost)) {
            throw new ResourceWait('按当前单价预留资源不足时的费用后，已超出本次 TRX 预算。');
        }
        const transfer = tx.step === 'activate' || tx.step === 'fund' ? BigInt(tx.units) : 0n;
        check(funded + transfer <= BigInt(budget.maxFunding), '激活及补费合计超出授权上限。');
        if (tx.from === feeAddress || release) {
            const future = tx.step === 'fund' ? 0n : reserve;
            const required = tx.from === feeAddress ? transfer + (release || future ? exposure : cost) : 0n;
            if (!payer.active || units(payer.sun) < required + release + future) {
                throw new ResourceWait('请先激活并补足专用 TRX 手续费账户，含撤回委托的预留费用。');
            }
        }
        return { ...context, ...budget, ...progress, snapshot, tx, energyBudget, bandwidth: bytes(tx), cost: String(cost) };
    };

    if (cleanup) {
        check(source.active && payer.active);
        if (delegatedBandwidth) {
            const tx = txFor('reclaimBandwidth', delegatedBandwidth);
            return finish(tx, 0, netCost(payer, bytes(tx), bandwidthPrice));
        }
        if (delegated) {
            const tx = txFor('reclaim', delegated);
            return finish(tx, 0, netCost(payer, bytes(tx), bandwidthPrice));
        }
        check(!initial && funded && funds, '没有可证明由本次补入的剩余 TRX。');
        const limit = netCost(source, bytes(txFor('refund', funds)), bandwidthPrice);
        if (funds <= 2n * limit) throw new UneconomicRefund('余费不足以经济回收。');
        const tx = txFor('refund', funds - limit);
        check(netCost(source, bytes(tx), bandwidthPrice) === limit, '回收时带宽费用已变化，请重新核实。');
        return finish(tx, 0, limit);
    }
    const activate = (reserve = 0n) => {
        check(!didActivate && !didDelegate && !didDelegateBandwidth && !didFund, '激活状态不符，拒绝重复激活。');
        const tx = budget.allowCreate ? txFor('create', 0n) : txFor('activate', 1n);
        const net = BigInt(bytes(tx)) * integer(snapshot.activationBandwidthRate, 1);
        const charge = integer(snapshot.activationFee) +
            (integer(payer.bandwidth) < net ? integer(snapshot.activationBandwidthFee) : 0n);
        return finish(tx, 0, charge, reserve);
    };
    if (!source.active && !budget.waitForResources) return activate();

    if (budget.waitForResources && !payer.active) throw new ResourceWait('等待专用 TRX 手续费账户激活并固化。');
    // A node may reject an inactive owner before running the contract. The estimate is
    // valid for account creation only. Every later step requires a fresh simulation.
    const estimate = !source.active && budget.allowCreate && budget.waitForResources &&
        snapshot.newAccountFreeBandwidth !== undefined && snapshot.energyRequired === 0;
    const energy = bufferedEnergy(estimate ? tronEnergyEstimate : snapshot.energyRequired);
    const feeLimit = energy * integer(energyPrice, 1);
    check(feeLimit <= units(snapshot.maxFeeLimit) && feeLimit <= 200n * trx, '合约能量预算超过节点或本机的 fee_limit 上限。');
    const token = txFor('token', expected, feeLimit);
    const uncovered = energy > BigInt(source.energy) ? energy - BigInt(source.energy) : 0n;
    const requiredBytes = bytes(token);
    const bandwidth = !source.active && integer(snapshot.newAccountFreeBandwidth ?? 0) >= BigInt(requiredBytes)
        ? 0n : netCost(source, requiredBytes, bandwidthPrice);
    const burn = uncovered * BigInt(energyPrice) + bandwidth;
    const stake = didDelegate || didFund ? 0n : stakeForGap(uncovered, budget.maxDelegate, snapshot.delegatableSun,
        snapshot.totalEnergyLimit, snapshot.totalEnergyWeight, 'energy', budget.waitForResources);
    // Staked and free bandwidth cannot be combined. A partial delegation cannot lower the burn.
    const netGap = bandwidth ? BigInt(requiredBytes - source.bandwidth) + integer(snapshot.bandwidthDebt ?? 0) : 0n;
    const netStake = !bandwidth || didDelegateBandwidth || didFund ? 0n : stakeForGap(netGap,
        budget.maxBandwidth ?? '0', snapshot.delegatableBandwidthSun ?? '0',
        snapshot.totalNetLimit ?? '0', snapshot.totalNetWeight ?? '0', 'bandwidth', budget.waitForResources);
    if (budget.waitForResources && ((uncovered && !stake) || (bandwidth && !netStake))) {
        throw new ResourceWait('能量或带宽不足，等待资源恢复。当前策略不使用 TRX 补差。');
    }
    // Before any irreversible activation, reserve both delegation legs for each required resource.
    const lease = (start: TronStep, end: TronStep, principal: bigint) => principal && budget.waitForResources
        ? BigInt(bytes(txFor(start, principal)) + bytes(txFor(end, principal))) * BigInt(bandwidthPrice) : 0n;
    const netReserve = lease('delegateBandwidth', 'reclaimBandwidth', netStake);
    if (!source.active) return activate(netReserve + lease('delegate', 'reclaim', stake));
    if (stake || netStake) {
        const tx = stake ? txFor('delegate', stake) : txFor('delegateBandwidth', netStake);
        try {
            return finish(tx, Number(energy), netCost(payer, bytes(tx), bandwidthPrice), stake ? netReserve : 0n);
        } catch (error) {
            // The complete lease (including return) is too costly. An explicitly enabled TRX
            // fallback still has to pass the independent cost, top-up and payer checks below.
            if (!(error instanceof ResourceWait) || budget.waitForResources !== false ||
                (funds < burn && (funded + burn - funds > BigInt(budget.maxFunding) || units(payer.sun) < burn - funds))) throw error;
        }
    }
    if (funds < burn) {
        if (didFund) throw new ResourceWait('已补费后资源仍不足，请等待资源恢复或停止并回收，不能再次补款。');
        if (funded + burn - funds > BigInt(budget.maxFunding)) throw new ResourceWait('补差超过授权上限，等待能量或带宽恢复。');
        const tx = txFor('fund', burn - funds);
        return finish(tx, Number(energy), netCost(payer, bytes(tx), bandwidthPrice), burn);
    }
    return finish(token, Number(energy), burn);
}

// Re-run the same bounded policy in the signing process using only the supplied snapshot and approved limits.
export function assertTronPolicy(intent: TronIntent): void {
    const { scope, item, proofs, minimum, genesis, target, feeAddress, contract, transferred, cleanup,
        spent, funded, delegated, didFund, didDelegate, didActivate,
        didReclaim, didRefund, initialSun, tokenFee, snapshot, tx } = intent;
    const rebuilt = calculateTronIntent({ scope, item, proofs, minimum, genesis, target, feeAddress, contract, transferred, cleanup,
        ...(intent.previousSweep ? { previousSweep: intent.previousSweep } : {}) },
        snapshot, tronBudget(intent), { spent, funded, delegated, didFund, didDelegate, didActivate,
            didReclaim, didRefund, initialSun, tokenFee,
            ...('delegatedBandwidth' in intent ? { delegatedBandwidth: intent.delegatedBandwidth } : {}),
            ...('didDelegateBandwidth' in intent ? { didDelegateBandwidth: intent.didDelegateBandwidth } : {}),
            ...('didReclaimBandwidth' in intent ? { didReclaimBandwidth: intent.didReclaimBandwidth } : {}) }, tx.timestamp);
    check(isDeepStrictEqual(rebuilt, intent), '交易与本地重算的资源、补费或归集计划不符。');
}
