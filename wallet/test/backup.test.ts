import assert from 'node:assert/strict';
import crypto from 'node:crypto';
import { mkdtemp, readFile, readdir, rm, stat, symlink, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test, type TestContext } from 'node:test';
import {
    BackupFileExistsError, decryptBackup, encryptBackup, readBackupFile, writeBackupFile,
} from '../src/core/backup.js';

// Public V1 compatibility vector for {"example":1}. Salt 00..0f, IV 25 repeated.
const password = 'public test vector';
function fixture(): Buffer {
    return Buffer.from(
        '53534350415942010000000d000102030405060708090a0b0c0d0e0f252525252525252525252525'
        + '847863456bf0957eb113929f5b6c0f26fd61f89c3ea32937a4e7c62017', 'hex',
    );
}

async function testDirectory(t: TestContext): Promise<string> {
    const dir = await mkdtemp(join(tmpdir(), 'sscpay-backup-test-'));
    t.after(() => rm(dir, { recursive: true, force: true }));
    return dir;
}

test('decrypts a stable V1 vector and snapshots the input before asynchronous key derivation', async () => {
    const data = fixture();
    const pending = decryptBackup(data, password);
    data.fill(0);
    assert.deepEqual(await pending, { example: 1 });
});

test('reads the native V1 vector even when a runtime omits crypto.argon2', async () => {
    const native = Object.getOwnPropertyDescriptor(crypto, 'argon2');
    try {
        assert.equal(Reflect.deleteProperty(crypto, 'argon2'), true);
        assert.deepEqual(await decryptBackup(fixture(), password), { example: 1 });
    } finally {
        if (native) Object.defineProperty(crypto, 'argon2', native);
    }
});

test('the portable Argon2id backend creates files readable by native Node with the same Unicode password', async (t) => {
    const unsupported = t.mock.method(crypto, 'argon2', () => {
        throw Object.assign(new Error(), { code: 'ERR_CRYPTO_ARGON2_NOT_SUPPORTED' });
    });
    const pass = '🧪'.repeat(12);
    const file = await encryptBackup({ example: 2 }, pass);
    assert.equal(unsupported.mock.callCount(), 1);
    unsupported.mock.restore();
    assert.deepEqual(await decryptBackup(file, pass), { example: 2 });
});

test('does not retry other native Argon2 failures with the portable backend', async (t) => {
    const failed = t.mock.method(crypto, 'argon2', () => {
        throw Object.assign(new Error('sensitive-marker'), { code: 'ERR_CRYPTO_OPERATION_FAILED' });
    });
    await assert.rejects(encryptBackup({}, password), { message: '无法加密备份，请检查备份内容和运行环境。' });
    assert.equal(failed.mock.callCount(), 1);
});

test('round-trips UTF-8 JSON and generates fresh salts and IVs for repeated exports', async () => {
    const payload = { label: '示例钱包', indexes: [2, 99], enabled: true, empty: null };
    const first = await encryptBackup(payload, password);
    const second = await encryptBackup(payload, password);
    assert.notDeepEqual(first.subarray(12, 28), second.subarray(12, 28));
    assert.notDeepEqual(first.subarray(28, 40), second.subarray(28, 40));
    assert.equal(first.includes(payload.label), false);
    assert.equal(first.includes(password), false);
    assert.deepEqual(await decryptBackup(new Uint8Array(first), password), payload);
    assert.deepEqual(await decryptBackup(second, password), payload);
});

test('counts password code points, preserves spaces, and rejects invalid Unicode or blank passwords', async () => {
    for (const invalid of ['', '🧪'.repeat(11), 'x'.repeat(257), '　'.repeat(12), '\t\n '.repeat(8), password + '\ud800']) {
        await assert.rejects(encryptBackup({}, invalid), /12 至 256/);
    }
    for (const valid of ['🧪'.repeat(12), '🧪'.repeat(256)]) {
        assert.equal(await decryptBackup(await encryptBackup(0, valid), valid), 0);
    }
    await assert.rejects(decryptBackup(fixture(), password + ' '), /无法解密/);
});

test('rejects non-JSON values, lossy serialization and oversized UTF-8 payloads without exposing input', async () => {
    const circular: Record<string, unknown> = {};
    circular['sensitive-marker'] = circular;
    for (const invalid of [undefined, 1n, { missing: undefined }, [NaN], circular, '测'.repeat(350_000)]) {
        await assert.rejects(encryptBackup(invalid, password), { message: '无法加密备份，请检查备份内容和运行环境。' });
    }
});

