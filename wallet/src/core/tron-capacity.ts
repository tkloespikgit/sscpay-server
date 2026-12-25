import { tronEnergyEstimate, tronMaxCost, tronMaxDelegate } from './tron-defaults.js';
import { amount } from './tron-node.js';
import { bufferedEnergy, bytes, stakeRequired } from './tron-policy.js';
import type { stakeAccount } from './tron-stake-node.js';
import type { TronStep } from './tron.js';
import { InputError } from './wallet.js';

export interface TronCapacity {
    count: number | null;
    reason: string;
    energyPerOrder: number;
}

const energy = bufferedEnergy(tronEnergyEstimate);
const trx = 1_000_000n;

// No recovery or reuse between orders. Only undelegated Stake 2.0 principal can be lent.
function orders(staked: string, available: string, perOrder: bigint): bigint {
    const own = amount(staked);
    const usable = amount(available);
    return (own < usable ? own : usable) / perOrder;
}

/** New addresses, direct activation and resource delegation only. Never used to authorize a transaction. */
export function estimateCapacity({ snapshot, resources, parameter }: Awaited<ReturnType<typeof stakeAccount>>,
    feeAddress: string, contract: string | null): TronCapacity {
    const result = (count: bigint | null, reason: string) =>
        ({ count: count === null ? null : Number(count), reason, energyPerOrder: Number(energy) });
    if (!snapshot.active) return result(0n, '请先激活 TRX 专户');
    if (!contract) return result(null, '缺少 USDT 合约地址');
    if (!amount(snapshot.energyAvailable) || !amount(snapshot.energyStaked)) return result(0n, '专户暂无可委托能量');
    try {
        const feeLimit = energy * BigInt(parameter('getEnergyFee'));
        if (feeLimit > BigInt(parameter('getMaxFeeLimit')) || feeLimit > 200n * trx) {
            return result(0n, '预计合约能量费用超过交易上限');
        }
        const stake = (gap: bigint, type: 'Energy' | 'Net') => stakeRequired(gap,
            String(amount(resources[`Total${type}Limit`])), String(amount(resources[`Total${type}Weight`])));
        const energyStake = stake(energy, 'Energy');
        if (energyStake > BigInt(tronMaxDelegate)) return result(0n, '单笔能量委托超过 10,000 TRX 上限');

        // Addresses and token calldata have fixed widths. Only measure wire sizes using known addresses.
        const { block, price } = snapshot;
        const size = (step: TronStep, units: bigint) => BigInt(bytes({
            step, from: feeAddress, to: contract, contract, units: String(units), feeLimit: step === 'token' ? String(feeLimit) : '0',
            block, timestamp: block.timestamp, expiration: block.timestamp + 180_000,
        }));
        const tokenBytes = size('token', 1n);
        // A new address gets the full free quota. Partial free bandwidth cannot be combined with delegated units.
        const netStake = amount(resources.freeNetLimit ?? '0') >= tokenBytes ? 0n : stake(tokenBytes, 'Net');
        if (netStake > BigInt(tronMaxDelegate)) return result(0n, '单笔带宽委托超过 10,000 TRX 上限');

        // Mirror the pre-activation policy: reserve a full burn for each delegation and return, even with free bandwidth.
        const leaseBytes = size('delegate', energyStake) + size('reclaim', energyStake) +
            (netStake ? size('delegateBandwidth', netStake) + size('reclaimBandwidth', netStake) : 0n);
        const cost = BigInt(parameter('getCreateNewAccountFeeInSystemContract')) +
            BigInt(parameter('getCreateAccountFee')) + leaseBytes * BigInt(price);
        if (cost > BigInt(tronMaxCost)) return result(0n, '激活和委托回收费用预留超过默认每笔 3 TRX');

        const energyOrders = orders(snapshot.energyStaked, snapshot.energyAvailable, energyStake);
        const netOrders = netStake ? orders(snapshot.bandwidthStaked, snapshot.bandwidthAvailable, netStake) : energyOrders;
        const paidOrders = amount(snapshot.sun) / cost;
        if (paidOrders < energyOrders && paidOrders < netOrders) return result(paidOrders, '受专户可用 TRX 余额限制');
        if (netOrders < energyOrders) return result(netOrders, '受可委托带宽限制');
        return result(energyOrders, '受可委托能量限制');
    } catch (error) {
        if (!(error instanceof InputError)) throw error;
        return result(null, '节点费率或全网资源数据不完整');
    }
}
