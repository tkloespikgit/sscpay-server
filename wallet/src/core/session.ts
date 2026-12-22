import { basename } from 'node:path';
import { isDeepStrictEqual } from 'node:util';
import { BackupFileExistsError, decryptBackup, encryptBackup, readBackupFile, writeBackupFile } from './backup.js';
import { derivePublicAddress, feePath } from './hd.js';
import { activateMainnet, clearMainnet, mainnetGrant, type MainnetPermissions } from './mainnet.js';
import { fields, ref, valid } from './sync-protocol.js';
import { LocalFileExistsError, LocalFilePublishedError, writeNewLocalFile } from './local-file.js';
import { createPaymentConfig } from './payment-config.js';
import type { WalletSync } from './sync.js';
import type { ManualSweeps } from './manual-sweeps.js';
import type { EvmSweeps } from './evm-sweeps.js';
import type { TronSweeps } from './tron-sweeps.js';
import type { AutoRunner } from './auto-runner.js';
import { feeAccounts, InputError, newDraft, restoreBackup, verifyWords, type Draft, type PublicWallet } from './wallet.js';
import type { Action, MainnetStatus, MigrationInfo, Result, Scope } from '../contracts.js';
import type { WalletMigration } from './migration.js';

export interface FilePicker {
    readonly testnetOnly?: boolean;
    open(): Promise<string | undefined>;
    save(id: string): Promise<string | undefined>;
    saveConfig(): Promise<string | undefined>;
    saveMigration?(walletId: string): Promise<string | undefined>;
    openMigration?(): Promise<string | undefined>;
    confirmMigration?(info: MigrationInfo): Promise<boolean>;
    approveMainnet?(scope: Scope, permissions: MainnetPermissions, walletId: string, payer: string | null): Promise<boolean>;
}

export class WalletSession {
    private draft?: Draft | undefined;
    private opened?: PublicWallet | undefined;
    private encrypted?: Buffer | undefined;
    private verified = false;
    private revealed = false;
    private attempts = 0;
    private generation = 0;
    private busy = false;
    private background = false;
    private guarded = false;

    constructor(private readonly picker: FilePicker, private readonly sync?: WalletSync, private readonly sweeps?: ManualSweeps,
        private readonly evm?: EvmSweeps, private readonly tron?: TronSweeps, private readonly auto?: AutoRunner,
        private readonly migration?: WalletMigration) {}

    lock(): void {
        clearMainnet();
        this.auto?.lock();
        this.guarded = false;
        this.clearManual();
        this.opened = undefined;
    }

    // A power transition must not be interpreted as the owner revoking automatic signing.
    suspend(): void {
        clearMainnet();
        this.auto?.suspend();
        this.guarded = false;
        this.clearManual();
        this.opened = undefined;
    }

    get unattended(): boolean { return this.auto?.unattended === true; }

    get needsScreenLock(): boolean { return !this.guarded || this.auto?.sessionOnly === true; }

    screenLock(): boolean {
        if (!this.opened || !this.unattended) {
            this.suspend();
            return false;
        }
        this.auto?.protect();
        this.guarded = true;
        this.clearManual();
        return true;
    }

    async resume(): Promise<boolean> {
        if (this.busy || this.background || this.unlocked || !this.auto || !this.picker.approveMainnet) return false;
        const generation = this.generation;
        this.busy = true;
        try {
            const wallet = await this.auto.restore();
            if (generation !== this.generation || !wallet) return false;
            this.opened = wallet;
            this.guarded = true;
            return true;
        } finally {
            this.busy = false;
        }
    }

    private async mainnetStatus(wallet: PublicWallet): Promise<MainnetStatus> {
        const sources = await this.sync?.execute(wallet, { kind: 'sources' });
        const { feeAddress, tronFeeAddress } = feeAccounts(wallet);
        const rows = sources?.kind === 'sources' ? sources.sources.filter(s => !s.offline)
            .map(scope => ({ scope, permissions: mainnetGrant(scope)?.permissions ?? null })) : [];
        return { kind: 'mainnetStatus', rows, available: Boolean(this.sync && this.picker.approveMainnet), fees: [
            { asset: 'ETH', address: feeAddress, path: feePath('mainnet', 'ETH') },
            { asset: 'TRX', address: tronFeeAddress, path: feePath('mainnet', 'TRX') },
        ] };
    }

    private clearManual(): void {
        this.migration?.clear();
        this.tron?.lock();
        this.evm?.lock();
        this.sweeps?.lock();
        this.sync?.lock();
        this.generation++;
        this.draft = undefined;
        this.encrypted?.fill(0);
        this.encrypted = undefined;
        this.verified = false;
        this.revealed = false;
        this.attempts = 0;
    }

