import { assertScopeAllowed, mainnetDepth } from './mainnet.js';
import { AutomaticBlocked } from './sweep-errors.js';
import { randomBytes } from 'node:crypto';
import { isDeepStrictEqual } from 'node:util';
import type { Result, Scope, SweepAction, SweepPreview, SweepRecord, SweepView } from '../contracts.js';
import type { AutomaticRun } from './auto-engine.js';
import { checkIntent, verifyIntent, type Intent, type SignRequest } from './sign-request.js';
import { custodian } from './sweep-journal.js';
import { assertSingleAssignment, assignmentOf, fields, hash, ref, sweepEligible, valid, type Item } from './sync-protocol.js';
import type { SecretStorage, WalletSync } from './sync.js';
import type { SyncStore } from './sync-store.js';
import { walletCredentials, type NodeCredentials } from './node-credentials.js';
import { EsploraNode } from './utxo-node.js';
import { verifySigned } from './utxo-sign.js';
import type { FundingProof, Inspection, Quote, Signed, UtxoNode } from './utxo.js';
import { InputError, restoreBackup, type PublicWallet } from './wallet.js';

interface Plan extends Intent {
    proofs: FundingProof[];
    id: string;
    created: string;
    expires: number;
    nodeUrl: string;
    quote: Quote;
    previous: string | null;
}

interface Archived extends Intent {
    autoPolicy?: string;
    proofs: FundingProof[];
    id: string;
    created: string;
    signed: Signed;
}

type Approval = (plan: SweepPreview, replay: boolean) => Promise<boolean>;
type Signer = (request: SignRequest, signal: AbortSignal) => Promise<Signed>;
type Connect = (url: string, network: string, signal: AbortSignal, credentials: NodeCredentials) => UtxoNode;

function view(plan: Plan | Archived): SweepView {
    const { id, scope, created, spend } = plan;
    const { total, output, fee, vsize } = 'signed' in plan ? plan.signed : plan.quote;
    const { target, rate, maxRate, maxFee } = spend;
    const inputs = spend.inputs.map(({ txid, vout, units, address, index }) => ({ txid, vout, units, address, index }));
    return structuredClone({ id, scope, ...assignmentOf(plan.items[0]!), created, total, output, fee, vsize, target, rate, maxRate, maxFee, inputs });
}

function preview(plan: Plan): SweepPreview {
    return { ...view(plan), nodeUrl: plan.nodeUrl, expires: new Date(plan.expires).toISOString(), previous: plan.previous };
}

function eligible(items: Item[]): void {
    assertSingleAssignment(items);
    const count = items.reduce((sum, item) => sum + item.evidence.length, 0);
    if (count > 20 || items.some(i => !sweepEligible(i))) {
        throw new InputError('请选择链上已确认且证据完整的收款，每批最多 20 个输入。');
    }
}

function checkTime(plan: Plan, signal: AbortSignal): void {
    signal.throwIfAborted();
    if (Date.now() >= plan.expires || Date.now() < Date.parse(plan.created)) {
        throw new InputError('预览已过期或本机时间变化，请重新生成计划。');
    }
}

function compareFunding({ inputs, blocks }: Inspection, proofs: FundingProof[], minimum = 3): void {
    valid(inputs.length === proofs.length && blocks.length === proofs.length);
    for (const [i, proof] of proofs.entries()) {
        const block = blocks[i]!;
        if (proof.txid !== inputs[i]!.txid || proof.vout !== inputs[i]!.vout || block.height !== proof.height ||
            block.blockHash !== proof.blockHash || !Number.isSafeInteger(block.confirmations) ||
            block.confirmations < Math.max(3, proof.minimum, minimum)) {
            throw new InputError('核准来款与节点的区块不一致，或确认深度不足。请复核链上状态。');
        }
    }
}

export class ManualSweeps {
    private plan: Plan | undefined;
    private controller = new AbortController();

    constructor(
        private readonly store: SyncStore,
        private readonly secrets: SecretStorage,
        private readonly sync: WalletSync,
        private readonly approve: Approval,
        private readonly sign: Signer,
        private readonly connect: Connect = (url, network, signal, credentials) => new EsploraNode(url, network, signal, credentials),
        private readonly automatic?: AutomaticRun,
    ) {}

    lock(): void {
        this.plan = undefined;
        this.controller.abort();
        this.controller = new AbortController();
    }

