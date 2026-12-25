import { DatabaseSync } from 'node:sqlite';
import { isDeepStrictEqual } from 'node:util';
import type { AddressPage, Scope } from '../contracts.js';
import { SweepReports } from './sweep-reports.js';
import { WalletDashboard } from './dashboard.js';
import { AwaitingConfirmations } from './sweep-errors.js';
import type { LocalBoundary, LocalReceipt } from './local-scan.js';
import type { BalanceObservation } from './balances.js';
import { fields, hash, pairingCurrent, ref, scopeExpiry, scopeOrigin, sweepEligible, timestamp, trustedOrigin, valid, verifyBinding, verifyItem, type Binding, type Item } from './sync-protocol.js';
import { InputError, type PublicWallet } from './wallet.js';
import { checkedSweepState, custodian, SweepJournal, type ReceiptHistory } from './sweep-journal.js';
import { clearMainnet } from './mainnet.js';
import { checkedStatus, EvmJournal } from './evm-journal.js';
import { checked as checkedTron, TronJournal } from './tron-journal.js';
import { StakeJournal } from './tron-stake-journal.js';
import { AutoJournal } from './auto-journal.js';
import { assertDestination, exportRecords, importRecords, inspectRecords, type MigrationSummary } from './migration-records.js';
import type { SecretStorage } from './sync.js';

export function scopeId(wallet: PublicWallet, origin: string, b: Binding, offline: boolean): string {
    return scopeDigest(wallet.summary.id, origin, b, offline);
}

function scopeDigest(wallet: string, origin: string, b: Binding, offline: boolean): string {
    valid(!offline || b.merchant_id !== 'channel');
    return hash(JSON.stringify([wallet, origin, offline, b.environment, b.owner, b.merchant_id, b.method_id,
        b.ref, b.version, b.network, b.asset, b.source_fingerprint, b.path, b.script, b.contract_address]));
}

function checkScope(wallet: PublicWallet, scope: Scope): void {
    scopeExpiry(scope);
    valid(scope.id === scopeId(wallet, scope.origin, scope.binding, scope.offline));
}

type Deposit = Item['evidence'][number];

export function depositKey(event: Deposit): string {
    return event.tx_hash.toLowerCase().replace(/^0x/, '') + ':' + event.position;
}

// Preserve the full platform snapshot; only the unspent positions belong to this transfer.
function remaining(item: Item, history: ReceiptHistory): Item['evidence'] {
    if (!history.consumed.length) return item.evidence;
    const spent = new Map(history.consumed.map(event => [depositKey(event), event.units]));
    return item.evidence.filter(event => {
        const units = spent.get(depositKey(event));
        if (units !== undefined && units !== event.units) throw new InputError('原来款的链上金额发生变化，请核对归集记录。');
        return units === undefined;
    });
}

const pageSize = 20;
const freshFor = 15 * 60_000;
const dashboardItems = `(json_array_length(item,'$.evidence')>0 OR json_extract(item,'$.review')=1
    OR json_extract(item,'$.status') IN ('pending','sweep_pending','unsupported'))`;

/** Credentials and signed transactions are sealed separately from public reconciliation data. */
export class SyncStore {
    private db: DatabaseSync;
    readonly dashboard: WalletDashboard;
    readonly reports: SweepReports;
    readonly journal: SweepJournal;
    readonly evm: EvmJournal;
    readonly tron: TronJournal;
    readonly stake: StakeJournal;
    readonly auto: AutoJournal;

