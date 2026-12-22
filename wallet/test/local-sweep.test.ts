import assert from 'node:assert/strict';
import { test, type TestContext } from 'node:test';
import { Address, NETWORK, OutScript, RawTx, TEST_NETWORK, Transaction } from '@scure/btc-signer';
import { AutoEngine } from '../src/core/auto-engine.js';
import { autoGrant, autoSign } from '../src/core/auto-grant.js';
import { settingsOf } from '../src/core/auto-policy.js';
import { AutoRunner } from '../src/core/auto-runner.js';
import type { ChainSigned } from '../src/core/auto-types.js';
import { EthereumNode } from '../src/core/evm-node.js';
import { signEvm } from '../src/core/evm-sign.js';
import { EvmSweeps } from '../src/core/evm-sweeps.js';
import type { EvmNode } from '../src/core/evm.js';
import { derivePublicAddress } from '../src/core/hd.js';
import type { LocalObservation } from '../src/core/local-scan.js';
import { activateMainnet, clearMainnet } from '../src/core/mainnet.js';
import { ManualSweeps } from '../src/core/manual-sweeps.js';
import { signRequest } from '../src/core/sign-request.js';
import { hash } from '../src/core/sync-protocol.js';
import { SyncStore } from '../src/core/sync-store.js';
import { type SecretStorage, WalletSync } from '../src/core/sync.js';
import { TronRpcNode } from '../src/core/tron-node.js';
import { signTron } from '../src/core/tron-sign.js';
import { TronSweeps } from '../src/core/tron-sweeps.js';
import type { TronNode } from '../src/core/tron.js';
import { EsploraNode } from '../src/core/utxo-node.js';
import type { UtxoInput, UtxoNode } from '../src/core/utxo.js';
import { restoreBackup } from '../src/core/wallet.js';
import { fixture } from './auto-grant-fixture.js';

