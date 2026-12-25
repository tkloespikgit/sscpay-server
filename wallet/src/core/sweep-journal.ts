import type { DatabaseSync } from 'node:sqlite';
import { isDeepStrictEqual as same } from 'node:util';
import type { Scope } from '../contracts.js';
import { fields, hash, ref, timestamp, valid, type Item } from './sync-protocol.js';
import { InputError } from './wallet.js';
import type { ChainState, Spend } from './utxo.js';
import type { EvmIntent, EvmStatus } from './evm.js';
import type { TronIntent, TronStatus } from './tron.js';
import { mainnetDepth } from './mainnet.js';
import type { LocalBoundary } from './previous-sweep.js';

export interface ReceiptHistory {
    busy: boolean;
    consumed: Item['evidence'];
    last: (LocalBoundary & { id: string; fee?: string }) | null;
}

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

type AccountFamily = 'evm' | 'tron';

// Old rows without proof metadata keep their original locks. A verified wallet
// migration reconstructs that metadata from the signed archives.
export function accountTables(db: DatabaseSync, family: AccountFamily): void {
    const table = family + '_jobs';
    const columns = db.prepare(`PRAGMA table_info(${table})`).all();
    const schema = `(
        id TEXT PRIMARY KEY, wallet TEXT NOT NULL, owner TEXT NOT NULL, scope TEXT NOT NULL,
        receipt TEXT NOT NULL, source TEXT NOT NULL, target TEXT NOT NULL, payer TEXT NOT NULL, deposits TEXT
    )`;
    if (columns.length && !columns.some(c => c.name === 'deposits')) {
        db.exec('PRAGMA foreign_keys=OFF');
        try {
            db.exec('BEGIN IMMEDIATE');
            db.exec(`CREATE TABLE ${table}_new ${schema};
                INSERT INTO ${table}_new(rowid,id,wallet,owner,scope,receipt,source,target,payer)
                    SELECT rowid,id,wallet,owner,scope,receipt,source,target,payer FROM ${table};
                DROP TABLE ${table};
                ALTER TABLE ${table}_new RENAME TO ${table}`);
            valid(!db.prepare('PRAGMA foreign_key_check').get());
            db.exec('COMMIT');
        } catch (error) {
            if (db.isTransaction) db.exec('ROLLBACK');
            throw error;
        } finally {
            db.exec('PRAGMA foreign_keys=ON');
        }
    }
    db.exec(`CREATE TABLE IF NOT EXISTS ${table} ${schema};
        CREATE INDEX IF NOT EXISTS ${family}_source ON ${table}(source);
        CREATE INDEX IF NOT EXISTS ${family}_receipt ON ${table}(scope,receipt);
        CREATE INDEX IF NOT EXISTS ${family}_wallet ON ${table}(wallet)`);
}

function metadata(intent: EvmIntent | TronIntent) {
    return {
        evidence: intent.item.evidence.map(({ tx_hash, position, units }) => ({ tx_hash, position, units })),
        minimum: intent.minimum, branch: intent.scope.binding.source_fingerprint,
        contract: intent.scope.binding.contract_address, startHeight: Math.max(0, ...intent.proofs.map(p => p.height)),
        previousSweep: intent.previousSweep,
        ...('step' in intent && intent.step === 'eth'
            ? { reserve: String(BigInt(intent.snapshot.sourceWei) - BigInt(intent.units)) } : {}),
    };
}

export function deposits(intent: EvmIntent | TronIntent): string {
    return JSON.stringify(metadata(intent));
}

export function transferBoundary(data: ReturnType<typeof metadata>, txid: string, status: EvmStatus | TronStatus,
    nonce?: number): LocalBoundary {
    const boundary: LocalBoundary = {
        txid, height: status.height!, blockHash: status.blockHash!, startHeight: data.startHeight,
        consumed: data.evidence.map(e => e.tx_hash + ':' + e.position),
    };
    if (nonce !== undefined) {
        valid(typeof data.reserve === 'string' && BigInt(data.reserve) >= BigInt(status.fee!));
        boundary.remainingWei = String(BigInt(data.reserve) - BigInt(status.fee!));
        boundary.nonce = nonce + 1;
    }
    return boundary;
}