    constructor(path: string) {
        this.db = new DatabaseSync(path);
        this.db.exec(`
            PRAGMA foreign_keys = ON;
            PRAGMA secure_delete = ON;
            CREATE TABLE IF NOT EXISTS wallet_profiles (
                wallet TEXT PRIMARY KEY, sealed BLOB NOT NULL
            );
            CREATE TABLE IF NOT EXISTS update_handoff (
                id INTEGER PRIMARY KEY CHECK(id=1), expected TEXT NOT NULL
            );
            CREATE TABLE IF NOT EXISTS mainnet_devices (
                wallet TEXT PRIMARY KEY, owner TEXT NOT NULL, sealed BLOB NOT NULL
            );
            CREATE TABLE IF NOT EXISTS network_nodes (
                wallet TEXT NOT NULL, network TEXT NOT NULL, sealed BLOB NOT NULL, PRIMARY KEY(wallet, network)
            );
            CREATE TABLE IF NOT EXISTS wallet_imports (
                wallet TEXT PRIMARY KEY, owner TEXT
            );
            CREATE TABLE IF NOT EXISTS imported_transfers (
                id TEXT PRIMARY KEY, wallet TEXT NOT NULL REFERENCES wallet_imports(wallet)
            );
            CREATE TABLE IF NOT EXISTS scopes (
                id TEXT PRIMARY KEY, wallet TEXT NOT NULL, scope TEXT NOT NULL, sealed BLOB,
                cursor TEXT, more INTEGER NOT NULL DEFAULT 0
            );
            CREATE TABLE IF NOT EXISTS addresses (
                scope TEXT NOT NULL REFERENCES scopes(id) ON DELETE CASCADE,
                ref TEXT NOT NULL, idx INTEGER NOT NULL, item TEXT NOT NULL, seen INTEGER NOT NULL DEFAULT 1,
                priority INTEGER NOT NULL, attempted INTEGER NOT NULL DEFAULT 0,
                balance TEXT, observed TEXT, stale INTEGER NOT NULL DEFAULT 0,
                PRIMARY KEY(scope, ref), UNIQUE(scope, idx)
            );
            CREATE TABLE IF NOT EXISTS local_proofs (
                scope TEXT NOT NULL REFERENCES scopes(id) ON DELETE CASCADE,
                ref TEXT NOT NULL, proof TEXT NOT NULL, PRIMARY KEY(scope, ref)
            );
            CREATE INDEX IF NOT EXISTS history ON addresses(scope, seen, attempted, idx);
            CREATE INDEX IF NOT EXISTS address_lookup ON addresses(json_extract(item,'$.address'));
            CREATE INDEX IF NOT EXISTS address_observations ON addresses(scope, seen, observed);
            CREATE INDEX IF NOT EXISTS address_priority ON addresses(scope, seen, priority DESC, attempted, idx);
            CREATE INDEX IF NOT EXISTS address_reviews ON addresses(scope)
                WHERE seen=1 AND json_type(item,'$.review') IS NOT 'false';
            CREATE INDEX IF NOT EXISTS address_credits ON addresses(scope, idx)
                WHERE seen=1 AND json_extract(item,'$.credited')=1;
            CREATE INDEX IF NOT EXISTS address_dashboard ON addresses(scope, idx)
                WHERE seen=1 AND ${dashboardItems};
        `);
        if (!this.db.prepare('PRAGMA table_info(scopes)').all().some(column => column.name === 'synced_at')) {
            this.db.exec('ALTER TABLE scopes ADD COLUMN synced_at INTEGER NOT NULL DEFAULT 0');
        }
        if (!this.db.prepare('PRAGMA table_info(local_proofs)').all().some(column => column.name === 'observation')) {
            this.db.exec('ALTER TABLE local_proofs ADD COLUMN observation TEXT');
        }
        this.dashboard = new WalletDashboard(this.db);
        this.journal = new SweepJournal(this.db);
        this.evm = new EvmJournal(this.db);
        this.tron = new TronJournal(this.db);
        this.stake = new StakeJournal(this.db);
        this.auto = new AutoJournal(this.db);
        this.reports = new SweepReports(this.db);
    }

    close(): void {
        this.dashboard.clear();
        this.db.close();
    }

    profile(wallet: string): Buffer | null {
        const row = this.db.prepare('SELECT sealed FROM wallet_profiles WHERE wallet=?').get(wallet);
        if (!row) return null;
        valid(row.sealed instanceof Uint8Array);
        return Buffer.from(row.sealed);
    }

    saveProfile(wallet: string, sealed: Buffer): void {
        this.db.prepare('INSERT OR REPLACE INTO wallet_profiles(wallet,sealed) VALUES(?,?)').run(wallet, sealed);
    }

    // Device-local preferences stay separate from payment configuration, migration and approved policies.
    networkNodes(wallet: string): { network: string; sealed: Buffer }[] {
        const rows = this.db.prepare('SELECT network,sealed FROM network_nodes WHERE wallet=?').all(wallet);
        return rows.flatMap(({ network, sealed }) => typeof network === 'string' && sealed instanceof Uint8Array
            ? [{ network, sealed: Buffer.from(sealed) }] : []);
    }

    saveNetwork(wallet: string, network: string, sealed: Buffer | null): void {
        if (sealed === null) {
            this.db.prepare('DELETE FROM network_nodes WHERE wallet=? AND network=?').run(wallet, network);
            return;
        }
        this.db.prepare('INSERT OR REPLACE INTO network_nodes(wallet,network,sealed) VALUES(?,?,?)').run(wallet, network, sealed);
    }

