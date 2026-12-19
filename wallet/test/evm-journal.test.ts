import assert from 'node:assert/strict';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { DatabaseSync } from 'node:sqlite';
import { test, type TestContext } from 'node:test';
import type { EvmArchive } from '../src/core/evm-journal.js';
import type { EvmStatus } from '../src/core/evm.js';
import { hash } from '../src/core/sync-protocol.js';
import { SyncStore } from '../src/core/sync-store.js';

const wallet = 'test-wallet';
const account = (role: string) => '0x' + hash(role).slice(0, 40);
const finalized = { state: 'confirmed', height: 81, confirmations: 64, blockHash: '0x' + hash('block'), fee: '200000' } as const;

function archive(name: string, owner = 'user:7'): EvmArchive {
    const id = hash(name);
    const feeAddress = account(name + ' payer');
    const contract = account('contract');
    const binding = {
        ref: hash(id), owner, merchant_id: '15', method_id: '6', version: 1, environment: 'testnet', network: 'ethereum-sepolia',
        asset: 'USDT', source_fingerprint: hash(owner), path: "m/44'/60'/3'/0", script: 'eip55', contract_address: contract,
    } as const;
    const scope = { binding, id: hash(owner), origin: 'https://pay.example.test', offline: false, timestamp: new Date().toISOString() };
    return {
        id, job: id, created: new Date().toISOString(), signed: { raw: 'sealed test bytes', txid: '0x' + hash(id) },
        intent: {
            scope, item: { ref: hash('item-' + id), request_ref: hash('request-' + id), address: account(name + ' source'),
                index: 2, version: 1, credited: true, review: false, status: 'credited', evidence: [] },
            proofs: [], minimum: 12, target: account(name + ' target'), feeAddress, contract, refund: false, step: 'fund',
            snapshot: { sourceWei: '0', tokenUnits: '123456', sourceNonce: 0, feeWei: '1000000000', feeNonce: 1,
                gasLimit: 80000, maxFeePerGas: '10', maxPriorityFeePerGas: '1' },
            gasLimit: 21000, maxFeePerGas: '10', maxPriorityFeePerGas: '1', from: feeAddress, nonce: 1,
            units: '800000', maxCost: '1100000', maxFunding: '800000', funded: '0', spent: '0',
        },
    };
}

async function restart(t: TestContext) {
    const dir = await mkdtemp(join(tmpdir(), 'wallet-evm-journal-'));
    const path = join(dir, 'test.sqlite');
    let store = new SyncStore(path);
    t.after(async () => { store.close(); await rm(dir, { recursive: true, force: true }); });
    const original = archive('first');
    store.evm.save(wallet, original, Buffer.from('encrypted'), null, Date.now() + 60000);
    store.close();
    store = new SyncStore(path);
    return { path, journal: store.evm, original };
}

test('after restart and without pairing data, only the same custodian may reuse a payer or target in its original role', async t => {
    const { journal, original } = await restart(t);
    journal.record(wallet, original.id, 'observed', finalized);
    const prior = original.intent;
    const roles = [prior.item.address, prior.feeAddress, prior.target];
    for (const owner of ['user:7', 'user:8']) {
        for (const [oldRole, value] of roles.entries()) {
            for (const newRole of [0, 1, 2]) {
                const candidate = archive('next', owner).intent;
                const changedCase = '0x' + value.slice(2).toUpperCase();
                if (newRole === 0) candidate.item.address = changedCase;
                if (newRole === 1) candidate.feeAddress = candidate.from = changedCase;
                if (newRole === 2) candidate.target = changedCase;
                candidate.nonce = 2;
                const check = () => journal.check(owner === 'user:7' ? wallet : 'other-wallet', candidate, null);
                if (owner === 'user:7' && oldRole === newRole && newRole !== 0) assert.doesNotThrow(check);
                else assert.throws(check, /地址|保管方/);
            }
        }
    }
    const next = archive('next', 'user:8');
    assert.throws(() => journal.check(wallet, next.intent, null), /保管方/);
    assert.doesNotThrow(() => journal.check('other-wallet', next.intent, null));
    next.intent.target = prior.item.address;
    assert.throws(() => journal.save('other-wallet', next, Buffer.from('sealed'), null, Date.now() + 60000), /保管方/);
    assert.deepEqual(journal.ids('other-wallet'), []);
    assert.deepEqual(journal.verify(wallet, original), finalized);
});

test('a successor must keep the original payer and payee and a different merchant cannot claim the receipt', async t => {
    const { journal, original } = await restart(t);
    journal.record(wallet, original.id, 'observed', finalized);
    const next = { ...original.intent, step: 'token' as const, from: original.intent.item.address, nonce: 0 };
    assert.doesNotThrow(() => journal.check(wallet, next, original.id));
    assert.throws(() => journal.check(wallet, { ...next, feeAddress: account('new payer') }, original.id));
    assert.throws(() => journal.check(wallet, { ...next, target: account('new target') }, original.id));
    const scope = { ...next.scope, id: hash('other-scope'), binding: { ...next.scope.binding, merchant_id: '16' } };
    assert.throws(() => journal.check(wallet, { ...next, scope }, original.id));
});

test('corrupt public status cannot replace sealed display fields, qualify a dependent step or silently release a nonce', async t => {
    const { journal, original, path } = await restart(t);
    const db = new DatabaseSync(path);
    t.after(() => db.close());
    const replace = db.prepare('UPDATE evm_legs SET status=? WHERE id=?');
    const next = { ...original.intent, step: 'token' as const, from: original.intent.item.address, nonce: 0 };
    const future = archive('second').intent;
    future.feeAddress = future.from = original.intent.feeAddress;
    future.nonce = 2;
    for (const damaged of [
        { ...finalized, target: account('changed') }, { ...finalized, id: hash('other') }, { ...finalized, scope: {} },
        { ...finalized, state: 'unknown' }, { ...finalized, height: 0 }, { ...finalized, fee: '-1' },
        { ...finalized, blockHash: '0x' + '0'.repeat(64) }, { ...finalized, confirmations: 0 }, { state: 'confirmed' }, {},
    ]) {
        replace.run(JSON.stringify(damaged), original.id);
        assert.throws(() => journal.verify(wallet, original));
        assert.throws(() => journal.check(wallet, next, original.id));
        assert.throws(() => journal.check(wallet, future, null));
    }
    replace.run(JSON.stringify({ state: 'pending' }), original.id);
    assert.throws(() => journal.check(wallet, future, null), /nonce/);
    assert.throws(() => journal.record(wallet, original.id, 'observed', { ...finalized, target: 'changed' } as EvmStatus));
    assert.deepEqual(journal.verify(wallet, original), { state: 'pending' });
    journal.record(wallet, original.id, 'observed', { ...finalized, state: 'failed' });
    assert.doesNotThrow(() => journal.check(wallet, future, null));
    assert.throws(() => journal.check(wallet, next, original.id));
});
