import { randomBytes } from 'node:crypto';
import { isDeepStrictEqual as same } from 'node:util';
import type { Result } from '../contracts.js';
import { AutoEngine, UneconomicRefund } from './auto-engine.js';
import { accountFor, allocation, DailyLimit, JournalError, today, usageOf,
    type AutoAccount, type AutoBook } from './auto-journal.js';
import { amountOf, checkAmount, checkPolicy, makePolicy, settingsOf } from './auto-policy.js';
import type { AutoAction, AutoGrant, AutoGrantRequest, AutoPolicy, AutoQuote, AutoReport, AutoSignRequest,
    AutoTrial, ChainRequest, ChainSigned } from './auto-types.js';
import { writeNewLocalFile } from './local-file.js';
import { custodian } from './sweep-journal.js';
import { AutomaticBlocked } from './sweep-errors.js';
import { mainnetGrant } from './mainnet.js';
import { fields, ref, valid, type Item } from './sync-protocol.js';
import type { SyncStore } from './sync-store.js';
import type { SecretStorage, WalletSync } from './sync.js';
import { feeAccounts, InputError, type PublicWallet } from './wallet.js';

interface AutoServices {
    approve(trial: AutoTrial): Promise<boolean>;
    grant(request: AutoGrantRequest, signal: AbortSignal): Promise<AutoGrant>;
    sign(request: AutoSignRequest, signal: AbortSignal): Promise<ChainSigned>;
    exportPath(): Promise<string | undefined>;
    alert(message: string): void;
}

interface Active extends AutoGrant {
    policy: AutoPolicy;
    key: Buffer;
    controller: AbortController;
    next: number;
    wall: number;
    monotonic: number;
}

type Engine = Pick<AutoEngine, 'prepare' | 'verifyManual' | 'observe' | 'has' | 'resolveManual'>;
type Stop = Extract<AutoAction, {kind:'autoStop'}>;
const minute = 60000;
const stopped = '授权已停止，原交易及额度记录已保留。';

class Pause extends InputError {}
class Wait extends InputError {}

function discover(wallet: PublicWallet, store: SyncStore, policy: AutoPolicy) {
    let count = 0;
    let total = 0n;
    let first: Item | undefined;
    for (const item of store.automaticReceipts(wallet, policy.scope)) {
        const units = amountOf(item);
        if (BigInt(units) < BigInt(policy.minimum)) continue;
        if (BigInt(units) > BigInt(policy.maxAmount)) throw new Pause('有来款超过单笔额度，请先人工核对。');
        try { checkAmount(policy, units); } catch { continue; }
        first ??= item;
        count++;
        total += BigInt(units);
    }
    return { count, units: String(total), first };
}

function checkSource(wallet: PublicWallet, store: SyncStore, policy: AutoPolicy): void {
    checkPolicy(wallet, policy);
    const { scope, sealed } = store.load(wallet, policy.scope.id);
    if (!sealed || !same(scope, policy.scope) || store.isOrderAddress(policy.target) ||
        store.sources(wallet).some(s => !s.offline && custodian(s) !== custodian(scope))) {
        throw new Pause('配对、保管方或总钱包用途发生变化，请核对原来源。');
    }
}

function finish(account: AutoAccount): void {
    valid(account.work);
    const amount = BigInt(account.work.units);
    account.work = null;
    account.count = Math.max(0, account.count - 1);
    account.units = String(BigInt(account.units) > amount ? BigInt(account.units) - amount : 0n);
}

export class AutoRunner {
    private readonly enabled = new Map<string, Active>();
    private readonly notices = new Map<string, string>();
    private trial: (AutoTrial & { resolution: 'transferred' | 'closed' | null }) | undefined;
    private pending = new AbortController();
    private readonly engine: Engine;
    private readonly sync: WalletSync;
    private walletId = '';
    private lastError = '';
    private running = false;

