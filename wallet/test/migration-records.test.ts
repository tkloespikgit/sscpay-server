import assert from 'node:assert/strict';
import { test } from 'node:test';
import { AutoEngine } from '../src/core/auto-engine.js';
import { accountFor, today } from '../src/core/auto-journal.js';
import { EthereumNode } from '../src/core/evm-node.js';
import { signEvm } from '../src/core/evm-sign.js';
import { EvmSweeps } from '../src/core/evm-sweeps.js';
import type { LocalObservation, LocalPayment } from '../src/core/local-scan.js';
import { localSource } from '../src/core/local-source.js';
import { activateMainnet, assertScopeAllowed, clearMainnet } from '../src/core/mainnet.js';
import { signRequest } from '../src/core/sign-request.js';
import { custodian } from '../src/core/sweep-journal.js';
import { hash } from '../src/core/sync-protocol.js';
import { WalletSync, type SecretStorage } from '../src/core/sync.js';
import { scopeId, SyncStore } from '../src/core/sync-store.js';
import { TronRpcNode } from '../src/core/tron-node.js';
import { signTron } from '../src/core/tron-sign.js';
import { EsploraNode } from '../src/core/utxo-node.js';
import { verifiedBackup } from '../src/core/wallet.js';
import { fixture } from './auto-grant-fixture.js';

function storage(tag: string): SecretStorage {
    return {
        async available() { return true; },
        async seal(value) { return Buffer.from(tag + value); },
        async unseal(sealed) {
            if (!sealed.toString().startsWith(tag)) throw new Error('different device');
            return sealed.toString().slice(tag.length);
        }
    };
}

const legacy = storage('old-machine:');
const current = storage('new-machine:');
const btc = 'a'.repeat(64);
const evm = 'b'.repeat(64);
const tron = 'c'.repeat(64);
const device = Buffer.from('old device private key');
const token = Buffer.from('old sync token');
const page = { cursor: 'f'.repeat(64), more: false, reset: true };

async function example(store: SyncStore) {
    const bitcoin = fixture(0, true);
    const ether = fixture(3, true);
    const usdt = fixture(4, true);
    const { backup, password, passphrase } = bitcoin.grant;
    const wallet = await verifiedBackup(backup, password, passphrase);
    const id = wallet.summary.id;
    const recover = () => ({ backup: Buffer.from(backup), password, passphrase });
    const created = new Date().toISOString();
    const request = bitcoin.bitcoin();
    const { scope, items, spend } = request;
    const signed = await signRequest({ ...request, ...recover() });
    const proofs = spend.inputs.map(({ txid, vout }) => ({ txid, vout, height: 32, blockHash: '5'.repeat(64), minimum: 6 }));
    const transfer = { id: btc, scope, items, spend, signed, proofs, created };
    store.register(wallet, scope, token, [], device);
    store.commit(scope.id, items, page);
    store.journal.reserve(id, scope, btc, spend, Date.now() + 60_000);
    store.journal.save(id, scope, btc, spend, signed.txid, await legacy.seal(JSON.stringify(transfer)));
    store.journal.record(id, btc, 'observed', { state: 'confirmed', height: 200, blockHash: '4'.repeat(64), confirmations: 10 });

    const gas = ether.ethereum(true);
    const payment = { id: evm, job: evm, intent: gas.intent, created, autoPolicy: ether.policy.version,
        signed: await signEvm({ ...gas, ...recover() }) };
    const owner = gas.intent.scope;
    store.register(wallet, owner, token, [], device);
    store.commit(owner.id, [gas.intent.item], page);
    const book = await store.auto.read(id, legacy);
    const account = accountFor(ether.policy);
    book.accounts[owner.id] = account;
    const signal = new AbortController().signal;
    await store.auto.commit(book, owner.id, 'enabled', legacy, signal);
    account.count = 1;
    account.units = gas.intent.item.evidence[0]!.units;
    account.usage = { day: today(), amount: account.units, cost: ether.policy.maxCost, funding: ether.policy.maxFunding };
    account.work = { ref: gas.intent.item.ref, units: account.units, opened: Date.now(), pendingSince: Date.now(),
        pending: evm, previous: null, funded: false, charged: today(), spent: '0', step: 'fund' };
    await store.auto.commit(book, owner.id, 'reserved', legacy, signal);
    store.evm.save(id, payment, await legacy.seal(JSON.stringify(payment)), null, Date.now() + 60_000);
    store.evm.record(id, evm, 'broadcast', { state: 'pending' });

    const trc = usdt.shasta();
    const tokenPayment = { id: tron, job: tron, parent: null, intent: trc.intent,
        signed: await signTron({ ...trc, ...recover() }) };
    store.register(wallet, trc.intent.scope, token, [], device);
    store.commit(trc.intent.scope.id, [trc.intent.item], page);
    store.tron.save(id, tokenPayment, await legacy.seal(JSON.stringify(tokenPayment)), Date.now() + 10_000);
    store.tron.record(id, tron, 'timeout', { state: 'unknown' });

    // Other wallet data and device credentials must not enter this export.
    const other = fixture(2);
    const g = other.grant;
    const otherWallet = await verifiedBackup(g.backup, g.password, g.passphrase);
    store.register(otherWallet, other.policy.scope, token, []);
    clearMainnet();
    const json = JSON.stringify(await store.exportMigration(wallet, legacy));
    for (const excluded of [device.toString(), token.toString(), page.cursor, token.toString('base64'), device.toString('base64'),
        'old-machine:', otherWallet.summary.id, other.policy.scope.id, wallet.payload.phrase, password, passphrase]) {
        assert.equal(json.includes(excluded), false);
    }
    return { wallet, otherWallet, id, data: JSON.parse(json), transfer, payment, tokenPayment, owner, book };
}

