import assert from 'node:assert/strict';
import { test } from 'node:test';
import { AutoEngine } from '../src/core/auto-engine.js';
import { accountFor, today } from '../src/core/auto-journal.js';
import { signEvm } from '../src/core/evm-sign.js';
import { activateMainnet, assertScopeAllowed, clearMainnet } from '../src/core/mainnet.js';
import { signRequest } from '../src/core/sign-request.js';
import { WalletSync, type SecretStorage } from '../src/core/sync.js';
import { scopeId, SyncStore } from '../src/core/sync-store.js';
import { signTron } from '../src/core/tron-sign.js';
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