    constructor(private readonly store: SyncStore, private readonly secrets: SecretStorage, sync: WalletSync,
        private readonly services: AutoServices, engine?: Engine) {
        this.sync = sync.forAutomation();
        this.engine = engine ?? new AutoEngine(store, secrets, this.sync);
    }

    get active(): boolean { return this.enabled.size !== 0; }

    private drop(id: string, message: string): void {
        const active = this.enabled.get(id);
        if (!active) return;
        this.enabled.delete(id);
        active.controller.abort();
        active.key.fill(0);
        active.sealed.fill(0);
        this.notices.set(id, message);
    }

    stop(action: Stop): void {
        fields(action, ['kind', 'id', 'level']);
        valid(typeof action.id === 'string' && ['scope', 'network', 'all'].includes(action.level));
        this.pending.abort();
        this.pending = new AbortController();
        this.trial = undefined;
        for (const [id, active] of this.enabled) {
            if (action.level === 'all' || (action.level === 'network' ? active.policy.scope.binding.network : id) === action.id) {
                this.drop(id, stopped);
            }
        }
    }

    lock(): void {
        this.stop({ kind: 'autoStop', id: '', level: 'all' });
        this.sync.lock();
        this.notices.clear();
        this.lastError = '';
        this.walletId = '';
    }

    // The renderer is never the clock, authority or trigger for a transfer.
    expire(): void {
        for (const [id, active] of this.enabled) {
            const now = Date.now();
            const { scope } = active.policy;
            if (scope.binding.environment === 'mainnet' && !mainnetGrant(scope)?.permissions.auto) {
                const message = '主网授权已失效，已停止该来源的自动归集。';
                this.drop(id, message);
                this.services.alert(message);
                continue;
            }
            const drift = Math.abs((now - active.wall) - (performance.now() - active.monotonic));
            if (now >= active.policy.expires || now < active.wall || drift > 5000) {
                const message = drift > 5000 ? '设备时间异常，已停签。' : '自动授权已到期，请重新试运行并开启。';
                this.drop(id, message);
                this.services.alert(message);
            }
        }
    }

    private bind(wallet: PublicWallet): void {
        if (this.walletId && this.walletId !== wallet.summary.id) this.lock();
        this.walletId = wallet.summary.id;
    }

    private async synchronize(wallet: PublicWallet, policy: AutoPolicy, signal: AbortSignal): Promise<void> {
        // Bound requests even for a large first snapshot. A partial page never authorizes signing.
        const abort = () => this.sync.lock();
        signal.throwIfAborted();
        signal.addEventListener('abort', abort, { once: true });
        try {
            for (let i = 0; i < 5; i++) {
                const result = await this.sync.execute(wallet, { kind: 'syncPage', id: policy.scope.id, page: 0, refresh: true });
                signal.throwIfAborted();
                valid(result.kind === 'addresses' && same(result.data.scope, policy.scope));
                if (!result.data.next) return;
            }
            throw new Wait('地址仍在分页同步，完成后再核对。');
        } finally {
            signal.removeEventListener('abort', abort);
        }
    }

