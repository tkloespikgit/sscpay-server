import { randomBytes } from 'node:crypto';
import { isDeepStrictEqual as same } from 'node:util';
import { getAddress } from 'ethers';
import type { EvmAction, EvmPreview, EvmRecord, EvmView, Result, Scope } from '../contracts.js';
import type { AutomaticRun } from './auto-engine.js';
import type { EvmArchive } from './evm-journal.js';
import { assertEvmAllowed } from './evm-network.js';
import { EthereumNode } from './evm-node.js';
import { checkEvmIntent, verifyEvm, verifyEvmArchive } from './evm-sign.js';
import { nativeGas, type EvmContext, type EvmIntent, type EvmNode, type EvmSigned, type EvmSignRequest, type EvmSnapshot, type EvmStatus } from './evm.js';
import { mainnetDepth } from './mainnet.js';
import { AutomaticBlocked, UneconomicRefund } from './sweep-errors.js';
import { assignmentOf, fields, ref, scopeExpiry, sweepEligible, valid, type Item } from './sync-protocol.js';
import type { SyncStore } from './sync-store.js';
import type { SecretStorage, WalletSync } from './sync.js';
import { feeAccounts, InputError, restoreBackup, type PublicWallet } from './wallet.js';

type Step = Pick<EvmArchive, 'id' | 'job' | 'intent' | 'created'>;
interface Plan extends Step {
    previous: string | null;
    replay: { id: string; txid: string } | null;
    expires: number;
    nodeUrl: string;
}
type Verified = EvmArchive & { status: EvmStatus; autoPolicy?: string };

// A renewed pairing may change only the expiry. It cannot change any transaction or owner field.
function renewed(intent: EvmIntent, scope: Scope): EvmIntent {
    valid(same({ ...intent.scope, timestamp: scope.timestamp }, scope));
    return { ...intent, scope };
}

function view({ id, intent, created }: Step): EvmView {
    const { scope, step, target, contract, feeAddress, from, nonce, units, gasLimit, maxFeePerGas,
        maxPriorityFeePerGas, maxCost, maxFunding, funded, spent, snapshot, item } = intent;
    const { sourceWei, tokenUnits, feeWei } = snapshot;
    return structuredClone({ id, scope, ...assignmentOf(item), created, step, source: item.address, target, contract, feeAddress, from, nonce,
        units, sourceWei, tokenUnits, feeWei, gasLimit, maxFeePerGas, maxPriorityFeePerGas, maxCost, maxFunding, funded, spent });
}

function preview(plan: Plan): EvmPreview {
    const { previous, replay, expires, nodeUrl } = plan;
    return { ...view(plan), previous, replay: replay?.txid ?? null, expires: new Date(expires).toISOString(), nodeUrl };
}

function alive(plan: Plan, signal: AbortSignal): void {
    signal.throwIfAborted();
    const now = Date.now();
    if (now >= plan.expires || now < Date.parse(plan.created)) {
        throw new InputError('计划或配对凭证已过期，请重新核对。');
    }
}

function originMatches(a: EvmContext, b: EvmContext): boolean {
    return a.scope.id === b.scope.id && same(a.scope.binding, b.scope.binding) &&
        same({ ...a.item, version: b.item.version }, b.item) && same(a.proofs, b.proofs) &&
        same(a.previousSweep, b.previousSweep) && a.minimum === b.minimum && a.target === b.target && a.feeAddress === b.feeAddress && a.contract === b.contract;
}

export function canRefund(entry: Verified): boolean {
    const { intent, status } = entry;
    return intent.step === 'token' && status.state === 'confirmed' && !!status.fee &&
        BigInt(intent.funded) > 0n && intent.funded === intent.snapshot.sourceWei &&
        BigInt(intent.funded) > BigInt(status.fee);
}

