import assert from 'node:assert/strict';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test, type TestContext } from 'node:test';
import { HDNodeWallet } from 'ethers';
import { encryptBackup, writeBackupFile } from '../src/core/backup.js';
import { derivePublicAddress, feePath } from '../src/core/hd.js';
import { activateMainnet, assertNetworkAllowed, assertScopeAllowed, clearMainnet, mainnetGrant } from '../src/core/mainnet.js';
import { contracts, createPaymentConfig } from '../src/core/payment-config.js';
import { WalletSession, type FilePicker } from '../src/core/session.js';
import { WalletSync, type SecretStorage } from '../src/core/sync.js';
import { hash, verifyBinding, verifyItem, type Binding, type Item, type Transport } from '../src/core/sync-protocol.js';
import { scopeId, SyncStore } from '../src/core/sync-store.js';
import { tronAddressBytes } from '../src/core/tron-codec.js';
import { feeAccounts, newDraft, restoreBackup } from '../src/core/wallet.js';

// BIP39 public test vector. No RPC, account lookup or transaction broadcast.
const phrase = 'abandon '.repeat(23) + 'art';
const setup = { name: 'Mainnet fixture', environment: 'mainnet', passphrase: 'TREZOR' } as const;
const recovery = { phrase, expectedId: '' };
const password = 'fixture password';
const wallet = newDraft(setup, recovery);
const backup = await encryptBackup(wallet.payload, password);
const origin = 'https://pay.example.test';
const options = { auto: false, fund: false, delegate: false };

test('fee leaves are disjoint, recoverable and absent from the read-only package, summary and backup payload', async () => {
    const { feeAddress, tronFeeAddress } = feeAccounts(wallet);
    const testnet = newDraft({ ...setup, environment: 'testnet' }, recovery);
    assert.equal(feePath('mainnet', 'ETH'), "m/44'/60'/5'/0/0");
    assert.equal(feePath('mainnet', 'TRX'), "m/44'/195'/3'/0/0");
    assert.equal(HDNodeWallet.fromPhrase(phrase, setup.passphrase, feePath('mainnet', 'ETH')).address, feeAddress);
    const trx = HDNodeWallet.fromPhrase(phrase, setup.passphrase, feePath('mainnet', 'TRX')).address;
    assert.equal(Buffer.from(tronAddressBytes(tronFeeAddress).subarray(1)).toString('hex'), trx.slice(2).toLowerCase());
    assert.equal(new Set([feeAddress, tronFeeAddress, ...Object.values(feeAccounts(testnet))]).size, 4);
    assert.deepEqual(feeAccounts(await restoreBackup(backup, password, setup.passphrase)), feeAccounts(wallet));
    const json = createPaymentConfig('mainnet', wallet.branches).json;
    for (const address of [feeAddress, tronFeeAddress]) {
        assert.ok(![json, wallet.payload, wallet.summary, testnet.summary].some(data => JSON.stringify(data).includes(address)));
    }
    assert.ok(Object.isFrozen(contracts('mainnet')));
});

function binding(i: number, merchant = 'channel', owner = 'user:31'): Binding {
    const { asset, network, fingerprint, path, script } = wallet.branches[i]!;
    return { ref: hash([merchant, owner, i].join('/')), version: 1, owner, merchant_id: merchant, method_id: String(i + 1),
        environment: 'mainnet', network, asset, source_fingerprint: fingerprint, path, script,
        contract_address: asset === 'USDT' ? contracts('mainnet')[i === 4 ? 'tron' : 'ethereum'] : null };
}