    private async preview(wallet: PublicWallet, action: Extract<AutoAction, { kind: 'autoTrial' }>,
        signal: AbortSignal): Promise<Result> {
        fields(action, ['kind', 'id', 'settings']);
        const { scope } = this.store.load(wallet, action.id);
        if (this.enabled.has(scope.id)) throw new InputError('请先关闭该来源的自动归集，再变更策略。');
        const policy = makePolicy(wallet, scope, action.settings);
        checkSource(wallet, this.store, policy);
        const book = await this.store.auto.read(wallet.summary.id, this.secrets);
        const previous = book.accounts[scope.id];
        const account = accountFor(policy, previous);
        await this.synchronize(wallet, policy, signal);
        const manual = await this.engine.verifyManual(wallet, policy, signal);
        const { count, units, first } = discover(wallet, this.store, policy);
        const work = account.work;
        const resolution = await this.review(wallet, policy, account, signal);
        let example: AutoQuote | null = null;
        let message = '暂无符合金额和费用占比的来款，开启后将定期核对。';
        if (resolution) {
            message = resolution === 'transferred' ? '上次任务已由人工完成。开启后保留原占用及预算并处理其他来款。'
                : '原交易已失败、过期或手动收尾。请先核对余款与资源，重新开启只处理其他来款，保留原地址占用及预算。';
        } else if (work) {
            message = '有未完成的自动任务。开启后先按原记录核对，完成前不会开始新任务。';
        } else if (first) {
            allocation(policy, previous, amountOf(first));
            const prepared = await this.engine.prepare(wallet, policy, first.ref, null, signal);
            example = prepared.quote;
            message = '仅预演第一笔可执行操作，未签名、未占用额度。';
        }
        if (!manual) message = '先在同一来源向这个总钱包手动归集一笔，查链确认后再开启。';
        checkSource(wallet, this.store, policy);
        signal.throwIfAborted();
        const feeAddress = scope.binding.asset !== 'USDT' ? null :
            scope.binding.network.startsWith('tron-') ? feeAccounts(wallet).tronFeeAddress : feeAccounts(wallet).feeAddress;
        const trial = { id: randomBytes(32).toString('hex'), policy, feeAddress, verified: Boolean(manual),
            example, count, units, message };
        this.trial = { ...trial, resolution };
        return { kind: 'autoTrial', trial: structuredClone(trial) };
    }

    private async review(wallet: PublicWallet, policy: AutoPolicy, account: AutoAccount, signal: AbortSignal) {
        const work = account.work;
        const id = work?.pending ?? work?.previous;
        if (!work || !id || !this.engine.has(wallet, policy, id)) return null;
        return this.engine.resolveManual(wallet, policy, work.ref, id, signal);
    }

