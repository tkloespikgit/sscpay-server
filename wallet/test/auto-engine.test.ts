import { test, type TestContext } from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { DatabaseSync } from 'node:sqlite';
import { Address, NETWORK, OutScript, RawTx, TEST_NETWORK, Transaction } from '@scure/btc-signer';
import { Transaction as EvmTransaction } from 'ethers';
import { AutoEngine, UneconomicRefund } from '../src/core/auto-engine.js';
import { autoGrant, autoSign } from '../src/core/auto-grant.js';
import { makePolicy, settingsOf } from '../src/core/auto-policy.js';
import { AutoRunner } from '../src/core/auto-runner.js';
import type { AutoPolicy, ChainRequest, ChainSigned } from '../src/core/auto-types.js';
import type { EvmNode } from '../src/core/evm.js';
import { signEvm } from '../src/core/evm-sign.js';
import { EvmSweeps } from '../src/core/evm-sweeps.js';
import { derivePublicAddress } from '../src/core/hd.js';
import { ManualSweeps } from '../src/core/manual-sweeps.js';
import { WalletSession } from '../src/core/session.js';
import { activateMainnet, clearMainnet, mainnetDepth, mainnetGrant, tronMainnetGenesis } from '../src/core/mainnet.js';
import { contracts } from '../src/core/payment-config.js';
import { custodian } from '../src/core/sweep-journal.js';
import { reportSweeps } from '../src/core/sweep-reports.js';
import { AutomaticBlocked } from '../src/core/sweep-errors.js';
import { signRequest } from '../src/core/sign-request.js';
import { deviceKey, hash, type Item, type Transport } from '../src/core/sync-protocol.js';
import { scopeId, SyncStore } from '../src/core/sync-store.js';
import { type SecretStorage, WalletSync } from '../src/core/sync.js';
import { shastaGenesis, type TronNode, type TronTx } from '../src/core/tron.js';
import { signTron } from '../src/core/tron-sign.js';
import { TronSweeps } from '../src/core/tron-sweeps.js';
import type { UtxoInput, UtxoNode } from '../src/core/utxo.js';
import { restoreBackup } from '../src/core/wallet.js';
import { fixture } from './auto-grant-fixture.js';

async function setup(t: TestContext, coin: number, mainnet = false, path = ':memory:', owner: 'channel' | 'merchant' = 'channel') {
    if (mainnet) t.after(() => clearMainnet());
    const f = fixture(coin, mainnet, 15, owner);
    const { grant, key } = f;
    const { backup, password, passphrase } = grant;
    const wallet = await restoreBackup(Buffer.from(backup), password, passphrase);
    const { scope, target, nodeUrl } = grant.policy;
    const policy = makePolicy(wallet, scope, { ...settingsOf(grant.policy), confirmations: Math.max(9, mainnetDepth(scope.binding.network)) });
    const { binding } = scope;
    const store = new SyncStore(path);
    let closed = false;
    const close = () => { if (!closed) store.close(); closed = true; };
    t.after(close);
    const vault: string[] = [];
    const secrets: SecretStorage = {
        async available() { return true; },
        async seal(data) { return Buffer.from(String(vault.push(data) - 1)); },
        async unseal(data) { return vault[Number(data.toString())]!; },
    };
    const utxo = coin <= 1;
    const tron = coin === 4;
    const branch = wallet.branches[coin]!;
    const inputs = new Map<string, UtxoInput>();
    function receipt(index: number, round = 1): Item {
        const address = derivePublicAddress(branch, index);
        const units = round === 1 ? policy.maxAmount : String(BigInt(policy.maxAmount) / 2n);
        const reference = hash('receipt' + index);
        let tx_hash = hash('incoming' + index + '-' + round);
        if (utxo) {
            const params = mainnet ? (coin === 0 ? NETWORK : { ...NETWORK, pubKeyHash: 0x30 }) : TEST_NETWORK;
            const tx = Transaction.fromRaw(RawTx.encode({
                version: 2, segwitFlag: false, witnesses: undefined, lockTime: 0,
                inputs: [{ txid: Buffer.alloc(32, index), index: round, finalScriptSig: Uint8Array.of(1), sequence: 0xffffffff }],
                outputs: [{ amount: BigInt(units), script: OutScript.encode(Address(params).decode(address)) }],
            }));
            tx_hash = tx.id;
            inputs.set(reference, { txid: tx.id, raw: tx.hex, vout: 0, units, address, index });
        }
        return { address, index, ref: reference, request_ref: hash('request' + index), version: 1,
            ...(binding.merchant_id === 'channel' ? { merchant_id: String(5 + index), assignment_id: String(29 + index) } : {}),
            status: 'credited', credited: true, review: false,
            evidence: [{ tx_hash, units, position: utxo ? 'vout:0' : coin === 2 ? 'native:0' : 'log:1' }] };
    }
    const manual = receipt(2);
    const item = receipt(3);
    const pair = async (p: AutoPolicy) => {
        const { id, timestamp } = p.scope;
        const device = { id, key: deviceKey(), token: hash(id), expires: timestamp };
        const identity = mainnet ? await secrets.seal(JSON.stringify({ id: wallet.summary.id, owner: custodian(p.scope), key: device.key })) : undefined;
        store.register(wallet, p.scope, await secrets.seal(JSON.stringify(device)), [], identity);
        if (mainnet) activateMainnet(p.scope, { auto: true, fund: true, delegate: false });
        store.commit(id, [manual, item], { reset: true, more: false, cursor: hash(id) });
    };
    await pair(policy);
    const rosters: Item[][] = [];
    const receipts = new Map([manual, item].map(row => [row.ref, row]));
    const state = { pending: false, unmined: '', failed: '', expired: '', confirmations: 20, incoming: 20, allowed: true, signed: 0, automatic: 0,
        minimum: 5, beforeSend: () => {}, fee: '100', timeout: false, manual: 0, device: 'ready', pauseOnProof: false };
    const blockHash = utxo ? hash('block') : tron ? '000000000000007b' + 'a'.repeat(48) : '0x' + 'a'.repeat(64);
    const transport: Transport = async req => {
        if (req.path === '/wallet/v1/bindings?automatic=1') {
            if (state.device === 'offline') throw new Error('offline');
            if (state.device === 'revoked') return { status: 401, json: '' };
            return { status: 200, json: JSON.stringify({ bindings: [binding], automatic: state.device }) };
        }
        if (req.path.endsWith('bindings')) return { status: 200, json: JSON.stringify({ bindings: [binding] }) };
        if (req.path.includes('/addresses?')) {
            if (rosters.length && req.path.includes('&cursor=')) return { status: 409, json: '' };
            const snapshot = rosters.shift();
            for (const row of snapshot ?? []) receipts.set(row.ref, row);
            return { status: 200, json: JSON.stringify({
                binding, items: snapshot ?? [], cursor: hash(scope.id), has_more: false, snapshot: !!snapshot,
            }) };
        }
        const original = receipts.get(req.path.split('?')[0]!.split('/').at(-1)!);
        assert.ok(original);
        if (req.path.includes('?automatic=1&')) {
            state.automatic++;
            if (state.pauseOnProof) {
                state.device = 'paused';
                return { status: 422, json: '' };
            }
            if (!state.allowed) return { status: 422, json: '' };
        } else state.manual++;
        const proofs = original.evidence.map(({ tx_hash, position }) => ({ tx_hash, position, height: 123, block_hash: blockHash }));
        return { status: 200, json: JSON.stringify({ binding, item: original, proofs,
            minimum_confirmations: state.minimum, ...(utxo ? {} : { token_contract: mainnet && !tron
                ? contracts('mainnet').ethereum : binding.contract_address }),
            ...(tron ? { genesis_hash: mainnet ? tronMainnetGenesis : shastaGenesis } : {}) }) };
    };
    const sync = new WalletSync(store, secrets, async () => undefined, transport);
    const sent: string[] = [];
    const broadcast = async (signed: ChainSigned, _: number, beforeSend?: () => Promise<void>) => {
        state.beforeSend();
        if (beforeSend) await beforeSend();
        sent.push(signed.txid);
        if (state.timeout) throw new Error('lost response');
    };
    const status = () => state.pending ? { state: 'pending' as const } : {
        state: 'confirmed' as const, height: 123, blockHash, confirmations: state.confirmations,
    };
    const charges = new Map<string, string>();
    const accountStatus = (id: string) => {
        if (state.pending || state.unmined === id) return { state: 'pending' as const };
        if (!charges.has(id)) charges.set(id, state.fee);
        return { ...status(), state: state.failed === id ? 'failed' as const : 'confirmed' as const, fee: charges.get(id)! };
    };
    const signedUtxo: UtxoNode = {
        async inspect(rows) { return { inputs: rows.map(row => inputs.get(row.ref)!), rate: 3,
            blocks: rows.map(() => ({ height: 123, blockHash, confirmations: state.incoming })) }; },
        broadcast, async status() { return status(); },
    };
    const eth = !utxo && !tron ? f.ethereum(coin === 3).intent.snapshot : null;
    const trx = tron ? f.shasta(true).intent.snapshot : null;
    const evmNode: EvmNode = {
        async inspect(context) {
            if (context.item.ref === manual.ref) {
                const snapshot = f.ethereum(!!context.sponsor).intent.snapshot;
                if (context.sponsor) Object.assign(snapshot, { gasLimit: 150000, maxFeePerGas: '1500000000' });
                if (context.previousSweep) {
                    snapshot.sourceNonce = context.previousSweep.nonce ?? snapshot.sourceNonce + 1;
                    const amount = context.item.evidence[0]!.units;
                    if (coin === 2) snapshot.sourceWei = String(BigInt(amount) + BigInt(context.previousSweep.remainingWei!));
                    else snapshot.tokenUnits = amount;
                }
                return snapshot;
            }
            assert.equal(context.minimum, Math.max(state.minimum, policy.confirmations));
            return structuredClone(eth!);
        },
        broadcast, async status(_, signed) { return accountStatus(signed.txid); },
    };
    const tronNode: TronNode = {
        async inspect(context, locked) {
            if (context.item.ref === manual.ref) {
                const snapshot = locked ?? f.shasta().intent.snapshot;
                if (context.previousSweep && !locked) snapshot.tokenUnits = context.item.evidence[0]!.units;
                return snapshot;
            }
            assert.equal(context.minimum, Math.max(state.minimum, policy.confirmations));
            return structuredClone(trx!);
        },
        broadcast, async status(_, signed) {
            if (state.expired === signed.txid) return { state: 'expired' };
            if (state.pending || state.unmined === signed.txid) return { state: 'pending' };
            return { ...accountStatus(signed.txid), energyUsed: 20000, netUsed: 230 };
        },
    };
    const engine = new AutoEngine(store, secrets, sync, {
        utxo: () => signedUtxo, evm: () => evmNode, tron: () => tronNode,
    });
    const authorize = async () => {
        const sealed = await autoGrant({ ...grant, key: Buffer.from(key), policy, backup: Buffer.from(backup) });
        return async (request: ChainRequest) => {
            state.signed++;
            assert.equal(request.password, '');
            assert.equal(request.backup.length, 0);
            return autoSign({ kind: 'autoSign', key: Buffer.from(key), policy, request, ...sealed });
        };
    };
    const signal = new AbortController();
    const prepare = (prior: string | null = null) => engine.prepare(wallet, policy, item.ref, prior, signal.signal);
    const observe = (id: string) => engine.observe(wallet, policy, item.ref, id, signal.signal);
    const resolve = (id: string) => engine.resolveManual(wallet, policy, item.ref, id, signal.signal);
    const verify = () => engine.verifyManual(wallet, policy, signal.signal);
    const trial = async (sponsorDelegate?: string) => {
        const common = { id: scope.id, nodeUrl, target };
        const auth = { target, password, passphrase };
        const data = Buffer.from(backup);
        if (utxo) {
            const sweep = new ManualSweeps(store, secrets, sync, async () => true, signRequest, () => signedUtxo);
            const p = await sweep.execute(wallet, data, { ...common, kind: 'planSweep', refs: [manual.ref], maxRate: '10', maxFee: '1000' });
            assert.ok(p.kind === 'sweepPreview');
            const id = p.plan.id;
            await sweep.execute(wallet, data, { kind: 'confirmSweep', id, ...auth });
            await sweep.execute(wallet, data, { kind: 'checkSweep', id, nodeUrl });
            return id;
        }
        const plan = { ...common, ref: manual.ref, maxCost: policy.maxCost, maxFunding: policy.maxFunding };
        if (tron) {
            const sweep = new TronSweeps(store, secrets, sync, async () => true, signTron, () => tronNode);
            const p = await sweep.execute(wallet, data, { ...plan, kind: 'tronPlan', maxDelegate: '0' });
            assert.ok(p.kind === 'tronPreview');
            const id = p.plan.id;
            await sweep.execute(wallet, data, { kind: 'tronConfirm', id, ...auth });
            await sweep.execute(wallet, data, { kind: 'tronCheck', id, nodeUrl });
            return id;
        }
        const sweep = new EvmSweeps(store, secrets, sync, async () => true, signEvm, () => evmNode);
        const p = await sweep.execute(wallet, data, { ...plan, kind: 'evmPlan',
            ...(sponsorDelegate ? { sponsorDelegate, maxFunding: '0' } : {}) });
        assert.ok(p.kind === 'evmPreview');
        const id = p.plan.id;
        await sweep.execute(wallet, data, { kind: 'evmConfirm', id, ...auth });
        await sweep.execute(wallet, data, { kind: 'evmCheck', id, nodeUrl });
        return id;
    };
    return { wallet, engine, policy, scope, item, manual, pair, receipt, receipts, rosters, signal, state, sent, prepare, authorize,
        observe, verify, trial, resolve, eth, trx, store, secrets, sync, password, passphrase,
        evmNode, tronNode, signedUtxo, vault, close, backup: Buffer.from(backup) };
}

