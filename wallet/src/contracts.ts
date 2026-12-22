import type { Branch, Environment } from './core/hd.js';
import type { Assignment, Binding, Item } from './core/sync-protocol.js';
import type { BalanceObservation } from './core/balances.js';
import type { ChainState, Quote } from './core/utxo.js';
import type { EvmStatus, EvmStep } from './core/evm.js';
import type { TronBudget, TronStatus, TronStep } from './core/tron.js';
import type { AutoAction, AutoResult } from './core/auto-types.js';
import type { MigrationSummary } from './core/migration-records.js';
import type { MainnetPermissions } from './core/mainnet.js';

export interface TronView extends TronBudget, Assignment {
    id: string;
    scope: Scope;
    step: TronStep;
    target: string;
    source: string;
    feeAddress: string;
    contract: string;
    from: string;
    to: string;
    units: string;
    tokenUnits: string;
    sourceSun: string;
    payerSun: string;
    energy: number;
    bandwidth: number;
    freeBandwidth: number;
    energyRequired: number;
    energyBudget: number;
    energyPrice: number;
    bandwidthPrice: number;
    bandwidthRequired: number;
    feeLimit: string;
    cost: string;
    spent: string;
    funded: string;
    delegated: string;
    timestamp: number;
    expiration: number;
    heightRef: number;
}

export interface TronPreview extends TronView {
    nodeUrl: string;
    expires: number;
    replay: string | null;
    replaces: string | null;
}

export interface TronRecord extends TronView, TronStatus {
    txid: string;
    next: boolean;
    cleanup: boolean;
    retry: boolean;
}

export type TronAction =
    | ({ kind: 'tronPlan'; id: string; ref: string; nodeUrl: string; target: string } & TronBudget)
    | { kind: 'tronCheck' | 'tronNext' | 'tronRetry' | 'tronCleanup'; id: string; nodeUrl: string }
    | { kind: 'tronConfirm'; id: string; target: string; password: string; passphrase: string }
    | { kind: 'tronHistory' | 'tronFeeAddress' | 'tronCancel' };

export interface EvmView extends Assignment {
    id: string;
    scope: Scope;
    created: string;
    step: EvmStep;
    source: string;
    target: string;
    contract: string | null;
    feeAddress: string;
    from: string;
    nonce: number;
    units: string;
    sourceWei: string;
    tokenUnits: string;
    feeWei: string;
    gasLimit: number;
    maxFeePerGas: string;
    maxPriorityFeePerGas: string;
    maxCost: string;
    maxFunding: string;
    funded: string;
    spent: string;
}

export interface EvmPreview extends EvmView {
    nodeUrl: string;
    expires: string;
    previous: string | null;
    replay: string | null;
}

export interface EvmRecord extends EvmView, EvmStatus {
    txid: string;
    next: 'token' | 'refund' | null;
}

export type EvmAction =
    | { kind: 'evmPlan'; id: string; ref: string; nodeUrl: string; target: string; maxCost: string; maxFunding: string }
    | { kind: 'evmNext' | 'evmRetry' | 'evmCheck'; id: string; nodeUrl: string }
    | { kind: 'evmConfirm'; id: string; target: string; password: string; passphrase: string }
    | { kind: 'evmCancel' | 'evmHistory' | 'evmFeeAddress' };

export interface SweepView extends Quote, Assignment {
    id: string;
    scope: Scope;
    target: string;
    rate: number;
    maxRate: number;
    maxFee: string;
    inputs: { txid: string; vout: number; index: number; address: string; units: string }[];
    created: string;
}

export interface SweepPreview extends SweepView {
    expires: string;
    nodeUrl: string;
    previous: string | null;
}

export interface SweepRecord extends SweepView, ChainState {
    txid: string;
    updated: string;
}

export type SweepAction =
    | { kind: 'planSweep'; id: string; refs: string[]; nodeUrl: string; target: string; maxRate: string; maxFee: string }
    | { kind: 'confirmSweep'; id: string; target: string; password: string; passphrase: string }
    | { kind: 'cancelSweep' }
    | { kind: 'sweepHistory' }
    | { kind: 'checkSweep'; id: string; nodeUrl: string }
    | { kind: 'retrySweep'; id: string; nodeUrl: string; target: string; password: string; passphrase: string };

export interface Scope {
    id: string;
    origin: string;
    binding: Binding;
    offline: boolean;
    /** Local sources and permanently paired channels have no pairing expiry. */
    timestamp: string | null;
}

export interface AddressPage {
    scope: Scope;
    next: boolean;
    page: number;
    total: number;
    checked: number;
    fresh: number;
    subtotal: string;
    oldest: string | null;
    rows: { item: Item; balance: BalanceObservation | null; stale: boolean; reserved: boolean; eligible: boolean; repeat?: boolean }[];
    warning?: string;
}

