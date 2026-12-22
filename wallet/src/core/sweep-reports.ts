import type { DatabaseSync } from 'node:sqlite';
import type { Scope } from '../contracts.js';
import type { EvmArchive } from './evm-journal.js';
import { verifyEvmArchive } from './evm-sign.js';
import { mainnetDepth } from './mainnet.js';
import { verifyIntent, type Intent } from './sign-request.js';
import { custodian } from './sweep-journal.js';
import type { SecretStorage } from './sync.js';
import {
    fields, hash, pairingCurrent, parseJson, ref, signedRequest, timestamp, valid,
    type Item, type SweepReport, type Transport,
} from './sync-protocol.js';
import type { SyncStore } from './sync-store.js';
import type { TronArchive } from './tron-journal.js';
import { checkTronRecord, verifyTron } from './tron-sign.js';
import type { Signed } from './utxo.js';
import { verifySigned } from './utxo-sign.js';
import type { PublicWallet } from './wallet.js';

type Family = 'sweep' | 'evm' | 'tron';
interface Pending {
    family: Family;
    id: string;
    sent: number[];
}
interface Transfer {
    scope: Scope;
    txid: string;
    shares: { item: Item; units: string }[];
    confirmed: () => boolean;
}

// A single BTC/LTC payment can consume multiple inputs at several order addresses.
// Allocate the actual output by input value. Cumulative division keeps every satoshi accounted for.
function shares(intent: Intent, signed: Signed): Transfer['shares'] {
    let gross = 0n;
    let allocated = 0n;
    return intent.items.map(item => {
        for (const input of intent.spend.inputs) if (input.index === item.index) gross += BigInt(input.units);
        const subtotal = BigInt(signed.output) * gross / BigInt(signed.total);
        const units = String(subtotal - allocated);
        allocated = subtotal;
        return { item, units };
    });
}

// Derive the report exclusively from the locally verified signed transfer. Funding, delegation,
// change recovery and failed legs must never appear as incoming funds at the treasury.
async function transfer(store: SyncStore, wallet: PublicWallet, secrets: SecretStorage,
    { id, family }: Pending): Promise<Transfer> {
    const walletId = wallet.summary.id;
    if (family === 'evm') {
        const record: EvmArchive = JSON.parse(await secrets.unseal(store.evm.read(walletId, id).sealed));
        const { intent, signed } = record;
        valid(record.id === id && (intent.step === 'eth' || intent.step === 'token'));
        verifyEvmArchive(wallet, intent, signed);
        return { scope: intent.scope, txid: signed.txid.slice(2), shares: [{ item: intent.item, units: intent.units }],
            confirmed: () => {
                const status = store.evm.verify(walletId, record);
                return status.state === 'confirmed' && status.confirmations! >= intent.minimum;
            } };
    }
    if (family === 'tron') {
        const record: TronArchive = JSON.parse(await secrets.unseal(store.tron.read(walletId, id).sealed));
        const { intent, signed } = record;
        valid(record.id === id && intent.tx.step === 'token');
        checkTronRecord(wallet, intent);
        verifyTron(intent, signed);
        return { scope: intent.scope, txid: signed.txid, shares: [{ item: intent.item, units: intent.tx.units }],
            confirmed: () => {
                const status = store.tron.verify(walletId, record);
                return status.state === 'confirmed' && status.confirmations! >= intent.minimum;
            } };
    }
    const row = store.journal.read(walletId, id);
    const record: Intent & { id: string; signed: Signed } = JSON.parse(await secrets.unseal(row.sealed));
    const { scope, spend, signed } = record;
    valid(record.id === id && row.txid === signed.txid && row.scope === scope.id &&
        row.owner === custodian(scope) && row.destination === hash(spend.target));
    verifyIntent(wallet, record);
    verifySigned(spend, signed);
    return { scope, txid: signed.txid, shares: shares(record, signed),
        confirmed: () => {
            const state = store.journal.read(walletId, id).state;
            return state.state === 'confirmed' && state.confirmations! >= mainnetDepth(scope.binding.network);
        } };
}

function matches(source: Scope, destination: Scope): boolean {
    if (destination.offline || destination.origin === 'local' || !pairingCurrent(destination)) return false;
    if (source.origin !== 'local') return source.id === destination.id;
    const from = source.binding;
    const to = destination.binding;
    return from.merchant_id === 'local' && from.environment === to.environment && from.network === to.network &&
        from.asset === to.asset && from.source_fingerprint === to.source_fingerprint &&
        from.contract_address === to.contract_address;
}

