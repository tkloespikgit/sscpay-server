import { randomBytes } from 'node:crypto';
import { isDeepStrictEqual as same } from 'node:util';
import type { Scope } from '../contracts.js';
import type { EvmArchive } from './evm-journal.js';
import { EthereumNode } from './evm-node.js';
import {
    revokeBatchSize, revokeGroupKey, revokeDelay, revokeGas, type RevokeBatch, type RevokeGrantRequest, type RevokeItem,
    type RevokeNode, type RevokeSignRequest,
} from './evm-revoke.js';
import { verifyRevokeBatch, verifyRevokeItem } from './evm-revoke-sign.js';
import { verifyEvmArchive } from './evm-sign.js';
import type { EvmNode, EvmSigned } from './evm.js';
import { walletCredentials, type NodeCredentials } from './node-credentials.js';
import { ResourceWait } from './sweep-errors.js';
import { valid } from './sync-protocol.js';
import type { SyncStore } from './sync-store.js';
import type { SecretStorage } from './sync.js';
import type { PublicWallet } from './wallet.js';

interface Services {
    grant(request: RevokeGrantRequest, signal: AbortSignal): Promise<{ sealed: Uint8Array }>;
    sign(request: RevokeSignRequest, signal: AbortSignal): Promise<EvmSigned>;
    alert(message: string): void;
}
interface Session {
    walletId: string;
    key: Buffer;
    sealed: Uint8Array;
}
type Node = RevokeNode & Pick<EvmNode, 'status'>;
type Entry = { item: RevokeItem; nodeUrl: string };
type Waiting = { readyAt: number; entries: Entry[] };

async function original(store: SyncStore, secrets: SecretStorage, wallet: PublicWallet, id: string): Promise<Entry> {
    const { sealed } = store.evm.read(wallet.summary.id, id);
    const archive: EvmArchive = JSON.parse(await secrets.unseal(sealed));
    const { intent, signed, cleanup } = archive;
    valid(archive.id === id && archive.job === id && intent.sponsor && cleanup && typeof cleanup.nodeUrl === 'string');
    verifyEvmArchive(wallet, intent, signed);
    store.evm.verify(wallet.summary.id, archive);
    const item = { id, intent, signed, signature: cleanup.signature };
    verifyRevokeItem(item);
    return { item, nodeUrl: cleanup.nodeUrl };
}

export async function reservedForRevocations(store: SyncStore, secrets: SecretStorage, wallet: PublicWallet): Promise<bigint> {
    let reserve = 0n;
    const journal = store.evm.revocations;
    const pending = new Set(journal.pending(wallet.summary.id).map(row => row.txid));
    for (const { id, batch } of journal.tasks(wallet.summary.id)) {
        if (batch && !pending.has(batch)) continue;
        const { item } = await original(store, secrets, wallet, id);
        reserve += BigInt(item.intent.maxFeePerGas) * BigInt(revokeGas(1));
    }
    return reserve;
}

function group({ item: { intent }, nodeUrl }: Entry): string {
    return JSON.stringify([revokeGroupKey(intent), nodeUrl]);
}

/** The original sweep authorizes only removal of its own delegation. No new transfer is possible here. */
export class EvmRevocations {
    private session?: Session | undefined;
    private controller = new AbortController();
    private retryAt = 0;
    private previousScan = '';
    private notifying = 0;
    private running = false;
    private lastReplay = new Map<string, number>();
    warning = '';

    constructor(private readonly store: SyncStore, private readonly secrets: SecretStorage, private readonly services: Services,
        private readonly connect: (url: string, signal: AbortSignal, credentials: NodeCredentials) => Node =
            (url, signal, credentials) => new EthereumNode(url, signal, credentials)) {}

    get active(): boolean {
        return !!this.session && this.store.evm.revocations.hasPending(this.session.walletId);
    }

    lock(): void {
        this.controller.abort();
        this.controller = new AbortController();
        this.session?.key.fill(0);
        this.session?.sealed.fill(0);
        this.session = undefined;
        this.lastReplay.clear();
        this.retryAt = this.notifying = 0;
        this.previousScan = '';
        this.warning = '';
    }

    async authorize(wallet: PublicWallet, scope: Scope, backup: Buffer, password: string, passphrase: string): Promise<void> {
        const walletId = wallet.summary.id;
        valid(wallet.summary.environment === 'testnet' && scope.binding.network === 'ethereum-sepolia' && scope.binding.asset === 'USDT');
        if (this.session) {
            valid(this.session.walletId === walletId);
            return;
        }
        const signal = this.controller.signal;
        const key = randomBytes(32);
        const request: RevokeGrantRequest = { kind: 'revokeGrant', scope, walletId, password, passphrase,
            backup: Buffer.from(backup), key: Buffer.from(key) };
        try {
            const { sealed } = await this.services.grant(request, signal);
            signal.throwIfAborted();
            valid(sealed instanceof Uint8Array && sealed.length > 32 && sealed.length <= 16384);
            this.session = { walletId, key, sealed };
        } finally {
            if (this.session?.key !== key) key.fill(0);
            request.backup.fill(0);
            request.key.fill(0);
        }
    }

