import type { Scope } from '../contracts.js';
import type { LocalBoundary } from './previous-sweep.js';
import type { Item } from './sync-protocol.js';

export type EvmStep = 'eth' | 'fund' | 'token' | 'refund';
export const nativeGas = 21_000;
export const maxFundingGas = 500_000;

export interface EvmProof {
    tx_hash: string;
    position: string;
    height: number;
    block_hash: string;
}

export interface EvmContext {
    previousSweep?: LocalBoundary;
    scope: Scope;
    item: Item;
    proofs: EvmProof[];
    minimum: number;
    target: string;
    feeAddress: string;
    contract: string | null;
    refund: boolean;
}

export interface EvmSnapshot {
    sourceWei: string;
    tokenUnits: string;
    sourceNonce: number;
    feeWei: string;
    feeNonce: number;
    gasLimit: number;
    fundingGasLimit?: number;
    maxFeePerGas: string;
    maxPriorityFeePerGas: string;
}

export interface EvmIntent extends EvmContext {
    step: EvmStep;
    snapshot: EvmSnapshot;
    gasLimit: number;
    maxFeePerGas: string;
    maxPriorityFeePerGas: string;
    from: string;
    nonce: number;
    units: string;
    maxCost: string;
    maxFunding: string;
    funded: string;
    spent: string;
}

export interface EvmSignRequest {
    kind: 'evm';
    intent: EvmIntent;
    expires: number;
    backup: Uint8Array;
    password: string;
    passphrase: string;
}

export interface EvmSigned {
    txid: string;
    raw: string;
}

export interface EvmStatus {
    state: 'unknown' | 'pending' | 'confirmed' | 'failed' | 'conflict';
    fee?: string;
    height?: number;
    blockHash?: string;
    confirmations?: number;
    reconciledNativeLog?: true;
}

export interface EvmNode {
    inspect(context: EvmContext, locked?: EvmSnapshot): Promise<EvmSnapshot>;
    broadcast(signed: EvmSigned, expires: number, beforeSend?: () => Promise<void>, intent?: EvmIntent): Promise<void>;
    status(intent: EvmIntent, signed: EvmSigned, reconcileNativeLog?: boolean): Promise<EvmStatus>;
}