test('accepts exactly 1 MiB of JSON and snapshots the backup before starting disk I/O', async (t) => {
    const path = join(await testDirectory(t), 'max.backup');
    const payload = 'x'.repeat(1024 * 1024 - 2);
    const bytes = await encryptBackup(payload, password);
    assert.equal(bytes.length, 1024 * 1024 + 56);
    const saving = writeBackupFile(path, bytes);
    bytes.fill(0);
    await saving;
    assert.equal(await decryptBackup(await readBackupFile(path), password), payload);
});

test('rejects magic, version, length, salt, IV, ciphertext and tag changes like a wrong password', async () => {
    const expected = { message: '无法解密备份，请检查密码、文件完整性及版本。' };
    await assert.rejects(decryptBackup(fixture(), 'incorrect password'), expected);
    for (const position of [0, 7, 11, 12, 28, 40, fixture().length - 1]) {
        const data = fixture();
        data[position] = data.readUInt8(position) ^ 1;
        await assert.rejects(decryptBackup(data, password), expected);
    }
});

test('rejects empty, truncated, extended, oversized and plaintext files at both I/O boundaries', async (t) => {
    const dir = await testDirectory(t);
    const source = join(dir, 'input.backup');
    const output = join(dir, 'output.backup');
    const valid = fixture();
    const oversized = Buffer.alloc(1024 * 1024 + 57);
    valid.copy(oversized);
    oversized.writeUInt32BE(1024 * 1024 + 1, 8);
    for (const invalid of [
        Buffer.alloc(0), valid.subarray(0, 7), valid.subarray(0, -1), Buffer.concat([valid, Buffer.alloc(1)]),
        oversized, Buffer.from(JSON.stringify({ label: 'example'.repeat(15) })),
    ]) {
        await writeFile(source, invalid);
        await assert.rejects(readBackupFile(source), /无法读取/);
        await assert.rejects(writeBackupFile(output, invalid), /无法保存/);
        await assert.rejects(decryptBackup(invalid, password), /无法解密/);
    }
    assert.deepEqual(await readdir(dir), ['input.backup']);
});

test('concurrent writers publish one complete private file, leave no temp files, and never replace it', async (t) => {
    const dir = await testDirectory(t);
    const path = join(dir, '私有.backup');
    const copies = [fixture(), await encryptBackup('alternative', password)] as const;
    const results = await Promise.allSettled(copies.map(data => writeBackupFile(path, data)));
    const success = results.findIndex(result => result.status === 'fulfilled');
    assert.ok(success === 0 || success === 1);
    const failed = results.find(result => result.status === 'rejected');
    assert.ok(failed?.reason instanceof BackupFileExistsError);
    assert.deepEqual(await readBackupFile(path), copies[success]);
    await assert.rejects(writeBackupFile(path, fixture()), BackupFileExistsError);
    assert.deepEqual(await readFile(path), copies[success]);
    assert.deepEqual(await readdir(dir), ['私有.backup']);
    if (process.platform !== 'win32') {
        assert.equal((await stat(path)).mode & 0o777, 0o600);
    }
});

test('rejects symlinks to files and keeps their targets intact', async (t) => {
    const dir = await testDirectory(t);
    const original = join(dir, 'original.backup');
    const alias = join(dir, 'link.backup');
    await writeFile(original, fixture());
    try {
        await symlink(original, alias, 'file');
    } catch (error) {
        if (process.platform === 'win32' && error instanceof Error && 'code' in error && error.code === 'EPERM') {
            t.skip('Windows requires symlink privileges for this test');
            return;
        }
        throw error;
    }
    await assert.rejects(readBackupFile(alias), /无法读取/);
    await assert.rejects(writeBackupFile(alias, fixture()), BackupFileExistsError);
    assert.deepEqual(await readFile(original), fixture());
});

test('rejects directory links, non-files and missing parents without disclosing paths', async (t) => {
    const dir = await testDirectory(t);
    const alias = join(dir, 'link');
    await symlink(dir, alias, process.platform === 'win32' ? 'junction' : 'dir');
    await writeFile(join(dir, 'existing.backup'), fixture());
    await assert.rejects(readBackupFile(join(alias, 'existing.backup')), /无法读取/);
    await assert.rejects(writeBackupFile(join(alias, 'new.backup'), fixture()), /无法保存/);
    await assert.rejects(readBackupFile(dir), /无法读取/);
    const missing = join(dir, 'sensitive-marker', 'new.backup');
    await assert.rejects(readBackupFile(missing), { message: '无法读取备份，请选择完整的本地备份文件。' });
    await assert.rejects(writeBackupFile(missing, fixture()), { message: '无法保存备份，请选择支持硬链接的本地目录和未使用的文件名。' });
    assert.deepEqual((await readdir(dir)).sort(), ['existing.backup', 'link']);
});