function paired(t: TestContext, read?: Transport,
    expiry = (scope: Binding): string | null => scope.merchant_id === 'channel' || scope.owner.startsWith('merchant:')
        ? null : '2099-01-01T00:00:00.000Z') {
    const store = new SyncStore(':memory:');
    t.after(() => { store.close(); clearMainnet(); });
    const keys = new Set<string>();
    const bindings = new Map<string, Binding>();
    const vault: string[] = [];
    const secrets: SecretStorage = {
        async available() { return true; },
        async seal(value) { return Buffer.from(String(vault.push(value) - 1)); },
        async unseal(ref) { return vault[Number(ref.toString())]!; },
    };
    let current: Binding;
    const transport: Transport = async request => {
        if (request.method === 'POST') {
            keys.add(JSON.parse(request.body).public_key);
            const token = hash(current.ref);
            bindings.set('Bearer ' + token, current);
            return { status: 200, json: JSON.stringify({ binding: current, token, expires_at: expiry(current) }) };
        }
        if (read && request.path !== '/wallet/v1/bindings') return read(request);
        assert.equal(request.path, '/wallet/v1/bindings');
        return { status: 200, json: JSON.stringify({ bindings: [bindings.get(request.headers.Authorization!)] }) };
    };
    const sync = new WalletSync(store, secrets, async () => undefined, transport);
    async function pair(b: Binding, site = origin) {
        current = b;
        const payload = JSON.stringify({ origin: site, binding: b, code: hash('pair') });
        const result = await sync.execute(wallet, { kind: 'pairPreview', origin: site, package: payload });
        assert.ok(result.kind === 'scopePreview');
        const id = result.scope.id;
        await sync.execute(wallet, { kind: 'confirmScope', id });
        return store.load(wallet, id).scope;
    }
    return { store, sync, pair, keys, secrets };
}

for (const source of [binding(0), binding(0, '7', 'merchant:7')]) test(source.owner +
    ' permanent mainnet pairing survives lock without carrying a signing session', async t => {
    const { pair, sync, store } = paired(t);
    const channel = await pair(source);
    assert.equal(channel.timestamp, null);
    activateMainnet(channel, { ...options, auto: true });
    const future = Date.now() + 365 * 86400000;
    t.mock.method(Date, 'now', () => future);
    assertScopeAllowed(channel, 'auto');
    clearMainnet();
    sync.lock();
    assert.throws(() => assertScopeAllowed(channel));
    assert.deepEqual(await sync.approvalScope(wallet, channel.id), channel);
    assert.deepEqual(store.sources(wallet), [channel]);
    assert.throws(() => activateMainnet({ ...channel, offline: true }, options));
});

test('temporary merchant devices and single-merchant channel views cannot obtain mainnet signing rights', async t => {
    const merchant = binding(0, '7', 'merchant:7');
    const invalid = paired(t, undefined, () => null);
    await assert.rejects(invalid.pair(binding(0, '7', 'merchant:8')));
    await assert.rejects(invalid.pair(binding(0, '7')));
    assert.deepEqual(invalid.store.sources(wallet), []);
    const timed = paired(t, undefined, () => '2099-01-01T00:00:00.000Z');
    await assert.rejects(timed.pair(binding(0)));
    const scope = await timed.pair(merchant);
    assert.equal(scope.timestamp, '2099-01-01T00:00:00.000Z');
    await assert.rejects(timed.sync.approvalScope(wallet, scope.id), /临时设备/);
    assert.throws(() => activateMainnet(scope, { ...options, auto: true }), /临时设备/);
    await assert.rejects(timed.sync.forAutomation().automaticStatus(wallet, scope, new AbortController().signal), /临时设备/);
    assert.deepEqual(timed.store.sources(wallet), [scope]);
    const transfer = await timed.store.exportMigration(wallet, timed.secrets);
    assert.deepEqual(timed.store.inspectMigration(wallet, transfer).pairedMethods, []);
});

function channelItem(index: number): Item {
    return {
        ref: hash('address:' + index), request_ref: hash('request:' + index), version: 1, index,
        address: derivePublicAddress(wallet.branches[0]!, index), merchant_id: String(index), assignment_id: String(100 + index),
        status: 'credited', credited: true, review: false, evidence: [{ tx_hash: hash('credit:' + index), position: 'vout:0', units: '50000' }],
    };
}

