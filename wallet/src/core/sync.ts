import { basename } from 'node:path';
import { isDeepStrictEqual } from 'node:util';
import type { Result, Scope, SyncAction } from '../contracts.js';
import { observeBalances } from './balances.js';
import { readLocalFile } from './local-file.js';
import {
    assertMainnetOwner, assertSingleAssignment, deviceFingerprint, deviceKey, fields, fileLimit, hash, httpsTransport, pairingCurrent, parseJson, ref,
    signedRequest, timestamp, trustedOrigin, valid, verifyBinding, verifyItem, type Item, type Transport,
} from './sync-protocol.js';
import { scopeId, SyncStore } from './sync-store.js';
import { feeAccounts, InputError, type PublicWallet } from './wallet.js';
import { assertScopeAllowed, mainnetDepth, tronMainnetGenesis } from './mainnet.js';
import { contracts } from './payment-config.js';
import { custodian } from './sweep-journal.js';
import type { FundingProof } from './utxo.js';
import type { EvmProof } from './evm.js';
import { shastaGenesis, type TronProof } from './tron.js';

export interface SecretStorage {
    available(): Promise<boolean>;
    seal(value: string): Promise<Buffer>;
    unseal(value: Buffer): Promise<string>;
}

export class AutomationUnavailable extends InputError {}
export class PairingLost extends InputError {}
export class SweepDenied extends InputError {}

interface Device {
    id: string;
    key: string;
    token: string;
    expires: string | null;
}

interface Pending {
    scope: Scope;
    items: Item[];
    code?: string;
}

const inputKeys: Record<SyncAction['kind'], string[]> = {
    sources: [], deviceFingerprint: ['id'], pairPreview: ['origin', 'package'], manifestPreview: ['origin'],
    confirmScope: ['id'], forgetScope: ['id'], syncPage: ['id', 'page', 'refresh'],
    syncItem: ['id', 'page', 'ref'], checkBalances: ['id', 'page', 'nodeUrl', 'genesisHash', 'contractAddress'],
};

async function checkedItems(wallet: PublicWallet, scope: Scope, values: unknown, signal: AbortSignal): Promise<Item[]> {
    valid(Array.isArray(values) && values.length <= (scope.offline ? 5000 : 100));
    const items: Item[] = [];
    for (const [index, value] of values.entries()) {
        if (index && index % 25 === 0) await new Promise<void>(resolve => setImmediate(resolve));
        signal.throwIfAborted();
        items.push(verifyItem(wallet, scope.binding, value));
    }
    return items;
}

export class WalletSync {
    private pending: Pending | undefined;
    private controller = new AbortController();

    constructor(
        private readonly store: SyncStore,
        private readonly secrets: SecretStorage,
        private readonly pickManifest: () => Promise<string | undefined>,
        private readonly transport: Transport = httpsTransport,
        private readonly observe: typeof observeBalances = observeBalances,
        private readonly automatic = false,
        private readonly checkSession?: (automaticScope?: string) => void,
    ) {}

    forAutomation(): WalletSync {
        return new WalletSync(this.store, this.secrets, this.pickManifest, this.transport, this.observe, true, this.checkSession);
    }

    private checkPath(receipt: string): string {
        return '/wallet/v1/sweep-check/' + receipt + (this.automatic ? '?automatic=1&destination_key=' : '?destination_key=');
    }

    lock(): void {
        this.pending = undefined;
        this.controller.abort();
        this.controller = new AbortController();
    }

    private async requireStorage(signal: AbortSignal): Promise<void> {
        const available = await this.secrets.available();
        signal.throwIfAborted();
        if (!available) throw new InputError('系统安全存储不可用。请启用系统密钥库，或使用离线清单。');
    }

