import type { DatabaseSync } from 'node:sqlite';
import type { Scope } from '../contracts.js';
import { fields, hash, ref, timestamp, valid, type Item } from './sync-protocol.js';
import { InputError } from './wallet.js';
import type { ChainState, Spend } from './utxo.js';

interface StoredJob {
    id: string;
    txid: string;
    owner: string;
    scope: string;
    destination: string;
    state: ChainState;
    updated: string;
    sealed: Buffer;
}

export function custodian(scope: Scope): string {
    return hash(JSON.stringify([scope.origin, scope.binding.owner]));
}

export function checkedSweepState(state: ChainState): ChainState {
    fields(state, state.blockHash === undefined ? ['state'] : ['state','height','blockHash','confirmations']);
    valid(['confirmed', 'conflict', 'unknown', 'pending'].includes(state.state));
    if (state.blockHash !== undefined) {
        ref(state.blockHash);
        valid(Number.isSafeInteger(state.height) && state.height! > 0 && Number.isSafeInteger(state.confirmations) &&
            state.confirmations! > 0 && state.state !== 'unknown');
    }
    valid(state.state !== 'confirmed' || (state.confirmations ?? 0) >= 3);
    return state;
}

export function sweepState(prior: ChainState, next: ChainState): ChainState {
    const changedBlock = !!prior.blockHash && (prior.blockHash !== next.blockHash || prior.height !== next.height);
    const conflict = prior.state === 'conflict' || changedBlock ||
        (prior.state === 'confirmed' && next.state !== 'confirmed');
    return conflict ? { ...prior, state: 'conflict' } : next;
}

// Device revocation and cache resets must never cascade to a signed payment or its inputs.
export class SweepJournal {
    constructor(private readonly db: DatabaseSync) {
        db.exec(`
            PRAGMA synchronous=FULL;
            CREATE TABLE IF NOT EXISTS sweep_jobs (
                id TEXT PRIMARY KEY, wallet TEXT NOT NULL, scope TEXT NOT NULL,
                owner TEXT NOT NULL, network TEXT NOT NULL, destination TEXT NOT NULL,
                txid TEXT NOT NULL, sealed BLOB NOT NULL, state TEXT NOT NULL, updated TEXT NOT NULL,
                UNIQUE(network,txid)
            );
            CREATE INDEX IF NOT EXISTS sweep_wallet ON sweep_jobs(wallet,network);
            CREATE TABLE IF NOT EXISTS sweep_inputs (
                network TEXT NOT NULL, txid TEXT NOT NULL, vout INTEGER NOT NULL,
                job TEXT NOT NULL, expires INTEGER, PRIMARY KEY(network,txid,vout)
            );
            CREATE TABLE IF NOT EXISTS sweep_events (
                job TEXT NOT NULL REFERENCES sweep_jobs(id), event TEXT NOT NULL,
                details TEXT NOT NULL, created TEXT NOT NULL
            );
            CREATE INDEX IF NOT EXISTS sweep_event_job ON sweep_events(job);
            CREATE INDEX IF NOT EXISTS sweep_input_job ON sweep_inputs(job);
        `);
    }

    private atomic(write: () => void): void {
        this.db.exec('BEGIN IMMEDIATE');
        try {
            write();
            this.db.exec('COMMIT');
        } catch (error) {
            this.db.exec('ROLLBACK');
            throw error;
        }
    }

    hasSignedInput(wallet: string, scope: Scope, item: Item): boolean {
        const network = scope.binding.network;
        if (scope.offline || !['bitcoin-testnet', 'litecoin-testnet', 'bitcoin-mainnet', 'litecoin-mainnet'].includes(network) || !item.evidence.length) return false;
        const used = this.db.prepare(`SELECT 1 FROM sweep_inputs i JOIN sweep_jobs j ON j.id=i.job
            WHERE i.network=? AND i.txid=? AND i.vout=? AND j.wallet=? AND j.scope=?`);
        return item.evidence.some(event => event.position.startsWith('vout:') &&
            !!used.get(network, event.tx_hash, Number(event.position.slice(5)), wallet, scope.id));
    }

    check(wallet: string, scope: Scope, spend: Spend): void {
        const owner = custodian(scope);
        const network = scope.binding.network;
        const pinned = this.db.prepare('SELECT 1 FROM sweep_jobs WHERE wallet=? AND owner<>? LIMIT 1').get(wallet, owner)
            || this.db.prepare('SELECT 1 FROM tron_jobs WHERE wallet=? AND owner<>? LIMIT 1').get(wallet, owner)
            || this.db.prepare('SELECT 1 FROM evm_jobs WHERE wallet=? AND owner<>? LIMIT 1').get(wallet, owner);
        const shared = this.db.prepare('SELECT 1 FROM sweep_jobs WHERE network=? AND destination=? AND owner<>? LIMIT 1')
            .get(network, hash(spend.target), owner);
        if (pinned || shared) throw new InputError('该钱包或总钱包地址已用于另一保管方，请分别保管资金。');
        const busy = this.db.prepare(`SELECT 1 FROM sweep_inputs WHERE network=? AND txid=? AND vout=?
            AND (expires IS NULL OR expires>?)`);
        for (const input of spend.inputs) {
            if (busy.get(network, input.txid, input.vout, Date.now())) {
                throw new InputError('已有归集记录占用所选输入，请先在归集记录中核查原交易。');
            }
        }
    }

