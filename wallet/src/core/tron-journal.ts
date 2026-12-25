import type { DatabaseSync } from 'node:sqlite';
import type { Scope } from '../contracts.js';
import { accountHistory, accountTables, assertJournalOwner, custodian, deposits, freshDeposits, type ReceiptHistory } from './sweep-journal.js';
import { fields, hash, ref, valid } from './sync-protocol.js';
import { checkStakeIdle } from './tron-stake-journal.js';
import type { TronIntent, TronSigned, TronStatus } from './tron.js';
import { InputError } from './wallet.js';

export interface TronArchive {
    id: string;
    job: string;
    parent: string | null;
    intent: TronIntent;
    signed: TronSigned;
}

export function checked(status: TronStatus): TronStatus {
    const { state, height, blockHash, confirmations, fee, energyUsed, netUsed } = status;
    if (height === undefined) {
        fields(status, ['state']);
        valid(['unknown', 'pending', 'expired', 'conflict'].includes(state));
    } else {
        fields(status, ['state', 'height', 'blockHash', 'confirmations', 'fee', 'energyUsed', 'netUsed']);
        ref(blockHash);
        valid(['confirmed', 'pending', 'failed', 'conflict'].includes(state) &&
            Number.isSafeInteger(height) && height > 0 && blockHash.startsWith(height.toString(16).padStart(16, '0')) &&
            Number.isSafeInteger(confirmations) && confirmations! > 0 &&
            typeof fee === 'string' && /^(0|[1-9]\d{0,18})$/.test(fee) &&
            [energyUsed, netUsed].every(value => Number.isSafeInteger(value) && value! >= 0));
    }
    return status;
}

export function tronState(prior: TronStatus, next: TronStatus): TronStatus {
    const final = ['confirmed','failed','expired'].includes(prior.state);
    const conflict = prior.state === 'conflict' || (prior.blockHash && (prior.blockHash !== next.blockHash ||
        prior.height !== next.height || prior.fee !== next.fee || prior.energyUsed !== next.energyUsed || prior.netUsed !== next.netUsed))
        || (final && next.state !== prior.state);
    return conflict ? { ...prior, state: 'conflict' } : next;
}

// TRON has no account nonce. A receipt keeps the complete sequence of attempts, including expired ones.
export class TronJournal {
    constructor(private readonly db: DatabaseSync) {
        accountTables(db, 'tron');
        db.exec(`
            CREATE TABLE IF NOT EXISTS tron_legs (
                id TEXT PRIMARY KEY, job TEXT NOT NULL REFERENCES tron_jobs(id),
                parent TEXT UNIQUE REFERENCES tron_legs(id), sender TEXT NOT NULL, step TEXT NOT NULL,
                txid TEXT NOT NULL UNIQUE, expires INTEGER NOT NULL, sealed BLOB NOT NULL, status TEXT NOT NULL
            );
            CREATE INDEX IF NOT EXISTS tron_job ON tron_legs(job);
            CREATE INDEX IF NOT EXISTS tron_sender ON tron_legs(sender);
            CREATE TABLE IF NOT EXISTS tron_events (
                leg TEXT NOT NULL REFERENCES tron_legs(id), event TEXT NOT NULL, details TEXT NOT NULL, created TEXT NOT NULL
            );
            CREATE INDEX IF NOT EXISTS tron_event_leg ON tron_events(leg);
        `);
    }

    private atomic(fn: () => void): void {
        this.db.exec('BEGIN IMMEDIATE');
        try {
            fn();
            this.db.exec('COMMIT');
        } catch (error) {
            this.db.exec('ROLLBACK');
            throw error;
        }
    }

    history(wallet: string, scope: Scope, address: string): ReceiptHistory {
        return accountHistory(this.db, 'tron', wallet, scope, hash(address), checked);
    }

    occupied(wallet: string, scope: Scope, receipt: string): boolean {
        return !!this.db.prepare('SELECT 1 FROM tron_jobs WHERE wallet=? AND scope=? AND receipt=?').get(wallet, scope.id, receipt);
    }

    ids(wallet: string, job?: string): string[] {
        return this.db.prepare(`SELECT l.id FROM tron_legs l JOIN tron_jobs j ON l.job=j.id
            WHERE j.wallet=? AND (? IS NULL OR l.job=?) ORDER BY l.rowid DESC`)
            .all(wallet, job ?? null, job ?? null).map(row => String(row.id));
    }

    checkRoles(wallet: string, intent: TronIntent) {
        const { scope, item } = intent;
        const owner = assertJournalOwner(this.db, wallet, scope);
        const source = hash(item.address);
        const payer = hash(intent.feeAddress);
        const target = hash(intent.target);
        valid(new Set([source, payer, target]).size === 3);
        const reused = this.db.prepare(`SELECT 1 FROM tron_jobs WHERE
            source IN (:payer,:target) OR payer IN (:source,:target) OR target IN (:source,:payer)
            OR (owner<>:owner AND wallet<>:wallet AND (source=:source OR payer=:payer OR target=:target))
            OR (scope=:scope AND receipt=:receipt AND source<>:source)
            LIMIT 1`).get({ ':source': source, ':payer': payer, ':target': target, ':owner': owner, ':wallet': wallet,
                ':scope': scope.id, ':receipt': item.ref });
        if (reused || this.db.prepare('SELECT 1 FROM tron_stakes WHERE payer IN (?,?) OR (payer=? AND wallet<>?) LIMIT 1')
            .get(source, target, payer, wallet)) {
            throw new InputError('钱包归属或地址用途冲突，请分开保管收款、手续费与总钱包。');
        }
        return { source, payer, target, owner };
    }