    private async preview(wallet: PublicWallet, action: Extract<SyncAction, { kind: 'pairPreview' | 'manifestPreview' }>,
        signal: AbortSignal): Promise<Result> {
        const origin = trustedOrigin(action.origin);
        const offline = action.kind === 'manifestPreview';
        let data: unknown;
        if (offline) {
            const path = await this.pickManifest();
            signal.throwIfAborted();
            if (!path) return { kind: 'cancelled' };
            valid(/\.json$/i.test(path) && !/\.backup\./i.test(basename(path)));
            const bytes = await readLocalFile(path, fileLimit);
            signal.throwIfAborted();
            valid(bytes[0] === 0x7b);
            data = parseJson(new TextDecoder('utf-8', { fatal: true }).decode(bytes));
        } else {
            await this.requireStorage(signal);
            valid(typeof action.package === 'string' && action.package.length <= 4096);
            data = parseJson(action.package);
        }
        fields(data, offline ? ['origin', 'binding', 'items', 'exported_at'] : ['origin', 'code', 'binding']);
        if (data.origin !== origin) throw new InputError('手动输入的站点与资料不一致，已停止。');
        const binding = verifyBinding(wallet, data.binding);
        const id = scopeId(wallet, origin, binding, offline);
        const scope = { id, origin, binding, offline, timestamp: new Date().toISOString() };
        if (offline) {
            timestamp(data.exported_at);
            scope.timestamp = data.exported_at;
            const items = await checkedItems(wallet, scope, data.items, signal);
            signal.throwIfAborted();
            this.pending = { scope, items };
        } else {
            ref(data.code);
            if (binding.environment === 'mainnet') this.store.mainnetDevice(wallet, scope);
            this.pending = { scope, items: [], code: data.code };
        }
        return { kind: 'scopePreview', scope: structuredClone(scope), count: this.pending.items.length };
    }

    private async pairingKey(wallet: PublicWallet, scope: Scope, create: boolean) {
        if (wallet.summary.environment === 'testnet') return { key: deviceKey() };
        const sealed = this.store.mainnetDevice(wallet, scope);
        const owner = custodian(scope);
        const id = wallet.summary.id;
        if (sealed) {
            const device = JSON.parse(await this.secrets.unseal(sealed));
            fields(device, ['id', 'owner', 'key']);
            valid(device.id === id && device.owner === owner && typeof device.key === 'string');
            return { key: device.key, device: sealed };
        }
        if (!create) throw new InputError('此设备尚未绑定主网保管方。请使用当前版本重新配对。');
        const key = deviceKey();
        const device = await this.secrets.seal(JSON.stringify({ id, owner, key }));
        valid(Buffer.isBuffer(device) && device.length > 0);
        return { key, device };
    }

    async approvalScope(wallet: PublicWallet, id: string): Promise<Scope> {
        const { scope, sealed } = this.store.load(wallet, id);
        const signal = this.controller.signal;
        valid(wallet.summary.environment === 'mainnet' && !scope.offline && sealed);
        assertMainnetOwner(scope.binding);
        await this.authorize(wallet, scope, sealed, signal, true);
        this.checkSession?.();
        signal.throwIfAborted();
        return scope;
    }

    private async pair(wallet: PublicWallet, pending: Pending, signal: AbortSignal) {
        const { scope, code } = pending;
        ref(code);
        await this.requireStorage(signal);
        const identity = await this.pairingKey(wallet, scope, true);
        signal.throwIfAborted();
        const { key } = identity;
        const result = await signedRequest(this.transport, signal, scope.origin, key, '/wallet/v1/pair', { code });
        if (result.status !== 200) throw new InputError('配对未通过。请核对站点、配对码有效期及本机时间。');
        const data = parseJson(result.json);
        fields(data, ['token', 'expires_at', 'binding']);
        valid(isDeepStrictEqual(scope.binding, data.binding));
        ref(data.token);
        valid((scope.binding.merchant_id === 'channel') === (data.expires_at === null));
        if (data.expires_at !== null) timestamp(data.expires_at);
        scope.timestamp = data.expires_at;
        valid(pairingCurrent(scope));
        const device: Device = { id: scope.id, token: data.token, key, expires: data.expires_at };
        const sealed = await this.secrets.seal(JSON.stringify(device));
        valid(Buffer.isBuffer(sealed) && sealed.length > 0);
        return { sealed, device: identity.device };
    }