    private async enable(wallet: PublicWallet, backup: Buffer, action: Extract<AutoAction, { kind: 'autoEnable' }>,
        signal: AbortSignal): Promise<Result> {
        fields(action, ['kind', 'id', 'target', 'password', 'passphrase']);
        const trial = this.trial;
        this.trial = undefined;
        if (!trial?.verified || action.id !== trial.id || action.target !== trial.policy.target ||
            typeof action.password !== 'string' || typeof action.passphrase !== 'string') {
            throw new InputError('试运行、手动记录或总钱包不符，请重新核对。');
        }
        const { policy } = trial;
        const id = policy.scope.id;
        const verify = () => {
            signal.throwIfAborted();
            checkSource(wallet, this.store, policy);
            if (Date.now() - policy.issuedAt > 3 * minute || this.enabled.has(id)) throw new InputError('试运行已失效，请重新核对。');
        };
        verify();
        if (!await this.services.approve(structuredClone(trial))) return { kind: 'cancelled' };
        verify();
        const book = await this.store.auto.read(wallet.summary.id, this.secrets);
        const account = accountFor(policy, book.accounts[id]);
        if (!await this.engine.verifyManual(wallet, policy, signal)) throw new InputError('无法核实原手动归集记录。');
        if (trial.resolution !== await this.review(wallet, policy, account, signal)) throw new InputError('原任务状态已变化，请重新预演。');
        if (trial.resolution) {
            if (trial.resolution === 'transferred') account.lastConfirmed = Date.now();
            finish(account);
        }
        verify();
        const key = randomBytes(32);
        const request = { kind: 'autoGrant' as const, key: Buffer.from(key), policy: structuredClone(policy),
            password: action.password, passphrase: action.passphrase, backup: Buffer.from(backup) };
        try {
            const { sealed } = await this.services.grant(request, signal);
            valid(sealed instanceof Uint8Array && sealed.length > 32);
            verify();
            book.accounts[id] = account;
            await this.store.auto.commit(book, id, 'enabled', this.secrets, signal);
            verify();
            this.enabled.set(id, { policy, sealed, key, next: Date.now(), controller: new AbortController(),
                wall: Date.now(), monotonic: performance.now() });
            this.notices.delete(id);
        } finally {
            if (!this.enabled.has(id)) key.fill(0);
            request.key.fill(0);
            request.backup.fill(0);
        }
        return this.report(wallet, book);
    }
private report(wallet: PublicWallet, book: AutoBook): Result {
        this.expire();
        const online = this.store.sources(wallet).filter(s => !s.offline);
        for (const [id, active] of this.enabled) {
            if (!online.some(scope => same(scope, active.policy.scope))) {
                this.drop(id, '配对已失效，已停止自动归集。');
                this.lastError = '有来源被撤销或变更，已停止相应授权。';
            }
        }
        const rows = online.map((scope): AutoReport => {
            const active = this.enabled.get(scope.id);
            const a = book.accounts[scope.id];
            const usage = usageOf(a);
            const message = this.notices.get(scope.id) ?? (active ? a?.message : a?.work
                ? '自动归集已关闭，原任务待核对。请按原策略重新授权。' : '自动归集已关闭。');
            return { scope, settings: a?.settings ?? null, enabled: Boolean(active), expires: active?.policy.expires ?? 0,
                next: active?.next ?? 0, checked: a?.checked ?? 0, lastConfirmed: a?.lastConfirmed ?? 0,
                pending: a?.count ?? 0, pendingUnits: a?.units ?? '0', oldest: a?.work?.opened ?? 0,
                funded: a?.work?.funded ? 1 : 0, failures: a?.failures ?? 0, message: message ?? '',
                usedAmount: usage.amount, usedCost: usage.cost, usedFunding: usage.funding };
        });
        const warnings = book.warnings.slice(-10).reverse().map(e =>
            new Date(e.at).toISOString() + ' · ' + e.scope.slice(0, 10) + ' · ' + e.message);
        if (this.lastError) warnings.unshift(this.lastError);
        return structuredClone({ kind: 'autoStatus', rows, warnings });
    }

    async execute(wallet: PublicWallet, backup: Buffer, action: AutoAction): Promise<Result> {
        this.bind(wallet);
        const signal = this.pending.signal;
        try {
            if (action.kind === 'autoStop') {
                this.stop(action);
                return { kind: 'cancelled' };
            }
            if (action.kind === 'autoTrial') {
                this.trial = undefined;
                return await this.preview(wallet, action, signal);
            }
            if (action.kind === 'autoEnable') return await this.enable(wallet, backup, action, signal);
            fields(action, ['kind']);
            const book = await this.store.auto.read(wallet.summary.id, this.secrets);
            signal.throwIfAborted();
            if (action.kind === 'autoStatus') return this.report(wallet, book);
            valid(action.kind === 'autoExport');
            const path = await this.services.exportPath();
            if (!path || signal.aborted) return { kind: 'cancelled' };
            const warnings = book.warnings.map(({ at, scope, message }) => ({
                time: new Date(at).toISOString(), source: scope.slice(0, 10), message,
            }));
            const bytes = Buffer.from(JSON.stringify({ format: 'sscpay-auto-alerts-v1', warnings }, null, 2));
            await writeNewLocalFile(path, bytes, () => !signal.aborted);
            return { kind: 'autoExported', count: warnings.length };
        } catch (error) {
            if (signal.aborted) return { kind: 'cancelled' };
            if (error instanceof JournalError) this.emergency();
            if (error instanceof InputError) throw error;
            throw new InputError('未能完成自动归集设置，请核对策略、授权和本机安全存储。');
        }
    }

    private emergency(): void {
        this.stop({ kind: 'autoStop', id: '', level: 'all' });
        this.lastError = new JournalError().message;
        this.services.alert(this.lastError);
    }

