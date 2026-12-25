import { isDeepStrictEqual as same } from 'node:util';
import type { EvmPreview, Result, Scope, SweepPreview, TronPreview } from '../contracts.js';
import { amountOf, checkAmount, checkPolicy } from './auto-policy.js';
import type { AutoPolicy, AutoQuote, ChainRequest, ChainSigned } from './auto-types.js';
import { revokeGas } from './evm-revoke.js';
import type { EvmNode, EvmStatus } from './evm.js';
import { EthereumNode } from './evm-node.js';
import { canRefund, EvmSweeps } from './evm-sweeps.js';
import { ManualSweeps } from './manual-sweeps.js';
import { walletCredentials, type NodeCredentials } from './node-credentials.js';
import { UneconomicRefund } from './sweep-errors.js';
import { assignmentOf, ref, valid, type Item } from './sync-protocol.js';
import type { SyncStore } from './sync-store.js';
import type { SecretStorage, WalletSync } from './sync.js';
import type { TronNode, TronStatus } from './tron.js';
import { TronRpcNode } from './tron-node.js';
import { tronOptions, TronSweeps } from './tron-sweeps.js';
import type { ChainState, UtxoNode } from './utxo.js';
import { EsploraNode } from './utxo-node.js';
import { InputError, type PublicWallet } from './wallet.js';

export { UneconomicRefund };

export interface AutomaticRun {
    version: string;
    confirmations: number;
    recordId?: string;
    guard(): void;
}

interface Connectors {
    utxo(url: string, network: string, signal: AbortSignal): UtxoNode;
    evm(url: string, signal: AbortSignal, credentials: NodeCredentials): EvmNode;
    tron(url: string, signal: AbortSignal, credentials: NodeCredentials): TronNode;
}

type Sign = (request: ChainRequest, signal: AbortSignal) => Promise<ChainSigned>;
type Preview = SweepPreview | EvmPreview | TronPreview;
type Status = ChainState | EvmStatus | TronStatus;
type Next = 'next' | 'cleanup' | null;
export interface AutoObservation {
    id: string;
    txid: string;
    state: Status['state'];
    fee: string;
    step: string;
    next: Next;
}
export interface AutoPrepared {
    quote: AutoQuote;
    confirm(sign: Sign, guard: () => void): Promise<void>;
}

const nodes: Connectors = {
    utxo: (url, network, signal) => new EsploraNode(url, network, signal),
    evm: (url, signal, credentials) => new EthereumNode(url, signal, credentials),
    tron: (url, signal, credentials) => new TronRpcNode(url, signal, credentials),
};

function family({ scope }: AutoPolicy): keyof Connectors {
    switch (scope.binding.network) {
        case 'bitcoin-mainnet':
        case 'litecoin-mainnet':
        case 'bitcoin-testnet':
        case 'litecoin-testnet': return 'utxo';
        case 'ethereum-mainnet':
        case 'ethereum-sepolia': return 'evm';
        case 'tron-mainnet':
        case 'tron-shasta': return 'tron';
        default: throw new InputError('该网络尚未开放自动归集。');
    }
}

function quote(plan: Preview): AutoQuote {
    const { id } = plan;
    if ('inputs' in plan) return { id, ...assignmentOf(plan), step: plan.scope.binding.asset.toLowerCase(), units: plan.output, cost: plan.fee };
    const cost = 'gasLimit' in plan ? String(BigInt(plan.gasLimit + (plan.sponsor ? revokeGas(1) : 0)) * BigInt(plan.maxFeePerGas)) : plan.cost;
    return { id, ...assignmentOf(plan), step: plan.step, units: plan.units, cost };
}

function matchesScope(current: Scope, archived: Scope): boolean {
    // Renewing the exact binding refreshes only its expiry.
    return same(current, { ...archived, timestamp: current.timestamp });
}

function observed(id: string, txid: string, step: string, minimum: number, status: Status, next: Next, fee = '0'): AutoObservation {
    const state = (status.state === 'confirmed' || status.state === 'failed') &&
        (status.confirmations ?? 0) < minimum ? 'pending' : status.state;
    return { id, txid, step, state, next: state === 'confirmed' ? next : null, fee };
}

// The only path from a scheduler job to a chain action. No renderer-supplied action reaches these instances.
export class AutoEngine {
    private readonly connect: Connectors;
    private readonly sync: WalletSync;

    constructor(private readonly store: SyncStore, private readonly secrets: SecretStorage, sync: WalletSync,
        connectors: Partial<Connectors> = {}) {
        this.connect = { ...nodes, ...connectors };
        this.sync = sync.forAutomation();
    }