    async automaticStatus(wallet: PublicWallet, scope: Scope, signal: AbortSignal): Promise<'ready' | 'paused' | 'denied'> {
        const current = this.store.load(wallet, scope.id);
        valid(this.automatic && current.sealed && isDeepStrictEqual(current.scope, scope) &&
            scope.timestamp === null && scope.binding.merchant_id === 'channel' && scope.binding.environment === 'mainnet');
        let status: 'ready' | 'paused' | 'denied' = 'denied';
        await this.authorize(wallet, scope, current.sealed, signal, true, value => { status = value; });
        signal.throwIfAborted();
        return status;
    }

    private async authorize(wallet: PublicWallet, scope: Scope, sealed: Buffer, signal: AbortSignal, signing = false,
        status?: (value: 'ready' | 'paused' | 'denied') => void) {
        const deny = (): never => {
            this.store.remove(wallet, scope.id);
            throw new PairingLost('授权已失效或范围已变化，已移除本地授权和地址。请重新配对。');
        };
        await this.requireStorage(signal);
        const device: Device = JSON.parse(await this.secrets.unseal(sealed));
        signal.throwIfAborted();
        valid(device.id === scope.id && device.expires === scope.timestamp);
        if (signing && scope.binding.environment === 'mainnet') {
            const identity = await this.pairingKey(wallet, scope, false);
            if (device.key !== identity.key) throw new InputError('主网设备密钥不一致，请重新配对。');
            signal.throwIfAborted();
        }
        ref(device.token);
        const get = async (path: string): Promise<unknown> => {
            if (!pairingCurrent(scope)) return deny();
            const transport: Transport = async request => {
                try { return await this.transport(request); } catch (error) {
                    signal.throwIfAborted();
                    if (!this.automatic) throw error;
                    throw new AutomationUnavailable('网络连接暂不可用，等待恢复后复核。');
                }
            };
            const response = await signedRequest(transport, signal, scope.origin, device.key, path, { token: device.token });
            if ([401, 403, 404].includes(response.status)) return deny();
            if (response.status === 409) return null;
            if (response.status === 422 && path.startsWith('/wallet/v1/addresses/')) {
                throw new InputError('地址或商户分配已变化，请重新同步该渠道。');
            }
            if (response.status === 422 && path.startsWith('/wallet/v1/sweep-check/')) {
                throw new SweepDenied('平台拒绝归集核查。请检查渠道是否暂停、设备权限、钱包归属、收款证据、网络和目标地址。');
            }
            if (this.automatic && (response.status === 429 || response.status >= 500)) {
                throw new AutomationUnavailable('平台暂不可用，等待恢复后复核。');
            }
            if (response.status === 429) throw new InputError('平台请求过于频繁，请稍后再试。');
            if (response.status !== 200) throw new InputError('只读接口暂不可用，已保留上次同步进度。');
            const data = parseJson(response.json);
            if (path === '/wallet/v1/bindings' || status) {
                fields(data, status ? ['bindings', 'automatic'] : ['bindings']);
                if (!isDeepStrictEqual(data.bindings, [scope.binding])) return deny();
                if (status) {
                    valid(data.automatic === 'ready' || data.automatic === 'paused' || data.automatic === 'denied');
                    status(data.automatic);
                }
            } else {
                if (!data || typeof data !== 'object' || !('binding' in data) ||
                    !isDeepStrictEqual(data.binding, scope.binding)) return deny();
            }
            return data;
        };
        valid(await get(status ? '/wallet/v1/bindings?automatic=1' : '/wallet/v1/bindings'));
        return get;
    }