async function unattended(t: TestContext, coin = 2, path = ':memory:', owner: 'channel' | 'merchant' = 'channel') {
    const now = Date.UTC(2026, 11, 23, 12);
    t.mock.timers.enable({ apis: ['Date'], now });
    t.mock.method(performance, 'now', () => Date.now() - now);
    const f = await setup(t, coin, true, path, owner);
    const { store, secrets, sync, wallet, scope, policy, password, passphrase, backup } = f;
    const log = { starts: [] as boolean[], denyStartup: false, approvals: 0, signatures: 0 };
    const create = () => {
        const runner = new AutoRunner(store, secrets, sync, {
            async startup(value) {
                log.starts.push(value);
                if (value && log.denyStartup) throw new Error('denied');
            },
            async approve() { log.approvals++; return true; },
            grant: autoGrant,
            async sign(input) {
                assert.equal(input.request.password, '');
                assert.equal(input.request.backup.length, 0);
                log.signatures++;
                return autoSign(input);
            },
            async exportPath() { return undefined; }, alert() {},
        }, f.engine);
        const session = new WalletSession({
            async open() { throw new Error('must not unlock the manual wallet'); },
            async save() { return undefined; }, async saveConfig() { return undefined; },
            async approveMainnet() { throw new Error('must not prompt on login'); },
        }, sync, undefined, undefined, undefined, runner);
        return { runner, session };
    };
    const { runner, session } = create();
    await f.trial();
    const enable = async (durationMinutes: AutoPolicy['durationMinutes'] = 'unattended') => {
        const trial = await runner.execute(wallet, backup, { kind: 'autoTrial', id: scope.id,
            settings: { ...settingsOf(policy), durationMinutes } });
        assert.ok(trial.kind === 'autoTrial' && trial.trial.verified);
        await runner.execute(wallet, backup, { kind: 'autoEnable', id: trial.trial.id, target: policy.target, password, passphrase });
    };
    return { ...f, create, runner, session, enable, log, advance: () => t.mock.timers.tick(3600001) };
}

test('a desktop without a runner rejects collection IPC, preserves the journal and never opens a legacy login grant', async t => {
    const dir = mkdtempSync(join(tmpdir(), 'wallet-legacy-login-'));
    t.after(() => rmSync(dir, { recursive: true, force: true }));
    const database = join(dir, 'wallet.sqlite');
    const path = join(dir, 'local.backup');
    const f = await unattended(t, 2, database);
    await f.enable();
    f.session.suspend();
    writeFileSync(path, f.backup);
    const { store, wallet, secrets, password, passphrase, scope } = f;
    const book = await store.auto.read(wallet.summary.id, secrets);
    const legacy = store.auto.credential(scope.id);
    const db = new DatabaseSync(database);
    try {
        // Older builds stored the vault output directly, with no format prefix.
        db.prepare('UPDATE unattended_grants SET sealed=? WHERE scope=?').run(legacy, scope.id);
        const session = new WalletSession({
            async open() { return path; }, async save() { return; }, async saveConfig() { return; },
            async approveMainnet() { return true; },
        }, f.sync);
        const unseal = t.mock.method(secrets, 'unseal');
        assert.equal(await session.resume(), false);
        assert.equal(await f.create().session.resume(), false);
        assert.equal(unseal.mock.callCount(), 0);
        assert.equal(f.runner.recoverable, false);
        assert.throws(() => store.auto.credential(scope.id));
        assert.equal((await session.request({ kind: 'open', password, passphrase })).kind, 'opened');
        for (const action of [
            { kind: 'autoStatus' }, { kind: 'autoExport' }, { kind: 'autoStop', level: 'all', id: '' },
            { kind: 'autoTrial', id: scope.id, settings: settingsOf(f.policy) },
            { kind: 'autoEnable', id: scope.id, target: f.policy.target, password, passphrase },
        ] as const) {
            assert.deepEqual(await session.request(action), { kind: 'error', message: '此操作不可用。' });
        }
        assert.equal((await session.request({ kind: 'mainnetAuthorize', id: scope.id,
            permissions: { auto: false, fund: false, delegate: false } })).kind, 'mainnetStatus');
        assert.equal(mainnetGrant(scope)?.permissions.auto, false);
        assert.ok(session.hide());
        await session.tick();
        assert.ok(session.viewLocked && !session.running && !session.unattended);
        session.lock();
        assert.equal(f.log.signatures, 0);
        assert.deepEqual(f.log.starts, [true]);
        assert.deepEqual(await store.auto.read(wallet.summary.id, secrets), book);
        const row = db.prepare('SELECT sealed FROM unattended_grants WHERE scope=?').get(scope.id);
        assert.deepEqual(row?.sealed, new Uint8Array(legacy));
    } finally {
        db.close();
        f.close();
    }
});