    private boundary(wallet: PublicWallet, policy: AutoPolicy, signal: AbortSignal): void {
        signal.throwIfAborted();
        checkPolicy(wallet, policy);
        if (family(policy) === 'tron') this.store.stake.ensureSettled(policy.walletId);
        const { scope, sealed } = this.store.load(wallet, policy.scope.id);
        if ((!sealed && scope.origin !== 'local') || !same(scope, policy.scope) || this.store.isOrderAddress(policy.target) ||
            this.store.conflictingOwner(wallet, scope)) {
            throw new InputError('配对、保管方或目标地址已变化，请重新核对自动归集。');
        }
    }

    private drivers(automatic?: AutomaticRun, approve: (p: Preview) => Promise<boolean> = async () => false,
        sign: Sign = async () => { throw new InputError('查链时禁止签名。'); }) {
        const { store, secrets, sync, connect } = this;
        return {
            utxo: new ManualSweeps(store, secrets, sync, approve, async (request, signal) => {
                const signed = await sign(request, signal);
                valid('fee' in signed);
                return signed;
            }, connect.utxo, automatic),
            evm: new EvmSweeps(store, secrets, sync, approve, sign, connect.evm, automatic),
            tron: new TronSweeps(store, secrets, sync, approve, async (request, signal) => {
                const signed = await sign(request, signal);
                valid('rawData' in signed);
                return signed;
            }, connect.tron, automatic),
        };
    }

    private journal(policy: AutoPolicy) {
        const chain = family(policy);
        return chain === 'utxo' ? this.store.journal : this.store[chain];
    }

    has(wallet: PublicWallet, policy: AutoPolicy, id: string): boolean {
        ref(id);
        return wallet.summary.id === policy.walletId && this.journal(policy).ids(policy.walletId).includes(id);
    }

    private meta(policy: AutoPolicy, id: string) {
        const stored = this.journal(policy).read(policy.walletId, id);
        return 'row' in stored ? { scope: stored.row.scope, status: stored.status } : { scope: stored.scope, status: stored.state };
    }

    // Decrypt, check the signed transaction and its journal binding before querying any node.
    private async leg(wallet: PublicWallet, policy: AutoPolicy, id: string, signal: AbortSignal) {
        signal.throwIfAborted();
        const { walletId, scope, nodeUrl, confirmations } = policy;
        ref(id);
        valid(wallet.summary.id === walletId && this.meta(policy, id).scope === scope.id);
        const drivers = this.drivers();
        const chain = family(policy);
        if (chain === 'utxo') {
            const entry = await drivers.utxo.archive(wallet, id);
            const { signed, spend, items, autoPolicy, proofs } = entry;
            valid(matchesScope(scope, entry.scope));
            const minimum = Math.max(confirmations, 3, ...proofs.map(proof => proof.minimum));
            return {
                entry: null, autoPolicy, items, target: spend.target, transfer: true,
                refresh: async () => {
                    const node = this.connect.utxo(nodeUrl, scope.binding.network, signal);
                    const status = await node.status(spend, signed);
                    signal.throwIfAborted();
                    this.store.journal.record(walletId, id, 'observed', status);
                    return observed(id, signed.txid, scope.binding.asset.toLowerCase(), minimum,
                        this.store.journal.read(walletId, id).state, null, signed.fee);
                },
                authorize: async (selected: Item[]) => {
                    const fresh = await this.sync.checkSpend(wallet, scope, selected, spend.target, signal);
                    valid(same(fresh, proofs));
                },
            };
        }
        if (chain === 'evm') {
            const entry = await drivers.evm.load(wallet, id);
            const { intent, signed, autoPolicy } = entry;
            const { item, step, target, minimum } = intent;
            valid(matchesScope(scope, intent.scope));
            return {
                entry, autoPolicy, items: [item], target, transfer: step === 'eth' || step === 'token',
                refresh: async () => {
                    const status = await this.connect.evm(nodeUrl, signal,
                        walletCredentials(this.store, this.secrets, walletId)).status(intent, signed);
                    signal.throwIfAborted();
                    entry.status = this.store.evm.record(walletId, id, 'observed', status);
                    const next = step === 'fund' ? 'next' : canRefund(entry) ? 'cleanup' : null;
                    return observed(id, signed.txid, step, Math.max(minimum, confirmations), entry.status, next, entry.status.fee);
                },
                authorize: async ([current]: Item[]) => {
                    const proof = await this.sync.checkEvm(wallet, scope, current!, target, signal);
                    valid(same(proof.proofs, intent.proofs) && proof.contract === intent.contract && proof.minimum <= Math.max(minimum, confirmations));
                },
            };
        }
        const entry = await drivers.tron.load(wallet, id);
        const { intent, signed, autoPolicy } = entry;
        const { item, tx, target, minimum } = intent;
        valid(matchesScope(scope, intent.scope));
        return {
            entry, autoPolicy, items: [item], target, transfer: tx.step === 'token',
            refresh: async () => {
                const status = await this.connect.tron(nodeUrl, signal,
                    walletCredentials(this.store, this.secrets, walletId)).status(intent, signed);
                signal.throwIfAborted();
                if (status.state === 'expired') valid(Date.now() > tx.expiration + 60000);
                entry.status = this.store.tron.record(walletId, id, 'observed', status);
                const options = tronOptions(entry, true);
                return observed(id, signed.txid, tx.step, Math.max(minimum, confirmations), entry.status,
                    options.next ? 'next' : options.cleanup ? 'cleanup' : null, entry.status.fee);
            },
            authorize: async ([current]: Item[]) => {
                const proof = await this.sync.checkTron(wallet, scope, current!, target, signal);
                valid(same(proof.proofs, intent.proofs) && proof.contract === intent.contract && proof.genesis === intent.genesis &&
                    proof.minimum <= Math.max(minimum, confirmations));
            },
        };
    }