/** The journal is the durable queue. Only delivery progress is saved outside the sealed transactions. */
export class SweepReports {
    private readonly running = new Set<string>();

    constructor(private readonly db: DatabaseSync) {
        db.exec(`
            CREATE TABLE IF NOT EXISTS sweep_reports (
                family TEXT NOT NULL, id TEXT NOT NULL, attempted INTEGER NOT NULL,
                recipient TEXT, sent TEXT NOT NULL DEFAULT '[]', complete INTEGER NOT NULL DEFAULT 0,
                PRIMARY KEY(family,id)
            )
        `);
    }

    private pending(wallet: string): Pending[] {
        // Rotate incomplete rows so an unpaired address or an unavailable device cannot starve later payments.
        const rows = this.db.prepare(`
            WITH confirmed(family,id) AS (
                SELECT 'sweep',id FROM sweep_jobs WHERE wallet=? AND json_extract(state,'$.state')='confirmed'
                UNION ALL SELECT 'evm',l.id FROM evm_jobs j JOIN evm_legs l ON j.id=l.job
                    WHERE j.wallet=? AND l.step IN ('eth','token') AND json_extract(l.status,'$.state')='confirmed'
                UNION ALL SELECT 'tron',l.id FROM tron_jobs j JOIN tron_legs l ON j.id=l.job
                    WHERE j.wallet=? AND l.step='token' AND json_extract(l.status,'$.state')='confirmed'
            )
            SELECT c.family,c.id,r.sent FROM confirmed c LEFT JOIN sweep_reports r USING(family,id)
            WHERE COALESCE(r.complete,0)=0 ORDER BY r.attempted,c.id LIMIT 8
        `).all(wallet, wallet, wallet);
        return rows.map(row => ({ family: row.family as Family, id: String(row.id), sent: JSON.parse(String(row.sent ?? '[]')) }));
    }

    private confirmedAt({ family, id }: Pending): string {
        // Subsequent checks update the job, but replay and migration preserve the original event order.
        const column = family === 'sweep' ? 'job' : 'leg';
        const row = this.db.prepare(`SELECT created FROM ${family}_events WHERE ${column}=?
            AND event='observed' AND json_extract(details,'$.state')='confirmed' ORDER BY rowid LIMIT 1`).get(id);
        timestamp(row?.created);
        return row.created;
    }

    private destination(store: SyncStore, wallet: PublicWallet, source: Scope, item: Item) {
        const rows = this.db.prepare(`SELECT s.id,a.ref FROM addresses a JOIN scopes s ON s.id=a.scope
            WHERE json_extract(a.item,'$.address')=? AND a.idx=? AND a.seen=1
            AND s.wallet=? AND s.sealed IS NOT NULL AND s.cursor IS NOT NULL AND s.more=0
            ORDER BY s.rowid DESC`).all(item.address, item.index, wallet.summary.id);
        let found;
        for (const row of rows) {
            const { scope, sealed } = store.load(wallet, String(row.id));
            if (!sealed || !matches(source, scope)) continue;
            const [address] = store.selected(wallet, scope, [String(row.ref)]);
            if (address?.address !== item.address || address.index !== item.index) continue;
            if (source.origin !== 'local' &&
                (address.request_ref !== item.request_ref || address.merchant_id !== item.merchant_id)) continue;
            // Different owners or channels can be paired to the same site. Never guess which order owns a local deposit.
            if (found) return;
            found = { scope, sealed, request: address.request_ref, merchant: address.merchant_id };
        }
        return found;
    }

