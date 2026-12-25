import { randomBytes } from 'node:crypto';
import { isDeepStrictEqual as same } from 'node:util';
import type { Result, TronAction, TronPreview, TronRecord, TronView } from '../contracts.js';
import type { AutomaticRun } from './auto-engine.js';
import { assertScopeAllowed, mainnetDepth } from './mainnet.js';
import { walletCredentials, type NodeCredentials } from './node-credentials.js';
import { AutomaticBlocked } from './sweep-errors.js';
import { assignmentOf, fields, ref, scopeExpiry, sweepEligible, valid } from './sync-protocol.js';
import type { SyncStore } from './sync-store.js';
import type { SecretStorage, WalletSync } from './sync.js';
import { tronAddressBytes } from './tron-codec.js';
import type { TronArchive } from './tron-journal.js';
import { TronRpcNode } from './tron-node.js';
import { assertTronAuthority, buildTronIntent, tronBudget, validateBudget } from './tron-policy.js';
import { checkTronIntent, checkTronRecord, verifyTron } from './tron-sign.js';
import type { TronBudget, TronContext, TronIntent, TronNode, TronProgress, TronSigned, TronSignRequest, TronStatus } from './tron.js';
import { feeAccounts, InputError, restoreBackup, type PublicWallet } from './wallet.js';

type Verified = TronArchive & { status: TronStatus; autoPolicy?: string };
interface Plan extends Omit<TronArchive, 'signed'> {
    nodeUrl: string;
    expires: number;
    replay: Verified | null;
    replaces: string | null;
}

function view({ id, intent }: Pick<Plan, 'id' | 'intent'>): TronView {
    const { scope, target, feeAddress, contract, item, tx, snapshot, energyBudget, cost, spent, funded, delegated } = intent;
    const { step, from, to, units, feeLimit, timestamp, expiration } = tx;
    const { source, payer, energyPrice, bandwidthPrice, energyRequired, tokenUnits } = snapshot;
    return structuredClone({ id, scope, ...assignmentOf(item), step, target, feeAddress, contract, source: item.address, from, to, units,
        sourceSun: source.sun, payerSun: payer.sun, tokenUnits, energy: source.energy, bandwidth: source.bandwidth,
        freeBandwidth: source.freeBandwidth, energyRequired, energyBudget, energyPrice, bandwidthPrice,
        bandwidthRequired: intent.bandwidth, feeLimit, cost, spent, funded, delegated, timestamp, expiration,
        delegatedBandwidth: intent.delegatedBandwidth ?? '0', heightRef: tx.block.height, ...tronBudget(intent) });
}

function preview(plan: Plan): TronPreview {
    const { nodeUrl, expires, replaces, replay } = plan;
    return { ...view(plan), nodeUrl, expires, replaces, replay: replay?.signed.txid ?? null };
}

function alive(plan: Plan, signal: AbortSignal): void {
    signal.throwIfAborted();
    if (Date.now() >= plan.expires || Date.now() < plan.intent.tx.timestamp) throw new InputError('TRON 预览已过期，请重新核对。');
}

function progress(initialSun: string): TronProgress {
    return { initialSun, spent: '0', funded: '0', delegated: '0', tokenFee: '0', didActivate: false,
        didFund: false, didDelegate: false, didReclaim: false, didRefund: false };
}

function matches(a: TronContext, b: TronContext): boolean {
    return a.scope.id === b.scope.id && same(a.scope.binding, b.scope.binding) &&
        same({ ...a.item, version: b.item.version }, b.item) && same(a.proofs, b.proofs) && a.minimum === b.minimum &&
        same(a.previousSweep, b.previousSweep) && a.target === b.target && a.feeAddress === b.feeAddress && a.contract === b.contract && a.genesis === b.genesis;
}

// Only settled receipts affect the running budget. An expired attempt consumes neither funds nor a step.
function advance(p: TronProgress, { intent, status }: Verified): void {
    if (status.state === 'expired') return;
    valid(status.fee !== undefined && (status.state === 'confirmed' || status.state === 'failed'));
    p.spent = String(BigInt(p.spent) + BigInt(status.fee));
    const { step, units } = intent.tx;
    if (step === 'token' || step === 'refund') p.tokenFee = String(BigInt(p.tokenFee) + BigInt(status.fee));
    if (status.state === 'failed') return;
    switch (step) {
        case 'create': p.didActivate = true; break;
        case 'activate':
        case 'fund':
            p.funded = String(BigInt(p.funded) + BigInt(units));
            if (step === 'activate') p.didActivate = true;
            else p.didFund = true;
            break;
        case 'delegate': p.didDelegate = true; p.delegated = units; break;
        case 'reclaim': p.didReclaim = true; p.delegated = '0'; break;
        case 'delegateBandwidth': p.didDelegateBandwidth = true; p.delegatedBandwidth = units; break;
        case 'reclaimBandwidth': p.didReclaimBandwidth = true; p.delegatedBandwidth = '0'; break;
        case 'refund': p.didRefund = true; break;
    }
}