test('migration moves signed records and active reservations, expires the original device and preserves automatic budgets', async t => {
    const old = new SyncStore(':memory:');
    const restored = new SyncStore(':memory:');
    t.after(() => { old.close(); restored.close(); clearMainnet(); });
    const { wallet, id, data, transfer, payment, tokenPayment, owner, book } = await example(old);
    const summary = restored.inspectMigration(wallet, data);
    assert.equal(summary.sources, 3);
    assert.equal(summary.addresses, 3);
    assert.equal(summary.transactions, 3);
    assert.equal(summary.policies, 1);
    assert.equal(summary.pending, 2);
    assert.equal(summary.targets.length, 3);
    assert.ok(summary.targets.some(row => row.target === payment.intent.target && row.automatic &&
        row.methodId === owner.binding.method_id && row.merchantId === 'channel'));
    activateMainnet(owner, { auto: true, fund: true, delegate: false });
    restored.assertMigrationDestination(wallet);
    await restored.importMigration(wallet, data, current);
    assert.throws(() => restored.assertMigrationDestination(wallet), /不能覆盖/);
    await assert.rejects(restored.importMigration(wallet, data, current), /不能覆盖/);
    assert.throws(() => assertScopeAllowed(owner));
    assert.equal(restored.mainnetDevice(wallet, owner), null);
    assert.throws(() => restored.load(wallet, owner.id), /重新授权/);
    const imported = restored.sources(wallet).find(s => s.id === owner.id)!;
    assert.equal(imported.offline, false);
    assert.equal(imported.timestamp, new Date(0).toISOString());
    const cache = restored.page(wallet, imported, 0);
    assert.equal(cache.total, 1);
    assert.equal(cache.rows[0]?.reserved, true);
    assert.equal(cache.rows[0]?.stale, true);

    const saved = restored.journal.read(id, btc);
    assert.equal(saved.state.state, 'confirmed');
    assert.deepEqual(JSON.parse(await current.unseal(saved.sealed)), transfer);
    await assert.rejects(legacy.unseal(saved.sealed));
    assert.throws(() => restored.journal.check(id, transfer.scope, transfer.spend), /占用/);
    assert.equal(restored.evm.verify(id, payment).state, 'pending');
    assert.equal(restored.tron.verify(id, tokenPayment).state, 'unknown');
    assert.throws(() => restored.evm.check(id, payment.intent, null), /已有归集记录/);
    const updated = await restored.auto.read(id, current);
    assert.deepEqual(updated.accounts, book.accounts);
    assert.equal(updated.revision, book.revision + 1);
    assert.equal(restored.auto.unsigned(id, owner.id, evm), false);
    for (const key of [btc, evm, tron]) assert.equal(restored.importedTransfer(key), true);
    assert.equal(restored.importedTransfer('d'.repeat(64)), false);
    const next = await restored.exportMigration(wallet, current);
    assert.deepEqual(restored.inspectMigration(wallet, next), summary);
    const another = { ...owner, origin: 'https://another.example.test' };
    another.id = scopeId(wallet, another.origin, owner.binding, false);
    assert.throws(() => restored.register(wallet, another, token, [], device), /其他站点/);
    const replacement = Buffer.from('new-device');
    restored.register(wallet, owner, Buffer.from('new-token'), [], replacement);
    assert.deepEqual(restored.mainnetDevice(wallet, owner), replacement);
    assert.throws(() => restored.selected(wallet, owner, []), /同步/);
    restored.commit(owner.id, [payment.intent.item], page);
    assert.deepEqual(restored.selected(wallet, owner, [payment.intent.item.ref]), [payment.intent.item]);
    assert.deepEqual([...restored.automaticReceipts(wallet, owner)], []);
    const renewed = fixture(0, true).policy;
    restored.register(wallet, renewed.scope, token, [], replacement);
    restored.commit(renewed.scope.id, transfer.items, page);
    activateMainnet(renewed.scope, { auto: true, fund: false, delegate: false });
    const sync = new WalletSync(restored, current, async () => undefined, async () => assert.fail('no network'));
    const engine = new AutoEngine(restored, current, sync, {
        utxo: () => assert.fail('an imported manual transfer cannot verify the new device'),
        evm: () => ({
            async inspect() { assert.fail('no new transaction'); },
            async broadcast() { assert.fail('no new transaction'); },
            async status(_, signed) {
                assert.equal(signed.txid, payment.signed.txid);
                return { state: 'pending' };
            }
        })
    });
    const signal = new AbortController().signal;
    assert.equal(await engine.verifyManual(wallet, renewed, signal), null);
    const policy = fixture(3, true).policy;
    restored.register(wallet, policy.scope, token, [], replacement);
    restored.commit(policy.scope.id, [payment.intent.item], page);
    activateMainnet(policy.scope, { auto: true, fund: true, delegate: false });
    assert.equal((await engine.observe(wallet, policy, payment.intent.item.ref, evm, signal)).state, 'pending');
});