    // A non-authoritative receipt for reporting the result after restart. Never an install request.
    markUpdate(version: string): void {
        this.db.prepare('INSERT OR REPLACE INTO update_handoff(id,expected) VALUES(1,?)').run(version);
    }

    takeUpdate(): string | undefined {
        const row = this.db.prepare('DELETE FROM update_handoff WHERE id=1 RETURNING expected').get();
        return row ? String(row.expected) : undefined;
    }

    // Bind the site to the ID inside the sealed device record before sending any signed read.
    // Offline manifests and imported history contain no live credential.
    async *updateDevices(secrets: SecretStorage, signal: AbortSignal, environment?: Binding['environment']) {
        const rows = this.db.prepare('SELECT id,wallet,scope,sealed FROM scopes WHERE sealed IS NOT NULL ORDER BY rowid DESC').all();
        let available = false;
        for (const row of rows) {
            signal.throwIfAborted();
            const scope: Scope = JSON.parse(String(row.scope));
            // Older installations may have both environments in the same local database.
            if (environment && scope.binding.environment !== environment) continue;
            if (!pairingCurrent(scope)) continue;
            const origin = trustedOrigin(scope.origin);
            valid(origin === scope.origin && scope.id === row.id && row.sealed instanceof Uint8Array &&
                scopeDigest(String(row.wallet), origin, scope.binding, false) === row.id);
            if (!available) {
                valid(await secrets.available());
                signal.throwIfAborted();
                available = true;
            }
            const device = JSON.parse(await secrets.unseal(Buffer.from(row.sealed)));
            signal.throwIfAborted();
            fields(device, ['id', 'key', 'token', 'expires']);
            ref(device.token);
            valid(device.id === scope.id && device.expires === scope.timestamp && typeof device.key === 'string');
            yield { origin, key: device.key, token: device.token };
        }
    }

    // Check all signed transactions on this installation, including manual work and forgotten sources.
    waitingForSettlement(): boolean {
        if (this.stake.hasPending() || this.evm.revocations.hasPending()) return true;
        for (const row of this.db.prepare('SELECT state FROM sweep_jobs').iterate()) {
            if (checkedSweepState(JSON.parse(String(row.state))).state !== 'confirmed') return true;
        }
        for (const row of this.db.prepare('SELECT status FROM evm_legs').iterate()) {
            if (!['confirmed', 'failed'].includes(checkedStatus(JSON.parse(String(row.status))).state)) return true;
        }
        for (const row of this.db.prepare('SELECT status FROM tron_legs').iterate()) {
            if (!['confirmed', 'failed', 'expired'].includes(checkedTron(JSON.parse(String(row.status))).state)) return true;
        }
        return false;
    }

    exportMigration(wallet: PublicWallet, secrets: SecretStorage): Promise<unknown> {
        this.stake.ensureSettled(wallet.summary.id);
        this.evm.revocations.ensureSettled(wallet.summary.id);
        return exportRecords(this.db, this, wallet, secrets);
    }

    inspectMigration(wallet: PublicWallet, raw: unknown): MigrationSummary {
        return inspectRecords(wallet, raw);
    }

    assertMigrationDestination(wallet: PublicWallet): void {
        assertDestination(this.db, wallet);
    }

    importMigration(wallet: PublicWallet, raw: unknown, secrets: SecretStorage, active: () => boolean = () => true): Promise<void> {
        return importRecords(this.db, this, wallet, raw, secrets, active);
    }

    importedTransfer(id: string): boolean {
        return !!this.db.prepare('SELECT 1 FROM imported_transfers WHERE id=?').get(id);
    }

    visible(scope: Scope, reference: string): boolean {
        return !!this.db.prepare('SELECT 1 FROM addresses WHERE scope=? AND ref=? AND seen=1').get(scope.id, reference);
    }

    snapshot(wallet: PublicWallet, scope: Scope, refs: string[]): Item[] {
        const { scope: current, sealed, cursor, more } = this.load(wallet, scope.id);
        valid((sealed || scope.origin === 'local') && !scope.offline && isDeepStrictEqual(scope, current));
        if (!cursor || more) throw new InputError('请先完成本轮地址扫描或同步。');
        const find = this.db.prepare('SELECT ref,idx,item FROM addresses WHERE scope=? AND ref=? AND seen=1');
        return refs.map(reference => {
            const entry = find.get(scope.id, reference);
            valid(entry);
            return this.item(wallet, scope, entry);
        });
    }

