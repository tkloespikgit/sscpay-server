import { createHash, createPrivateKey, createPublicKey, generateKeyPairSync, randomBytes, sign } from 'node:crypto';
import type { IncomingMessage } from 'node:http';
import { request } from 'node:https';
import type { PairingMode, Scope } from '../contracts.js';
import type { Environment } from './hd.js';
import { derivePublicAddress } from './hd.js';
import { contracts } from './payment-config.js';
import { siteAgent, type ProxyResolver } from './site-proxy.js';
import { InputError, type PublicWallet } from './wallet.js';

export interface Binding {
    ref: string;
    owner: string;
    merchant_id: string;
    method_id: string;
    version: 1;
    environment: Environment;
    network: string;
    asset: string;
    source_fingerprint: string;
    path: string;
    script: string;
    contract_address: string | null;
}

/** Required together only for a platform channel, where the binding spans merchants. */
export interface Assignment {
    merchant_id?: string;
    assignment_id?: string;
}

export function assignmentOf(item: Assignment): Assignment {
    const { merchant_id, assignment_id } = item;
    return merchant_id && assignment_id ? { merchant_id, assignment_id } : {};
}

export interface Item extends Assignment {
    ref: string;
    request_ref: string;
    version: number;
    index: number;
    address: string;
    status: string;
    credited: boolean;
    review: boolean;
    evidence: { tx_hash: string; position: string; units: string }[];
}

// A local source is constructed by the main process. It has no server, token or order authority.
export function localRange(binding: Binding): { first: number; last: number } {
    const range = /^([1-9]\d{0,9})-([1-9]\d{0,9})$/.exec(binding.method_id);
    valid(/^local:[a-f0-9]{24}$/.test(binding.owner) && binding.merchant_id === 'local' && range);
    const first = Number(range[1]);
    const last = Number(range[2]);
    valid(first >= 2 && last >= first && last <= 2147483647 && last - first < 1000);
    return { first, last };
}

export function scopeOrigin(scope: Scope): string {
    if (scope.origin !== 'local') {
        valid(scope.binding.merchant_id !== 'local');
        return trustedOrigin(scope.origin);
    }
    valid(!scope.offline && scope.timestamp === null);
    localRange(scope.binding);
    return scope.origin;
}

export function sweepEligible(item: Item): boolean {
    return !item.review && item.evidence.length > 0 && (item.status === 'confirmed' ||
        (item.credited && (item.status === 'credited' || item.status === 'resolved')));
}

export const fileLimit = 8 * 1024 * 1024;
export function valid(condition: unknown): asserts condition {
    if (!condition) throw new InputError('同步资料不完整或与当前钱包不符，请核对授权、网络和地址。');
}

export function fields(data: unknown, keys: string[]): asserts data is Record<string, unknown> {
    valid(data !== null && typeof data === 'object' && !Array.isArray(data) &&
        Object.keys(data).length === keys.length && keys.every(key => Object.hasOwn(data, key)));
}

export function parseJson(json: string): unknown {
    valid(typeof json === 'string' && Buffer.byteLength(json) <= fileLimit);
    const data: unknown = JSON.parse(json);
    valid(JSON.stringify(data) === json);
    return data;
}

export function ref(value: unknown): asserts value is string {
    valid(typeof value === 'string' && /^[a-f0-9]{64}$/.test(value));
}

export function timestamp(value: unknown): asserts value is string {
    valid(typeof value === 'string' && /^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/.test(value) &&
        new Date(value).toISOString() === value);
}

/** A site grants signing access only through an explicitly permanent mainnet device. */
export function assertMainnetPairing(scope: Scope): void {
    valid(scope.origin !== 'local' && scope.offline === false && scope.binding.environment === 'mainnet');
    assertMainnetOwner(scope.binding);
    if (scope.timestamp !== null) throw new InputError('临时设备仅供核对。请使用钱包归属人生成的主网归集配对码。');
}

/** A missing or invalid expiry must never promote a timed device to a permanent one. */
export function scopeExpiry(scope: Scope): number | null {
    if (scope.origin === 'local') {
        scopeOrigin(scope);
        return null;
    }
    if (scope.timestamp === null) {
        assertMainnetPairing(scope);
        return null;
    }
    timestamp(scope.timestamp);
    return Date.parse(scope.timestamp);
}

export function pairingCurrent(scope: Scope, now = Date.now()): boolean {
    const expiry = scopeExpiry(scope);
    return !scope.offline && (expiry === null || expiry > now);
}

