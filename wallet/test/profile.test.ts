import { test, type TestContext } from 'node:test';
import assert from 'node:assert/strict';
import type { ProfileAction } from '../src/contracts.js';
import { encryptBackup } from '../src/core/backup.js';
import { newDraft } from '../src/core/wallet.js';
import { SyncStore } from '../src/core/sync-store.js';
import { profileRequest } from '../src/core/profile.js';
import { localSource } from '../src/core/local-source.js';
import { EthereumNode } from '../src/core/evm-node.js';
import { maxTokenGas, sponsorOverhead } from '../src/core/evm.js';
import { revokeGas } from '../src/core/evm-revoke.js';

const password = 'test wallet profile 2026';
const passphrase = 'additional test phrase';

function fixture(t: TestContext) {
    const wallet = newDraft({ environment: 'testnet', name: 'test', passphrase });
    const store = new SyncStore(':memory:');
    t.after(() => store.close());
    const vault = new Map<string, string>();
    const secrets = {
        available: async () => true,
        seal: async (value: string) => {
            const key = 'sealed-' + vault.size;
            vault.set(key, value);
            return Buffer.from(key);
        },
        unseal: async (ref: Buffer) => vault.get(ref.toString())!,
    };
    const context = { store, secrets, signal: new AbortController().signal };
    const request = (action: ProfileAction, backup?: Buffer, active = true) =>
        profileRequest(wallet, backup, action, context, () => active);
    return { context, wallet, store, request };
}

test('local display and alert preferences stay wallet-bound and cannot overwrite an inaccessible profile', async t => {
    const { context, wallet, store, request } = fixture(t);
    const id = wallet.summary.id;
    const settings = { kind: 'saveProfile', name: '本机钱包', lowEth: '100000000', lowTrx: '0', lowCapacity: 20, scanMinutes: 5 } as const;
    assert.equal((await request(settings)).kind, 'walletProfile');
    const sealed = store.profile(id)!;
    assert.ok(!sealed.includes(settings.name));
    assert.equal(wallet.summary.name, 'test');
    assert.equal(wallet.summary.id, id);
    const profile = await request({ kind: 'walletProfile' });
    assert.ok(profile.kind === 'walletProfile' && profile.profile.name === settings.name && profile.profile.lowCapacity === 20);
    await assert.rejects(request({ ...settings, name: 'bad\u202dname' }));
    await assert.rejects(request({ ...settings, lowTrx: '-1000' }));
    await assert.rejects(request({ ...settings, scanMinutes: 1 }));
    const other = newDraft({ environment: 'mainnet', name: 'other', passphrase });
    store.saveProfile(other.summary.id, sealed);
    await assert.rejects(profileRequest(other, undefined, { kind: 'walletProfile' }, context, () => true), /无法读取/);
    context.secrets.available = async () => false;
    await assert.rejects(request(settings), /无法读取/);
    assert.deepEqual(store.profile(id), sealed);
});

test('fee estimates use the wallet fee account and alert only on active, verified low readings', async t => {
    const { context, wallet, request } = fixture(t);
    const charge = BigInt(maxTokenGas + sponsorOverhead + revokeGas(1)) * 2000000000n;
    let data = { rate: '2000000000', balance: String(charge * 3n - 1n) };
    const read = t.mock.method(EthereumNode.prototype, 'feeBalance', async () => data);
    const warnings: string[] = [];
    const action = { kind: 'feeSnapshot', network: 'ethereum-sepolia', nodeUrl: 'https://example.org' } as const;
    const check = (active = true) => profileRequest(wallet, undefined, action, context, () => active, asset => warnings.push(asset));
    const snapshot = await check();
    assert.ok(snapshot.kind === 'feeSnapshot' && snapshot.data.capacity === 2);
    assert.deepEqual(read.mock.calls[0]?.arguments, [false, wallet.feeAddress]);
    assert.deepEqual(warnings, ['ETH']);
    await check(false);
    await assert.rejects(request({ ...action, network: 'ethereum-mainnet' }), /节点费率/);
    assert.equal(read.mock.calls.length, 2);
    data = { rate: '0', balance: '1000' };
    const unknown = await check();
    assert.ok(unknown.kind === 'feeSnapshot' && unknown.data.capacity === null);
    assert.deepEqual(warnings, ['ETH']);
    await request({ kind: 'saveProfile', name: '默认', lowEth: '1001', lowTrx: '0', lowCapacity: 0, scanMinutes: 0 });
    await check();
    assert.deepEqual(warnings, ['ETH', 'ETH']);
});

test('target defaults require original wallet credentials, correct network and explicit confirmation, never affect grants', async t => {
    const { wallet, store, request } = fixture(t);
    const backup = await encryptBackup(wallet.payload, password);
    const branch = wallet.branches[2]!;
    const fingerprint = branch.fingerprint;
    const scope = localSource(wallet, { kind: 'scanLocal', first: 2, last: 2, nodeUrl: '', contractAddress: '', fingerprint });
    store.commitLocal(wallet, scope, [{ item: { ref: 'b'.repeat(64), request_ref: 'c'.repeat(64), address: branch.addresses[2]!,
        index: 2, status: 'empty', version: 1, credited: false, review: false, evidence: [] }, proofs: [], minimum: 3 }]);
    const address = '0x' + '1'.repeat(40);
    const action = { kind: 'saveTarget', fingerprint, scope: '', address, note: 'cold', confirm: address, password, passphrase } as const;
    await assert.rejects(request({ ...action, confirm: '' }, backup), /不一致/);
    await assert.rejects(request({ ...action, scope: 'missing' }, backup), /来源/);
    await assert.rejects(request({ ...action, passphrase: '' }, backup), /恢复/);
    for (const target of [wallet.feeAddress!, branch.addresses[2]!, wallet.branches[0]!.addresses[1]!]) {
        await assert.rejects(request({ ...action, address: target, confirm: target }, backup), /独立/);
    }
    assert.equal((await request(action, backup, false)).kind, 'locked');
    assert.equal(store.profile(wallet.summary.id), null);
    await request(action, backup);
    const second = '0x' + '2'.repeat(40);
    const saved = await request({ ...action, address: second, confirm: second, scope: scope.id }, backup);
    assert.ok(saved.kind === 'walletProfile');
    assert.deepEqual(saved.profile.targets.map(t => t.address), [address, second]);
    assert.ok(!JSON.stringify(saved).includes(password) && !JSON.stringify(saved).includes(passphrase));
    const deleted = await request({ ...action, address: '', confirm: '', scope: scope.id }, backup);
    assert.ok(deleted.kind === 'walletProfile');
    assert.deepEqual(deleted.profile.targets.map(t => t.address), [address]);
    assert.deepEqual(store.auto.unattended(), []);
});