    hide(): boolean {
        if (!this.auto?.active || this.busy || !this.opened) return false;
        this.guarded = true;
        this.clearManual();
        return true;
    }

    get unlocked(): boolean { return Boolean(this.draft || this.opened || this.busy || this.migration?.reviewing); }

    get finished(): boolean { return this.guarded && !this.auto?.active; }

    // Do not stack an install prompt on top of another operation or lose a pending backup.
    // An existing automatic task can finish reconciliation in the separate waiting phase.
    get canPrepareUpdate(): boolean { return !this.busy && !this.draft && !this.migration?.reviewing; }

    get working(): boolean { return this.busy || this.background; }

    async tick(): Promise<void> {
        this.auto?.expire();
        if (this.opened && !this.busy && !this.background) this.sync?.report?.(this.opened);
        if (this.busy || this.background || !this.opened || !this.auto?.active) return;
        this.background = true;
        try { await this.auto.tick(this.opened); } finally { this.background = false; }
    }

    async request(action: Action): Promise<Result> {
        if (action?.kind === 'lock') {
            this.lock();
            return { kind: 'locked' };
        }
        if (this.guarded) return this.unattended ? { kind: 'guarded', unattended: true } : { kind: 'guarded' };
        if (action?.kind === 'autoStop' && this.opened && this.auto) {
            try { this.auto.stop(action); } catch { return { kind: 'error', message: '关闭范围不正确。' }; }
            return this.request({ kind: 'autoStatus' });
        }
        if (this.background && !['autoStatus', 'autoExport', 'sources'].includes(action?.kind)) {
            return { kind: 'error', message: '正在核查自动任务，请稍后重试。紧急停止仍可用。' };
        }
        if (this.busy) return { kind: 'error', message: '上一项操作尚未完成。' };
        this.busy = true;
        const generation = this.generation;
        try {
            const result = await this.execute(action, generation);
            if (generation !== this.generation) return { kind: 'locked' };
            if (this.opened && ['checkSweep', 'evmCheck', 'tronCheck', 'confirmScope', 'syncPage'].includes(action.kind)
                && result.kind !== 'error') {
                this.sync?.report?.(this.opened, ['checkSweep', 'evmCheck', 'tronCheck', 'confirmScope'].includes(action.kind)
                    || (action.kind === 'syncPage' && action.refresh && result.kind === 'addresses' && !result.data.next));
            }
            if (result.kind === 'migrationSaved' || result.kind === 'migrationRestored' || result.kind === 'locked') this.lock();
            return result;
        } catch (error) {
            if (generation !== this.generation) return { kind: 'locked' };
            if (error instanceof InputError || error instanceof BackupFileExistsError) {
                return { kind: 'error', message: error.message };
            }
            const message = action?.kind === 'open'
                ? '无法读取备份。请选择本地、完整的 SSCPay Wallet 备份文件。'
                : '未能完成操作。请检查文件位置、权限和格式，保留原备份。';
            return { kind: 'error', message };
        } finally {
            this.busy = false;
        }
    }