async function localWallet(t: TestContext, coin: number, mainnet: boolean) {
    const now = Date.UTC(2026, 11, 23, 12);
    t.mock.timers.enable({ apis: ['Date'], now });
    t.mock.method(performance, 'now', () => Date.now() - now);
    const offline = t.mock.method(globalThis, 'fetch', async () => assert.fail('unexpected HTTP request'));
    const f = fixture(coin, mainnet);
    const trx = coin === 4 ? f.shasta(true).intent.snapshot : null;
    const manualTrx = coin === 4 ? f.shasta().intent.snapshot : null;
    clearMainnet(); // Discard the fixture's paired grant before creating the standalone source.
    t.after(() => clearMainnet());
    const { backup, password, passphrase } = f.grant;
    const wallet = await restoreBackup(Buffer.from(backup), password, passphrase);
    const settings = settingsOf(f.policy);
    if (mainnet) settings.durationMinutes = 'continuous';
    const { nodeUrl, target, maxAmount, maxCost, maxFunding } = settings;
    const branch = wallet.branches[coin]!;
    const utxo = coin <= 1;
    const tron = coin === 4;
    const store = new SyncStore(':memory:');
    t.after(() => store.close());
    const vault: string[] = [];
    const secrets: SecretStorage = {
        async available() { return true; },
        async seal(data) { return Buffer.from(String(vault.push(data) - 1)); },
        async unseal(bytes) { return vault[Number(bytes.toString())]!; },
    };
    const backend = t.mock.fn(async () => assert.fail('a local source must never contact a platform'));
    const sync = new WalletSync(store, secrets, async () => undefined, backend);
    t.after(() => {
        assert.equal(offline.mock.callCount(), 0);
        assert.equal(backend.mock.callCount(), 0);
    });

    const fee = '100';
    const height = 123;
    const blockHash = utxo ? hash('block') : tron ? '000000000000007b' + 'a'.repeat(48) : '0x' + 'a'.repeat(64);
    const inputs = new Map<string, UtxoInput>();
    const deposits = new Map<string, LocalObservation>();
    const state = { unavailable: false, pending: false };
    const deposit = (index: number, round: number, units: string) => {
        const address = derivePublicAddress(branch, index);
        let txid = hash('funding-' + index + '-' + round);
        if (utxo) {
            const network = mainnet ? (coin ? { ...NETWORK, pubKeyHash: 0x30 } : NETWORK) : TEST_NETWORK;
            const tx = Transaction.fromRaw(RawTx.encode({
                version: 2, lockTime: 0, segwitFlag: false, witnesses: undefined,
                inputs: [{ txid: Buffer.alloc(32, index), index: round, finalScriptSig: Uint8Array.of(1), sequence: 0xffffffff }],
                outputs: [{ amount: BigInt(units), script: OutScript.encode(Address(network).decode(address)) }],
            }));
            txid = tx.id;
            inputs.set(address, { txid, vout: 0, address, index, raw: tx.hex, units });
        }
        deposits.set(address, [{ tx_hash: txid, position: utxo ? 'vout:0' : coin === 2 ? 'native:0' : 'log:1',
            units, height, block_hash: blockHash }]);
    };
    for (const i of [2, 3]) deposit(i, 1, maxAmount);
    // Keep the actual local scanner, persistence and authorization paths. Mock only the nodes.
    const discover = async (addresses: string[]) => {
        if (state.unavailable) throw new Error('node offline');
        return addresses.map(address => deposits.get(address) ?? 'empty');
    };
    if (utxo) t.mock.method(EsploraNode.prototype, 'discover', discover);
    else if (tron) t.mock.method(TronRpcNode.prototype, 'discover', discover);
    else t.mock.method(EthereumNode.prototype, 'discover', discover);
    const scan = () => sync.execute(wallet, { kind: 'scanLocal', fingerprint: branch.fingerprint,
        first: 2, last: 3, nodeUrl, contractAddress: mainnet ? '' : f.policy.scope.binding.contract_address ?? '' });
    const result = await scan();
    assert.ok(result.kind === 'addresses');
    const { scope, rows } = result.data;
    assert.equal(scope.origin, 'local');
    assert.equal(store.load(wallet, scope.id).sealed, null);
    assert.equal(rows.length, 2);
    const [manual, automatic] = [2, 3].map(index => rows.find(r => r.item.index === index)!.item);
    assert.ok(manual && automatic);
    for (const { item } of rows) {
        assert.equal(item.status, 'confirmed');
        assert.equal(item.credited, false);
        assert.equal(store.localProof(wallet, scope, item).proofs[0]?.block_hash, blockHash);
    }

    const sent: string[] = [];
    const broadcast = async (signed: ChainSigned, _: number, beforeSend?: () => Promise<void>) => {
        assert.ok(beforeSend);
        await beforeSend();
        sent.push(signed.txid);
    };
    const status = () => state.pending ? { state: 'pending' as const } :
        { state: 'confirmed' as const, confirmations: 25, blockHash, height };
    const bitcoin: UtxoNode = {
        async inspect(items) {
            return { inputs: items.map(item => inputs.get(item.address)!), rate: 3,
                blocks: items.map(() => ({ height, blockHash, confirmations: 25 })) };
        },
        async status() { return status(); }, broadcast,
    };
    const eth = !utxo && !tron ? f.ethereum(coin === 3).intent.snapshot : null;
    const ethereum: EvmNode = {
        async inspect(context) {
            if (context.item.index !== 2) return structuredClone(eth!);
            const snapshot = f.ethereum().intent.snapshot;
            if (context.previousSweep) {
                snapshot.sourceNonce = context.previousSweep.nonce ?? snapshot.sourceNonce + store.history(wallet, scope, context.item.address).consumed.length;
                const amount = context.item.evidence[0]!.units;
                if (coin === 2) snapshot.sourceWei = String(BigInt(amount) + BigInt(context.previousSweep.remainingWei!));
                else snapshot.tokenUnits = amount;
            }
            return snapshot;
        },
        async status(intent) {
            return state.pending ? { state: 'pending' } : { ...status(), fee: intent.step === 'token' ? '160000000000000' : fee };
        },
        broadcast,
    };
    const shasta: TronNode = {
        async inspect(context, locked) {
            if (locked) return locked;
            const snapshot = structuredClone(context.item.index === 2 ? manualTrx! : trx!);
            if (context.previousSweep) snapshot.tokenUnits = context.item.evidence[0]!.units;
            snapshot.block.timestamp = Date.now() - 50000;
            return snapshot;
        },
        async status(intent) {
            return state.pending ? { state: 'pending' } :
                { ...status(), fee: intent.tx.step === 'token' ? '6000000' : fee, energyUsed: 20000, netUsed: 230 };
        },
        broadcast,
    };
    const auth = { target, password, passphrase };
    const manualTransfer = async () => {
        const data = Buffer.from(backup);
        const common = { id: scope.id, target, nodeUrl };
        if (utxo) {
            const service = new ManualSweeps(store, secrets, sync, async () => true, signRequest, () => bitcoin);
            const p = await service.execute(wallet, data, { kind: 'planSweep', ...common, refs: [manual.ref],
                maxRate: String(settings.maxRate), maxFee: maxCost });
            assert.ok(p.kind === 'sweepPreview');
            const id = p.plan.id;
            await service.execute(wallet, data, { kind: 'confirmSweep', id, ...auth });
            await service.execute(wallet, data, { kind: 'checkSweep', id, nodeUrl });
        } else if (tron) {
            const service = new TronSweeps(store, secrets, sync, async () => true, signTron, () => shasta);
            const p = await service.execute(wallet, data, { kind: 'tronPlan', ...common, ref: manual.ref,
                maxCost, maxFunding, maxDelegate: '0' });
            assert.ok(p.kind === 'tronPreview');
            const id = p.plan.id;
            await service.execute(wallet, data, { kind: 'tronConfirm', id, ...auth });
            await service.execute(wallet, data, { kind: 'tronCheck', id, nodeUrl });
        } else {
            const service = new EvmSweeps(store, secrets, sync, async () => true, signEvm, () => ethereum);
            const p = await service.execute(wallet, data, { kind: 'evmPlan', ...common, ref: manual.ref, maxCost, maxFunding });
            assert.ok(p.kind === 'evmPreview');
            const id = p.plan.id;
            await service.execute(wallet, data, { kind: 'evmConfirm', id, ...auth });
            await service.execute(wallet, data, { kind: 'evmCheck', id, nodeUrl });
        }
    };
    const engine = new AutoEngine(store, secrets, sync, { utxo: () => bitcoin, evm: () => ethereum, tron: () => shasta });
    const steps: string[] = [];
    const errors: string[] = [];
    const runner = new AutoRunner(store, secrets, sync, {
        async approve() { return true; }, grant: autoGrant,
        async sign(input) {
            const request = input.request;
            assert.equal(request.password, '');
            assert.equal(request.backup.length, 0);
            steps.push('kind' in request ? request.kind === 'tron' ? request.intent.tx.step : request.intent.step :
                branch.asset.toLowerCase());
            return autoSign(input);
        },
        alert(message) { errors.push(message); }, async exportPath() { return undefined; },
    }, engine);
    t.after(() => runner.lock());
    const tick = async () => {
        t.mock.timers.tick(settings.intervalMinutes * 60_000 + 1);
        await runner.tick(wallet);
        assert.deepEqual(errors, []);
    };
    const trial = () => runner.execute(wallet, Buffer.from(backup), { kind: 'autoTrial', id: scope.id, settings });
    const enable = (id: string) => runner.execute(wallet, Buffer.from(backup), { kind: 'autoEnable', id, ...auth });
    return { deposit, settings, wallet, store, sync, secrets, scope, scan, manual, automatic, deposits, state, manualTransfer, trial,
        enable, tick, runner, sent, steps, eth, trx };
}