    async verifyManual(wallet: PublicWallet, policy: AutoPolicy, signal: AbortSignal): Promise<string | null> {
        this.boundary(wallet, policy, signal);
        const { scope } = policy;
        for (const id of this.journal(policy).ids(policy.walletId)) {
            const meta = this.meta(policy, id);
            if (meta.scope !== scope.id || meta.status.state !== 'confirmed' || this.store.importedTransfer(id)) continue;
            const leg = await this.leg(wallet, policy, id, signal);
            if (leg.autoPolicy !== undefined || !leg.transfer || leg.target !== policy.target) continue;
            if (leg.entry && !('parent' in leg.entry) && leg.entry.intent.sponsor?.delegate !== policy.sponsorDelegate) continue;
            if (scope.binding.merchant_id === 'channel' && leg.items.some(item => !this.store.visible(scope, item.ref))) continue;
            const current = leg.items.map(item => this.store.settled(wallet, scope, item));
            if (!current.every((item): item is Item => !!item)) continue;
            const checked = await leg.refresh();
            if (checked.state === 'conflict') throw new InputError('原手动试转出现链上冲突，请暂停并人工复核。');
            if (checked.state !== 'confirmed') continue;
            // A local rescan has already replaced the original proofs. The signed
            // archive and the freshly confirmed outgoing transaction prove the trial.
            if (scope.origin !== 'local') await leg.authorize(current);
            this.boundary(wallet, policy, signal);
            return id;
        }
        return null;
    }

    async observe(wallet: PublicWallet, policy: AutoPolicy, receipt: string, id: string, signal: AbortSignal): Promise<AutoObservation> {
        ref(receipt);
        checkPolicy(wallet, policy);
        const leg = await this.leg(wallet, policy, id, signal);
        valid(leg.autoPolicy === policy.version && leg.items.length === 1 && leg.items[0]!.ref === receipt && leg.target === policy.target);
        return leg.refresh();
    }

