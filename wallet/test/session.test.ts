import assert from 'node:assert/strict';
import { test } from 'node:test';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { WalletSession, type FilePicker } from '../src/core/session.js';
import { allowsSigningRequest, automaticCollectionEnabled } from '../src/core/collection-mode.js';
import { newDraft, restoreBackup } from '../src/core/wallet.js';
import { decryptBackup, encryptBackup } from '../src/core/backup.js';
import type { Setup } from '../src/contracts.js';

const setup: Setup = { name: '测试钱包', environment: 'testnet', passphrase: 'test only' };
const password = 'example test password';
// BIP39 English all-zero entropy test vector, never use for funds.
const phrase = 'abandon '.repeat(23) + 'art';
const picker: FilePicker = { open: async () => undefined, save: async () => undefined, saveConfig: async () => undefined };

test('the desktop signing boundary blocks collection policies and preserves manual and revoke requests', () => {
    assert.equal(automaticCollectionEnabled, false);
    for (const kind of ['autoGrant', 'autoSign']) assert.equal(allowsSigningRequest({ kind }), false);
    assert.equal(allowsSigningRequest({ kind: 'evm', policy: {} }), false);
    for (const kind of [undefined, 'evm', 'tron', 'tronStakeSign', 'revokeGrant', 'revokeSign']) {
        assert.ok(allowsSigningRequest({ kind }));
    }
});

for (const [allowed, blocked, restriction, message] of [
    ['testnet', 'mainnet', { testnetOnly: true }, '仅支持测试网络'],
    ['mainnet', 'testnet', { mainnetOnly: true }, '仅支持正式网络'],
] as const) {
    test(allowed + ' builds reject ' + blocked + ' creation, word recovery and backups before exposing addresses', async t => {
        const dir = await mkdtemp(join(tmpdir(), 'sscpay-session-'));
        t.after(() => rm(dir, { recursive: true, force: true }));
        const path = join(dir, 'wallet.backup');
        const files = { ...picker, open: async () => path, save: async () => path };
        const other = { ...setup, environment: blocked };
        const recover = { kind: 'recover', setup: other, phrase, expectedId: '' } as const;
        const source = new WalletSession(files);
        assert.equal((await source.request(recover)).kind, 'draft');
        assert.equal((await source.request({ kind: 'save', password })).kind, 'opened');
        source.lock();

        const session = new WalletSession({ ...files, ...restriction });
        for (const action of [{ kind: 'create', setup: other }, recover,
            { kind: 'open', password, passphrase: other.passphrase }] as const) {
            const result = await session.request(action);
            assert.ok(result.kind === 'error' && result.message.includes(message));
            assert.equal(session.unlocked, false);
        }
        assert.equal((await session.request({ ...recover, setup: { ...setup, environment: allowed } })).kind, 'draft');
    });
}

test('create, verify, save, lock and restore in a fresh session with high-index checks', async t => {
    const dir = await mkdtemp(join(tmpdir(), 'sscpay-session-'));
    t.after(() => rm(dir, { recursive: true, force: true }));
    const path = join(dir, 'wallet.backup');
    const files = { ...picker, open: async () => path, save: async () => path };
    const session = new WalletSession(files);
    assert.ok(session.canPrepareUpdate);
    const draft = await session.request({ kind: 'create', setup });
    assert.ok(draft.kind === 'draft');
    assert.equal(session.canPrepareUpdate, false);
    assert.equal(draft.summary.branches.length, 5);
    assert.equal(new Set(draft.positions).size, 4);
    assert.ok(!/"(?:phrase|passphrase|seedType|xpub|privateKey)"|test only/.test(JSON.stringify(draft)));
    assert.equal((await session.request({ kind: 'save', password })).kind, 'error');
    const words = await session.request({ kind: 'reveal' });
    assert.ok(words.kind === 'words' && words.words.length === 24);
    assert.equal((await session.request({ kind: 'verify', answers: [] })).kind, 'error');
    const answers = draft.positions.map(position => words.words[position]!);
    assert.equal((await session.request({ kind: 'verify', answers })).kind, 'verified');
    assert.equal((await session.request({ kind: 'reveal' })).kind, 'error');
    assert.equal((await session.request({ kind: 'save', password: 'short' })).kind, 'error');
    const saved = await session.request({ kind: 'save', password });
    assert.ok(session.canPrepareUpdate);
    assert.ok(saved.kind === 'opened');
    const file = await readFile(path);
    assert.ok(!file.includes(words.words.join(' ')) && !file.includes(password));
    assert.ok(!JSON.stringify(await decryptBackup(file, password)).includes(setup.passphrase));
    const lookup = { kind: 'address', branch: 3, index: 1_000_001 } as const;
    const high = await session.request(lookup);
    assert.equal(high.kind, 'address');
    assert.equal((await session.request({ ...lookup, index: 2 ** 31 })).kind, 'error');
    assert.equal((await session.request({ ...lookup, branch: 5 })).kind, 'error');
    assert.equal((await session.request({ kind: 'copyBackup' })).kind, 'error');
    await session.request({ kind: 'lock' });
    assert.equal((await session.request(lookup)).kind, 'error');
    const next = new WalletSession(files);
    const open = { kind: 'open', password, passphrase: setup.passphrase } as const;
    assert.equal((await next.request({ ...open, passphrase: 'no' })).kind, 'error');
    assert.equal((await next.request({ ...open, password: password + 'x' })).kind, 'error');
    assert.deepEqual(await next.request(open), saved);
    assert.deepEqual(await next.request(lookup), high);
    assert.equal((await next.request({ kind: 'reveal' })).kind, 'error');
});