    private async process(wallet: PublicWallet, active: Active, book: AutoBook, account: AutoAccount): Promise<void> {
        const { policy } = active;
        const { scope } = policy;
        const signal = active.controller.signal;
        const save = (event: string) => this.store.auto.commit(book, scope.id, event, this.secrets, signal);
        const guard = () => {
            this.expire();
            signal.throwIfAborted();
            valid(this.enabled.get(scope.id) === active && account.version === policy.version && same(settingsOf(policy), account.settings));
            this.store.auto.assertCurrent(book);
            checkSource(wallet, this.store, policy);
        };
        const work = account.work;
        // Inspect any old hash before sync or new funding, including after an offline interval.
        if (work?.pending && !this.engine.has(wallet, policy, work.pending)) {
            if (!this.store.auto.unsigned(book.wallet, scope.id, work.pending)) {
                throw new Pause('签名检查点缺少对应交易，请核对原设备及归集记录。');
            }
            work.pending = null;
        }
        if (work?.pending) {
            const id = work.pending;
            const observation = await this.engine.observe(wallet, policy, work.ref, id, signal);
            signal.throwIfAborted();
            valid(observation.id === id && observation.step === work.step);
            if (observation.state === 'pending' || observation.state === 'unknown') {
                if (Date.now() - work.pendingSince >= 60 * minute) throw new Pause('交易长时间未确认，请按原交易 ID 核实。');
                throw new Wait('等待原交易确认，不重复签名或补费。');
            }
            if (observation.state !== 'confirmed') {
                throw new Pause('交易失败、过期或存在冲突，请在原链记录中人工核对。');
            }
            work.spent = String(BigInt(work.spent) + BigInt(observation.fee));
            if (BigInt(work.spent) > BigInt(policy.maxCost)) throw new Pause('实际费用超出授权，请人工核查。');
            if (['activate', 'fund'].includes(work.step)) work.funded = true;
            if (['token', 'eth', 'btc', 'ltc'].includes(work.step)) {
                work.funded = false;
                account.lastConfirmed = Date.now();
            }
            work.pending = null;
            work.previous = id;
            if (!observation.next) {
                finish(account);
                account.message = '已确认，下一轮将核对新来款。';
                return;
            }
            await save('confirmed');
        }
        guard();
        await this.synchronize(wallet, policy, signal);
        guard();
        account.checked = Date.now();
        const { first, count, units } = discover(wallet, this.store, policy);
        account.count = count;
        account.units = units;
        if (account.work?.previous) {
            account.count++;
            account.units = String(BigInt(units) + BigInt(account.work.units));
        } else if (!account.work && !first) {
            account.message = '本轮无符合条件的来款。';
            return;
        }
        const receipt = account.work?.ref ?? first!.ref;
        const [item] = this.store.selected(wallet, scope, [receipt]);
        if (!item || item.status !== 'credited' || item.review) throw new Pause('收款状态已变化，请人工复核。');
        const amount = amountOf(item);
        if (account.work && account.work.units !== amount) throw new Pause('来款金额发生变化，请人工复核。');
        checkAmount(policy, amount);
        allocation(policy, account, amount);
        const prepared = await this.engine.prepare(wallet, policy, receipt, account.work?.previous ?? null, signal);
        guard();
        const { id, step } = prepared.quote;
        ref(id);
        valid(!this.engine.has(wallet, policy, id));
        const prior = structuredClone(account);
        account.usage = allocation(policy, account, amount);
        account.work ??= { ref: receipt, units: amount, opened: Date.now(), pendingSince: Date.now(), previous: null, pending: null,
            funded: false, charged: '', spent: '0', step };
        account.work.pending = id;
        account.work.pendingSince = Date.now();
        account.work.step = step;
        account.work.charged = account.usage.day;
        const budgetDay = account.usage.day;
        const authorize = () => {
            guard();
            if (today() !== budgetDay || account.work?.pending !== id) throw new Pause('预算日期或操作记录已变化，停止签名。');
        };
        let invoked = false;
        const sign = async (request: ChainRequest, abort: AbortSignal) => {
            authorize();
            valid(!invoked);
            invoked = true;
            const input: AutoSignRequest = { kind: 'autoSign', policy: structuredClone(policy), request,
                key: Buffer.from(active.key), sealed: Buffer.from(active.sealed) };
            try {
                const signed = await this.services.sign(input, AbortSignal.any([abort, signal]));
                authorize();
                return signed;
            } finally {
                input.key.fill(0);
                input.sealed.fill(0);
            }
        };
        await save('reserved');
        try {
            await prepared.confirm(sign, authorize);
            authorize();
            valid(invoked && this.engine.has(wallet, policy, id));
            account.message = '已经提交，等待查链确认。';
        } catch (error) {
            if (!this.engine.has(wallet, policy, id)) {
                Object.assign(account, prior);
                if (!signal.aborted) await save('unsigned');
            }
            throw error;
        }
    }