    // A user may have finished or stopped a funded job manually while its automatic grant was off.
    // Only reconcile the original checkpoint. This path never creates or replays a signed transaction.
    async resolveManual(wallet: PublicWallet, policy: AutoPolicy, receipt: string, id: string,
        signal: AbortSignal): Promise<'transferred' | 'closed' | null> {
        const chain = family(policy);
        if (chain === 'utxo') return null;
        ref(receipt);
        this.boundary(wallet, policy, signal);
        const anchor = await this.leg(wallet, policy, id, signal);
        valid(anchor.entry && anchor.autoPolicy === policy.version && anchor.target === policy.target &&
            anchor.entry.intent.item.ref === receipt);
        const { job, intent: original } = anchor.entry;
        const ids = () => this.store[chain].ids(policy.walletId, job).reverse();
        const sequence = ids();
        const checkpoint = sequence.indexOf(id);
        valid(checkpoint >= 0 && sequence[0] === job);
        let transferred = false;
        let previous: AutoObservation | undefined;
        let spent = 0n;
        const manual = checkpoint < sequence.length - 1;
        for (const [index, part] of sequence.entries()) {
            const leg = part === id ? anchor : await this.leg(wallet, policy, part, signal);
            const { entry, autoPolicy } = leg;
            valid(entry && entry.job === job && autoPolicy === (index <= checkpoint ? policy.version : undefined));
            const { intent } = entry;
            valid(intent.target === policy.target && intent.feeAddress === original.feeAddress &&
                intent.maxCost === policy.maxCost && intent.maxFunding === policy.maxFunding &&
                intent.contract === original.contract && intent.minimum === original.minimum &&
                intent.minimum >= policy.confirmations && same(intent.proofs, original.proofs) &&
                same(intent.item, { ...original.item, version: intent.item.version }) && BigInt(intent.spent) === spent);
            if ('parent' in entry) {
                valid(chain === 'tron' && entry.parent === (previous?.id ?? null) &&
                    entry.intent.maxBandwidth === policy.maxBandwidth && entry.intent.allowCreate === policy.allowCreate &&
                    entry.intent.waitForResources === policy.waitForResources &&
                    entry.intent.maxDelegate === policy.maxDelegate && entry.intent.transferred === transferred);
            } else {
                valid(chain === 'evm' && entry.intent.allowTopUp === policy.allowTopUp &&
                    entry.intent.sponsor?.delegate === policy.sponsorDelegate &&
                    (!previous ? ['fund', 'token', 'eth'].includes(entry.intent.step)
                    : previous.state === 'confirmed' && ((previous.step === 'fund' && entry.intent.step === 'token') ||
                        (index === 1 && previous.step === 'fund' && entry.intent.step === 'fund' &&
                            entry.intent.allowTopUp && entry.intent.funded !== '0') ||
                        (previous.step === 'token' && entry.intent.step === 'refund'))));
            }
            const checked = await leg.refresh();
            if (checked.state === 'conflict') throw new InputError('原归集记录出现链上冲突，请核对原交易。');
            if (part === id && !manual) {
                if (checked.state !== 'failed' && checked.state !== 'expired') return null;
            } else if (checked.state !== 'confirmed' &&
                !(index >= checkpoint && index < sequence.length - 1 && ['failed', 'expired'].includes(checked.state))) {
                throw new InputError('原自动归集或后续手动操作尚未完成，请先核对原交易。');
            }
            if (checked.state === 'confirmed' && leg.transfer) {
                valid(!transferred);
                transferred = true;
            }
            spent += BigInt(checked.fee);
            previous = checked;
        }
        valid(previous);
        if (manual && previous.next === 'cleanup') {
            await this.requireUneconomicChange(wallet, chain, previous.id, policy.nodeUrl, signal);
        } else if (manual && previous.next) {
            throw new InputError('手动归集仍有后续步骤，请先处理原任务。');
        }
        this.boundary(wallet, policy, signal);
        valid(same(sequence, ids()));
        return manual && transferred ? 'transferred' : 'closed';
    }

    // A still-profitable refund or an outstanding delegation must remain under manual control.
    private async requireUneconomicChange(wallet: PublicWallet, chain: 'evm' | 'tron', id: string, nodeUrl: string,
        signal: AbortSignal): Promise<void> {
        const drivers = this.drivers();
        const stop = () => drivers[chain].lock();
        signal.throwIfAborted();
        signal.addEventListener('abort', stop, { once: true });
        try {
            if (chain === 'evm') await drivers.evm.execute(wallet, Buffer.alloc(0), { kind: 'evmNext', id, nodeUrl });
            else await drivers.tron.execute(wallet, Buffer.alloc(0), { kind: 'tronCleanup', id, nodeUrl });
            throw new InputError('手动任务仍有可回收的资源或余费，请先处理。');
        } catch (error) {
            if (!(error instanceof UneconomicRefund)) throw error;
        } finally {
            signal.removeEventListener('abort', stop);
            stop();
        }
    }

    private async checkPending(wallet: PublicWallet, policy: AutoPolicy, signal: AbortSignal): Promise<void> {
        for (const id of this.journal(policy).ids(policy.walletId)) {
            const { scope, status } = this.meta(policy, id);
            if (scope !== policy.scope.id || !['unknown', 'pending', 'conflict'].includes(status.state)) continue;
            const leg = await this.leg(wallet, policy, id, signal);
            const current = await leg.refresh();
            if (current.state !== 'confirmed' || current.next) {
                throw new InputError('该来源有未决、冲突或未完成的归集，请先核对原交易。');
            }
        }
    }

