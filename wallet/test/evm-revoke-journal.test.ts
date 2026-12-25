import assert from 'node:assert/strict';
import { randomBytes } from 'node:crypto';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { DatabaseSync } from 'node:sqlite';
import { test, type TestContext } from 'node:test';
import type { EvmArchive } from '../src/core/evm-journal.js';
import { revokeGrant, signRevoke } from '../src/core/evm-revoke-sign.js';
import { revokeGas, type RevokeItem, type RevokePlan } from '../src/core/evm-revoke.js';
import { signEvm } from '../src/core/evm-sign.js';
import { derivePublicAddress } from '../src/core/hd.js';
import { localSource } from '../src/core/local-source.js';
import { networkPreset } from '../src/core/network-presets.js';
import { hash } from '../src/core/sync-protocol.js';
import { SyncStore } from '../src/core/sync-store.js';
import { WalletSync, type SecretStorage } from '../src/core/sync.js';
import { restoreBackup } from '../src/core/wallet.js';
import { fixture } from './auto-grant-fixture.js';

const receipt = { state: 'confirmed', fee: '100', height: 150, blockHash: '0x' + hash('block'), confirmations: 40 } as const;
const nodeUrl = 'https://node.example.test/local-only';
const original = fixture(3);
const { password, passphrase, backup, policy: { scope, walletId } } = original.grant;
const wallet = await restoreBackup(Buffer.from(backup), password, passphrase);
const key = randomBytes(32);
const grant = await revokeGrant({ kind: 'revokeGrant', scope, walletId, key: Buffer.from(key), backup: Buffer.from(backup),
    password, passphrase });

async function sweep(index: number): Promise<EvmArchive> {
    const request = structuredClone(original.ethereum());
    const { intent } = request;
    const id = hash('sweep-' + index);
    intent.item.index = index;
    intent.item.address = derivePublicAddress(wallet.branches[3]!, index);
    intent.item.ref = hash('order-' + index);
    intent.item.evidence[0]!.tx_hash = intent.proofs[0]!.tx_hash = hash('deposit-' + index);
    intent.sponsor = { delegate: '0x' + '31'.repeat(20), deadline: Math.floor(Date.now() / 1000) + 900 };
    intent.nonce = intent.snapshot.feeNonce = index;
    intent.from = intent.feeAddress;
    intent.gasLimit = intent.snapshot.gasLimit = 190000;
    intent.maxCost = '500000000000000';
    intent.maxFunding = intent.snapshot.sourceWei = '0';
    const { revokeSignature, ...signed } = await signEvm({ ...request, backup: Buffer.from(backup), password, passphrase });
    assert.ok(revokeSignature);
    return { id, job: id, created: new Date().toISOString(), intent, signed, cleanup: { nodeUrl, signature: revokeSignature } };
}

async function batch(...archives: EvmArchive[]) {
    const items: RevokeItem[] = archives.map(({ id, intent, signed, cleanup }) => ({ id, intent, signed, signature: cleanup!.signature }));
    const plan: RevokePlan = { items, nonce: 4, gasLimit: revokeGas(items.length), maxFeePerGas: '2000000000',
        maxPriorityFeePerGas: '1000000000' };
    const signed = await signRevoke({ kind: 'revokeSign', scope, walletId, key: Buffer.from(key), sealed: grant.sealed,
        plan, expires: Date.now() + 60000 });
    return { plan, signed };
}

async function setup(t: TestContext) {
    const dir = await mkdtemp(join(tmpdir(), 'wallet-revocations-'));
    const path = join(dir, 'wallet.sqlite');
    let store = new SyncStore(path);
    t.after(async () => { store.close(); await rm(dir, { recursive: true, force: true }); });
    const vault = new Map<string, string>();
    const secrets: SecretStorage = {
        async available() { return true; },
        async seal(data) { const id = hash(data); vault.set(id, data); return Buffer.from(id); },
        async unseal(data) { return vault.get(data.toString())!; },
    };
    async function save(archive: EvmArchive) {
        store.evm.save(walletId, archive, await secrets.seal(JSON.stringify(archive)), null, Date.now() + 60000);
    }
    return { save, secrets, path, get store() { return store; },
        restart() { store.close(); store = new SyncStore(path); } };
}

