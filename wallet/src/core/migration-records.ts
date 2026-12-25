import type { DatabaseSync } from 'node:sqlite';
import { isDeepStrictEqual as same } from 'node:util';
import type { Scope } from '../contracts.js';
import type { AutoBook } from './auto-journal.js';
import { verifySettings } from './auto-policy.js';
import { sponsorLifetime, type EvmStatus } from './evm.js';
import { checkedStatus, evmLegStep, evmState, type EvmArchive } from './evm-journal.js';
import { verifyEvmArchive } from './evm-sign.js';
import { canRefund, checkFundingLink } from './evm-sweeps.js';
import type { LocalReceipt } from './local-scan.js';
import type { LocalBoundary } from './previous-sweep.js';
import { clearMainnet, mainnetDepth } from './mainnet.js';
import { verifyIntent, type Intent } from './sign-request.js';
import { checkedSweepState, custodian, deposits, sweepState, transferBoundary } from './sweep-journal.js';
import { fields, hash, ref, scopeExpiry, timestamp, scopeOrigin, valid, verifyBinding, verifyItem, type Item } from './sync-protocol.js';
import { scopeId, type SyncStore } from './sync-store.js';
import type { SecretStorage } from './sync.js';
import type { TronStatus } from './tron.js';
import { checked, tronState, type TronArchive } from './tron-journal.js';
import { checkTronRecord, verifyTron } from './tron-sign.js';
import { tronOptions } from './tron-sweeps.js';
import type { ChainState, FundingProof, Signed } from './utxo.js';
import { verifySigned } from './utxo-sign.js';
import { InputError, type PublicWallet } from './wallet.js';

export interface MigrationSummary {
    sources: number;
    pairedMethods: string[];
    addresses: number;
    transactions: number;
    pending: number;
    policies: number;
    targets: {
        network: string;
        asset: string;
        methodId: string;
        merchantId: string;
        owner: string;
        origin: string;
        target: string;
        automatic: boolean;
    }[];
}

interface ReceiptSource {
    scope: Scope;
    rows: { item: Item; seen: number }[];
}

interface UtxoArchive extends Intent {
    id: string;
    created: string;
    signed: Signed;
    proofs: FundingProof[];
}

interface Leg<A, S> {
    archive: A & { autoPolicy?: string };
    status: S;
    events: { event: string; details: S; created: string }[];
}

interface Records {
    wallet: string;
    owner: string | null;
    sources: ReceiptSource[];
    utxo: Leg<UtxoArchive, ChainState>[];
    evm: Leg<EvmArchive, EvmStatus>[];
    tron: Leg<TronArchive, TronStatus>[];
    book: AutoBook;
    events: { revision: number; scope: string; digest: string; event: string; at: number }[];
    attempts: { id: string; scope: string; revision: number; archived: number }[];
}

interface Transfer {
    scope: string;
    receipt: string;
    job: string;
    step: string;
    target: string;
    policy: string | undefined;
    sponsorDelegate: string | undefined;
}

function integer(n: number): boolean {
    return Number.isSafeInteger(n) && n >= 0;
}

function units(n: string): boolean {
    return typeof n === 'string' && /^(0|[1-9]\d{0,77})$/.test(n);
}

