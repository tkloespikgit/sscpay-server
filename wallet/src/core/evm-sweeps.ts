import { randomBytes } from 'node:crypto';
import { isDeepStrictEqual as same } from 'node:util';
import { getAddress } from 'ethers';
import type { EvmAction, EvmPreview, EvmRecord, EvmView, Result, Scope } from '../contracts.js';
import type { AutomaticRun } from './auto-engine.js';
import type { EvmArchive } from './evm-journal.js';
import { assertEvmAllowed } from './evm-network.js';
import { EthereumNode } from './evm-node.js';
import { revokeGas } from './evm-revoke.js';
import { verifyRevokeItem } from './evm-revoke-sign.js';
import { reservedForRevocations, type EvmRevocations } from './evm-revocations.js';
import { checkEvmIntent, verifyEvm, verifyEvmArchive } from './evm-sign.js';
import { nativeGas, sponsorLifetime, type EvmContext, type EvmFundingBudget, type EvmIntent, type EvmNode, type EvmSigned, type EvmSignRequest, type EvmSnapshot, type EvmStatus } from './evm.js';
import { mainnetDepth } from './mainnet.js';
import { walletCredentials, type NodeCredentials } from './node-credentials.js';
import { AutomaticBlocked, ResourceWait, UneconomicRefund } from './sweep-errors.js';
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
const topUpDelay = 60 * 60_000;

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
        units, sourceWei, tokenUnits, feeWei, gasLimit, maxFeePerGas, maxPriorityFeePerGas, maxCost, maxFunding, funded, spent,
        ...(intent.sponsor ? { sponsor: intent.sponsor, revokeReserve: String(BigInt(revokeGas(1)) * BigInt(maxFeePerGas)) } : {}),
        ...(intent.allowTopUp === undefined ? {} : { allowTopUp: intent.allowTopUp }) });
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
        same(a.previousSweep, b.previousSweep) && same(a.sponsor, b.sponsor) &&
        a.minimum === b.minimum && a.target === b.target && a.feeAddress === b.feeAddress && a.contract === b.contract;
}

export function canRefund(entry: Verified): boolean {
    const { intent, status } = entry;
    return intent.step === 'token' && status.state === 'confirmed' && !!status.fee &&
        BigInt(intent.funded) > 0n && intent.funded === intent.snapshot.sourceWei &&
        BigInt(intent.funded) > BigInt(status.fee);
}

function topUpReady(prior: EvmArchive, confirmedAt: number, now: number): boolean {
    return prior.id === prior.job && prior.intent.allowTopUp === true && prior.intent.funded === '0' &&
        now >= Math.max(Date.parse(prior.created), confirmedAt) + topUpDelay;
}

/** Reconstruct both the balance and the cumulative budgets from sealed transactions and their receipts. */
export function checkFundingLink(prior: EvmArchive, status: EvmStatus, next: EvmArchive, confirmedAt: number): void {
    const first = prior.intent;
    const { intent } = next;
    valid(first.step === 'fund' && prior.job === next.job && status.state === 'confirmed' && status.fee &&
        originMatches(first, intent) && first.allowTopUp === intent.allowTopUp &&
        first.maxFunding === intent.maxFunding && first.maxCost === intent.maxCost &&
        intent.snapshot.sourceNonce === first.snapshot.sourceNonce &&
        BigInt(intent.snapshot.sourceWei) === BigInt(first.snapshot.sourceWei) + BigInt(first.units) &&
        BigInt(intent.funded) === BigInt(first.funded) + BigInt(first.units) &&
        BigInt(intent.spent) === BigInt(first.spent) + BigInt(status.fee));
    if (intent.step === 'fund') {
        valid(topUpReady(prior, confirmedAt, Date.parse(next.created)) && intent.nonce > first.nonce &&
            intent.maxPriorityFeePerGas === first.maxPriorityFeePerGas);
    } else valid(intent.step === 'token');
}