    private boundary(wallet: PublicWallet, scope: Scope, target: string): void {
        const b = scope.binding;
        if (scope.offline || !['bitcoin-testnet', 'litecoin-testnet', 'bitcoin-mainnet', 'litecoin-mainnet'].includes(b.network)) {
            throw new InputError('请使用本机扫描或配对同步的 BTC、LTC 地址。');
        }
        assertScopeAllowed(scope, this.automatic ? 'auto' : 'sweep');
        if (this.store.conflictingOwner(wallet, scope)) {
            throw new InputError('同一钱包已关联不同站点或保管方，暂停签名。请核对原始归属并为各方使用独立钱包。');
        }
        valid(typeof target === 'string' && /^[A-Za-z0-9]{26,90}$/.test(target));
        if (this.store.isOrderAddress(target) || wallet.branches.some(branch => branch.addresses.includes(target))) {
            throw new InputError('目标是已知订单地址或本钱包的核对地址，请使用独立总钱包。');
        }
    }

    async archive(wallet: PublicWallet, id: string): Promise<Archived> {
        ref(id);
        const stored = this.store.journal.read(wallet.summary.id, id);
        const archive: Archived = JSON.parse(await this.secrets.unseal(stored.sealed));
        valid(archive.id === id && stored.txid === archive.signed.txid && stored.scope === archive.scope.id &&
            stored.owner === custodian(archive.scope) && stored.destination === hash(archive.spend.target));
        verifyIntent(wallet, archive);
        verifySigned(archive.spend, archive.signed);
        return archive;
    }

    private async history(wallet: PublicWallet, signal: AbortSignal, warning = ''): Promise<Result> {
        const records: SweepRecord[] = [];
        let unreadable = 0;
        const ids = this.automatic?.recordId ? [this.automatic.recordId] : this.store.journal.ids(wallet.summary.id);
        for (const id of ids) {
            signal.throwIfAborted();
            try {
                const archive = await this.archive(wallet, id);
                const { state, updated } = this.store.journal.read(wallet.summary.id, id);
                records.push({ ...view(archive), ...state, txid: archive.signed.txid, updated });
            } catch {
                unreadable++;
            }
        }
        signal.throwIfAborted();
        if (unreadable) warning += '有 ' + unreadable + ' 条归集记录无法解密或核验，输入仍被占用，请保留原设备并人工核查。';
        return { kind: 'sweepRecords', records, warning };
    }

    private async verifyPrevious(wallet: PublicWallet, scope: Scope, items: Item[], node: UtxoNode, signal: AbortSignal): Promise<void> {
        const checked = new Set<string>();
        for (const item of items) {
            const last = this.store.history(wallet, scope, item.address).last;
            if (!last || checked.has(last.id)) continue;
            const { spend, signed, proofs } = await this.archive(wallet, last.id);
            valid(signed.txid === last.txid && spend.inputs.some(input => input.address === item.address));
            const result = await node.status(spend, signed);
            signal.throwIfAborted();
            const journal = this.store.journal;
            journal.record(wallet.summary.id, last.id, 'observed', result);
            const status = journal.read(wallet.summary.id, last.id).state;
            const minimum = Math.max(3, mainnetDepth(scope.binding.network), ...proofs.map(p => p.minimum));
            if (status.state !== 'confirmed' || status.confirmations! < minimum) {
                throw new InputError('上轮归集确认状态发生变化，请先核对归集记录。');
            }
            checked.add(last.id);
        }
    }