test('original login restores only guarded unattended collection, including while locked, without re-entering a password', async t => {
    const f = await unattended(t);
    await f.enable();
    assert.deepEqual(f.log.starts, [true]);
    assert.deepEqual(f.store.auto.unattended(), [f.scope.id]);
    f.session.suspend();
    const { runner, session } = f.create();
    assert.ok(await session.resume());
    assert.equal(session.screenLock(), true);
    assert.deepEqual(await session.request({ kind: 'sources' }),
        { kind: 'guarded', unattended: true, running: true, cleanupOnly: false, needsBackup: true });
    assert.equal((await session.request({ kind: 'open', password: '', passphrase: '' })).kind, 'guarded');
    await session.tick();
    assert.equal(f.log.signatures, 1);
    assert.equal(f.sent.length, 2);
    assert.equal(f.log.approvals, 1);
    const account = (await f.store.auto.read(f.wallet.summary.id, f.secrets)).accounts[f.scope.id]!;
    assert.equal(account.usage.amount, f.policy.maxAmount);
    session.suspend();
    f.advance();
    assert.ok(await session.resume());
    await session.tick();
    assert.equal(f.log.signatures, 1);
    assert.equal(f.sent.length, 2);
    assert.equal((await session.request({ kind: 'lock' })).kind, 'locked');
    assert.equal(runner.recoverable, false);
    assert.equal(await f.create().session.resume(), false);
    assert.deepEqual(f.log.starts, [true, false]);
});

test('access after unattended restart requires the original wallet, without stopping its approved background policy', async t => {
    const f = await unattended(t);
    await f.enable();
    f.session.suspend();
    const { runner } = f.create();
    const dir = mkdtempSync(join(tmpdir(), 'sscpay-unlock-'));
    t.after(() => rmSync(dir, { recursive: true, force: true }));
    const path = join(dir, 'wallet.backup');
    let opens = 0;
    const session = new WalletSession({
        async open() { opens++; return path; }, async save() { return; }, async saveConfig() { return; },
        async approveMainnet() { return false; },
    }, f.sync, undefined, undefined, undefined, runner);
    assert.ok(await session.resume());
    assert.ok(session.guardStatus().needsBackup);
    const other = fixture(2, false).grant;
    writeFileSync(path, other.backup);
    const result = await session.request({ kind: 'unlockView', password: other.password, passphrase: other.passphrase });
    assert.equal(result.kind, 'error');
    assert.ok(session.viewLocked && runner.unattended);
    writeFileSync(path, f.backup);
    const opened = await session.request({ kind: 'unlockView', password: f.password, passphrase: f.passphrase });
    assert.ok(opened.kind === 'opened' && opened.summary.id === f.wallet.summary.id);
    assert.ok(session.hide());
    assert.equal((await session.request({ kind: 'unlockView', password: f.password })).kind, 'opened');
    assert.equal(opens, 2);
    assert.ok(runner.unattended);
    session.lock();
});

for (const owner of ['channel', 'merchant'] as const) test(owner +
    ' unattended collection checks live permissions, retries after pauses and stops on revoke', async t => {
    const f = await unattended(t, 2, ':memory:', owner);
    f.state.device = 'denied';
    await assert.rejects(f.enable(), /无自动归集权限/);
    f.state.device = 'ready';
    await f.enable();
    f.session.suspend();
    const { session, runner } = f.create();
    f.state.device = 'paused';
    assert.ok(await session.resume());
    await session.tick();
    assert.equal(f.log.signatures, 0);
    f.state.device = 'offline';
    for (let i = 0; i < 5; i++) {
        f.advance();
        await session.tick();
        assert.ok(runner.unattended && runner.recoverable);
    }
    assert.equal(f.log.signatures, 0);
    f.state.device = 'ready';
    f.advance();
    await session.tick();
    assert.equal(f.log.signatures, 1);
    f.state.device = 'revoked';
    f.advance();
    await session.tick();
    assert.equal(runner.unattended, false);
    assert.equal(runner.recoverable, false);
    assert.equal(f.store.sources(f.wallet).length, 0);
    assert.equal(await f.create().session.resume(), false);
});

test('merchant continuous collection obeys live device permissions and requires fresh authorization after migration', async t => {
    const f = await unattended(t, 0, ':memory:', 'merchant');
    f.state.device = 'denied';
    await assert.rejects(f.enable(15), /无自动归集权限/);
    f.state.device = 'ready';
    await f.enable('continuous');
    assert.deepEqual(f.log.starts, []);
    assert.deepEqual(f.store.auto.unattended(), []);
    t.mock.timers.tick(25 * 3600000);
    f.state.device = 'paused';
    await f.runner.tick(f.wallet);
    assert.equal(f.log.signatures, 0);
    f.state.device = 'ready';
    f.advance();
    await f.runner.tick(f.wallet);
    assert.equal(f.log.signatures, 1);
    f.runner.lock();

    const migration = await f.store.exportMigration(f.wallet, f.secrets);
    const destination = new SyncStore(':memory:');
    t.after(() => destination.close());
    const summary = destination.inspectMigration(f.wallet, migration);
    assert.deepEqual(summary.pairedMethods, [f.scope.binding.method_id]);
    await destination.importMigration(f.wallet, migration, f.secrets);
    assert.throws(() => destination.load(f.wallet, f.scope.id), /重新授权/);
    const archived = await destination.exportMigration(f.wallet, f.secrets);
    assert.equal(destination.inspectMigration(f.wallet, archived).policies, 1);
});

test('mainnet continuous collection signs during a view lock but cannot leave manual authority after a stop', async t => {
    const f = await unattended(t, 2, ':memory:', 'merchant');
    const dir = mkdtempSync(join(tmpdir(), 'sscpay-continuous-'));
    t.after(() => rmSync(dir, { recursive: true, force: true }));
    const path = join(dir, 'wallet.backup');
    writeFileSync(path, f.backup);
    const session = new WalletSession({
        async open() { return path; }, async save() { return; }, async saveConfig() { return; },
    }, f.sync, undefined, undefined, undefined, f.runner);
    const { password, passphrase } = f;
    assert.equal((await session.request({ kind: 'open', password, passphrase })).kind, 'opened');
    await f.enable('continuous');
    const status = await session.request({ kind: 'lockView' });
    assert.ok(status.kind === 'guarded' && status.running && !status.unattended);
    assert.ok(mainnetGrant(f.scope)?.permissions.auto);
    await session.tick();
    assert.equal(f.log.signatures, 1);
    assert.equal((await session.request({ kind: 'unlockView', password })).kind, 'opened');
    const result = await session.request({ kind: 'autoStop', level: 'all', id: '' });
    assert.ok(result.kind === 'autoStatus' && !result.rows[0]?.enabled);
    assert.equal(mainnetGrant(f.scope), null);
    session.lock();
});

test('an interrupted token transfer resumes at the next step without repeating its top-up or exporting a login grant', async t => {
    const f = await unattended(t, 4);
    await f.enable();
    f.state.timeout = true;
    await f.runner.tick(f.wallet);
    assert.equal(f.log.signatures, 1);
    f.session.suspend();
    const migration = await f.store.exportMigration(f.wallet, f.secrets);
    const destination = new SyncStore(':memory:');
    t.after(() => destination.close());
    await destination.importMigration(f.wallet, migration, f.secrets);
    assert.deepEqual(destination.auto.unattended(), []);
    f.state.timeout = false;
    f.trx!.source.sun = '7200000';
    const { session } = f.create();
    assert.ok(await session.resume());
    await session.tick();
    assert.equal(f.log.signatures, 2);
    const account = (await f.store.auto.read(f.wallet.summary.id, f.secrets)).accounts[f.scope.id]!;
    assert.equal(account.work?.step, 'token');
    assert.equal(account.usage.funding, f.policy.maxFunding);
    session.lock();
});

test('a normal ERC20 manual sweep cannot unlock automatic Sepolia sponsorship', async t => {
    const f = await setup(t, 3);
    const manual = await f.trial();
    assert.equal(await f.verify(), manual);
    const sponsored = makePolicy(f.wallet, f.scope, { ...settingsOf(f.policy), maxFunding: '0', dailyFunding: '0',
        sponsorDelegate: '0x' + '71'.repeat(20) });
    assert.equal(await f.engine.verifyManual(f.wallet, sponsored, f.signal.signal), null);
    assert.equal(f.sent.length, 1);
});