function planIntent(context: EvmContext, snapshot: EvmSnapshot, maxCost: string, maxFunding: string, prior?: Verified): EvmIntent {
    const { maxFeePerGas, maxPriorityFeePerGas } = snapshot;
    const amount = BigInt(snapshot.sourceWei);
    const cost = BigInt(snapshot.gasLimit) * BigInt(maxFeePerGas);
    const eth = context.scope.binding.asset === 'ETH';
    let step: EvmIntent['step'] = eth ? 'eth' : amount < cost ? 'fund' : 'token';
    let funded = '0';
    let spent = 0n;
    if (prior) {
        const { intent, status } = prior;
        valid(status.state === 'confirmed' && status.fee && originMatches(intent, context) &&
            maxCost === intent.maxCost && maxFunding === intent.maxFunding);
        spent = BigInt(intent.spent) + BigInt(status.fee);
        if (intent.step === 'fund') {
            funded = intent.units;
            if (amount !== BigInt(intent.snapshot.sourceWei) + BigInt(funded) || snapshot.sourceNonce !== intent.snapshot.sourceNonce) {
                throw new InputError('补费后的余额或交易序号不符，请复核。');
            }
            if (step !== 'token') throw new InputError('补费后 Gas 仍不足。请等待费率回落，不会再次补费。');
        } else {
            step = 'refund';
            funded = intent.funded;
            if (!canRefund(prior) || amount + BigInt(status.fee) !== BigInt(funded) ||
                snapshot.sourceNonce !== intent.nonce + 1) throw new InputError('余费来源或交易序号无法核实。');
            if (amount <= 2n * cost) throw new UneconomicRefund('余费不足以经济回收。');
        }
    }
    const funding = step === 'fund';
    const deposits = context.item.evidence.reduce((sum, e) => sum + BigInt(e.units), 0n);
    const units = funding ? String(cost - amount) : step === 'token' ? snapshot.tokenUnits : String((eth ? deposits : amount) - cost);
    if (funding && BigInt(units) > BigInt(maxFunding)) throw new InputError('补费缺口超过授权额度，请核对单次补费上限。');
    return { ...context, step, snapshot, gasLimit: funding ? snapshot.fundingGasLimit ?? nativeGas : snapshot.gasLimit, maxFeePerGas, maxPriorityFeePerGas,
        from: funding ? context.feeAddress : context.item.address, nonce: funding ? snapshot.feeNonce : snapshot.sourceNonce,
        units, maxCost, maxFunding, funded, spent: String(spent) };
}

export class EvmSweeps {
    private plan: Plan | undefined;
    private controller = new AbortController();

    constructor(private readonly store: SyncStore, private readonly secrets: SecretStorage, private readonly sync: WalletSync,
        private readonly approve: (plan: EvmPreview) => Promise<boolean>,
        private readonly sign: (request: EvmSignRequest, signal: AbortSignal) => Promise<EvmSigned>,
        private readonly connect: (url: string, signal: AbortSignal) => EvmNode = (url, signal) => new EthereumNode(url, signal),
        private readonly automatic?: AutomaticRun) {}

    lock(): void {
        this.plan = undefined;
        this.controller.abort();
        this.controller = new AbortController();
    }

    async load(wallet: PublicWallet, id: string): Promise<Verified> {
        const { sealed } = this.store.evm.read(wallet.summary.id, id);
        const entry: EvmArchive = JSON.parse(await this.secrets.unseal(sealed));
        valid(entry.id === id);
        verifyEvmArchive(wallet, entry.intent, entry.signed);
        return { ...entry, status: this.store.evm.verify(wallet.summary.id, entry) };
    }

    private async history(wallet: PublicWallet, signal: AbortSignal, warning = ''): Promise<Result> {
        const records: EvmRecord[] = [];
        const seen = new Set<string>();
        const ids = this.automatic?.recordId ? [this.automatic.recordId] : this.store.evm.ids(wallet.summary.id);
        for (const id of ids) {
            signal.throwIfAborted();
            try {
                const entry = await this.load(wallet, id);
                const { signed, status, intent } = entry;
                const source = entry.intent.scope.binding.network + ':' + entry.intent.item.address;
                const next = seen.has(source) || status.state !== 'confirmed' ? null :
                    intent.step === 'fund' ? 'token' : canRefund(entry) ? 'refund' : null;
                records.push({ ...view(entry), ...status, txid: signed.txid, next });
                seen.add(source);
            } catch {
                warning = '部分记录无法核验，请保留原设备和交易档案。未解除任何占用。';
            }
        }
        signal.throwIfAborted();
        return { kind: 'evmRecords', records, warning };
    }

    private async current(wallet: PublicWallet, id: string, node: EvmNode, signal: AbortSignal, recheckConflict = false): Promise<Verified> {
        const entry = await this.load(wallet, id);
        const reconcileNativeLog = recheckConflict && entry.intent.step === 'eth' &&
            entry.status.state === 'conflict' && entry.status.blockHash === undefined;
        const status = await node.status(entry.intent, entry.signed, reconcileNativeLog);
        signal.throwIfAborted();
        entry.status = this.store.evm.record(wallet.summary.id, id, 'observed', status);
        return entry;
    }