export function tronOptions(entry: Verified, latest: boolean) {
    const { intent, status } = entry;
    const { step, expiration } = intent.tx;
    const retry = latest && status.state === 'unknown' && Date.now() < expiration - 5000;
    const final = latest && ['confirmed', 'failed', 'expired'].includes(status.state);
    const next = final && (status.state === 'expired' ||
        (status.state === 'confirmed' && ['activate', 'create', 'delegate', 'delegateBandwidth', 'fund'].includes(step)));
    let cleanup = false;
    if (final) {
        const p = { ...intent };
        advance(p, entry);
        cleanup = !p.didRefund && (p.delegated !== '0' || (p.delegatedBandwidth ?? '0') !== '0' ||
            (p.initialSun === '0' && BigInt(p.funded) > BigInt(p.tokenFee)));
    }
    return { next, cleanup, retry };
}

export class TronSweeps {
    private controller = new AbortController();
    private plan: Plan | undefined;

    constructor(private readonly store: SyncStore, private readonly secrets: SecretStorage, private readonly sync: WalletSync,
        private readonly approve: (plan: TronPreview) => Promise<boolean>,
        private readonly sign: (request: TronSignRequest, signal: AbortSignal) => Promise<TronSigned>,
        private readonly connect: (url: string, signal: AbortSignal, credentials: NodeCredentials) => TronNode =
            (url, signal, credentials) => new TronRpcNode(url, signal, credentials),
        private readonly automatic?: AutomaticRun) {}

    lock(): void {
        this.controller.abort();
        this.controller = new AbortController();
        this.plan = undefined;
    }

    async load(wallet: PublicWallet, id: string): Promise<Verified> {
        const journal = this.store.tron;
        const { sealed } = journal.read(wallet.summary.id, id);
        const entry: TronArchive = JSON.parse(await this.secrets.unseal(sealed));
        valid(entry.id === id);
        checkTronRecord(wallet, entry.intent);
        verifyTron(entry.intent, entry.signed);
        return { ...entry, status: journal.verify(wallet.summary.id, entry) };
    }

    private async current(wallet: PublicWallet, id: string, node: TronNode, signal: AbortSignal): Promise<Verified> {
        const entry = await this.load(wallet, id);
        const status = await node.status(entry.intent, entry.signed);
        signal.throwIfAborted();
        if (status.state === 'expired') valid(Date.now() > entry.intent.tx.expiration + 60000);
        entry.status = this.store.tron.record(wallet.summary.id, id, 'observed', status);
        return entry;
    }

    private async history(wallet: PublicWallet, signal: AbortSignal, warning = ''): Promise<Result> {
        const records: TronRecord[] = [];
        const seen = new Set<string>();
        const ids = this.automatic?.recordId ? [this.automatic.recordId] : this.store.tron.ids(wallet.summary.id);
        for (const id of ids) {
            signal.throwIfAborted();
            try {
                const entry = await this.load(wallet, id);
                const source = entry.intent.scope.binding.network + ':' + entry.intent.item.address;
                records.push({ ...view(entry), ...entry.status, txid: entry.signed.txid, ...tronOptions(entry, !seen.has(source)) });
                seen.add(source);
            } catch {
                warning = '部分记录无法核验，请保留原设备和交易档案。未解除任何占用。';
            }
        }
        signal.throwIfAborted();
        return { kind: 'tronRecords', records, warning };
    }

