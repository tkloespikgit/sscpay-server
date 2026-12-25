import crypto, { createCipheriv, createDecipheriv, randomBytes } from 'node:crypto';
import { isDeepStrictEqual, promisify } from 'node:util';
import { argon2idAsync } from '@noble/hashes/argon2.js';
import { LocalFileExistsError, LocalFilePublishedError, readLocalFile, writeNewLocalFile } from './local-file.js';

// V1 authenticates the entire header as AAD. The version fixes all KDF and cipher
// parameters, so an untrusted file cannot raise the cost or request a downgrade.
// SSCPAYB | version | ciphertext length (u32 BE) | salt | IV | ciphertext | tag
// Distinct authenticated file types prevent a migration archive from being
// mistaken for a wallet backup. Only the migration format allows larger data.
const formats = {
    backup: { prefix: Buffer.from('SSCPAYB\x01', 'ascii'), limit: 1024 * 1024 },
    migration: { prefix: Buffer.from('SSCPAYM\x01', 'ascii'), limit: 64 * 1024 * 1024 },
} as const;
type Format = keyof typeof formats;
const saltOffset = formats.backup.prefix.length + 4;
const ivOffset = saltOffset + 16;
const headerSize = ivOffset + 12;
const tagSize = 16;
export const migrationPayloadLimit = formats.migration.limit;
export const migrationFileLimit = headerSize + migrationPayloadLimit + tagSize;
const costs = { memory: 64 * 1024, passes: 3, parallelism: 4, tagLength: 32 } as const;

export class BackupFileExistsError extends Error {
    constructor() {
        super('备份文件已存在，请选择新文件名。');
        this.name = 'BackupFileExistsError';
    }
}

function validatePassword(password: string): void {
    if (typeof password === 'string' && password.length <= 512 && password.isWellFormed()
        && /[^\p{White_Space}\uFEFF]/u.test(password)) {
        const count = Array.from(password).length;
        if (count >= 12 && count <= 256) {
            return;
        }
    }
    throw new Error('备份密码须为 12 至 256 个字符，且不能全为空白。');
}

async function backupKey(password: string, header: Buffer): Promise<Buffer> {
    const message = Buffer.from(password, 'utf8');
    const salt = header.subarray(saltOffset, ivOffset);
    try {
        // Some Electron builds expose the Node function without an Argon2
        // backend. Propagate all failures other than lack of runtime support.
        if (typeof crypto.argon2 === 'function') {
            try {
                return await promisify(crypto.argon2)('argon2id', { message, nonce: salt, ...costs });
            } catch (error) {
                if (!(error instanceof Error && 'code' in error && error.code === 'ERR_CRYPTO_ARGON2_NOT_SUPPORTED')) {
                    throw error;
                }
            }
        }
        const key = await argon2idAsync(message, salt, {
            m: costs.memory, t: costs.passes, p: costs.parallelism, dkLen: costs.tagLength,
            version: 0x13, maxmem: costs.memory * 1024,
        });
        return Buffer.from(key.buffer, key.byteOffset, key.byteLength);
    } finally {
        message.fill(0);
    }
}

function checkSize(size: number, format: Format): void {
    if (size <= headerSize + tagSize || size > headerSize + formats[format].limit + tagSize) {
        throw new Error('备份长度无效。');
    }
}

function checkEnvelope(data: Buffer, format: Format): void {
    checkSize(data.length, format);
    const { prefix } = formats[format];
    if (!data.subarray(0, prefix.length).equals(prefix)
        || data.readUInt32BE(prefix.length) !== data.length - headerSize - tagSize) {
        throw new Error('备份格式无效。');
    }
}

function snapshot(data: Uint8Array, format: Format): Buffer {
    checkSize(data.byteLength, format);
    const copy = Buffer.from(data);
    checkEnvelope(copy, format);
    return copy;
}

async function encrypt(payload: unknown, password: string, format: Format): Promise<Buffer> {
    validatePassword(password);
    const { prefix, limit } = formats[format];
    let key: Buffer | undefined;
    let plaintext: Buffer | undefined;
    try {
        const json = JSON.stringify(payload);
        if (!json || Buffer.byteLength(json) > limit || !isDeepStrictEqual(JSON.parse(json), payload)) {
            throw new Error('备份内容必须可无损表示为 JSON。');
        }
        plaintext = Buffer.from(json);
        const header = randomBytes(headerSize);
        prefix.copy(header);
        header.writeUInt32BE(plaintext.length, prefix.length);
        key = await backupKey(password, header);
        const cipher = createCipheriv('aes-256-gcm', key, header.subarray(ivOffset), { authTagLength: tagSize });
        cipher.setAAD(header);
        return Buffer.concat([header, cipher.update(plaintext), cipher.final(), cipher.getAuthTag()]);
    } catch {
        throw new Error('无法加密备份，请检查备份内容和运行环境。');
    } finally {
        key?.fill(0);
        plaintext?.fill(0);
    }
}

async function decrypt(data: Uint8Array, password: string, format: Format, authenticateOnly = false): Promise<unknown> {
    let key: Buffer | undefined;
    let plaintext: Buffer | undefined;
    try {
        validatePassword(password);
        const file = snapshot(data, format);
        const header = file.subarray(0, headerSize);
        key = await backupKey(password, header);
        const decipher = createDecipheriv('aes-256-gcm', key, header.subarray(ivOffset), { authTagLength: tagSize });
        decipher.setAAD(header);
        decipher.setAuthTag(file.subarray(-tagSize));
        plaintext = decipher.update(file.subarray(headerSize, -tagSize));
        // GCM emits all bytes in update, but they are unauthenticated until final.
        decipher.final();
        if (authenticateOnly) return;
        return JSON.parse(new TextDecoder('utf-8', { fatal: true }).decode(plaintext));
    } catch {
        throw new Error('无法解密备份，请检查密码、文件完整性及版本。');
    } finally {
        key?.fill(0);
        plaintext?.fill(0);
    }
}

/** Verify the cached encrypted backup without parsing its seed or retaining a separate password verifier. */
export async function verifyBackupPassword(data: Uint8Array, password: string): Promise<void> {
    await decrypt(data, password, 'backup', true);
}

export function encryptBackup(payload: unknown, password: string): Promise<Buffer> {
    return encrypt(payload, password, 'backup');
}

export function decryptBackup(data: Uint8Array, password: string): Promise<unknown> {
    return decrypt(data, password, 'backup');
}

export function encryptMigration(payload: unknown, password: string): Promise<Buffer> {
    return encrypt(payload, password, 'migration');
}

export function decryptMigration(data: Uint8Array, password: string): Promise<unknown> {
    return decrypt(data, password, 'migration');
}

export async function readBackupFile(path: string): Promise<Buffer> {
    try {
        const data = await readLocalFile(path, headerSize + formats.backup.limit + tagSize);
        checkEnvelope(data, 'backup');
        return data;
    } catch {
        throw new Error('无法读取备份，请选择完整的本地备份文件。');
    }
}

export async function writeBackupFile(path: string, data: Uint8Array, active?: () => boolean): Promise<void> {
    try {
        await writeNewLocalFile(path, snapshot(data, 'backup'), active);
    } catch (error) {
        if (error instanceof LocalFilePublishedError) {
            throw new Error('备份已写入，但未完成目录同步或清理，请检查文件。');
        }
        if (error instanceof LocalFileExistsError) throw new BackupFileExistsError();
        throw new Error('无法保存备份，请选择支持硬链接的本地目录和未使用的文件名。');
    }
}