    reserve(wallet: string, scope: Scope, id: string, spend: Spend, expires: number): void {
        this.atomic(() => {
            this.check(wallet, scope, spend);
            this.db.prepare('DELETE FROM sweep_inputs WHERE expires<=?').run(Date.now());
            const hold = this.db.prepare('INSERT INTO sweep_inputs(network,txid,vout,job,expires) VALUES(?,?,?,?,?)');
            for (const input of spend.inputs) hold.run(scope.binding.network, input.txid, input.vout, id, expires);
        });
    }

    releaseUnsigned(id: string): void {
        this.db.prepare('DELETE FROM sweep_inputs WHERE job=? AND expires IS NOT NULL').run(id);
    }

    private event(id: string, event: string, state: ChainState, now: string): void {
        this.db.prepare('INSERT INTO sweep_events(job,event,details,created) VALUES(?,?,?,?)')
            .run(id, event, JSON.stringify(state), now);
    }

    save(wallet: string, scope: Scope, id: string, spend: Spend, txid: string, sealed: Buffer): void {
        this.atomic(() => {
            const owner = custodian(scope);
            const network = scope.binding.network;
            const now = new Date().toISOString();
            valid(!this.db.prepare('SELECT 1 FROM sweep_jobs WHERE wallet=? AND owner<>? LIMIT 1').get(wallet, owner));
            valid(!this.db.prepare('SELECT 1 FROM evm_jobs WHERE wallet=? AND owner<>? LIMIT 1').get(wallet, owner));
            valid(!this.db.prepare('SELECT 1 FROM tron_jobs WHERE wallet=? AND owner<>? LIMIT 1').get(wallet, owner));
            valid(!this.db.prepare('SELECT 1 FROM sweep_jobs WHERE network=? AND destination=? AND owner<>? LIMIT 1')
                .get(network, hash(spend.target), owner));
            const state: ChainState = { state: 'unknown' };
            const locked = this.db.prepare('UPDATE sweep_inputs SET expires=NULL WHERE job=? AND expires>?').run(id, Date.now());
            valid(locked.changes === spend.inputs.length && sealed.length > 0);
            this.db.prepare(`INSERT INTO sweep_jobs(id,wallet,scope,owner,network,destination,txid,sealed,state,updated)
                VALUES(?,?,?,?,?,?,?,?,?,?)`).run(id, wallet, scope.id, owner, network, hash(spend.target), txid, sealed, JSON.stringify(state), now);
            this.event(id, 'signed', state, now);
            const invalidate = this.db.prepare('UPDATE addresses SET stale=1 WHERE scope=? AND idx=?');
            for (const input of spend.inputs) invalidate.run(scope.id, input.index);
        });
    }

    ids(wallet: string): string[] {
        return this.db.prepare('SELECT id FROM sweep_jobs WHERE wallet=? ORDER BY rowid DESC').all(wallet).map(row => String(row.id));
    }

    latest(wallet: string, network: string): string | null {
        const row = this.db.prepare('SELECT id FROM sweep_jobs WHERE wallet=? AND network=? ORDER BY rowid DESC LIMIT 1')
            .get(wallet, network);
        return row ? String(row.id) : null;
    }

    read(wallet: string, id: string): StoredJob {
        const row = this.db.prepare('SELECT * FROM sweep_jobs WHERE wallet=? AND id=?').get(wallet, id);
        valid(row && row.sealed instanceof Uint8Array);
        const state = checkedSweepState(JSON.parse(String(row.state)));
        timestamp(row.updated);
        return { id, state, updated: String(row.updated), sealed: Buffer.from(row.sealed), txid: String(row.txid),
            owner: String(row.owner), scope: String(row.scope), destination: String(row.destination) };
    }

    record(wallet: string, id: string, event: 'blocked' | 'broadcast' | 'retry' | 'observed' | 'timeout', next: ChainState): void {
        this.atomic(() => {
            const prior = this.read(wallet, id).state;
            const state = sweepState(prior, next);
            const now = new Date().toISOString();
            this.db.prepare('UPDATE sweep_jobs SET state=?,updated=? WHERE wallet=? AND id=?').run(JSON.stringify(state), now, wallet, id);
            this.event(id, event, next, now);
        });
    }
}