    // Recheck all earlier receipts on the same chain before releasing a dependent step.
    private async predecessor(wallet: PublicWallet, id: string, node: EvmNode, signal: AbortSignal): Promise<Verified> {
        const prior = await this.current(wallet, id, node, signal);
        if (this.automatic) valid(prior.autoPolicy === this.automatic.version);
        const ids = this.store.evm.ids(wallet.summary.id, prior.job);
        if (prior.status.state !== 'confirmed' || !prior.status.fee) throw new InputError('上一步尚未最终确认或出现冲突，请查链。');
        if (prior.intent.step === 'token') {
            const fund = await this.current(wallet, prior.job, node, signal);
            if (this.automatic) valid(fund.autoPolicy === this.automatic.version);
            valid(canRefund(prior) && fund.intent.step === 'fund' && fund.status.state === 'confirmed' &&
                fund.intent.snapshot.sourceWei === '0' && fund.intent.units === prior.intent.funded &&
                fund.status.fee === prior.intent.spent && originMatches(fund.intent, prior.intent) &&
                fund.intent.snapshot.sourceNonce === prior.intent.nonce && ids.includes(fund.id));
        } else valid(prior.intent.step === 'fund' && prior.job === prior.id);
        return prior;
    }

    private async context(wallet: PublicWallet, scope: Scope, item: Item, target: string, refund: boolean,
        signal: AbortSignal, floor = 1, original?: EvmContext): Promise<EvmContext> {
        const { feeAddress } = feeAccounts(wallet);
        assertEvmAllowed(scope, undefined, !!this.automatic);
        const { environment, network } = scope.binding;
        if (wallet.summary.environment !== environment ||
            network !== (environment === 'mainnet' ? 'ethereum-mainnet' : 'ethereum-sepolia') ||
            this.store.conflictingOwner(wallet, scope)) {
            throw new InputError('请使用同一保管方的本地或配对来源操作 Ethereum 账户。');
        }
        if (typeof target !== 'string' || !/^0x[\da-fA-F]{40}$/.test(target) || target === feeAddress ||
            wallet.branches.some(b => b.addresses.includes(target)) || this.store.isOrderAddress(target)) {
            throw new InputError('请使用独立、完整的 Ethereum 总钱包地址。');
        }
        try {
            valid(getAddress(target) === target && BigInt(target) > 65535n);
        } catch { throw new InputError('总钱包地址必须使用正确的 EIP-55 校验大小写。'); }
        if (refund) {
            valid(original);
            const settled = this.store.settled(wallet, scope, original.item);
            valid(settled);
            item = settled;
        }
        valid(sweepEligible(item) && item.evidence.length <= 20);
        const previousSweep = refund ? original?.previousSweep : this.store.boundary(wallet, scope, item.address);
        const archived = refund && scope.origin === 'local' && original;
        const proof = archived ? { proofs: archived.proofs, minimum: archived.minimum, contract: archived.contract }
            : await this.sync.checkEvm(wallet, scope, item, target, signal);
        if (refund || scope.binding.asset === 'USDT') {
            valid(!this.store.isOrderAddress(feeAddress));
            if (!archived && !this.automatic && environment === 'testnet') valid(same(proof, await this.sync.checkEvm(wallet, scope, item, feeAddress, signal)));
        }
        return { scope, item: refund ? original!.item : item, target, feeAddress, refund, ...proof,
            ...(previousSweep ? { previousSweep } : {}),
            minimum: Math.max(proof.minimum, floor, mainnetDepth(network), this.automatic?.confirmations ?? 1) };
    }

    private selection(wallet: PublicWallet, id: string, receipt: string) {
        ref(receipt);
        const { scope, sealed } = this.store.load(wallet, id);
        valid((scope.origin === 'local' || sealed) && !scope.offline);
        const [item] = this.store.selected(wallet, scope, [receipt]);
        valid(item);
        return { scope, item };
    }

