import { createHash, createPublicKey, randomBytes, verify, type KeyObject } from 'node:crypto';
import { constants, type Stats } from 'node:fs';
import { link, lstat, mkdir, open, readdir, unlink, type FileHandle } from 'node:fs/promises';
import type { IncomingHttpHeaders } from 'node:http';
import { request } from 'node:https';
import { dirname, isAbsolute, join, resolve } from 'node:path';
import { fields, httpsTransport, signedRequest, type SyncRequest, type Transport } from './sync-protocol.js';
import { windowsFilePath } from './windows.js';

export interface UpdateDevice {
    origin: string;
    key: string;
    token: string;
}

export interface UpdateMetadata {
    manifest: string;
    signature: string;
    version: string;
    platform: string;
    file: string;
    bytes: number;
    sha256: string;
}

export interface VerifiedUpdate extends UpdateMetadata {
    path: string;
}

interface Options {
    directory: string;
    publicKey: string;
    version: string;
    platform: string;
}

const formats = new Map([['darwin-arm64', 'zip'], ['linux-x64', 'tar.gz'], ['win32-x64', 'exe']]);
const maxSize = 1024 ** 3;
const uid = process.getuid?.();
const windows = process.platform === 'win32';

function requireValid(condition: unknown): asserts condition {
    if (!condition) throw new Error('钱包更新来源、版本或文件校验未通过。');
}

// Match the exact stable release protocol in scripts/verify-release.mjs.
export function updateVersion(version: string): bigint {
    requireValid(typeof version === 'string' && /^(?:0|[1-9]\d{0,5})(?:\.(?:0|[1-9]\d{0,5})){2}$/.test(version));
    return version.split('.').reduce((total, part) => total * 1000000n + BigInt(part), 0n);
}

export function updateFile(platform: string, version: string): string {
    requireValid(formats.has(platform) && updateVersion(version) > updateVersion('0.8.0'));
    return 'SSCPay-Wallet-' + version + '-' + platform + '.' + formats.get(platform);
}

function decode(value: unknown, length?: number): Buffer {
    requireValid(typeof value === 'string' && value.length > 0 && value.length <= 2732);
    const bytes = Buffer.from(value, 'base64');
    requireValid(bytes.toString('base64') === value && (length === undefined ? bytes.length <= 2048 : bytes.length === length));
    return bytes;
}

function owned(info: Stats): boolean {
    return uid === undefined || (info.uid === uid && (info.mode & 0o077) === 0);
}

async function inspect(path: string) {
    return lstat(path).catch(error => {
        if (error.code !== 'ENOENT') throw error;
        return undefined;
    });
}

// The profile already exists. Only create the one private cache directory beneath it.
async function cacheDirectory(path: string, create: boolean): Promise<boolean> {
    requireValid(isAbsolute(path) && resolve(path) === path && dirname(path) !== path && (!windows || windowsFilePath(path)));
    for (let parent = dirname(path); parent !== dirname(parent); parent = dirname(parent)) {
        if (process.platform === 'darwin' && (parent === '/var' || parent === '/tmp')) break;
        const info = await inspect(parent);
        if (!info && !create) return false;
        requireValid(info?.isDirectory());
    }
    let dir = await inspect(path);
    if (!dir) {
        if (!create) return false;
        await mkdir(path, { mode: 0o700 });
        dir = await lstat(path);
    }
    requireValid(dir.isDirectory() && owned(dir));
    return true;
}

function regular(entry: Stats): boolean {
    return entry.isFile() && entry.nlink === 1 && owned(entry);
}