test('Sepolia requires a confirmed trial with the same delegate and pays gas from the same account without a top-up', async t => {
    const now = Date.UTC(2026, 11, 23, 12);
    t.mock.timers.enable({ apis: ['Date'], now });
    t.mock.method(performance, 'now', () => Date.now() - now);
    const f = await setup(t, 3);
    const { wallet, store, secrets, sync, scope, policy, eth, backup, password, passphrase } = f;
    assert.ok(eth);
    eth.gasLimit = 150000;
    eth.maxFeePerGas = '1500000000';
    const delegate = '0x' + '71'.repeat(20);
    const sent: EvmTransaction[] = [];
    const broadcast = f.evmNode.broadcast;
    f.evmNode.broadcast = async (signed, expires, beforeSend, intent) => {
        await broadcast(signed, expires, beforeSend, intent);
        sent.push(EvmTransaction.from(signed.raw));
    };
    const runner = new AutoRunner(store, secrets, sync, {
        async approve() { return true; },
        grant: autoGrant,
        async sign(input) { f.state.signed++; return autoSign(input); },
        async exportPath() { return undefined; }, alert() {},
    }, f.engine);
    const preview = async (sponsorDelegate: string) => {
        const result = await runner.execute(wallet, backup, { kind: 'autoTrial', id: scope.id,
            settings: { ...settingsOf(policy), sponsorDelegate, maxFunding: '0', dailyFunding: '0' } });
        assert.ok(result.kind === 'autoTrial');
        return result.trial;
    };
    const enable = (id: string) => runner.execute(wallet, backup,
        { kind: 'autoEnable', id, target: policy.target, password, passphrase });
    const tick = async () => {
        await runner.tick(wallet);
        const account = (await store.auto.read(wallet.summary.id, secrets)).accounts[scope.id]!;
        assert.ok(runner.active, account.message);
        assert.equal(account.failures, 0, account.message);
        t.mock.timers.tick(policy.intervalMinutes * 60000 + 1);
        return account;
    };

    await f.trial(delegate);
    eth.feeNonce++;
    assert.equal(await f.verify(), null);
    const other = await preview('0x' + '72'.repeat(20));
    assert.equal(other.verified, false);
    await assert.rejects(enable(other.id), /手动记录/);
    f.state.confirmations = policy.confirmations - 1;
    const immature = await preview(delegate);
    assert.equal(immature.verified, false);
    await assert.rejects(enable(immature.id), /手动记录/);
    assert.equal(runner.active, false);
    f.state.confirmations = 20;
    const trial = await preview(delegate);
    assert.equal(trial.verified, true);
    assert.equal(trial.example?.step, 'token');
    assert.equal(trial.example?.units, policy.maxAmount);
    await enable(trial.id);
    assert.equal(sent.length, 1);
    const balance = eth.feeWei;
    eth.feeWei = '0';
    const waiting = await tick();
    assert.equal(waiting.work, null);
    assert.equal(waiting.usage.cost, '0');
    assert.equal(f.state.signed, 0);
    eth.feeWei = balance;
    const submitted = await tick();
    assert.equal(submitted.work?.step, 'token', submitted.message);
    assert.equal(submitted.work.funded, false);
    assert.throws(() => store.exportMigration(wallet, secrets), /撤销/);
    assert.equal(store.evm.revocations.tasks(wallet.summary.id).length, 2);
    assert.equal(eth.sourceWei, '0');
    assert.deepEqual(sent.map(tx => tx.type), [4, 4]);
    assert.deepEqual(sent.map(tx => tx.to), [f.manual.address, f.item.address]);
    assert.deepEqual(sent.map(tx => tx.nonce), [eth.feeNonce - 1, eth.feeNonce]);
    for (const tx of sent) {
        assert.equal(tx.from, trial.feeAddress);
        assert.equal(tx.value, 0n);
        assert.equal(tx.authorizationList?.[0]?.address, delegate);
    }
    f.state.unmined = f.sent[1]!;
    assert.equal((await tick()).work?.pending, submitted.work.pending);
    f.state.unmined = '';
    const finished = await tick();
    assert.equal(finished.work, null);
    assert.ok(finished.lastConfirmed > 0);
    assert.equal(finished.usage.amount, policy.maxAmount);
    assert.equal(finished.usage.cost, policy.maxCost);
    assert.equal(finished.usage.funding, '0');
    assert.equal(f.state.signed, 1);
    assert.equal(f.sent.length, 2);
    runner.lock();
});

test('an unaffordable first ERC20 payment leaves the budget available to the next address', async t => {
    const f = await unattended(t, 3);
    const other = f.receipt(4);
    f.rosters.push([f.manual, f.item, other]);
    const original = f.evmNode.inspect.bind(f.evmNode);
    f.evmNode.inspect = async context => {
        const snapshot = await original(context);
        if (context.item.ref === f.item.ref) snapshot.maxFeePerGas = '3000000000';
        return snapshot;
    };
    const account = async () => (await f.store.auto.read(f.wallet.summary.id, f.secrets)).accounts[f.scope.id]!;
    await f.enable();
    await f.runner.tick(f.wallet);
    const skipped = await account();
    assert.match(skipped.message, /累计补费上限/);
    assert.equal(skipped.failures, 0);
    assert.equal(skipped.usage.cost, '0');
    assert.equal(skipped.work, null);
    assert.equal(f.log.signatures, 0);
    f.advance();
    await f.runner.tick(f.wallet);
    const paid = await account();
    assert.equal(paid.work?.ref, other.ref, paid.message);
    assert.equal(paid.work?.step, 'fund');
    assert.equal(f.log.signatures, 1);
    assert.equal(paid.usage.funding, f.policy.maxFunding);
    f.session.lock();
});

test('a settled ERC20 fee payment waits across restarts while the next order transfers without charging the first order twice', async t => {
    const f = await unattended(t, 3);
    const { store, secrets, wallet, scope, policy } = f;
    const account = async () => (await store.auto.read(wallet.summary.id, secrets)).accounts[scope.id]!;
    policy.dailyAmount = String(2n * BigInt(policy.maxAmount));
    policy.dailyCost = String(2n * BigInt(policy.maxCost));
    policy.dailyFunding = String(2n * BigInt(policy.maxFunding));
    policy.allowTopUp = true;
    await f.enable();
    await f.runner.tick(wallet);
    const initial = (await account()).work!;
    assert.equal(initial.step, 'fund');
    const other = f.receipt(4);
    f.rosters.push([f.manual, f.item, other]);
    const original = f.evmNode.inspect.bind(f.evmNode);
    let expensive = true;
    f.evmNode.inspect = async context => {
        const snapshot = await original(context);
        if (context.item.ref !== f.manual.ref) {
            snapshot.sourceWei = '180000000000000';
            snapshot.feeNonce++;
            if (context.item.ref === f.item.ref && expensive) snapshot.maxFeePerGas = '2100000000';
        }
        return snapshot;
    };
    f.advance();
    await f.runner.tick(wallet);
    const waiting = await account();
    assert.equal(waiting.failures, 0);
    assert.equal(waiting.work, null);
    assert.equal(waiting.waiting?.[0]?.previous, initial.pending);
    assert.equal(f.log.signatures, 1);
    assert.deepEqual([...store.automaticReceipts(wallet, scope)].map(row => row.ref), [other.ref]);
    const migration = await store.exportMigration(wallet, secrets);
    f.advance();
    await f.runner.tick(wallet);
    assert.ok(f.runner.active, (await account()).message);
    assert.equal((await account()).work?.ref, other.ref, (await account()).message);
    assert.equal((await account()).work?.step, 'token');
    assert.equal(f.log.signatures, 2);
    f.advance();
    await f.runner.tick(wallet);
    f.session.suspend();
    const restored = f.create();
    assert.ok(await restored.session.resume());
    expensive = false;
    await restored.session.tick();
    const resumed = await account();
    assert.equal(resumed.work?.ref, initial.ref);
    assert.equal(resumed.work?.step, 'token');
    assert.equal(resumed.work?.previous, initial.pending);
    assert.equal(resumed.usage.funding, policy.dailyFunding);
    assert.equal(resumed.usage.amount, policy.dailyAmount);
    assert.equal(resumed.failures, 0);
    assert.equal(f.log.signatures, 3);
    restored.session.lock();
    const fresh = new SyncStore(':memory:');
    t.after(() => fresh.close());
    await fresh.importMigration(wallet, migration, secrets);
    assert.deepEqual((await fresh.auto.read(wallet.summary.id, secrets)).accounts[scope.id]?.waiting, waiting.waiting);
});

test('unattended TRC20 waits for resources, creates the address, delegates and recovers both resources without a TRX top-up', async t => {
    const f = await unattended(t, 4);
    const { policy, scope, wallet, runner, trx } = f;
    assert.ok(trx);
    activateMainnet(scope, { auto: true, fund: true, delegate: true, bandwidth: true });
    Object.assign(policy, { maxCost: '3000000', dailyCost: '3000000', maxFunding: '0', dailyFunding: '0',
        allowCreate: true, maxDelegate: '10000000000', maxBandwidth: '10000000000', waitForResources: true });
    trx.source = { active: false, energy: 0, bandwidth: 0, freeBandwidth: 0, sun: '0' };
    trx.totalNetLimit = '10000000000';
    trx.totalNetWeight = '10000000';
    trx.delegatableBandwidthSun = '1000000';
    trx.delegatedBandwidthSun = '0';
    const sent: TronTx[] = [];
    const broadcast = f.tronNode.broadcast;
    f.tronNode.broadcast = async (signed, expires, beforeSend, intent, automatic) => {
        await broadcast(signed, expires, beforeSend, intent, automatic);
        f.state.fee = intent.cost;
        sent.push(intent.tx);
    };
    const tick = async () => {
        t.mock.timers.tick(policy.intervalMinutes * 60000 + 1);
        trx.block.timestamp = Date.now() - 50000;
        await runner.tick(wallet);
        const account = (await f.store.auto.read(wallet.summary.id, f.secrets)).accounts[scope.id]!;
        assert.ok(runner.active, account.message);
        assert.equal(account.failures, 0, account.message);
        return account;
    };
    const step = async (name: TronTx['step']) => {
        const account = await tick();
        assert.equal(account.work?.step, name, account.message);
        assert.equal(sent.at(-1)?.step, name);
        return sent.at(-1)!.units;
    };

    await f.enable();
    for (let n = 0; n < 4; n++) {
        const waiting = await tick();
        assert.equal(waiting.work, null);
        assert.equal(waiting.usage.cost, '0');
        assert.equal(waiting.usage.amount, '0');
    }
    assert.equal(f.log.signatures, 0);
    trx.delegatableSun = '1800000000';
    assert.equal(await step('create'), '0');
    trx.source.active = true;
    trx.delegatableSun = '0';
    const paused = await tick();
    assert.equal(paused.waiting?.[0]?.ref, f.item.ref);
    assert.equal(paused.usage.cost, policy.maxCost);
    assert.equal(f.log.signatures, 1);

    trx.delegatableSun = '1800000000';
    trx.delegatedSun = await step('delegate');
    assert.equal(trx.delegatedSun, '1800000000');
    f.state.unmined = f.sent.at(-1)!;
    assert.equal((await tick()).work?.step, 'delegate');
    assert.equal(f.log.signatures, 2);
    f.state.unmined = '';
    trx.source.energy = 72000;
    trx.delegatedBandwidthSun = await step('delegateBandwidth');
    assert.equal(trx.delegatedBandwidthSun, '1000000');
    trx.source.bandwidth = 1000;
    assert.equal(await step('token'), policy.maxAmount);
    assert.equal(sent.at(-1)?.to, policy.target);
    trx.tokenUnits = '0';
    assert.equal(await step('reclaimBandwidth'), trx.delegatedBandwidthSun);
    trx.delegatedBandwidthSun = '0';
    trx.source.bandwidth = 0;
    assert.equal(await step('reclaim'), trx.delegatedSun);
    trx.delegatedSun = '0';
    trx.source.energy = 0;
    const finished = await tick();
    assert.equal(finished.work, null);
    assert.equal(finished.waiting?.length, 0);
    assert.equal(finished.usage.amount, policy.maxAmount);
    assert.equal(finished.usage.cost, policy.maxCost);
    assert.equal(finished.usage.funding, '0');
    await tick();
    assert.deepEqual(sent.map(tx => tx.step), ['create', 'delegate', 'delegateBandwidth', 'token', 'reclaimBandwidth', 'reclaim']);
    assert.equal(f.log.signatures, 6);
    f.session.lock();
});

