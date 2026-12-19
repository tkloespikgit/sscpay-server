import { test, type TestContext } from 'node:test';
import assert from 'node:assert/strict';
import { Address, NETWORK, OutScript, RawTx, TEST_NETWORK, Transaction } from '@scure/btc-signer';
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
import { activateMainnet, clearMainnet, mainnetDepth, tronMainnetGenesis } from '../src/core/mainnet.js';
import { contracts } from '../src/core/payment-config.js';
import { custodian } from '../src/core/sweep-journal.js';
import { AutomaticBlocked } from '../src/core/sweep-errors.js';
import { signRequest } from '../src/core/sign-request.js';
import { deviceKey, hash, type Item, type Transport } from '../src/core/sync-protocol.js';
import { scopeId, SyncStore } from '../src/core/sync-store.js';
import { type SecretStorage, WalletSync } from '../src/core/sync.js';
import { shastaGenesis, type TronNode } from '../src/core/tron.js';
import { signTron } from '../src/core/tron-sign.js';
import { TronSweeps } from '../src/core/tron-sweeps.js';
import type { UtxoInput, UtxoNode } from '../src/core/utxo.js';
import { restoreBackup } from '../src/core/wallet.js';
import { fixture } from './auto-grant-fixture.js';

async function setup(t: TestContext, coin: number, mainnet = false) {
    if (mainnet) t.after(() => clearMainnet());
    const f = fixture(coin, mainnet);
    const { grant, key } = f;
    const { backup, password, passphrase } = grant;
    const wallet = await restoreBackup(Buffer.from(backup), password, passphrase);
    const { scope, target, nodeUrl } = grant.policy;
    const policy = makePolicy(wallet, scope, { ...settingsOf(grant.policy), confirmations: Math.max(9, mainnetDepth(scope.binding.network)) });
    const { binding } = scope;
    const store = new SyncStore(':memory:');
    t.after(() => store.close());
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
    function receipt(index: number): Item {
        const address = derivePublicAddress(branch, index);
        const units = policy.maxAmount;
        const reference = hash('receipt' + index);
        let tx_hash = hash('incoming' + index);
        if (utxo) {
            const params = mainnet ? (coin === 0 ? NETWORK : { ...NETWORK, pubKeyHash: 0x30 }) : TEST_NETWORK;
            const tx = Transaction.fromRaw(RawTx.encode({
                version: 2, segwitFlag: false, witnesses: undefined, lockTime: 0,
                inputs: [{ txid: Buffer.alloc(32, index), index: 1, finalScriptSig: Uint8Array.of(1), sequence: 0xffffffff }],
                outputs: [{ amount: BigInt(units), script: OutScript.encode(Address(params).decode(address)) }],
            }));
            tx_hash = tx.id;
            inputs.set(reference, { txid: tx.id, raw: tx.hex, vout: 0, units, address, index });
        }
        return { address, index, ref: reference, request_ref: hash('request' + index), version: 1,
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
    const state = { pending: false, unmined: '', failed: '', expired: '', confirmations: 20, incoming: 20, allowed: true, signed: 0, automatic: 0,
        minimum: 5, beforeSend: () => {}, fee: '100', timeout: false, manual: 0 };
    const blockHash = utxo ? hash('block') : tron ? '000000000000007b' + 'a'.repeat(48) : '0x' + 'a'.repeat(64);
    const transport: Transport = async req => {
        if (req.path.endsWith('bindings')) return { status: 200, json: JSON.stringify({ bindings: [binding] }) };
        if (req.path.includes('/addresses?')) return { status: 200, json: JSON.stringify({
            binding, items: [], cursor: hash(scope.id), has_more: false, snapshot: false,
        }) };
        const original = req.path.includes(manual.ref) ? manual : item;
        if (req.path.includes('?automatic=1&')) {
            state.automatic++;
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
            if (context.item.ref === manual.ref) return f.ethereum().intent.snapshot;
            assert.equal(context.minimum, Math.max(state.minimum, policy.confirmations));
            return structuredClone(eth!);
        },
        broadcast, async status(_, signed) { return accountStatus(signed.txid); },
    };
    const tronNode: TronNode = {
        async inspect(context, locked) {
            if (context.item.ref === manual.ref) return locked ?? f.shasta().intent.snapshot;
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
    const trial = async () => {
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
        const p = await sweep.execute(wallet, data, { ...plan, kind: 'evmPlan' });
        assert.ok(p.kind === 'evmPreview');
        const id = p.plan.id;
        await sweep.execute(wallet, data, { kind: 'evmConfirm', id, ...auth });
        await sweep.execute(wallet, data, { kind: 'evmCheck', id, nodeUrl });
        return id;
    };
    return { wallet, engine, policy, scope, item, manual, pair, signal, state, sent, prepare, authorize,
        observe, verify, trial, resolve, eth, trx, store, secrets, sync, password, passphrase,
        evmNode, tronNode, signedUtxo, backup: Buffer.from(backup) };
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


test('a second merchant on the same system channel cannot claim a manual transfer or continue the owner’s other receipt', async t => {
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
        const trial = await runner.execute(wallet, backup, { kind: 'autoTrial', id: f.scope.id, settings: settingsOf(policy) });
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

for (const cause of ['revoke', 'expire', 'server']) {
    test('Mainnet runner immediately disarms on ' + cause + ' and never posts the funding transfer', async t => {
        const f = await setup(t, 3, true);
        const { wallet, store, sync, secrets, engine, policy, backup, password, passphrase } = f;
        await f.trial();
        const alerts: string[] = [];
        const runner = new AutoRunner(store, secrets, sync, {
            async approve() { return true; }, grant: autoGrant, sign: autoSign,
            async exportPath() { return undefined; }, alert: message => alerts.push(message),
        }, engine);
        const trial = await runner.execute(wallet, backup, { kind: 'autoTrial', id: f.scope.id, settings: settingsOf(policy) });
        assert.ok(trial.kind === 'autoTrial' && trial.trial.verified);
        await runner.execute(wallet, backup, { kind: 'autoEnable', id: trial.trial.id, target: policy.target, password, passphrase });
        assert.ok(runner.active);
        if (cause === 'server') f.state.beforeSend = () => { f.state.allowed = false; };
        else if (cause === 'expire') t.mock.method(Date, 'now', () => trial.trial.policy.expires);
        else clearMainnet(f.scope.id);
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