async function verifyFile(path: string, metadata: UpdateMetadata, signal: AbortSignal): Promise<boolean> {
    const expected = await lstat(path);
    requireValid(regular(expected));
    const file = await open(path, windows ? 'r' : constants.O_RDONLY | constants.O_NOFOLLOW | constants.O_NONBLOCK);
    try {
        const info = await file.stat();
        requireValid(regular(info) && info.dev === expected.dev && info.ino === expected.ino);
        if (info.size !== metadata.bytes) return false;
        const digest = createHash('sha256');
        const buffer = Buffer.alloc(256 * 1024);
        for (let offset = 0; offset < info.size;) {
            signal.throwIfAborted();
            const { bytesRead } = await file.read(buffer, 0, Math.min(buffer.length, info.size - offset), offset);
            requireValid(bytesRead > 0);
            offset += bytesRead;
            digest.update(buffer.subarray(0, bytesRead));
        }
        const current = await lstat(path);
        requireValid(regular(current) && current.dev === info.dev && current.ino === info.ino &&
            current.size === info.size && current.mtimeMs === info.mtimeMs && current.ctimeMs === info.ctimeMs);
        signal.throwIfAborted();
        return digest.digest('hex') === metadata.sha256;
    } finally {
        await file.close();
    }
}

interface ArchiveResponse extends AsyncIterable<Uint8Array> {
    statusCode?: number | undefined;
    headers: IncomingHttpHeaders;
    complete: boolean;
    destroy(): void;
}

type ArchiveTransport = (options: SyncRequest) => Promise<ArchiveResponse>;
type Progress = (received: number, total: number) => void;

// No cookies, redirects, renderer-controlled URLs or transparent decompression.
const archiveTransport: ArchiveTransport = options => new Promise((resolveResponse, reject) => {
    const req = request(options.origin + options.path, {
        method: 'GET', signal: options.signal, agent: false, rejectUnauthorized: true,
        headers: { ...options.headers, Accept: 'application/octet-stream', 'Accept-Encoding': 'identity' },
    }, resolveResponse);
    req.setTimeout(30_000, () => req.destroy(new Error('钱包更新下载超时。')));
    req.on('error', reject);
    req.end();
});

async function receive(file: FileHandle, response: ArchiveResponse, metadata: UpdateMetadata, signal: AbortSignal,
    progress?: Progress): Promise<void> {
    try {
        const { bytes, sha256 } = metadata;
        const headers = response.headers;
        requireValid(response.statusCode === 200 && headers['content-length'] === String(bytes) &&
            headers['content-type'] === 'application/octet-stream' && !headers['content-range'] &&
            !headers['transfer-encoding'] && !headers['content-encoding']);
        let received = 0;
        const digest = createHash('sha256');
        for await (const chunk of response) {
            signal.throwIfAborted();
            received += chunk.length;
            requireValid(received <= bytes);
            digest.update(chunk);
            await file.writeFile(chunk);
            progress?.(received, bytes);
        }
        requireValid(response.complete && received === bytes && digest.digest('hex') === sha256);
        await file.sync();
    } finally {
        response.destroy();
    }
}

export class UpdateDownload {
    private readonly key: KeyObject;
    private readonly directory: string;
    private readonly platform: string;
    private readonly current: bigint;

    constructor(options: Options, private readonly metadata: Transport = httpsTransport,
        private readonly archive: ArchiveTransport = archiveTransport) {
        const x = decode(options.publicKey, 32).toString('base64url');
        this.key = createPublicKey({ key: { kty: 'OKP', crv: 'Ed25519', x }, format: 'jwk' });
        this.directory = options.directory;
        this.platform = options.platform;
        this.current = updateVersion(options.version);
        requireValid(formats.has(this.platform));
    }

    private manifest(manifest: string, signature: string): UpdateMetadata {
        const signed = decode(manifest);
        requireValid(verify(null, signed, this.key, decode(signature, 64)));
        const { version, bytes, sha256 } = JSON.parse(signed.toString('utf8'));
        const platform = this.platform;
        const file = updateFile(platform, version);
        requireValid(Number.isSafeInteger(bytes) && bytes > 0 && bytes <= maxSize &&
            typeof sha256 === 'string' && /^[a-f0-9]{64}$/.test(sha256));
        const expected = { format: 'sscpay-wallet-release-v1', version, platform, file, bytes, sha256 };
        requireValid(signed.equals(Buffer.from(JSON.stringify(expected, null, 2) + '\n')));
        return { manifest, signature, version, platform, file, bytes, sha256 };
    }