    async checkTron(wallet: PublicWallet, scope: Scope, original: Item, target: string, signal: AbortSignal) {
        assertScopeAllowed(scope, this.automatic ? 'auto' : 'sweep');
        const { scope: current, sealed } = this.store.load(wallet, scope.id);
        const { network, environment } = scope.binding;
        valid(sealed && !scope.offline && network === (environment === 'mainnet' ? 'tron-mainnet' : 'tron-shasta') &&
            isDeepStrictEqual(current, scope));
        const get = await this.authorize(wallet, scope, sealed, signal, true);
        ref(original.ref);
        const { tronFeeAddress } = feeAccounts(wallet);
        valid(target !== tronFeeAddress);
        const query = this.checkPath(original.ref);
        const data = await get(query + hash(network + ':' + target));
        // Both addresses must be clear of other channels' orders and reserved addresses.
        valid(isDeepStrictEqual(data, await get(query + hash(network + ':' + tronFeeAddress))));
        fields(data, ['binding', 'item', 'minimum_confirmations', 'proofs', 'token_contract', 'genesis_hash']);
        if (!isDeepStrictEqual(verifyItem(wallet, scope.binding, data.item), original)) {
            throw new InputError('平台收款证据已变化，请先同步最新记录。');
        }
        const { minimum_confirmations: minimum, token_contract: contract, genesis_hash: genesis } = data;
        valid(typeof genesis === 'string' && genesis === (environment === 'mainnet' ? tronMainnetGenesis : shastaGenesis) &&
            typeof contract === 'string' && contract === scope.binding.contract_address);
        valid(typeof minimum === 'number' && Number.isSafeInteger(minimum) && minimum > 0 && minimum <= 100000);
        const proofs: TronProof[] = [];
        valid(Array.isArray(data.proofs) && data.proofs.length === original.evidence.length);
        for (const [i, event] of original.evidence.entries()) {
            const proof: unknown = data.proofs[i];
            fields(proof, ['tx_hash', 'position', 'height', 'block_hash']);
            const { height, block_hash } = proof;
            ref(block_hash);
            ref(event.tx_hash);
            valid(proof.tx_hash === event.tx_hash && proof.position === event.position && /^log:(0|[1-9]\d{0,3})$/.test(event.position) &&
                typeof height === 'number' && Number.isSafeInteger(height) && height > 0 &&
                block_hash.startsWith(height.toString(16).padStart(16, '0')));
            proofs.push({ tx_hash: event.tx_hash, position: event.position, height, block_hash });
        }
        this.checkSession?.(this.automatic ? scope.id : undefined);
        return { minimum: Math.max(minimum, mainnetDepth(network)), contract, genesis, proofs };
    }

    async checkEvm(wallet: PublicWallet, scope: Scope, original: Item, target: string, signal: AbortSignal) {
        assertScopeAllowed(scope, this.automatic ? 'auto' : 'sweep');
        const { scope: current, sealed } = this.store.load(wallet, scope.id);
        const { network, environment } = scope.binding;
        valid(sealed && !scope.offline && network === (environment === 'mainnet' ? 'ethereum-mainnet' : 'ethereum-sepolia') &&
            isDeepStrictEqual(current, scope));
        const get = await this.authorize(wallet, scope, sealed, signal, true);
        ref(original.ref);
        const destination = hash(network + ':' + target.toLowerCase());
        const data = await get(this.checkPath(original.ref) + destination);
        if ((this.automatic || environment === 'mainnet') && scope.binding.asset === 'USDT') {
            const { feeAddress } = feeAccounts(wallet);
            if (target !== feeAddress) valid(isDeepStrictEqual(data,
                await get(this.checkPath(original.ref) + hash(network + ':' + feeAddress.toLowerCase()))));
        }
        fields(data, ['binding', 'item', 'minimum_confirmations', 'proofs', 'token_contract']);
        if (!isDeepStrictEqual(verifyItem(wallet, scope.binding, data.item), original)) {
            throw new InputError('平台收款证据已变化，请先同步最新记录。');
        }
        const minimum = data.minimum_confirmations;
        valid(typeof minimum === 'number' && Number.isSafeInteger(minimum) && minimum > 0 && minimum <= 100000);
        const contract = data.token_contract;
        if (environment === 'mainnet') valid(contract === contracts('mainnet').ethereum);
        valid(contract === null || (typeof contract === 'string' && /^0x[0-9a-fA-F]{40}$/.test(contract)));
        if (scope.binding.asset === 'USDT') {
            valid(contract && contract.toLowerCase() === scope.binding.contract_address?.toLowerCase());
        }
        const proofs: EvmProof[] = [];
        valid(Array.isArray(data.proofs) && data.proofs.length === original.evidence.length);
        for (const [i, event] of original.evidence.entries()) {
            const proof: unknown = data.proofs[i];
            fields(proof, ['tx_hash', 'position', 'height', 'block_hash']);
            const { height, block_hash } = proof;
            valid(proof.tx_hash === event.tx_hash && proof.position === event.position &&
                typeof height === 'number' && Number.isSafeInteger(height) && height > 0 &&
                typeof block_hash === 'string' && /^0x[0-9a-f]{64}$/.test(block_hash));
            proofs.push({ tx_hash: event.tx_hash, position: event.position, height, block_hash });
        }
        this.checkSession?.(this.automatic ? scope.id : undefined);
        return { minimum: Math.max(minimum, mainnetDepth(network)), contract: scope.binding.contract_address ?? contract, proofs };
    }