for (const [coin, label] of ['BTC', 'LTC', 'ETH', 'ERC20', 'TRC20'].entries()) {
    test('unpaired ' + label + ' requires scoped mainnet permission and a manual sweep before autonomous signing', async t => {
        const f = await localWallet(t, coin, true);
        const { wallet, scope, store, deposits, manual, automatic } = f;
        const permission = await f.sync.approvalScope(wallet, scope.id);
        assert.deepEqual(permission, scope);
        await assert.rejects(f.manualTransfer(), /未授权/);
        activateMainnet(permission, { auto: false, fund: false, delegate: false });
        await f.manualTransfer();
        assert.equal(f.sent.length, 1);
        deposits.set(manual.address, 'empty');
        await assert.rejects(f.trial(), /未授权/);
        if (coin >= 3) {
            activateMainnet(permission, { auto: true, fund: false, delegate: false });
            await assert.rejects(f.trial(), /未授权/);
        }
        activateMainnet(permission, { auto: true, fund: coin >= 3, delegate: false });
        const result = await f.trial();
        assert.ok(result.kind === 'autoTrial' && result.trial.verified);
        assert.equal(result.trial.count, 1);
        assert.equal(result.trial.units, f.settings.maxAmount);
        assert.equal(f.sent.length, 1);
        await f.enable(result.trial.id);
        await f.tick();
        const step = coin >= 3 ? 'fund' : label.toLowerCase();
        assert.deepEqual(f.steps, [step]);
        assert.equal(f.sent.length, 2);
        assert.deepEqual([...store.automaticReceipts(wallet, scope)], []);
        f.state.pending = true;
        await f.tick();
        assert.deepEqual(f.steps, [step]);
        f.state.pending = false;
        if (f.eth && coin === 3) f.eth.sourceWei = '180000000000000';
        if (f.trx) f.trx.source.sun = '7200000';
        await f.tick();
        deposits.set(automatic.address, 'empty');
        if (coin >= 3) {
            assert.deepEqual(f.steps, ['fund', 'token']);
            if (f.eth) {
                f.eth.tokenUnits = '0';
                f.eth.sourceWei = '20000000000000';
                f.eth.sourceNonce++;
                f.eth.gasLimit = 21000;
            }
            if (f.trx) {
                f.trx.tokenUnits = '0';
                f.trx.source.sun = '1200000';
                f.trx.source.energy = 0;
            }
            await f.tick();
            if (f.trx) await f.tick();
        }
        assert.deepEqual(f.steps, coin < 3 ? [step] : coin === 3 ? ['fund', 'token'] : ['fund', 'token', 'refund']);
        assert.equal(new Set(f.sent).size, f.steps.length + 1);
        const account = (await store.auto.read(wallet.summary.id, f.secrets)).accounts[scope.id]!;
        assert.equal(account.usage.amount, f.settings.maxAmount);
        assert.equal(account.work, null);
        assert.ok(account.lastConfirmed);
        assert.ok(store.page(wallet, scope, 0).rows.every(row => row.reserved));
        clearMainnet();
        await f.runner.tick(wallet);
        assert.equal(f.runner.active, false);
    });
}