function verifyBook(wallet: PublicWallet, data: Records, scopes: Map<string, Scope>, transfers: Map<string, Transfer>): void {
    const { book, events, attempts } = data;
    fields(book, ['wallet', 'revision', 'at', 'accounts', 'warnings']);
    valid(book.wallet === wallet.summary.id && integer(book.at) && book.at <= Date.now() + 2000 &&
        book.accounts && typeof book.accounts === 'object' && !Array.isArray(book.accounts) &&
        Array.isArray(book.warnings) && book.warnings.length <= 200 && events.length === book.revision);
    const reserved = new Map<number, string>();
    for (const [index, audit] of events.entries()) {
        fields(audit, ['revision', 'scope', 'digest', 'event', 'at']);
        ref(audit.scope);
        ref(audit.digest);
        valid(audit.revision === index + 1 && integer(audit.at) && Object.hasOwn(book.accounts, audit.scope) &&
            ['reserved','enabled','confirmed','unsigned','checked','paused','delayed','migrated'].includes(audit.event));
        if (audit.event === 'reserved') reserved.set(audit.revision, audit.scope);
    }
    valid(!book.revision ? !Object.keys(book.accounts).length && !book.warnings.length : events.at(-1)?.at === book.at);
    const attemptsById = new Map<string, string>();
    for (const attempt of attempts) {
        fields(attempt, ['id', 'scope', 'revision', 'archived']);
        ref(attempt.id);
        ref(attempt.scope);
        valid(reserved.get(attempt.revision) === attempt.scope && !attemptsById.has(attempt.id) &&
            attempt.archived === Number(transfers.has(attempt.id)) &&
            (!attempt.archived || transfers.get(attempt.id)?.scope === attempt.scope));
        attemptsById.set(attempt.id, attempt.scope);
        reserved.delete(attempt.revision);
    }
    valid(reserved.size === 0);
    for (const [id, entry] of transfers) valid((entry.policy !== undefined) === attemptsById.has(id));
    for (const warning of book.warnings) {
        fields(warning, ['at', 'scope', 'message']);
        ref(warning.scope);
        valid(integer(warning.at) && Object.hasOwn(book.accounts, warning.scope) &&
            typeof warning.message === 'string' && warning.message.length <= 2048);
    }
    for (const [id, account] of Object.entries(book.accounts)) {
        ref(id);
        const scope = scopes.get(id);
        valid(scope && !scope.offline);
        fields(account, ['version','settings','usage','work','checked','lastConfirmed','count','units','failures','message',
            ...(account.waiting === undefined ? [] : ['waiting'])]);
        verifySettings(wallet, scope, account.settings, account.version);
        const { usage, work } = account;
        fields(usage, ['day','amount','cost','funding']);
        valid([account.checked, account.lastConfirmed, account.count, account.failures].every(integer) &&
            typeof account.message === 'string' && account.message.length <= 2048 &&
            typeof usage.day === 'string' && /^\d{4}-\d\d-\d\d$/.test(usage.day) &&
            [account.units, usage.amount, usage.cost, usage.funding].every(units));
        valid((work === null || !!work) && (account.waiting === undefined || Array.isArray(account.waiting)));
        const seen = new Set<string>();
        for (const task of [...(account.waiting ?? []), ...(work ? [work] : [])]) {
            fields(task, ['ref','units','opened','pendingSince','pending','previous','funded','charged','spent','step']);
            ref(task.ref);
            valid(!seen.has(task.ref) && (task === work || (task.pending === null && task.previous !== null)));
            seen.add(task.ref);
            valid(units(task.units) && units(task.spent) && integer(task.opened) && integer(task.pendingSince) &&
                typeof task.funded === 'boolean' && typeof task.charged === 'string' && /^\d{4}-\d\d-\d\d$/.test(task.charged) &&
                ['btc','ltc','eth','activate','create','delegate','delegateBandwidth','fund','token','reclaim','reclaimBandwidth','refund'].includes(task.step));
            for (const key of [task.pending, task.previous]) {
                if (key === null) continue;
                valid(attemptsById.get(key) === id);
                const leg = transfers.get(key);
                if (key === task.pending && !leg) continue; // Crash after reserving the budget but before signing.
                valid(leg && leg.policy === account.version && leg.receipt === task.ref &&
                    leg.target === account.settings.target && leg.sponsorDelegate === account.settings.sponsorDelegate &&
                    (key !== task.pending || leg.step === task.step));
            }
        }
    }
}

function validateLeg<A extends { id: string }, S extends { state: string; confirmations?: number }>(leg: Leg<A, S>, keys: string[],
    check: (s: S) => S, reduce: (prior: S, next: S) => S): S | undefined {
    fields(leg, ['archive', 'status', 'events']);
    const { archive, status, events } = leg;
    if (archive.autoPolicy !== undefined) {
        ref(archive.autoPolicy);
        keys.push('autoPolicy');
    }
    fields(archive, keys);
    ref(archive.id);
    valid(Array.isArray(events) && events.length && same(events[0]?.details, { state: 'unknown' }));
    let current = events[0]!.details;
    let confirmed: S | undefined;
    for (const [index, entry] of events.entries()) {
        fields(entry, ['event','details','created']);
        timestamp(entry.created);
        valid(index === 0 ? entry.event === 'signed' : ['blocked','broadcast','retry','observed','timeout'].includes(entry.event));
        current = reduce(current, check(entry.details));
        if (current.state === 'confirmed' && current.confirmations! > (confirmed?.confirmations ?? 0)) confirmed = current;
    }
    valid(same(status, current));
    return confirmed;
}