test('mnemonic recovery detects wrong environment or passphrase with a known wallet ID', async () => {
    const recovered = newDraft(setup, { phrase, expectedId: '' });
    const id = recovered.summary.id;
    const session = new WalletSession(picker);
    const action = { kind: 'recover', setup, phrase, expectedId: id } as const;
    for (const other of [{ ...setup, passphrase: 'wrong' }, { ...setup, environment: 'mainnet' } as const]) {
        assert.equal((await session.request({ ...action, setup: other })).kind, 'error');
    }
    assert.equal((await session.request({ ...action, phrase: phrase.slice(0, -3) + 'abandon' })).kind, 'error');
    const result = await session.request({ ...action, setup: { ...setup, name: '重命名' } });
    assert.ok(result.kind === 'draft' && result.summary.id === id);
    assert.equal((await session.request({ kind: 'save', password })).kind, 'cancelled');
    assert.equal((await session.request({ kind: 'reveal' })).kind, 'error');
});

test('authenticated but inconsistent metadata, extra secrets or unknown schema cannot be restored', async () => {
    const { payload } = newDraft(setup, { phrase, expectedId: '' });
    const bad = structuredClone(payload);
    bad.branches[0]!.addresses[2] = 'wrong';
    for (const item of [bad, { ...payload, format: 'future' }, { ...payload, passphrase: 'unexpected' }]) {
        const backup = await encryptBackup(item, password);
        await assert.rejects(restoreBackup(backup, password, setup.passphrase), /恢复失败/);
    }
});

test('cancelled file selection, locked dialog and invalid commands never restore cleared state', async () => {
    const choice = Promise.withResolvers<string | undefined>();
    const session = new WalletSession({ ...picker, open: () => choice.promise });
    const pending = session.request({ kind: 'open', password, passphrase: '' });
    assert.equal((await session.request({ kind: 'create', setup })).kind, 'error');
    await session.request({ kind: 'lock' });
    choice.resolve('unused');
    assert.equal((await pending).kind, 'locked');
    assert.equal((await session.request({ kind: 'copyBackup' })).kind, 'error');
    assert.equal((await session.request({ kind: 'unsupported' } as never)).kind, 'error');
    await session.request({ kind: 'create', setup });
    await session.request({ kind: 'reveal' });
    for (let i = 0; i < 5; i++) await session.request({ kind: 'verify', answers: [] });
    assert.equal((await session.request({ kind: 'reveal' })).kind, 'error');
});

test('interface lock keeps only the current encrypted backup and accepts its password without a file or passphrase', async t => {
    const dir = await mkdtemp(join(tmpdir(), 'sscpay-view-'));
    t.after(() => rm(dir, { recursive: true, force: true }));
    const session = new WalletSession({ ...picker, save: async () => join(dir, 'wallet.backup') });
    await session.request({ kind: 'recover', setup, phrase, expectedId: '' });
    const saved = await session.request({ kind: 'save', password });
    assert.equal(saved.kind, 'opened');
    const address = { kind: 'address', branch: 0, index: 2 } as const;
    const expected = await session.request(address);
    const lock = await session.request({ kind: 'lockView' });
    assert.ok(lock.kind === 'guarded' && !lock.running && !lock.needsBackup);
    assert.equal(session.canPrepareUpdate, false);
    for (const action of [address, { kind: 'copyBackup' }, { kind: 'walletProfile' }, { kind: 'mainnetStatus' },
        { kind: 'dashboard', fingerprint: '', refresh: true }, { kind: 'open', password, passphrase: setup.passphrase }] as const) {
        assert.equal((await session.request(action)).kind, 'guarded');
    }
    assert.equal((await session.request({ kind: 'unlockView', password: password + '!' })).kind, 'error');
    assert.ok(session.viewLocked);
    assert.deepEqual(await session.request({ kind: 'unlockView', password }), saved);
    assert.deepEqual(await session.request(address), expected);

    assert.ok(session.hide());
    const pending = session.request({ kind: 'unlockView', password });
    assert.equal((await session.request({ kind: 'unlockView', password })).kind, 'error');
    session.lock();
    assert.equal((await pending).kind, 'cancelled');
    assert.equal((await session.request({ kind: 'unlockView', password })).kind, 'error');
    assert.equal((await session.request(address)).kind, 'error');
});

test('password throttling survives a repeated view lock and a system lock ends the session', async t => {
    let now = 0;
    t.mock.method(performance, 'now', () => now);
    const dir = await mkdtemp(join(tmpdir(), 'sscpay-view-'));
    t.after(() => rm(dir, { recursive: true, force: true }));
    const session = new WalletSession({ ...picker, save: async () => join(dir, 'wallet.backup') });
    await session.request({ kind: 'recover', setup, phrase, expectedId: '' });
    const saved = await session.request({ kind: 'save', password });
    assert.ok(session.hide());
    for (let i = 0; i < 5; i++) assert.equal((await session.request({ kind: 'unlockView', password: '' })).kind, 'error');
    assert.ok(session.hide());
    const blocked = await session.request({ kind: 'unlockView', password });
    assert.ok(blocked.kind === 'error' && blocked.message.includes('30 秒'));
    now += 30_000;
    assert.deepEqual(await session.request({ kind: 'unlockView', password }), saved);
    assert.ok(session.hide());
    assert.equal(session.screenLock(), false);
    assert.equal((await session.request({ kind: 'unlockView', password })).kind, 'error');
});