test('local testnet rescan replaces only complete snapshots and never promotes pending evidence', async t => {
    const f = await localWallet(t, 3, false);
    const { wallet, scope, store, manual } = f;
    f.state.unavailable = true;
    await assert.rejects(f.scan(), /扫描未完成/);
    assert.deepEqual(store.selected(wallet, scope, [manual.ref]), [manual]);
    f.state.unavailable = false;
    f.deposits.set(manual.address, 'pending');
    await f.scan();
    const pending = store.selected(wallet, scope, [manual.ref])[0]!;
    assert.equal(pending.status, 'pending');
    assert.equal(pending.version, manual.version + 1);
    assert.throws(() => store.localProof(wallet, scope, pending));
    await assert.rejects(f.manualTransfer());
    const result = await f.trial();
    assert.ok(result.kind === 'autoTrial' && !result.trial.verified);
    await assert.rejects(f.enable(result.trial.id), /手动记录/);
    assert.deepEqual(f.sent, []);
});

test('a confirmed top-up replaces the spent proof but preserves the first signed transfer', async t => {
    const f = await localWallet(t, 2, true);
    const { wallet, scope, store, deposits, manual } = f;
    activateMainnet(scope, { auto: false, fund: false, delegate: false });
    await f.manualTransfer();
    const original = store.localProof(wallet, scope, manual);
    const first = deposits.get(manual.address);
    assert.ok(Array.isArray(first));
    deposits.set(manual.address, [{ ...first[0]!, tx_hash: '0x' + hash('late extra receipt'), units: '123' }]);
    await f.scan();
    const row = store.page(wallet, scope, 0).rows.find(r => r.item.index === manual.index)!;
    assert.equal(row.repeat, true);
    assert.equal(row.reserved, false);
    assert.equal(row.item.evidence[0]?.units, '123');
    assert.notDeepEqual(store.localProof(wallet, scope, row.item), original);
    assert.throws(() => store.localProof(wallet, scope, manual));
    assert.equal([...store.automaticReceipts(wallet, scope)].some(i => i.index === manual.index), true);
    assert.equal(f.sent.length, 1);
});

