import type { DatabaseSync } from 'node:sqlite';
import type { Dashboard, DashboardRow, Scope } from '../contracts.js';
import { checkedStatus, type EvmArchive } from './evm-journal.js';
import { verifyEvmArchive } from './evm-sign.js';
import type { Branch } from './hd.js';
import { mainnetDepth } from './mainnet.js';
import { verifyIntent, type Intent } from './sign-request.js';
import { custodian } from './sweep-journal.js';
import type { SecretStorage } from './sync.js';
import { hash, pairingCurrent, sweepEligible, timestamp, valid, type Item } from './sync-protocol.js';
import { depositKey, type SyncStore } from './sync-store.js';
import type { TronArchive } from './tron-journal.js';
import { checkTronRecord, verifyTron } from './tron-sign.js';
import type { Signed } from './utxo.js';
import { verifySigned } from './utxo-sign.js';
import type { PublicWallet } from './wallet.js';

type Family = 'sweep' | 'evm' | 'tron';
type Period = keyof Dashboard['reports'];
type Pending = { row: DashboardRow; deposits: Map<string, string> };
type Reservations = { inFlight: Map<string, string>; reason: Map<string, string> };
type Activity = {
    fingerprint: string;
    contract: string | null;
    step: string;
    txid: string;
    target: string;
    automatic: boolean;
    minimum: number;
    units: string;
    sponsored?: boolean;
    fee?: string;
    indices: number[];
    inputs: { index: number; units: string }[];
};

const day = 86_400_000;
const empty = () => ({ units: '0', fee: '0', success: 0, failed: 0 });

function initial(): Dashboard {
    return {
        pendingUnits: null, pendingCount: 0, inFlightUnits: '0', inFlightCount: 0, reviewCount: 0, unconfirmedCount: 0,
        total: 0, checked: 0, updated: 0, complete: false, scopes: [], rows: [], revocations: [], last: null, recent: [],
        reports: { today: empty(), day: empty(), week: empty(), month: empty(), all: empty() },
        historyComplete: true, warning: '',
    };
}

function totals(data: Dashboard, now: number) {
    const cutoff = { today: new Date(now).setHours(0, 0, 0, 0), day: now - day, week: now - 7 * day, month: now - 30 * day, all: 0 };
    return (at: number, fee: string, transfer?: Activity, failed = false) => {
        valid(Number.isSafeInteger(at) && at > 0 && at <= now);
        for (const period of Object.keys(cutoff) as Period[]) {
            if (at < cutoff[period]) continue;
            const sum = data.reports[period];
            sum.fee = String(BigInt(sum.fee) + BigInt(fee));
            if (transfer) {
                if (failed) sum.failed++;
                else {
                    sum.success++;
                    sum.units = String(BigInt(sum.units) + BigInt(transfer.units));
                }
            }
        }
        if (transfer && !failed) {
            const { indices, units, automatic, txid, target } = transfer;
            if (!data.last || at > data.last.at) data.last = { at, indices, units, fee, automatic, txid, target };
            const pos = data.recent.findIndex(row => row.at < at);
            data.recent.splice(pos < 0 ? data.recent.length : pos, 0, { at, indices, units });
            if (data.recent.length > 3) data.recent.pop();
        }
    };
}

function sourceLabel({ origin, binding }: Scope): string {
    if (origin === 'local') return '本机索引 #' + binding.method_id.replace('-', ' – #');
    return origin + ' · 渠道 ' + binding.method_id + (binding.merchant_id === 'channel' ? '' : ' · 商户 ' + binding.merchant_id);
}

function addressKey(contract: string | null, index: number): string {
    return (contract ?? '') + '/' + index;
}

function occupiedReason(step: string, state: string): string {
    if (state === 'conflict') return '原交易冲突，请在归集记录中复核';
    if (state === 'failed') return '原交易执行失败，请复核手续费及剩余资金';
    if (state === 'expired') return '原交易已过期，请复核执行结果';
    if (step === 'fund') return state === 'confirmed' ? '已补手续费，等待代币转出' : '等待补费确认';
    if (step === 'create' || step === 'activate') return '等待地址激活或后续资源检查';
    if (step.startsWith('delegate')) return '等待资源委托确认或后续转出';
    if (step.startsWith('reclaim')) return '等待专户收回能量和带宽';
    if (step === 'refund') return '等待手续费余款回收确认';
    return '原交易占用，请核对归集记录';
}