export function trustedOrigin(value: string): string {
    if (typeof value === 'string' && /^https:\/\/[a-z0-9.-]+(?::[0-9]+)?\/?$/.test(value) && value.length <= 255) {
        try {
            const parsed = new URL(value);
            if (parsed.origin === value.replace(/\/$/, '') && !parsed.hostname.endsWith('.')) return parsed.origin;
        } catch { /* Report the same error for every malformed origin. */ }
    }
    throw new InputError('请输入可信的 HTTPS 站点，例如 https://pay.example.com，不要填写路径或参数。');
}

function id(value: unknown): value is string {
    return typeof value === 'string' && /^[1-9]\d{0,19}$/.test(value);
}

export function assertMainnetOwner({ merchant_id, owner }: Pick<Binding, 'merchant_id' | 'owner'>): void {
    if (merchant_id === 'channel' && typeof owner === 'string' && /^user:[1-9]\d{0,19}$/.test(owner)) return;
    if (id(merchant_id) && owner === 'merchant:' + merchant_id) return;
    throw new InputError('平台主网钱包仅允许按支付渠道授权归集。请使用归属人生成的渠道配对码。');
}

export function verifyBinding(wallet: PublicWallet, data: unknown, origin?: string): Binding {
    fields(data, ['ref', 'version', 'owner', 'merchant_id', 'method_id', 'environment', 'network', 'asset',
        'source_fingerprint', 'path', 'script', 'contract_address']);
    ref(data.ref);
    valid(data.version === 1 && typeof data.owner === 'string');
    if (origin === 'local') {
        valid(typeof data.method_id === 'string' && data.owner === 'local:' + wallet.summary.id);
        localRange(data as unknown as Binding);
        valid(data.ref === hash(JSON.stringify(['local', wallet.summary.id, data.source_fingerprint, data.method_id, data.contract_address])));
    } else if (data.merchant_id === 'channel') {
        valid(id(data.method_id));
        valid(data.environment === 'mainnet');
        assertMainnetOwner({ merchant_id: data.merchant_id, owner: data.owner });
    } else {
        valid(id(data.method_id) && id(data.merchant_id) && (/^user:[1-9]\d{0,19}$/.test(data.owner) || data.owner === 'merchant:' + data.merchant_id));
    }
    const branch = wallet.branches.find(b => b.fingerprint === data.source_fingerprint);
    valid(branch && wallet.summary.environment === data.environment && branch.network === data.network &&
        branch.asset === data.asset && branch.path === data.path && branch.script === data.script);
    if (branch.asset === 'USDT') {
        const token = data.contract_address;
        valid(typeof token === 'string' && token.length > 0);
        const isEvm = branch.network.startsWith('ethereum-');
        const allowed = data.environment === 'mainnet' ? contracts('mainnet') :
            contracts('testnet', { sepolia: isEvm ? token : '', shasta: isEvm ? '' : token });
        valid(token === (isEvm ? allowed.ethereum : allowed.tron));
    } else valid(data.contract_address === null);
    for (const index of [0, 1]) valid(derivePublicAddress(branch, index) === branch.addresses[index]);
    return data as unknown as Binding;
}

export function verifyItem(wallet: PublicWallet, binding: Binding, value: unknown): Item {
    const channel = binding.merchant_id === 'channel';
    fields(value, ['ref', 'request_ref', 'version', 'index', 'address', 'status', 'credited', 'review', 'evidence',
        ...(channel ? ['merchant_id', 'assignment_id'] : [])]);
    if (channel) valid(id(value.merchant_id) && id(value.assignment_id));
    ref(value.ref);
    ref(value.request_ref);
    valid(typeof value.index === 'number' && Number.isSafeInteger(value.index) && value.index >= 2 &&
        value.index <= 2147483647 && typeof value.version === 'number' && Number.isSafeInteger(value.version) &&
        value.version >= 1 && typeof value.status === 'string' && /^[a-z_]{1,24}$/.test(value.status) &&
        typeof value.credited === 'boolean' && typeof value.review === 'boolean' && Array.isArray(value.evidence));
    if (binding.merchant_id === 'local') {
        const { first, last } = localRange(binding);
        valid(value.index >= first && value.index <= last && !value.credited &&
            (value.status === 'confirmed') === (value.evidence.length > 0));
    }
    const branch = wallet.branches.find(b => b.fingerprint === binding.source_fingerprint);
    valid(branch && derivePublicAddress(branch, value.index) === value.address);
    const seen = new Set<string>();
    for (const event of value.evidence) {
        fields(event, ['tx_hash', 'position', 'units']);
        valid(typeof event.tx_hash === 'string' && /^(?:0x)?[0-9a-fA-F]{64}$/.test(event.tx_hash) &&
            typeof event.position === 'string' && /^(vout|log|native):(0|[1-9]\d{0,19})$/.test(event.position) &&
            typeof event.units === 'string' && /^[1-9]\d{0,77}$/.test(event.units));
        const key = event.tx_hash.toLowerCase().replace(/^0x/, '') + ':' + event.position;
        valid(!seen.has(key));
        seen.add(key);
    }
    return value as unknown as Item;
}

