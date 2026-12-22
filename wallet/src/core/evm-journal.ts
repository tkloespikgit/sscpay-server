import type { DatabaseSync } from 'node:sqlite';
import type { Scope } from '../contracts.js';
import type { EvmIntent, EvmStatus } from './evm.js';
import { custodian } from './sweep-journal.js';
import { fields, hash, ref, valid } from './sync-protocol.js';
import { InputError } from './wallet.js';

export interface EvmArchive {
    id: string;
    job: string;
    created: string;
    intent: EvmIntent;
    signed: { raw: string; txid: string };
}

function addressKey(address: string): string {
    return hash(address.toLowerCase());
}

// Status is outside the sealed archive. Never let it replace the authorized payee, scope or transaction fields.
export function checkedStatus(value: EvmStatus): EvmStatus {
    const { state, height, blockHash, fee, confirmations } = value;
    if (height === undefined) {
        fields(value, ['state']);
        valid(state === 'unknown' || state === 'pending' || state === 'conflict');
    } else {
        fields(value, ['state', 'height', 'blockHash', 'fee', 'confirmations']);
        valid(['pending', 'confirmed', 'failed', 'conflict'].includes(state) &&
            Number.isSafeInteger(height) && height > 0 &&
            typeof blockHash === 'string' && /^0x[0-9a-f]{64}$/.test(blockHash) && !/^0x0+$/.test(blockHash) &&
            typeof fee === 'string' && /^[1-9]\d{0,17}$/.test(fee) && BigInt(fee) <= 100000000000000000n &&
            typeof confirmations === 'number' && Number.isSafeInteger(confirmations) && confirmations > 0);
    }
    return value;
}

export function evmState(prior: EvmStatus, next: EvmStatus): EvmStatus {
    const finalized = prior.state === 'confirmed' || prior.state === 'failed';
    const conflict = prior.state === 'conflict' ||
        (prior.blockHash && (prior.blockHash !== next.blockHash || prior.height !== next.height)) ||
        (finalized && (prior.state !== next.state || prior.fee !== next.fee));
    return conflict ? { ...prior, state: 'conflict' } : next;
}