function planIntent(context: EvmContext, snapshot: EvmSnapshot, limits: Pick<EvmIntent, 'maxCost' | 'maxFunding' | 'allowTopUp'>,
    prior?: Verified, budget?: EvmFundingBudget): EvmIntent {
    const { maxCost, maxFunding, allowTopUp } = limits;
    const { maxFeePerGas, maxPriorityFeePerGas } = snapshot;
    const amount = BigInt(snapshot.sourceWei);
    const cost = BigInt(snapshot.gasLimit + (context.sponsor ? revokeGas(1) : 0)) * BigInt(maxFeePerGas);
    const eth = context.scope.binding.asset === 'ETH';
    const sponsored = context.sponsor !== undefined;
    if (sponsored) {
        valid(!eth && !context.refund && !prior && maxFunding === '0' && allowTopUp === undefined);
        if (BigInt(snapshot.feeWei) < cost) throw new ResourceWait('手续费专户 ETH 不足，请补充专户余额。');
    }
    let step: EvmIntent['step'] = eth ? 'eth' : !sponsored && amount < cost ? 'fund' : 'token';
    let funded = '0';
    let spent = 0n;
    if (prior) {
        const { intent, status } = prior;
        valid(status.state === 'confirmed' && status.fee && originMatches(intent, context) &&
            maxCost === intent.maxCost && maxFunding === intent.maxFunding && allowTopUp === intent.allowTopUp);
        spent = BigInt(intent.spent) + BigInt(status.fee);
        if (intent.step === 'fund') {
            valid(budget);
            funded = String(BigInt(intent.funded) + BigInt(intent.units));
            if (amount !== budget.sourceWei || snapshot.sourceNonce !== budget.sourceNonce) {
                throw new InputError('补费后的余额或交易序号不符，请复核。');
            }
            if (step === 'fund') {
                if (!budget.allowTopUp) throw new ResourceWait('补费后 Gas 仍不足，请等待费率回落。');
                valid(snapshot.feeNonce > intent.nonce && maxPriorityFeePerGas === intent.maxPriorityFeePerGas);
                const extraFee = BigInt(snapshot.fundingGasLimit ?? nativeGas) * BigInt(maxFeePerGas);
                if (cost + extraFee > budget.remainingCost || cost - amount > budget.remainingFunding) {
                    throw new ResourceWait('补差将超出累计补款或总手续费上限，请等待费率回落。');
                }
            }
        } else {
            step = 'refund';
            funded = intent.funded;
            if (!canRefund(prior) || amount + BigInt(status.fee) !== BigInt(funded) ||
                snapshot.sourceNonce !== intent.nonce + 1) throw new InputError('余费来源或交易序号无法核实。');
            if (amount <= 2n * cost) throw new UneconomicRefund('余费不足以经济回收。');
        }
    }
    const funding = step === 'fund';
    const paysFromReserve = funding || sponsored;
    const deposits = context.item.evidence.reduce((sum, e) => sum + BigInt(e.units), 0n);
    const units = funding ? String(cost - amount) : step === 'token' ? snapshot.tokenUnits : String((eth ? deposits : amount) - cost);
    if (funding && BigInt(units) > BigInt(maxFunding)) {
        throw new ResourceWait('补费缺口超过累计补费上限，请等待费率回落或核对授权。');
    }
    const fundingCost = funding ? BigInt(snapshot.fundingGasLimit ?? nativeGas) * BigInt(maxFeePerGas) : 0n;
    if (!eth && spent + cost + fundingCost > BigInt(maxCost)) {
        throw new ResourceWait('当前 Gas 费用超出全程手续费预算，请等待费率回落。');
    }
    return { ...context, ...(allowTopUp === undefined ? {} : { allowTopUp }), step, snapshot,
        gasLimit: funding ? snapshot.fundingGasLimit ?? nativeGas : snapshot.gasLimit, maxFeePerGas, maxPriorityFeePerGas,
        from: paysFromReserve ? context.feeAddress : context.item.address, nonce: paysFromReserve ? snapshot.feeNonce : snapshot.sourceNonce,
        units, maxCost, maxFunding, funded, spent: String(spent) };
}

