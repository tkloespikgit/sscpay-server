import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { mkdtemp, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test, type TestContext } from 'node:test';
import { decryptBackup, decryptMigration, encryptBackup, writeBackupFile } from '../src/core/backup.js';
import { WalletMigration } from '../src/core/migration.js';
import { WalletSession, type FilePicker } from '../src/core/session.js';
import { WalletSync, type SecretStorage } from '../src/core/sync.js';
import { hash, type Binding } from '../src/core/sync-protocol.js';
import { SyncStore } from '../src/core/sync-store.js';
import { newDraft } from '../src/core/wallet.js';

const origin = 'https://pay.example.test';
const credentials = { password: 'original wallet test', passphrase: 'extra fixture phrase', migrationPassword: 'migration fixture password' };
const wallet = newDraft({ name: 'Migration', environment: 'mainnet', passphrase: credentials.passphrase });
const encrypted = await encryptBackup(wallet.payload, credentials.password);
const { network, asset, fingerprint, script, path } = wallet.branches[0]!;
const binding: Binding = { ref: hash('channel'), version: 1, owner: 'user:31', merchant_id: 'channel', method_id: '42',
    environment: 'mainnet', network, asset, source_fingerprint: fingerprint, script, path, contract_address: null };
const preview = { kind: 'migrationPreview', ...credentials } as const;
const save = { kind: 'migrationExport', ...credentials } as const;

async function fixture(t: TestContext, originalBackup = encrypted) {
    const dir = await mkdtemp(join(tmpdir(), 'sscpay-transfer-'));
    t.after(() => rm(dir, { recursive: true, force: true }));
    const original = join(dir, 'old.backup');
    const move = join(dir, 'wallet.sscmove');
    const copy = join(dir, 'new.backup');
    await writeBackupFile(original, originalBackup);
    function computer(options: Partial<FilePicker> = {}) {
        const store = new SyncStore(':memory:');
        const vault: string[] = [];
        const secrets: SecretStorage = {
            async available() { return true; },
            async seal(value) { return Buffer.from(String(vault.push(value) - 1)); },
            async unseal(bytes) { return vault[Number(bytes.toString())]!; },
        };
        let fingerprint = '';
        const sync = new WalletSync(store, secrets, async () => undefined, async request => {
            assert.equal(request.method, 'POST');
            const { public_key } = JSON.parse(request.body);
            fingerprint = createHash('sha256').update(Buffer.from(public_key, 'base64')).digest('hex');
            return { status: 200, json: JSON.stringify({ binding, token: hash('device token'), expires_at: null }) };
        });
        const picker: FilePicker = { async open() { return original; }, async save() { return copy; },
            async openMigration() { return move; }, async saveMigration() { return move; },
            async confirmMigration() { return true; }, async saveConfig() { return undefined; }, ...options };
        const migration = new WalletMigration(store, secrets);
        const session = new WalletSession(picker, sync, undefined, undefined, undefined, undefined, migration);
        t.after(() => { session.lock(); store.close(); });
        const open = async () => {
            const { password, passphrase } = credentials;
            const opened = await session.request({ kind: 'open', password, passphrase });
            assert.ok(opened.kind === 'opened');
        };
        async function pair() {
            const pkg = JSON.stringify({ binding, origin, code: hash('pair') });
            const result = await session.request({ kind: 'pairPreview', origin, package: pkg });
            assert.ok(result.kind === 'scopePreview');
            const id = result.scope.id;
            assert.equal((await session.request({ kind: 'confirmScope', id })).kind, 'sources');
            assert.deepEqual(await session.request({ kind: 'deviceFingerprint', id }), { kind: 'deviceFingerprint', fingerprint });
            return { id, fingerprint };
        }
        return { store, session, open, pair, vault, migration, picker };
    }
    const old = computer();
    await old.open();
    return { old, original, move, copy, computer };
}

test('offline move authenticates both layers, preserves the original wallet and requires a fresh device key', async t => {
    const { old, move, copy, computer } = await fixture(t);
    const device = await old.pair();
    const saved = await old.session.request(save);
    assert.ok(saved.kind === 'migrationSaved', JSON.stringify(saved));
    assert.equal(saved.info.sources, 1);
    assert.deepEqual(saved.info.pairedMethods, ['42']);
    assert.equal(old.session.unlocked, false);
    const file = await readFile(move);
    assert.equal(saved.info.digest, createHash('sha256').update(file).digest('hex'));
    assert.ok(!file.includes(wallet.summary.id) && !file.includes(encrypted));
    await assert.rejects(decryptBackup(file, credentials.migrationPassword));
    await assert.rejects(decryptMigration(encrypted, credentials.password));
    const payload = JSON.stringify(await decryptMigration(file, credentials.migrationPassword));
    for (const secret of [hash('device token'), ...old.vault, ...Object.values(credentials)]) assert.ok(!payload.includes(secret));

    const fresh = computer({ async open() { return copy; } });
    const review = await fresh.session.request(preview);
    assert.ok(review.kind === 'migrationPreview', JSON.stringify(review));
    assert.deepEqual(review.info, saved.info);
    assert.deepEqual(fresh.store.sources(wallet), []);
    const action = { kind: 'migrationRestore', id: review.id, confirmed: true } as const;
    assert.equal((await fresh.session.request({ ...action, confirmed: false })).kind, 'error');
    assert.equal((await fresh.session.request({ ...action, id: hash('other') })).kind, 'error');
    assert.deepEqual(await fresh.session.request(action), { kind: 'migrationRestored', info: saved.info });
    assert.equal(fresh.session.unlocked, false);
    assert.deepEqual(await readFile(copy), encrypted);
    assert.throws(() => fresh.store.load(wallet, device.id), /重新授权/);
    assert.equal((await fresh.session.request(preview)).kind, 'error');
    await fresh.open();
    assert.equal((await fresh.session.request({ kind: 'deviceFingerprint', id: device.id })).kind, 'error');
    const newDevice = await fresh.pair();
    assert.equal(newDevice.id, device.id);
    assert.notEqual(newDevice.fingerprint, device.fingerprint);
});