    private async refresh(wallet: PublicWallet, plan: Plan, node: EvmNode, signal: AbortSignal): Promise<void> {
        alive(plan, signal);
        const { intent, previous, replay } = plan;
        assertEvmAllowed(intent.scope, intent.step, !!this.automatic);
        const { scope, item } = this.selection(wallet, intent.scope.id, intent.item.ref);
        if (replay) {
            const entry = await this.current(wallet, replay.id, node, signal);
            valid(entry.status.state === 'unknown' && replay.txid === entry.signed.txid && same(intent, renewed(entry.intent, intent.scope)));
        }
        const prior = previous ? await this.predecessor(wallet, previous, node, signal) : undefined;
        const snapshot = await node.inspect(intent, intent.snapshot);
        const fresh = await this.context(wallet, scope, item, intent.target, intent.refund, signal, intent.minimum, intent);
        if (!originMatches(fresh, intent)) throw new InputError('来款区块、确认要求或合约已经变化，请复核。');
        const old = intent.snapshot;
        const changedFunding = intent.step === 'fund' && (old.feeNonce !== snapshot.feeNonce || old.feeWei !== snapshot.feeWei ||
            (snapshot.fundingGasLimit ?? nativeGas) > (old.fundingGasLimit ?? nativeGas) ||
            BigInt(snapshot.gasLimit) * BigInt(snapshot.maxFeePerGas) - BigInt(snapshot.sourceWei) !== BigInt(intent.units));
        if (old.sourceWei !== snapshot.sourceWei || old.sourceNonce !== snapshot.sourceNonce || old.tokenUnits !== snapshot.tokenUnits ||
            snapshot.gasLimit > old.gasLimit || old.maxFeePerGas !== snapshot.maxFeePerGas ||
            old.maxPriorityFeePerGas !== snapshot.maxPriorityFeePerGas ||
            changedFunding) {
            throw new InputError('余额、交易序号或 Gas 预算已变化，请重新核对。');
        }
        const expected = planIntent(fresh, old, intent.maxCost, intent.maxFunding, prior);
        valid(same({ ...expected, scope: intent.scope, item: intent.item }, intent));
        if (!replay) this.store.evm.check(wallet.summary.id, intent, previous);
        assertEvmAllowed(intent.scope, intent.step, !!this.automatic);
        alive(plan, signal);
    }

    private async prepare(wallet: PublicWallet, action: Extract<EvmAction, {kind:'evmPlan' | 'evmNext' | 'evmRetry' | 'evmCheck'}>,
        signal: AbortSignal): Promise<Result> {
        const key = wallet.summary.id;
        const node = this.connect(action.nodeUrl, signal);
        let intent: EvmIntent;
        let previous: string | null = null;
        let replay: Plan['replay'] = null;
        let job: string | undefined;
        if (action.kind === 'evmPlan') {
            fields(action, ['kind','nodeUrl','id','ref','target','maxCost','maxFunding']);
            const { maxCost, maxFunding } = action;
            valid(typeof maxCost === 'string' && /^[1-9]\d{0,17}$/.test(maxCost) && BigInt(maxCost) <= 100000000000000000n &&
                typeof maxFunding === 'string' && /^(0|[1-9]\d{0,16})$/.test(maxFunding) && BigInt(maxFunding) <= 50000000000000000n);
            const { scope, item } = this.selection(wallet, action.id, action.ref);
            this.store.assertAvailable(wallet, scope, item);
            const context = await this.context(wallet, scope, item, action.target, false, signal);
            intent = planIntent(context, await node.inspect(context), maxCost, maxFunding);
        } else {
            fields(action, ['kind','id','nodeUrl']);
            const old = await this.load(wallet, action.id);
            job = old.job;
            const ids = this.store.evm.ids(key, job);
            if (action.kind === 'evmCheck') {
                await this.current(wallet, old.id, node, signal, !this.automatic);
                return this.history(wallet, signal);
            }
            valid(ids[0] === old.id);
            if (action.kind === 'evmRetry') {
                if ((await this.current(wallet, old.id, node, signal)).status.state !== 'unknown') return this.history(wallet, signal);
                const { scope } = this.selection(wallet, old.intent.scope.id, old.intent.item.ref);
                intent = renewed(old.intent, scope);
                replay = { id: old.id, txid: old.signed.txid };
                previous = ids[1] ?? null;
            } else {
                const prior = await this.predecessor(wallet, old.id, node, signal);
                const { scope, item } = this.selection(wallet, old.intent.scope.id, old.intent.item.ref);
                const { target, maxCost, maxFunding } = old.intent;
                const context = await this.context(wallet, scope, item, target, old.intent.step === 'token', signal, old.intent.minimum, old.intent);
                intent = planIntent(context, await node.inspect(context), maxCost, maxFunding, prior);
                previous = old.id;
            }
        }
        assertEvmAllowed(intent.scope, intent.step, !!this.automatic);
        checkEvmIntent(wallet, intent);
        if (!replay) this.store.evm.check(key, intent, previous);
        const id = randomBytes(32).toString('hex');
        const now = Date.now();
        const deadline = scopeExpiry(this.store.load(wallet, intent.scope.id).scope);
        const plan = { id, job: job ?? id, created: new Date(now).toISOString(), intent, previous, replay,
            expires: Math.min(now + 180000, deadline ?? now + 180000), nodeUrl: action.nodeUrl };
        if (replay) await this.refresh(wallet, plan, node, signal);
        alive(plan, signal);
        this.plan = plan;
        return { kind: 'evmPreview', plan: preview(plan) };
    }