export function freshDeposits(history: ReceiptHistory, { item, previousSweep }: EvmIntent | TronIntent): boolean {
    if (history.busy || !history.last || !item.evidence.length) return false;
    const { id, fee, ...boundary } = history.last;
    if (!same(previousSweep, boundary)) return false;
    const key = (e: Item['evidence'][number]) => e.tx_hash.toLowerCase().replace(/^0x/, '') + ':' + e.position;
    const used = new Set(history.consumed.map(key));
    return item.evidence.every(entry => !used.has(key(entry)));
}

export function accountHistory<S extends EvmStatus | TronStatus>(db: DatabaseSync, family: AccountFamily,
    wallet: string, scope: Scope, source: string, check: (status: S) => S): ReceiptHistory {
    const result: ReceiptHistory = { busy: false, consumed: [], last: null };
    const jobs = db.prepare(`SELECT id,wallet,deposits FROM ${family}_jobs WHERE source=? ORDER BY rowid`).iterate(source);
    const legs = db.prepare(`SELECT id,step,status,txid${family === 'evm' ? ',nonce' : ''}
        FROM ${family}_legs WHERE job=? ORDER BY rowid`);
    for (const job of jobs) {
        if (job.wallet !== wallet || !job.deposits) {
            result.busy = true;
            continue;
        }
        const data = JSON.parse(String(job.deposits));
        const evidence: Item['evidence'] = data.evidence;
        if (data.branch !== scope.binding.source_fingerprint || data.contract !== scope.binding.contract_address ||
            !Array.isArray(evidence) || !evidence.length || !Number.isSafeInteger(data.minimum) || data.minimum < 1) {
            result.busy = true;
            continue;
        }
        let transferred = false;
        let delegated = false;
        let bandwidth = false;
        let expired = false;
        for (const leg of legs.iterate(job.id!)) {
            const status = check(JSON.parse(String(leg.status)));
            expired = status.state === 'expired';
            if (expired) continue;
            if (status.state !== 'confirmed' || status.confirmations! < Math.max(data.minimum, mainnetDepth(scope.binding.network))) {
                result.busy = true;
                continue;
            }
            if (leg.step === 'delegate') delegated = true;
            if (leg.step === 'reclaim') delegated = false;
            if (leg.step === 'delegateBandwidth') bandwidth = true;
            if (leg.step === 'reclaimBandwidth') bandwidth = false;
            if (leg.step !== 'eth' && leg.step !== 'token') continue;
            valid(!transferred);
            transferred = true;
            result.consumed.push(...evidence);
            const boundary = transferBoundary(data, String(leg.txid), status, leg.step === 'eth' ? Number(leg.nonce) : undefined);
            result.last = { ...boundary, id: String(leg.id), fee: status.fee! };
        }
        if (!transferred || delegated || bandwidth || expired) result.busy = true;
    }
    return result;
}

export function custodian(scope: Scope): string {
    return hash(JSON.stringify([scope.origin, scope.binding.owner]));
}