    conflictingOwner(wallet: PublicWallet, scope: Scope): boolean {
        return scope.origin !== 'local' && this.sources(wallet).some(s =>
            !s.offline && s.origin !== 'local' && custodian(s) !== custodian(scope));
    }

    isOrderAddress(target: string): boolean {
        return !!this.db.prepare("SELECT 1 FROM addresses WHERE json_extract(item,'$.address')=? LIMIT 1").get(target);
    }

    history(wallet: PublicWallet, scope: Scope, address: string): ReceiptHistory {
        const { network } = scope.binding;
        const journal = network.startsWith('ethereum-') ? this.evm : network.startsWith('tron-') ? this.tron : this.journal;
        return journal.history(wallet.summary.id, scope, address);
    }

    boundary(wallet: PublicWallet, scope: Scope, address: string): LocalBoundary | undefined {
        const { last } = this.history(wallet, scope, address);
        if (!last) return;
        const { id, fee, ...boundary } = last;
        return boundary;
    }

    private receipt(wallet: PublicWallet, scope: Scope, item: Item) {
        if (scope.offline) return { item, reserved: false, repeat: false, fresh: item.evidence };
        const history = this.history(wallet, scope, item.address);
        const fresh = remaining(item, history);
        const repeat = !!history.last && fresh.length > 0;
        // After the transfer a fee refund or resource reclaim still needs the preceding receipt.
        const prior = history.last?.consumed;
        const evidence = fresh.length ? fresh : prior ?
            item.evidence.filter(e => prior.includes(e.tx_hash + ':' + e.position)) : item.evidence;
        // Without a matching source history a signed reference cannot safely be reused.
        const network = scope.binding.network;
        const reserved = history.busy || (history.last ? !fresh.length :
            network.startsWith('ethereum-') ? this.evm.occupied(wallet.summary.id, scope, item.ref) :
            network.startsWith('tron-') ? this.tron.occupied(wallet.summary.id, scope, item.ref) :
            this.journal.hasSignedInput(wallet.summary.id, scope, item));
        return { item: { ...item, evidence }, reserved, repeat, fresh };
    }

    async *dashboardReceipts(wallet: PublicWallet, scope: Scope, signal: AbortSignal) {
        checkScope(wallet, scope);
        valid(!scope.offline);
        const rows = scope.origin === 'local' ? this.db.prepare(`SELECT a.ref,a.idx,a.item,p.observation FROM addresses a
                LEFT JOIN local_proofs p ON p.scope=a.scope AND p.ref=a.ref
                WHERE a.scope=? AND a.seen=1 AND a.idx>? AND (p.observation IS NOT NULL OR ${dashboardItems}) ORDER BY a.idx LIMIT 50`)
            : this.db.prepare(`SELECT ref,idx,item FROM addresses INDEXED BY address_dashboard
                WHERE scope=? AND seen=1 AND idx>? AND ${dashboardItems} ORDER BY idx LIMIT 50`);
        let cursor = 1;
        while (true) {
            signal.throwIfAborted();
            const batch = rows.all(scope.id, cursor);
            for (const row of batch) {
                const observation = scope.origin === 'local' && !!row.observation;
                const original: Item = JSON.parse(String(observation ? row.observation : row.item));
                valid(original.ref === row.ref && original.index === row.idx && original.index > cursor);
                cursor = original.index;
                const { reserved, fresh } = this.receipt(wallet, scope, original);
                // Skip fully consumed history before deriving the address. Re-derive every item returned for display.
                if (original.evidence.length && !fresh.length && !original.review) continue;
                verifyItem(wallet, scope.binding, original);
                yield { item: { ...original, evidence: fresh }, reserved, observation };
            }
            if (batch.length < 50) return;
            await new Promise<void>(resolve => setImmediate(resolve));
        }
    }

    selected(wallet: PublicWallet, scope: Scope, refs: string[]): Item[] {
        return this.snapshot(wallet, scope, refs).map(item => this.receipt(wallet, scope, item).item);
    }

    // A settled transfer can still prove the manual trial or authorize fee cleanup.
    // Match the original assignment and amounts, even if the order is now fully paid.
    settled(wallet: PublicWallet, scope: Scope, original: Item): Item | undefined {
        const [current] = this.snapshot(wallet, scope, [original.ref]);
        if (!current || current.review || current.address !== original.address || current.index !== original.index ||
            current.request_ref !== original.request_ref || current.merchant_id !== original.merchant_id ||
            current.assignment_id !== original.assignment_id || !sweepEligible(original)) return;
        const { consumed } = this.history(wallet, scope, original.address);
        if (!original.evidence.every(e => consumed.some(c => isDeepStrictEqual(c, e)))) return;
        if (scope.origin === 'local') return original;
        if (!sweepEligible(current) || !original.evidence.every(e => current.evidence.some(c => isDeepStrictEqual(c, e)))) return;
        return { ...current, evidence: original.evidence };
    }

