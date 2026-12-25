import type { DatabaseSync } from 'node:sqlite';
import type { Scope } from '../contracts.js';
import type { EvmIntent, EvmStatus } from './evm.js';
import { RevokeJournal } from './evm-revoke-journal.js';
import { accountHistory, accountTables, assertJournalOwner, custodian, deposits, freshDeposits, type ReceiptHistory } from './sweep-journal.js';
import { fields, hash, ref, valid } from './sync-protocol.js';
import { InputError } from './wallet.js';

export interface EvmArchive {
    id: string;
    job: string;
    created: string;
    intent: EvmIntent;
    signed: { raw: string; txid: string };
    cleanup?: { nodeUrl: string; signature: string };
}

function addressKey(address: string): string {
    return hash(address.toLowerCase());
}

// Both payments use the same signed fund operation. Give each one a unique slot in the existing journal.
export function evmLegStep(intent: EvmIntent): EvmIntent['step'] | 'topup' {
    return intent.step === 'fund' && intent.funded !== '0' ? 'topup' : intent.step;
}

// Status is outside the sealed archive. Never let it replace the authorized payee, scope or transaction fields.
export function checkedStatus(value: EvmStatus, feeLimit = 100000000000000000n): EvmStatus {
    const { state, height, blockHash, fee, confirmations } = value;
    if (height === undefined) {
        fields(value, ['state']);
        valid(state === 'unknown' || state === 'pending' || state === 'conflict');
    } else {
        fields(value, ['state', 'height', 'blockHash', 'fee', 'confirmations',
            ...(value.reconciledNativeLog === undefined ? [] : ['reconciledNativeLog'])]);
        valid(value.reconciledNativeLog === undefined || (value.reconciledNativeLog === true && state === 'confirmed'));
        valid(['pending', 'confirmed', 'failed', 'conflict'].includes(state) &&
            Number.isSafeInteger(height) && height > 0 &&
            typeof blockHash === 'string' && /^0x[0-9a-f]{64}$/.test(blockHash) && !/^0x0+$/.test(blockHash) &&
            typeof fee === 'string' && /^[1-9]\d{0,17}$/.test(fee) && BigInt(fee) <= feeLimit &&
            typeof confirmations === 'number' && Number.isSafeInteger(confirmations) && confirmations > 0);
    }
    return value;
}

export function evmState(prior: EvmStatus, next: EvmStatus): EvmStatus {
    // Keep conflicts with recorded block evidence closed even after a later successful observation.
    if (prior.state === 'conflict' && prior.blockHash === undefined && next.state === 'confirmed' && next.reconciledNativeLog === true) return next;
    const finalized = prior.state === 'confirmed' || prior.state === 'failed';
    const conflict = prior.state === 'conflict' ||
        (prior.blockHash && (prior.blockHash !== next.blockHash || prior.height !== next.height)) ||
        (finalized && (prior.state !== next.state || prior.fee !== next.fee));
    return conflict ? { ...prior, state: 'conflict' } : next;
}

// Each new deposit set starts its own job. Owner and nonce locks survive unpairing.
export class EvmJournal {
    readonly revocations: RevokeJournal;