test('independent ranges must be disjoint, bounded, and use an actual wallet branch', async t => {
    const { wallet, scope, sync, store } = await localWallet(t, 0, true);
    const action = { kind: 'scanLocal', fingerprint: scope.binding.source_fingerprint, first: 3, last: 4,
        nodeUrl: 'https://node.example.test', contractAddress: '' } as const;
    await assert.rejects(sync.execute(wallet, action), /重叠/);
    await assert.rejects(sync.execute(wallet, { ...action, first: 1 }), /索引/);
    await assert.rejects(sync.execute(wallet, { ...action, first: 4, last: 1004 }), /1000/);
    await assert.rejects(sync.execute(wallet, { ...action, fingerprint: hash('other') }));
    assert.equal(store.sources(wallet).length, 1);
    const next = await sync.execute(wallet, { ...action, first: 4 });
    assert.ok(next.kind === 'addresses' && next.data.scope.id !== scope.id);
    assert.equal(store.sources(wallet).length, 2);
});

for (const [coin, asset] of ['BTC', 'LTC', 'ETH', 'ERC20', 'TRC20'].entries()) {
    test(asset + ' sweeps the same address manually, twice under one automatic grant and manually again', async t => {
        const f = await localWallet(t, coin, true);
        const { wallet, store, scope, manual, automatic, deposits, settings } = f;
        activateMainnet(scope, { auto: true, fund: true, delegate: false });
        deposits.set(automatic.address, 'empty');
        await f.manualTransfer();
        assert.equal(f.sent.length, 1);
        await assert.rejects(f.manualTransfer(), /占用/);
        const supplement = String(BigInt(settings.maxAmount) / 2n);
        settings.dailyCost = String(BigInt(settings.maxCost) * 2n);
        settings.dailyFunding = String(BigInt(settings.maxFunding) * 2n);
        f.deposit(manual.index, 2, supplement);
        const trial = await f.trial();
        assert.ok(trial.kind === 'autoTrial' && trial.trial.verified);
        assert.equal(trial.trial.units, supplement);
        assert.equal(trial.trial.count, 1);
        await f.enable(trial.trial.id);
        await f.tick();
        assert.equal(f.sent.length, 2);
        assert.equal(store.history(wallet, scope, manual.address).busy, true);
        await f.tick();
        await f.tick();
        const account = (await store.auto.read(wallet.summary.id, f.secrets)).accounts[scope.id]!;
        assert.equal(account.usage.amount, supplement);
        assert.equal(account.work, null);
        assert.equal(f.sent.length, 2);
        assert.deepEqual([...store.automaticReceipts(wallet, scope)], []);
        f.deposit(manual.index, 3, supplement);
        await f.tick();
        await f.tick();
        const after = (await store.auto.read(wallet.summary.id, f.secrets)).accounts[scope.id]!;
        assert.equal(after.usage.amount, settings.dailyAmount);
        assert.equal(after.work, null);
        assert.equal(f.sent.length, 3);
        assert.deepEqual([...store.automaticReceipts(wallet, scope)], []);
        f.runner.lock();
        activateMainnet(scope, { auto: false, fund: true, delegate: false });
        t.mock.timers.tick(30000);
        f.deposit(manual.index, 4, supplement);
        await f.scan();
        await f.manualTransfer();
        assert.equal(new Set(f.sent).size, 4);
        const last = store.history(wallet, scope, manual.address);
        assert.equal(last.busy, false);
        assert.deepEqual(last.consumed.map(e => e.units), [settings.maxAmount, supplement, supplement, supplement]);
        await f.scan();
        await assert.rejects(f.manualTransfer(), /占用/);
        assert.equal(f.sent.length, 4);
    });
}

test('pending transfers and a reorg of a prior transfer block both sweep paths', async t => {
    const f = await localWallet(t, 0, true);
    const { store, wallet, manual, scope } = f;
    activateMainnet(scope, { auto: true, fund: false, delegate: false });
    await f.manualTransfer();
    f.deposit(manual.index, 2, f.settings.maxAmount);
    await f.scan();
    f.state.pending = true;
    await assert.rejects(f.manualTransfer(), /上轮归集确认状态/);
    await f.scan();
    assert.ok(store.history(wallet, scope, manual.address).busy);
    assert.equal([...store.automaticReceipts(wallet, scope)].some(i => i.ref === manual.ref), false);
    await assert.rejects(f.manualTransfer(), /占用/);
    assert.equal(f.sent.length, 1);
});
