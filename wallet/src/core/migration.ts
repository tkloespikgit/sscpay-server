import { createHash, randomBytes } from 'node:crypto';
import { isDeepStrictEqual } from 'node:util';
import type { MigrationCredentials, MigrationInfo, Result } from '../contracts.js';
import { decryptMigration, encryptMigration, migrationFileLimit, migrationPayloadLimit, readBackupFile, writeBackupFile } from './backup.js';
import { LocalFileExistsError, LocalFilePublishedError, readLocalFile, writeNewLocalFile } from './local-file.js';
import { assertWalletEnvironment, type FilePicker } from './session.js';
import type { SecretStorage } from './sync.js';
import { fields, timestamp, valid } from './sync-protocol.js';
import type { SyncStore } from './sync-store.js';
import { InputError, restoreBackup, type PublicWallet } from './wallet.js';

interface Pending {
    id: string;
    expires: number;
    wallet: PublicWallet;
    backup: Buffer;
    records: unknown;
    info: MigrationInfo;
}

function digest(bytes: Buffer): string {
    return createHash('sha256').update(bytes).digest('hex');
}

function credentials(value: MigrationCredentials): void {
    fields(value, ['kind', 'password', 'passphrase', 'migrationPassword']);
    const { migrationPassword, password, passphrase } = value;
    if (typeof migrationPassword !== 'string' || !migrationPassword.isWellFormed() || !migrationPassword.trim()
        || migrationPassword.length > 512 || [...migrationPassword].length < 12 || [...migrationPassword].length > 256
        || migrationPassword === password || migrationPassword === passphrase) {
        throw new InputError('请使用独立的 12 至 256 字符迁移密码，不能与备份密码或附加口令相同。');
    }
}

/** Only the main process handles the encrypted backup and private journals.
 * The renderer receives a public summary and a short-lived confirmation ID. */
export class WalletMigration {
    private pending: Pending | undefined;

    constructor(private readonly store: SyncStore, private readonly secrets: SecretStorage) {}

    get reviewing(): boolean { return this.pending !== undefined; }

    clear(): void {
        this.pending?.backup.fill(0);
        this.pending = undefined;
    }

    async save(wallet: PublicWallet, backup: Buffer, input: MigrationCredentials, picker: FilePicker,
        active: () => boolean): Promise<Result> {
        credentials(input);
        const { password, passphrase, migrationPassword } = input;
        const checked = await restoreBackup(backup, password, passphrase);
        valid(isDeepStrictEqual(checked.summary, wallet.summary));
        if (!active()) return { kind: 'locked' };
        const walletId = wallet.summary.id;
        const path = await picker.saveMigration?.(walletId);
        if (!path || !active()) return { kind: 'cancelled' };
        if (!path.toLowerCase().endsWith('.sscmove')) throw new InputError('请使用 .sscmove 迁移文件名。');
        const records = await this.store.exportMigration(wallet, this.secrets);
        if (!active()) return { kind: 'locked' };
        const summary = this.store.inspectMigration(wallet, records);
        const createdAt = new Date().toISOString();
        const payload = { format: 'sscpay-migration-v1', walletId, createdAt, backup: backup.toString('base64'), records };
        if (Buffer.byteLength(JSON.stringify(payload)) > migrationPayloadLimit) {
            throw new InputError('完整迁移记录超过 64 MiB。请保留原设备和记录，不要删减历史。');
        }
        const data = await encryptMigration(payload, migrationPassword);
        if (!active()) return { kind: 'locked' };
        try {
            await writeNewLocalFile(path, data, active);
            if (!active()) return { kind: 'locked' };
            const copy = await readLocalFile(path, migrationFileLimit);
            if (!data.equals(copy) || !isDeepStrictEqual(await decryptMigration(copy, migrationPassword), payload)) {
                throw new Error('Invalid copy');
            }
        } catch (error) {
            if (error instanceof LocalFileExistsError) throw new InputError('迁移文件已存在，请更换文件名。');
            if (error instanceof LocalFilePublishedError) throw new InputError('迁移文件已写入，但目录同步或清理失败。请重新导出。');
            throw new InputError('迁移文件写入或回读验证失败。保留原设备和备份，先在支持硬链接的本地磁盘另存新文件，再离线复制。');
        }
        return { kind: 'migrationSaved', info: { ...summary, walletId, environment: wallet.summary.environment, createdAt, digest: digest(data) } };
    }

