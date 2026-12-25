import type { Scope } from '../contracts.js';
import type { Assignment } from './sync-protocol.js';
import type { SignRequest } from './sign-request.js';
import type { EvmSignRequest } from './evm.js';
import type { TronSignRequest } from './tron.js';
import type { Signed } from './utxo.js';
import type { EvmSigned } from './evm.js';
import type { TronSigned } from './tron.js';

// Amounts always use atomic units. For tokens, nativePrice is micro-USDT per ETH or TRX.
export interface AutoSettings {
    target: string;
    nodeUrl: string;
    minimum: string;
    maxAmount: string;
    dailyAmount: string;
    maxCost: string;
    dailyCost: string;
    maxFunding: string;
    dailyFunding: string;
    maxDelegate: string;
    maxBandwidth?: string;
    allowCreate?: boolean;
    waitForResources?: boolean;
    allowTopUp?: boolean;
    sponsorDelegate?: string;
    nativePrice: string;
    maxFeeBps: number;
    maxRate: number;
    confirmations: number;
    intervalMinutes: number;
    durationMinutes: number | 'continuous' | 'unattended';
}

export interface AutoPolicy extends AutoSettings {
    walletId: string;
    scope: Scope;
    version: string;
    issuedAt: number;
    expires: number | null;
}

export type ChainRequest = SignRequest | EvmSignRequest | TronSignRequest;
export type ChainSigned = Signed | EvmSigned | TronSigned;
export interface AutoGrantRequest {
    kind: 'autoGrant';
    policy: AutoPolicy;
    backup: Uint8Array;
    password: string;
    passphrase: string;
    key: Uint8Array;
}
export interface AutoGrant { sealed: Uint8Array }
export interface AutoSignRequest extends AutoGrant {
    kind: 'autoSign';
    policy: AutoPolicy;
    key: Uint8Array;
    request: ChainRequest;
}

export interface AutoQuote extends Assignment {
    id: string;
    step: string;
    units: string;
    cost: string;
}
export interface AutoReport {
    phase?: 'idle' | 'checking' | 'confirming' | 'resources' | 'limit' | 'waiting' | 'stopped';
    scope: Scope;
    settings: AutoSettings | null;
    enabled: boolean;
    expires: number | null;
    next: number;
    checked: number;
    lastConfirmed: number;
    pending: number;
    pendingUnits: string;
    oldest: number;
    funded: number;
    failures: number;
    message: string;
    usedAmount: string;
    usedCost: string;
    usedFunding: string;
}
export interface AutoTrial {
    id: string;
    feeAddress: string | null;
    policy: AutoPolicy;
    verified: boolean;
    example: AutoQuote | null;
    count: number;
    units: string;
    message: string;
}
export type AutoAction =
    | { kind: 'autoStatus' | 'autoExport' }
    | { kind: 'autoTrial'; id: string; settings: AutoSettings }
    | { kind: 'autoEnable'; id: string; target: string; password: string; passphrase: string }
    | { kind: 'autoStop'; level: 'all' | 'network' | 'scope'; id: string };
export type AutoResult =
    | { kind: 'autoStatus'; rows: AutoReport[]; warnings: string[] }
    | { kind: 'autoTrial'; trial: AutoTrial }
    | { kind: 'autoExported'; count: number };