    async check(device: UpdateDevice, signal: AbortSignal): Promise<UpdateMetadata | undefined> {
        const path = '/wallet/v1/updates/' + this.platform;
        const result = await signedRequest(this.metadata, signal, device.origin, device.key, path, { token: device.token });
        if (result.status === 204) return;
        requireValid(result.status === 200 && result.json.length <= 4096);
        const data = JSON.parse(result.json);
        fields(data, ['manifest', 'signature']);
        requireValid(typeof data.manifest === 'string' && typeof data.signature === 'string');
        const metadata = this.manifest(data.manifest, data.signature);
        const version = updateVersion(metadata.version);
        requireValid(version >= this.current);
        if (version > this.current) return Object.freeze(metadata);
    }

    private checked(input: UpdateMetadata): VerifiedUpdate {
        const metadata = this.manifest(input.manifest, input.signature);
        requireValid(updateVersion(metadata.version) > this.current && input.version === metadata.version &&
            input.platform === metadata.platform && input.bytes === metadata.bytes && input.sha256 === metadata.sha256 &&
            input.file === metadata.file);
        return Object.freeze({ ...metadata, path: join(this.directory, metadata.file) });
    }

    async verify(update: VerifiedUpdate, signal: AbortSignal): Promise<void> {
        signal.throwIfAborted();
        const checked = this.checked(update);
        requireValid(update.path === checked.path && await cacheDirectory(this.directory, false));
        requireValid(await verifyFile(checked.path, checked, signal));
        signal.throwIfAborted();
    }

    async download(device: UpdateDevice, metadata: UpdateMetadata, signal: AbortSignal, onProgress?: Progress): Promise<VerifiedUpdate> {
        signal.throwIfAborted();
        const update = this.checked(metadata);
        await cacheDirectory(this.directory, true);
        const previous = await inspect(update.path);
        if (previous) {
            if (await verifyFile(update.path, update, signal)) {
                onProgress?.(update.bytes, update.bytes);
                return update;
            }
            signal.throwIfAborted();
            const stale = await lstat(update.path);
            requireValid(regular(stale) && stale.dev === previous.dev && stale.ino === previous.ino);
            await unlink(update.path);
        }
        const temp = join(this.directory, '.sscpay-update-' + randomBytes(16).toString('hex') + '.tmp');
        const file = await open(temp, 'wx', 0o600);
        try {
            try {
                const path = '/wallet/v1/updates/' + this.platform + '/' + update.version + '/archive';
                const timeout = AbortSignal.any([signal, AbortSignal.timeout(30 * 60_000)]);
                await signedRequest(async options => {
                    await receive(file, await this.archive(options), update, timeout, onProgress);
                    return { status: 200, json: '' };
                }, timeout, device.origin, device.key, path, { token: device.token });
                const info = await file.stat();
                const entry = await lstat(temp);
                requireValid(regular(entry) && info.dev === entry.dev && info.ino === entry.ino && info.size === update.bytes);
            } finally {
                await file.close();
            }
            signal.throwIfAborted();
            await link(temp, update.path);
        } finally {
            await unlink(temp);
        }
        await this.verify(update, signal);
        return update;
    }

    async clean(keep?: string): Promise<void> {
        if (!await cacheDirectory(this.directory, false)) return;
        for (const file of await readdir(this.directory)) {
            if (file === keep) continue;
            const archive = /^SSCPay-Wallet-((?:0|[1-9]\d{0,5})(?:\.(?:0|[1-9]\d{0,5})){2})-(darwin-arm64|linux-x64|win32-x64)\.(zip|tar\.gz|exe)$/.exec(file);
            if (!/^\.sscpay-update-[a-f0-9]{32}\.tmp$/.test(file) &&
                !(archive && archive[2] === this.platform && archive[3] === formats.get(this.platform))) continue;
            const path = join(this.directory, file);
            const info = await inspect(path);
            if (info && regular(info)) await unlink(path);
        }
    }
}