test('mainnet update checks skip legacy test devices before opening secure storage', async t => {
    const f = await setup(t, 2);
    const available = t.mock.method(f.secrets, 'available');
    const unseal = t.mock.method(f.secrets, 'unseal');
    const main = await f.store.updateDevices(f.secrets, f.signal.signal, 'mainnet').next();
    assert.equal(main.done, true);
    assert.equal(available.mock.callCount(), 0);
    assert.equal(unseal.mock.callCount(), 0);
    const testnet = await f.store.updateDevices(f.secrets, f.signal.signal, 'testnet').next();
    assert.equal(testnet.value?.origin, f.scope.origin);
    assert.equal(unseal.mock.callCount(), 1);
});

test('the update device stays bound to its sealed scope without trusting an edited profile or a forgotten site', async t => {
    const f = await setup(t, 2, true);
    const devices = () => f.store.updateDevices(f.secrets, f.signal.signal, 'mainnet').next();
    const { sealed } = f.store.load(f.wallet, f.scope.id);
    assert.equal((await devices()).value?.origin, f.scope.origin);
    f.store.remove(f.wallet, f.scope.id);
    assert.equal((await devices()).done, true);
    const origin = 'https://wrong.example.test';
    const scope = { ...f.scope, origin, id: scopeId(f.wallet, origin, f.scope.binding, false) };
    const store = new SyncStore(':memory:');
    t.after(() => store.close());
    store.register(f.wallet, scope, sealed, []);
    await assert.rejects(store.updateDevices(f.secrets, f.signal.signal).next());
});

test('updating reconciles a pending top-up without signing another step and preserves unattended approval and budget', async t => {
    const f = await unattended(t, 4);
    await f.enable();
    const devices = [];
    for await (const device of f.store.updateDevices(f.secrets, f.signal.signal)) devices.push(device);
    assert.equal(devices.length, 1);
    assert.equal(devices[0]?.origin, f.scope.origin);
    assert.equal(f.store.waitingForSettlement(), false);
    f.runner.setUpdating(true);
    await f.runner.tick(f.wallet);
    assert.equal(f.log.signatures, 0);
    f.runner.setUpdating(false);
    await f.runner.tick(f.wallet);
    assert.equal(f.log.signatures, 1);
    assert.ok(f.runner.unsettled && f.store.waitingForSettlement());
    f.runner.setUpdating(true);
    f.state.confirmations = 1;
    await f.runner.tick(f.wallet);
    assert.ok(f.runner.unsettled);
    f.state.confirmations = 30;
    t.mock.timers.tick(30000);
    await f.runner.tick(f.wallet);
    assert.equal(f.runner.unsettled, false);
    assert.equal(f.store.waitingForSettlement(), false);
    assert.equal(f.log.signatures, 1);
    f.session.suspend();
    f.trx!.source.sun = '7200000';
    const { session } = f.create();
    assert.ok(await session.resume());
    await session.tick();
    assert.equal(f.log.signatures, 2);
    const account = (await f.store.auto.read(f.wallet.summary.id, f.secrets)).accounts[f.scope.id]!;
    assert.equal(account.work?.step, 'token');
    assert.equal(account.usage.funding, f.policy.maxFunding);
    session.lock();
});

test('unavailable login startup, tampered policy or revoked local approval cannot silently start a signer', async t => {
    const f = await unattended(t);
    f.log.denyStartup = true;
    await assert.rejects(f.enable());
    assert.equal(f.runner.recoverable, false);
    f.log.denyStartup = false;
    await f.enable();
    f.runner.stop({ kind: 'autoStop', level: 'scope', id: f.scope.id });
    assert.equal(f.runner.recoverable, false);
    await f.enable();
    f.session.suspend();
    const pointer = Number(f.store.auto.credential(f.scope.id).toString());
    const record = JSON.parse(f.vault[pointer]!);
    record.policy.target = f.item.address;
    f.vault[pointer] = JSON.stringify(record);
    assert.equal(await f.create().session.resume(), false);
    assert.equal(f.runner.recoverable, false);
    assert.equal(f.log.signatures, 0);
});

test('opening the on-disk journal after exit requires the original OS vault and does not revive a stopped grant', async t => {
    const dir = mkdtempSync(join(tmpdir(), 'wallet-sleep-'));
    const path = join(dir, 'wallet.sqlite');
    const f = await unattended(t, 2, path);
    t.after(() => rmSync(dir, { recursive: true, force: true }));
    await f.enable();
    f.session.suspend();
    f.close();
    const store = new SyncStore(path);
    try {
        let available = false;
        const secrets = { ...f.secrets, async available() { return available; } };
        const sync = new WalletSync(store, secrets, async () => undefined, async () => { throw new Error('offline'); });
        const runner = new AutoRunner(store, secrets, sync, {
            async startup() {}, async approve() { return false; }, grant: autoGrant, sign: autoSign,
            async exportPath() { return undefined; }, alert() {},
        });
        await assert.rejects(runner.restore(), /密钥库/);
        assert.equal(runner.active, false);
        assert.ok(runner.recoverable);
        available = true;
        const publicWallet = await runner.restore();
        assert.deepEqual(publicWallet, f.wallet);
        assert.ok(runner.unattended);
        available = false;
        await runner.tick(publicWallet!);
        assert.ok(runner.recoverable);
        runner.lock();
        available = true;
        assert.equal(await runner.restore(), undefined);
    } finally { store.close(); }
});

test('native pause revokes a recovered policy without exposing autoStop or the wallet to locked IPC', async t => {
    const f = await unattended(t);
    await f.enable();
    f.session.suspend();
    const { session, runner } = f.create();
    assert.ok(await session.resume());
    assert.equal((await session.request({ kind: 'autoStop', level: 'all', id: '' })).kind, 'guarded');
    assert.ok(runner.active && runner.recoverable);
    session.pauseAutomation();
    assert.deepEqual(await session.request({ kind: 'sources' }),
        { kind: 'guarded', unattended: false, running: false, cleanupOnly: false, needsBackup: true });
    assert.equal(mainnetGrant(f.scope), null);
    assert.equal(runner.recoverable, false);
    assert.equal(await f.create().session.resume(), false);
    assert.deepEqual(f.log.starts, [true, false]);
    await session.tick();
    assert.equal(f.log.signatures, 0);
});

test('native pause cancels login even while the OS vault is opening', async t => {
    const f = await unattended(t);
    await f.enable();
    f.session.suspend();
    const { session, runner } = f.create();
    const unseal = f.secrets.unseal;
    f.secrets.unseal = async value => {
        session.pauseAutomation();
        return unseal(value);
    };
    await assert.rejects(session.resume(), { name: 'AbortError' });
    assert.equal(session.hasWallet, false);
    assert.equal(runner.active, false);
    assert.equal(runner.recoverable, false);
    assert.equal(f.log.signatures, 0);
});

test('a storage failure during native pause still stops live signing and permits a retry', async t => {
    const f = await unattended(t);
    await f.enable();
    f.session.suspend();
    const { session, runner } = f.create();
    assert.ok(await session.resume());
    const forget = t.mock.method(f.store.auto, 'forget', () => { throw new Error('read-only'); });
    assert.throws(() => session.pauseAutomation(), /read-only/);
    assert.ok(session.viewLocked && runner.recoverable && !runner.active);
    await session.tick();
    assert.equal(f.log.signatures, 0);
    forget.mock.restore();
    session.pauseAutomation();
    assert.ok(session.viewLocked && !runner.recoverable);
});

test('manual lock during asynchronous OS key retrieval cancels login and erases the saved grant', async t => {
    const f = await unattended(t);
    await f.enable();
    f.session.suspend();
    const { session, runner } = f.create();
    const unseal = f.secrets.unseal;
    f.secrets.unseal = async value => {
        await session.request({ kind: 'lock' });
        return unseal(value);
    };
    await assert.rejects(session.resume(), { name: 'AbortError' });
    assert.equal(runner.active, false);
    assert.equal(runner.recoverable, false);
    assert.equal(f.log.signatures, 0);
});

test('emergency pause after the readiness check blocks signing and leaves the approved task available for owner resume', async t => {
    const f = await unattended(t);
    await f.enable();
    f.state.pauseOnProof = true;
    await f.runner.tick(f.wallet);
    assert.equal(f.state.device, 'paused');
    assert.equal(f.log.signatures, 0);
    assert.ok(f.runner.unattended && f.runner.recoverable);
    f.state.pauseOnProof = false;
    f.state.device = 'ready';
    f.advance();
    await f.runner.tick(f.wallet);
    assert.equal(f.log.signatures, 1);
    f.runner.lock();
});