test('only the wallet and network using Tatum for pending revocations must keep the key, but can rotate it', async t => {
    const f = await setup(t);
    const sync = new WalletSync(f.store, f.secrets, async () => undefined);
    const network = 'ethereum-sepolia';
    const preset = networkPreset(network)!;
    const api = preset.tatumUrl!;
    const save = (url: string, apiKey?: string) => sync.execute(wallet, {
        kind: 'saveNetwork', network, nodeUrl: url, ...(apiKey ? { apiKey } : {}),
    });
    const requests = t.mock.method(globalThis, 'fetch', async (url: string) => {
        assert.equal(url, api + '/');
        return Response.json({ jsonrpc: '2.0', id: 1, result: '0xaa36a7' });
    });
    await save(api, 'fixture-old');
    const archive = await sweep(2);
    archive.cleanup!.nodeUrl = api;
    await f.save(archive);
    await assert.rejects(save(''), /待撤销委托/);
    await assert.rejects(save(preset.url), /待撤销委托/);
    assert.equal(f.store.evm.revocations.hasPending('other-wallet', api), false);
    assert.equal(f.store.evm.revocations.hasPending(walletId, nodeUrl), false);
    await sync.execute(wallet, { kind: 'saveNetwork', network: 'tron-shasta', nodeUrl: networkPreset('tron-shasta')!.url });
    await save(api, 'fixture-new');
    assert.equal(requests.mock.callCount(), 2);
    f.store.evm.record(walletId, archive.id, 'observed', receipt);
    f.store.evm.revocations.cleared(walletId, [archive.id]);
    await save('');
    assert.deepEqual(f.store.networkNodes(walletId).map(entry => entry.network), ['tron-shasta']);
});

test('a sponsored sweep must persist its exact authorization atomically and keep the source locked until cleared', async t => {
    const f = await setup(t);
    const first = await sweep(2);
    const { cleanup, ...missing } = first;
    const { id, intent } = first;
    const journal = f.store.evm;
    const revocations = journal.revocations;
    await assert.rejects(f.save(missing));
    await assert.rejects(f.save({ ...first, cleanup: { nodeUrl, signature: 'invalid' } }));
    assert.deepEqual(journal.ids(walletId), []);
    assert.deepEqual(revocations.tasks(walletId), []);

    await f.save(first);
    assert.deepEqual(revocations.info(walletId, id), { state: 'watching' });
    assert.throws(() => journal.verify(walletId, missing));
    assert.throws(() => journal.verify(walletId, { ...first, cleanup: { ...cleanup!, nodeUrl: 'https://wrong.example.test' } }));
    assert.throws(() => revocations.cleared(walletId, [id]));
    assert.deepEqual(revocations.tasks(walletId), [{ id, readyAt: null, batch: null }]);
    journal.record(walletId, id, 'observed', receipt);
    const history = () => journal.history(walletId, scope, intent.item.address);
    assert.ok(history().last);
    assert.equal(history().busy, true);
    const { id: prior, fee, ...previousSweep } = history().last!;
    assert.equal(prior, id);
    const next = structuredClone(intent);
    next.previousSweep = previousSweep;
    next.item.evidence[0]!.tx_hash = next.proofs[0]!.tx_hash = hash('new deposit');
    next.nonce = ++next.snapshot.feeNonce;
    next.snapshot.sourceNonce += 2;
    assert.throws(() => journal.check(walletId, next, null), /已有归集记录/);
    assert.equal(f.store.waitingForSettlement(), true);
    assert.throws(() => f.store.exportMigration(wallet, f.secrets), /撤销/);
    assert.throws(() => revocations.cleared('another-wallet', [id]));
    assert.throws(() => revocations.cleared(walletId, [id, hash('unrelated')]));
    assert.equal(revocations.info(walletId, id)?.state, 'waiting');
    assert.throws(() => revocations.flagConflicts('another-wallet', [id]));
    revocations.flagConflicts(walletId, [id]);
    assert.equal(revocations.info(walletId, id)?.state, 'conflict');
    assert.equal(history().busy, true);
    revocations.cleared(walletId, [id]);
    assert.equal(history().busy, false);
    assert.doesNotThrow(() => journal.check(walletId, next, null));
    assert.equal(revocations.info(walletId, id)?.state, 'cleared');
    assert.equal(f.store.waitingForSettlement(), false);

    const data = await f.store.exportMigration(wallet, f.secrets);
    for (const secret of [nodeUrl, cleanup!.signature]) {
        assert.equal(JSON.stringify(data).includes(secret), false);
        assert.equal((await readFile(f.path)).includes(secret), false);
    }
    const restored = new SyncStore(':memory:');
    t.after(() => restored.close());
    await restored.importMigration(wallet, data, f.secrets);
    assert.equal(restored.evm.verify(walletId, missing).state, 'confirmed');
    assert.deepEqual(restored.evm.revocations.tasks(walletId), []);
    assert.equal(restored.evm.occupied(walletId, scope, intent.item.ref), true);
});