    check(wallet: string, intent: TronIntent, parent: string | null): void {
        const { scope, tx, item } = intent;
        const { source, payer, target, owner } = this.checkRoles(wallet, intent);
        checkStakeIdle(this.db, intent.feeAddress);
        const job = this.db.prepare('SELECT * FROM tron_jobs WHERE source=? ORDER BY rowid DESC LIMIT 1').get(source);
        if (!parent && !job) valid(!intent.previousSweep);
        if (!parent && job && !freshDeposits(this.history(wallet, scope, item.address), intent)) {
            throw new InputError('该收款地址已有记录，请从 TRON 记录继续。');
        }
        if (parent) {
            valid(job && job.wallet === wallet && job.owner === owner && job.scope === scope.id && job.receipt === item.ref &&
                (job.deposits === null || job.deposits === deposits(intent)) &&
                job.payer === payer && job.target === target && this.ids(wallet, String(job.id))[0] === parent);
            const prior = this.read(wallet, parent).status;
            valid(['confirmed','expired','failed'].includes(prior.state));
        }
        const senders = this.db.prepare('SELECT status FROM tron_legs WHERE sender=?').iterate(hash(tx.from));
        for (const row of senders) {
            const status = checked(JSON.parse(String(row.status)));
            if (!['confirmed', 'failed', 'expired'].includes(status.state)) {
                throw new InputError('发送账户有未决交易，请先在 TRON 记录中核对。');
            }
        }
    }

    save(wallet: string, archive: TronArchive, sealed: Buffer, expires: number): void {
        this.atomic(() => {
            const { id, job, intent, parent, signed } = archive;
            const { item, scope, tx } = intent;
            this.check(wallet, intent, parent);
            valid(sealed.length && Date.now() < expires && expires <= tx.expiration);
            if (parent) {
                valid(this.db.prepare('SELECT 1 FROM tron_legs WHERE id=? AND job=?').get(parent, job));
            } else {
                valid(id === job && !intent.cleanup);
                this.db.prepare('INSERT INTO tron_jobs(id,wallet,owner,scope,receipt,source,target,payer,deposits) VALUES(?,?,?,?,?,?,?,?,?)')
                    .run(job, wallet, custodian(scope), scope.id, item.ref, hash(item.address), hash(intent.target), hash(intent.feeAddress), deposits(intent));
            }
            const status = JSON.stringify({ state: 'unknown' });
            this.db.prepare('INSERT INTO tron_legs(id,job,parent,sender,step,txid,expires,sealed,status) VALUES(?,?,?,?,?,?,?,?,?)')
                .run(id, job, parent, hash(tx.from), tx.step, signed.txid, tx.expiration, sealed, status);
            this.log(id, 'signed', status);
            this.db.prepare('UPDATE addresses SET stale=1 WHERE scope=? AND ref=?').run(scope.id, item.ref);
        });
    }

    read(wallet: string, id: string) {
        ref(id);
        const row = this.db.prepare(`SELECT l.*, j.owner,j.scope,j.receipt,j.source,j.target,j.payer,j.deposits FROM tron_legs l
            JOIN tron_jobs j ON j.id=l.job WHERE j.wallet=? AND l.id=?`).get(wallet, id);
        valid(row && row.sealed instanceof Uint8Array);
        return { row, sealed: Buffer.from(row.sealed), status: checked(JSON.parse(String(row.status))) };
    }

    verify(wallet: string, archive: TronArchive): TronStatus {
        const { row, status } = this.read(wallet, archive.id);
        const { scope, item, tx, feeAddress, target } = archive.intent;
        valid((row.deposits === null || row.deposits === deposits(archive.intent)) &&
            row.job === archive.job && row.parent === archive.parent && row.txid === archive.signed.txid &&
            row.step === tx.step && row.sender === hash(tx.from) && row.expires === tx.expiration &&
            row.owner === custodian(scope) && row.scope === scope.id && row.receipt === item.ref &&
            row.source === hash(item.address) && row.payer === hash(feeAddress) && row.target === hash(target));
        return status;
    }

    private log(id: string, event: string, details: string): void {
        this.db.prepare('INSERT INTO tron_events(leg,event,details,created) VALUES(?,?,?,?)')
            .run(id, event, details, new Date().toISOString());
    }

    record(wallet: string, id: string, event: 'broadcast' | 'retry' | 'blocked' | 'timeout' | 'observed', next: TronStatus): TronStatus {
        checked(next);
        this.atomic(() => {
            const prior = this.read(wallet, id).status;
            const status = tronState(prior, next);
            this.db.prepare('UPDATE tron_legs SET status=? WHERE id=?').run(JSON.stringify(status), id);
            this.log(id, event, JSON.stringify(next));
        });
        return this.read(wallet, id).status;
    }
}