test('pairing again with the same custody identity and scope revokes the previous unattended login', async t => {
    const f = await unattended(t);
    await f.enable();
    f.session.suspend();
    const { sealed } = f.store.load(f.wallet, f.scope.id);
    const paired = JSON.parse(await f.secrets.unseal(sealed!));
    const replacement = await f.secrets.seal(JSON.stringify({ ...paired, token: hash('replacement') }));
    f.store.register(f.wallet, f.scope, replacement, []);
    assert.equal(await f.create().session.resume(), false);
    assert.equal(f.runner.recoverable, false);
});

for (const [coin, name] of ['BTC', 'LTC', 'ETH', 'ERC20', 'TRC20'].entries()) {
    test('paired ' + name + ' automatically sweeps only the top-up after a manual underpayment transfer', async t => {
        const f = await setup(t, coin, true);
        const { manual, store, scope, wallet, signal, policy, engine } = f;
        Object.assign(manual, { version: 2, status: 'confirmed', credited: false });
        const update = (row: Item) => {
            f.receipts.set(row.ref, row);
            store.commit(scope.id, [row, f.item], { reset: true, more: false, cursor: hash(scope.id) });
        };
        update(manual);
        const original = await f.trial();
        const supplement = f.receipt(manual.index, 2);
        const cumulative = { ...supplement, version: 3, evidence: [...manual.evidence, ...supplement.evidence] };
        update(cumulative);
        assert.deepEqual(store.snapshot(wallet, scope, [manual.ref]), [cumulative]);
        const expected = { ...cumulative, evidence: supplement.evidence };
        assert.deepEqual(store.selected(wallet, scope, [manual.ref]), [expected]);
        assert.deepEqual([...store.automaticReceipts(wallet, scope)].find(i => i.ref === manual.ref), expected);
        assert.equal(await f.verify(), original);
        const plan = await engine.prepare(wallet, policy, manual.ref, null, signal.signal);
        await plan.confirm(await f.authorize(), () => {});
        assert.equal((await engine.observe(wallet, policy, manual.ref, plan.quote.id, signal.signal)).state, 'confirmed');
        assert.deepEqual(store.history(wallet, scope, manual.address).consumed, cumulative.evidence);
        assert.equal([...store.automaticReceipts(wallet, scope)].some(i => i.ref === manual.ref), false);
        await assert.rejects(f.trial(), /占用/);
        assert.equal(new Set(f.sent).size, 2);
        const reports = new Map<string, string>();
        const flush = () => reportSweeps(store, wallet, f.secrets, async request => {
            const body = JSON.parse(request.body);
            assert.equal(body.address, manual.address);
            reports.set(body.tx_hash, body.amount_units);
            return { status: 200, json: '{"recorded":true}' };
        }, signal.signal);
        assert.equal(await flush(), 2);
        assert.equal(await flush(), 0);
        const [first, second] = f.sent.map(id => id.replace(/^0x/, ''));
        assert.ok(first && second && reports.has(first));
        assert.equal(reports.get(second), plan.quote.units);
        assert.ok(BigInt(reports.get(first)!) > BigInt(plan.quote.units));
    });
}

for (const mainnet of [false, true]) for (const [coin, name] of ['BTC', 'LTC', 'ETH', 'ERC20', 'TRC20'].entries()) {
    test((mainnet ? 'Mainnet ' : 'Testnet ') + name + ' verifies a manual transfer, signs with its branch and reconciles each step', async t => {
        const f = await setup(t, coin, mainnet);
        assert.equal(await f.verify(), null);
        const manual = await f.trial();
        const manualChecks = f.state.manual;
        assert.ok(manualChecks > 0);
        assert.equal(f.sent.length, 1);
        assert.equal(await f.verify(), manual);
        assert.ok(f.state.automatic > 0);
        await assert.rejects(f.engine.observe(f.wallet, f.policy, f.manual.ref, manual, f.signal.signal));
        const sign = await f.authorize();
        const plan = await f.prepare();
        if (mainnet) {
            assert.equal(f.manual.merchant_id, '7');
            assert.equal(plan.quote.merchant_id, '8');
            assert.equal(plan.quote.assignment_id, '32');
        }
        assert.equal(plan.quote.step, ['btc', 'ltc', 'eth', 'fund', 'fund'][coin]);
        assert.ok(!f.engine.has(f.wallet, f.policy, plan.quote.id));
        assert.equal(f.state.signed, 0);
        await plan.confirm(sign, () => {});
        assert.equal(f.state.signed, 1);
        assert.equal(f.sent.length, 2);
        assert.ok(f.engine.has(f.wallet, f.policy, plan.quote.id));
        await assert.rejects(plan.confirm(sign, () => {}));
        f.state.pending = true;
        const pending = await f.observe(plan.quote.id);
        assert.equal(pending.state, 'pending');
        assert.equal(pending.next, null);
        await assert.rejects(f.prepare(plan.quote.id));
        f.state.pending = false;
        const confirmed = await f.observe(plan.quote.id);
        assert.equal(confirmed.state, 'confirmed');
        assert.equal(confirmed.txid, f.sent[1]);
        if (coin > 2) {
            assert.equal(confirmed.next, 'next');
            if (f.eth) f.eth.sourceWei = plan.quote.units;
            if (f.trx) f.trx.source.sun = plan.quote.units;
            const transfer = await f.prepare(plan.quote.id);
            assert.equal(transfer.quote.step, 'token');
            assert.equal(transfer.quote.units, '100000000');
            await transfer.confirm(sign, () => {});
            const tokenFee = coin === 3 ? '160000000000000' : '6000000';
            f.state.fee = tokenFee;
            const token = await f.observe(transfer.quote.id);
            assert.equal(token.next, 'cleanup');
            if (f.eth) {
                f.eth.tokenUnits = '0';
                f.eth.sourceWei = '20000000000000';
                f.eth.sourceNonce++;
                f.eth.gasLimit = 21000;
                await assert.rejects(f.prepare(transfer.quote.id), UneconomicRefund);
            }
            if (f.trx) {
                f.trx.tokenUnits = '0';
                f.trx.source.sun = '1200000';
                const refund = await f.prepare(transfer.quote.id);
                assert.equal(refund.quote.step, 'refund');
                assert.equal(refund.quote.units, '1200000');
                await refund.confirm(sign, () => {});
                assert.equal((await f.observe(refund.quote.id)).next, null);
            }
            assert.equal(f.state.signed, coin === 3 ? 2 : 3);
        } else assert.equal(confirmed.next, null);
        assert.equal(await f.verify(), manual);
        await assert.rejects(f.prepare());
        assert.equal(f.state.manual, manualChecks, 'all automatic checks must use automatic=1, including fee account checks');
        if (mainnet) {
            const { store, sync, secrets, wallet, policy } = f;
            store.remove(wallet, f.scope.id);
            const options = { id: manual, nodeUrl: policy.nodeUrl };
            const deny = async () => { throw new Error('Read-only lookup attempted approval'); };
            const result = coin < 2
                ? await new ManualSweeps(store, secrets, sync, deny, deny, () => f.signedUtxo)
                    .execute(wallet, Buffer.alloc(0), { kind: 'checkSweep', ...options })
                : coin === 4
                    ? await new TronSweeps(store, secrets, sync, deny, deny, () => f.tronNode)
                        .execute(wallet, Buffer.alloc(0), { kind: 'tronCheck', ...options })
                    : await new EvmSweeps(store, secrets, sync, deny, deny, () => f.evmNode)
                        .execute(wallet, Buffer.alloc(0), { kind: 'evmCheck', ...options });
            assert.ok('records' in result && result.records.some(row => row.id === manual && row.state === 'confirmed'));
            assert.ok(result.records.some(row => row.id === manual && row.merchant_id === '7' && row.assignment_id === '31'));
            assert.equal(f.state.manual, manualChecks);
        }
    });
}

for (const [coin, name] of ['BTC', 'LTC', 'ETH', 'ERC20', 'TRC20'].entries()) {
    test('Mainnet ' + name + ' never downgrades to a manual check after the server revokes automatic permission', async t => {
        const f = await setup(t, coin, true);
        await f.trial();
        const manualChecks = f.state.manual;
        const plan = await f.prepare();
        f.state.beforeSend = () => { f.state.allowed = false; };
        await assert.rejects(plan.confirm(await f.authorize(), () => {}), AutomaticBlocked);
        assert.equal(f.sent.length, 1);
        assert.equal(f.state.signed, 1);
        assert.equal(f.engine.has(f.wallet, f.policy, plan.quote.id), true);
        assert.equal(f.state.manual, manualChecks);
    });
}