    // Each invocation executes at most one step. All scopes in this wallet share one serial queue.
    async tick(wallet: PublicWallet): Promise<void> {
        this.expire();
        if (!this.active || this.running) return;
        const active = [...this.enabled.values()].sort((a, b) => a.next - b.next)[0]!;
        if (active.next > Date.now()) return;
        const { policy, controller } = active;
        const { signal } = controller;
        const id = policy.scope.id;
        this.running = true;
        try {
            const book = await this.store.auto.read(wallet.summary.id, this.secrets);
            const account = book.accounts[id];
            if (!account || account.version !== policy.version || wallet.summary.id !== this.walletId ||
                !same(account.settings, settingsOf(policy))) throw new JournalError();
            signal.throwIfAborted();
            let pause = false;
            let event = 'checked';
            try {
                await this.process(wallet, active, book, account);
                account.failures = 0;
            } catch (error) {
                if (error instanceof JournalError) throw error;
                signal.throwIfAborted();
                if (error instanceof UneconomicRefund && account.work?.previous) {
                    finish(account);
                    account.message = '已完成转出，余费不足以经济回收。';
                } else if (error instanceof Wait || error instanceof DailyLimit) {
                    account.message = error.message;
                } else {
                    account.failures++;
                    const unknown = !!account.work?.pending;
                    const reason = error instanceof InputError ? error.message : '';
                    const fee = /费率过高|超出.*预算|费用超出|手续费上限|网络费率|超出授权上限/.test(reason);
                    const temporary = /暂时|网络连接|频繁|稍后|只读同步|未决交易|等待/.test(reason);
                    const blocked = error instanceof Pause || error instanceof AutomaticBlocked;
                    pause = blocked || (!unknown && !fee && !temporary) || account.failures >= 3;
                    account.message = blocked ? error.message : unknown ? '原交易状态待核实，仅允许查链。'
                        : fee ? '费用超限，等待下一轮重新估算。'
                        : temporary ? '平台或节点暂不可用，将退避重查。'
                        : /补足|余额不足|手续费账户/.test(reason) ? '手续费账户异常或余额不足，请人工核对。'
                        : '授权、签名或链上证据核查未通过，请人工复核。';
                    event = pause ? 'paused' : 'delayed';
                    book.warnings.push({ at: Date.now(), scope: id, message: account.message });
                    book.warnings = book.warnings.slice(-200);
                    this.services.alert(account.message);
                }
            }
            signal.throwIfAborted();
            await this.store.auto.commit(book, id, event, this.secrets, signal);
            if (pause) this.drop(id, account.message);
            else active.next = Date.now() + Math.min(60, policy.intervalMinutes * 2 ** account.failures) * minute;
        } catch {
            if (!signal.aborted) this.emergency();
        } finally {
            this.running = false;
        }
    }
}
