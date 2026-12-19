import { randomBytes } from 'node:crypto';
import { closeSync, constants, lstatSync, mkdirSync, openSync } from 'node:fs';
import { link, lstat, open, unlink, type FileHandle } from 'node:fs/promises';
import { dirname, join, resolve } from 'node:path';
import { windowsFilePath } from './windows.js';

export class LocalFileExistsError extends Error {}
export class LocalFilePublishedError extends Error {}

// SQLite opens sidecar files during crash recovery. Reject aliases before
// SQLite can act on them, and preserve old records inside the private directory.
export function journalPath(profile: string): string {
    const folder = join(profile, 'readonly-v1');
    mkdirSync(folder, { recursive: true, mode: 0o700 });
    const uid = process.getuid?.();
    const dir = lstatSync(folder);
    if (!dir.isDirectory() || (uid !== undefined && (dir.uid !== uid || (dir.mode & 0o077)))) {
        throw new Error('本地同步目录不可用。');
    }
    const path = join(folder, 'addresses.sqlite');
    for (const suffix of ['', '-journal', '-wal', '-shm']) {
        const entry = lstatSync(path + suffix, { throwIfNoEntry: false });
        if (entry && (!entry.isFile() || entry.nlink !== 1 || (uid !== undefined && entry.uid !== uid))) {
            throw new Error('本地同步文件不可用。');
        }
    }
    if (!lstatSync(path, { throwIfNoEntry: false })) closeSync(openSync(path, 'wx', 0o600));
    return path;
}

async function checkedPath(path: string): Promise<string> {
    if (!path || !path.isWellFormed() || (process.platform === 'win32' && !windowsFilePath(path))) {
        throw new Error('文件路径无效。');
    }
    const file = resolve(path);
    for (let dir = dirname(file); dir !== dirname(dir); dir = dirname(dir)) {
        // macOS provides these system aliases for /private/var and /private/tmp.
        if (process.platform === 'darwin' && (dir === '/var' || dir === '/tmp')) {
            break;
        }
        if (!(await lstat(dir)).isDirectory()) {
            throw new Error('文件目录无效。');
        }
    }
    return file;
}

// Bound reads even when the file grows after stat. Verify the open file still
// corresponds to the selected regular file on systems without O_NOFOLLOW.
async function readChecked(file: FileHandle, path: string, maxBytes: number): Promise<Buffer> {
    const info = await file.stat();
    if (!info.isFile()) {
        throw new Error('文件类型无效。');
    }
    if (info.size > maxBytes) throw new Error('文件长度无效。');
    const data = Buffer.alloc(info.size);
    let offset = 0;
    while (offset < data.length) {
        const { bytesRead } = await file.read(data, offset, data.length - offset, offset);
        if (bytesRead === 0) {
            throw new Error('文件不完整。');
        }
        offset += bytesRead;
    }
    const current = await lstat(path);
    if (!current.isFile() || current.dev !== info.dev || current.ino !== info.ino || current.size !== info.size) {
        throw new Error('读取期间文件发生变化。');
    }
    return data;
}

export async function readLocalFile(path: string, maxBytes: number): Promise<Buffer> {
    try {
        const source = await checkedPath(path);
        if (!(await lstat(source)).isFile()) {
            throw new Error('文件类型无效。');
        }
        const file = await open(source, process.platform === 'win32'
            ? 'r' : constants.O_RDONLY | constants.O_NOFOLLOW | constants.O_NONBLOCK);
        try {
            return await readChecked(file, source, maxBytes);
        } finally {
            await file.close();
        }
    } catch {
        throw new Error('无法读取本地文件。');
    }
}

export async function writeNewLocalFile(path: string, bytes: Buffer, active: () => boolean = () => true): Promise<void> {
    let published = false;
    try {
        const target = await checkedPath(path);
        if (!active()) return;
        const temp = join(dirname(target), `.sscpay-${randomBytes(16).toString('hex')}.tmp`);
        const file = await open(temp, 'wx+', 0o600);
        try {
            try {
                await file.writeFile(bytes);
                await file.sync();
                if (!(await readChecked(file, temp, bytes.length)).equals(bytes)) {
                    throw new Error('文件写入校验失败。');
                }
            } finally {
                await file.close();
            }
            // A hard link atomically publishes a complete file and never replaces
            // an existing path. Fail closed on filesystems that lack this feature.
            if (!active()) return;
            await link(temp, target);
            published = true;
        } finally {
            await unlink(temp);
        }
        if (process.platform !== 'win32') {
            const directory = await open(dirname(target), 'r');
            try {
                await directory.sync();
            } finally {
                await directory.close();
            }
        }
    } catch (error) {
        if (published) throw new LocalFilePublishedError();
        if (error instanceof Error && 'code' in error && error.code === 'EEXIST') {
            throw new LocalFileExistsError();
        }
        throw new Error('无法保存本地文件。');
    }
}