test('continuous mainnet collection shares a channel budget across new merchants and resets it on the next UTC day', async t => {
    const now = Date.UTC(2026, 11, 21, 12);
    t.mock.timers.enable({ apis: ['Date'], now });
    t.mock.method(performance, 'now', () => Date.now() - now);
    const f = await setup(t, 2, true);
    const { store, sync, wallet, scope, secrets, manual, item, policy, backup, password, passphrase } = f;
    let approvals = 0;
    const signed: string[] = [];
    const runner = new AutoRunner(store, secrets, sync, {
        async approve() { approvals++; return true; },
        grant: autoGrant,
        async sign(input) {
            const req = input.request;
            assert.ok('kind' in req && req.kind === 'evm');
            assert.equal(req.intent.target, policy.target);
            signed.push(req.intent.item.merchant_id!);
            return autoSign(input);
        },
        async exportPath() { return undefined; },
        alert() {},
    }, f.engine);
    t.after(() => runner.lock());
    await f.trial();
    f.rosters.push([manual]);
    const trial = await runner.execute(wallet, backup, { kind: 'autoTrial', id: scope.id,
        settings: { ...settingsOf(policy), durationMinutes: 'continuous' } });
    assert.ok(trial.kind === 'autoTrial' && trial.trial.verified && trial.trial.count === 0);
    assert.equal(trial.trial.policy.expires, null);
    await runner.execute(wallet, backup, { kind: 'autoEnable', id: trial.trial.id, target: policy.target, password, passphrase });
    f.rosters.push([manual, item]);
    await runner.tick(wallet);
    assert.deepEqual(signed, ['8']);
    t.mock.timers.tick(180001);
    await runner.tick(wallet);
    const third = { ...item, ref: hash('third'), request_ref: hash('third request'), index: 4, merchant_id: '9',
        evidence: [{ ...item.evidence[0]!, tx_hash: hash('third incoming') }],
        assignment_id: '33', address: derivePublicAddress(wallet.branches[2]!, 4) };
    f.rosters.push([third]);
    t.mock.timers.tick(180001);
    await runner.tick(wallet);
    const status = await runner.execute(wallet, backup, { kind: 'autoStatus' });
    assert.ok(status.kind === 'autoStatus' && status.rows.length === 1 && status.rows[0]?.enabled);
    assert.equal(status.rows[0].usedAmount, policy.dailyAmount);
    assert.equal(status.rows[0].expires, null);
    assert.match(status.rows[0].message, /预算/);
    assert.deepEqual(signed, ['8']);
    t.mock.timers.setTime(Date.UTC(2026, 11, 22) - 1);
    const before = await runner.execute(wallet, backup, { kind: 'autoStatus' });
    assert.ok(before.kind === 'autoStatus' && before.rows[0]?.enabled);
    assert.equal(before.rows[0].usedAmount, policy.dailyAmount);
    t.mock.timers.tick(1);
    const reset = await runner.execute(wallet, backup, { kind: 'autoStatus' });
    assert.ok(reset.kind === 'autoStatus' && reset.rows[0]?.enabled);
    assert.equal(reset.rows[0].usedAmount, '0');
    assert.equal(reset.rows[0].usedCost, '0');
    t.mock.timers.tick(12 * 3600000 + 1);
    await runner.tick(wallet);
    assert.deepEqual(signed, ['8', '9']);
    const resumed = await runner.execute(wallet, backup, { kind: 'autoStatus' });
    assert.ok(resumed.kind === 'autoStatus' && resumed.rows[0]?.enabled);
    assert.equal(resumed.rows[0].usedAmount, policy.dailyAmount);
    assert.equal(resumed.rows[0].usedCost, policy.dailyCost);
    assert.equal(approvals, 1);
    runner.stop({ kind: 'autoStop', level: 'scope', id: scope.id });
    const stopped = await runner.execute(wallet, backup, { kind: 'autoStatus' });
    assert.ok(stopped.kind === 'autoStatus' && stopped.rows[0] && !stopped.rows[0].enabled);
    assert.equal(stopped.rows[0].expires, 0);
    t.mock.timers.tick(24 * 3600000);
    await runner.tick(wallet);
    assert.deepEqual(signed, ['8', '9']);
});

test('platform channel batches cannot combine merchants or separate assignments of the same merchant', async t => {
    const f = await setup(t, 0, true);
    const { store, sync, wallet, scope, secrets, manual, item, policy, backup } = f;
    const sweep = new ManualSweeps(store, secrets, sync, async () => true, signRequest, () => f.signedUtxo);
    const plan = () => sweep.execute(wallet, backup, { kind: 'planSweep', id: scope.id, refs: [manual.ref, item.ref],
        maxRate: '10', maxFee: '1000', target: policy.target, nodeUrl: policy.nodeUrl });
    await assert.rejects(plan(), /同一订单商户/);
    const changed = { ...manual, ref: hash('other receipt'), index: 4, address: derivePublicAddress(wallet.branches[0]!, 4),
        request_ref: hash('other request'), assignment_id: '33' };
    store.commit(scope.id, [changed]);
    await assert.rejects(sweep.execute(wallet, backup, { kind: 'planSweep', id: scope.id, refs: [manual.ref, changed.ref],
        maxRate: '10', maxFee: '1000', target: policy.target, nodeUrl: policy.nodeUrl }), /同一次渠道分配/);
    assert.equal(f.state.manual, 0);
    assert.equal(f.sent.length, 0);
});

test('a changed assignment before or after signing prevents publication without dropping the whole channel', async t => {
    const f = await setup(t, 2, true);
    const sign = await f.authorize();
    const plan = await f.prepare();
    f.item.merchant_id = '99';
    await assert.rejects(plan.confirm(sign, () => {}));
    assert.equal(f.state.signed, 0);
    f.item.merchant_id = '8';
    const next = await f.prepare();
    await assert.rejects(next.confirm(async request => {
        const result = await sign(request);
        f.item.assignment_id = '99';
        return result;
    }, () => {}));
    assert.equal(f.state.signed, 1);
    assert.equal(f.sent.length, 0);
    assert.deepEqual(f.store.sources(f.wallet), [f.scope]);
});

test('reassignment does not free a signed address or reuse the former merchant assignment as a manual trial', async t => {
    const f = await setup(t, 2, true);
    await f.trial();
    const reassigned = { ...f.manual, ref: hash('reassigned'), assignment_id: '101', version: 2 };
    f.store.commit(f.scope.id, [f.item, reassigned], { reset: true, more: false, cursor: hash('reset') });
    assert.equal(f.store.page(f.wallet, f.scope, 0).rows[0]!.reserved, true);
    assert.deepEqual([...f.store.automaticReceipts(f.wallet, f.scope)], [f.item]);
    assert.equal(await f.verify(), null);
});

test('testnet merchants on the same system channel cannot share a manual transfer or another receipt', async t => {
    const f = await setup(t, 3);
    const manualId = await f.trial();
    const binding = { ...f.scope.binding, merchant_id: '8' };
    const scope = { ...f.scope, id: scopeId(f.wallet, f.scope.origin, binding, false), binding };
    const other = makePolicy(f.wallet, scope, settingsOf(f.policy));
    await f.pair(other);
    assert.equal(await f.engine.verifyManual(f.wallet, other, f.signal.signal), null);
    assert.equal(await f.verify(), manualId);
    const plan = await f.prepare();
    await plan.confirm(await f.authorize(), () => {});
    await assert.rejects(f.engine.observe(f.wallet, other, f.item.ref, plan.quote.id, f.signal.signal));
    await assert.rejects(f.engine.prepare(f.wallet, other, f.item.ref, plan.quote.id, f.signal.signal));
    const revised = makePolicy(f.wallet, f.scope, { ...settingsOf(f.policy), intervalMinutes: 7 });
    await assert.rejects(f.engine.observe(f.wallet, revised, f.item.ref, plan.quote.id, f.signal.signal));
    const replacement = { ...binding, owner: 'user:53' };
    await f.pair(makePolicy(f.wallet, { ...scope, binding: replacement,
        id: scopeId(f.wallet, scope.origin, replacement, false) }, settingsOf(other)));
    await assert.rejects(f.prepare(), /保管方/);
    assert.equal(f.state.signed, 1);
});

test('rejected automatic permission, insufficient confirmations and an aborted run cannot spend a UTXO', async t => {
    const f = await setup(t, 0);
    await f.trial();
    f.state.confirmations = 8;
    assert.equal(await f.verify(), null);
    f.state.confirmations = 20;
    f.state.allowed = false;
    await assert.rejects(f.verify(), /拒绝/);
    f.state.allowed = true;
    f.state.incoming = 8;
    await assert.rejects(f.prepare(), /确认/);
    f.state.incoming = 20;
    const plan = await f.prepare();
    f.signal.abort();
    await assert.rejects(plan.confirm(await f.authorize(), () => {}));
    assert.equal(f.sent.length, 1);
    assert.equal(f.state.signed, 0);
    assert.equal(f.engine.has(f.wallet, f.policy, plan.quote.id), false);
});

for (const [coin, name] of [[1, 'LTC'], [3, 'Sepolia'], [4, 'Shasta']] as const) {
    test(name + ' blocks POST on a last-moment automatic revocation and keeps the signed checkpoint', async t => {
        const f = await setup(t, coin);
        await f.trial();
        const plan = await f.prepare();
        f.state.beforeSend = () => { f.state.allowed = false; };
        await assert.rejects(plan.confirm(await f.authorize(), () => {}));
        assert.equal(f.sent.length, 1);
        assert.equal(f.state.signed, 1);
        assert.equal(f.engine.has(f.wallet, f.policy, plan.quote.id), true);
        f.state.pending = true;
        assert.equal((await f.observe(plan.quote.id)).state, 'pending');
        await assert.rejects(f.prepare(), /未决/);
    });
}

test('an automatic EVM stop during signing invalidates the preview and archives no unsigned work', async t => {
    const f = await setup(t, 2);
    await f.trial();
    const plan = await f.prepare();
    const sign = await f.authorize();
    await assert.rejects(plan.confirm(async req => {
        const signed = await sign(req);
        f.signal.abort();
        return signed;
    }, () => {}));
    assert.equal(f.state.signed, 1);
    assert.equal(f.sent.length, 1);
    assert.ok(!f.engine.has(f.wallet, f.policy, plan.quote.id));
});