    constructor(private readonly db: DatabaseSync) {
        accountTables(db, 'evm');
        db.exec(`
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
        this.revocations = new RevokeJournal(db);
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
        const source = addressKey(address);
        const result = accountHistory(this.db, 'evm', wallet, scope, source, checkedStatus);
        result.busy ||= this.revocations.occupied(source);
        return result;
    }

    occupied(wallet: string, scope: Scope, receipt: string): boolean {
        return !!this.db.prepare('SELECT 1 FROM evm_jobs WHERE wallet=? AND scope=? AND receipt=?')
            .get(wallet, scope.id, receipt);
    }

    firstConfirmation(id: string): number {
        const row = this.db.prepare(`SELECT created FROM evm_events WHERE leg=? AND event='observed'
            AND json_extract(details,'$.state')='confirmed' ORDER BY rowid LIMIT 1`).get(id);
        valid(row && typeof row.created === 'string' && Number.isFinite(Date.parse(row.created)));
        return Date.parse(row.created);
    }

    // A migrated history may include a late conflict on a previously confirmed sender.
    // Check custody for every restored job without applying the live nonce gate to historical signatures.
    checkRoles(wallet: string, intent: EvmIntent) {
        const { scope, target, item, feeAddress } = intent;
        const owner = assertJournalOwner(this.db, wallet, scope);
        const source = addressKey(item.address);
        const payer = addressKey(feeAddress);
        const destination = addressKey(target);
        // Pairing removal can clear the address cache. The journal still protects all three address roles.
        const reused = this.db.prepare(`SELECT 1 FROM evm_jobs WHERE
            source IN (:payer, :target) OR payer IN (:source, :target) OR target IN (:source, :payer)
            OR (owner<>:owner AND wallet<>:wallet AND (source=:source OR payer=:payer OR target=:target))
            OR (scope=:scope AND receipt=:receipt AND source<>:source)
            LIMIT 1`).get({ ':source': source, ':payer': payer, ':target': destination, ':owner': owner, ':wallet': wallet,
                ':scope': scope.id, ':receipt': item.ref });
        if (reused) {
            throw new InputError('钱包归属或地址用途冲突，请为每个保管方分开使用收款、补费和总钱包地址。');
        }
        valid(new Set([source, payer, destination]).size === 3);
        return { source, payer, destination, owner };
    }

    check(wallet: string, intent: EvmIntent, previous: string | null): void {
        const { scope, item, from, nonce } = intent;
        const { source, payer, destination } = this.checkRoles(wallet, intent);
        const prior = this.db.prepare(`SELECT j.wallet, j.scope, j.receipt, j.target, j.payer, j.deposits, l.id AS leg, l.status, l.step
            FROM evm_jobs j LEFT JOIN evm_legs l ON l.job=j.id WHERE j.source=? ORDER BY j.rowid DESC,l.rowid DESC LIMIT 1`)
            .get(source);
        const step = evmLegStep(intent);
        if (previous) valid(!this.revocations.occupied(source));
        if (!previous) valid(step !== 'topup');
        if (!previous && !prior) valid(!intent.previousSweep);
        if (!previous && prior && !freshDeposits(this.history(wallet, scope, item.address), intent)) {
            throw new InputError('该收款地址已有归集记录，请先核对原交易。');
        }
        if (previous) {
            valid(prior && prior.wallet === wallet && prior.scope === scope.id && prior.receipt === item.ref &&
                (prior.deposits === null || prior.deposits === deposits(intent)) &&
                prior.target === destination && prior.payer === payer && prior.leg === previous &&
                checkedStatus(JSON.parse(String(prior.status))).state === 'confirmed' &&
                ((prior.step === 'fund' && step === 'topup' && intent.allowTopUp === true) ||
                    ((prior.step === 'fund' || prior.step === 'topup') && step === 'token') ||
                    (prior.step === 'token' && step === 'refund')));
        }
        this.revocations.checkNonce(addressKey(from), nonce);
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
                this.db.prepare('INSERT INTO evm_jobs(id,wallet,owner,scope,receipt,source,target,payer,deposits) VALUES(?,?,?,?,?,?,?,?,?)')
                    .run(job, wallet, custodian(scope), scope.id, item.ref, addressKey(item.address), addressKey(target), addressKey(feeAddress), deposits(intent));
            }
            const initial = JSON.stringify({ state: 'unknown' });
            this.db.prepare('INSERT INTO evm_legs(id,job,step,sender,nonce,txid,sealed,status) VALUES(?,?,?,?,?,?,?,?)')
                .run(id, job, evmLegStep(intent), addressKey(from), nonce, signed.txid, sealed, initial);
            this.revocations.enqueue(archive);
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
        const row = this.db.prepare(`SELECT l.*,j.scope,j.receipt,j.owner,j.source,j.target,j.payer,j.deposits
            FROM evm_legs l JOIN evm_jobs j ON j.id=l.job WHERE j.wallet=? AND l.id=?`).get(wallet, id);
        valid(row && row.sealed instanceof Uint8Array);
        const status = checkedStatus(JSON.parse(String(row.status)));
        return { row, sealed: Buffer.from(row.sealed), status };
    }

    verify(wallet: string, archive: EvmArchive): EvmStatus {
        const { row, status } = this.read(wallet, archive.id);
        const { intent: i } = archive;
        valid((row.deposits === null || row.deposits === deposits(i)) &&
            row.job === archive.job && row.step === evmLegStep(i) && row.txid === archive.signed.txid && row.nonce === i.nonce &&
            row.sender === addressKey(i.from) && row.source === addressKey(i.item.address) && row.target === addressKey(i.target)
            && row.payer === addressKey(i.feeAddress) && row.owner === custodian(i.scope) && row.scope === i.scope.id && row.receipt === i.item.ref);
        this.revocations.verify(archive);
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
            this.revocations.observe(id, status);
            this.log(id, event, JSON.stringify(next));
            this.read(wallet, id);
        });
        return this.read(wallet, id).status;
    }
}