    private async confirm(wallet: PublicWallet, backup: Buffer, action: Extract<EvmAction, {kind:'evmConfirm'}>,
        plan: Plan, signal: AbortSignal): Promise<Result> {
        fields(action, ['kind','id','target','password','passphrase']);
        if (action.id !== plan.id || action.target !== plan.intent.target) throw new InputError('总钱包地址或预览不符。');
        alive(plan, signal);
        assertEvmAllowed(plan.intent.scope, plan.intent.step, !!this.automatic);
        if (!await this.approve(preview(plan))) return { kind: 'cancelled' };
        const node = this.connect(plan.nodeUrl, signal);
        const { intent, replay, previous, expires } = plan;
        const key = wallet.summary.id;
        await this.refresh(wallet, plan, node, signal);
        if (replay) {
            const restored = await restoreBackup(backup, action.password, action.passphrase);
            valid(restored.summary.id === key);
            await this.refresh(wallet, plan, node, signal);
        } else {
            const signed = await this.sign({ kind: 'evm', intent: structuredClone(intent), expires, backup: Buffer.from(backup),
                password: action.password, passphrase: action.passphrase }, signal);
            alive(plan, signal);
            verifyEvm(intent, signed);
            const archive: EvmArchive = { id: plan.id, job: plan.job, created: plan.created, intent, signed,
                ...(this.automatic ? { autoPolicy: this.automatic.version } : {}) };
            const sealed = await this.secrets.seal(JSON.stringify(archive));
            valid(same(JSON.parse(await this.secrets.unseal(sealed)), archive));
            await this.refresh(wallet, plan, node, signal);
            this.automatic?.guard();
            this.store.evm.save(key, archive, sealed, previous, expires);
        }
        const entry = await this.load(wallet, replay?.id ?? plan.id);
        valid(entry.status.state === 'unknown' && same(renewed(entry.intent, intent.scope), intent) && (!replay || replay.txid === entry.signed.txid));
        assertEvmAllowed(intent.scope, intent.step, !!this.automatic);
        alive(plan, signal);
        const automatic = this.automatic;
        let approved = false;
        try {
            await node.broadcast(entry.signed, expires, async () => {
                automatic?.guard();
                const { scope, item } = this.selection(wallet, intent.scope.id, intent.item.ref);
                const current = await this.context(wallet, scope, item, intent.target, intent.refund, signal, intent.minimum, intent);
                valid(originMatches(current, intent));
                alive(plan, signal);
                automatic?.guard();
                assertEvmAllowed(intent.scope, intent.step, !!automatic);
                approved = true;
            }, intent);
            valid(approved);
            this.store.evm.record(key, entry.id, replay ? 'retry' : 'broadcast', { state: 'pending' });
        } catch {
            signal.throwIfAborted();
            this.store.evm.record(key, entry.id, approved ? 'timeout' : 'blocked', { state: 'unknown' });
            if (!approved && automatic && intent.scope.binding.environment === 'mainnet') throw new AutomaticBlocked();
            return this.history(wallet, signal, approved ? '广播结果未知，请先按原交易哈希查链，切勿重复签名。'
                : '广播前最终核对未通过，本次未发送。原签名已保留，请核实授权及收款记录。');
        }
        return this.history(wallet, signal);
    }

    async execute(wallet: PublicWallet, backup: Buffer, action: EvmAction): Promise<Result> {
        const plan = this.plan;
        this.plan = undefined;
        const signal = this.controller.signal;
        try {
            if (action.kind === 'evmFeeAddress') return { kind: 'evmFeeAddress', address: feeAccounts(wallet).feeAddress };
            if (action.kind === 'evmCancel') return { kind: 'cancelled' };
            if (!await this.secrets.available()) throw new InputError('系统安全存储不可用，已暂停归集。');
            signal.throwIfAborted();
            switch (action.kind) {
                case 'evmHistory': return await this.history(wallet, signal);
                case 'evmCheck':
                case 'evmNext':
                case 'evmRetry':
                case 'evmPlan': return await this.prepare(wallet, action, signal);
                case 'evmConfirm':
                    if (!plan) throw new InputError('预览已失效，请重新核对。');
                    return await this.confirm(wallet, backup, action, plan, signal);
                default: throw new InputError('不支持该操作。');
            }
        } catch (error) {
            if (error instanceof InputError) throw error;
            throw new InputError('未能完成 Ethereum 操作，请检查来源、节点和原归集记录。');
        }
    }
}
