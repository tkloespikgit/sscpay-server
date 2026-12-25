import type { DatabaseSync } from 'node:sqlite';
import type { Scope } from '../contracts.js';
import { assertJournalOwner, custodian } from './sweep-journal.js';
import { hash, ref, valid } from './sync-protocol.js';
import { checked, tronState } from './tron-journal.js';
import type { TronStatus } from './tron.js';
import { InputError } from './wallet.js';

export function stakePending(status: TronStatus): boolean {
    return !['confirmed', 'failed', 'expired'].includes(checked(status).state);
}

export function checkStakeIdle(db: DatabaseSync, address: string): void {
    for (const row of db.prepare('SELECT status FROM tron_stakes WHERE payer=?').iterate(hash(address))) {
        if (stakePending(JSON.parse(String(row.status)))) {
            throw new InputError('TRX 专户有未决质押操作，请先到资源管理查链。');
        }
    }
}

// Stake operations have no order or destination. They share the TRX sender lock with sweeps.
export class StakeJournal {
    constructor(private readonly db: DatabaseSync) {
        db.exec(`
            CREATE TABLE IF NOT EXISTS tron_stakes (
                txid TEXT PRIMARY KEY, wallet TEXT NOT NULL, payer TEXT NOT NULL,
                owner TEXT NOT NULL, sealed BLOB NOT NULL, status TEXT NOT NULL
            );
            CREATE INDEX IF NOT EXISTS tron_stake_payer ON tron_stakes(payer);
            CREATE INDEX IF NOT EXISTS tron_stake_wallet ON tron_stakes(wallet);
        `);
    }

    hasPending(wallet?: string): boolean {
        for (const row of this.db.prepare('SELECT status FROM tron_stakes WHERE (? IS NULL OR wallet=?)')
            .iterate(wallet ?? null, wallet ?? null)) {
            if (stakePending(JSON.parse(String(row.status)))) return true;
        }
        return false;
    }

    ensureSettled(wallet: string): void {
        if (this.hasPending(wallet)) throw new InputError('请先查链确认 TRX 专户的质押交易。');
    }

    available(wallet: string, scope: Scope, address: string): void {
        assertJournalOwner(this.db, wallet, scope);
        const payer = hash(address);
        checkStakeIdle(this.db, address);
        if (this.db.prepare('SELECT 1 FROM tron_jobs WHERE source=? OR target=? OR (payer=? AND wallet<>?)')
            .get(payer, payer, payer, wallet)) throw new InputError('TRX 专户与其他账户角色或保管方冲突。');
        if (this.db.prepare('SELECT 1 FROM tron_stakes WHERE payer=? AND wallet<>?')
            .get(payer, wallet)) throw new InputError('TRX 专户已有其他钱包的记录。');
        const leases = new Set<string>();
        const legs = this.db.prepare(`SELECT l.job,l.step,l.status FROM tron_legs l
            JOIN tron_jobs j ON j.id=l.job WHERE j.payer=? ORDER BY l.rowid`);
        for (const row of legs.iterate(payer)) {
            const status = checked(JSON.parse(String(row.status)));
            if (stakePending(status)) throw new InputError('TRON 归集有未决交易，请先查链。');
            if (status.state !== 'confirmed') continue;
            const key = row.job + (String(row.step).endsWith('Bandwidth') ? ':net' : ':energy');
            if (row.step === 'delegate' || row.step === 'delegateBandwidth') leases.add(key);
            if (row.step === 'reclaim' || row.step === 'reclaimBandwidth') leases.delete(key);
        }
        if (leases.size) throw new InputError('请先收回归集任务正在使用的资源委托。');
    }

    save(wallet: string, scope: Scope, address: string, txid: string, sealed: Buffer, expires: number): void {
        ref(txid);
        this.db.exec('BEGIN IMMEDIATE');
        try {
            this.available(wallet, scope, address);
            valid(sealed.length && Date.now() < expires);
            this.db.prepare('INSERT INTO tron_stakes(txid,wallet,payer,owner,sealed,status) VALUES(?,?,?,?,?,?)')
                .run(txid, wallet, hash(address), custodian(scope), sealed, JSON.stringify({ state: 'unknown' }));
            this.db.exec('COMMIT');
        } catch (error) {
            this.db.exec('ROLLBACK');
            throw error;
        }
    }

    latest(wallet: string, address: string) {
        const row = this.db.prepare('SELECT * FROM tron_stakes WHERE wallet=? ORDER BY rowid DESC LIMIT 1').get(wallet);
        if (!row) return null;
        ref(row.txid);
        valid(row.payer === hash(address) && row.sealed instanceof Uint8Array);
        return { txid: row.txid, sealed: Buffer.from(row.sealed), owner: row.owner, status: checked(JSON.parse(String(row.status))) };
    }

    record(wallet: string, address: string, txid: string, next: TronStatus): TronStatus {
        const current = this.latest(wallet, address);
        valid(current && current.txid === txid);
        const status = checked(tronState(current.status, checked(next)));
        const updated = this.db.prepare('UPDATE tron_stakes SET status=? WHERE txid=? AND wallet=? AND status=?')
            .run(JSON.stringify(status), txid, wallet, JSON.stringify(current.status));
        valid(updated.changes === 1);
        return status;
    }
}
