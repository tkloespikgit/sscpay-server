import { test, type TestContext } from 'node:test';
import assert from 'node:assert/strict';
import { mkdtemp, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { DatabaseSync } from 'node:sqlite';
import type { Scope } from '../src/contracts.js';
import type { AutoEngine } from '../src/core/auto-engine.js';
import { autoGrant, autoSign } from '../src/core/auto-grant.js';
import { JournalError } from '../src/core/auto-journal.js';
import { checkAmount, makePolicy, settingsOf } from '../src/core/auto-policy.js';
import { AutoRunner } from '../src/core/auto-runner.js';
import type { AutoAction, AutoSettings, AutoTrial } from '../src/core/auto-types.js';
import { networkPreset } from '../src/core/network-presets.js';
import { WalletSession } from '../src/core/session.js';
import { deviceKey, hash, type Transport } from '../src/core/sync-protocol.js';
import { scopeId, SyncStore } from '../src/core/sync-store.js';
import { WalletSync, type SecretStorage } from '../src/core/sync.js';
import { InputError, restoreBackup } from '../src/core/wallet.js';
import { fixture } from './auto-grant-fixture.js';

async function setup(t: TestContext) {
    const now = Date.UTC(2026, 11, 19, 12);
    t.mock.timers.enable({ apis: ['Date'], now });
    t.mock.method(performance, 'now', () => Date.now() - now);
    const data = fixture(2);
    const { backup, password, passphrase, policy } = data.grant;
    const { target, scope } = policy;
    const settings = settingsOf(policy);
    const { item } = data.ethereum().intent;
    const wallet = await restoreBackup(Buffer.from(backup), password, passphrase);
    const dir = await mkdtemp(join(tmpdir(), 'sscpay-auto-'));
    const dbFile = join(dir, 'book.sqlite');
    const exportFile = join(dir, 'warnings.json');
    const path = join(dir, 'local.backup');
    await writeFile(path, backup, { mode: 0o600 });
    const store = new SyncStore(dbFile);
    t.after(async () => { store.close(); await rm(dir, { force: true, recursive: true }); });
    const vault = new Map<string, string>();
    const secrets: SecretStorage = {
        async available() { return true; },
        async seal(value) { const id = hash(String(vault.size)); vault.set(id, value); return Buffer.from(id); },
        async unseal(sealed) { return vault.get(sealed.toString())!; },
    };
    const credentials = new Map<string, Scope>();
    const pair = async (source: Scope) => {
        const token = hash(source.id);
        const secret = { token, expires: source.timestamp, id: source.id, key: deviceKey() };
        store.register(wallet, source, await secrets.seal(JSON.stringify(secret)), []);
        store.commit(source.id, [item], { reset: true, more: false, cursor: hash('page') });
        credentials.set('Bearer ' + token, source);
    };
    await pair(scope);
    const state = { manual: true, approve: true, signed: 0, sent: 0, probes: 0, offline: false,
        revoke: false, fail: false, approvals: 0, duringSign: () => {}, alerts: [] as string[] };
    const transport: Transport = async req => {
        if (state.offline) throw new Error('sensitive node response');
        if (state.revoke) return { status: 403, json: '' };
        const binding = credentials.get(req.headers.Authorization!)!.binding;
        const result = req.path.endsWith('bindings') ? { bindings: [binding] } :
            { binding, items: [], cursor: hash('page'), has_more: false, snapshot: false };
        return { status: 200, json: JSON.stringify(result) };
    };
    const sync = new WalletSync(store, secrets, async () => undefined, transport);
    const saved = new Set<string>();
    let index = 0;
    const engine: Pick<AutoEngine, 'verifyManual'|'prepare'|'observe'|'has'|'resolveManual'> = {
        async resolveManual() { return null; },
        async verifyManual() { return state.manual ? hash('verified') : null; },
        has(_wallet, _policy, id) { return saved.has(id); },
        async observe(_wallet, _policy, _ref, id) {
            state.probes++;
            return { id, step: 'eth', fee: '42000000000000', txid: hash(id), state: 'confirmed', next: null };
        },
        async prepare(_wallet, p, _ref, prior, signal) {
            assert.equal(prior, null);
            const id = hash('preview' + ++index);
            return {
                quote: { id, step: 'eth', cost: '42000000000000', units: item.evidence[0]!.units },
                async confirm(sign, guard) {
                    const req = data.ethereum();
                    req.intent.scope = p.scope;
                    req.expires = Date.now() + 120000;
                    guard();
                    await sign(req, signal);
                    guard();
                    saved.add(id);
                    state.sent++;
                },
            };
        },
    };
    const create = () => new AutoRunner(store, secrets, sync, {
        async approve() { state.approvals++; return state.approve; },
        grant: autoGrant,
        async sign(input) {
            state.signed++;
            if (state.fail) throw new Error('do not expose ' + target);
            const result = await autoSign(input);
            state.duringSign();
            return result;
        },
        async exportPath() { return exportFile; },
        alert(message) { state.alerts.push(message); },
    }, engine);
    const runner = create();
    const run = (a: AutoAction, service = runner) => service.execute(wallet, Buffer.from(backup), a);
    const trial = async (p = settings, source = scope, service = runner) => {
        const result = await run({ kind: 'autoTrial', id: source.id, settings: p }, service);
        assert.ok(result.kind === 'autoTrial');
        return result.trial;
    };
    const enable = (plan: AutoTrial, service = runner) => run({ kind: 'autoEnable', id: plan.id, target, password, passphrase }, service);
    const status = async (service = runner) => {
        const result = await run({ kind: 'autoStatus' }, service);
        assert.ok(result.kind === 'autoStatus');
        return result;
    };
    const advance = () => t.mock.timers.tick(3 * 60000 + 100);
    const session = new WalletSession({ async open() { return path; }, async save() { return; }, async saveConfig() { return; } },
        sync, undefined, undefined, undefined, runner);
    return { wallet, scope, target, item, policy, store, settings, runner, state, run, status, enable, trial, pair, session,
        password, passphrase, create, advance, dbFile, exportFile, secrets, now };
}

test('the default and a dry run are inert; only a verified, fresh, personally approved preview opens a grant', async t => {
    const f = await setup(t);
    assert.equal((await f.status()).rows[0]!.enabled, false);
    await assert.rejects(f.trial({ ...f.settings, nodeUrl: networkPreset('ethereum-mainnet')!.url }), /其他网络/);
    f.state.manual = false;
    const trial = await f.trial();
    assert.ok(trial.example && !trial.verified);
    await assert.rejects(f.enable(trial));
    f.state.manual = true;
    const stale = await f.trial();
    f.advance();
    await assert.rejects(f.enable(stale));
    const valid = await f.trial();
    await assert.rejects(f.run({ kind: 'autoEnable', id: valid.id, target: f.item.address, password: f.password, passphrase: f.passphrase }));
    f.state.approve = false;
    assert.equal((await f.enable(await f.trial())).kind, 'cancelled');
    await f.runner.tick(f.wallet);
    assert.equal(f.state.signed, 0);
    assert.equal((await f.status()).rows[0]!.usedCost, '0');
    f.state.approve = true;
    const once = await f.trial();
    await f.enable(once);
    await assert.rejects(f.enable(once));
    await Promise.all([f.runner.tick(f.wallet), f.runner.tick(f.wallet)]);
    assert.equal(f.state.sent, 1);
    assert.equal(f.state.signed, 1);
});

test('daily reservations survive a new process, are not charged twice, and are checked before signing', async t => {
    const f = await setup(t);
    await f.enable(await f.trial());
    await f.runner.tick(f.wallet);
    assert.equal(f.state.sent, 1);
    f.runner.lock();
    const other = f.create();
    assert.equal(other.active, false);
    const stale = (await f.status(other)).rows[0]!;
    assert.equal(stale.usedAmount, f.policy.maxAmount);
    assert.equal(stale.usedCost, f.policy.maxCost);
    await assert.rejects(f.trial({ ...f.settings, intervalMinutes: 5 }, f.scope, other), /原策略/);
    await f.enable(await f.trial(f.settings, f.scope, other), other);
    await other.tick(f.wallet);
    assert.equal(f.state.probes, 1);
    f.advance();
    await other.tick(f.wallet);
    assert.equal(f.state.sent, 1);
    assert.match((await f.status(other)).rows[0]!.message, /预算/);
    other.lock();
    await assert.rejects(f.trial({ ...f.settings, intervalMinutes: 4 }), /预算/);
});

test('a different custodian stops signing; a second merchant of the same operator is independently switched', async t => {
    const f = await setup(t);
    const rebind = (merchant: string, owner: string) => {
        const binding = { ...f.scope.binding, merchant_id: merchant, owner, ref: hash('binding' + merchant) };
        return { ...f.scope, binding, id: scopeId(f.wallet, f.scope.origin, binding, false) };
    };
    const other = rebind('8', 'user:42');
    await f.pair(other);
    await f.enable(await f.trial());
    assert.equal((await f.status()).rows.find(r => r.scope.id === other.id)?.enabled, false);
    await f.enable(await f.trial(f.settings, other));
    f.runner.stop({ kind: 'autoStop', level: 'scope', id: f.scope.id });
    assert.ok(f.runner.active);
    assert.equal((await f.status()).rows.filter(row => row.enabled).length, 1);
    f.runner.stop({ kind: 'autoStop', level: 'network', id: f.scope.binding.network });
    assert.equal(f.runner.active, false);
    await f.enable(await f.trial());
    await f.pair(rebind('9', 'merchant:9'));
    await f.runner.tick(f.wallet);
    assert.equal(f.state.sent, 0);
    assert.equal(f.runner.active, false);
    await assert.rejects(f.trial(), /保管方/);
});

test('emergency stop interrupts a live signature and only a new explicit unlock can retry unsigned work', async t => {
    const f = await setup(t);
    await f.enable(await f.trial());
    f.state.duringSign = () => f.runner.stop({ kind: 'autoStop', level: 'all', id: '' });
    await f.runner.tick(f.wallet);
    assert.equal(f.state.sent, 0);
    assert.equal(f.runner.active, false);
    f.state.duringSign = () => {};
    const reopened = f.create();
    await f.enable(await f.trial(f.settings, f.scope, reopened), reopened);
    await reopened.tick(f.wallet);
    assert.equal(f.state.sent, 1);
    assert.equal((await f.status(reopened)).rows[0]!.usedCost, f.settings.maxCost);
});
test('minute checks back off on lost connectivity; removal of authorization stops that source', async t => {
    const f = await setup(t);
    await f.enable(await f.trial());
    f.state.offline = true;
    await f.runner.tick(f.wallet);
    assert.ok(f.runner.active);
    assert.equal(f.state.sent, 0);
    assert.equal((await f.status()).rows[0]?.failures, 1);
    f.state.offline = false;
    f.advance();
    await f.runner.tick(f.wallet);
    assert.equal(f.state.sent, 0);
    f.advance();
    f.state.revoke = true;
    await f.runner.tick(f.wallet);
    assert.equal(f.runner.active, false);
    assert.equal(f.state.sent, 0);
    assert.equal((await f.status()).rows.length, 0);
});

test('elapsed grant, rollback and a conflicting second writer all fail closed', async t => {
    const f = await setup(t);
    await f.enable(await f.trial());
    t.mock.timers.tick(16 * 60000);
    await f.runner.tick(f.wallet);
    assert.equal(f.runner.active, false);
    await f.enable(await f.trial());
    t.mock.timers.setTime(f.now);
    await f.runner.tick(f.wallet);
    assert.equal(f.runner.active, false);
    assert.equal(f.state.signed, 0);
    await assert.rejects(f.trial(), JournalError);
    t.mock.timers.setTime(f.now + 17 * 60000);
    const a = await f.store.auto.read(f.wallet.summary.id, f.secrets);
    const second = new SyncStore(f.dbFile);
    try {
        const b = await second.auto.read(f.wallet.summary.id, f.secrets);
        const signal = new AbortController().signal;
        await f.store.auto.commit(a, f.scope.id, 'checked', f.secrets, signal);
        await assert.rejects(second.auto.commit(b, f.scope.id, 'checked', f.secrets, signal), JournalError);
    } finally { second.close(); }
});

test('a confirming top-up keeps the grant idle until a fresh snapshot releases the review', async t => {
    const f = await setup(t);
    await f.enable(await f.trial());
    f.store.commit(f.scope.id, [{ ...f.item, version: 2, review: true, status: 'sweep_pending', evidence: [] }]);
    for (let n = 0; n < 4; n++) {
        await f.runner.tick(f.wallet);
        assert.equal(f.runner.active, true);
        assert.equal(f.state.signed, 0);
        const row = (await f.status()).rows[0]!;
        assert.match(row.message, /等待链上确认/);
        assert.equal(row.usedAmount, '0');
        f.advance();
    }
    f.store.commit(f.scope.id, [{ ...f.item, version: 3, status: 'confirmed', credited: false }]);
    await f.runner.tick(f.wallet);
    assert.equal(f.state.signed, 1);
    assert.equal(f.state.sent, 1);
});

test('sealed-journal tampering, unexpected review and unsigned failure cannot silently authorize a new payment', async t => {
    const f = await setup(t);
    f.store.commit(f.scope.id, [{ ...f.item, version: 2, review: true }]);
    await assert.rejects(f.trial(), /复核/);
    f.store.commit(f.scope.id, [{ ...f.item, version: 3 }]);
    await f.enable(await f.trial());
    const db = new DatabaseSync(f.dbFile);
    try { db.exec("UPDATE auto_books SET sealed=X'41'"); } finally { db.close(); }
    await f.runner.tick(f.wallet);
    assert.equal(f.runner.active, false);
    assert.equal(f.state.signed, 0);
    await assert.rejects(f.status(), JournalError);
});

test('alert export excludes secrets, addresses, raw errors and full references', async t => {
    const f = await setup(t);
    await f.enable(await f.trial());
    f.state.fail = true;
    await f.runner.tick(f.wallet);
    assert.equal(f.state.sent, 0);
    assert.equal(f.runner.active, false);
    assert.equal((await f.status()).rows[0]?.usedAmount, '0');
    assert.deepEqual(await f.run({ kind: 'autoExport' }), { kind: 'autoExported', count: 1 });
    const json = await readFile(f.exportFile, 'utf8');
    for (const secret of [f.scope.origin, f.scope.id, f.password, f.passphrase, f.item.address, f.target, f.item.ref, 'do not expose']) {
        assert.ok(!json.includes(secret));
    }
    assert.ok(json.includes(f.scope.id.slice(0, 10)));
});

test('an idle or manually locked view keeps the original automatic grant until an emergency stop', async t => {
    const f = await setup(t);
    const { session } = f;
    const network = f.scope.binding.network;
    const nodeUrl = 'https://manual.example.test/rpc';
    const read = { kind: 'networkSettings' } as const;
    const save = { kind: 'saveNetwork', network, nodeUrl } as const;
    const probe = { kind: 'testNetwork', network, nodeUrl } as const;
    const request = t.mock.method(globalThis, 'fetch', async () => Response.json({ jsonrpc: '2.0', id: 1, result: '0xaa36a7' }));
    for (const action of [read, save, probe]) assert.equal((await session.request(action)).kind, 'error');
    assert.equal(session.hide(), false);
    const result = await session.request({ kind: 'open', password: f.password, passphrase: f.passphrase });
    assert.equal(result.kind, 'opened');
    assert.equal((await session.request(probe)).kind, 'networkChecked');
    const saved = { ...read, nodes: { [network]: nodeUrl } };
    assert.deepEqual(await session.request(save), saved);
    const plan = await session.request({ kind: 'autoTrial', id: f.scope.id, settings: f.settings });
    assert.ok(plan.kind === 'autoTrial');
    const enabled = await session.request({ kind: 'autoEnable', id: plan.trial.id, password: f.password,
        passphrase: f.passphrase, target: f.target });
    assert.ok(enabled.kind === 'autoStatus' && enabled.rows[0]?.enabled);
    assert.notEqual(f.settings.nodeUrl, nodeUrl);
    assert.equal(enabled.rows[0].settings?.nodeUrl, f.settings.nodeUrl);
    assert.equal((await session.request({ ...save, nodeUrl: '' })).kind, 'error');
    assert.equal((await session.request(probe)).kind, 'error');
    assert.deepEqual(await session.request(read), saved);
    assert.equal(request.mock.callCount(), 1);
    assert.equal((await session.request({ kind: 'forgetScope', id: f.scope.id })).kind, 'error');
    assert.ok(session.hide());
    assert.equal((await session.request({ kind: 'sources' })).kind, 'guarded');
    assert.equal((await session.request(read)).kind, 'guarded');
    assert.equal((await session.request({ kind: 'unlockView', password: 'invalid' })).kind, 'error');
    await session.tick();
    assert.equal(f.state.sent, 1);
    assert.equal((await session.request({ kind: 'unlockView', password: f.password })).kind, 'opened');
    const status = await session.request({ kind: 'autoStatus' });
    assert.ok(status.kind === 'autoStatus' && status.rows[0]?.enabled);
    assert.equal(status.rows[0].expires, enabled.rows[0].expires);
    const guard = await session.request({ kind: 'lockView' });
    assert.ok(guard.kind === 'guarded' && guard.running && !guard.needsBackup);
    assert.equal((await session.request({ kind: 'lock' })).kind, 'locked');
    assert.equal(f.runner.active, false);
    f.advance();
    await session.tick();
    assert.equal(f.state.probes, 0);
});

test('saving a destination invalidates dry runs made with the old target', async t => {
    const f = await setup(t);
    const { session, password, passphrase } = f;
    assert.equal((await session.request({ kind: 'open', password, passphrase })).kind, 'opened');
    const preview = await session.request({ kind: 'autoTrial', id: f.scope.id, settings: f.settings });
    assert.ok(preview.kind === 'autoTrial');
    const address = '0x' + '55'.repeat(20);
    assert.notEqual(address, f.target);
    const saved = await session.request({ kind: 'saveTarget', address, confirm: address, note: '', scope: '',
        fingerprint: f.scope.binding.source_fingerprint, password, passphrase });
    assert.equal(saved.kind, 'walletProfile');
    const enabled = await session.request({ kind: 'autoEnable', id: preview.trial.id, password, passphrase, target: f.target });
    assert.equal(enabled.kind, 'error');
    assert.equal(f.state.approvals, 0);
    assert.equal(f.runner.active, false);
});

test('native pause locks the open wallet and preserves same-run password unlock', async t => {
    const f = await setup(t);
    const { session, password, passphrase } = f;
    assert.equal((await session.request({ kind: 'open', password, passphrase })).kind, 'opened');
    await f.enable(await f.trial());
    assert.ok(f.runner.active && !session.viewLocked);
    session.pauseAutomation();
    assert.ok(session.viewLocked && !session.running);
    assert.equal((await session.request({ kind: 'sources' })).kind, 'guarded');
    assert.equal((await session.request({ kind: 'unlockView', password })).kind, 'opened');
    await session.tick();
    assert.equal(f.state.sent, 0);
});

test('locking invalidates an uncommitted automation preview and never grants new background work', async t => {
    const f = await setup(t);
    const { session, password, passphrase } = f;
    assert.equal((await session.request({ kind: 'open', password, passphrase })).kind, 'opened');
    const preview = await session.request({ kind: 'autoTrial', id: f.scope.id, settings: f.settings });
    assert.ok(preview.kind === 'autoTrial');
    assert.ok(session.hide());
    assert.equal((await session.request({ kind: 'unlockView', password })).kind, 'opened');
    const enabled = await session.request({ kind: 'autoEnable', id: preview.trial.id, password, passphrase, target: f.target });
    assert.equal(enabled.kind, 'error');
    await session.tick();
    assert.equal(f.state.approvals, 0);
    assert.equal(f.state.sent, 0);
});

test('integer fee ratios and per-network limits reject malformed or inflated authorizations', async t => {
    const f = await setup(t);
    const limits: Partial<AutoSettings>[] = [
        { minimum: '0' }, { maxAmount: '0' }, { dailyAmount: '1' }, { maxFunding: '1' },
        { maxDelegate: '1000000' }, { maxBandwidth: '1000000' }, { allowCreate: true }, { waitForResources: true },
        { allowTopUp: true }, { maxRate: 42 }, { intervalMinutes: 0 }, { durationMinutes: 1441 },
        { durationMinutes: 0 }, { durationMinutes: 'continuous' },
        { confirmations: 0 }, { maxFeeBps: 501 }, { maxCost: '1e2' }, { maxCost: '9007199254740992' },
        { target: f.wallet.feeAddress! }, { nodeUrl: 'http://node.example.test' },
    ];
    for (const change of limits) {
        assert.throws(() => makePolicy(f.wallet, f.scope, { ...f.settings, ...change }));
    }
    const minimumAtThreePercent = 10000000000000000n;
    checkAmount(f.policy, String(minimumAtThreePercent));
    assert.throws(() => checkAmount(f.policy, String(minimumAtThreePercent - 1n)), /占比/);
    assert.throws(() => makePolicy(f.wallet, { ...f.scope, offline: true }, f.settings), InputError);
    const token = fixture(3).policy;
    checkAmount(token, '30000000');
    assert.throws(() => checkAmount(token, '29999999'), /占比/);
});
test('rolling the encrypted book and last event back together cannot restore consumed daily limits', async t => {
    const f = await setup(t);
    await f.enable(await f.trial());
    const db = new DatabaseSync(f.dbFile);
    try {
        const row = db.prepare('SELECT revision, sealed FROM auto_books').get()!;
        await f.runner.tick(f.wallet);
        assert.equal(f.state.signed, 1);
        db.prepare('UPDATE auto_books SET revision=?, sealed=?').run(row.revision!, row.sealed!);
        db.prepare('DELETE FROM auto_events WHERE revision>?').run(row.revision!);
        await assert.rejects(f.status(), JournalError);
        assert.equal(f.runner.active, false);
        const restored = new SyncStore(f.dbFile);
        try {
            await assert.rejects(restored.auto.read(f.wallet.summary.id, f.secrets), JournalError);
        } finally { restored.close(); }
    } finally { db.close(); }
});

test('policy changes during a dry run must be entered again, and a different owner cannot reuse an existing preview', async t => {
    const f = await setup(t);
    const before = await f.trial();
    const changed = await f.trial({ ...f.settings, intervalMinutes: 5 });
    assert.notEqual(before.policy.version, changed.policy.version);
    await assert.rejects(f.enable(before));
    const plan = await f.trial();
    const binding = { ...f.scope.binding, owner: 'user:99' };
    await f.pair({ ...f.scope, binding, id: scopeId(f.wallet, f.scope.origin, binding, false) });
    await assert.rejects(f.enable(plan), /保管方/);
    assert.equal(f.state.approvals, 0);
    assert.equal(f.state.signed, 0);
});
