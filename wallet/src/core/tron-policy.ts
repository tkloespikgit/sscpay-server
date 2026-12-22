import { isDeepStrictEqual } from 'node:util';
import { assertNetworkAllowed, assertScopeAllowed, mainnetDepth, tronMainnetGenesis } from './mainnet.js';
import { contracts } from './payment-config.js';
import { previousReceipts } from './previous-sweep.js';
import type { TronAccount, TronBudget, TronContext, TronIntent, TronProgress, TronSnapshot, TronStep, TronTx } from './tron.js';
import { shastaGenesis } from './tron.js';
import { tronAddressBytes, tronSize } from './tron-codec.js';
import { UneconomicRefund } from './sweep-errors.js';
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

function bytes(tx: TronTx): number {
    // Reserve 64 more bytes for the transaction result, in addition to the signed protobuf.
    return tronSize(tx) + 64;
}

function stakeForGap(snapshot: TronSnapshot, budget: TronBudget, gap: bigint): bigint {
    if (!gap || budget.maxDelegate === '0') return 0n;
    const available = units(snapshot.delegatableSun) / trx;
    if (!available) return 0n;
    const limit = units(snapshot.totalEnergyLimit);
    const weight = units(snapshot.totalEnergyWeight);
    check(limit > 0n && weight > 0n);
    const need = (gap * weight + limit - 1n) / limit;
    const stake = (need < available ? need : available) * trx;
    return stake < BigInt(budget.maxDelegate) ? stake : BigInt(budget.maxDelegate);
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
    if (tx.step === 'activate' || tx.step === 'fund' || tx.step === 'refund') assertScopeAllowed(scope, 'fund');
    if (tx.step === 'delegate' || tx.step === 'reclaim') assertScopeAllowed(scope, 'delegate');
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
    const { didFund, didDelegate, didActivate, didReclaim, didRefund } = progress;
    const { energyPrice, bandwidthPrice } = snapshot;
    assertTronProfile(context);
    check([cleanup, transferred, didFund, didDelegate, didActivate, didReclaim, didRefund].every(v => typeof v === 'boolean'));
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
    const initial = units(progress.initialSun);
    const tokenFee = units(progress.tokenFee);
    const funds = units(source.sun);
    check(spent <= BigInt(budget.maxCost) && funded <= BigInt(budget.maxFunding) && delegated <= BigInt(budget.maxDelegate));
    check((didDelegate && !didReclaim) === (delegated > 0n) && (!didReclaim || didDelegate) &&
        (didFund || didActivate) === (funded > 0n) && (!didActivate || initial === 0n));
    check(delegated === units(snapshot.delegatedSun), '链上委托与本任务不符，不能动用其他委托。');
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
        if (tx.step === 'activate') exposure = integer(snapshot.activationFee) + integer(snapshot.activationBandwidthFee);
        if (tx.from === item.address && funds < exposure) exposure = funds;
        const outstanding = tx.step === 'delegate' ? BigInt(tx.units) : delegated;
        const release = outstanding && tx.step !== 'reclaim' ? BigInt(bytes(txFor('reclaim', outstanding))) * price : 0n;
        check(cost >= 0n && cost <= exposure && spent + exposure + reserve + release <= BigInt(budget.maxCost),
            '按当前单价预留资源不足时的费用后，已超出本次 TRX 预算。');
        const transfer = tx.step === 'activate' || tx.step === 'fund' ? BigInt(tx.units) : 0n;
        check(funded + transfer <= BigInt(budget.maxFunding), '激活及补费合计超出授权上限。');
        if (tx.from === feeAddress || release) {
            const required = tx.from === feeAddress ? transfer + (release ? exposure : cost) : 0n;
            check(payer.active && units(payer.sun) >= required + release, '请先激活并补足专用 TRX 手续费账户，含撤回委托的预留费用。');
        }
        return { ...context, ...budget, ...progress, snapshot, tx, energyBudget, bandwidth: bytes(tx), cost: String(cost) };
    };

    if (cleanup) {
        check(source.active && payer.active);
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
    if (!source.active) {
        check(!didActivate && !didDelegate && !didFund, '激活状态不符，拒绝重复激活。');
        const tx = txFor('activate', 1n);
        const net = BigInt(bytes(tx)) * integer(snapshot.activationBandwidthRate, 1);
        const charge = integer(snapshot.activationFee) +
            (integer(payer.bandwidth) < net ? integer(snapshot.activationBandwidthFee) : 0n);
        return finish(tx, 0, charge);
    }

    const energy = (integer(snapshot.energyRequired, 1) * 120n + 99n) / 100n;
    const feeLimit = energy * integer(energyPrice, 1);
    check(feeLimit <= units(snapshot.maxFeeLimit) && feeLimit <= 200n * trx, '合约能量预算超过节点或本机的 fee_limit 上限。');
    const token = txFor('token', expected, feeLimit);
    const uncovered = energy > BigInt(source.energy) ? energy - BigInt(source.energy) : 0n;
    const stake = didDelegate || didFund ? 0n : stakeForGap(snapshot, budget, uncovered);
    const bandwidth = netCost(source, bytes(token), bandwidthPrice);
    const burn = uncovered * BigInt(energyPrice) + bandwidth;
    if (stake) {
        const tx = txFor('delegate', stake);
        return finish(tx, Number(energy), netCost(payer, bytes(tx), bandwidthPrice));
    }
    if (funds < burn) {
        check(!didFund, '已补费后资源仍不足，请等待资源恢复或停止并回收，不能再次补款。');
        const tx = txFor('fund', burn - funds);
        return finish(tx, Number(energy), netCost(payer, bytes(tx), bandwidthPrice), burn);
    }
    return finish(token, Number(energy), burn);
}

// Re-run the same bounded policy in the signing process using only the supplied snapshot and approved limits.
export function assertTronPolicy(intent: TronIntent): void {
    const { scope, item, proofs, minimum, genesis, target, feeAddress, contract, transferred, cleanup,
        maxCost, maxFunding, maxDelegate, spent, funded, delegated, didFund, didDelegate, didActivate,
        didReclaim, didRefund, initialSun, tokenFee, snapshot, tx } = intent;
    const rebuilt = calculateTronIntent({ scope, item, proofs, minimum, genesis, target, feeAddress, contract, transferred, cleanup,
        ...(intent.previousSweep ? { previousSweep: intent.previousSweep } : {}) },
        snapshot, { maxCost, maxFunding, maxDelegate }, { spent, funded, delegated, didFund, didDelegate, didActivate,
            didReclaim, didRefund, initialSun, tokenFee }, tx.timestamp);
    check(isDeepStrictEqual(rebuilt, intent), '交易与本地重算的资源、补费或归集计划不符。');
}