test('only online administrator mainnet channels carry merchant and assignment identifiers', async t => {
    const channel = binding(0);
    assert.throws(() => verifyBinding(wallet, { ...channel, owner: 'merchant:7' }));
    assert.throws(() => scopeId(wallet, origin, channel, true));
    const testnet = newDraft({ ...setup, environment: 'testnet' }, recovery);
    const branch = testnet.branches[0]!;
    assert.throws(() => verifyBinding(testnet, { ...channel, network: branch.network, environment: 'testnet',
        script: branch.script, source_fingerprint: branch.fingerprint, path: branch.path }));
    const item = channelItem(2);
    const { merchant_id, assignment_id, ...base } = item;
    for (const invalid of [base, { ...base, merchant_id }, { ...base, assignment_id }, { ...item, merchant_id: 1 },
        { ...item, assignment_id: '0' }, { ...item, merchant_id: '02' }, { ...item, assignment_id: '1.1' }]) {
        assert.throws(() => verifyItem(wallet, channel, invalid));
    }
    assert.throws(() => verifyItem(wallet, binding(0, '7', 'merchant:7'), item));
    const { pair, sync } = paired(t);
    const legacy = await pair(binding(0, '7'));
    await assert.rejects(sync.approvalScope(wallet, legacy.id), /按支付渠道/);
});

test('a changed channel roster replaces active receipts while retaining the grant and excluding detached references', async t => {
    const channel = binding(0);
    const first = channelItem(2);
    const second = channelItem(3);
    const pending = channelItem(4);
    const renewed = { ...first, version: 2, ref: hash('new assignment'), assignment_id: '111' };
    const pages = [[first], [second], [second, renewed]];
    let resets = 0;
    const { pair, sync, store } = paired(t, async request => {
        if (request.path.includes('&cursor=')) {
            resets++;
            return { status: 409, json: '' };
        }
        return { status: 200, json: JSON.stringify({ binding: channel, items: pages.shift(), cursor: hash(String(resets)),
            snapshot: true, has_more: false }) };
    });
    const scope = await pair(channel);
    activateMainnet(scope, { ...options, auto: true });
    const refresh = () => sync.forAutomation().execute(wallet, { kind: 'syncPage', id: scope.id, refresh: true, page: 0 });
    const candidates = () => [...store.automaticReceipts(wallet, scope)];
    await refresh();
    assert.deepEqual(candidates(), [first]);
    await refresh();
    assert.deepEqual(candidates(), [second]);
    assert.throws(() => store.selected(wallet, scope, [first.ref]));
    await assert.rejects(sync.execute(wallet, { kind: 'syncItem', id: scope.id, ref: first.ref, page: 0 }));
    const page = { reset: true, cursor: hash('other'), more: false };
    for (const altered of [{ merchant_id: '8' }, { assignment_id: first.assignment_id! }, { request_ref: pending.request_ref },
        { version: 1 }, { ref: first.ref }]) {
        assert.throws(() => store.commit(scope.id, [pending, { ...renewed, ...altered }], page));
        assert.deepEqual(candidates(), [second]);
    }
    await refresh();
    assert.equal(resets, 2);
    assert.deepEqual(candidates(), [renewed, second]);
    assert.throws(() => store.selected(wallet, scope, [first.ref]));
    assertScopeAllowed(scope, 'auto');
});

