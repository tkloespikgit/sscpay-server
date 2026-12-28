// Run by CryptoWalletSyncTest. No socket, physical keychain or user wallet is involved.
import assert from 'node:assert/strict';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { createInterface } from 'node:readline';
import { entropyToMnemonic } from '@scure/bip39';
import { wordlist } from '@scure/bip39/wordlists/english.js';
import { WalletSync } from '../dist/src/core/sync.js';
import { activateMainnet, clearMainnet } from '../dist/src/core/mainnet.js';
import { SyncStore } from '../dist/src/core/sync-store.js';
import { UpdateDownload } from '../dist/src/core/update-download.js';
import { signedRequest, hash } from '../dist/src/core/sync-protocol.js';
import { newDraft } from '../dist/src/core/wallet.js';
import { syncPaired } from '../dist/src/pairing.js';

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

const secrets = {
    async available() { return true; },
    async seal(value) { return Buffer.from(String(vault.push(value) - 1)); },
    async unseal(pointer) { return vault[Number(pointer.toString())]; },
};
const sync = new WalletSync(store, secrets, async () => undefined, transport);

// PHP provides the public pin separately at startup, as a real build would. Both
// signed requests use the paired device and cross the same Laravel middleware.
async function verifyUpdate(publicKey) {
    const directory = await mkdtemp(join(tmpdir(), 'sscpay-interop-'));
    try {
        const signal = new AbortController().signal;
        const { value: device } = await store.updateDevices(secrets, signal).next();
        const feed = new UpdateDownload({ directory, platform: 'linux-x64', version: '1.0.1', publicKey },
            transport, async request => {
                const reply = await transport(request);
                return {
                    statusCode: reply.status, headers: reply.headers, complete: true, destroy() {},
                    async *[Symbol.asyncIterator]() { yield Buffer.from(reply.bytes, 'base64'); },
                };
            });
        const release = await feed.check(device, signal);
        assert.equal(release.version, '1.0.2');
        await feed.verify(await feed.download(device, release, signal), signal);
    } finally {
        await rm(directory, { recursive: true, force: true });
    }
}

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
    assert.equal(scope.timestamp === null, binding.environment === 'mainnet');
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
    const reportSweep = report => signedRequest(transport, new AbortController().signal, origin, key,
        '/wallet/v1/sweeps', { token, report });
    const target = treasury.branches.find(b => b.network === binding.network && b.asset === binding.asset).addresses[0];
    async function check(automatic, receipt = item) {
        const client = automatic ? sync.forAutomation() : sync;
        const signal = new AbortController().signal;
        if (binding.network.startsWith('tron-')) {
            return client.checkTron(wallet, scope, receipt, target, signal);
        }
        if (binding.network.startsWith('ethereum-')) {
            return client.checkEvm(wallet, scope, receipt, target, signal);
        }
        return client.checkSpend(wallet, scope, [receipt], target, signal);
    }
    return { id, item, check, direct, reportSweep, scope };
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

