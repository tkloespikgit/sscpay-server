import type { DatabaseSync } from 'node:sqlite';
import { checkedStatus, evmState, type EvmArchive } from './evm-journal.js';
import { verifyRevokeBatch, verifyRevokeItem } from './evm-revoke-sign.js';
import { revokeBatchSize, revokeGroupKey, type RevokeBatch, type RevokeItem, type RevokePlan } from './evm-revoke.js';
import type { EvmStatus } from './evm.js';
import { fields, hash, ref, valid } from './sync-protocol.js';
import { InputError } from './wallet.js';

interface Task {
    id: string;
    readyAt: number | null;
    batch: string | null;
}

interface Info {
    state: 'watching' | 'waiting' | 'pending' | 'cleared' | 'conflict';
    txid?: string;
    fee?: string;
    readyAt?: number;
}

function final(status: EvmStatus): boolean {
    return status.state === 'confirmed' || status.state === 'failed';
}

function digest({ id, intent, signed, signature }: RevokeItem): string {
    return hash(JSON.stringify([id, intent, signed, signature]));
}

function statusOf(json: unknown, limit?: unknown): EvmStatus {
    const value = JSON.parse(String(json));
    return limit == null ? checkedStatus(value) : checkedStatus(value, BigInt(String(limit)));
}

// The RPC URL and pre-signed authorization live only in the sealed sweep archive.
// Once attached to a signed batch, a task can never be picked for another signature.
export class RevokeJournal {
    constructor(private readonly db: DatabaseSync) {
        db.exec(`
            CREATE TABLE IF NOT EXISTS evm_revoke_batches (
                txid TEXT PRIMARY KEY, wallet TEXT NOT NULL, sender TEXT NOT NULL, nonce INTEGER NOT NULL,
                sealed BLOB NOT NULL, status TEXT NOT NULL, created INTEGER NOT NULL, minimum INTEGER NOT NULL,
                fee_limit TEXT NOT NULL,
                UNIQUE(sender,nonce)
            );
            CREATE INDEX IF NOT EXISTS evm_revoke_wallet ON evm_revoke_batches(wallet);
            CREATE TABLE IF NOT EXISTS evm_revoke_tasks (
                leg TEXT PRIMARY KEY REFERENCES evm_legs(id), digest TEXT NOT NULL, node TEXT NOT NULL,
                ready_at INTEGER, needs_review INTEGER NOT NULL DEFAULT 0, batch TEXT REFERENCES evm_revoke_batches(txid), cleared_at INTEGER
            );
            CREATE INDEX IF NOT EXISTS evm_revoke_open ON evm_revoke_tasks(batch) WHERE cleared_at IS NULL;
            CREATE TABLE IF NOT EXISTS evm_revoke_events (
                txid TEXT NOT NULL REFERENCES evm_revoke_batches(txid), status TEXT NOT NULL,
                cleared TEXT NOT NULL, created INTEGER NOT NULL
            );
        `);
    }

    private atomic(operation: () => void): void {
        this.db.exec('BEGIN IMMEDIATE');
        try {
            operation();
            this.db.exec('COMMIT');
        } catch (error) {
            this.db.exec('ROLLBACK');
            throw error;
        }
    }

    // Called within the transaction inserting the original signed sweep.
    enqueue({ id, job, intent, signed, cleanup }: EvmArchive): void {
        if (!intent.sponsor) return valid(cleanup === undefined);
        valid(this.db.isTransaction && id === job && cleanup);
        fields(cleanup, ['nodeUrl', 'signature']);
        valid(typeof cleanup.nodeUrl === 'string' && cleanup.nodeUrl.length > 0);
        const item = { id, intent, signed, signature: cleanup.signature };
        verifyRevokeItem(item);
        this.db.prepare('INSERT INTO evm_revoke_tasks(leg,digest,node) VALUES(?,?,?)')
            .run(id, digest(item), hash(cleanup.nodeUrl));
    }

    verify({ id, intent, signed, cleanup }: EvmArchive): void {
        if (!intent.sponsor) return valid(cleanup === undefined);
        const row = this.db.prepare('SELECT digest,node FROM evm_revoke_tasks WHERE leg=?').get(id);
        // Migrated and older archives have no usable pre-signed authorization.
        if (!cleanup) return valid(!row);
        valid(row && row.digest === digest({ id, intent, signed, signature: cleanup.signature }) &&
            row.node === hash(cleanup.nodeUrl));
    }

    observe(id: string, status: EvmStatus): void {
        if (!final(status)) return;
        valid(this.db.isTransaction);
        this.db.prepare('UPDATE evm_revoke_tasks SET ready_at=? WHERE leg=? AND ready_at IS NULL')
            .run(Date.now(), id);
    }

    occupied(source: string): boolean {
        return !!this.db.prepare(`SELECT 1 FROM evm_jobs j JOIN evm_revoke_tasks t ON t.leg=j.id
            WHERE j.source=? AND t.cleared_at IS NULL LIMIT 1`).get(source);
    }