    async resume(wallet: PublicWallet, backup: Buffer, password: string, passphrase: string): Promise<void> {
        if (wallet.summary.environment !== 'testnet') return;
        const signal = this.controller.signal;
        const tasks = this.store.evm.revocations.tasks(wallet.summary.id);
        for (const task of tasks) {
            let entry: Entry;
            try {
                entry = await original(this.store, this.secrets, wallet, task.id);
            } catch {
                if (signal.aborted) return;
                continue;
            }
            if (signal.aborted) return;
            try {
                await this.authorize(wallet, entry.item.intent.scope, backup, password, passphrase);
                return;
            } catch { break; }
        }
        if (tasks.length && !signal.aborted) this.warn('无法恢复委托撤销，请检查系统安全存储和原交易记录后重新解锁。');
    }

    private warn(message: string): void {
        if (message !== this.warning || Date.now() >= this.notifying) {
            this.notifying = Date.now() + revokeDelay;
            this.services.alert(message);
        }
        this.warning = message;
    }

    private async publish(node: Node, walletId: string, batch: RevokeBatch, signal: AbortSignal): Promise<void> {
        const journal = this.store.evm.revocations;
        const { txid } = batch.signed;
        const guard = () => {
            signal.throwIfAborted();
            valid(this.session?.walletId === walletId && journal.pending(walletId).some(row => row.txid === txid));
        };
        guard();
        this.lastReplay.set(txid, Date.now());
        await node.broadcastRevoke(batch, guard);
        guard();
        journal.record(walletId, txid, { state: 'pending' }, []);
    }

    private async reconcile(wallet: PublicWallet, signal: AbortSignal): Promise<boolean> {
        const journal = this.store.evm.revocations;
        const walletId = wallet.summary.id;
        let pending = false;
        for (const row of journal.pending(walletId, true)) {
            if (row.status.state === 'conflict') {
                this.warn('撤销记录与链上状态冲突，已暂停重播，请人工核对。');
                pending = true;
                continue;
            }
            const batch: RevokeBatch = JSON.parse(await this.secrets.unseal(row.sealed));
            verifyRevokeBatch(batch);
            valid(row.txid === batch.signed.txid);
            const entries = await Promise.all(batch.plan.items.map(item => original(this.store, this.secrets, wallet, item.id)));
            valid(entries.every((entry, i) => same(entry.item, batch.plan.items[i]) && group(entry) === group(entries[0]!)));
            signal.throwIfAborted();
            const node = this.connect(entries[0]!.nodeUrl, signal, walletCredentials(this.store, this.secrets, walletId));
            const { status, cleared } = await node.revokeStatus(batch);
            signal.throwIfAborted();
            journal.record(walletId, row.txid, status, cleared);
            if (status.state === 'confirmed' || status.state === 'failed') {
                this.lastReplay.delete(row.txid);
                if (cleared.length !== entries.length) this.warn('撤销交易已上链，部分地址仍有委托，请核对原记录。');
                continue;
            }
            pending = true;
            if (status.state === 'conflict') this.warn('撤销记录与链上状态冲突，已暂停重播，请人工核对。');
            if (status.state === 'unknown' && journal.pending(walletId).some(r => r.txid === row.txid) &&
                Date.now() - (this.lastReplay.get(row.txid) ?? row.created) >= 60000) {
                await this.publish(node, walletId, batch, signal);
            }
        }
        return pending;
    }

    private async collect(wallet: PublicWallet, signal: AbortSignal): Promise<Waiting[]> {
        const { evm } = this.store;
        const walletId = wallet.summary.id;
        const groups = new Map<string, Waiting>();
        for (const task of evm.revocations.tasks(walletId)) {
            if (task.batch) continue;
            let entry: Entry;
            let readyAt = task.readyAt;
            try {
                entry = await original(this.store, this.secrets, wallet, task.id);
                signal.throwIfAborted();
                if (readyAt === null) {
                    // This also watches manual sweeps, including reverts, without needing a user to refresh history.
                    const { intent, signed } = entry.item;
                    const next = await this.connect(entry.nodeUrl, signal,
                        walletCredentials(this.store, this.secrets, walletId)).status(intent, signed);
                    signal.throwIfAborted();
                    const prior = evm.read(walletId, task.id).status;
                    const status = same(prior, next) ? prior : evm.record(walletId, task.id, 'observed', next);
                    if (status.state === 'conflict') this.warn('原代付交易存在冲突，暂不撤销，请复核。');
                    if (status.state === 'unknown' && Date.now() >= intent.sponsor!.deadline * 1000) {
                        this.warn('原代付指令已过期，交易结果未知。请保留原哈希并查链，勿重复转账。');
                    }
                    if (status.state !== 'confirmed' && status.state !== 'failed') continue;
                    readyAt = evm.revocations.info(walletId, task.id)?.readyAt ?? null;
                    valid(readyAt !== null);
                }
            } catch {
                signal.throwIfAborted();
                this.warn('部分代付记录尚未核实，已保留并等待复查。');
                continue;
            }
            const key = group(entry);
            const waiting: Waiting = groups.get(key) ?? { readyAt, entries: [] };
            waiting.entries.push(entry);
            waiting.readyAt = Math.min(waiting.readyAt, readyAt);
            groups.set(key, waiting);
        }
        return [...groups.values()].sort((a, b) => a.readyAt - b.readyAt);
    }