    assertAvailable(wallet: PublicWallet, scope: Scope, item: Item): void {
        if (this.receipt(wallet, scope, item).reserved) {
            throw new InputError('此地址已有归集记录，原来款已签名占用。请查链确认后再扫描新增来款。');
        }
    }

    *automaticReceipts(wallet: PublicWallet, scope: Scope): Generator<Item> {
        this.selected(wallet, scope, []);
        // Verified amount and expiry exceptions have status "confirmed". A remaining
        // review flag can indicate compromised evidence, including on a signed job.
        const review = this.db.prepare(`SELECT MIN(json_extract(item,'$.status') IS 'sweep_pending') AS waiting
            FROM addresses INDEXED BY address_reviews WHERE scope=? AND seen=1
            AND json_type(item,'$.review') IS NOT 'false'`).get(scope.id);
        if (review?.waiting === 1) {
            throw new AwaitingConfirmations('来款正在等待链上确认，下一轮会重新核对。');
        }
        if (review?.waiting === 0) {
            throw new InputError('当前来源有待复核的交易，请先核对异常。');
        }
        const { network } = scope.binding;
        const accountTable = network.startsWith('ethereum-') ? 'evm_jobs' : network.startsWith('tron-') ? 'tron_jobs' : null;
        // Skip positions already signed across all rounds before deriving each remaining candidate.
        const available = accountTable
            ? `EXISTS (SELECT 1 FROM json_each(a.item,'$.evidence') e WHERE NOT EXISTS (
                SELECT 1 FROM ${accountTable} j WHERE j.wallet=? AND j.scope=a.scope AND j.receipt=a.ref
                AND (j.deposits IS NULL OR EXISTS (
                    SELECT 1 FROM json_each(j.deposits,'$.evidence') d
                    WHERE json_extract(d.value,'$.tx_hash')=json_extract(e.value,'$.tx_hash')
                    AND json_extract(d.value,'$.position')=json_extract(e.value,'$.position')
                ))))`
            : `EXISTS (SELECT 1 FROM json_each(a.item,'$.evidence') e WHERE NOT EXISTS (
                SELECT 1 FROM sweep_inputs i JOIN sweep_jobs j ON j.id=i.job
                WHERE i.network=? AND i.txid=json_extract(e.value,'$.tx_hash')
                AND 'vout:' || i.vout=json_extract(e.value,'$.position') AND j.wallet=?))`;
        const rows = this.db.prepare(`SELECT ref,idx,item FROM addresses a
            WHERE scope=? AND seen=1 AND json_extract(item,'$.review')=0
            AND (json_extract(item,'$.credited')=1 OR json_extract(item,'$.status')='confirmed')
            AND ${available} ORDER BY idx`)
            .iterate(scope.id, ...(accountTable ? [] : [network]), wallet.summary.id);
        for (const row of rows) {
            const { item, reserved } = this.receipt(wallet, scope, this.item(wallet, scope, row));
            if (!reserved && sweepEligible(item)) yield item;
        }
    }

    private transaction(operation: () => void): void {
        this.db.exec('BEGIN IMMEDIATE');
        try {
            operation();
            this.db.exec('COMMIT');
        } catch (error) {
            this.db.exec('ROLLBACK');
            throw error;
        }
    }

    private decode(wallet: PublicWallet, row: Record<string, unknown>): Scope {
        const data: Scope = JSON.parse(String(row.scope));
        scopeExpiry(data);
        const binding = verifyBinding(wallet, data.binding, data.origin);
        const id = scopeId(wallet, scopeOrigin(data), binding, data.offline);
        valid(id === row.id && id === data.id && typeof data.offline === 'boolean');
        return { id, binding, origin: data.origin, offline: data.offline, timestamp: data.timestamp };
    }

    sources(wallet: PublicWallet): Scope[] {
        const rows = this.db.prepare('SELECT id,scope FROM scopes WHERE wallet=? ORDER BY rowid DESC').all(wallet.summary.id);
        return rows.map(row => this.decode(wallet, row));
    }

