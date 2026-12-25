import type { Scope } from '../contracts.js';
import type { LocalBoundary } from './previous-sweep.js';
import type { Item } from './sync-protocol.js';

export type EvmStep = 'eth' | 'fund' | 'token' | 'refund';
export const nativeGas = 21_000;
export const maxFundingGas = 500_000;
export const maxTokenGas = 200_000;
export const sponsorOverhead = 100_000;
export const sponsorLifetime = 15 * 60;

export function tokenGasAllowed(gas: number, sponsored: boolean): boolean {
    const overhead = sponsored ? sponsorOverhead : 0;
    return Number.isSafeInteger(gas) && gas > nativeGas + overhead && gas <= maxTokenGas + overhead;
}

export interface EvmProof {
    tx_hash: string;
    position: string;
    height: number;
    block_hash: string;
}

export interface EvmContext {
    sponsor?: { delegate: string; deadline: number };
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
    allowTopUp?: boolean;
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

/** Limits reconstructed from the last confirmed funding leg, never from the renderer. */
export interface EvmFundingBudget {
    sourceWei: bigint;
    sourceNonce: number;
    maxFeePerGas: bigint;
    maxPriorityFeePerGas: bigint;
    remainingCost: bigint;
    remainingFunding: bigint;
    allowTopUp: boolean;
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
    /** Returned only by the isolated signer. Split from the wire transaction before archival. */
    revokeSignature?: string;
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
    inspect(context: EvmContext, locked?: EvmSnapshot, funded?: EvmFundingBudget): Promise<EvmSnapshot>;
    broadcast(signed: EvmSigned, expires: number, beforeSend?: () => Promise<void>, intent?: EvmIntent): Promise<void>;
    status(intent: EvmIntent, signed: EvmSigned, reconcileNativeLog?: boolean): Promise<EvmStatus>;
}
