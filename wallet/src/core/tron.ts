import type { Scope } from '../contracts.js';
import type { LocalBoundary } from './previous-sweep.js';
import type { Item } from './sync-protocol.js';

export const shastaGenesis = '0000000000000000de1aa88295e1fcf982742f773e0419c5a9c134c994a9059e';

export type TronStep = 'activate' | 'create' | 'delegate' | 'delegateBandwidth' | 'fund' | 'token' |
    'reclaim' | 'reclaimBandwidth' | 'refund';

export interface TronProof {
    tx_hash: string;
    position: string;
    height: number;
    block_hash: string;
}

export interface TronContext {
    previousSweep?: LocalBoundary;
    scope: Scope;
    item: Item;
    proofs: TronProof[];
    minimum: number;
    genesis: string;
    target: string;
    feeAddress: string;
    contract: string;
    transferred: boolean;
    cleanup: boolean;
}

export interface TronBlock {
    height: number;
    hash: string;
    timestamp: number;
}

export interface TronAccount {
    active: boolean;
    sun: string;
    energy: number;
    bandwidth: number;
    freeBandwidth: number;
}

export interface TronSnapshot {
    block: TronBlock;
    source: TronAccount;
    payer: TronAccount;
    tokenUnits: string;
    energyRequired: number;
    energyPrice: number;
    bandwidthPrice: number;
    activationFee: number;
    activationBandwidthFee: number;
    activationBandwidthRate: number;
    maxFeeLimit: string;
    delegatableSun: string;
    delegatedSun: string;
    totalEnergyLimit: string;
    totalEnergyWeight: string;
    delegatableBandwidthSun?: string;
    delegatedBandwidthSun?: string;
    totalNetLimit?: string;
    totalNetWeight?: string;
    newAccountFreeBandwidth?: number;
    bandwidthDebt?: number;
}

export interface TronBudget {
    maxCost: string;
    maxFunding: string;
    maxDelegate: string;
    maxBandwidth?: string;
    allowCreate?: boolean;
    waitForResources?: boolean;
}

export interface TronProgress {
    spent: string;
    funded: string;
    delegated: string;
    delegatedBandwidth?: string;
    didDelegateBandwidth?: boolean;
    didReclaimBandwidth?: boolean;
    didFund: boolean;
    didDelegate: boolean;
    didActivate: boolean;
    didReclaim: boolean;
    didRefund: boolean;
    initialSun: string;
    tokenFee: string;
}

export interface TronTx {
    step: TronStep;
    from: string;
    to: string;
    contract: string;
    units: string;
    feeLimit: string;
    block: TronBlock;
    timestamp: number;
    expiration: number;
}

export interface TronIntent extends TronContext, TronBudget, TronProgress {
    snapshot: TronSnapshot;
    tx: TronTx;
    energyBudget: number;
    bandwidth: number;
    cost: string;
}

export interface TronSignRequest {
    kind: 'tron';
    intent: TronIntent;
    expires: number;
    backup: Uint8Array;
    password: string;
    passphrase: string;
}

export interface TronSigned {
    txid: string;
    raw: string;
    rawData: string;
}

export interface TronStatus {
    state: 'unknown' | 'pending' | 'confirmed' | 'failed' | 'conflict' | 'expired';
    fee?: string;
    height?: number;
    blockHash?: string;
    confirmations?: number;
    energyUsed?: number;
    netUsed?: number;
}

export interface TronNode {
    inspect(context: TronContext, locked?: TronSnapshot, budget?: Pick<TronBudget, 'maxBandwidth' | 'waitForResources'>): Promise<TronSnapshot>;
    broadcast(signed: TronSigned, expires: number, beforeSend: () => Promise<void>, intent: TronIntent, automatic?: boolean): Promise<void>;
    status(intent: TronIntent, signed: TronSigned): Promise<TronStatus>;
}