test('invalid records, changed wallets, a failed keychain, cancellation and reservation conflicts cannot partially restore', async t => {
    const old = new SyncStore(':memory:');
    const restored = new SyncStore(':memory:');
    t.after(() => { old.close(); restored.close(); clearMainnet(); });
    const { wallet, otherWallet, data, id, transfer, owner } = await example(old);
    assert.throws(() => restored.inspectMigration(otherWallet, data));
    const corrupt = [
        { ...data, extra: 'unexpected' },
        { ...data, owner: 'e'.repeat(64) },
        { ...data, events: [] },
        { ...data, attempts: [] },
        { ...data, evm: [] },
    ];
    const altered = structuredClone(data);
    altered.book.accounts[owner.id].settings.target = transfer.spend.target;
    const invalid = structuredClone(data);
    invalid.utxo[0].archive.signed.raw = '00';
    const changed = structuredClone(data);
    changed.tron[0].status = { state: 'pending' };
    const deviceCopy = structuredClone(data);
    deviceCopy.sources[0].sealed = 'private';
    const duplicate = structuredClone(data);
    duplicate.sources.push(duplicate.sources[0]);
    for (const bad of [...corrupt, altered, invalid, changed, deviceCopy, duplicate]) {
        await assert.rejects(restored.importMigration(wallet, bad, current));
    }
    await assert.rejects(restored.importMigration(wallet, data, { ...current, unseal: legacy.unseal }), /different device/);
    await assert.rejects(restored.importMigration(wallet, data, current, () => false), /取消/);
    const hold = '9'.repeat(64);
    restored.journal.reserve(id, transfer.scope, hold, transfer.spend, Date.now() + 60_000);
    await assert.rejects(restored.importMigration(wallet, data, current), /占用/);
    assert.deepEqual(restored.sources(wallet), []);
    assert.equal(restored.importedTransfer(evm), false);
    assert.deepEqual(restored.journal.ids(id), []);
    assert.deepEqual(restored.evm.ids(id), []);
    assert.equal((await restored.auto.read(id, current)).revision, 0);
    restored.assertMigrationDestination(wallet);
    restored.journal.releaseUnsigned(hold);
    await restored.importMigration(wallet, data, current);
    assert.equal(restored.importedTransfer(evm), true);
});