export type SyncAction =
    | { kind: 'sources' }
    | { kind: 'scanLocal'; fingerprint: string; first: number; last: number; nodeUrl: string; contractAddress: string }
    | { kind: 'deviceFingerprint'; id: string }
    | { kind: 'pairPreview'; origin: string; package: string }
    | { kind: 'manifestPreview'; origin: string }
    | { kind: 'confirmScope'; id: string }
    | { kind: 'forgetScope'; id: string }
    | { kind: 'syncPage'; id: string; page: number; refresh: boolean }
    | { kind: 'syncItem'; id: string; page: number; ref: string }
    | { kind: 'checkBalances'; id: string; page: number; nodeUrl: string; genesisHash: string; contractAddress: string };

export interface Setup {
    name: string;
    environment: Environment;
    passphrase: string;
}

export interface Summary {
    id: string;
    name: string;
    environment: Environment;
    createdAt: string;
    usesPassphrase: boolean;
    branches: Omit<Branch, 'xpub'>[];
}

export interface TestContracts {
    sepolia: string;
    shasta: string;
}

export interface MainnetStatus {
    kind: 'mainnetStatus';
    available: boolean;
    fees: { asset: 'ETH' | 'TRX'; address: string; path: string }[];
    rows: { scope: Scope; permissions: MainnetPermissions | null }[];
}

export interface MigrationInfo extends MigrationSummary {
    walletId: string;
    environment: Summary['environment'];
    createdAt: string;
    digest: string;
}

export interface MigrationCredentials {
    password: string;
    passphrase: string;
    migrationPassword: string;
}

export type Action =
    | AutoAction
    | TronAction
    | EvmAction
    | SyncAction
    | SweepAction
    | { kind: 'mainnetStatus' }
    | { kind: 'mainnetAuthorize'; id: string; permissions: MainnetPermissions }
    | { kind: 'mainnetDisable'; id: string }
    | { kind: 'create'; setup: Setup }
    | { kind: 'recover'; setup: Setup; phrase: string; expectedId: string }
    | { kind: 'reveal' }
    | { kind: 'verify'; answers: string[] }
    | { kind: 'save'; password: string }
    | { kind: 'open'; password: string; passphrase: string }
    | { kind: 'copyBackup' }
    | ({ kind: 'migrationExport' } & MigrationCredentials)
    | ({ kind: 'migrationPreview' } & MigrationCredentials)
    | { kind: 'migrationRestore'; id: string; confirmed: boolean }
    | { kind: 'exportConfig'; testContracts?: TestContracts }
    | { kind: 'address'; branch: number; index: number }
    | { kind: 'lock' };

export type Result =
    | AutoResult
    | MainnetStatus
    | { kind: 'guarded'; unattended?: boolean; recovering?: boolean }
    | { kind: 'tronFeeAddress'; address: string }
    | { kind: 'tronPreview'; plan: TronPreview }
    | { kind: 'tronRecords'; records: TronRecord[]; warning: string }
    | { kind: 'evmFeeAddress'; address: string }
    | { kind: 'evmPreview'; plan: EvmPreview }
    | { kind: 'evmRecords'; records: EvmRecord[]; warning: string }
    | { kind: 'sweepPreview'; plan: SweepPreview }
    | { kind: 'sweepRecords'; records: SweepRecord[]; warning?: string }
    | { kind: 'sources'; sources: Scope[] }
    | { kind: 'deviceFingerprint'; fingerprint: string }
    | { kind: 'scopePreview'; scope: Scope; count: number }
    | { kind: 'addresses'; data: AddressPage }
    | { kind: 'draft'; summary: Summary; positions: number[] }
    | { kind: 'words'; words: string[] }
    | { kind: 'verified' }
    | { kind: 'opened'; summary: Summary }
    | { kind: 'copied' }
    | { kind: 'migrationSaved'; info: MigrationInfo }
    | { kind: 'migrationPreview'; id: string; info: MigrationInfo }
    | { kind: 'migrationRestored'; info: MigrationInfo }
    | { kind: 'exported'; count: number }
    | { kind: 'address'; address: string }
    | { kind: 'locked' }
    | { kind: 'cancelled' }
    | { kind: 'error'; message: string };

export type UpdateCommand = 'check' | 'install' | 'later' | 'cancel' | 'show';
export interface UpdateStatus {
    phase: 'disabled' | 'idle' | 'unpaired' | 'checking' | 'current' | 'downloading' | 'ready' | 'later'
        | 'confirming' | 'waiting' | 'preparing' | 'installing' | 'updated' | 'incomplete' | 'failed';
    version?: string;
    percent?: number;
    reason?: 'check' | 'install' | 'busy' | 'pending' | 'changed';
}

export interface Desktop {
    update(command: UpdateCommand): Promise<UpdateStatus>;
    onUpdate(callback: (status: UpdateStatus) => void): void;
    request(action: Action): Promise<Result>;
    onLock(callback: () => void): void;
    onGuarded(callback: (unattended?: boolean, recovering?: boolean) => void): void;
}
