import type { DatabaseSync } from 'node:sqlite';
import { isDeepStrictEqual } from 'node:util';
import type { AutoPolicy, AutoSettings } from './auto-types.js';
import { settingsOf } from './auto-policy.js';
import { unattendedGrantFormat } from './collection-mode.js';
import { hash, ref, valid } from './sync-protocol.js';
import type { SecretStorage } from './sync.js';
import { InputError } from './wallet.js';

// Ignore legacy vault records before any OS key request. The same version is
// authenticated inside the envelope, independently of this lookup prefix.
const grantPrefix = Buffer.from(unattendedGrantFormat + '\0');

export interface AutoWork {
    ref: string;
    units: string;
    opened: number;
    pendingSince: number;
    pending: string | null;
    previous: string | null;
    funded: boolean;
    charged: string;
    spent: string;
    step: string;
}

export interface AutoAccount {
    version: string;
    settings: AutoSettings;
    usage: Usage;
    work: AutoWork | null;
    waiting?: AutoWork[];
    checked: number;
    lastConfirmed: number;
    count: number;
    units: string;
    failures: number;
    message: string;
}

interface Usage {
    day: string;
    amount: string;
    cost: string;
    funding: string;
}

export interface AutoBook {
    wallet: string;
    revision: number;
    at: number;
    accounts: Record<string, AutoAccount>;
    warnings: { at: number; scope: string; message: string }[];
}

export function today(): string {
    return new Date().toISOString().slice(0, 10);
}

export function usageOf(account?: AutoAccount): Usage {
    if (account?.usage.day === today()) return account.usage;
    return { day: today(), amount: '0', cost: '0', funding: '0' };
}

export function accountFor(policy: AutoPolicy, previous?: AutoAccount): AutoAccount {
    if ((previous?.work || previous?.waiting?.length) && previous.version !== policy.version) throw new InputError('请先用原策略核对未完成的自动任务。');
    return { version: policy.version, settings: settingsOf(policy), usage: usageOf(previous), work: previous?.work ?? null,
        ...(previous?.waiting?.length ? { waiting: previous.waiting } : {}),
        checked: previous?.checked ?? 0, lastConfirmed: previous?.lastConfirmed ?? 0, count: previous?.count ?? 0,
        units: previous?.units ?? '0', failures: 0, message: '已开启，等待下一轮核对' };
}

export function allocation(policy: AutoPolicy, account: AutoAccount | undefined, units: string): Usage {
    const usage = usageOf(account);
    if (account?.work?.charged === usage.day) return usage;
    const amount = BigInt(usage.amount) + BigInt(units);
    const cost = BigInt(usage.cost) + BigInt(policy.maxCost);
    const funding = BigInt(usage.funding) + BigInt(policy.maxFunding);
    if (amount > BigInt(policy.dailyAmount) || cost > BigInt(policy.dailyCost) || funding > BigInt(policy.dailyFunding)) {
        throw new DailyLimit('今日归集额、手续费或补款预算不足，等待下一个 UTC 日。');
    }
    return { day: usage.day, amount: String(amount), cost: String(cost), funding: String(funding) };
}

export class DailyLimit extends InputError {}
export class JournalError extends InputError {
    constructor() { super('归集档案损坏、时间异常或被其他实例修改，已停签。请保留原设备并核查。'); }
}

// The sealed snapshot is a crash checkpoint, never an unlock token. A second writer must lose the revision race.
export class AutoJournal {
    private readonly highWater = new Map<string, { revision: number; digest: string }>();