test('offline receipts retain their identity and a local change while resealing prevents overwrite', async t => {
    const old = new SyncStore(':memory:');
    const restored = new SyncStore(':memory:');
    t.after(() => { old.close(); restored.close(); clearMainnet(); });
    const f = fixture(2);
    const { backup, password, passphrase } = f.grant;
    const wallet = await verifiedBackup(backup, password, passphrase);
    const { origin, binding } = f.policy.scope;
    const scope = { ...f.policy.scope, offline: true, id: scopeId(wallet, origin, binding, true) };
    const item = f.ethereum().intent.item;
    old.register(wallet, scope, null, [item]);
    const unavailable = { ...current, available: async () => false };
    const data = await old.exportMigration(wallet, unavailable);
    await restored.importMigration(wallet, data, unavailable);
    assert.deepEqual(restored.load(wallet, scope.id).scope, scope);
    assert.deepEqual(restored.page(wallet, scope, 0).rows[0]?.item, item);

    const active = await example(old);
    const concurrent = {
        ...current,
        async seal(value: string) {
            restored.register(active.wallet, active.owner, token, [], device);
            return current.seal(value);
        }
    };
    await assert.rejects(restored.importMigration(active.wallet, active.data, concurrent), /不能覆盖/);
    assert.deepEqual(restored.mainnetDevice(active.wallet, active.owner), device);
    assert.equal(restored.importedTransfer(tron), false);
    assert.deepEqual(restored.load(wallet, scope.id).scope, scope);
});

test('a second move preserves a confirmed gas payment, its token transfer and an unsigned budget checkpoint', async t => {
    const first = new SyncStore(':memory:');
    const second = new SyncStore(':memory:');
    const third = new SyncStore(':memory:');
    t.after(() => { first.close(); second.close(); third.close(); clearMainnet(); });
    const { wallet, data, id, owner, payment } = await example(first);
    await second.importMigration(wallet, data, current);
    second.register(wallet, owner, token, [], device);
    const ether = fixture(3, true);
    // Re-pairing changes the authorization timestamp while preserving the scope and policy digest.
    const request = ether.ethereum();
    const fee = '21000000000000';
    const key = 'd'.repeat(64);
    second.evm.record(id, evm, 'observed', { state: 'confirmed', height: 400, blockHash: '0x' + 'a'.repeat(64),
        fee, confirmations: 20 });
    request.intent.spent = fee;
    request.intent.funded = payment.intent.units;
    const { backup, password, passphrase } = ether.grant;
    const archive = { id: key, job: evm, created: new Date().toISOString(), intent: request.intent,
        signed: await signEvm({ ...request, backup: Buffer.from(backup), password, passphrase }) };
    second.evm.save(id, archive, await current.seal(JSON.stringify(archive)), evm, Date.now() + 60_000);
    const book = await second.auto.read(id, current);
    const account = book.accounts[owner.id]!;
    const unsigned = 'e'.repeat(64);
    const signal = new AbortController().signal;
    // A crash before signing records a reservation but never invents a signed transaction.
    account.work = { ...account.work!, pending: unsigned, previous: null, ref: '6'.repeat(64) };
    await second.auto.commit(book, owner.id, 'reserved', current, signal);
    second.remove(wallet, owner.id);
    clearMainnet();
    const next = await second.exportMigration(wallet, current);
    assert.equal(third.inspectMigration(wallet, next).transactions, 4);
    await third.importMigration(wallet, next, legacy);
    assert.deepEqual(third.evm.ids(id, evm), [key, evm]);
    assert.equal(third.evm.verify(id, payment).state, 'confirmed');
    assert.equal(third.evm.verify(id, archive).state, 'unknown');
    assert.equal(third.auto.unsigned(id, owner.id, unsigned), true);
    assert.equal(third.importedTransfer(unsigned), false);
    assert.equal(third.importedTransfer(key), true);
    assert.deepEqual((await third.auto.read(id, legacy)).accounts, book.accounts);
});