    load(wallet: PublicWallet, id: string) {
        ref(id);
        const row = this.db.prepare('SELECT * FROM scopes WHERE wallet=? AND id=?').get(wallet.summary.id, id);
        valid(row);
        const scope = this.decode(wallet, row);
        if (!scope.offline && row.sealed === null && scope.timestamp === new Date(0).toISOString()) {
            throw new InputError('此来源从迁移备份恢复，请先在原站点重新授权并配对新设备。');
        }
        valid(scope.offline || scope.origin === 'local' ? row.sealed === null : row.sealed instanceof Uint8Array);
        const cursor = typeof row.cursor === 'string' && /^[a-f0-9]{64}$/.test(row.cursor) ? row.cursor : null;
        return { scope, sealed: row.sealed ? Buffer.from(row.sealed as Uint8Array) : null, cursor, more: row.more !== 0 };
    }

    remove(wallet: PublicWallet, id: string): void {
        ref(id);
        clearMainnet(id);
        this.db.prepare('DELETE FROM scopes WHERE wallet=? AND id=?').run(wallet.summary.id, id);
    }

    // The custody pin survives deletion or expiry of individual server tokens.
    mainnetDevice(wallet: PublicWallet, scope: Scope): Buffer | null {
        valid(!scope.offline && wallet.summary.environment === 'mainnet' && scope.binding.environment === 'mainnet');
        const row = this.db.prepare('SELECT owner,sealed FROM mainnet_devices WHERE wallet=?').get(wallet.summary.id);
        const owner = custodian(scope);
        const pin = this.db.prepare('SELECT owner FROM wallet_imports WHERE wallet=?').get(wallet.summary.id)?.owner;
        if ((row && row.owner !== owner) || (pin && pin !== owner) ||
            this.sources(wallet).some(source => !source.offline && source.origin !== 'local' && custodian(source) !== owner)) {
            throw new InputError('主网钱包已绑定其他站点或保管方。每个保管方必须使用独立钱包和助记词。');
        }
        if (!row) return null;
        valid(row.sealed instanceof Uint8Array && row.sealed.length > 0);
        return Buffer.from(row.sealed);
    }

    register(wallet: PublicWallet, scope: Scope, sealed: Buffer | null, items: Item[], device?: Buffer): void {
        checkScope(wallet, scope);
        valid(scope.origin !== 'local' && scope.offline === (sealed === null));
        clearMainnet(scope.id);
        this.transaction(() => {
            if (!scope.offline && wallet.summary.environment === 'mainnet') {
                const existing = this.mainnetDevice(wallet, scope);
                if (existing) valid(!device || existing.equals(device));
                else if (device) this.db.prepare('INSERT INTO mainnet_devices(wallet,owner,sealed) VALUES (?,?,?)')
                    .run(wallet.summary.id, custodian(scope), device);
            }
            const old = this.db.prepare('SELECT scope FROM scopes WHERE id=?').get(scope.id);
            if (old && scope.offline) {
                timestamp(scope.timestamp);
                valid(Date.parse(JSON.parse(String(old.scope)).timestamp) <= Date.parse(scope.timestamp));
            }
            this.db.prepare(`INSERT INTO scopes(id,wallet,scope,sealed) VALUES (?,?,?,?)
                ON CONFLICT(id) DO UPDATE SET scope=excluded.scope,sealed=excluded.sealed,cursor=NULL,more=0,synced_at=0`)
                .run(scope.id, wallet.summary.id, JSON.stringify(scope), sealed);
            if (scope.offline) this.apply(scope.id, items, true);
            else this.db.prepare('UPDATE addresses SET seen=0 WHERE scope=?').run(scope.id);
        });
    }