test('a signed revocation survives restart, locks the shared nonce and releases only verified batch members', async t => {
    t.mock.timers.enable({ apis: ['Date'], now: Date.now() });
    const f = await setup(t);
    const first = await sweep(2);
    const second = await sweep(3);
    const { id } = first;
    const readyAt = Date.now();
    const revocations = f.store.evm.revocations;
    await f.save(first);
    f.store.evm.record(walletId, id, 'observed', receipt);
    t.mock.timers.tick(30000);
    f.store.evm.record(walletId, id, 'observed', { ...receipt, confirmations: 42 });
    assert.equal(revocations.info(walletId, id)?.readyAt, readyAt);
    await f.save(second);
    const signedBatch = await batch(first, second);
    const { plan, signed: { txid } } = signedBatch;
    const sealed = await f.secrets.seal(JSON.stringify(signedBatch));
    assert.throws(() => revocations.check(walletId, plan), /nonce/);
    assert.throws(() => revocations.save(walletId, signedBatch, sealed), /nonce/);
    assert.deepEqual(revocations.pending(walletId), []);
    f.store.evm.record(walletId, second.id, 'observed', { ...receipt, state: 'failed' });
    assert.equal(revocations.info(walletId, second.id)?.state, 'waiting');
    assert.throws(() => revocations.check(walletId, { ...plan, nonce: 3 }), /nonce/);
    assert.throws(() => revocations.check('another-wallet', plan));
    const altered = structuredClone(plan);
    altered.items[0]!.signature = altered.items[1]!.signature;
    assert.throws(() => revocations.check(walletId, altered));
    revocations.check(walletId, plan);
    revocations.save(walletId, signedBatch, sealed);
    const created = Date.now();
    f.restart();

    const journal = f.store.evm.revocations;
    assert.deepEqual(journal.pending(walletId), [{ txid, sealed, status: { state: 'unknown' }, created }]);
    assert.deepEqual(journal.pending('another-wallet'), []);
    assert.deepEqual(journal.tasks(walletId).map(task => task.batch), [txid, txid]);
    assert.equal(f.store.waitingForSettlement(), true);
    assert.throws(() => f.store.exportMigration(wallet, f.secrets), /撤销/);
    assert.throws(() => journal.cleared(walletId, [id]));
    assert.throws(() => journal.save(walletId, signedBatch, sealed));
    assert.throws(() => journal.record('another-wallet', txid, receipt, [id]));
    journal.record(walletId, txid, { state: 'pending' }, []);
    assert.throws(() => journal.record(walletId, txid, { state: 'pending' }, [id]));
    const next = (await sweep(5)).intent;
    assert.throws(() => f.store.evm.check(walletId, next, null), /nonce/);
    assert.throws(() => journal.record(walletId, txid, { ...receipt, confirmations: 1 }, [id]));
    const excess = String(BigInt(plan.gasLimit) * BigInt(plan.maxFeePerGas) + 1n);
    assert.throws(() => journal.record(walletId, txid, { ...receipt, fee: excess }, [id]));
    assert.throws(() => journal.record(walletId, txid, receipt, [id, hash('wrong member')]));
    assert.equal(journal.info(walletId, id)?.state, 'pending');

    journal.record(walletId, txid, receipt, [id]);
    assert.deepEqual(journal.info(walletId, id), { state: 'cleared', txid, readyAt, fee: receipt.fee });
    assert.equal(journal.info(walletId, second.id)?.state, 'conflict');
    assert.deepEqual(journal.pending(walletId), []);
    assert.equal(journal.pending(walletId, true)[0]?.txid, txid);
    assert.equal(f.store.waitingForSettlement(), true);
    assert.throws(() => journal.check(walletId, { ...plan, nonce: 5 }));
    assert.throws(() => f.store.evm.check(walletId, { ...next, nonce: plan.nonce }, null), /nonce/);
    assert.doesNotThrow(() => f.store.evm.check(walletId, next, null));
    const audit = new DatabaseSync(f.path, { readOnly: true });
    t.after(() => audit.close());
    const count = () => audit.prepare('SELECT count(*) AS n FROM evm_revoke_events WHERE txid=?').get(txid)!.n;
    const before = count();
    journal.record(walletId, txid, receipt, [id]);
    journal.record(walletId, txid, { ...receipt, confirmations: 41 }, [id]);
    assert.equal(count(), before);
    assert.equal(journal.info(walletId, second.id)?.state, 'conflict');
    journal.record(walletId, txid, { ...receipt, confirmations: 45 }, [second.id]);
    assert.equal(count(), Number(before) + 1);
    assert.equal(f.store.waitingForSettlement(), false);
    assert.deepEqual(journal.tasks(walletId), []);
    assert.equal(journal.info(walletId, second.id)?.state, 'cleared');
    journal.record(walletId, txid, { ...receipt, blockHash: '0x' + hash('reorg') }, [id, second.id]);
    assert.equal(journal.info(walletId, id)?.state, 'conflict');
    assert.equal(f.store.waitingForSettlement(), true);
    assert.throws(() => f.store.evm.check(walletId, next, null), /nonce/);
});