    constructor(private readonly db: DatabaseSync) {
        db.exec(`
            CREATE TABLE IF NOT EXISTS auto_books (
                wallet TEXT PRIMARY KEY, revision INTEGER NOT NULL, sealed BLOB NOT NULL
            );
            CREATE TABLE IF NOT EXISTS auto_events (
                wallet TEXT NOT NULL, revision INTEGER NOT NULL, digest TEXT NOT NULL, scope TEXT NOT NULL,
                event TEXT NOT NULL, at INTEGER NOT NULL, PRIMARY KEY(wallet, revision)
            );
            CREATE TABLE IF NOT EXISTS auto_attempts (
                id TEXT PRIMARY KEY, wallet TEXT NOT NULL, scope TEXT NOT NULL, revision INTEGER NOT NULL,
                archived INTEGER NOT NULL DEFAULT 0, UNIQUE(wallet, revision)
            );
            CREATE TABLE IF NOT EXISTS unattended_grants (
                scope TEXT PRIMARY KEY REFERENCES scopes(id) ON DELETE CASCADE, sealed BLOB NOT NULL
            );
            CREATE TRIGGER IF NOT EXISTS unattended_repair AFTER UPDATE OF sealed ON scopes
                BEGIN DELETE FROM unattended_grants WHERE scope=OLD.id; END;
        `);
        // Mark the attempt in the same transaction as the chain's durable signed archive.
        for (const table of ['sweep_jobs', 'evm_legs', 'tron_legs']) {
            db.exec(`CREATE TRIGGER IF NOT EXISTS auto_${table}_insert AFTER INSERT ON ${table}
                BEGIN UPDATE auto_attempts SET archived=1 WHERE id=NEW.id; END`);
        }
    }

    // Device-local only. No grant is ever part of an AutoBook, exported record or migration.
    unattended(): string[] {
        return this.db.prepare('SELECT scope FROM unattended_grants WHERE substr(sealed,1,?)=?')
            .all(grantPrefix.length, grantPrefix).map(row => String(row.scope));
    }

    credential(scope: string): Buffer {
        const data = this.db.prepare('SELECT substr(sealed,?) AS sealed FROM unattended_grants WHERE scope=? AND substr(sealed,1,?)=?')
            .get(grantPrefix.length + 1, scope, grantPrefix.length, grantPrefix)?.sealed;
        if (!(data instanceof Uint8Array) || !data.length || data.length > 131072) throw new JournalError();
        return Buffer.from(data);
    }

    forget(scope?: string): void {
        if (scope === undefined) this.db.exec('DELETE FROM unattended_grants');
        else this.db.prepare('DELETE FROM unattended_grants WHERE scope=?').run(scope);
    }

    authorizedAt(wallet: string, scope: string): number {
        const row = this.db.prepare(`SELECT revision,event FROM auto_events WHERE wallet=? AND scope=?
            AND event IN ('enabled','paused') ORDER BY revision DESC LIMIT 1`).get(wallet, scope);
        if (row?.event !== 'enabled') throw new JournalError();
        return Number(row.revision);
    }

    unsigned(wallet: string, scope: string, id: string): boolean {
        return this.db.prepare('SELECT archived FROM auto_attempts WHERE wallet=? AND scope=? AND id=?')
            .get(wallet, scope, id)?.archived === 0;
    }

    private latest(wallet: string) {
        const row = this.db.prepare('SELECT * FROM auto_books WHERE wallet=?').get(wallet);
        const last = this.db.prepare('SELECT * FROM auto_events WHERE wallet=? ORDER BY revision DESC LIMIT 1').get(wallet);
        const known = this.highWater.get(wallet);
        const attempt = this.db.prepare('SELECT revision FROM auto_attempts WHERE wallet=? ORDER BY revision DESC LIMIT 1').get(wallet);
        if (!row && !last && !known && !attempt) return;
        if (!row || !last || row.revision !== last.revision || !(row.sealed instanceof Uint8Array) ||
            (known && (Number(row.revision) < known.revision || (row.revision === known.revision && known.digest !== last.digest))) ||
            (attempt && Number(attempt.revision) > Number(row.revision)) ||
            hash(Buffer.from(row.sealed).toString('base64')) !== last.digest) throw new JournalError();
        this.highWater.set(wallet, { revision: Number(row.revision), digest: String(last.digest) });
        return { revision: Number(row.revision), sealed: Buffer.from(row.sealed) };
    }

