import { bytesToHex } from '@noble/hashes/utils.js';
import { isDeepStrictEqual } from 'node:util';
import { valid } from './sync-protocol.js';
import { tronAddressBytes } from './tron-codec.js';
import { amount, balance, block, capacity, heads, recheck, sameBlock, type Rpc } from './tron-node.js';
import type { TronAccount, TronBlock } from './tron.js';
import { InputError } from './wallet.js';

export interface StakeSnapshot extends TronAccount {
    energyStaked: string;
    bandwidthStaked: string;
    energyAvailable: string;
    bandwidthAvailable: string;
    withdrawing: string;
    withdrawable: string;
    delayDays: number;
    unfreezing: number;
    price: number;
    block: TronBlock;
}

function number(value: unknown): number {
    const result = Number(amount(value));
    valid(Number.isSafeInteger(result));
    return result;
}

function stakeOf(data: Record<string, unknown>, address: string, timestamp: number) {
    const sun = balance(data, address);
    const frozen = data.frozenV2 ?? [];
    const releases = data.unfrozenV2 ?? [];
    valid(Array.isArray(frozen) && frozen.length <= 3 && Array.isArray(releases) && releases.length <= 32);
    const stake = new Map<string, bigint>();
    for (const entry of frozen) {
        valid(entry && typeof entry === 'object');
        // Protobuf omits the default BANDWIDTH enum and zero amounts.
        const resource = entry.type ?? 'BANDWIDTH';
        valid(['BANDWIDTH', 'ENERGY', 'TRON_POWER'].includes(resource) && !stake.has(resource));
        stake.set(resource, amount(entry.amount ?? '0'));
    }
    let withdrawing = 0n;
    let withdrawable = 0n;
    let unfreezing = 0;
    for (const entry of releases) {
        valid(entry && typeof entry === 'object');
        const units = amount(entry.unfreeze_amount);
        const due = number(entry.unfreeze_expire_time);
        valid(due > 0 && units > 0n);
        if (due <= timestamp) withdrawable += units;
        else {
            withdrawing += units;
            unfreezing++;
        }
    }
    return {
        active: sun !== null, sun: sun ?? '0', energyStaked: String(stake.get('ENERGY') ?? 0n),
        bandwidthStaked: String(stake.get('BANDWIDTH') ?? 0n), withdrawing: String(withdrawing),
        withdrawable: String(withdrawable), unfreezing,
    };
}

/** Only the fee account is queried. Its own undelegated Stake 2.0 balance is the unstake limit. */
export async function stakeAccount(rpc: Rpc, feeAddress: string, genesis: string, locked?: TronBlock) {
    const address = bytesToHex(tronAddressBytes(feeAddress));
    const tip = await heads(rpc, genesis);
    if (locked) {
        valid(locked.height <= tip.confirmed.height);
        sameBlock(locked, await block(rpc, 'walletsolidity', locked.height));
    }
    const [full, solid, params] = await Promise.all([
        rpc('wallet', 'getaccount', { address }), rpc('walletsolidity', 'getaccount', { address }),
        rpc('wallet', 'getchainparameters'),
    ]);
    const state = stakeOf(solid, address, tip.confirmed.timestamp);
    if (!isDeepStrictEqual(state, stakeOf(full, address, tip.confirmed.timestamp))) {
        throw new InputError('TRX 专户余额或质押有未固化变化，请稍后查链。');
    }
    const parameter = (name: string): number => {
        valid(Array.isArray(params.chainParameter));
        const values = params.chainParameter.filter(row => row.key === name);
        valid(values.length === 1);
        const value = number(values[0].value);
        valid(value > 0);
        return value;
    };
    const [resources, energyAvailable, bandwidthAvailable]: [Record<string, unknown>, string, string] = state.active
        ? await Promise.all([rpc('wallet', 'getaccountresource', { address }),
            capacity(rpc, address, 1), capacity(rpc, address, 0)]) : [{}, '0', '0'];
    const remaining = (limit: unknown, used: unknown) => Math.max(0, number(limit ?? '0') - number(used ?? '0'));
    await recheck(rpc, tip);
    const snapshot: StakeSnapshot = {
        ...state, block: locked ?? tip.confirmed, price: parameter('getTransactionFee'),
        delayDays: parameter('getUnfreezeDelayDays'), energy: remaining(resources.EnergyLimit, resources.EnergyUsed),
        bandwidth: remaining(resources.NetLimit, resources.NetUsed),
        freeBandwidth: remaining(resources.freeNetLimit, resources.freeNetUsed), energyAvailable, bandwidthAvailable,
    };
    // Keep the extra network data for estimates out of the signed stake snapshot.
    return { snapshot, resources, parameter };
}