test('new deposits observed during revocation stay separate from signing proofs and a batch contributes only one fee', async t => {
    const f = await setup(t);
    const sync = new WalletSync(f.store, f.secrets, async () => undefined);
    const fingerprint = scope.binding.source_fingerprint;
    const dashboard = async () => {
        const result = await sync.execute(wallet, { kind: 'dashboard', fingerprint, refresh: false });
        assert.equal(result.kind, 'dashboard');
        return result.data;
    };
    const first = await sweep(2);
    const second = await sweep(3);
    const source = localSource(wallet, { kind: 'scanLocal', fingerprint, first: 2, last: 3, nodeUrl,
        contractAddress: scope.binding.contract_address! });
    const scans = [first, second].map(({ intent }) => ({
        item: { ...intent.item, credited: false, status: 'confirmed' }, proofs: intent.proofs, minimum: intent.minimum,
    }));
    f.store.commitLocal(wallet, source, scans);
    for (const original of [first, second]) {
        await f.save(original);
        f.store.evm.record(walletId, original.id, 'observed', receipt);
    }
    const later = structuredClone(scans);
    later[0]!.item.evidence[0]!.tx_hash = later[0]!.proofs[0]!.tx_hash = hash('later payment');
    later[0]!.item.evidence[0]!.units = '987';
    f.store.commitLocal(wallet, source, later);

    const pending = await dashboard();
    assert.equal(pending.revocations.filter(r => r.state === 'waiting').length, 2);
    assert.equal(pending.rows[0]!.units, '987');
    assert.match(pending.rows[0]!.reason, /撤销/);
    assert.equal(pending.pendingUnits, '0');
    assert.equal(pending.reports.all.fee, '200');
    assert.deepEqual(f.store.snapshot(wallet, source, [first.intent.item.ref])[0], scans[0]!.item);
    const signed = await batch(first, second);
    const journal = f.store.evm.revocations;
    journal.save(walletId, signed, await f.secrets.seal(JSON.stringify(signed)));
    assert.equal((await dashboard()).revocations.filter(r => r.state === 'pending').length, 2);
    journal.record(walletId, signed.signed.txid, receipt, [first.id, second.id]);
    const cleared = await dashboard();
    assert.equal(cleared.revocations.length, 0);
    assert.equal(cleared.reports.all.fee, '300');
    assert.equal(cleared.reports.all.success, 2);
    assert.equal(cleared.pendingUnits, '0');
    assert.match(cleared.rows[0]!.reason, /重新扫描/);
    f.store.commitLocal(wallet, source, later);
    assert.equal((await dashboard()).pendingUnits, '987');
});