test('mainnet builds reject testnet migrations at preview and before publishing an already reviewed backup', async t => {
    const testnet = newDraft({ name: 'Testnet', environment: 'testnet', passphrase: credentials.passphrase });
    const backup = await encryptBackup(testnet.payload, credentials.password);
    const { old, copy, computer } = await fixture(t, backup);
    assert.equal((await old.session.request(save)).kind, 'migrationSaved');
    const mainnet = computer({ mainnetOnly: true });
    const denied = await mainnet.session.request(preview);
    assert.ok(denied.kind === 'error' && denied.message.includes('仅支持正式网络'));
    assert.equal(mainnet.migration.reviewing, false);
    const fresh = computer({ testnetOnly: true });
    const review = await fresh.session.request(preview);
    assert.ok(review.kind === 'migrationPreview' && review.info.environment === 'testnet');
    await assert.rejects(fresh.migration.restore(review.id, true, mainnet.picker, () => true), /仅支持正式网络/);
    await assert.rejects(readFile(copy), { code: 'ENOENT' });
    const result = await fresh.session.request({ kind: 'migrationRestore', id: review.id, confirmed: true });
    assert.equal(result.kind, 'migrationRestored');
    assert.deepEqual(await readFile(copy), backup);
});

test('invalid credentials, altered files, test-only builds and cancelled or locked reviews cannot publish a migration', async t => {
    const { old, move, copy, computer } = await fixture(t);
    for (const migrationPassword of [credentials.password, credentials.passphrase, 'short']) {
        assert.equal((await old.session.request({ ...save, migrationPassword })).kind, 'error');
    }
    assert.equal((await old.session.request({ ...save, password: 'wrong original' })).kind, 'error');
    await assert.rejects(readFile(move));
    assert.equal((await old.session.request(save)).kind, 'migrationSaved');
    const file = await readFile(move);
    await old.open();
    assert.equal((await old.session.request(save)).kind, 'error');
    assert.deepEqual(await readFile(move), file);
    const { session } = computer({ async confirmMigration() { return false; } });
    for (const change of [{ migrationPassword: 'other migration password' }, { passphrase: '' }, { password: 'not the password' }]) {
        assert.equal((await session.request({ ...preview, ...change })).kind, 'error');
    }
    assert.equal((await computer({ testnetOnly: true }).session.request(preview)).kind, 'error');
    const damaged = Buffer.from(file);
    damaged[damaged.length - 1] = damaged.at(-1)! ^ 1;
    await writeFile(move, damaged);
    assert.equal((await session.request(preview)).kind, 'error');
    await writeFile(move, file);
    const review = await session.request(preview);
    assert.ok(review.kind === 'migrationPreview');
    const action = { kind: 'migrationRestore', id: review.id, confirmed: true } as const;
    assert.equal((await session.request(action)).kind, 'cancelled');
    session.lock();
    assert.equal((await session.request(action)).kind, 'error');
    await assert.rejects(readFile(copy));
    const fresh = computer();
    const again = await fresh.session.request(preview);
    assert.ok(again.kind === 'migrationPreview');
    await writeFile(copy, 'existing backup');
    assert.equal((await fresh.session.request({ ...action, id: again.id })).kind, 'error');
    assert.equal(await readFile(copy, 'utf8'), 'existing backup');
    assert.deepEqual(fresh.store.sources(wallet), []);
});

test('a migration review expiring while the native confirmation is open cannot create a backup or authorize the new computer', async t => {
    const { old, copy, computer } = await fixture(t);
    await old.pair();
    assert.equal((await old.session.request(save)).kind, 'migrationSaved');
    let now = Date.now();
    t.mock.method(Date, 'now', () => now);
    const { session, store } = computer({ async confirmMigration() { now += 300001; return true; } });
    const review = await session.request(preview);
    assert.ok(review.kind === 'migrationPreview');
    const action = { kind: 'migrationRestore', id: review.id, confirmed: true } as const;
    assert.equal((await session.request(action)).kind, 'locked');
    assert.equal(session.unlocked, false);
    assert.equal((await session.request(action)).kind, 'error');
    await assert.rejects(readFile(copy));
    assert.deepEqual(store.sources(wallet), []);
});