// Keep the original owner in every sealed record. A local range and the one
// paired custodian may coexist on this wallet, including after unpairing.
export function assertJournalOwner(db: DatabaseSync, wallet: string, scope: Scope): string {
    const owner = custodian(scope);
    const local = hash(JSON.stringify(['local', 'local:' + wallet]));
    if (scope.origin === 'local') valid(owner === local && scope.binding.merchant_id === 'local');
    const paired = db.prepare(`SELECT owner FROM sweep_jobs WHERE wallet=? AND owner<>?
        UNION SELECT owner FROM evm_jobs WHERE wallet=? AND owner<>?
        UNION SELECT owner FROM tron_jobs WHERE wallet=? AND owner<>?
        UNION SELECT owner FROM tron_stakes WHERE wallet=? AND owner<>? LIMIT 2`)
        .all(wallet, local, wallet, local, wallet, local, wallet, local);
    if (paired.length > 1 || (owner !== local && paired.length && paired[0]!.owner !== owner)) {
        throw new InputError('该钱包已归属另一保管方，请分别保管资金。');
    }
    return owner;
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
        const columns = db.prepare('PRAGMA table_info(sweep_inputs)').all();
        for (const name of ['source', 'units']) {
            if (!columns.some(c => c.name === name)) db.exec(`ALTER TABLE sweep_inputs ADD COLUMN ${name} TEXT`);
        }
        db.exec('CREATE INDEX IF NOT EXISTS sweep_input_source ON sweep_inputs(network,source)');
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

    history(wallet: string, scope: Scope, address: string): ReceiptHistory {
        const result: ReceiptHistory = { busy: false, consumed: [], last: null };
        const rows = this.db.prepare(`SELECT i.txid,i.vout,i.units,j.id,j.txid AS transfer,j.state
            FROM sweep_inputs i JOIN sweep_jobs j ON i.job=j.id
            WHERE i.network=? AND i.source=? AND j.wallet=? ORDER BY j.rowid`)
            .iterate(scope.binding.network, hash(address), wallet);
        for (const row of rows) {
            const status = checkedSweepState(JSON.parse(String(row.state)));
            if (status.state !== 'confirmed' || status.confirmations! < mainnetDepth(scope.binding.network)) {
                result.busy = true;
                continue;
            }
            result.consumed.push({ tx_hash: String(row.txid), position: 'vout:' + row.vout, units: String(row.units) });
            if (!result.last || result.last.id !== row.id) {
                result.last = { id: String(row.id), txid: String(row.transfer), height: status.height!,
                    blockHash: status.blockHash!, consumed: [] };
            }
            result.last.consumed!.push(row.txid + ':vout:' + row.vout);
        }
        return result;
    }

    hasSignedInput(wallet: string, scope: Scope, item: Item): boolean {
        const network = scope.binding.network;
        if (scope.offline || !['bitcoin-testnet', 'litecoin-testnet', 'bitcoin-mainnet', 'litecoin-mainnet'].includes(network) || !item.evidence.length) return false;
        const used = this.db.prepare(`SELECT 1 FROM sweep_inputs i JOIN sweep_jobs j ON j.id=i.job
            WHERE i.network=? AND i.txid=? AND i.vout=? AND j.wallet=?`);
        return item.evidence.some(event => event.position.startsWith('vout:') &&
            !!used.get(network, event.tx_hash, Number(event.position.slice(5)), wallet));
    }

    private checkTarget(wallet: string, scope: Scope, spend: Spend): string {
        const owner = assertJournalOwner(this.db, wallet, scope);
        const shared = this.db.prepare('SELECT 1 FROM sweep_jobs WHERE network=? AND destination=? AND wallet<>? AND owner<>? LIMIT 1')
            .get(scope.binding.network, hash(spend.target), wallet, owner);
        if (shared) throw new InputError('该钱包或总钱包地址已用于另一保管方，请分别保管资金。');
        return owner;
    }

    checkArchive(wallet: string, scope: Scope, spend: Spend): void {
        this.checkTarget(wallet, scope, spend);
        const network = scope.binding.network;
        const busy = this.db.prepare(`SELECT 1 FROM sweep_inputs WHERE network=? AND txid=? AND vout=?
            AND (expires IS NULL OR expires>?)`);
        for (const input of spend.inputs) {
            if (busy.get(network, input.txid, input.vout, Date.now())) {
                throw new InputError('已有归集记录占用所选输入，请先在归集记录中核查原交易。');
            }
        }
    }

    check(wallet: string, scope: Scope, spend: Spend): void {
        this.checkArchive(wallet, scope, spend);
        for (const address of new Set(spend.inputs.map(i => i.address))) {
            if (this.history(wallet, scope, address).busy) {
                throw new InputError('已有归集记录占用该地址，请先在归集记录中核查原交易。');
            }
        }
    }

    reserve(wallet: string, scope: Scope, id: string, spend: Spend, expires: number): void {
        this.atomic(() => {
            this.check(wallet, scope, spend);
            this.db.prepare('DELETE FROM sweep_inputs WHERE expires<=?').run(Date.now());
            const hold = this.db.prepare('INSERT INTO sweep_inputs(network,txid,vout,job,expires,source,units) VALUES(?,?,?,?,?,?,?)');
            for (const input of spend.inputs) hold.run(scope.binding.network, input.txid, input.vout, id, expires, hash(input.address), input.units);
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
            const owner = this.checkTarget(wallet, scope, spend);
            const network = scope.binding.network;
            const now = new Date().toISOString();
            const state: ChainState = { state: 'unknown' };
            const held = this.db.prepare('SELECT source,units FROM sweep_inputs WHERE network=? AND txid=? AND vout=? AND job=?');
            for (const input of spend.inputs) {
                const row = held.get(network, input.txid, input.vout, id);
                valid(row && row.source === hash(input.address) && row.units === input.units);
                valid(!this.history(wallet, scope, input.address).busy);
            }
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