    async preview(input: MigrationCredentials, picker: FilePicker, active: () => boolean): Promise<Result> {
        this.clear();
        credentials(input);
        const path = await picker.openMigration?.();
        if (!path || !active()) return { kind: 'cancelled' };
        let backup: Buffer | undefined;
        try {
            const data = await readLocalFile(path, migrationFileLimit);
            const payload = await decryptMigration(data, input.migrationPassword);
            fields(payload, ['format', 'walletId', 'createdAt', 'backup', 'records']);
            timestamp(payload.createdAt);
            valid(payload.format === 'sscpay-migration-v1' && typeof payload.backup === 'string' && payload.backup.length < 1500000);
            backup = Buffer.from(payload.backup, 'base64');
            valid(backup.toString('base64') === payload.backup);
            const wallet = await restoreBackup(backup, input.password, input.passphrase);
            valid(payload.walletId === wallet.summary.id);
            assertWalletEnvironment(picker, wallet.summary.environment);
            if (!active()) return { kind: 'locked' };
            this.store.assertMigrationDestination(wallet);
            const summary = this.store.inspectMigration(wallet, payload.records);
            const info: MigrationInfo = { ...summary, walletId: wallet.summary.id, environment: wallet.summary.environment,
                createdAt: payload.createdAt, digest: digest(data) };
            const id = randomBytes(32).toString('hex');
            this.pending = { id, wallet, info, backup, records: payload.records, expires: Date.now() + 5 * 60_000 };
            return { kind: 'migrationPreview', id, info: structuredClone(info) };
        } catch (error) {
            if (error instanceof InputError) throw error;
            throw new InputError('迁移包验证失败。请检查迁移密码、原备份密码、附加口令及文件完整性。');
        } finally {
            if (backup && !this.pending) backup.fill(0);
        }
    }

    async restore(id: string, confirmed: boolean, picker: FilePicker, active: () => boolean): Promise<Result> {
        const pending = this.pending;
        const current = () => active() && this.pending === pending && !!pending && Date.now() < pending.expires;
        if (pending && !current()) return { kind: 'locked' };
        if (!pending || pending.id !== id || confirmed !== true) {
            throw new InputError('请重新打开迁移包并核对钱包和归集目标。');
        }
        const { wallet, info, backup, records } = pending;
        assertWalletEnvironment(picker, wallet.summary.environment);
        if (!await picker.confirmMigration?.(structuredClone(info))) return { kind: 'cancelled' };
        if (!current()) return { kind: 'locked' };
        const path = await picker.save(info.walletId);
        if (!current()) return { kind: 'locked' };
        if (!path) return { kind: 'cancelled' };
        if (!path.toLowerCase().endsWith('.backup')) throw new InputError('请使用新的 .backup 文件名。');
        // Never risk losing the wallet if journal import fails. Publish a new
        // copy of the original encrypted file before the atomic local import.
        await writeBackupFile(path, backup, current);
        if (!current()) return { kind: 'locked' };
        if (!(await readBackupFile(path)).equals(backup)) throw new InputError('钱包备份回读验证失败，未导入任何交易记录。');
        if (!current()) return { kind: 'locked' };
        try {
            await this.store.importMigration(wallet, records, this.secrets, current);
        } catch (error) {
            const reason = error instanceof InputError ? error.message : '请检查系统密钥库和磁盘空间。';
            throw new InputError('仅保存了加密备份，未导入迁移记录。' + reason + ' 请保留旧机和迁移包，暂勿发起归集。');
        }
        this.clear();
        return { kind: 'migrationRestored', info };
    }
}