async function verifyMainnet(primary, channel) {
    const { id, item, scope } = primary;
    if (channel) assert.equal(scope.binding.merchant_id, 'channel');
    else {
        assert.equal(scope.binding.owner, 'merchant:' + scope.binding.merchant_id);
        assert.ok(!('merchant_id' in item) && !('assignment_id' in item));
    }
    const automatic = () => sync.forAutomation().automaticStatus(wallet, scope, new AbortController().signal);
    assert.equal(await automatic(), 'ready');
    const refresh = async () => {
        const page = await sync.forAutomation().execute(wallet, { kind: 'syncPage', id, refresh: true, page: 0 });
        assert.deepEqual(page.data.scope, scope);
        return page.data.rows.map(row => row.item);
    };
    await exchange({ op: 'pauseChannel' });
    assert.equal(await automatic(), 'paused');
    await expectDenied(primary, true, 422);
    assert.deepEqual(await refresh(), [item]);
    await exchange({ op: 'resumeChannel' });
    assert.equal(await automatic(), 'ready');
    await verifyActive(primary);
    if (!channel) {
        await exchange({ op: 'emergency' });
        await expectDenied(primary, true, 401);
        assert.equal(store.sources(wallet).length, 0);
        return;
    }
    await exchange({ op: 'attach' });
    const pair = await refresh();
    assert.equal(pair.length, 2);
    assert.deepEqual(pair[0], item);
    const second = pair[1];
    assert.equal(second.index, 3);
    assert.notEqual(second.merchant_id, item.merchant_id);
    assert.notEqual(second.assignment_id, item.assignment_id);
    const sibling = { check: automatic => primary.check(automatic, second) };
    await verifyActive(sibling);
    await exchange({ op: 'detach' });
    await expectDenied(primary, true, 422);
    assert.deepEqual(await refresh(), [second]);
    assert.deepEqual([...store.automaticReceipts(wallet, scope)], [second]);
    await sibling.check(true);
    await exchange({ op: 'revoke' });
    await expectDenied(sibling, true, 401);
    assert.equal(store.sources(wallet).length, 0);
}

async function verifyBatch(payload) {
    const { origin, mode, pairings } = JSON.parse(payload);
    const preview = await sync.execute(wallet, { kind: 'pairPreview', origin, package: payload });
    assert.equal(preview.kind, 'batchPreview');
    assert.equal(preview.mode, mode);
    assert.equal(preview.scopes.length, 5);
    assert.deepEqual(preview.scopes.map(scope => scope.binding), pairings.map(entry => entry.binding));
    assert.equal(total, 0);
    const result = await sync.execute(wallet, { kind: 'confirmScope', id: preview.id });
    assert.equal(result.kind, 'batchPaired');
    assert.deepEqual(result.failures, []);
    assert.deepEqual(result.pairedIds, preview.scopes.map(scope => scope.id));
    const report = await syncPaired(preview.scopes, result, { isConnected: true, textContent: '' },
        action => sync.execute(wallet, action));
    assert.deepEqual(report.map(r => r.id), result.pairedIds);
    assert.ok(report.every(r => !r.warning));
    for (const { id, binding } of preview.scopes) {
        const scope = result.sources.find(s => s.id === id);
        assert.deepEqual(scope.binding, binding);
        assert.equal(scope.timestamp === null, mode === 'manual');
        const page = store.page(wallet, scope, 0);
        const branch = wallet.branches.find(b => b.fingerprint === binding.source_fingerprint);
        assert.equal(page.total, 1);
        assert.ok(page.rows[0].item.credited);
        assert.equal(page.rows[0].item.address, branch.addresses[2]);
    }
}

async function verifySingle(start) {
    const primary = await pair(start.primary, start.owner, 2);
    if (setup.environment === 'testnet') await verifyUpdate(process.argv[3]);
    await verifyActive(primary);
    const { index, address, evidence } = primary.item;
    const report = { index, address, tx_hash: hash('interop-sweep'),
        amount_units: String(BigInt(evidence[0].units) - 1n), confirmed_at: new Date(Date.now() - 13).toISOString() };
    // Retry the same confirmed transfer with a fresh nonce after a simulated lost acknowledgement.
    for (let attempt = 0; attempt < 2; attempt++) {
        const reply = await primary.reportSweep(report);
        assert.equal(reply.status, 200);
        assert.deepEqual(JSON.parse(reply.json), { recorded: true });
    }
    if (setup.environment === 'mainnet') {
        await verifyMainnet(primary, start.channel);
    } else if (start.sibling) {
        await verifySharedChannel(primary, await pair(start.sibling, start.owner, 3), start.owner);
    } else {
        await verifyMerchant(primary);
    }
    assert.equal((await primary.direct('/wallet/v1/updates/linux-x64')).status, 401);
    assert.equal((await primary.reportSweep(report)).status, 401);
}

try {
    const start = await exchange({ op: 'issue' });
    if (start.batch) await verifyBatch(start.batch);
    else await verifySingle(start);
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
