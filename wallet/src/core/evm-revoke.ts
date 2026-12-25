import type { Scope } from '../contracts.js';
import type { EvmIntent, EvmSigned, EvmStatus } from './evm.js';

export const revokeBatchSize = 10;
export const revokeDelay = 10 * 60_000;
export const revokeGas = (size: number): number => 21_000 + 25_000 * size;

export function revokeGroupKey(intent: EvmIntent): string {
    return JSON.stringify([intent.scope.id, intent.item.merchant_id, intent.item.assignment_id, intent.feeAddress,
        intent.target, intent.contract, intent.sponsor?.delegate]);
}

export interface RevokeItem {
    id: string;
    intent: EvmIntent;
    signed: EvmSigned;
    signature: string;
}

export interface RevokePlan {
    items: RevokeItem[];
    nonce: number;
    gasLimit: number;
    maxFeePerGas: string;
    maxPriorityFeePerGas: string;
}

export interface RevokeBatch {
    plan: RevokePlan;
    signed: EvmSigned;
}

export interface RevokeNode {
    inspectRevoke(items: RevokeItem[]): Promise<{ plan: RevokePlan | null; cleared: string[]; conflicts?: string[] }>;
    broadcastRevoke(batch: RevokeBatch, guard: () => void): Promise<void>;
    revokeStatus(batch: RevokeBatch): Promise<{ status: EvmStatus; cleared: string[] }>;
}

export interface RevokeGrantRequest {
    kind: 'revokeGrant';
    scope: Scope;
    walletId: string;
    key: Uint8Array;
    backup: Uint8Array;
    password: string;
    passphrase: string;
}

export interface RevokeSignRequest {
    kind: 'revokeSign';
    scope: Scope;
    walletId: string;
    key: Uint8Array;
    sealed: Uint8Array;
    plan: RevokePlan;
    expires: number;
}