// Verify the wallet, ownership, signed transactions, previous-step links and the audit trails before import.
// Never copy a SQLite file or a device-bound ciphertext from another computer.
export function inspectRecords(wallet: PublicWallet, raw: unknown): MigrationSummary {
    return validateRecords(wallet, raw).summary;
}

function validateRecords(wallet: PublicWallet, raw: unknown) {
    fields(raw, ['wallet','owner','sources','utxo','evm','tron','book','events','attempts']);
    const data = raw as unknown as Records;
    if (Buffer.byteLength(JSON.stringify(raw)) > 60 * 1024 * 1024) {
        throw new InputError('本机记录超过 60 MiB，无法完整迁移。请保留原设备和备份。');
    }
    valid(data.wallet === wallet.summary.id &&
        [data.sources, data.utxo, data.evm, data.tron, data.events, data.attempts].every(Array.isArray));
    if (data.owner !== null) {
        valid(wallet.summary.environment === 'mainnet');
        ref(data.owner);
    }
    const scopes = new Map<string, Scope>();
    const targets = new Map<string, MigrationSummary['targets'][number]>();
    const transfers = new Map<string, Transfer>();
    const activeJobs = new Set<string>();
    const latest = new Map<string, string>();
    const localRows = new Map<string, Map<string, Item>>();
    const localProofs = new Map<string, { scope: string; receipt: LocalReceipt }>();
    const claimed = new Map<string, string>();
    const rounds = new Map<string, { job: string; deposits: string; boundary?: LocalBoundary }>();
    // A late conflict must not erase a later signed round during recovery. Its
    // current status will still block any fresh signatures after import.
    const transferred = new Set<string>();
    const conflicts = new Set<string>();
    function round({ archive: a, status }: Leg<EvmArchive, EvmStatus> | Leg<TronArchive, TronStatus>,
        confirmed: EvmStatus | TronStatus | undefined): void {
        const { intent, job } = a;
        const source = intent.scope.binding.network + ':' + intent.item.address;
        const saved = rounds.get(source);
        const data = deposits(intent);
        if (a.id === job) {
            valid((!saved || saved.boundary) && same(saved?.boundary, intent.previousSweep));
            if (saved && !conflicts.has(saved.job)) activeJobs.delete(saved.job);
            rounds.set(source, { job, deposits: data });
        } else valid(saved?.job === job && saved.deposits === data);

        if (status.state === 'conflict') conflicts.add(job);
        const step = 'step' in intent ? intent.step : intent.tx.step;
        if (step !== 'eth' && step !== 'token') return;
        if (!confirmed || confirmed.confirmations! < Math.max(intent.minimum, mainnetDepth(intent.scope.binding.network))) return;
        const current = rounds.get(source)!;
        valid(!current.boundary);
        current.boundary = transferBoundary(JSON.parse(data), a.signed.txid, confirmed,
            'step' in intent && intent.step === 'eth' ? intent.nonce : undefined);
        transferred.add(job);
    }
    let addresses = 0;
    function remember(scope: Scope): void {
        fields(scope, ['id', 'origin', 'binding', 'offline', 'timestamp']);
        scopeExpiry(scope);
        const b = verifyBinding(wallet, scope.binding, scope.origin);
        valid(typeof scope.offline === 'boolean' && scope.id === scopeId(wallet, scopeOrigin(scope), b, scope.offline));
        // The owner pin belongs to the paired device and survives removal of its last source.
        if (scope.origin === 'local') valid(custodian(scope) !== data.owner);
        else if (!scope.offline && wallet.summary.environment === 'mainnet') valid(custodian(scope) === data.owner);
        scopes.set(scope.id, scope);
    }
    // A fresh scan cannot rediscover spent outputs or a transferred token balance. Recover only
    // evidence from verified signed jobs, never a current balance, pairing credential or grant.
    function recover(scope: Scope, { item, minimum, proofs }: LocalReceipt, job: string): void {
        const keyOf = (e: Item['evidence'][number]) => e.tx_hash.toLowerCase().replace(/^0x/, '') + ':' + e.position;
        for (const e of item.evidence) {
            const event = scope.binding.network + ':' + keyOf(e);
            valid(!claimed.has(event) || claimed.get(event) === job);
            claimed.set(event, job);
        }
        const rows = localRows.get(scope.id);
        if (!rows) return; // A deleted source must not be re-enrolled by migration.
        const row = rows.get(item.ref);
        valid(row && row.address === item.address && row.index === item.index && row.request_ref === item.request_ref &&
            minimum >= Math.max(3, mainnetDepth(scope.binding.network)) && minimum <= 100000);
        if (!same({ ...item, version: row.version }, row)) {
            // Only the current snapshot is restored into the address cache.
            // A completed, superseded round remains in its sealed journal.
            valid(transferred.has(job) && !row.evidence.some(e => item.evidence.some(prior => keyOf(prior) === keyOf(e))));
            return;
        }
        const key = scope.id + ':' + item.ref;
        const saved = localProofs.get(key);
        const receipt = { item: row, minimum, proofs };
        valid(!saved || same(saved.receipt, receipt));
        localProofs.set(key, { scope: scope.id, receipt });
    }
    function target(scope: Scope, destination: string, automatic: boolean): void {
        const b = scope.binding;
        targets.set(scope.id + ':' + destination, { network: b.network, asset: b.asset, methodId: b.method_id,
            merchantId: b.merchant_id, owner: b.owner, origin: scope.origin, target: destination, automatic });
    }
    function transfer(scope: Scope, id: string, destination: string, job: string, receipt: string, pending: boolean,
        step: string, policy: string | undefined, parent?: string | null, sponsorDelegate?: string): void {
        remember(scope);
        valid(!scope.offline && !transfers.has(id));
        ref(job);
        const previous = latest.get(job);
        if (id === job) valid(!previous && (parent === undefined || parent === null) && !['refund','reclaim','reclaimBandwidth'].includes(step));
        else {
            const prior = previous && transfers.get(previous);
            valid(prior && !prior.sponsorDelegate && !sponsorDelegate &&
                prior.scope === scope.id && prior.receipt === receipt && prior.target === destination);
            if (parent !== undefined) valid(previous === parent);
            else valid((prior.step === 'fund' && step === 'token') || (prior.step === 'token' && step === 'refund'));
        }
        latest.set(job, id);
        transfers.set(id, { scope: scope.id, receipt, job, step, target: destination, policy, sponsorDelegate });
        if (pending) activeJobs.add(job);
        else activeJobs.delete(job);
        target(scope, destination, false);
    }
    for (const source of data.sources) {
        fields(source, ['scope', 'rows']);
        const { scope, rows } = source;
        valid(Array.isArray(rows) && !scopes.has(scope.id));
        remember(scope);
        const indexes = new Set<number>();
        const refs = new Map<string, Item>();
        if (scope.origin === 'local') localRows.set(scope.id, refs);
        for (const row of rows) {
            fields(row, ['item', 'seen']);
            const item = verifyItem(wallet, scope.binding, row.item);
            valid(!indexes.has(item.index) && !refs.has(item.ref) && [0,1].includes(row.seen));
            indexes.add(item.index);
            refs.set(item.ref, item);
            addresses++;
        }
    }
    for (const leg of data.utxo) {
        const confirmed = validateLeg(leg, ['id','scope','items','spend','signed','created','proofs'], checkedSweepState, sweepState);
        const a = leg.archive;
        timestamp(a.created);
        fields(a.spend, ['branch', 'inputs', 'target', 'rate', 'maxRate', 'maxFee']);
        fields(a.signed, ['txid', 'raw', 'total', 'fee', 'output', 'vsize']);
        valid(Array.isArray(a.proofs) && a.proofs.length === a.spend.inputs.length);
        for (const [index, proof] of a.proofs.entries()) {
            const input = a.spend.inputs[index]!;
            fields(input, ['txid', 'vout', 'units', 'address', 'index', 'raw']);
            fields(proof, ['txid', 'vout', 'height', 'blockHash', 'minimum']);
            ref(proof.blockHash);
            valid(proof.txid === input.txid && proof.vout === input.vout && integer(proof.height) && integer(proof.minimum));
        }
        verifyIntent(wallet, a);
        verifySigned(a.spend, a.signed);
        if (confirmed && confirmed.confirmations! >= mainnetDepth(a.scope.binding.network)) transferred.add(a.id);
        if (a.scope.origin === 'local') {
            for (const item of a.items) {
                const minimum = a.proofs[0]!.minimum;
                const proofs = item.evidence.map(({ tx_hash, position }) => {
                    const proof = a.proofs.find(p => p.txid === tx_hash && 'vout:' + p.vout === position);
                    valid(proof && proof.minimum === minimum && proof.height > 0);
                    return { tx_hash, position, height: proof.height, block_hash: proof.blockHash };
                });
                recover(a.scope, { item, minimum, proofs }, a.id);
            }
        }
        transfer(a.scope, a.id, a.spend.target, a.id, a.items[0]!.ref, leg.status.state !== 'confirmed',
            a.scope.binding.asset.toLowerCase(), a.autoPolicy);
    }
    const funding = new Map<string, { archive: EvmArchive; status: EvmStatus; confirmedAt: number }>();
    for (const leg of data.evm) {
        const confirmed = validateLeg(leg, ['id','job','created','intent','signed'], checkedStatus, evmState);
        const a = leg.archive;
        timestamp(a.created);
        verifyEvmArchive(wallet, a.intent, a.signed);
        if (a.intent.sponsor) {
            const ttl = a.intent.sponsor.deadline - Math.floor(Date.parse(a.created) / 1000);
            valid(a.job === a.id && ttl > 0 && ttl <= sponsorLifetime);
        }
        const topUp = evmLegStep(a.intent) === 'topup';
        const prior = funding.get(a.job);
        if (topUp || (prior && a.intent.step === 'token' && prior.archive.intent.allowTopUp)) {
            valid(prior);
            checkFundingLink(prior.archive, prior.status, a, prior.confirmedAt);
        }
        if (a.intent.step === 'fund' && confirmed) {
            const first = leg.events.find(event => event.event === 'observed' && event.details.state === 'confirmed');
            valid(first);
            funding.set(a.job, { archive: a, status: confirmed, confirmedAt: Date.parse(first.created) });
        }
        round(leg, confirmed);
        transfer(a.intent.scope, a.id, a.intent.target, a.job, a.intent.item.ref,
            leg.status.state !== 'confirmed' || a.intent.step === 'fund' || canRefund({ ...a, status: leg.status }),
            a.intent.step, a.autoPolicy, topUp ? prior!.archive.id : undefined, a.intent.sponsor?.delegate);
    }
    for (const leg of data.tron) {
        const confirmed = validateLeg(leg, ['id','job','parent','intent','signed'], checked, tronState);
        const a = leg.archive;
        fields(a.intent, ['scope','item','proofs','minimum','genesis','target','feeAddress','contract','transferred','cleanup',
            'maxCost','maxFunding','maxDelegate','spent','funded','delegated','didFund','didDelegate','didActivate','didReclaim',
            'didRefund','initialSun','tokenFee','snapshot','tx','energyBudget','bandwidth','cost',
            ...['maxBandwidth','allowCreate','waitForResources','delegatedBandwidth','didDelegateBandwidth','didReclaimBandwidth']
                .filter(key => Object.hasOwn(a.intent, key)),
            ...(a.intent.previousSweep ? ['previousSweep'] : [])]);
        checkTronRecord(wallet, a.intent);
        verifyTron(a.intent, a.signed);
        round(leg, confirmed);
        const options = tronOptions({ ...a, status: leg.status }, true);
        transfer(a.intent.scope, a.id, a.intent.target, a.job, a.intent.item.ref,
            leg.status.state !== 'confirmed' || options.next || options.cleanup,
            a.intent.tx.step, a.autoPolicy, a.parent);
    }
    // A funding leg can be superseded only after its later token leg was confirmed.
    for (const { archive: { intent, job } } of [...data.evm, ...data.tron]) recover(intent.scope, intent, job);
    verifyBook(wallet, data, scopes, transfers);
    for (const [id, account] of Object.entries(data.book.accounts)) {
        target(scopes.get(id)!, account.settings.target, true);
        const work = account.work;
        if (work) activeJobs.add(transfers.get(work.pending ?? '')?.job ?? transfers.get(work.previous ?? '')?.job ?? id);
        for (const task of account.waiting ?? []) activeJobs.add(transfers.get(task.previous!)!.job);
    }
    const pairedMethods = [...new Set([...scopes.values()]
        .filter(s => !s.offline && s.origin !== 'local' && s.binding.environment === 'mainnet' && s.timestamp === null)
        .map(s => s.binding.method_id))].sort();
    const summary = { sources: data.sources.length, pairedMethods, addresses, transactions: transfers.size, pending: activeJobs.size,
        policies: Object.keys(data.book.accounts).length, targets: [...targets.values()] };
    return { summary, localProofs };
}