    hasPending(wallet?: string, nodeUrl?: string): boolean {
        const node = nodeUrl === undefined ? null : hash(nodeUrl);
        return !!this.db.prepare(`SELECT 1 FROM evm_revoke_tasks t JOIN evm_jobs j ON j.id=t.leg
            WHERE t.cleared_at IS NULL AND (? IS NULL OR j.wallet=?) AND (? IS NULL OR t.node=?) LIMIT 1`)
            .get(wallet ?? null, wallet ?? null, node, node);
    }

    ensureSettled(wallet: string): void {
        if (this.hasPending(wallet)) throw new InputError('请先完成 Sepolia 代付地址的委托撤销并查链确认。');
    }

    tasks(wallet: string): Task[] {
        const rows = this.db.prepare(`SELECT t.leg,t.ready_at,t.batch,l.status FROM evm_revoke_tasks t
            JOIN evm_jobs j ON j.id=t.leg JOIN evm_legs l ON l.id=t.leg
            WHERE j.wallet=? AND t.cleared_at IS NULL ORDER BY t.ready_at,t.rowid`).all(wallet);
        return rows.map(row => {
            ref(row.leg);
            const readyAt = final(statusOf(row.status)) ? row.ready_at : null;
            valid(readyAt === null || (typeof readyAt === 'number' && Number.isSafeInteger(readyAt) && readyAt > 0));
            valid(row.batch === null || typeof row.batch === 'string');
            return { id: row.leg, readyAt, batch: row.batch };
        });
    }

    info(wallet: string, id: string): Info | undefined {
        const task = this.db.prepare(`SELECT t.ready_at,t.batch,t.cleared_at,t.needs_review,l.status,b.status AS batch_status,b.fee_limit
            FROM evm_revoke_tasks t JOIN evm_jobs j ON j.id=t.leg JOIN evm_legs l ON l.id=t.leg
            LEFT JOIN evm_revoke_batches b ON b.txid=t.batch AND b.wallet=j.wallet WHERE j.wallet=? AND t.leg=?`)
            .get(wallet, id);
        if (!task) return;
        const original = statusOf(task.status);
        const batch = task.batch ? statusOf(task.batch_status, task.fee_limit) : null;
        const state = original.state === 'conflict' || batch?.state === 'conflict' ? 'conflict' :
            task.cleared_at !== null ? 'cleared' : batch ? final(batch) ? 'conflict' : 'pending' :
            task.needs_review ? 'conflict' : task.ready_at === null ? 'watching' : 'waiting';
        return { state, ...(batch ? { txid: String(task.batch) } : {}), ...(batch?.fee ? { fee: batch.fee } : {}),
            ...(task.ready_at === null ? {} : { readyAt: Number(task.ready_at) }) };
    }

    pending(wallet: string, includeConflicts = false) {
        const rows = this.db.prepare(`SELECT b.* FROM evm_revoke_batches b WHERE b.wallet=? AND EXISTS (
            SELECT 1 FROM evm_revoke_tasks t WHERE t.batch=b.txid AND t.cleared_at IS NULL) ORDER BY b.rowid`).all(wallet);
        return rows.flatMap(row => {
            const status = statusOf(row.status, row.fee_limit);
            if (!includeConflicts && (final(status) || status.state === 'conflict')) return [];
            valid(typeof row.txid === 'string' && row.sealed instanceof Uint8Array && row.sealed.length &&
                typeof row.created === 'number' && Number.isSafeInteger(row.created));
            return [{ txid: row.txid, sealed: Buffer.from(row.sealed), status, created: row.created }];
        });
    }

    // Both journals recheck this gate under BEGIN IMMEDIATE before committing signed bytes.
    checkNonce(sender: string, nonce: number): void {
        valid(Number.isSafeInteger(nonce) && nonce >= 0);
        const rows = this.db.prepare(`SELECT nonce,status,1 AS minimum,NULL AS fee_limit FROM evm_legs WHERE sender=?
            UNION ALL SELECT nonce,status,minimum,fee_limit FROM evm_revoke_batches WHERE sender=?`).iterate(sender, sender);
        for (const row of rows) {
            const status = statusOf(row.status, row.fee_limit);
            valid(typeof row.nonce === 'number' && Number.isSafeInteger(row.nonce) && row.nonce >= 0);
            if (row.nonce >= nonce || !final(status) || status.confirmations! < Number(row.minimum)) {
                throw new InputError('该发送地址已有占用的 nonce 或未决交易，请先查链。');
            }
        }
    }

    check(wallet: string, { nonce, items }: RevokePlan): void {
        valid(items.length > 0 && items.length <= revokeBatchSize && new Set(items.map(i => i.id)).size === items.length);
        const first = items[0]!.intent;
        const sender = hash(first.feeAddress.toLowerCase());
        this.checkNonce(sender, nonce);
        const find = this.db.prepare(`SELECT t.digest,l.status,l.txid,l.nonce FROM evm_revoke_tasks t
            JOIN evm_jobs j ON j.id=t.leg JOIN evm_legs l ON l.id=t.leg
            WHERE j.wallet=? AND j.scope=? AND t.leg=? AND l.sender=? AND t.ready_at IS NOT NULL
            AND t.batch IS NULL AND t.cleared_at IS NULL`);
        for (const item of items) {
            const row = find.get(wallet, first.scope.id, item.id, sender);
            valid(row && item.intent.sponsor && revokeGroupKey(item.intent) === revokeGroupKey(first) &&
                row.digest === digest(item) && row.txid === item.signed.txid && row.nonce === item.intent.nonce);
            const status = statusOf(row.status);
            valid(final(status) && status.confirmations! >= item.intent.minimum);
        }
    }