// One durable job per receipt address. The owner and nonce locks also apply after unpairing.
export class EvmJournal {
    constructor(private readonly db: DatabaseSync) {
        db.exec(`
            CREATE TABLE IF NOT EXISTS evm_jobs (
                id TEXT PRIMARY KEY, wallet TEXT NOT NULL, owner TEXT NOT NULL, scope TEXT NOT NULL,
                receipt TEXT NOT NULL, source TEXT NOT NULL UNIQUE, target TEXT NOT NULL, payer TEXT NOT NULL,
                UNIQUE(scope, receipt)
            );
            CREATE INDEX IF NOT EXISTS evm_wallet ON evm_jobs(wallet);
            CREATE TABLE IF NOT EXISTS evm_legs (
                id TEXT PRIMARY KEY, job TEXT NOT NULL REFERENCES evm_jobs(id), step TEXT NOT NULL,
                sender TEXT NOT NULL, nonce INTEGER NOT NULL, txid TEXT NOT NULL UNIQUE,
                sealed BLOB NOT NULL, status TEXT NOT NULL, UNIQUE(sender,nonce), UNIQUE(job,step)
            );
            CREATE TABLE IF NOT EXISTS evm_events (
                leg TEXT NOT NULL REFERENCES evm_legs(id), event TEXT NOT NULL, details TEXT NOT NULL, created TEXT NOT NULL
            );
            CREATE INDEX IF NOT EXISTS evm_event_leg ON evm_events(leg);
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

    occupied(wallet: string, scope: Scope, receipt: string): boolean {
        return !!this.db.prepare('SELECT 1 FROM evm_jobs WHERE wallet=? AND scope=? AND receipt=?')
            .get(wallet, scope.id, receipt);
    }

    // A migrated history may include a late conflict on a previously confirmed sender.
    // Check custody for every restored job without applying the live nonce gate to historical signatures.
    checkRoles(wallet: string, intent: EvmIntent) {
        const { scope, target, item, feeAddress } = intent;
        const owner = custodian(scope);
        const source = addressKey(item.address);
        const payer = addressKey(feeAddress);
        const destination = addressKey(target);
        // Pairing removal can clear the address cache. The journal still protects all three address roles.
        const reused = this.db.prepare(`SELECT 1 FROM evm_jobs WHERE
            source IN (:payer, :target) OR payer IN (:source, :target) OR target IN (:source, :payer)
            OR (owner<>:owner AND (wallet=:wallet OR source=:source OR payer=:payer OR target=:target))
            LIMIT 1`).get({ ':source': source, ':payer': payer, ':target': destination, ':owner': owner, ':wallet': wallet });
        if (reused || this.db.prepare('SELECT 1 FROM sweep_jobs WHERE wallet=? AND owner<>? LIMIT 1').get(wallet, owner)
            || this.db.prepare('SELECT 1 FROM tron_jobs WHERE wallet=? AND owner<>? LIMIT 1').get(wallet, owner)) {
            throw new InputError('钱包归属或地址用途冲突，请为每个保管方分开使用收款、补费和总钱包地址。');
        }
        valid(new Set([source, payer, destination]).size === 3);
        return { source, payer, destination, owner };
    }

    check(wallet: string, intent: EvmIntent, previous: string | null): void {
        const { scope, item, from, nonce } = intent;
        const { source, payer, destination } = this.checkRoles(wallet, intent);
        const prior = this.db.prepare(`SELECT j.wallet, j.scope, j.receipt, j.target, j.payer, l.id AS leg, l.status, l.step
            FROM evm_jobs j JOIN evm_legs l ON l.job=j.id WHERE j.source=? ORDER BY l.rowid DESC LIMIT 1`)
            .get(source);
        if (!previous && prior) throw new InputError('该收款地址已有归集记录，请先核对原交易。');
        if (previous) {
            valid(prior && prior.wallet === wallet && prior.scope === scope.id && prior.receipt === item.ref &&
                prior.target === destination && prior.payer === payer && prior.leg === previous &&
                checkedStatus(JSON.parse(String(prior.status))).state === 'confirmed' &&
                ((prior.step === 'fund' && intent.step === 'token') || (prior.step === 'token' && intent.step === 'refund')));
        }
        // A missing status or a bare "confirmed" string must never unlock the shared fee sender.
        const legs = this.db.prepare('SELECT nonce,status FROM evm_legs WHERE sender=? ORDER BY nonce DESC').iterate(addressKey(from));
        for (const leg of legs) {
            const { state } = checkedStatus(JSON.parse(String(leg.status)));
            if (Number(leg.nonce) >= nonce || (state !== 'confirmed' && state !== 'failed')) {
                throw new InputError('该发送地址已有占用的 nonce 或未决交易，请先查链。');
            }
        }
    }

    save(wallet: string, archive: EvmArchive, sealed: Buffer, previous: string | null, expires: number): void {
        this.atomic(() => {
            const { id, job, intent, signed } = archive;
            const { scope, target, item, step, from, nonce, feeAddress } = intent;
            this.check(wallet, intent, previous);
            valid(sealed.length > 0 && Date.now() < expires);
            if (previous) {
                valid(this.db.prepare('SELECT 1 FROM evm_legs WHERE id=? AND job=?').get(previous, job));
            } else {
                valid(id === job && (step === 'eth' || step === 'fund' || step === 'token'));
                this.db.prepare('INSERT INTO evm_jobs(id,wallet,owner,scope,receipt,source,target,payer) VALUES(?,?,?,?,?,?,?,?)')
                    .run(job, wallet, custodian(scope), scope.id, item.ref, addressKey(item.address), addressKey(target), addressKey(feeAddress));
            }
            const initial = JSON.stringify({ state: 'unknown' });
            this.db.prepare('INSERT INTO evm_legs(id,job,step,sender,nonce,txid,sealed,status) VALUES(?,?,?,?,?,?,?,?)')
                .run(id, job, step, addressKey(from), nonce, signed.txid, sealed, initial);
            this.log(id, 'signed', initial);
            this.db.prepare('UPDATE addresses SET stale=1 WHERE scope=? AND ref=?').run(scope.id, item.ref);
        });
    }

    ids(wallet: string, job?: string): string[] {
        return this.db.prepare(`SELECT l.id FROM evm_legs l JOIN evm_jobs j ON l.job=j.id
            WHERE j.wallet=? AND (? IS NULL OR l.job=?) ORDER BY l.rowid DESC`).all(wallet, job ?? null, job ?? null)
            .map(row => String(row.id));
    }

    read(wallet: string, id: string) {
        ref(id);
        const row = this.db.prepare(`SELECT l.*,j.scope,j.receipt,j.owner,j.source,j.target,j.payer
            FROM evm_legs l JOIN evm_jobs j ON j.id=l.job WHERE j.wallet=? AND l.id=?`).get(wallet, id);
        valid(row && row.sealed instanceof Uint8Array);
        const status = checkedStatus(JSON.parse(String(row.status)));
        return { row, sealed: Buffer.from(row.sealed), status };
    }

    verify(wallet: string, archive: EvmArchive): EvmStatus {
        const { row, status } = this.read(wallet, archive.id);
        const { intent: i } = archive;
        valid(row.job === archive.job && row.step === i.step && row.txid === archive.signed.txid && row.nonce === i.nonce &&
            row.sender === addressKey(i.from) && row.source === addressKey(i.item.address) && row.target === addressKey(i.target)
            && row.payer === addressKey(i.feeAddress) && row.owner === custodian(i.scope) && row.scope === i.scope.id && row.receipt === i.item.ref);
        return status;
    }

    private log(id: string, event: string, details: string): void {
        this.db.prepare('INSERT INTO evm_events(leg,event,details,created) VALUES(?,?,?,?)')
            .run(id, event, details, new Date().toISOString());
    }

    record(wallet: string, id: string, event: 'blocked' | 'broadcast' | 'timeout' | 'observed' | 'retry', next: EvmStatus): EvmStatus {
        checkedStatus(next);
        this.atomic(() => {
            const prior = this.read(wallet, id).status;
            const status = evmState(prior, next);
            this.db.prepare('UPDATE evm_legs SET status=? WHERE id=?').run(JSON.stringify(status), id);
            this.log(id, event, JSON.stringify(next));
            this.read(wallet, id);
        });
        return this.read(wallet, id).status;
    }
}
