// Run by CryptoWalletSyncTest. No socket, physical keychain or user wallet is involved.
import assert from 'node:assert/strict';
import { createInterface } from 'node:readline';
import { entropyToMnemonic } from '@scure/bip39';
import { wordlist } from '@scure/bip39/wordlists/english.js';
import { WalletSync } from '../dist/src/core/sync.js';
import { activateMainnet, clearMainnet } from '../dist/src/core/mainnet.js';
import { SyncStore } from '../dist/src/core/sync-store.js';
import { signedRequest, hash } from '../dist/src/core/sync-protocol.js';
import { newDraft } from '../dist/src/core/wallet.js';

const lines = createInterface({ input: process.stdin })[Symbol.asyncIterator]();
const timeout = setTimeout(() => process.exit(1), 30_000);
const store = new SyncStore(':memory:');
const vault = [];
let total = 0;
let status = 0;

async function exchange(message) {
    process.stdout.write(JSON.stringify(message) + '\n');
    const reply = JSON.parse((await lines.next()).value);
    // The PHP fixture advances its clock for every fresh TOTP.
    Date.now = () => reply.time * 1000;
    return reply;
}

async function transport({ method, origin, path, headers, body }) {
    total++;
    const response = await exchange({ op: 'http', method, origin, path, headers, body });
    status = response.status;
    if (status !== 200) assert.deepEqual(JSON.parse(response.json), { error: 'wallet_request_denied' });
    return response;
}

const sync = new WalletSync(store, {
    async available() { return true; },
    async seal(value) { return Buffer.from(String(vault.push(value) - 1)); },
    async unseal(pointer) { return vault[Number(pointer.toString())]; },
}, async () => undefined, transport);

// The public BIP39 test vector used to generate both fixtures.
const setup = { name: 'Laravel test', environment: process.argv[2] ?? 'testnet', passphrase: 'TREZOR' };
const wallet = newDraft(setup, { phrase: entropyToMnemonic(new Uint8Array(32), wordlist), expectedId: '' });
const treasury = newDraft({ ...setup, passphrase: '' });

async function pair(payload, expectedOwner, expectedIndex) {
    const { origin, binding } = JSON.parse(payload);
    const preview = await sync.execute(wallet, { kind: 'pairPreview', origin, package: payload });
    const id = preview.scope.id;
    await sync.execute(wallet, { kind: 'confirmScope', id });
    const { scope, sealed } = store.load(wallet, id);
    assert.deepEqual(scope.binding, binding);
    assert.equal(binding.owner, expectedOwner);
    if (binding.environment === 'mainnet') activateMainnet(scope, { auto: true, fund: true, delegate: true });
    const page = await sync.execute(wallet, { kind: 'syncPage', id, refresh: true, page: 0 });
    assert.equal(page.data.total, 1);
    assert.equal(page.data.rows.length, 1);
    const { item } = page.data.rows[0];
    assert.ok(item.credited);
    assert.equal(item.index, expectedIndex);

    const { key, token } = JSON.parse(vault[Number(sealed.toString())]);
    const direct = path => signedRequest(transport, new AbortController().signal, origin, key, path, { token });
    const target = treasury.branches.find(b => b.network === binding.network && b.asset === binding.asset).addresses[0];
    async function check(automatic) {
        const client = automatic ? sync.forAutomation() : sync;
        const signal = new AbortController().signal;
        if (binding.network.startsWith('tron-')) {
            return client.checkTron(wallet, scope, item, target, signal);
        }
        if (binding.network.startsWith('ethereum-')) {
            return client.checkEvm(wallet, scope, item, target, signal);
        }
        return client.checkSpend(wallet, scope, [item], target, signal);
    }
    return { id, item, check, direct };
}

async function verifyActive(source) {
    const manual = await source.check(false);
    assert.equal((manual.proofs ?? manual).length, 1);
    assert.deepEqual(await source.check(true), manual);
}

async function expectDenied(source, automatic, expected) {
    const previous = total;
    await assert.rejects(source.check(automatic));
    assert.ok(total > previous);
    assert.equal(status, expected);
}

async function verifyMerchant(primary) {
    await exchange({ op: 'disable' });
    await expectDenied(primary, false, 422);
    await expectDenied(primary, true, 422);
    assert.equal((await primary.direct('/wallet/v1/addresses/' + primary.item.ref)).status, 200);
    await exchange({ op: 'restore' });
    await primary.check(true);
    await exchange({ op: 'emergency' });
    await expectDenied(primary, true, 401);
    assert.equal(store.sources(wallet).length, 0);
}

async function verifySharedChannel(primary, sibling, owner) {
    assert.notEqual(primary.id, sibling.id);
    assert.notEqual(primary.item.address, sibling.item.address);
    await verifyActive(sibling);
    for (const [caller, foreign] of [[primary, sibling], [sibling, primary]]) {
        const ref = foreign.item.ref;
        assert.equal((await caller.direct('/wallet/v1/addresses/' + ref)).status, 404);
        const path = '/wallet/v1/sweep-check/' + ref + '?automatic=1&destination_key=' + hash('target');
        assert.equal((await caller.direct(path)).status, 404);
    }
    const history = await exchange({ op: 'detach' });
    await expectDenied(primary, true, 403);
    assert.equal((await primary.direct('/wallet/v1/bindings')).status, 401);
    assert.ok(store.sources(wallet).every(s => s.id !== primary.id));
    const old = await pair(history.primary, owner, 2);
    assert.equal(old.item.address, primary.item.address);
    await expectDenied(old, false, 422);
    await expectDenied(old, true, 422);
    await sibling.check(true);
    await exchange({ op: 'revoke' });
    await expectDenied(sibling, false, 401);
    assert.ok(store.sources(wallet).every(s => s.id !== sibling.id));
}

try {
    const start = await exchange({ op: 'issue' });
    const primary = await pair(start.primary, start.owner, 2);
    await verifyActive(primary);
    if (start.sibling) {
        await verifySharedChannel(primary, await pair(start.sibling, start.owner, 3), start.owner);
    } else {
        await verifyMerchant(primary);
    }
    process.stdout.write(JSON.stringify({ op: 'finished', total }) + '\n');
} catch {
    // Never print the request, credentials, response or an assertion's raw input.
    process.stdout.write(JSON.stringify({ op: 'failed', status }) + '\n');
    process.exitCode = 1;
} finally {
    clearMainnet();
    clearTimeout(timeout);
    store.close();
    process.stdin.destroy();
}