export function assertSingleAssignment(items: Item[]): void {
    const first = items[0];
    if (!first || items.some(item => item.merchant_id !== first.merchant_id || item.assignment_id !== first.assignment_id)) {
        throw new InputError('每批归集只能选择同一订单商户、同一次渠道分配的地址。');
    }
}

export function hash(value: string): string {
    return createHash('sha256').update(value).digest('hex');
}

export function deviceKey(): string {
    const device = generateKeyPairSync('ed25519');
    return device.privateKey.export({ format: 'der', type: 'pkcs8' }).toString('base64');
}

/** Fingerprint the same raw public key the server receives at pairing. */
function devicePublicKey(device: ReturnType<typeof createPrivateKey>): Buffer {
    valid(device.asymmetricKeyType === 'ed25519');
    return Buffer.from(createPublicKey(device).export({ format: 'jwk' }).x!, 'base64url');
}

export function deviceFingerprint(key: string): string {
    const device = createPrivateKey({ key: Buffer.from(key, 'base64'), format: 'der', type: 'pkcs8' });
    return createHash('sha256').update(devicePublicKey(device)).digest('hex');
}

export interface SyncRequest {
    origin: string;
    method: 'POST' | 'GET';
    path: string;
    headers: Record<string, string>;
    body: string;
    signal: AbortSignal;
}

export type Transport = (request: SyncRequest) => Promise<{ status: number; json: string }>;

// Resolve a route only. Node retains end-to-end TLS, with no redirects, cookies or shared session.
export async function siteResponse(options: SyncRequest, timeout: number, resolveProxy?: ProxyResolver): Promise<IncomingMessage> {
    const { method, headers, signal, body } = options;
    const origin = trustedOrigin(options.origin);
    const agent = resolveProxy ? await siteAgent(origin, resolveProxy, signal) : false;
    signal.throwIfAborted();
    const response = Promise.withResolvers<IncomingMessage>();
    const req = request(origin + options.path, { method, headers, signal, timeout, agent, rejectUnauthorized: true }, response.resolve);
    // CONNECT may still be pending before the request has a socket.
    const cancel = () => response.reject(signal.reason);
    signal.addEventListener('abort', cancel, { once: true });
    req.on('error', response.reject);
    req.on('timeout', () => req.destroy(new InputError('钱包站点连接超时，请检查网络和系统代理。')));
    try {
        req.end(body);
        return await response.promise;
    } catch (error) {
        signal.throwIfAborted();
        const code = (error as NodeJS.ErrnoException).code;
        if (code === 'ECONNRESET') throw new InputError('钱包站点连接被重置，请检查网络和系统代理。');
        if (code === 'ERR_PROXY_TUNNEL' || (agent && code === 'ECONNREFUSED')) {
            throw new InputError('无法通过系统代理连接钱包站点，请检查代理服务、端口和访问权限。');
        }
        if (code?.includes('CERT') || code === 'UNABLE_TO_VERIFY_LEAF_SIGNATURE') {
            throw new InputError('无法验证 HTTPS 证书，请检查站点、系统时间和代理设置。');
        }
        if (error instanceof InputError) throw error;
        throw new InputError('无法连接钱包站点，请检查站点域名、网络和系统代理。');
    } finally {
        signal.removeEventListener('abort', cancel);
    }
}

