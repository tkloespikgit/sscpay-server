import type { Branch, Environment } from './core/hd.js';
import type { Assignment, Binding, Item } from './core/sync-protocol.js';
import type { BalanceObservation } from './core/balances.js';
import type { ChainState, Quote } from './core/utxo.js';
import type { EvmStatus, EvmStep } from './core/evm.js';
import type { TronBudget, TronStatus, TronStep } from './core/tron.js';
import type { AutoAction, AutoResult } from './core/auto-types.js';
import type { MigrationSummary } from './core/migration-records.js';
import type { MainnetPermissions } from './core/mainnet.js';
import type { StakeAction, StakeResult } from './core/tron-stake.js';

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
    delegatedBandwidth?: string;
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
    sponsor?: { delegate: string; deadline: number };
    revokeReserve?: string;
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
    allowTopUp?: boolean;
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
    revocation?: {
        state: 'watching' | 'waiting' | 'pending' | 'cleared' | 'conflict';
        readyAt?: number;
        txid?: string;
        fee?: string;
    };
    txid: string;
    next: 'token' | 'refund' | null;
}

export type EvmAction =
    | { kind: 'evmPlan'; id: string; ref: string; nodeUrl: string; target: string; maxCost: string; maxFunding: string; allowTopUp?: boolean; sponsorDelegate?: string }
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
    /** Local sources and permanent mainnet pairings have no pairing expiry. */
    timestamp: string | null;
}

export type PairingMode = 'readonly' | 'manual' | 'automatic';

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

export interface DashboardRow {
    scope: string;
    index: number;
    inputCount?: number;
    address: string;
    contract: string | null;
    units: string | null;
    state: 'pending' | 'inFlight' | 'review' | 'unconfirmed';
    reason: string;
    updated: number;
    reference: string;
    merchant: string | null;
}

export interface Dashboard {
    pendingUnits: string | null;
    pendingCount: number;
    inFlightUnits: string | null;
    inFlightCount: number;
    reviewCount: number;
    unconfirmedCount: number;
    total: number;
    checked: number;
    updated: number;
    complete: boolean;
    scopes: { id: string; label: string; total: number; updated: number; complete: boolean }[];
    rows: DashboardRow[];
    revocations: NonNullable<EvmRecord['revocation']>[];
    last: { at: number; indices: number[]; units: string; fee: string; automatic: boolean; txid: string; target: string } | null;
    recent: { at: number; indices: number[]; units: string }[];
    reports: Record<'today' | 'day' | 'week' | 'month' | 'all', {
        units: string; fee: string; success: number; failed: number;
    }>;
    historyComplete: boolean;
    warning: string;
}

export type SyncAction =
    | { kind: 'dashboard'; fingerprint: string; refresh: boolean }
    | { kind: 'networkSettings' }
    | { kind: 'saveNetwork'; network: string; nodeUrl: string; apiKey?: string }
    | { kind: 'testNetwork'; network: string; nodeUrl: string; apiKey?: string }
    | { kind: 'sources' }
    | { kind: 'scanLocal'; fingerprint: string; first: number; last: number; nodeUrl: string; contractAddress: string }
    | { kind: 'deviceFingerprint'; id: string }
    | { kind: 'pairPreview'; origin: string; package: string }
    | { kind: 'manifestPreview'; origin: string }
    | { kind: 'confirmScope'; id: string }
    | { kind: 'forgetScope'; id: string }
    | { kind: 'syncPage'; id: string; page: number; refresh: boolean }
    | { kind: 'syncItem'; id: string; page: number; ref: string }
    | { kind: 'checkBalances'; id: string; page: number; nodeUrl: string; contractAddress: string };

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

export interface DesktopPreferences {
    idleMinutes: number;
    lockOnMinimize: boolean;
    closeToTray: boolean;
    allowRemoteDisplay: boolean;
    notifications: boolean;
    startup: boolean;
    startHidden: boolean;
}

export interface PreferenceStatus extends DesktopPreferences {
    kind: 'preferences';
    notificationsAvailable: boolean;
    startupAvailable: boolean;
    startupRequired: boolean;
}

export interface Guarded {
    kind: 'guarded';
    cleanupOnly?: boolean;
    unattended?: boolean;
    recovering?: boolean;
    running?: boolean;
    needsBackup?: boolean;
}

export interface WalletProfile {
    name: string;
    lowEth: string;
    lowTrx: string;
    lowCapacity: number;
    scanMinutes: number;
    targets: { fingerprint: string; scope: string; address: string; note: string }[];
}

export type ProfileAction =
    | { kind: 'walletProfile' }
    | ({ kind: 'saveProfile' } & Omit<WalletProfile, 'targets'>)
    | { kind: 'saveTarget'; fingerprint: string; scope: string; address: string; note: string;
        confirm: string; password: string; passphrase: string }
    | { kind: 'feeSnapshot'; network: string; nodeUrl: string };

export interface FeeSnapshot {
    balance?: string;
    rate?: string;
    capacity?: number | null;
    energy?: number;
    bandwidth?: number;
    staked?: string;
    reason?: string;
}

export type Action =
    | ProfileAction
    | { kind: 'protectSensitive' | 'finishSensitive' }
    | { kind: 'preferences' }
    | ({ kind: 'savePreferences' } & DesktopPreferences)
    | { kind: 'lockView' }
    | { kind: 'unlockView'; password: string; passphrase?: string }
    | { kind: 'quit' }
    | StakeAction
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
    | { kind: 'protected' | 'protectionRestored' }
    | { kind: 'walletProfile'; profile: WalletProfile }
    | { kind: 'feeSnapshot'; data: FeeSnapshot }
    | StakeResult
    | AutoResult
    | MainnetStatus
    | Guarded
    | PreferenceStatus
    | { kind: 'tronFeeAddress'; address: string }
    | { kind: 'tronPreview'; plan: TronPreview }
    | { kind: 'tronRecords'; records: TronRecord[]; warning: string }
    | { kind: 'evmFeeAddress'; address: string }
    | { kind: 'evmPreview'; plan: EvmPreview }
    | { kind: 'evmRecords'; records: EvmRecord[]; warning: string }
    | { kind: 'sweepPreview'; plan: SweepPreview }
    | { kind: 'sweepRecords'; records: SweepRecord[]; warning?: string }
    | { kind: 'networkSettings'; nodes: Record<string, string> }
    | { kind: 'networkChecked' }
    | { kind: 'sources'; sources: Scope[] }
    | { kind: 'deviceFingerprint'; fingerprint: string }
    | { kind: 'scopePreview'; scope: Scope; count: number }
    | { kind: 'batchPreview'; id: string; scopes: Scope[]; mode: PairingMode }
    | { kind: 'batchPaired'; sources: Scope[]; pairedIds: string[]; failures: { id: string; message: string }[] }
    | { kind: 'addresses'; data: AddressPage }
    | { kind: 'dashboard'; data: Dashboard }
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
    onGuarded(callback: (unattended?: boolean, recovering?: boolean, cleanupOnly?: boolean,
        running?: boolean, needsBackup?: boolean) => void): void;
}