function details(scope: Scope, item: Item, reserved: boolean, observation: boolean, updated: number, holds: Reservations): DashboardRow {
    const { address, index, status } = item;
    const reference = scope.origin === 'local' ? '' : item.request_ref;
    const merchant = item.merchant_id ?? (scope.origin === 'local' ? null : scope.binding.merchant_id);
    const contract = scope.binding.contract_address;
    const key = addressKey(contract, index);
    const base = { scope: scope.id, address, contract, index, updated, reference, merchant, units: null };
    const units = holds.inFlight.get(key);
    if (units) return { ...base, state: 'inFlight', units, reason: '转出已签名，等待链上确认' };
    if (status === 'pending' || status === 'sweep_pending') {
        return { ...base, state: 'unconfirmed', reason: '来款等待链上确认' };
    }
    if (reserved) return { ...base, state: 'review', reason: holds.reason.get(key) ?? '已有其他交易占用，请核对归集记录' };
    if (observation) return { ...base, state: 'review', reason: '原交易已解除占用，需重新扫描新增来款' };
    if (!sweepEligible(item)) return { ...base, state: 'review', reason: '来款或交易状态需单独核对' };
    return { ...base, state: 'pending', reason: scope.origin === 'local' ? '已确认，等待归集' : '已同步收款凭证，转出前复核' };
}

// A paired item may include all historical events, while a local scan sees only unspent ones.
// A conflicting amount or destination must never inflate the amount shown as pending.
function include(entries: Map<string, Pending>, seen: Map<string, Pending>, row: DashboardRow, item: Item): void {
    const address = addressKey(row.contract, row.index);
    const current = entries.get(address) ?? { row, deposits: new Map<string, string>() };
    entries.set(address, current);
    const priority = { pending: 0, unconfirmed: 1, review: 2, inFlight: 3 };
    if (current.row.reference && row.reference && current.row.scope !== row.scope) {
        current.row.state = 'review';
        current.row.reference = '';
        current.row.merchant = null;
        current.row.reason = '多个配对来源声明同一收款地址，请复核归属';
    } else if (priority[row.state] > priority[current.row.state] ||
        (row.state === current.row.state && !current.row.reference && row.reference)) current.row = row;
    for (const event of item.evidence) {
        const key = (row.contract ?? '') + '/' + depositKey(event);
        const prior = seen.get(key);
        if (prior && (prior !== current || prior.deposits.get(key) !== event.units)) {
            for (const entry of [prior, current]) {
                entry.row.state = 'review';
                entry.row.reason = '多个来源的同一笔来款记录不一致';
                entry.deposits.clear();
            }
            continue;
        }
        seen.set(key, current);
        current.deposits.set(key, event.units);
    }
}

export class WalletDashboard {
    // Keep only verified public amounts and indices in memory, never the signed transaction.
    private readonly cache = new Map<string, Activity>();
    private readonly failures = new Map<string, { updated: number; message: string }>();

    constructor(private readonly db: DatabaseSync) {}

    clear(): void {
        this.cache.clear();
        this.failures.clear();
    }

    private async activity(store: SyncStore, wallet: PublicWallet, secrets: SecretStorage, signal: AbortSignal,
        family: Family, id: string, sealed: Buffer): Promise<Activity> {
        const key = wallet.summary.id + ':' + family + ':' + id + ':' + hash(sealed.toString('base64'));
        const prior = this.cache.get(key);
        if (prior) return prior;
        const json = await secrets.unseal(sealed);
        signal.throwIfAborted();
        let data: Activity;
        if (family === 'sweep') {
            const record: Intent & { id: string; signed: Signed; autoPolicy?: string } = JSON.parse(json);
            const { scope, spend, signed, items } = record;
            const stored = store.journal.read(wallet.summary.id, id);
            valid(record.id === id && stored.txid === signed.txid && stored.scope === scope.id &&
                stored.owner === custodian(scope) && stored.destination === hash(spend.target));
            verifyIntent(wallet, record);
            verifySigned(spend, signed);
            data = {
                fingerprint: scope.binding.source_fingerprint, contract: null, step: 'transfer', txid: signed.txid,
                target: spend.target, automatic: !!record.autoPolicy, minimum: mainnetDepth(scope.binding.network), units: signed.output,
                fee: signed.fee, indices: items.map(i => i.index),
                inputs: spend.inputs.map(({ index, units }) => ({ index, units })),
            };
        } else {
            const record: (EvmArchive | TronArchive) & { autoPolicy?: string } = JSON.parse(json);
            valid(record.id === id);
            if ('parent' in record) {
                valid(family === 'tron');
                checkTronRecord(wallet, record.intent);
                verifyTron(record.intent, record.signed);
                store.tron.verify(wallet.summary.id, record);
            } else {
                valid(family === 'evm');
                verifyEvmArchive(wallet, record.intent, record.signed);
                store.evm.verify(wallet.summary.id, record);
            }
            const { item, scope, minimum } = record.intent;
            const { step, units } = 'parent' in record ? record.intent.tx : record.intent;
            data = {
                fingerprint: scope.binding.source_fingerprint, contract: scope.binding.contract_address, step,
                txid: record.signed.txid, target: record.intent.target, automatic: !!record.autoPolicy,
                sponsored: 'sponsor' in record.intent && !!record.intent.sponsor,
                minimum: Math.max(minimum, mainnetDepth(scope.binding.network)), units, indices: [item.index],
                inputs: item.evidence.map(e => ({ index: item.index, units: e.units })),
            };
        }
        this.cache.set(key, data);
        return data;
    }