for (const mainnet of [false, true]) test((mainnet ? 'Mainnet' : 'Testnet') +
    ' runner requires explicit enable, rechecks original hash on restart and never double-funds after timeout', async t => {
    const f = await setup(t, 4, mainnet);
    const { wallet, store, sync, secrets, engine, policy, backup, password, passphrase } = f;
    const enable = async (runner: AutoRunner) => {
        const settings = settingsOf(policy);
        if (mainnet) settings.durationMinutes = 'continuous';
        const trial = await runner.execute(wallet, backup, { kind: 'autoTrial', id: f.scope.id, settings });
        assert.ok(trial.kind === 'autoTrial' && trial.trial.verified);
        assert.equal(runner.active, false);
        await runner.execute(wallet, backup, { kind: 'autoEnable', id: trial.trial.id, target: policy.target, password, passphrase });
        assert.equal(runner.active, true);
    };
    const steps: string[] = [];
    const create = () => new AutoRunner(store, secrets, sync, {
        async approve() { return true; },
        grant: autoGrant,
        async sign(input) {
            const req = input.request;
            assert.ok('kind' in req && req.kind === 'tron');
            steps.push(req.intent.tx.step);
            return autoSign(input);
        },
        async exportPath() { return undefined; },
        alert() {},
    }, engine);
    const runner = create();
    await f.trial();
    await runner.tick(wallet);
    assert.equal(f.sent.length, 1);
    await enable(runner);
    assert.equal(f.sent.length, 1);
    f.state.timeout = true;
    await runner.tick(wallet);
    assert.deepEqual(steps, ['fund']);
    assert.equal(f.sent.length, 2);
    runner.lock();
    clearMainnet();
    const restored = create();
    await restored.tick(wallet);
    assert.equal(restored.active, false);
    f.state.timeout = false;
    f.trx!.source.sun = '7200000';
    if (mainnet) {
        const migration = await store.exportMigration(wallet, secrets);
        const destination = new SyncStore(':memory:');
        t.after(() => destination.close());
        const review = destination.inspectMigration(wallet, migration);
        assert.equal(review.pending, 1);
        assert.ok(review.targets.some(row => row.automatic && row.target === policy.target));
        await destination.importMigration(wallet, migration, secrets);
        const migrated = (await destination.auto.read(wallet.summary.id, secrets)).accounts[f.scope.id];
        assert.equal(migrated?.settings.durationMinutes, 'continuous');
        assert.ok(migrated?.work?.pending && destination.importedTransfer(migrated.work.pending));
        assert.throws(() => destination.load(wallet, f.scope.id), /重新授权/);
        await assert.rejects(enable(restored));
        activateMainnet(f.scope, { auto: true, fund: true, delegate: false });
    }
    await enable(restored);
    await restored.tick(wallet);
    assert.deepEqual(steps, ['fund', 'token']);
    assert.equal(f.sent.length, 3);
    restored.stop({ kind: 'autoStop', level: 'all', id: '' });
    assert.equal(restored.active, false);
    await restored.tick(wallet);
    assert.deepEqual(steps, ['fund', 'token']);
});

for (const cause of ['revoke', 'expire', 'server', 'clock drift']) {
    test('Mainnet runner immediately disarms on ' + cause + ' and never posts the funding transfer', async t => {
        const f = await setup(t, 3, true);
        const { wallet, store, sync, secrets, engine, policy, backup, password, passphrase } = f;
        await f.trial();
        const alerts: string[] = [];
        const runner = new AutoRunner(store, secrets, sync, {
            async approve() { return true; }, grant: autoGrant, sign: autoSign,
            async exportPath() { return undefined; }, alert: message => alerts.push(message),
        }, engine);
        const settings = settingsOf(policy);
        if (cause !== 'expire') settings.durationMinutes = 'continuous';
        const trial = await runner.execute(wallet, backup, { kind: 'autoTrial', id: f.scope.id, settings });
        assert.ok(trial.kind === 'autoTrial' && trial.trial.verified);
        await runner.execute(wallet, backup, { kind: 'autoEnable', id: trial.trial.id, target: policy.target, password, passphrase });
        assert.ok(runner.active);
        if (cause === 'server') f.state.beforeSend = () => { f.state.allowed = false; };
        else if (cause === 'expire') {
            const end = trial.trial.policy.expires;
            assert.ok(end !== null);
            t.mock.method(Date, 'now', () => end);
        } else if (cause === 'clock drift') {
            const altered = Date.now() + 30000;
            t.mock.method(Date, 'now', () => altered);
        } else clearMainnet(f.scope.id);
        await runner.tick(wallet);
        assert.equal(runner.active, false);
        assert.equal(f.sent.length, 1);
        assert.equal(alerts.length, 1);
        if (cause === 'server') {
            const account = (await store.auto.read(wallet.summary.id, secrets)).accounts[f.scope.id]!;
            assert.equal(account.usage.funding, policy.maxFunding);
            assert.ok(account.work?.pending && engine.has(wallet, policy, account.work.pending));
            assert.match(account.message, /广播前/);
        }
    });
}


test('Sepolia reconciles a manual successor only once it is confirmed, with no economical refund left', async t => {
    const f = await setup(t, 3);
    const { store, sync, secrets, wallet, backup, password, passphrase, policy, signal } = f;
    const { target, nodeUrl } = policy;
    const original = await f.trial();
    const fund = await f.prepare();
    await fund.confirm(await f.authorize(), () => {});
    const id = fund.quote.id;
    assert.equal(await f.resolve(id), null);
    await assert.rejects(f.resolve(original));
    await assert.rejects(f.engine.resolveManual(wallet, policy, f.manual.ref, id, signal.signal));
    const other = makePolicy(wallet, f.scope, { ...settingsOf(policy), intervalMinutes: 5 });
    await assert.rejects(f.engine.resolveManual(wallet, other, f.item.ref, id, signal.signal));
    f.eth!.sourceWei = fund.quote.units;
    const manual = new EvmSweeps(store, secrets, sync, async () => true, signEvm, () => f.evmNode);
    const plan = await manual.execute(wallet, backup, { kind: 'evmNext', id, nodeUrl });
    assert.ok(plan.kind === 'evmPreview' && plan.plan.step === 'token');
    await manual.execute(wallet, backup, { kind: 'evmConfirm', id: plan.plan.id, target, password, passphrase });
    f.state.unmined = f.sent.at(-1)!;
    await assert.rejects(f.resolve(id), /尚未完成/);
    f.state.unmined = '';
    f.state.fee = '160000000000000';
    f.eth!.tokenUnits = '0';
    f.eth!.sourceWei = '20000000000000';
    f.eth!.sourceNonce++;
    f.eth!.gasLimit = 21000;
    assert.equal(await f.resolve(id), 'transferred');
    assert.equal(f.sent.length, 3);
    assert.equal(f.state.signed, 1);
    assert.equal(store.evm.occupied(wallet.summary.id, f.scope, f.item.ref), true);
});

for (const transfer of [true, false]) {
    test('Shasta requires confirmed manual cleanup ' + (transfer ? 'after transfer' : 'after stopping before transfer'), async t => {
        const f = await setup(t, 4);
        const { store, secrets, sync, wallet, backup, password, passphrase, policy } = f;
        const { nodeUrl, target } = policy;
        await f.trial();
        const fund = await f.prepare();
        const id = fund.quote.id;
        await fund.confirm(await f.authorize(), () => {});
        assert.equal(await f.resolve(id), null);
        f.trx!.source.sun = fund.quote.units;
        const manual = new TronSweeps(store, secrets, sync, async () => true, signTron, () => f.tronNode);
        const step = async (prior: string, kind: 'tronCleanup' | 'tronNext') => {
            const p = await manual.execute(wallet, backup, { kind, nodeUrl, id: prior });
            assert.ok(p.kind === 'tronPreview' && p.plan.step === (kind === 'tronNext' ? 'token' : 'refund'));
            await manual.execute(wallet, backup, { kind: 'tronConfirm', id: p.plan.id, target, password, passphrase });
            return p.plan.id;
        };
        let prior = id;
        if (transfer) {
            prior = await step(id, 'tronNext');
            f.state.fee = '6000000';
            f.trx!.tokenUnits = '0';
            f.trx!.source.sun = '1200000';
            await assert.rejects(f.resolve(id), /可回收/);
        }
        await step(prior, 'tronCleanup');
        f.state.fee = '0';
        assert.equal(await f.resolve(id), transfer ? 'transferred' : 'closed');
        assert.equal(f.state.signed, 1);
        assert.equal(store.tron.occupied(wallet.summary.id, f.scope, f.item.ref), true);
        f.state.unmined = f.sent[1]!;
        await assert.rejects(f.resolve(id), /冲突/);
    });
}

test('confirmed failure and verified expiry close only the occupied automatic leg, with no replacement', async t => {
    const eth = await setup(t, 2);
    const transfer = await eth.prepare();
    await transfer.confirm(await eth.authorize(), () => {});
    eth.state.failed = eth.sent[0]!;
    eth.state.confirmations = 6;
    assert.equal(await eth.resolve(transfer.quote.id), null);
    eth.state.confirmations = 20;
    assert.equal(await eth.resolve(transfer.quote.id), 'closed');
    await assert.rejects(eth.prepare());
    const tron = await setup(t, 4);
    const fund = await tron.prepare();
    await fund.confirm(await tron.authorize(), () => {});
    tron.state.expired = tron.sent[0]!;
    await assert.rejects(tron.resolve(fund.quote.id));
    t.mock.timers.enable({ apis: ['Date'], now: Date.now() + 250000 });
    assert.equal(await tron.resolve(fund.quote.id), 'closed');
    assert.equal(tron.sent.length, 1);
    assert.equal(eth.sent.length, 1);
    assert.equal(tron.store.tron.occupied(tron.wallet.summary.id, tron.scope, tron.item.ref), true);
});
