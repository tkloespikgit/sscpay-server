import type { Intent } from './sign-request.js';
import type { Branch } from './hd.js';
import type { Item } from './sync-protocol.js';

export interface UtxoInput {
    txid: string;
    vout: number;
    units: string;
    address: string;
    index: number;
    raw: string;
}

export interface Spend {
    branch: Branch;
    inputs: UtxoInput[];
    target: string;
    rate: number;
    maxRate: number;
    maxFee: string;
}

export interface Quote {
    total: string;
    fee: string;
    output: string;
    vsize: number;
}

export interface Signed extends Quote {
    txid: string;
    raw: string;
}

export interface ChainState {
    state: 'unknown' | 'pending' | 'conflict' | 'confirmed';
    height?: number;
    blockHash?: string;
    confirmations?: number;
}

export interface FundingProof {
    txid: string;
    vout: number;
    height: number;
    blockHash: string;
    minimum: number;
}

export interface Inspection {
    inputs: UtxoInput[];
    rate: number;
    blocks: { height: number; blockHash: string; confirmations: number }[];
}

export interface UtxoNode {
    inspect(items: Item[]): Promise<Inspection>;
    broadcast(signed: Signed, expires: number, beforeSend?: () => Promise<void>, intent?: Intent): Promise<void>;
    status(spend: Spend, signed: Signed): Promise<ChainState>;
}
