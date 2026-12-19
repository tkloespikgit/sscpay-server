import assert from 'node:assert/strict';
import { fork } from 'node:child_process';
import { once } from 'node:events';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { DatabaseSync } from 'node:sqlite';
import { test } from 'node:test';
import type { Scope } from '../src/contracts.js';
import { accountFor, allocation, today } from '../src/core/auto-journal.js';
import { EvmJournal, type EvmArchive } from '../src/core/evm-journal.js';
import { SweepJournal } from '../src/core/sweep-journal.js';
import type { SecretStorage } from '../src/core/sync.js';
import { hash } from '../src/core/sync-protocol.js';
import { SyncStore } from '../src/core/sync-store.js';
import { TronJournal, type TronArchive } from '../src/core/tron-journal.js';
import type { Spend } from '../src/core/utxo.js';
import { restoreBackup } from '../src/core/wallet.js';

type Write =
    | { family: 'sweep'; spend: Spend; scope: Scope }
    | { family: 'evm'; archive: EvmArchive }
    | { family: 'tron'; archive: TronArchive };
type Checkpoint = 'writing' | 'committed';
const id = hash('attempt');
const signed = { txid: hash('transaction'), raw: 'test data', rawData: 'test data' };
const sealed = Buffer.from('mock vault pointer');

// The child writes through the actual journal. A temporary trigger holds it inside the transaction.
if (process.argv[2] === 'archive-worker' && process.send) {
    process.once('message', ({ path, wallet, write, checkpoint }: {
        path: string; wallet: string; write: Write; checkpoint: Checkpoint;
    }) => {
        const db = new DatabaseSync(path);
        const waitForKill = () => {
            process.send!(checkpoint);
            Atomics.wait(new Int32Array(new SharedArrayBuffer(4)), 0, 0, 15000);
            throw new Error('Crash test timed out');
        };
        if (checkpoint === 'writing') {
            db.function('hold_write', waitForKill);
            db.exec(`CREATE TEMP TRIGGER hold_archive AFTER INSERT ON ${write.family}_events
                BEGIN SELECT hold_write(); END`);
        }
        const expires = Date.now() + 30000;
        if (write.family === 'sweep') new SweepJournal(db).save(wallet, write.scope, id, write.spend, signed.txid, sealed);
        else if (write.family === 'evm') new EvmJournal(db).save(wallet, write.archive, sealed, null, expires);
        else new TronJournal(db).save(wallet, write.archive, sealed, expires);
        if (checkpoint === 'committed') waitForKill();
        throw new Error('Missed the expected checkpoint');
    });
} else {
    const { fixture } = await import('./auto-grant-fixture.js');
    for (const [index, asset] of ['BTC', 'LTC', 'ETH', 'ERC20 top-up', 'TRC20 top-up'].entries()) {
        for (const checkpoint of ['writing', 'committed'] as const) {
            const phase = checkpoint === 'writing' ? 'during the write' : 'after commit';
            test(asset + ' preserves its budget and reservations across SIGKILL ' + phase, async t => {
                const dir = await mkdtemp(join(tmpdir(), 'sscpay-crash-'));
                const path = join(dir, 'test.sqlite');
                let store = new SyncStore(path);
                t.after(async () => { store.close(); await rm(dir, { recursive: true, force: true }); });
                const f = fixture(index);
                const { backup, password, passphrase, policy } = f.grant;
                const wallet = await restoreBackup(Buffer.from(backup), password, passphrase);
                const { walletId, scope } = policy;
                const write: Write = index < 2 ? { family: 'sweep', scope, spend: f.bitcoin().spend }
                    : index < 4 ? { family: 'evm', archive: { id, job: id, signed, created: new Date().toISOString(),
                        intent: f.ethereum(index === 3).intent } }
                    : { family: 'tron', archive: { id, job: id, signed, parent: null, intent: f.shasta(true).intent } };
                const item = write.family === 'sweep' ? f.bitcoin().items[0]! : write.archive.intent.item;
                if (write.family === 'evm') assert.equal(write.archive.intent.step, index === 3 ? 'fund' : 'eth');
                if (write.family === 'tron') assert.equal(write.archive.intent.tx.step, 'fund');
                store.register(wallet, scope, sealed, []);
                store.commit(scope.id, [item], { cursor: hash('cursor'), more: false, reset: true });

                const vault = new Map<string, string>();
                const secrets: SecretStorage = {
                    async available() { return true; },
                    async seal(value) { const key = hash(value); vault.set(key, value); return Buffer.from(key); },
                    async unseal(value) { return vault.get(value.toString())!; },
                };
                const book = await store.auto.read(walletId, secrets);
                const account = accountFor(policy);
                const units = item.evidence[0]!.units;
                account.usage = allocation(policy, account, units);
                account.work = { ref: item.ref, units, opened: Date.now(), pendingSince: Date.now(), pending: id,
                    previous: null, funded: false, charged: today(), spent: '0', step: index >= 3 ? 'fund' : asset.toLowerCase() };
                book.accounts[scope.id] = account;
                await store.auto.commit(book, scope.id, 'reserved', secrets, new AbortController().signal);
                if (write.family === 'sweep') store.journal.reserve(walletId, scope, id, write.spend, Date.now() + 60000);

                const child = fork(new URL(import.meta.url), ['archive-worker']);
                const exited = once(child, 'exit');
                try {
                    const reached = once(child, 'message', { signal: AbortSignal.timeout(10000) });
                    child.send({ path, wallet: walletId, write, checkpoint });
                    assert.equal((await Promise.race([reached, exited]))[0], checkpoint);
                    if (checkpoint === 'writing') {
                        assert.throws(() => store.commit(scope.id, [{ ...item, version: 2, review: true }]), /locked/);
                    }
                } finally {
                    child.kill('SIGKILL');
                    assert.equal((await exited)[1], 'SIGKILL');
                }
                store.close();
                store = new SyncStore(path);
                const committed = checkpoint === 'committed';
                assert.deepEqual(await store.auto.read(walletId, secrets), book);
                assert.equal(store.auto.unsigned(walletId, scope.id, id), !committed);
                assert.deepEqual([...store.automaticReceipts(wallet, scope)], committed ? [] : [item]);
                assert.equal(store.page(wallet, scope, 0).rows[0]!.reserved, committed);
                if (write.family === 'sweep') {
                    assert.deepEqual(store.journal.ids(walletId), committed ? [id] : []);
                    assert.throws(() => store.journal.reserve(walletId, scope, hash('other'), write.spend, Date.now() + 60000), /占用/);
                    if (committed) assert.equal(store.journal.read(walletId, id).txid, signed.txid);
                } else {
                    const journal = store[write.family];
                    assert.deepEqual(journal.ids(walletId), committed ? [id] : []);
                    if (committed) {
                        assert.equal(journal.read(walletId, id).status.state, 'unknown');
                        if (write.family === 'evm') assert.throws(() => store.evm.check(walletId, write.archive.intent, null), /已有/);
                        else assert.throws(() => store.tron.check(walletId, write.archive.intent, null), /已有/);
                    }
                }
                if (committed) {
                    store.commit(scope.id, [{ ...item, version: 2, review: true }]);
                    assert.throws(() => [...store.automaticReceipts(wallet, scope)], /待复核/);
                }
            });
        }
    }
}