    private async history(store: SyncStore, wallet: PublicWallet, branch: Branch, secrets: SecretStorage,
        signal: AbortSignal, data: Dashboard, contracts: Set<string>) {
        const walletId = wallet.summary.id;
        const family = branch.network.startsWith('tron-') ? 'tron' : branch.network.startsWith('ethereum-') ? 'evm' : 'sweep';
        const records = family === 'sweep'
            ? this.db.prepare('SELECT id FROM sweep_jobs WHERE wallet=? AND network=? ORDER BY rowid DESC').all(walletId, branch.network)
            : this.db.prepare(`SELECT l.id FROM ${family}_legs l JOIN ${family}_jobs j ON l.job=j.id
                WHERE j.wallet=? AND (j.deposits IS NULL OR json_extract(j.deposits,'$.branch')=?) ORDER BY l.rowid DESC`)
                .all(walletId, branch.fingerprint);
        const first = this.db.prepare(`SELECT created FROM ${family}_events WHERE ${family === 'sweep' ? 'job' : 'leg'}=?
            AND event='observed' AND json_extract(details,'$.state')=? ORDER BY rowid LIMIT 1`);
        const holds: Reservations = { inFlight: new Map(), reason: new Map() };
        const add = totals(data, Date.now());
        for (const [i, { id }] of records.entries()) {
            if (i && i % 20 === 0) await new Promise<void>(resolve => setImmediate(resolve));
            signal.throwIfAborted();
            try {
                valid(typeof id === 'string');
                const entry = family === 'sweep' ? store.journal.read(walletId, id) : store[family].read(walletId, id);
                const leg = await this.activity(store, wallet, secrets, signal, family, id, entry.sealed);
                if (leg.fingerprint !== branch.fingerprint) continue;
                if (leg.contract) contracts.add(leg.contract);
                const status = 'status' in entry ? entry.status : entry.state;
                const transfer = ['transfer', 'eth', 'token'].includes(leg.step);
                const revoke = leg.sponsored ? store.evm.revocations.info(walletId, id) : undefined;
                if (revoke && revoke.state !== 'cleared') data.revocations.push(revoke);
                for (const index of leg.indices) {
                    const key = addressKey(leg.contract, index);
                    if (holds.reason.has(key)) continue;
                    const reason = revoke?.state === 'conflict' ? '委托撤销异常，请查链复核'
                        : revoke && revoke.state !== 'cleared' ? '等待撤销原交易的代码委托'
                        : family === 'tron' && status.state === 'confirmed' && transfer ? '等待专户收回能量和带宽'
                        : occupiedReason(leg.step, status.state);
                    holds.reason.set(key, reason);
                }
                if (status.state === 'pending' || status.state === 'unknown') {
                    if (transfer) for (const input of leg.inputs) {
                        const key = addressKey(leg.contract, input.index);
                        holds.inFlight.set(key, String(BigInt(holds.inFlight.get(key) ?? '0') + BigInt(input.units)));
                    }
                    continue;
                }
                if (status.state === 'conflict') continue;
                const at = first.get(id, status.state)?.created;
                timestamp(at);
                valid(status.state === 'expired' || (status.confirmations ?? 0) >= leg.minimum);
                const fee = status.state === 'expired' ? '0' : leg.fee ?? ('fee' in status ? status.fee : undefined);
                valid(fee !== undefined);
                add(Date.parse(at), fee, transfer ? leg : undefined, status.state !== 'confirmed');
            } catch {
                signal.throwIfAborted();
                data.historyComplete = false;
            }
        }
        if (family === 'evm' && branch.asset === 'USDT') {
            // A single type-4 revocation can clear several addresses. Charge the batch only once.
            const batches = this.db.prepare(`SELECT b.status,b.minimum,b.fee_limit,(SELECT e.created FROM evm_revoke_events e
                WHERE e.txid=b.txid AND json_extract(e.status,'$.state') IN ('confirmed','failed') ORDER BY rowid LIMIT 1) AS at
                FROM evm_revoke_batches b WHERE b.wallet=? AND json_extract(b.status,'$.state') IN ('confirmed','failed')`).all(walletId);
            for (const batch of batches) {
                try {
                    const status = checkedStatus(JSON.parse(String(batch.status)), BigInt(String(batch.fee_limit)));
                    valid(status.confirmations! >= Number(batch.minimum));
                    add(Number(batch.at), status.fee!);
                } catch { data.historyComplete = false; }
            }
        }
        return holds;
    }