    hasHistory(wallet: string): boolean {
        return !!this.latest(wallet);
    }

    async read(wallet: string, secrets: SecretStorage): Promise<AutoBook> {
        try {
            if (!await secrets.available()) throw new JournalError();
            const row = this.latest(wallet);
            if (!row) return { wallet, revision: 0, at: Date.now(), accounts: {}, warnings: [] };
            const stats = this.db.prepare(`SELECT COUNT(*) total, COUNT(a.id) attempts,
                SUM(CASE WHEN e.event='reserved' THEN 1 ELSE 0 END) reservations
                FROM auto_events e LEFT JOIN auto_attempts a ON a.wallet=e.wallet AND a.scope=e.scope
                AND a.revision=e.revision AND e.event='reserved' WHERE e.wallet=?`).get(wallet)!;
            valid(stats.total === row.revision && stats.attempts === stats.reservations &&
                stats.attempts === this.db.prepare('SELECT COUNT(*) total FROM auto_attempts WHERE wallet=?').get(wallet)?.total);
            const payload = JSON.parse(await secrets.unseal(row.sealed));
            const book: AutoBook = payload.book;
            valid(hash(JSON.stringify(book)) === payload.digest && book.wallet === wallet && book.revision === row.revision &&
                Number.isSafeInteger(book.at) && book.at <= Date.now() + 2000 && Array.isArray(book.warnings));
            for (const id of Object.keys(book.accounts)) ref(id);
            return book;
        } catch { throw new JournalError(); }
    }

    assertCurrent(book: AutoBook): void {
        if ((this.latest(book.wallet)?.revision ?? 0) !== book.revision || book.at > Date.now() + 2000) throw new JournalError();
    }

    async commit(book: AutoBook, id: string, event: string, secrets: SecretStorage, signal: AbortSignal,
        credential?: Buffer): Promise<void> {
        const { wallet } = book;
        const next = { ...book, revision: book.revision + 1, at: Date.now() };
        const payload = { book: next, digest: hash(JSON.stringify(next)) };
        try {
            valid(await secrets.available());
            const sealed = await secrets.seal(JSON.stringify(payload));
            valid(isDeepStrictEqual(payload, JSON.parse(await secrets.unseal(sealed))));
            signal.throwIfAborted();
            this.db.exec('BEGIN IMMEDIATE');
            try {
                this.assertCurrent(book);
                if (event === 'enabled' || event === 'paused') this.forget(id);
                if (credential) {
                    valid(event === 'enabled' && book.accounts[id]?.settings.durationMinutes === 'unattended');
                    this.db.prepare('INSERT INTO unattended_grants(scope,sealed) VALUES(?,?)')
                        .run(id, Buffer.concat([grantPrefix, credential]));
                }
                if (event === 'reserved') {
                    const attempt = book.accounts[id]?.work?.pending;
                    ref(attempt);
                    this.db.prepare('INSERT INTO auto_attempts(id,wallet,scope,revision) VALUES(?,?,?,?)')
                        .run(attempt, wallet, id, next.revision);
                }
                this.db.prepare(`INSERT INTO auto_books(wallet,revision,sealed) VALUES(?,?,?)
                    ON CONFLICT(wallet) DO UPDATE SET revision=excluded.revision,sealed=excluded.sealed`).run(wallet, next.revision, sealed);
                const digest = hash(sealed.toString('base64'));
                this.db.prepare('INSERT INTO auto_events(wallet,revision,digest,scope,event,at) VALUES(?,?,?,?,?,?)')
                    .run(wallet, next.revision, digest, id, event, next.at);
                this.db.exec('COMMIT');
                this.highWater.set(wallet, { revision: next.revision, digest });
                Object.assign(book, next);
            } catch (error) {
                this.db.exec('ROLLBACK');
                throw error;
            }
        } catch {
            signal.throwIfAborted();
            throw new JournalError();
        }
    }
}