export class EvmSweeps {
    private plan: Plan | undefined;
    private controller = new AbortController();

    constructor(private readonly store: SyncStore, private readonly secrets: SecretStorage, private readonly sync: WalletSync,
        private readonly approve: (plan: EvmPreview) => Promise<boolean>,
        private readonly sign: (request: EvmSignRequest, signal: AbortSignal) => Promise<EvmSigned>,
        private readonly connect: (url: string, signal: AbortSignal, credentials: NodeCredentials) => EvmNode =
            (url, signal, credentials) => new EthereumNode(url, signal, credentials),
        private readonly automatic?: AutomaticRun, private readonly cleanup?: EvmRevocations) {}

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
                const revocation = intent.sponsor && this.store.evm.revocations.info(wallet.summary.id, id);
                records.push({ ...view(entry), ...status, txid: signed.txid, next, ...(revocation ? { revocation } : {}) });
                seen.add(source);
            } catch {
                warning = '部分记录无法核验，请保留原设备和交易档案。未解除任何占用。';
            }
        }
        signal.throwIfAborted();
        return { kind: 'evmRecords', records, warning: warning || this.cleanup?.warning || '' };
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
        valid(prior.intent.step === 'fund' || canRefund(prior));
        const index = ids.indexOf(id);
        valid(index >= 0 && ids.at(-1) === prior.job && ids.length - index <= 3);
        let next = prior;
        for (const parent of ids.slice(index + 1)) {
            const fund = await this.current(wallet, parent, node, signal);
            if (this.automatic) valid(fund.autoPolicy === this.automatic.version);
            checkFundingLink(fund, fund.status, next, this.store.evm.firstConfirmation(fund.id));
            next = fund;
        }
        valid(next.intent.step === 'fund' && next.intent.funded === '0' &&
            (prior.intent.step !== 'token' || next.intent.snapshot.sourceWei === '0'));
        return prior;
    }

    private fundingBudget(prior?: Verified): EvmFundingBudget | undefined {
        if (prior?.intent.step !== 'fund') return;
        const { intent, status } = prior;
        valid(status.state === 'confirmed' && status.fee);
        return {
            sourceWei: BigInt(intent.snapshot.sourceWei) + BigInt(intent.units), sourceNonce: intent.snapshot.sourceNonce,
            maxFeePerGas: BigInt(intent.maxFeePerGas), maxPriorityFeePerGas: BigInt(intent.maxPriorityFeePerGas),
            remainingCost: BigInt(intent.maxCost) - BigInt(intent.spent) - BigInt(status.fee),
            remainingFunding: BigInt(intent.maxFunding) - BigInt(intent.funded) - BigInt(intent.units),
            allowTopUp: topUpReady(prior, this.store.evm.firstConfirmation(prior.id), Date.now()),
        };
    }

    private async context(wallet: PublicWallet, scope: Scope, item: Item, target: string, refund: boolean,
        signal: AbortSignal, floor = 1, original?: EvmContext, sponsor = original?.sponsor): Promise<EvmContext> {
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
        if (sponsor) {
            const { delegate } = sponsor;
            if (refund || environment !== 'testnet' || network !== 'ethereum-sepolia' || scope.binding.asset !== 'USDT') {
                throw new InputError('直接代付仅限 Sepolia 测试网 USDT。');
            }
            try {
                valid(typeof delegate === 'string' && /^0x[\da-fA-F]{40}$/.test(delegate) && getAddress(delegate) === delegate &&
                    BigInt(delegate) > 65535n && delegate !== target && delegate !== feeAddress && delegate !== item.address &&
                    delegate !== getAddress(scope.binding.contract_address!) && !this.store.isOrderAddress(delegate) &&
                    !wallet.branches.some(branch => branch.addresses.includes(delegate)));
            } catch { throw new InputError('请使用独立的受限归集合约地址，并核对 EIP-55 校验大小写。'); }
        }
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
            ...(previousSweep ? { previousSweep } : {}), ...(sponsor ? { sponsor } : {}),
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

    private async checkReserve(wallet: PublicWallet, intent: EvmIntent): Promise<void> {
        if (intent.from !== intent.feeAddress || intent.scope.binding.network !== 'ethereum-sepolia') return;
        const reserved = await reservedForRevocations(this.store, this.secrets, wallet);
        const gas = BigInt(intent.gasLimit + (intent.sponsor ? revokeGas(1) : 0));
        const spend = gas * BigInt(intent.maxFeePerGas) + (intent.step === 'fund' ? BigInt(intent.units) : 0n);
        if (spend + reserved > BigInt(intent.snapshot.feeWei)) {
            throw new ResourceWait('专户余额不足以同时支付本次操作和待撤销委托，请补充专户余额。');
        }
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
        const budget = this.fundingBudget(prior);
        // Replays verify the archived quote. A cheaper block must not turn signed top-up bytes into a token plan.
        const snapshot = await node.inspect(intent, intent.snapshot, replay ? undefined : budget);
        const fresh = await this.context(wallet, scope, item, intent.target, intent.refund, signal, intent.minimum, intent);
        if (!originMatches(fresh, intent)) throw new InputError('来款区块、确认要求或合约已经变化，请复核。');
        const old = intent.snapshot;
        const changedPayer = (intent.step === 'fund' || intent.sponsor !== undefined) &&
            (old.feeNonce !== snapshot.feeNonce || old.feeWei !== snapshot.feeWei);
        const changedFunding = intent.step === 'fund' && (
            (snapshot.fundingGasLimit ?? nativeGas) > (old.fundingGasLimit ?? nativeGas) ||
            BigInt(snapshot.gasLimit) * BigInt(snapshot.maxFeePerGas) - BigInt(snapshot.sourceWei) !== BigInt(intent.units));
        if (old.sourceWei !== snapshot.sourceWei || old.sourceNonce !== snapshot.sourceNonce || old.tokenUnits !== snapshot.tokenUnits ||
            snapshot.gasLimit > old.gasLimit || old.maxFeePerGas !== snapshot.maxFeePerGas ||
            old.maxPriorityFeePerGas !== snapshot.maxPriorityFeePerGas ||
            changedPayer || changedFunding) {
            throw new InputError('余额、交易序号或 Gas 预算已变化，请重新核对。');
        }
        const expected = planIntent(fresh, old, intent, prior, budget);
        valid(same({ ...expected, scope: intent.scope, item: intent.item }, intent));
        if (!replay) {
            await this.checkReserve(wallet, intent);
            this.store.evm.check(wallet.summary.id, intent, previous);
        }
        assertEvmAllowed(intent.scope, intent.step, !!this.automatic);
        alive(plan, signal);
    }

    private async prepare(wallet: PublicWallet, action: Extract<EvmAction, {kind:'evmPlan' | 'evmNext' | 'evmRetry' | 'evmCheck'}>,
        signal: AbortSignal): Promise<Result> {
        const key = wallet.summary.id;
        const node = this.connect(action.nodeUrl, signal, walletCredentials(this.store, this.secrets, wallet.summary.id));
        let intent: EvmIntent;
        let previous: string | null = null;
        let replay: Plan['replay'] = null;
        let job: string | undefined;
        if (action.kind === 'evmPlan') {
            fields(action, ['kind','nodeUrl','id','ref','target','maxCost','maxFunding',
                ...(action.sponsorDelegate === undefined ? [] : ['sponsorDelegate']),
                ...(action.allowTopUp === undefined ? [] : ['allowTopUp'])]);
            const { maxCost, maxFunding, allowTopUp } = action;
            valid(typeof maxCost === 'string' && /^[1-9]\d{0,17}$/.test(maxCost) && BigInt(maxCost) <= 100000000000000000n &&
                typeof maxFunding === 'string' && /^(0|[1-9]\d{0,16})$/.test(maxFunding) && BigInt(maxFunding) <= 50000000000000000n);
            const { scope, item } = this.selection(wallet, action.id, action.ref);
            valid(allowTopUp === undefined || (typeof allowTopUp === 'boolean' && scope.binding.asset === 'USDT' &&
                (!allowTopUp || BigInt(maxFunding) > 0n)));
            this.store.assertAvailable(wallet, scope, item);
            if (scope.binding.network === 'ethereum-sepolia' && scope.binding.asset === 'USDT' &&
                this.store.evm.revocations.pending(key).length) {
                throw new ResourceWait('手续费专户正在撤销委托，等待链上确认后再继续。');
            }
            const sponsor = action.sponsorDelegate === undefined ? undefined :
                { delegate: action.sponsorDelegate, deadline: Math.floor(Date.now() / 1000) + sponsorLifetime };
            if (sponsor && (maxFunding !== '0' || allowTopUp !== undefined)) {
                throw new InputError('直接代付不能同时授权补费。');
            }
            const context = await this.context(wallet, scope, item, action.target, false, signal, 1, undefined, sponsor);
            intent = planIntent(context, await node.inspect(context), action);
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
                if (old.intent.sponsor && Date.now() >= old.intent.sponsor.deadline * 1000) {
                    throw new InputError('代付转账指令已过期，请按原交易哈希查链。');
                }
                const { scope } = this.selection(wallet, old.intent.scope.id, old.intent.item.ref);
                intent = renewed(old.intent, scope);
                replay = { id: old.id, txid: old.signed.txid };
                previous = ids[1] ?? null;
            } else {
                const prior = await this.predecessor(wallet, old.id, node, signal);
                const { scope, item } = this.selection(wallet, old.intent.scope.id, old.intent.item.ref);
                const context = await this.context(wallet, scope, item, old.intent.target, old.intent.step === 'token', signal, old.intent.minimum, old.intent);
                const budget = this.fundingBudget(prior);
                intent = planIntent(context, await node.inspect(context, undefined, budget), old.intent, prior, budget);
                previous = old.id;
            }
        }
        assertEvmAllowed(intent.scope, intent.step, !!this.automatic);
        checkEvmIntent(wallet, intent);
        if (!replay) {
            await this.checkReserve(wallet, intent);
            this.store.evm.check(key, intent, previous);
        }
        const id = randomBytes(32).toString('hex');
        const now = Date.now();
        const deadline = scopeExpiry(this.store.load(wallet, intent.scope.id).scope);
        const plan = { id, job: job ?? id, created: new Date(now).toISOString(), intent, previous, replay,
            expires: Math.min(now + 180000, deadline ?? Infinity, intent.sponsor ? intent.sponsor.deadline * 1000 : Infinity), nodeUrl: action.nodeUrl };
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
        const node = this.connect(plan.nodeUrl, signal, walletCredentials(this.store, this.secrets, wallet.summary.id));
        const { intent, replay, previous, expires } = plan;
        const key = wallet.summary.id;
        await this.refresh(wallet, plan, node, signal);
        if (replay) {
            const restored = await restoreBackup(backup, action.password, action.passphrase);
            valid(restored.summary.id === key);
            await this.refresh(wallet, plan, node, signal);
        } else {
            if (intent.sponsor && !this.automatic) {
                await this.cleanup?.authorize(wallet, intent.scope, backup, action.password, action.passphrase);
                alive(plan, signal);
            }
            const { revokeSignature, ...signed } = await this.sign({ kind: 'evm', intent: structuredClone(intent), expires, backup: Buffer.from(backup),
                password: action.password, passphrase: action.passphrase }, signal);
            alive(plan, signal);
            verifyEvm(intent, signed);
            const archive: EvmArchive = { id: plan.id, job: plan.job, created: plan.created, intent, signed,
                ...(this.automatic ? { autoPolicy: this.automatic.version } : {}) };
            if (intent.sponsor) {
                valid(revokeSignature);
                verifyRevokeItem({ id: archive.id, intent, signed, signature: revokeSignature });
                archive.cleanup = { nodeUrl: plan.nodeUrl, signature: revokeSignature };
            } else valid(revokeSignature === undefined);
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