    private async submit(entries: Entry[], session: Session, signal: AbortSignal): Promise<boolean> {
        const { walletId } = session;
        const journal = this.store.evm.revocations;
        const node = this.connect(entries[0]!.nodeUrl, signal, walletCredentials(this.store, this.secrets, walletId));
        const items = entries.map(e => e.item);
        let inspection: Awaited<ReturnType<RevokeNode['inspectRevoke']>>;
        try {
            inspection = await node.inspectRevoke(structuredClone(items));
        } catch (error) {
            signal.throwIfAborted();
            this.warn(error instanceof ResourceWait ? '委托撤销等待专户余额、最终确认或费率恢复，稍后自动复查。'
                : '部分地址暂时无法核对撤销条件，已保留并等待复查。');
            return false;
        }
        const { plan, cleared, conflicts = [] } = inspection;
        signal.throwIfAborted();
        const planned = plan?.items ?? [];
        const ids = [...cleared, ...conflicts, ...planned.map(item => item.id)];
        valid(ids.length === items.length && new Set(ids).size === ids.length && items.every(i => ids.includes(i.id)) &&
            planned.every(item => items.some(i => same(i, item))));
        if (cleared.length) journal.cleared(walletId, cleared);
        if (conflicts.length) {
            journal.flagConflicts(walletId, conflicts);
            this.warn('订单地址委托或授权序号已改变，需人工核对。其他符合条件的地址继续处理。');
        }
        if (!plan) return false;
        journal.check(walletId, plan);
        const expires = Date.now() + 180000;
        const request: RevokeSignRequest = { kind: 'revokeSign', walletId, scope: planned[0]!.intent.scope,
            plan: structuredClone(plan), key: Buffer.from(session.key), sealed: Buffer.from(session.sealed), expires };
        try {
            const signed = await this.services.sign(request, signal);
            signal.throwIfAborted();
            const batch = { plan, signed };
            verifyRevokeBatch(batch);
            const sealed = await this.secrets.seal(JSON.stringify(batch));
            valid(same(batch, JSON.parse(await this.secrets.unseal(sealed))));
            signal.throwIfAborted();
            valid(this.session === session && Date.now() < expires);
            journal.save(walletId, batch, sealed);
            await this.publish(node, walletId, batch, signal);
            return true;
        } finally {
            request.key.fill(0);
            request.sealed.fill(0);
        }
    }

    async tick(wallet: PublicWallet): Promise<void> {
        const session = this.session;
        if (!session || session.walletId !== wallet.summary.id || this.running || !this.active) return;
        const tasks = this.store.evm.revocations.tasks(session.walletId);
        const scan = JSON.stringify(tasks);
        if (scan === this.previousScan && Date.now() < this.retryAt) return;
        this.previousScan = scan;
        const signal = this.controller.signal;
        this.running = true;
        this.retryAt = Date.now() + 30000;
        try {
            valid(await this.secrets.available());
            signal.throwIfAborted();
            const busy = await this.reconcile(wallet, signal);
            const waiting = tasks.filter(task => !task.batch);
            // Avoid opening all the encrypted archives every tick for an undersized, already final group.
            const first = waiting[0]?.readyAt;
            if (!tasks.some(task => task.batch) && first && waiting.length < revokeBatchSize && Date.now() < first + revokeDelay) {
                this.retryAt = first + revokeDelay;
                return;
            }
            const groups = await this.collect(wallet, signal);
            if (busy) return;
            for (const { entries, readyAt } of groups) {
                const due = readyAt + revokeDelay;
                if (entries.length < revokeBatchSize && Date.now() < due) {
                    this.retryAt = Math.min(this.retryAt, due);
                    continue;
                }
                for (let offset = 0; offset < entries.length; offset += revokeBatchSize) {
                    if (await this.submit(entries.slice(offset, offset + revokeBatchSize), session, signal)) return;
                }
            }
            if (!this.active) this.warning = '';
        } catch (error) {
            if (!signal.aborted) this.warn(error instanceof ResourceWait
                ? '委托撤销等待专户余额或费率恢复，稍后自动复查。' : '委托撤销尚未核实，保留原交易并自动复查。请查看 Sepolia 归集记录。');
        } finally {
            this.running = false;
        }
    }
}