test('one device key per mainnet custodian across scopes, independent permissions and durable pin after removal', async t => {
    const { pair, keys, store } = paired(t);
    const first = await pair(binding(3));
    const sibling = await pair(binding(3, '8'));
    const tron = await pair(binding(4));
    assert.equal(keys.size, 1);
    assert.throws(() => assertScopeAllowed(first));
    assert.throws(() => activateMainnet(sibling, options), /平台主网钱包/);
    assert.throws(() => activateMainnet({ ...first, binding: binding(3, 'channel', 'merchant:7') }, options));
    assert.throws(() => assertNetworkAllowed(first.binding.network));
    activateMainnet(first, { ...options, fund: true });
    assertScopeAllowed(first, 'fund');
    for (const other of [tron, sibling, { ...first, offline: true }, { ...first, origin: 'https://other.example.test' },
        { ...first, timestamp: '2100-01-01T00:00:00.000Z' }, { ...first, binding: binding(3, '7', 'merchant:7') }]) {
        assert.throws(() => assertScopeAllowed(other));
    }
    assert.throws(() => assertNetworkAllowed(first.binding.network, 'ETH'));
    assert.throws(() => assertScopeAllowed(first, 'auto'));
    activateMainnet(tron, { ...options, delegate: true });
    assertScopeAllowed(tron, 'delegate');
    assert.throws(() => assertScopeAllowed(tron, 'fund'));
    for (const scope of [first, sibling, tron]) store.remove(wallet, scope.id);
    assert.equal(mainnetGrant(first), null);
    await assert.rejects(pair(binding(3, '7', 'merchant:7')), /保管方/);
    await assert.rejects(pair(binding(4, '7', 'user:1')), /保管方/);
    await assert.rejects(pair(binding(3), 'https://elsewhere.example.test'), /保管方/);
    await pair(binding(0));
    assert.equal(keys.size, 1);
});

test('forged renderer fields, cancelled native approval, lock during confirmation and reopening cannot grant mainnet access', async t => {
    const { sync, pair } = paired(t);
    const scope = await pair(binding(3, '7', 'merchant:7'));
    const dir = await mkdtemp(join(tmpdir(), 'sscpay-mainnet-'));
    t.after(() => rm(dir, { recursive: true, force: true }));
    const file = join(dir, 'test.backup');
    await writeBackupFile(file, backup);
    const picker: FilePicker = { open: async () => file, save: async () => undefined, saveConfig: async () => undefined };
    const open = { kind: 'open', password, passphrase: setup.passphrase } as const;
    const approve = { kind: 'mainnetAuthorize', id: scope.id, permissions: options } as const;
    const candidate = new WalletSession(picker, sync);
    assert.equal((await candidate.request(open)).kind, 'opened');
    assert.equal((await candidate.request(approve)).kind, 'error');
    candidate.lock();
    let decision: 'lock' | 'cancel' | 'confirm' = 'cancel';
    let attempts = 0;
    const session = new WalletSession({ ...picker, async approveMainnet(source, permissions, id, payer) {
        attempts++;
        assert.deepEqual(source, scope);
        assert.deepEqual(permissions, options);
        assert.equal(id, wallet.summary.id);
        assert.equal(payer, wallet.mainnetFees!.feeAddress);
        if (decision === 'lock') session.lock();
        return decision !== 'cancel';
    } }, sync);
    assert.equal((await session.request(open)).kind, 'opened');
    const forged = { ...approve, owner: 'user:1', approved: true };
    assert.equal((await session.request(forged)).kind, 'error');
    assert.equal((await session.request({ ...approve, permissions: { ...options, auto: true } })).kind, 'error');
    assert.equal((await session.request({ ...approve, permissions: { ...options, delegate: true } })).kind, 'error');
    assert.equal(attempts, 0);
    assert.equal((await session.request(approve)).kind, 'cancelled');
    assert.equal(mainnetGrant(scope), null);
    decision = 'lock';
    assert.equal((await session.request(approve)).kind, 'locked');
    assert.equal(mainnetGrant(scope), null);
    decision = 'confirm';
    assert.equal((await session.request(open)).kind, 'opened');
    assert.equal((await session.request(approve)).kind, 'mainnetStatus');
    assertScopeAllowed(scope);
    assert.throws(() => assertScopeAllowed(scope, 'auto'));
    await session.request({ kind: 'mainnetDisable', id: scope.id });
    assert.equal(mainnetGrant(scope), null);
    await session.request(approve);
    assert.ok(session.hide());
    assert.equal(mainnetGrant(scope), null);
    assert.equal((await session.request({ kind: 'unlockView', password })).kind, 'opened');
    assert.throws(() => assertScopeAllowed(scope));
    await session.request(approve);
    session.lock();
    assert.equal((await session.request(open)).kind, 'opened');
    assert.equal(mainnetGrant(scope), null);
});