type Family = 'sweep' | 'evm' | 'tron';

function eventsFor<S>(db: DatabaseSync, family: Family, id: string): Leg<unknown, S>['events'] {
    const key = family === 'sweep' ? 'job' : 'leg';
    return db.prepare(`SELECT event,details,created FROM ${family}_events WHERE ${key}=? ORDER BY rowid`).all(id)
        .map(row => ({ event: String(row.event), details: JSON.parse(String(row.details)), created: String(row.created) }));
}

// Only open archives referenced by this wallet. Take the final snapshot synchronously and fail
// if the device, journal membership or a sealed payload changed while the keychain was running.
export async function exportRecords(db: DatabaseSync, store: SyncStore, wallet: PublicWallet,
    secrets: SecretStorage): Promise<unknown> {
    const id = wallet.summary.id;
    const book: AutoBook = db.prepare('SELECT 1 FROM auto_books WHERE wallet=?').get(id)
        ? await store.auto.read(id, secrets)
        : { wallet: id, revision: 0, at: Date.now(), accounts: {}, warnings: [] };
    const opened = new Map<string, { sealed: Buffer; archive: unknown }>();
    for (const journal of [store.journal, store.evm, store.tron]) {
        for (const key of journal.ids(id)) {
            const { sealed } = journal.read(id, key);
            valid(!opened.has(key) && await secrets.available());
            const archive: unknown = JSON.parse(await secrets.unseal(sealed));
            opened.set(key, { sealed, archive });
        }
    }
    function retrieve<A extends { id: string }>(key: string, sealed: Buffer): A {
        const prior = opened.get(key);
        valid(prior && prior.sealed.equals(sealed));
        const archive = prior.archive as A;
        valid(archive.id === key);
        opened.delete(key);
        return archive;
    }
    db.exec('BEGIN');
    try {
        store.auto.assertCurrent(book);
        store.evm.revocations.ensureSettled(id);
        const sources = store.sources(wallet).reverse().map(scope => ({
            scope, rows: db.prepare('SELECT ref,idx,item,seen FROM addresses WHERE scope=? ORDER BY rowid').all(scope.id)
                .map(row => {
                    const item: Item = JSON.parse(String(row.item));
                    valid(row.ref === item.ref && row.idx === item.index);
                    return { item, seen: Number(row.seen) };
                })
        }));
        const owner = db.prepare('SELECT owner FROM mainnet_devices WHERE wallet=?').get(id)?.owner ??
            db.prepare('SELECT owner FROM wallet_imports WHERE wallet=?').get(id)?.owner ?? null;
        const data: Records = {
            wallet: id, owner: owner === null ? null : String(owner), book, sources,
            utxo: store.journal.ids(id).reverse().map(key => {
                const row = store.journal.read(id, key);
                const archive = retrieve<UtxoArchive>(key, row.sealed);
                valid(row.txid === archive.signed.txid && row.scope === archive.scope.id &&
                    row.owner === custodian(archive.scope) && row.destination === hash(archive.spend.target));
                const locks = db.prepare('SELECT network,txid,vout FROM sweep_inputs WHERE job=? AND expires IS NULL').all(key);
                valid(locks.length === archive.spend.inputs.length && archive.spend.inputs.every(input =>
                    locks.some(lock => lock.network === archive.scope.binding.network && lock.txid === input.txid &&
                        lock.vout === input.vout)));
                const events = eventsFor<ChainState>(db, 'sweep', key);
                valid(row.updated === events.at(-1)?.created);
                return { archive, status: row.state, events };
            }),
            evm: store.evm.ids(id).reverse().map(key => {
                const original = retrieve<EvmArchive>(key, store.evm.read(id, key).sealed);
                const status = store.evm.verify(id, original);
                // The completed revocation and its RPC credentials stay on the original computer.
                const { cleanup, ...archive } = original;
                return { archive, status, events: eventsFor(db, 'evm', key) };
            }),
            tron: store.tron.ids(id).reverse().map(key => {
                const archive = retrieve<TronArchive>(key, store.tron.read(id, key).sealed);
                return { archive, status: store.tron.verify(id, archive), events: eventsFor(db, 'tron', key) };
            }),
            events: db.prepare('SELECT revision,scope,digest,event,at FROM auto_events WHERE wallet=? ORDER BY revision')
                .all(id) as unknown as Records['events'],
            attempts: db.prepare('SELECT id,scope,revision,archived FROM auto_attempts WHERE wallet=? ORDER BY revision')
                .all(id) as unknown as Records['attempts']
        };
        valid(opened.size === 0);
        inspectRecords(wallet, data);
        db.exec('COMMIT');
        return data;
    } catch (error) {
        db.exec('ROLLBACK');
        throw error;
    }
}