    async prepare(wallet: PublicWallet, policy: AutoPolicy, receipt: string, prior: string | null,
        signal: AbortSignal): Promise<AutoPrepared> {
        this.boundary(wallet, policy, signal);
        ref(receipt);
        const { scope, version, target, nodeUrl, maxCost, maxFunding, maxDelegate, maxRate, confirmations } = policy;
        const [item] = this.store.selected(wallet, scope, [receipt]);
        valid(item);
        const previous = prior === null ? null : await this.observe(wallet, policy, receipt, prior, signal);
        if (previous?.next !== 'cleanup') checkAmount(policy, amountOf(item));
        if (previous) valid(previous.state === 'confirmed' && previous.next);
        else await this.checkPending(wallet, policy, signal);

        let control: { guard: () => void; sign: Sign } | undefined;
        const automatic: AutomaticRun = {
            version, confirmations,
            guard: () => {
                this.boundary(wallet, policy, signal);
                valid(control && version === policy.version && same(this.store.selected(wallet, scope, [receipt]), [item]));
                control.guard();
            },
        };
        let approved: Preview | undefined;
        const drivers = this.drivers(automatic, async plan => {
            automatic.guard();
            return same(approved, plan);
        }, async (request, abort) => {
            automatic.guard();
            valid(control);
            const signed = await control.sign(request, abort);
            automatic.guard();
            return signed;
        });
        const chain = family(policy);
        const driver = drivers[chain];
        const execute = async (operation: () => Promise<Result>) => {
            signal.throwIfAborted();
            const stop = () => driver.lock();
            signal.addEventListener('abort', stop, { once: true });
            try {
                const result = await operation();
                signal.throwIfAborted();
                return result;
            } finally {
                signal.removeEventListener('abort', stop);
            }
        };
        const empty = Buffer.alloc(0);
        const base = { id: scope.id, target, nodeUrl };
        const result = await execute(() => {
            if (chain === 'utxo') {
                valid(!prior);
                return drivers.utxo.execute(wallet, empty, { kind: 'planSweep', ...base, refs: [receipt],
                    maxFee: maxCost, maxRate: String(maxRate) });
            }
            if (chain === 'evm') {
                return drivers.evm.execute(wallet, empty, prior ? { kind: 'evmNext', id: prior, nodeUrl } :
                    { kind: 'evmPlan', ...base, ref: receipt, maxCost, maxFunding,
                        ...(policy.sponsorDelegate ? { sponsorDelegate: policy.sponsorDelegate } : {}),
                        ...(policy.allowTopUp !== undefined ? { allowTopUp: policy.allowTopUp } : {}) });
            }
            return drivers.tron.execute(wallet, empty, prior ?
                { kind: previous?.next === 'cleanup' ? 'tronCleanup' : 'tronNext', id: prior, nodeUrl } :
                { kind: 'tronPlan', ...base, ref: receipt, maxCost, maxFunding, maxDelegate,
                    ...(policy.maxBandwidth !== undefined ? { maxBandwidth: policy.maxBandwidth } : {}),
                    ...(policy.allowCreate !== undefined ? { allowCreate: policy.allowCreate } : {}),
                    ...(policy.waitForResources !== undefined ? { waitForResources: policy.waitForResources } : {}) });
        });
        valid(result.kind === 'sweepPreview' || result.kind === 'evmPreview' || result.kind === 'tronPreview');
        const plan = result.plan;
        valid(same(plan.scope, scope) && plan.target === target && plan.nodeUrl === nodeUrl);
        if ('inputs' in plan) valid(plan.inputs.every(input => input.address === item.address));
        else valid(!plan.replay && plan.source === item.address);
        approved = structuredClone(plan);
        this.boundary(wallet, policy, signal);
        return {
            quote: quote(plan),
            confirm: async (sign, guard) => {
                valid(approved && !control);
                // Only the current leg is needed for automatic acknowledgement. Never expand every merchant's history.
                automatic.recordId = plan.id;
                control = { sign, guard };
                const auth = { id: plan.id, target, password: '', passphrase: '' };
                try {
                    automatic.guard();
                    const confirmed = await execute(() => {
                        if (chain === 'utxo') return drivers.utxo.execute(wallet, empty, { kind: 'confirmSweep', ...auth });
                        if (chain === 'evm') return drivers.evm.execute(wallet, empty, { kind: 'evmConfirm', ...auth });
                        return drivers.tron.execute(wallet, empty, { kind: 'tronConfirm', ...auth });
                    });
                    valid(confirmed.kind === 'sweepRecords' || confirmed.kind === 'evmRecords' || confirmed.kind === 'tronRecords');
                    if (confirmed.warning || !confirmed.records.some(record => record.id === plan.id && record.state === 'pending')) {
                        throw new InputError('自动归集广播结果待核对，请保留原交易。');
                    }
                } finally {
                    approved = undefined;
                    control = undefined;
                    driver.lock();
                }
            },
        };
    }
}