    private async authorize(wallet: PublicWallet, id: string, receipt: string, target: string, signal: AbortSignal,
        transferred: boolean, cleanup: boolean, floor = 1, original?: TronContext): Promise<TronContext> {
        const feeAddress = feeAccounts(wallet).tronFeeAddress;
        ref(receipt);
        const { scope, sealed } = this.store.load(wallet, id);
        assertScopeAllowed(scope, this.automatic ? 'auto' : 'sweep');
        if ((!sealed && scope.origin !== 'local') || scope.offline || wallet.summary.environment !== scope.binding.environment ||
            scope.binding.network !== (wallet.summary.environment === 'mainnet' ? 'tron-mainnet' : 'tron-shasta') ||
            this.store.conflictingOwner(wallet, scope)) {
            throw new InputError('请使用同一保管方的本地或配对来源操作 TRON 账户。');
        }
        const item = transferred && original ? this.store.settled(wallet, scope, original.item)
            : this.store.selected(wallet, scope, [receipt])[0];
        valid(item && sweepEligible(item) && item.evidence.length <= 20);
        try {
            tronAddressBytes(target);
            valid(!wallet.branches.some(b => b.addresses.includes(target)) && target !== feeAddress &&
                target !== scope.binding.contract_address && !this.store.isOrderAddress(target) && !this.store.isOrderAddress(feeAddress));
        } catch { throw new InputError('请使用独立、完整的 TRON 总钱包地址。'); }
        const previousSweep = transferred ? original?.previousSweep : this.store.boundary(wallet, scope, item.address);
        const proof = transferred && scope.origin === 'local' && original
            ? { proofs: original.proofs, minimum: original.minimum, contract: original.contract, genesis: original.genesis }
            : await this.sync.checkTron(wallet, scope, item, target, signal);
        return { scope, item: transferred ? original!.item : item, target, feeAddress, transferred, cleanup, ...proof,
            ...(previousSweep ? { previousSweep } : {}),
            minimum: Math.max(proof.minimum, mainnetDepth(scope.binding.network), floor, this.automatic?.confirmations ?? 1) };
    }

    // Reconstitute every balance delta from the original signed chain, never from renderer inputs.
    private async derive(wallet: PublicWallet, base: { id: string; ref: string; target: string } & TronBudget,
        job: string, parent: string | null, cleanup: boolean, node: TronNode, signal: AbortSignal,
        locked?: TronIntent, replay?: Verified | null): Promise<TronIntent> {
        const key = wallet.summary.id;
        const limits = tronBudget(base);
        validateBudget(limits);
        const ids = this.store.tron.ids(key, job);
        if (replay) {
            valid(ids.shift() === replay.id);
            const live = await this.current(wallet, replay.id, node, signal);
            valid(live.status.state === 'unknown' && same(live.signed, replay.signed) && same(locked, live.intent));
        }
        valid((ids[0] ?? null) === parent);
        let prior: Verified | undefined;
        let p: TronProgress | undefined;
        let transferred = false;
        let stopped = false;
        for (const id of ids.reverse()) {
            const entry = await this.current(wallet, id, node, signal);
            const { intent, status } = entry;
            if (this.automatic) valid(entry.autoPolicy === this.automatic.version && status.state === 'confirmed');
            valid(entry.job === job && entry.parent === (prior?.id ?? null) && same(limits, tronBudget(intent)));
            if (!prior) valid(id === job);
            else valid(matches(intent, prior.intent));
            if (!['confirmed', 'expired', 'failed'].includes(status.state)) throw new InputError('前序交易尚未固化或存在冲突，已暂停操作。');
            p ??= progress(intent.snapshot.source.sun);
            valid(Object.entries(p).every(([k, v]) => intent[k as keyof TronProgress] === v) &&
                intent.transferred === transferred && (!stopped || intent.cleanup) && !p.didRefund);
            advance(p, entry);
            if (intent.tx.step === 'token' && status.state === 'confirmed') transferred = true;
            stopped ||= transferred || intent.cleanup || status.state === 'failed';
            prior = entry;
        }
        if (prior) {
            const can = tronOptions(prior, true);
            valid(cleanup ? can.cleanup || (prior.intent.cleanup && can.next) : can.next);
        }
        const floor = locked?.minimum ?? prior?.intent.minimum;
        const context = await this.authorize(wallet, base.id, base.ref, base.target, signal, transferred, cleanup || stopped, floor, prior?.intent);
        if (prior && !matches(context, prior.intent)) throw new InputError('保管方、收款证据或确认要求已变化，请人工复核。');
        const snapshot = await node.inspect(context, locked?.snapshot, limits);
        const fresh = buildTronIntent(context, snapshot, limits, p ?? progress(snapshot.source.sun), locked?.tx.timestamp ?? Date.now());
        if (prior?.status.state === 'expired' && !fresh.cleanup && prior.intent.tx.step !== fresh.tx.step) {
            throw new InputError('过期后所需步骤发生变化，请停止并复核资金。');
        }
        if (locked) {
            const old = locked.snapshot;
            if (!matches(locked, context) || !same(fresh.tx, locked.tx) || fresh.cost !== locked.cost ||
                (locked.tx.step === 'create' && locked.waitForResources && old.energyRequired !== snapshot.energyRequired) ||
                fresh.energyBudget !== locked.energyBudget || old.payer.sun !== snapshot.payer.sun ||
                old.source.sun !== snapshot.source.sun || old.energyPrice !== snapshot.energyPrice ||
                old.bandwidthPrice !== snapshot.bandwidthPrice || !same({ ...fresh, scope: locked.scope, item: locked.item, snapshot: old }, locked)) {
                throw new InputError('账户余额、资源需求或本次交易已变化，请重新核对。');
            }
            // The server may revoke the assignment or the separate authorization while the node is responding.
            valid(same(context, await this.authorize(wallet, base.id, base.ref, base.target, signal, transferred, cleanup || stopped, floor, prior?.intent)));
        }
        checkTronIntent(wallet, fresh);
        assertTronAuthority(fresh, Boolean(this.automatic));
        if (!replay) this.store.tron.check(key, fresh, parent);
        return fresh;
    }