    private async send(store: SyncStore, wallet: PublicWallet, secrets: SecretStorage, transport: Transport,
        signal: AbortSignal, entry: Pending, payment: Transfer, item: Item, units: string): Promise<boolean> {
        const destination = this.destination(store, wallet, payment.scope, item);
        if (!destination) return false;
        const { scope, sealed } = destination;
        const device = JSON.parse(await secrets.unseal(sealed));
        fields(device, ['id', 'key', 'token', 'expires']);
        ref(device.token);
        valid(typeof device.key === 'string' && device.id === scope.id && device.expires === scope.timestamp);
        signal.throwIfAborted();
        const owner = custodian(scope);
        if (scope.binding.environment === 'mainnet') {
            const identity = store.mainnetDevice(wallet, scope);
            if (!identity) return false;
            const pinned = JSON.parse(await secrets.unseal(identity));
            fields(pinned, ['id', 'owner', 'key']);
            valid(pinned.id === wallet.summary.id && pinned.owner === owner && pinned.key === device.key);
            signal.throwIfAborted();
        }
        // Pairing, address assignment and journal finality may have changed while the keyring was open.
        const fresh = this.destination(store, wallet, payment.scope, item);
        if (fresh?.scope.id !== scope.id || fresh.merchant !== destination.merchant || fresh.request !== destination.request ||
            !fresh.sealed.equals(sealed) || !payment.confirmed()) return false;
        const report: SweepReport = { index: item.index, address: item.address, tx_hash: payment.txid,
            amount_units: units, confirmed_at: this.confirmedAt(entry) };
        // A dropped response may already have reached the server. Never retry that transaction with another custodian.
        const pin = this.db.prepare(`UPDATE sweep_reports SET recipient=? WHERE family=? AND id=?
            AND (recipient IS NULL OR recipient=?)`);
        if (pin.run(owner, entry.family, entry.id, owner).changes !== 1) return false;
        const response = await signedRequest(transport, signal, scope.origin, device.key, '/wallet/v1/sweeps',
            { token: device.token, report });
        if (response.status !== 200) return false;
        const body = parseJson(response.json);
        fields(body, ['recorded']);
        return body.recorded === true;
    }

    async flush(store: SyncStore, wallet: PublicWallet, secrets: SecretStorage, transport: Transport,
        signal: AbortSignal, refresh?: (scope: Scope) => Promise<void>): Promise<number> {
        const key = wallet.summary.id;
        if (this.running.has(key) || signal.aborted) return 0;
        this.running.add(key);
        let count = 0;
        try {
            if (!this.db.prepare(`SELECT 1 FROM scopes WHERE wallet=? AND sealed IS NOT NULL AND (json_extract(scope,'$.timestamp') IS NULL OR json_extract(scope,'$.timestamp')>?) LIMIT 1`)
                .get(key, new Date().toISOString())) return 0;
            const pending = this.pending(key);
            if (!pending.length || !await secrets.available()) return 0;
            const start = this.db.prepare(`INSERT INTO sweep_reports(family,id,attempted) VALUES(?,?,?)
                ON CONFLICT(family,id) DO UPDATE SET attempted=excluded.attempted`);
            const ack = this.db.prepare('UPDATE sweep_reports SET sent=?,complete=? WHERE family=? AND id=?');
            const refreshed = new Set<string>();
            for (const entry of pending) {
                if (signal.aborted) break;
                try {
                    start.run(entry.family, entry.id, Date.now());
                    const payment = await transfer(store, wallet, secrets, entry);
                    // Ask for a normal address page, never probe a site with an unknown local address.
                    if (refresh && payment.scope.origin === 'local' && payment.shares.some(({ item }) =>
                        !entry.sent.includes(item.index) && !this.destination(store, wallet, payment.scope, item))) {
                        const candidates = store.sources(wallet).filter(s => matches(payment.scope, s));
                        if (candidates.length === 1 && !refreshed.has(candidates[0]!.id)) {
                            refreshed.add(candidates[0]!.id);
                            await refresh(candidates[0]!);
                        }
                    }
                    for (const { item, units } of payment.shares) {
                        if (signal.aborted || entry.sent.includes(item.index)) continue;
                        if (await this.send(store, wallet, secrets, transport, signal, entry, payment, item, units)) {
                            entry.sent.push(item.index);
                            ack.run(JSON.stringify(entry.sent), Number(entry.sent.length === payment.shares.length),
                                entry.family, entry.id);
                            count++;
                        }
                    }
                } catch { /* Unavailable credentials or unacknowledged requests remain eligible for retry. */ }
                await new Promise<void>(resolve => setImmediate(resolve));
            }
        } catch { /* Reporting must not interrupt signing, locking or closing the wallet. */ }
        finally { this.running.delete(key); }
        return count;
    }
}

export function reportSweeps(store: SyncStore, wallet: PublicWallet, secrets: SecretStorage,
    transport: Transport, signal: AbortSignal, refresh?: (scope: Scope) => Promise<void>): Promise<number> {
    return store.reports.flush(store, wallet, secrets, transport, signal, refresh);
}