test('a repeated local ETH address retains both signed rounds across moves and can sweep a later payment', async t => {
    const first = new SyncStore(':memory:');
    const second = new SyncStore(':memory:');
    const third = new SyncStore(':memory:');
    t.after(() => { first.close(); second.close(); third.close(); });
    const fixtureEth = fixture(2);
    const { backup, password, passphrase } = fixtureEth.grant;
    const wallet = await verifiedBackup(backup, password, passphrase);
    const id = wallet.summary.id;
    const request = fixtureEth.ethereum();
    const base = request.intent;
    const scope = localSource(wallet, { kind: 'scanLocal', nodeUrl: fixtureEth.policy.nodeUrl, first: 2, last: 2,
        fingerprint: base.scope.binding.source_fingerprint, contractAddress: '' });
    const { address, ref } = base.item;
    const scan = (store: SyncStore, index: number) => {
        const tx_hash = hash('deposit-' + index);
        const evidence = [{ ...base.item.evidence[0]!, tx_hash }];
        const item = { ...base.item, status: 'confirmed', credited: false, evidence };
        const proofs = [{ ...base.proofs[0]!, tx_hash, height: 120 + index * 20, block_hash: '0x' + hash('deposit-block-' + index) }];
        store.commitLocal(wallet, scope, [{ item, proofs, minimum: base.minimum }]);
        const receipt = store.selected(wallet, scope, [ref])[0]!;
        assert.deepEqual(receipt.evidence, evidence);
        const previousSweep = store.boundary(wallet, scope, address);
        const nonce = previousSweep?.nonce ?? base.nonce;
        const sourceWei = String(BigInt(base.snapshot.sourceWei) + BigInt(previousSweep?.remainingWei ?? '0'));
        return { ...base, scope, item: receipt, ...store.localProof(wallet, scope, receipt), nonce,
            ...(previousSweep ? { previousSweep } : {}), snapshot: { ...base.snapshot, sourceNonce: nonce, sourceWei } };
    };
    const sweep = async (store: SyncStore, index: number) => {
        const intent = scan(store, index);
        const key = hash('transfer-' + index);
        const signed = await signEvm({ ...request, intent, backup: Buffer.from(backup), password, passphrase });
        const archive = { id: key, job: key, created: new Date().toISOString(), intent, signed };
        store.evm.save(id, archive, await legacy.seal(JSON.stringify(archive)), null, Date.now() + 60_000);
        assert.equal(store.history(wallet, scope, address).busy, true);
        store.evm.record(id, key, 'observed', { state: 'confirmed', height: 130 + index * 20, confirmations: 30,
            blockHash: '0x' + hash('outgoing-block-' + index), fee: '21000000000000' });
        assert.equal(store.history(wallet, scope, address).busy, false);
    };
    await sweep(first, 1);
    await sweep(first, 2);
    const data = await first.exportMigration(wallet, legacy);
    const tampered = JSON.parse(JSON.stringify(data));
    tampered.evm[1].archive.intent.previousSweep.txid = '0x' + hash('unrelated');
    assert.throws(() => second.inspectMigration(wallet, tampered));
    await second.importMigration(wallet, data, current);
    assert.deepEqual(second.history(wallet, scope, address), first.history(wallet, scope, address));
    assert.equal(second.boundary(wallet, scope, address)?.remainingWei, '42000000000000');
    assert.equal(second.boundary(wallet, scope, address)?.nonce, 5);
    scan(second, 3);
    // Move again before signing the most recent local snapshot.
    await third.importMigration(wallet, await second.exportMigration(wallet, current), legacy);
    await sweep(third, 3);
    const history = third.history(wallet, scope, address);
    assert.deepEqual(history.consumed.map(e => e.tx_hash), [1, 2, 3].map(i => hash('deposit-' + i)));
    assert.equal(history.last?.remainingWei, '63000000000000');
    assert.equal(third.inspectMigration(wallet, await third.exportMigration(wallet, legacy)).transactions, 3);
});