export async function httpsTransport(options: SyncRequest, resolveProxy?: ProxyResolver) {
    const signal = AbortSignal.any([options.signal, AbortSignal.timeout(20_000)]);
    try {
        const response = await siteResponse({ ...options, signal }, 20_000, resolveProxy);
        const status = response.statusCode ?? 0;
        if (status !== 200) {
            response.destroy();
            return { status, json: '' };
        }
        if (!/^application\/json(?:;|$)/i.test(response.headers['content-type'] ?? '')) {
            response.destroy();
            throw new InputError('钱包站点未返回 JSON，请检查站点和代理是否要求网页验证。');
        }
        const chunks: Buffer[] = [];
        let size = 0;
        for await (const part of response) {
            size += part.length;
            if (size > fileLimit) throw new InputError('钱包站点返回的数据过大。');
            chunks.push(part);
        }
        if (!response.complete) throw new Error();
        return { status, json: Buffer.concat(chunks).toString('utf8') };
    } catch (error) {
        options.signal.throwIfAborted();
        if (signal.aborted) throw new InputError('钱包站点连接超时，请检查网络和系统代理。');
        if (error instanceof InputError) throw error;
        throw new InputError('钱包站点响应中断，请检查网络和系统代理。');
    }
}

export interface SweepReport {
    index: number;
    address: string;
    tx_hash: string;
    amount_units: string;
    confirmed_at: string;
}

function reportBody(report: SweepReport): string {
    fields(report, ['index', 'address', 'tx_hash', 'amount_units', 'confirmed_at']);
    const { index, address, tx_hash, amount_units, confirmed_at } = report;
    valid(Number.isSafeInteger(index) && index >= 2 && index <= 2147483647 &&
        typeof address === 'string' && /^[a-zA-Z0-9]{20,100}$/.test(address) &&
        typeof amount_units === 'string' && /^[1-9]\d{0,77}$/.test(amount_units) && BigInt(amount_units) < 1n << 256n);
    ref(tx_hash);
    valid(!/^0+$/.test(tx_hash));
    timestamp(confirmed_at);
    return JSON.stringify({ index, address, tx_hash, amount_units, confirmed_at });
}

export async function signedRequest(
    transport: Transport, signal: AbortSignal, origin: string, key: string, path: string,
    auth: { code: string } | { code: string; binding: string; mode: PairingMode } |
        { token: string } | { token: string; report: SweepReport },
) {
    signal.throwIfAborted();
    valid(trustedOrigin(origin) === origin);
    if ('code' in auth) {
        fields(auth, 'binding' in auth ? ['code', 'binding', 'mode'] : ['code']);
        ref(auth.code);
        valid(path === '/wallet/v1/pair');
        if ('binding' in auth) {
            ref(auth.binding);
            valid(auth.mode === 'readonly' || auth.mode === 'manual' || auth.mode === 'automatic');
        }
    } else if ('report' in auth) {
        ref(auth.token);
        valid(path === '/wallet/v1/sweeps');
    } else {
        ref(auth.token);
        valid(path === '/wallet/v1/bindings' || path === '/wallet/v1/bindings?automatic=1' ||
            /^\/wallet\/v1\/updates\/(?:darwin-arm64|linux-x64|win32-x64)(?:\/(?:0|[1-9]\d{0,5})(?:\.(?:0|[1-9]\d{0,5})){2}\/archive)?$/.test(path) ||
            /^\/wallet\/v1\/addresses\/[a-f0-9]{64}$/.test(path) ||
            /^\/wallet\/v1\/sweep-check\/[a-f0-9]{64}\?(?:automatic=1&)?destination_key=[a-f0-9]{64}$/.test(path) ||
            /^\/wallet\/v1\/addresses\?binding=[a-f0-9]{64}&limit=100(?:&cursor=[a-f0-9]{64})?$/.test(path));
    }
    const device = createPrivateKey({ key: Buffer.from(key, 'base64'), format: 'der', type: 'pkcs8' });
    valid(device.asymmetricKeyType === 'ed25519');
    const method = 'code' in auth || 'report' in auth ? 'POST' : 'GET';
    const token = 'token' in auth ? auth.token : '';
    const body = 'code' in auth ? JSON.stringify({
        code: auth.code, public_key: devicePublicKey(device).toString('base64'),
        ...('binding' in auth ? { binding: auth.binding, mode: auth.mode } : {}),
    }) : 'report' in auth ? reportBody(auth.report) : '';
    const time = String(Math.floor(Date.now() / 1000));
    const nonce = randomBytes(16).toString('hex');
    const bytes = Buffer.from([method, origin, path, time, nonce, hash(body), hash(token)].join('\n'));
    const headers: Record<string, string> = {
        Accept: 'application/json', 'X-Wallet-Time': time, 'X-Wallet-Nonce': nonce,
        'X-Wallet-Signature': sign(null, bytes, device).toString('base64'),
    };
    if (token) headers.Authorization = 'Bearer ' + token;
    if (body) headers['Content-Type'] = 'application/json';
    const result = await transport({ origin, path, method, body, headers, signal });
    signal.throwIfAborted();
    return result;
}