    // A failed scan must not replace a complete snapshot. Signed jobs still need their
    // original funding proof after a top-up, token transfer or fee recovery.
    commitLocal(wallet: PublicWallet, scope: Scope, receipts: LocalReceipt[]): void {
        checkScope(wallet, scope);
        valid(scope.origin === 'local');
        this.transaction(() => {
            this.db.prepare(`INSERT INTO scopes(id,wallet,scope,cursor,synced_at) VALUES (?,?,?,?,?)
                ON CONFLICT(id) DO UPDATE SET cursor=excluded.cursor,more=0,synced_at=excluded.synced_at`)
                .run(scope.id, wallet.summary.id, JSON.stringify(scope), scope.id, Date.now());
            const prior = this.db.prepare('SELECT ref,idx,item FROM addresses WHERE scope=? AND ref=?');
            const put = this.db.prepare('INSERT OR REPLACE INTO local_proofs(scope,ref,proof) VALUES (?,?,?)');
            const observe = this.db.prepare('UPDATE local_proofs SET observation=? WHERE scope=? AND ref=?');
            const items: Item[] = [];
            for (const receipt of receipts) {
                const item = verifyItem(wallet, scope.binding, receipt.item);
                const history = this.history(wallet, scope, item.address);
                const fresh = remaining(item, history);
                const proofs = receipt.proofs.filter((_, i) => fresh.includes(item.evidence[i]!));
                const old = prior.get(scope.id, item.ref);
                if (fresh.length) item.evidence = fresh;
                if (old) {
                    const original = this.item(wallet, scope, old);
                    if (history.busy || (history.last && !fresh.length && original.evidence.length &&
                        !remaining(original, history).length)) {
                        // Show a subsequent deposit during cleanup without replacing the proof needed to finish signing.
                        const changed = history.last && (fresh.length || item.status === 'pending' || item.status === 'unsupported');
                        observe.run(changed ? JSON.stringify(item) : null, scope.id, item.ref);
                        continue;
                    }
                    item.version = original.version;
                    if (!isDeepStrictEqual(item, original)) item.version++;
                }
                items.push(item);
                put.run(scope.id, item.ref, JSON.stringify({ proofs: fresh.length ? proofs : receipt.proofs, minimum: receipt.minimum }));
            }
            this.apply(scope.id, items, false);
        });
    }

    localProof(wallet: PublicWallet, scope: Scope, item: Item): Omit<LocalReceipt, 'item'> {
        valid(scope.origin === 'local' && sweepEligible(item) &&
            isDeepStrictEqual(this.selected(wallet, scope, [item.ref])[0], item));
        const row = this.db.prepare('SELECT proof FROM local_proofs WHERE scope=? AND ref=?').get(scope.id, item.ref);
        valid(row);
        const data = JSON.parse(String(row.proof));
        valid(Number.isSafeInteger(data.minimum) && data.minimum >= 1 && data.minimum <= 100000 &&
            Array.isArray(data.proofs) && data.proofs.length === item.evidence.length);
        return data;
    }

    private apply(id: string, items: Item[], reset: boolean): void {
        if (reset) this.db.prepare('UPDATE addresses SET seen=0 WHERE scope=?').run(id);
        const prior = this.db.prepare('SELECT item FROM addresses WHERE scope=? AND ref=?');
        const previousAssignment = this.db.prepare('SELECT item FROM addresses WHERE scope=? AND idx=? AND seen=0');
        const reassign = this.db.prepare('UPDATE addresses SET ref=? WHERE scope=? AND ref=? AND seen=0');
        const seen = this.db.prepare('UPDATE addresses SET seen=1 WHERE scope=? AND ref=?');
        const save = this.db.prepare(`INSERT INTO addresses(scope,ref,idx,item,priority) VALUES (?,?,?,?,?)
            ON CONFLICT(scope,ref) DO UPDATE SET item=excluded.item,seen=1,
            priority=MAX(priority,excluded.priority),stale=MAX(stale,item<>excluded.item)`);
        const refs = new Set<string>();
        for (const item of items) {
            valid(!refs.has(item.ref));
            refs.add(item.ref);
            const row = prior.get(id, item.ref) ?? (item.assignment_id ? previousAssignment.get(id, item.index) : undefined);
            const old: Item | undefined = row ? JSON.parse(String(row.item)) : undefined;
            if (old) {
                valid(old.request_ref === item.request_ref && old.index === item.index && old.address === item.address &&
                    old.merchant_id === item.merchant_id);
                if (old.ref !== item.ref) {
                    valid(old.assignment_id && item.assignment_id && old.assignment_id !== item.assignment_id && item.version > old.version);
                    valid(reassign.run(item.ref, id, old.ref).changes === 1);
                } else valid(old.assignment_id === item.assignment_id);
                // A single-address refresh can be newer than a page frozen at the previous cutoff.
                if (item.version < old.version) {
                    seen.run(id, item.ref);
                    continue;
                }
                if (item.version === old.version) valid(isDeepStrictEqual(old, item));
            }
            const priority = old?.version !== item.version && (item.credited || item.review || item.evidence.length > 0);
            save.run(id, item.ref, item.index, JSON.stringify(item), Number(priority));
        }
    }