    save(wallet: string, batch: RevokeBatch, sealed: Buffer): void {
        verifyRevokeBatch(batch);
        valid(sealed.length > 0);
        const { plan, signed: { txid } } = batch;
        this.atomic(() => {
            this.check(wallet, plan);
            const sender = hash(plan.items[0]!.intent.feeAddress.toLowerCase());
            const now = Date.now();
            const initial = JSON.stringify({ state: 'unknown' });
            const minimum = Math.max(...plan.items.map(i => i.intent.minimum));
            this.db.prepare(`INSERT INTO evm_revoke_batches(txid,wallet,sender,nonce,sealed,status,created,minimum,fee_limit)
                VALUES(?,?,?,?,?,?,?,?,?)`).run(txid, wallet, sender, plan.nonce, sealed, initial, now, minimum,
                    String(BigInt(plan.gasLimit) * BigInt(plan.maxFeePerGas)));
            const attach = this.db.prepare('UPDATE evm_revoke_tasks SET batch=? WHERE leg=? AND batch IS NULL AND cleared_at IS NULL');
            for (const item of plan.items) valid(attach.run(txid, item.id).changes === 1);
            this.db.prepare('INSERT INTO evm_revoke_events(txid,status,cleared,created) VALUES(?,?,?,?)').run(txid, initial, '[]', now);
        });
    }

    flagConflicts(wallet: string, ids: string[]): void {
        this.atomic(() => {
            const flag = this.db.prepare(`UPDATE evm_revoke_tasks SET needs_review=1 WHERE leg=? AND batch IS NULL
                AND cleared_at IS NULL AND ready_at IS NOT NULL AND leg IN (SELECT id FROM evm_jobs WHERE wallet=?)`);
            for (const id of ids) valid(flag.run(id, wallet).changes === 1);
        });
    }

    // A pre-signed authorization may have already been consumed by another transaction.
    cleared(wallet: string, ids: string[]): void {
        this.atomic(() => {
            const find = this.db.prepare(`SELECT l.status,j.deposits FROM evm_jobs j JOIN evm_legs l ON l.id=j.id
                WHERE j.wallet=? AND l.id=?`);
            const clear = this.db.prepare(`UPDATE evm_revoke_tasks SET cleared_at=? WHERE leg=? AND batch IS NULL
                AND ready_at IS NOT NULL AND cleared_at IS NULL`);
            for (const id of ids) {
                const row = find.get(wallet, id);
                valid(row);
                const status = statusOf(row.status);
                valid(final(status) && status.confirmations! >= JSON.parse(String(row.deposits)).minimum &&
                    clear.run(Date.now(), id).changes === 1);
            }
        });
    }

    record(wallet: string, txid: string, status: EvmStatus, cleared: string[]): void {
        valid(!status.reconciledNativeLog && new Set(cleared).size === cleared.length);
        this.atomic(() => {
            const prior = this.db.prepare('SELECT status,minimum,fee_limit FROM evm_revoke_batches WHERE wallet=? AND txid=?').get(wallet, txid);
            valid(prior && (!final(status) || status.confirmations! >= Number(prior.minimum)));
            checkedStatus(status, BigInt(String(prior.fee_limit)));
            const previous = statusOf(prior.status, prior.fee_limit);
            const next = evmState(previous, status);
            const now = Date.now();
            const newlyCleared: string[] = [];
            if (next.state === 'conflict') {
                this.db.prepare('UPDATE evm_revoke_tasks SET cleared_at=NULL WHERE batch=?').run(txid);
            } else if (cleared.length) {
                valid(final(next));
                const find = this.db.prepare('SELECT cleared_at FROM evm_revoke_tasks WHERE leg=? AND batch=?');
                const clear = this.db.prepare('UPDATE evm_revoke_tasks SET cleared_at=? WHERE leg=? AND batch=?');
                for (const id of cleared) {
                    const task = find.get(id, txid);
                    valid(task);
                    if (task.cleared_at !== null) continue;
                    clear.run(now, id, txid);
                    newlyCleared.push(id);
                }
            }
            // A partial batch can be checked repeatedly for days. Log only progress once it is final.
            if (final(previous) && final(next) && !newlyCleared.length) return;
            const updated = JSON.stringify(next);
            if (prior.status === updated && !newlyCleared.length) return;
            this.db.prepare('UPDATE evm_revoke_batches SET status=? WHERE txid=?').run(updated, txid);
            this.db.prepare('INSERT INTO evm_revoke_events(txid,status,cleared,created) VALUES(?,?,?,?)')
                .run(txid, updated, JSON.stringify(newlyCleared), now);
        });
    }
}