    async checkSpend(wallet: PublicWallet, scope: Scope, selected: Item[], target: string, signal: AbortSignal): Promise<FundingProof[]> {
        assertScopeAllowed(scope, this.automatic ? 'auto' : 'sweep');
        assertSingleAssignment(selected);
        const { scope: current, sealed } = this.store.load(wallet, scope.id);
        valid(sealed && !scope.offline && isDeepStrictEqual(current, scope));
        const get = await this.authorize(wallet, scope, sealed, signal, true);
        const destination = hash(scope.binding.network + ':' + target);
        const proofs: FundingProof[] = [];
        for (const original of selected) {
            ref(original.ref);
            const data = await get(this.checkPath(original.ref) + destination);
            fields(data, ['binding', 'item', 'minimum_confirmations', 'proofs']);
            const item = verifyItem(wallet, scope.binding, data.item);
            if (!isDeepStrictEqual(original, item)) {
                throw new InputError('平台收款证据已变化。请同步最新变更并重新核对。');
            }
            const minimum = data.minimum_confirmations;
            valid(typeof minimum === 'number' && Number.isSafeInteger(minimum) && minimum > 0 && minimum <= 100000);
            valid(Array.isArray(data.proofs) && data.proofs.length === item.evidence.length);
            for (const [i, event] of item.evidence.entries()) {
                const proof: unknown = data.proofs[i];
                fields(proof, ['tx_hash', 'position', 'height', 'block_hash']);
                ref(proof.block_hash);
                valid(proof.tx_hash === event.tx_hash && proof.position === event.position && event.position.startsWith('vout:')
                    && typeof proof.height === 'number' && Number.isSafeInteger(proof.height) && proof.height > 0);
                proofs.push({ txid: event.tx_hash, vout: Number(event.position.slice(5)), height: proof.height,
                    blockHash: proof.block_hash, minimum: Math.max(minimum, mainnetDepth(scope.binding.network)) });
            }
        }
        this.checkSession?.(this.automatic ? scope.id : undefined);
        return proofs;
    }

    private async balances(wallet: PublicWallet, scope: Scope, action: Extract<SyncAction, { kind: 'checkBalances' }>,
        signal: AbortSignal): Promise<Result> {
        const { nodeUrl, genesisHash, contractAddress } = action;
        const { network, asset, contract_address: expected } = scope.binding;
        valid(typeof nodeUrl === 'string' && typeof genesisHash === 'string' && typeof contractAddress === 'string');
        if (network.startsWith('ethereum-') ? (expected ?? '').toLowerCase() !== contractAddress.toLowerCase()
            : (expected ?? '') !== contractAddress) throw new InputError('独立核对的合约地址与当前渠道不一致。');
        const items = this.store.candidates(wallet, scope);
        if (!items.length) throw new InputError('暂无可检查的地址。');
        const addresses = items.map(item => item.address);
        try {
            const evidence = Object.fromEntries(items.map(item => [item.address, item.evidence]));
            const observations = await this.observe({ network, asset, nodeUrl, genesisHash, contractAddress, evidence }, addresses, signal);
            signal.throwIfAborted();
            valid(observations.length === addresses.length && addresses.every(a => observations.some(b => b.address === a)));
            this.store.observe(scope, items, observations);
        } catch {
            signal.throwIfAborted();
            this.store.observe(scope, items, []);
            return { kind: 'addresses', data: { ...this.store.page(wallet, scope, action.page),
                warning: '无法核实本批余额或收款证据，请核对节点、网络和交易明细。旧值已标为过期。' } };
        }
        return { kind: 'addresses', data: this.store.page(wallet, scope, action.page) };
    }