    commit(id: string, items: Item[], page?: { cursor: string; more: boolean; reset: boolean }): void {
        this.transaction(() => {
            this.apply(id, items, page?.reset ?? false);
            if (page) this.db.prepare('UPDATE scopes SET cursor=?,more=?,synced_at=? WHERE id=?')
                .run(page.cursor, Number(page.more), page.more ? 0 : Date.now(), id);
        });
    }

    private item(wallet: PublicWallet, scope: Scope, row: Record<string, unknown>): Item {
        const item = verifyItem(wallet, scope.binding, JSON.parse(String(row.item)));
        valid(item.ref === row.ref && item.index === row.idx);
        return item;
    }

    private observation(value: unknown, address: string): BalanceObservation {
        fields(value, ['address', 'units', 'height', 'blockHash', 'observedAt']);
        timestamp(value.observedAt);
        valid(value.address === address && typeof value.units === 'string' && /^(0|[1-9]\d{0,77})$/.test(value.units) &&
            typeof value.height === 'number' && Number.isSafeInteger(value.height) && value.height > 0 &&
            typeof value.blockHash === 'string' && /^[0-9a-fA-F]{64}$/.test(value.blockHash));
        return value as unknown as BalanceObservation;
    }

    page(wallet: PublicWallet, scope: Scope, page: number): AddressPage {
        checkScope(wallet, scope);
        const more = this.db.prepare('SELECT more FROM scopes WHERE id=?').get(scope.id);
        const totals = this.db.prepare(`SELECT COUNT(*) AS total, COUNT(observed) AS checked, MIN(observed) AS oldest
            FROM addresses WHERE scope=? AND seen=1`).get(scope.id)!;
        const now = Date.now();
        const recent = this.db.prepare(`SELECT balance, observed, json_extract(item, '$.address') AS address
            FROM addresses WHERE scope=? AND seen=1 AND stale=0 AND observed BETWEEN ? AND ?`)
            .iterate(scope.id, new Date(now - freshFor).toISOString(), new Date(now).toISOString());
        let subtotal = 0n;
        let fresh = 0;
        for (const entry of recent) {
            const balance = this.observation(JSON.parse(String(entry.balance)), String(entry.address));
            valid(balance.observedAt === entry.observed);
            subtotal += BigInt(balance.units);
            fresh++;
        }
        const rows = this.db.prepare(`SELECT * FROM addresses WHERE scope=? AND seen=1 ORDER BY idx LIMIT ? OFFSET ?`)
            .all(scope.id, pageSize, page * pageSize).map(row => {
                const { item, reserved, repeat } = this.receipt(wallet, scope, this.item(wallet, scope, row));
                const balance = row.balance ? this.observation(JSON.parse(String(row.balance)), item.address) : null;
                const age = balance ? now - Date.parse(balance.observedAt) : 0;
                return { item, balance, eligible: sweepEligible(item), stale: Boolean(row.stale) || age < 0 || age > freshFor,
                    reserved, repeat };
            });
        return { scope, page, next: !!more?.more, total: Number(totals.total), checked: Number(totals.checked), fresh, subtotal: subtotal.toString(),
            oldest: totals.oldest as string | null, rows };
    }

    // Reserve one place for the oldest address even when new receipts keep arriving.
    candidates(wallet: PublicWallet, scope: Scope): Item[] {
        checkScope(wallet, scope);
        const rows = this.db.prepare(`SELECT ref,idx,item FROM addresses WHERE scope=? AND seen=1
            ORDER BY priority DESC,attempted,idx LIMIT 5`).all(scope.id);
        const oldest = this.db.prepare(`SELECT ref,idx,item FROM addresses WHERE scope=? AND seen=1
            ORDER BY attempted,idx LIMIT 1`).get(scope.id);
        if (oldest && !rows.some(row => row.ref === oldest.ref)) rows.splice(4, 1, oldest);
        return rows.map(row => this.item(wallet, scope, row));
    }

    observe(scope: Scope, items: Item[], observations: BalanceObservation[]): void {
        this.transaction(() => {
            const save = this.db.prepare(`UPDATE addresses SET priority=0,attempted=?,stale=?,
                balance=COALESCE(?,balance),observed=COALESCE(?,observed) WHERE scope=? AND ref=?`);
            const attempted = Date.now();
            for (const item of items) {
                const balance = observations.find(b => b.address === item.address);
                if (balance) this.observation(balance, item.address);
                save.run(attempted, Number(!balance), balance ? JSON.stringify(balance) : null,
                    balance?.observedAt ?? null, scope.id, item.ref);
            }
        });
    }
}