    private async execute(action: Action, generation: number): Promise<Result> {
        const active = () => this.generation === generation;
        const draft = this.draft;
        const opened = this.opened;
        if (this.migration?.reviewing && action.kind !== 'migrationRestore') {
            throw new InputError('请先完成本次换机确认或退出并清除。');
        }
        if (this.auto?.active && !['mainnetStatus', 'mainnetDisable', 'sources', 'deviceFingerprint', 'syncPage', 'syncItem', 'checkBalances', 'sweepHistory',
            'evmHistory', 'tronHistory', 'checkSweep', 'evmCheck', 'tronCheck', 'evmFeeAddress', 'tronFeeAddress', 'address',
            'autoStatus', 'autoExport', 'autoTrial', 'autoEnable'].includes(action.kind)) {
            throw new InputError('请先关闭自动归集，再执行手动操作或变更配对。');
        }
        switch (action.kind) {
            case 'migrationExport':
            case 'migrationPreview':
            case 'migrationRestore': {
                if (!this.migration) throw new InputError('本机记录库不可用，无法安全迁移。请保留原设备及备份。');
                if (action.kind === 'migrationExport') {
                    if (!opened || !this.encrypted) break;
                    return this.migration.save(opened, this.encrypted, action, this.picker, active);
                }
                if (opened || draft) break;
                if (action.kind === 'migrationPreview') return this.migration.preview(action, this.picker, active);
                fields(action, ['kind', 'id', 'confirmed']);
                return this.migration.restore(action.id, action.confirmed, this.picker, active);
            }
            case 'mainnetStatus':
            case 'mainnetDisable':
            case 'mainnetAuthorize': {
                if (!opened || !this.encrypted || opened.summary.environment !== 'mainnet') break;
                if (action.kind === 'mainnetStatus') {
                    fields(action, ['kind']);
                    return this.mainnetStatus(opened);
                }
                ref(action.id);
                this.sweeps?.lock();
                this.evm?.lock();
                this.tron?.lock();
                if (action.kind === 'mainnetDisable') {
                    fields(action, ['kind', 'id']);
                    this.auto?.stop({ kind: 'autoStop', level: 'scope', id: action.id });
                    clearMainnet(action.id);
                    return this.mainnetStatus(opened);
                }
                if (!this.sync || !this.picker.approveMainnet) throw new InputError('本次启动未开放主网交易。');
                fields(action, ['kind', 'id', 'permissions']);
                const permissions = structuredClone(action.permissions);
                fields(permissions, ['auto', 'fund', 'delegate']);
                valid(Object.values(permissions).every(value => typeof value === 'boolean'));
                const scope = await this.sync.approvalScope(opened, action.id);
                if (!active()) return { kind: 'locked' };
                const token = scope.binding.asset === 'USDT';
                const tron = scope.binding.network === 'tron-mainnet';
                valid((!permissions.fund || token) && (!permissions.delegate || tron));
                const fees = feeAccounts(opened);
                const payer = token ? (tron ? fees.tronFeeAddress : fees.feeAddress) : null;
                if (!await this.picker.approveMainnet(structuredClone(scope), structuredClone(permissions), opened.summary.id, payer)) {
                    return { kind: 'cancelled' };
                }
                if (!active()) return { kind: 'locked' };
                activateMainnet(scope, permissions);
                return this.mainnetStatus(opened);
            }
            case 'autoStatus':
            case 'autoExport':
            case 'autoTrial':
            case 'autoEnable': {
                if (!opened || !this.encrypted) break;
                if (!this.auto) throw new InputError('本机自动归集存储不可用。');
                // A prior manual preview cannot outlive a change of signing mode.
                if (action.kind === 'autoEnable') {
                    this.sweeps?.lock();
                    this.evm?.lock();
                    this.tron?.lock();
                }
                return this.auto.execute(opened, this.encrypted, action);
            }
            case 'tronPlan':
            case 'tronNext':
            case 'tronRetry':
            case 'tronCleanup':
            case 'tronConfirm':
            case 'tronCheck':
            case 'tronHistory':
            case 'tronCancel':
            case 'tronFeeAddress': {
                if (!opened || !this.encrypted) break;
                if (!this.tron) throw new InputError('本地交易存储不可用，已暂停 TRON 操作。');
                return this.tron.execute(opened, this.encrypted, action);
            }
            case 'evmPlan':
            case 'evmNext':
            case 'evmRetry':
            case 'evmConfirm':
            case 'evmCheck':
            case 'evmHistory':
            case 'evmCancel':
            case 'evmFeeAddress': {
                if (!opened || !this.encrypted) break;
                if (!this.evm) throw new InputError('本地交易存储不可用，已暂停 Ethereum 操作。');
                return this.evm.execute(opened, this.encrypted, action);
            }
            case 'planSweep':
            case 'confirmSweep':
            case 'cancelSweep':
            case 'sweepHistory':
            case 'checkSweep':
            case 'retrySweep': {
                if (!opened || !this.encrypted) break;
                if (!this.sweeps) throw new InputError('归集存储不可用，已暂停交易操作。');
                return this.sweeps.execute(opened, this.encrypted, action);
            }
            case 'sources':
            case 'deviceFingerprint':
            case 'scanLocal':
            case 'pairPreview':
            case 'manifestPreview':
            case 'confirmScope':
            case 'forgetScope':
            case 'syncPage':
            case 'syncItem':
            case 'checkBalances': {
                if (!opened) break;
                if (!this.sync) throw new InputError('本地同步目录不可用，请检查文件权限。');
                return this.sync.execute(opened, action);
            }
            case 'create':
            case 'recover': {
                if (draft || opened) break;
                if (this.picker.testnetOnly && action.setup.environment !== 'testnet') {
                    throw new InputError('测试发布版仅支持测试网络，请勿使用正式钱包助记词。');
                }
                const recovery = action.kind === 'recover'
                    ? { phrase: action.phrase, expectedId: action.expectedId } : undefined;
                this.draft = newDraft(action.setup, recovery);
                this.verified = Boolean(recovery);
                return { kind: 'draft', summary: this.draft.summary, positions: this.draft.positions };
            }
            case 'reveal': {
                if (!draft || this.verified) break;
                this.revealed = true;
                return { kind: 'words', words: draft.payload.phrase.split(' ') };
            }
            case 'verify': {
                if (!draft || this.verified || !this.revealed) break;
                if (!verifyWords(draft, action.answers)) {
                    if (++this.attempts >= 5) {
                        this.lock();
                        return { kind: 'locked' };
                    }
                    throw new InputError('单词不一致，请根据记录重新核对。连续 5 次失败将清除本次创建。');
                }
                this.verified = true;
                return { kind: 'verified' };
            }
            case 'save': {
                if (!draft || !this.verified) break;
                const password = action.password;
                if (typeof password !== 'string' || password.length > 512 || !password.isWellFormed() ||
                    [...password].length < 12 || [...password].length > 256 || !password.trim()) {
                    throw new InputError('请设置 12 至 256 个字符的非空白备份密码。');
                }
                const path = await this.picker.save(draft.summary.id);
                if (!path || !active()) return { kind: 'cancelled' };
                const bytes = await encryptBackup(draft.payload, password);
                if (!active()) return { kind: 'locked' };
                await writeBackupFile(path, bytes);
                if (!active()) return { kind: 'locked' };
                const written = await readBackupFile(path);
                if (!active()) return { kind: 'locked' };
                if (!written.equals(bytes) || !isDeepStrictEqual(await decryptBackup(written, password), draft.payload)) {
                    throw new InputError('文件写入后未通过回读验证。请改用新的本地文件。');
                }
                if (!active()) return { kind: 'locked' };
                this.encrypted = written;
                this.opened = { summary: draft.summary, branches: draft.branches,
                    ...(draft.mainnetFees ? { mainnetFees: draft.mainnetFees } : {}),
                    ...(draft.feeAddress ? { feeAddress: draft.feeAddress } : {}),
                    ...(draft.tronFeeAddress ? { tronFeeAddress: draft.tronFeeAddress } : {}) };
                this.draft = undefined;
                return { kind: 'opened', summary: draft.summary };
            }
            case 'open': {
                if (opened || draft) break;
                const path = await this.picker.open();
                if (!path || !active()) return { kind: 'cancelled' };
                const bytes = await readBackupFile(path);
                if (!active()) return { kind: 'locked' };
                const recovered = await restoreBackup(bytes, action.password, action.passphrase);
                if (!active()) return { kind: 'locked' };
                if (this.picker.testnetOnly && recovered.summary.environment !== 'testnet') {
                    bytes.fill(0);
                    throw new InputError('测试发布版仅支持测试网络，无法打开正式钱包。');
                }
                this.encrypted = bytes;
                this.opened = recovered;
                return { kind: 'opened', summary: recovered.summary };
            }
            case 'copyBackup': {
                if (!opened || !this.encrypted) break;
                const path = await this.picker.save(opened.summary.id);
                if (!path || !active()) return { kind: 'cancelled' };
                const copy = Buffer.from(this.encrypted);
                await writeBackupFile(path, copy);
                if (!active()) return { kind: 'locked' };
                if (!(await readBackupFile(path)).equals(copy)) throw new InputError('备份副本未通过回读校验。');
                return { kind: 'copied' };
            }
            case 'exportConfig': {
                if (!opened || Object.getPrototypeOf(action) !== Object.prototype ||
                    Object.keys(action).some(key => key !== 'kind' && key !== 'testContracts')) break;
                const { json, count } = createPaymentConfig(opened.summary.environment, opened.branches, action.testContracts);
                const path = await this.picker.saveConfig();
                if (!path || !active()) return { kind: 'cancelled' };
                if (!path.toLowerCase().endsWith('.json') || /\.backup\./i.test(basename(path))) {
                    throw new InputError('请选择 .json 文件名，名称中不要包含 .backup。');
                }
                try {
                    await writeNewLocalFile(path, Buffer.from(json, 'utf8'), active);
                } catch (error) {
                    if (error instanceof LocalFileExistsError) throw new InputError('配置文件已存在，请选择新文件名。');
                    if (error instanceof LocalFilePublishedError) throw new InputError('配置已写入，但未完成目录同步或清理，请检查文件。');
                    throw new InputError('无法保存配置，请选择支持硬链接的本地目录和未使用的文件名。');
                }
                return { kind: 'exported', count };
            }
            case 'address': {
                if (!opened || !Number.isSafeInteger(action.branch)) break;
                const branch = opened.branches[action.branch];
                if (!branch || !Number.isSafeInteger(action.index) || action.index < 0 || action.index > 2147483647) {
                    throw new InputError('索引应为 0 到 2147483647 之间的整数。');
                }
                return { kind: 'address', address: derivePublicAddress(branch, action.index) };
            }
        }
        throw new InputError('此操作在当前步骤不可用，请检查钱包状态。');
    }
}