test('a local move restores signed input and token proofs after a rescan and resumes at token transfer, without repeating funding', async t => {
    const old = new SyncStore(':memory:');
    const restored = new SyncStore(':memory:');
    t.after(() => { old.close(); restored.close(); clearMainnet(); });
    t.mock.method(globalThis, 'fetch', async () => assert.fail('unexpected external request'));
    const bitcoin = fixture(0, true);
    const ether = fixture(3, true);
    const usdt = fixture(4, true);
    const { backup, password, passphrase } = bitcoin.grant;
    const wallet = await verifiedBackup(backup, password, passphrase);
    const id = wallet.summary.id;
    const created = new Date().toISOString();
    const auth = () => ({ backup: Buffer.from(backup), password, passphrase });
    const request = bitcoin.bitcoin();
    const gas = ether.ethereum(true);
    const trc = usdt.shasta();
    const { nodeUrl } = bitcoin.policy;
    const paired = bitcoin.policy.scope;
    clearMainnet();

    const input = request.spend.inputs[0]!;
    const btcPayment = { tx_hash: input.txid, position: 'vout:0', units: input.units, height: 32, block_hash: '5'.repeat(64) };
    let spent = false;
    const discover = (payment: LocalPayment, transferred = true) =>
        async (): Promise<LocalObservation[]> => [spent && transferred ? 'empty' : [payment]];
    t.mock.method(EsploraNode.prototype, 'discover', discover(btcPayment));
    t.mock.method(EthereumNode.prototype, 'discover', discover({ ...gas.intent.proofs[0]!, units: gas.intent.snapshot.tokenUnits }, false));
    t.mock.method(TronRpcNode.prototype, 'discover', discover({ ...trc.intent.proofs[0]!, units: trc.intent.snapshot.tokenUnits }));
    const sync = (store: SyncStore, secrets: SecretStorage) =>
        new WalletSync(store, secrets, async () => undefined, async () => assert.fail('no platform requests'));
    const scan = async (service: WalletSync, index: number) => {
        const result = await service.execute(wallet, { kind: 'scanLocal', nodeUrl, first: 2, last: 2,
            fingerprint: wallet.branches[index]!.fingerprint, contractAddress: '' });
        assert.ok(result.kind === 'addresses');
        return { scope: result.data.scope, item: result.data.rows[0]!.item };
    };
    const source = sync(old, legacy);
    const coin = await scan(source, 0);
    const eth = await scan(source, 3);
    const trx = await scan(source, 4);
    for (const { scope } of [coin, eth, trx]) activateMainnet(scope, { auto: false, fund: true, delegate: false });
    const signal = new AbortController().signal;
    const { spend } = request;
    const items = [coin.item];
    const signed = await signRequest({ ...request, ...auth(), scope: coin.scope, items });
    const proofs = await source.checkSpend(wallet, coin.scope, items, spend.target, signal);
    const transfer = { id: btc, scope: coin.scope, items, spend, signed, proofs, created };
    old.journal.reserve(id, coin.scope, btc, spend, Date.now() + 60_000);
    old.journal.save(id, coin.scope, btc, spend, signed.txid, await legacy.seal(JSON.stringify(transfer)));
    const intent = { ...gas.intent, ...eth };
    const funding = { id: evm, job: evm, created, intent, signed: await signEvm({ ...gas, ...auth(), intent }) };
    old.evm.save(id, funding, await legacy.seal(JSON.stringify(funding)), null, Date.now() + 60_000);
    const tronIntent = { ...trc.intent, ...trx };
    const tronTransfer = { id: tron, job: tron, parent: null, intent: tronIntent,
        signed: await signTron({ ...trc, ...auth(), intent: tronIntent }) };
    old.tron.save(id, tronTransfer, await legacy.seal(JSON.stringify(tronTransfer)), Date.now() + 10_000);

    const local = JSON.parse(JSON.stringify(await old.exportMigration(wallet, legacy)));
    assert.equal(local.owner, null);
    assert.throws(() => restored.inspectMigration(wallet, { ...local, owner: custodian(coin.scope) }));
    const invalid = structuredClone(local);
    invalid.sources[0].rows[0].item.evidence[0].units = '10';
    await assert.rejects(restored.importMigration(wallet, invalid, current));
    restored.assertMigrationDestination(wallet);
    old.register(wallet, paired, token, [], device);
    const combined = JSON.parse(JSON.stringify(await old.exportMigration(wallet, legacy)));
    assert.equal(combined.owner, custodian(paired));
    await restored.importMigration(wallet, combined, current);
    assert.throws(() => restored.load(wallet, paired.id), /重新授权/);
    assert.equal(restored.mainnetDevice(wallet, paired), null);
    assert.throws(() => restored.selected(wallet, eth.scope, [eth.item.ref]), /扫描/);
    assert.throws(() => assertScopeAllowed(eth.scope));
    const destination = sync(restored, current);
    spent = true;
    for (const [index, original] of [[0, coin], [3, eth], [4, trx]] as const) {
        const moved = await scan(destination, index);
        assert.deepEqual(moved, original);
        assert.deepEqual(restored.localProof(wallet, moved.scope, moved.item), old.localProof(wallet, original.scope, original.item));
        assert.deepEqual([...restored.automaticReceipts(wallet, moved.scope)], []);
        activateMainnet(moved.scope, { auto: false, fund: false, delegate: false });
    }
    assert.deepEqual(await destination.checkSpend(wallet, coin.scope, items, spend.target, signal), proofs);
    assert.deepEqual((await destination.checkTron(wallet, trx.scope, trx.item, tronIntent.target, signal)).proofs, tronIntent.proofs);

    const sent: string[] = [];
    const service = new EvmSweeps(restored, current, destination, async () => true, signEvm, () => ({
        async inspect(context) {
            assert.deepEqual(context.proofs, intent.proofs);
            return ether.ethereum().intent.snapshot;
        },
        async status(_, prior) {
            assert.equal(prior.txid, funding.signed.txid);
            return { state: 'confirmed', height: 400, confirmations: 20, blockHash: '0x' + 'b'.repeat(64), fee: '21000000000000' };
        },
        async broadcast(next, _, beforeSend) {
            assert.ok(beforeSend);
            await beforeSend();
            sent.push(next.txid);
        },
    }));
    const preview = await service.execute(wallet, Buffer.from(backup), { kind: 'evmNext', id: evm, nodeUrl });
    assert.ok(preview.kind === 'evmPreview' && preview.plan.step === 'token');
    await service.execute(wallet, Buffer.from(backup), { kind: 'evmConfirm', id: preview.plan.id,
        target: intent.target, password, passphrase });
    assert.equal(sent.length, 1);
    assert.notEqual(sent[0], funding.signed.txid);
    assert.deepEqual(restored.evm.ids(id, evm), [preview.plan.id, evm]);
    const movedAgain = await restored.exportMigration(wallet, current);
    assert.equal(restored.inspectMigration(wallet, movedAgain).transactions, 4);
});
