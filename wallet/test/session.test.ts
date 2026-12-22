import assert from 'node:assert/strict';
import { test } from 'node:test';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { WalletSession, type FilePicker } from '../src/core/session.js';
import { newDraft, restoreBackup } from '../src/core/wallet.js';
import { decryptBackup, encryptBackup } from '../src/core/backup.js';
import type { Setup } from '../src/contracts.js';

const setup: Setup = { name: '测试钱包', environment: 'testnet', passphrase: 'test only' };
const password = 'example test password';
// BIP39 English all-zero entropy test vector, never use for funds.
const phrase = 'abandon '.repeat(23) + 'art';
const picker: FilePicker = { open: async () => undefined, save: async () => undefined, saveConfig: async () => undefined };

test('dev sessions reject mainnet creation, recovery and backup access before exposing any addresses', async t => {
    const dir = await mkdtemp(join(tmpdir(), 'sscpay-dev-session-'));
    t.after(() => rm(dir, { recursive: true, force: true }));
    const path = join(dir, 'wallet.backup');
    const files = { ...picker, open: async () => path, save: async () => path };
    const mainnet = { ...setup, environment: 'mainnet' } as const;
    const recover = { kind: 'recover', setup: mainnet, phrase, expectedId: '' } as const;
    const source = new WalletSession(files);
    assert.equal((await source.request(recover)).kind, 'draft');
    assert.equal((await source.request({ kind: 'save', password })).kind, 'opened');
    source.lock();

    const dev = new WalletSession({ ...files, testnetOnly: true });
    for (const action of [{ kind: 'create', setup: mainnet }, recover,
        { kind: 'open', password, passphrase: mainnet.passphrase }] as const) {
        const result = await dev.request(action);
        assert.ok(result.kind === 'error' && result.message.includes('仅支持测试网络'));
        assert.equal(dev.unlocked, false);
    }
    assert.equal((await dev.request({ ...recover, setup })).kind, 'draft');
});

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