export function assertDestination(db: DatabaseSync, wallet: PublicWallet): void {
    for (const table of ['wallet_imports','mainnet_devices','scopes','sweep_jobs','evm_jobs','evm_revoke_batches','tron_jobs','tron_stakes',
        'auto_books','auto_events','auto_attempts']) {
        if (db.prepare(`SELECT 1 FROM ${table} WHERE wallet=? LIMIT 1`).get(wallet.summary.id)) {
            throw new InputError('当前电脑已有此钱包的记录，不能覆盖。请在未配置该钱包的新设备恢复。');
        }
    }
}

async function reseal(secrets: SecretStorage, payload: unknown): Promise<Buffer> {
    valid(await secrets.available());
    const sealed = await secrets.seal(JSON.stringify(payload));
    valid(sealed.length && same(JSON.parse(await secrets.unseal(sealed)), payload));
    return sealed;
}

export async function importRecords(db: DatabaseSync, store: SyncStore, wallet: PublicWallet, raw: unknown,
    secrets: SecretStorage, active: () => boolean): Promise<void> {
    assertDestination(db, wallet);
    const data = structuredClone(raw) as Records;
    const { localProofs } = validateRecords(wallet, data);
    const { wallet: id, book } = data;
    const archives = new Map<string, Buffer>();
    for (const { archive } of [...data.utxo, ...data.evm, ...data.tron]) {
        archives.set(archive.id, await reseal(secrets, archive));
    }
    // Retain prior digests as audit history. A new revision binds the checkpoint to this computer.
    const next = { ...book, revision: book.revision + 1, at: Date.now() };
    const checkpoint = book.revision ? await reseal(secrets, { book: next, digest: hash(JSON.stringify(next)) }) : null;
    if (!active()) throw new InputError('恢复已取消。');
    db.exec('BEGIN IMMEDIATE');
    try {
        assertDestination(db, wallet);
        db.prepare('INSERT INTO wallet_imports(wallet,owner) VALUES(?,?)').run(id, data.owner);
        const source = db.prepare('INSERT INTO scopes(id,wallet,scope) VALUES(?,?,?)');
        const address = db.prepare('INSERT INTO addresses(scope,ref,idx,item,seen,priority,stale) VALUES(?,?,?,?,?,1,1)');
        for (const { scope, rows } of data.sources) {
            const restored = scope.offline || scope.origin === 'local' ? scope : { ...scope, timestamp: new Date(0).toISOString() };
            source.run(scope.id, id, JSON.stringify(restored));
            for (const { item, seen } of rows) address.run(scope.id, item.ref, item.index, JSON.stringify(item), seen);
        }
        // Leave the cursor unset until this device has scanned the entire local range.
        const proof = db.prepare('INSERT INTO local_proofs(scope,ref,proof) VALUES(?,?,?)');
        for (const { scope, receipt: { item, minimum, proofs } } of localProofs.values()) {
            proof.run(scope, item.ref, JSON.stringify({ minimum, proofs }));
        }
        // auto_attempts has cross-table triggers on the three journals. Never update a pre-existing attempt.
        const prior = db.prepare('SELECT 1 FROM auto_attempts WHERE id=?');
        const mark = db.prepare('INSERT INTO imported_transfers(id,wallet) VALUES(?,?)');
        for (const key of archives.keys()) {
            valid(!prior.get(key));
            mark.run(key, id);
        }
        function audit<S>(family: Family, leg: Leg<{ id: string }, S>): void {
            const column = family === 'sweep' ? 'job' : 'leg';
            const insert = db.prepare(`INSERT INTO ${family}_events(${column},event,details,created) VALUES(?,?,?,?)`);
            for (const entry of leg.events) {
                insert.run(leg.archive.id, entry.event, JSON.stringify(entry.details), entry.created);
            }
        }
        for (const leg of data.utxo) {
            const { id: key, spend, scope, signed } = leg.archive;
            store.journal.checkArchive(id, scope, spend);
            const network = scope.binding.network;
            db.prepare(`INSERT INTO sweep_jobs(id,wallet,scope,owner,network,destination,txid,sealed,state,updated)
                VALUES(?,?,?,?,?,?,?,?,?,?)`).run(key, id, scope.id, custodian(scope), network, hash(spend.target),
                signed.txid, archives.get(key)!, JSON.stringify(leg.status), leg.events.at(-1)!.created);
            const lock = db.prepare('INSERT INTO sweep_inputs(network,txid,vout,job,expires,source,units) VALUES(?,?,?,?,NULL,?,?)');
            for (const input of spend.inputs) lock.run(network, input.txid, input.vout, key, hash(input.address), input.units);
            audit('sweep', leg);
        }
        for (const leg of data.evm) {
            const { id: key, job, intent, signed } = leg.archive;
            const { scope, item, from, nonce } = intent;
            if (job === key) {
                const { owner, source, destination, payer } = store.evm.checkRoles(id, intent);
                db.prepare('INSERT INTO evm_jobs(id,wallet,owner,scope,receipt,source,target,payer,deposits) VALUES(?,?,?,?,?,?,?,?,?)')
                    .run(job, id, owner, scope.id, item.ref, source, destination, payer, deposits(intent));
            }
            db.prepare('INSERT INTO evm_legs(id,job,step,sender,nonce,txid,sealed,status) VALUES(?,?,?,?,?,?,?,?)')
                .run(key, job, evmLegStep(intent), hash(from.toLowerCase()), nonce, signed.txid, archives.get(key)!, JSON.stringify(leg.status));
            audit('evm', leg);
        }
        for (const leg of data.tron) {
            const { id: key, job, parent, intent, signed } = leg.archive;
            const { scope, item, tx } = intent;
            if (job === key) {
                const { owner, source, target, payer } = store.tron.checkRoles(id, intent);
                db.prepare('INSERT INTO tron_jobs(id,wallet,owner,scope,receipt,source,target,payer,deposits) VALUES(?,?,?,?,?,?,?,?,?)')
                    .run(job, id, owner, scope.id, item.ref, source, target, payer, deposits(intent));
            }
            db.prepare('INSERT INTO tron_legs(id,job,parent,sender,step,txid,expires,sealed,status) VALUES(?,?,?,?,?,?,?,?,?)')
                .run(key, job, parent, hash(tx.from), tx.step, signed.txid, tx.expiration, archives.get(key)!, JSON.stringify(leg.status));
            audit('tron', leg);
        }
        if (checkpoint) {
            db.prepare('INSERT INTO auto_books(wallet,revision,sealed) VALUES(?,?,?)').run(id, next.revision, checkpoint);
            const event = db.prepare('INSERT INTO auto_events(wallet,revision,digest,scope,event,at) VALUES(?,?,?,?,?,?)');
            for (const row of data.events) event.run(id, row.revision, row.digest, row.scope, row.event, row.at);
            event.run(id, next.revision, hash(checkpoint.toString('base64')), data.events.at(-1)!.scope, 'migrated', next.at);
            const attempt = db.prepare('INSERT INTO auto_attempts(id,wallet,scope,revision,archived) VALUES(?,?,?,?,?)');
            for (const row of data.attempts) attempt.run(row.id, id, row.scope, row.revision, row.archived);
        }
        db.exec('COMMIT');
    } catch (error) {
        db.exec('ROLLBACK');
        throw error;
    }
    for (const { scope } of data.sources) clearMainnet(scope.id);
}