    private async refresh(wallet: PublicWallet, plan: Plan, node: TronNode, signal: AbortSignal): Promise<void> {
        alive(plan, signal);
        const { intent, job, parent, replay } = plan;
        await this.derive(wallet, { ...tronBudget(intent), id: intent.scope.id, ref: intent.item.ref, target: intent.target },
            job, parent, intent.cleanup, node, signal, intent, replay);
        alive(plan, signal);
    }

    private async prepare(wallet: PublicWallet, action: Extract<TronAction, { nodeUrl: string }>,
        signal: AbortSignal): Promise<Result> {
        const key = wallet.summary.id;
        const node = this.connect(action.nodeUrl, signal, walletCredentials(this.store, this.secrets, key));
        const id = randomBytes(32).toString('hex');
        let job = id;
        let parent: string | null = null;
        let intent: TronIntent;
        let replay: Verified | null = null;
        let replaces: string | null = null;
        if (action.kind === 'tronPlan') {
            fields(action, ['kind', 'id', 'ref', 'nodeUrl', 'target', 'maxCost', 'maxFunding', 'maxDelegate',
                ...['maxBandwidth', 'allowCreate', 'waitForResources'].filter(k => k in action)]);
            const { scope } = this.store.load(wallet, action.id);
            const [item] = this.store.selected(wallet, scope, [action.ref]);
            valid(item);
            this.store.assertAvailable(wallet, scope, item);
            intent = await this.derive(wallet, action, job, null, false, node, signal);
        } else {
            fields(action, ['kind', 'id', 'nodeUrl']);
            if (action.kind === 'tronCheck') {
                await this.current(wallet, action.id, node, signal);
                return this.history(wallet, signal);
            }
            const entry = await this.load(wallet, action.id);
            job = entry.job;
            valid(this.store.tron.ids(key, job)[0] === entry.id);
            const can = tronOptions(entry, true);
            if (action.kind === 'tronRetry') {
                valid(can.retry);
                replay = entry;
                intent = entry.intent;
                parent = entry.parent;
            } else {
                const cleanup = action.kind === 'tronCleanup';
                valid(cleanup ? can.cleanup : can.next);
                const { scope, item, target } = entry.intent;
                if (entry.status.state === 'expired') replaces = entry.signed.txid;
                parent = entry.id;
                intent = await this.derive(wallet, { ...tronBudget(entry.intent), id: scope.id, ref: item.ref, target },
                    job, parent, cleanup || entry.intent.cleanup, node, signal);
            }
        }
        assertTronAuthority(intent, Boolean(this.automatic));
        const expires = Math.min(Date.now() + 120000, intent.tx.expiration - 5000,
            scopeExpiry(this.store.load(wallet, intent.scope.id).scope) ?? intent.tx.expiration);
        valid(Number.isSafeInteger(expires));
        const plan = { id, job, parent, intent, nodeUrl: action.nodeUrl, replay, replaces, expires };
        if (replay) await this.refresh(wallet, plan, node, signal);
        alive(plan, signal);
        this.plan = plan;
        return { kind: 'tronPreview', plan: preview(plan) };
    }
    private async confirm(wallet: PublicWallet, backup: Buffer, action: Extract<TronAction, { kind: 'tronConfirm' }>,
        plan: Plan, signal: AbortSignal): Promise<Result> {
        fields(action, ['kind', 'id', 'target', 'password', 'passphrase']);
        if (action.id !== plan.id || action.target !== plan.intent.target) throw new InputError('总钱包地址或预览不符。');
        assertTronAuthority(plan.intent, Boolean(this.automatic));
        alive(plan, signal);
        if (!await this.approve(preview(plan))) return { kind: 'cancelled' };
        const node = this.connect(plan.nodeUrl, signal, walletCredentials(this.store, this.secrets, wallet.summary.id));
        const { intent, replay, expires, job, parent, id } = plan;
        const key = wallet.summary.id;
        await this.refresh(wallet, plan, node, signal);
        if (replay) {
            const restored = await restoreBackup(backup, action.password, action.passphrase);
            valid(restored.summary.id === key);
            await this.refresh(wallet, plan, node, signal);
        } else {
            assertTronAuthority(intent, Boolean(this.automatic));
            const signed = await this.sign({ kind: 'tron', intent: structuredClone(intent), expires, backup: Buffer.from(backup),
                password: action.password, passphrase: action.passphrase }, signal);
            alive(plan, signal);
            verifyTron(intent, signed);
            const archive: TronArchive = { id, job, parent, intent, signed,
                ...(this.automatic ? { autoPolicy: this.automatic.version } : {}) };
            const sealed = await this.secrets.seal(JSON.stringify(archive));
            valid(same(JSON.parse(await this.secrets.unseal(sealed)), archive));
            await this.refresh(wallet, plan, node, signal);
            this.automatic?.guard();
            this.store.tron.save(key, archive, sealed, expires);
        }
        const entry = await this.load(wallet, replay?.id ?? id);
        valid(entry.status.state === 'unknown' && same(entry.intent, intent) && (!replay || same(entry.signed, replay.signed)));
        alive(plan, signal);
        let approved = false;
        try {
            await node.broadcast(entry.signed, expires, async () => {
                alive(plan, signal);
                const latest = await this.authorize(wallet, intent.scope.id, intent.item.ref, intent.target, signal,
                    intent.transferred, intent.cleanup, intent.minimum, intent);
                valid(matches(latest, intent));
                alive(plan, signal);
                assertTronAuthority(intent, Boolean(this.automatic));
                this.automatic?.guard();
                approved = true;
            }, intent, Boolean(this.automatic));
            valid(approved);
        } catch {
            signal.throwIfAborted();
            this.store.tron.record(key, entry.id, approved ? 'timeout' : 'blocked', { state: 'unknown' });
            if (!approved && this.automatic && intent.scope.binding.environment === 'mainnet') throw new AutomaticBlocked();
            return this.history(wallet, signal, approved ? '广播结果未知，请先按原交易 ID 查链。请勿从其他设备重复补款。'
                : '广播前最终核对未通过，本次未发送。原签名已保留，请先核实授权、收款记录及节点。');
        }
        this.store.tron.record(key, entry.id, replay ? 'retry' : 'broadcast', { state: 'pending' });
        return this.history(wallet, signal);
    }

    async execute(wallet: PublicWallet, backup: Buffer, action: TronAction): Promise<Result> {
        const signal = this.controller.signal;
        const plan = this.plan;
        this.plan = undefined;
        try {
            const address = feeAccounts(wallet).tronFeeAddress;
            if (action.kind === 'tronFeeAddress') return { kind: 'tronFeeAddress', address };
            if (action.kind === 'tronCancel') return { kind: 'cancelled' };
            if (!await this.secrets.available()) throw new InputError('系统安全存储不可用，已暂停归集。');
            signal.throwIfAborted();
            switch (action.kind) {
                case 'tronHistory': return await this.history(wallet, signal);
                case 'tronCheck':
                case 'tronNext':
                case 'tronRetry':
                case 'tronCleanup':
                case 'tronPlan': return await this.prepare(wallet, action, signal);
                case 'tronConfirm':
                    if (!plan) throw new InputError('预览已失效，请重新核对。');
                    return await this.confirm(wallet, backup, action, plan, signal);
                default: throw new InputError('不支持该操作。');
            }
        } catch (error) {
            if (error instanceof InputError) throw error;
            throw new InputError('未能完成 TRON 操作，请检查来源、节点及原归集记录。');
        }
    }
}