    async read(store: SyncStore, wallet: PublicWallet, branch: Branch, secrets: SecretStorage,
        signal: AbortSignal, refresh?: Map<string, string>): Promise<Dashboard> {
        const data = initial();
        const failed = new Map(refresh);
        const warnings: string[] = [];
        const contracts = new Set<string>();
        const holds = await this.history(store, wallet, branch, secrets, signal, data, contracts);
        const scopes = store.sources(wallet).filter(s => !s.offline && s.binding.source_fingerprint === branch.fingerprint);
        const coverage = new Set<number>();
        const checked = new Set<number>();
        const entries = new Map<string, Pending>();
        const seen = new Map<string, Pending>();
        const meta = this.db.prepare('SELECT cursor,more,synced_at FROM scopes WHERE wallet=? AND id=?');
        const indices = this.db.prepare('SELECT idx FROM addresses WHERE scope=? AND seen=1');
        const count = this.db.prepare('SELECT COUNT(*) AS total FROM addresses WHERE scope=? AND seen=1');
        for (const scope of scopes) {
            signal.throwIfAborted();
            const record = meta.get(wallet.summary.id, scope.id);
            valid(record);
            const current = pairingCurrent(scope);
            const synced = !!record.cursor && !record.more && current;
            const updated = Number(record.synced_at);
            const failure = this.failures.get(scope.id);
            const message = refresh?.get(scope.id);
            if (message) this.failures.set(scope.id, { updated, message });
            else if (!refresh && failure?.updated === updated) failed.set(scope.id, failure.message);
            else this.failures.delete(scope.id);
            let total = 0;
            if (current && scopes.length === 1) {
                total = Number(count.get(scope.id)?.total);
                data.total = total;
                if (synced) data.checked = total;
            } else if (current) {
                for (const row of indices.iterate(scope.id)) {
                    total++;
                    coverage.add(Number(row.idx));
                    if (synced) checked.add(Number(row.idx));
                }
            }
            data.scopes.push({ id: scope.id, label: sourceLabel(scope), total, updated, complete: synced && !!updated && !failed.has(scope.id) });
            if (!synced) continue;
            if (scope.binding.contract_address) contracts.add(scope.binding.contract_address);
            for await (const { item, reserved, observation } of store.dashboardReceipts(wallet, scope, signal)) {
                signal.throwIfAborted();
                include(entries, seen, details(scope, item, reserved, observation, updated, holds), item);
            }
        }
        if (scopes.length > 1) {
            data.total = coverage.size;
            data.checked = checked.size;
        }
        data.complete = data.historyComplete && data.scopes.length > 0 && data.scopes.every(s => s.complete) && !failed.size;
        data.updated = data.scopes.length ? Math.min(...data.scopes.map(s => s.updated)) : 0;
        if (failed.size) warnings.push(...new Set(failed.values()), '仅显示可用的历史快照。');
        if (data.scopes.some(s => !s.complete && !failed.has(s.id))) warnings.push('部分来源尚未完成同步或授权已过期，请刷新或重新配对。');
        let pending = 0n;
        for (const { row, deposits } of entries.values()) {
            if (row.state !== 'inFlight' && deposits.size) {
                row.units = String(Array.from(deposits.values()).reduce((sum, value) => sum + BigInt(value), 0n));
            }
            if (row.state === 'pending') {
                if (branch.asset === 'BTC' || branch.asset === 'LTC') row.inputCount = deposits.size;
                data.pendingCount++;
                pending += BigInt(row.units!);
            } else if (row.state === 'review') data.reviewCount++;
            else if (row.state === 'unconfirmed') data.unconfirmedCount++;
            data.rows.push(row);
        }
        data.rows.sort((a, b) => a.index - b.index);
        // Revoking a pairing may remove the source's address rows while a signed transaction is still outstanding.
        data.inFlightCount = holds.inFlight.size;
        data.inFlightUnits = data.historyComplete ?
            String(Array.from(holds.inFlight.values()).reduce((sum, value) => sum + BigInt(value), 0n)) : null;
        if (!data.historyComplete) warnings.push('部分归集记录未能核验，历史统计不完整。');
        if (contracts.size > 1) {
            data.complete = data.historyComplete = false;
            data.inFlightUnits = null;
            data.last = null;
            data.recent = [];
            data.reports = initial().reports;
            warnings.push('存在不同代币合约，无法合并金额，请按来源查看。');
        } else if (data.complete || data.pendingCount > 0) data.pendingUnits = String(pending);
        data.warning = warnings.join(' ');
        return data;
    }
}