    private async prepare(wallet: PublicWallet, action: Extract<SweepAction, {kind:'planSweep'}>, signal: AbortSignal): Promise<Result> {
        fields(action, ['kind','id','refs','target','maxRate','maxFee','nodeUrl']);
        const { scope } = this.store.load(wallet, action.id);
        const { nodeUrl, target, refs, maxFee, maxRate } = action;
        this.boundary(wallet, scope, target);
        valid(Array.isArray(refs) && refs.length > 0 && refs.length <= 5 && new Set(refs).size === refs.length);
        refs.forEach(ref);
        if (typeof maxFee !== 'string' || !/^[1-9]\d{0,8}$/.test(maxFee) || BigInt(maxFee) > 100000000n ||
            typeof maxRate !== 'string' || !/^[1-9]\d{0,5}$/.test(maxRate) || Number(maxRate) > 100000) {
            throw new InputError('请输入正整数费率及费用上限。费率至多 100000，矿工费至多 1 枚原生币。');
        }
        const branch = wallet.branches.find(b => b.fingerprint === scope.binding.source_fingerprint);
        valid(branch);
        const items = this.store.selected(wallet, scope, refs);
        eligible(items);
        for (const item of items) this.store.assertAvailable(wallet, scope, item);
        const node = this.connect(nodeUrl, branch.network, signal, walletCredentials(this.store, this.secrets, wallet.summary.id));
        await this.verifyPrevious(wallet, scope, items, node, signal);
        const proofs = await this.sync.checkSpend(wallet, scope, items, target, signal);
        const inspection = await node.inspect(items);
        compareFunding(inspection, proofs, Math.max(mainnetDepth(branch.network), this.automatic?.confirmations ?? 3));
        const { inputs, rate } = inspection;
        const spend = { branch, target, inputs, rate, maxRate: Number(maxRate), maxFee };
        const intent = { scope, spend, items };
        const quote = checkIntent(wallet, intent);
        this.store.journal.check(wallet.summary.id, scope, spend);
        const last = this.automatic ? undefined : this.store.journal.latest(wallet.summary.id, branch.network);
        const previous = last ? (await this.archive(wallet, last)).spend.target : null;
        signal.throwIfAborted();
        const now = Date.now();
        this.plan = { ...intent, proofs, quote, id: randomBytes(32).toString('hex'), previous, created: new Date(now).toISOString(),
            expires: now + 180000, nodeUrl };
        return { kind: 'sweepPreview', plan: preview(this.plan) };
    }

    private async refresh(wallet: PublicWallet, plan: Plan, node: UtxoNode, signal: AbortSignal, retry = false): Promise<void> {
        const { scope, spend, items } = plan;
        this.boundary(wallet, scope, spend.target);
        const selected = this.store.selected(wallet, scope, items.map(item => item.ref));
        valid(isDeepStrictEqual(selected, items));
        await this.verifyPrevious(wallet, scope, items, node, signal);
        const now = await node.inspect(items);
        compareFunding(now, plan.proofs, Math.max(mainnetDepth(spend.branch.network), this.automatic?.confirmations ?? 3));
        if ((!retry && now.rate !== spend.rate) || !isDeepStrictEqual(now.inputs, spend.inputs)) {
            throw new InputError('网络费率或输入已经变化，请重新核对。本机未广播新的交易。');
        }
        const proofs = await this.sync.checkSpend(wallet, scope, items, spend.target, signal);
        if (!isDeepStrictEqual(proofs, plan.proofs)) throw new InputError('原来款区块或确认要求已变化，已停止广播。');
        checkTime(plan, signal);
    }

    private async publish(wallet: PublicWallet, plan: Plan, node: UtxoNode, signal: AbortSignal, replay: boolean): Promise<Result> {
        const { id } = plan;
        const journal = this.store.journal;
        const key = wallet.summary.id;
        const saved = await this.archive(wallet, id);
        valid(journal.read(key, id).state.state === 'unknown');
        checkTime(plan, signal);
        let warning = '';
        const automatic = this.automatic;
        let approved = false;
        try {
            await node.broadcast(saved.signed, plan.expires, async () => {
                const { scope, spend, items } = plan;
                automatic?.guard();
                this.boundary(wallet, scope, spend.target);
                valid(isDeepStrictEqual(plan.proofs, await this.sync.checkSpend(wallet, scope, items, spend.target, signal)));
                checkTime(plan, signal);
                automatic?.guard();
                assertScopeAllowed(scope, automatic ? 'auto' : 'sweep');
                approved = true;
            }, plan);
            valid(approved);
            journal.record(key, id, replay ? 'retry' : 'broadcast', { state: 'pending' });
        } catch {
            signal.throwIfAborted();
            journal.record(key, id, approved ? 'timeout' : 'blocked', { state: 'unknown' });
            if (!approved && automatic && plan.scope.binding.environment === 'mainnet') throw new AutomaticBlocked();
            warning = approved ? '广播结果未知。原交易及输入已保留，请按原交易 ID 查链，切勿重新归集。'
                : '广播前最终核对未通过，本次未发送。原签名与输入已保留，请核实授权及收款记录。';
        }
        return this.history(wallet, signal, warning);
    }