    async execute(wallet: PublicWallet, action: SyncAction): Promise<Result> {
        const signal = this.controller.signal;
        const pending = this.pending;
        this.pending = undefined;
        try {
            fields(action, ['kind', ...inputKeys[action.kind]]);
            if (action.kind === 'deviceFingerprint') {
                const { scope } = this.store.load(wallet, action.id);
                valid(!scope.offline && scope.binding.environment === 'mainnet');
                await this.requireStorage(signal);
                const device = await this.pairingKey(wallet, scope, false);
                signal.throwIfAborted();
                return { kind: 'deviceFingerprint', fingerprint: deviceFingerprint(device.key) };
            }
            if (action.kind === 'syncPage') valid(typeof action.refresh === 'boolean');
            if (action.kind === 'pairPreview' || action.kind === 'manifestPreview') return await this.preview(wallet, action, signal);
            if (action.kind === 'confirmScope') {
                valid(pending && pending.scope.id === action.id);
                const { scope } = pending;
                valid(scopeId(wallet, scope.origin, scope.binding, scope.offline) === action.id);
                const pairing = scope.offline ? null : await this.pair(wallet, pending, signal);
                signal.throwIfAborted();
                this.store.register(wallet, scope, pairing?.sealed ?? null, pending.items, pairing?.device);
            }
            if (action.kind === 'forgetScope') this.store.remove(wallet, action.id);
            if (action.kind === 'sources' || action.kind === 'confirmScope' || action.kind === 'forgetScope') {
                return { kind: 'sources', sources: this.store.sources(wallet) };
            }
            valid(Number.isSafeInteger(action.page) && action.page >= 0 && action.page < 100_000_000);
            const { scope, sealed, cursor } = this.store.load(wallet, action.id);
            const get = sealed ? await this.authorize(wallet, scope, sealed, signal) : null;
            signal.throwIfAborted();
            if (action.kind === 'checkBalances') return await this.balances(wallet, scope, action, signal);
            let page = action.page;
            if (action.kind === 'syncItem') {
                valid(get);
                ref(action.ref);
                if (scope.binding.merchant_id === 'channel') valid(this.store.visible(scope, action.ref));
                const data = await get('/wallet/v1/addresses/' + action.ref);
                fields(data, ['binding', 'item']);
                const item = verifyItem(wallet, scope.binding, data.item);
                valid(item.ref === action.ref);
                this.store.commit(scope.id, [item]);
            } else if (get && action.refresh) {
                const path = '/wallet/v1/addresses?binding=' + scope.binding.ref + '&limit=100';
                let reset = cursor === null;
                let data = await get(cursor ? path + '&cursor=' + cursor : path);
                if (!data && cursor) {
                    reset = true;
                    data = await get(path);
                }
                fields(data, ['binding', 'items', 'cursor', 'has_more', 'snapshot']);
                ref(data.cursor);
                valid(data.snapshot === reset && typeof data.has_more === 'boolean' && (!data.has_more || data.cursor !== cursor));
                const items = await checkedItems(wallet, scope, data.items, signal);
                signal.throwIfAborted();
                this.store.commit(scope.id, items, { cursor: data.cursor, reset, more: data.has_more });
                if (reset) page = 0;
            }
            return { kind: 'addresses', data: this.store.page(wallet, scope, page) };
        } catch (error) {
            if (error instanceof InputError) throw error;
            throw new InputError('无法完成只读同步，请检查站点、授权、清单或本地存储。');
        }
    }
}