    private async confirm(wallet: PublicWallet, backup: Buffer, plan: Plan,
        action: Extract<SweepAction, {kind:'confirmSweep'}>, signal: AbortSignal): Promise<Result> {
        fields(action, ['kind','id','target','password','passphrase']);
        if (action.id !== plan.id || action.target !== plan.spend.target) throw new InputError('计划或总钱包地址不一致，已取消。');
        checkTime(plan, signal);
        if (!await this.approve(preview(plan), false)) return { kind: 'cancelled' };
        checkTime(plan, signal);
        const node = this.connect(plan.nodeUrl, plan.scope.binding.network, signal, walletCredentials(this.store, this.secrets, wallet.summary.id));
        await this.refresh(wallet, plan, node, signal);
        const { id, scope, spend, items, quote, expires, created } = plan;
        assertScopeAllowed(scope, this.automatic ? 'auto' : 'sweep');
        this.store.journal.reserve(wallet.summary.id, scope, id, spend, expires);
        try {
            const signed = await this.sign({ scope, spend, items, password: action.password, passphrase: action.passphrase,
                backup: Buffer.from(backup), expires, quote }, signal);
            checkTime(plan, signal);
            verifySigned(spend, signed);
            const archive: Archived = { id, scope, items, spend, signed, created, proofs: plan.proofs,
                ...(this.automatic ? { autoPolicy: this.automatic.version } : {}) };
            const sealed = await this.secrets.seal(JSON.stringify(archive));
            valid(isDeepStrictEqual(JSON.parse(await this.secrets.unseal(sealed)), archive));
            await this.refresh(wallet, plan, node, signal);
            checkTime(plan, signal);
            this.automatic?.guard();
            this.store.journal.save(wallet.summary.id, scope, id, spend, signed.txid, sealed);
        } finally {
            this.store.journal.releaseUnsigned(id);
        }
        return this.publish(wallet, plan, node, signal, false);
    }

    private async track(wallet: PublicWallet, backup: Buffer, action: Extract<SweepAction, {kind:'checkSweep'|'retrySweep'}>,
        signal: AbortSignal): Promise<Result> {
        const retry = action.kind === 'retrySweep';
        fields(action, ['kind','id','nodeUrl', ...(retry ? ['target','password','passphrase'] : [])]);
        const archive = await this.archive(wallet, action.id);
        const { id, scope, spend, signed, items } = archive;
        const node = this.connect(action.nodeUrl, scope.binding.network, signal, walletCredentials(this.store, this.secrets, wallet.summary.id));
        const result = await node.status(spend, signed);
        signal.throwIfAborted();
        const journal = this.store.journal;
        journal.record(wallet.summary.id, id, 'observed', result);
        if (!retry || journal.read(wallet.summary.id, id).state.state !== 'unknown') return this.history(wallet, signal);
        if (action.target !== spend.target) throw new InputError('目标地址不一致，无法重播。');
        const current = this.store.load(wallet, scope.id).scope;
        valid(isDeepStrictEqual(current.binding, scope.binding));
        assertScopeAllowed(current);
        const now = Date.now();
        const plan: Plan = { id, scope: current, items, spend, proofs: archive.proofs, created: new Date(now).toISOString(),
            expires: now + 180000, nodeUrl: action.nodeUrl, previous: spend.target, quote: signed };
        if (!await this.approve(preview(plan), true)) return { kind: 'cancelled' };
        const restored = await restoreBackup(backup, action.password, action.passphrase);
        valid(restored.summary.id === wallet.summary.id);
        checkTime(plan, signal);
        await this.refresh(wallet, plan, node, signal, true);
        return this.publish(wallet, plan, node, signal, true);
    }

    async execute(wallet: PublicWallet, backup: Buffer, action: SweepAction): Promise<Result> {
        const plan = this.plan;
        this.plan = undefined;
        const signal = this.controller.signal;
        try {
            if (action.kind === 'cancelSweep') return { kind: 'cancelled' };
            if (action.kind === 'sweepHistory' && !this.store.journal.ids(wallet.summary.id).length) {
                return { kind: 'sweepRecords', records: [] };
            }
            if (!await this.secrets.available()) throw new InputError('系统安全存储不可用，已暂停归集。');
            signal.throwIfAborted();
            switch (action.kind) {
                case 'sweepHistory': return await this.history(wallet, signal);
                case 'planSweep': return await this.prepare(wallet, action, signal);
                case 'confirmSweep':
                    if (!plan) throw new InputError('计划已失效，请重新预览。');
                    return await this.confirm(wallet, backup, plan, action, signal);
                case 'retrySweep':
                case 'checkSweep': return await this.track(wallet, backup, action, signal);
            }
        } catch (error) {
            if (error instanceof InputError) throw error;
            throw new InputError('归集操作未完成，请检查本地记录和原交易状态。');
        }
    }
}
