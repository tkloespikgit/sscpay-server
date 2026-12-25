import assert from 'node:assert/strict';
import { mkdtemp, rm } from 'node:fs/promises';
import { createRequire } from 'node:module';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { test } from 'node:test';
import { Address, OutScript, RawTx, TEST_NETWORK, Transaction } from '@scure/btc-signer';
import { _electron, type ElectronApplication } from 'playwright-core';
import { encryptBackup } from '../src/core/backup.js';
import { revokeGas, type RevokeGrantRequest, type RevokePlan, type RevokeSignRequest } from '../src/core/evm-revoke.js';
import { verifyRevokeBatch } from '../src/core/evm-revoke-sign.js';
import { verifyEvm } from '../src/core/evm-sign.js';
import type { EvmIntent, EvmSigned, EvmSignRequest } from '../src/core/evm.js';
import type { SignRequest } from '../src/core/sign-request.js';
import type { Binding, Item } from '../src/core/sync-protocol.js';
import { scopeId } from '../src/core/sync-store.js';
import { buildTronIntent } from '../src/core/tron-policy.js';
import { verifyTron, verifyTronWire } from '../src/core/tron-sign.js';
import type { StakeSignRequest } from '../src/core/tron-stake.js';
import { shastaGenesis, type TronSigned, type TronSignRequest } from '../src/core/tron.js';
import { quoteSpend, verifySigned } from '../src/core/utxo-sign.js';
import type { Signed } from '../src/core/utxo.js';
import { newDraft } from '../src/core/wallet.js';

async function fixture(asset: 'BTC' | 'LTC'): Promise<SignRequest> {
    const setup = { name: 'Test only', environment: 'testnet', passphrase: 'test-signer' } as const;
    const wallet = newDraft(setup);
    const password = 'temporary backup for electron';
    const backup = await encryptBackup(wallet.payload, password);
    const branch = wallet.branches.find(b => b.asset === asset)!;
    const target = newDraft(setup).branches.find(b => b.asset === asset)!.addresses[0]!;
    const binding: Binding = {
        ref: '2'.repeat(64), version: 1, owner: asset === 'BTC' ? 'merchant:7' : 'user:42', merchant_id: '7', method_id: '11',
        environment: setup.environment, network: branch.network, asset, path: branch.path, source_fingerprint: branch.fingerprint,
        script: branch.script, contract_address: null,
    };
    const origin = 'https://pay.example.test';
    const id = scopeId(wallet, origin, binding, false);
    const address = branch.addresses[2]!;
    const previous = Transaction.fromRaw(RawTx.encode({
        version: 2, segwitFlag: false, witnesses: undefined, lockTime: 0,
        inputs: [{ txid: Buffer.alloc(32, 1), index: 1, finalScriptSig: Uint8Array.of(1), sequence: 0xffffffff }],
        outputs: [{ amount: 100000n, script: OutScript.encode(Address(TEST_NETWORK).decode(address)) }],
    }));
    const units = '100000';
    const item: Item = {
        ref: 'b'.repeat(64), request_ref: 'c'.repeat(64), version: 1, index: 2, address, credited: true, review: false,
        status: 'credited', evidence: [{ tx_hash: previous.id, position: 'vout:0', units }],
    };
    const input = { txid: previous.id, vout: 0, units, address, index: 2, raw: previous.hex };
    const spend = { branch, inputs: [input], target, rate: 3, maxRate: 10, maxFee: '1000' };
    return {
        scope: { id, origin, binding, offline: false, timestamp: new Date(Date.now() + 3600000).toISOString() },
        items: [item], spend, quote: quoteSpend(spend), expires: Date.now() + 120000,
        backup, password, passphrase: setup.passphrase,
    };
}

type Reply<T> = { failed: true } | { signed: T };
type RevokeProbe = Omit<RevokeGrantRequest, 'key'> & { plan: RevokePlan };

function isolatedSign(app: ElectronApplication, request: SignRequest): Promise<Reply<Signed>>;
function isolatedSign(app: ElectronApplication, request: EvmSignRequest | RevokeProbe): Promise<Reply<EvmSigned>>;
function isolatedSign(app: ElectronApplication, request: TronSignRequest | StakeSignRequest): Promise<Reply<TronSigned>>;
async function isolatedSign(app: ElectronApplication, request: SignRequest | EvmSignRequest | TronSignRequest | StakeSignRequest | RevokeProbe) {
    return app.evaluate(async ({ utilityProcess }, { path, payload }) => {
        const run = <T>(request: unknown) => new Promise<Reply<T>>((resolve, reject) => {
            const child = utilityProcess.fork(path, [], { stdio: 'ignore', env: {}, execArgv: [] });
            const timeout = setTimeout(() => { child.kill(); reject(new Error('Signer timed out')); }, 30000);
            child.once('message', reply => {
                clearTimeout(timeout);
                resolve(reply);
                child.kill();
            });
            child.once('error', () => { clearTimeout(timeout); reject(new Error('Signer failed')); });
            child.once('exit', () => { clearTimeout(timeout); reject(new Error('Signer exited without a reply')); });
            child.once('spawn', () => child.postMessage({ request, grant: null }));
        });
        const backup = Uint8Array.from(payload.backup);
        payload.backup.fill(0);
        try {
            if (!('kind' in payload) || payload.kind !== 'revokeGrant') {
                return await run<Signed | EvmSigned | TronSigned>({ ...payload, backup });
            }
            // Keep the temporary key and sealed grant inside Electron, including on failure.
            const { plan, ...grant } = payload;
            const key = globalThis.crypto.getRandomValues(new Uint8Array(32));
            let sealed: Uint8Array | undefined;
            try {
                const opened = await run<{ sealed: Uint8Array }>({ ...grant, backup, key } satisfies RevokeGrantRequest);
                if (!('signed' in opened) || Object.keys(opened).join() !== 'signed' ||
                    Object.keys(opened.signed).join() !== 'sealed' || !(opened.signed.sealed instanceof Uint8Array)) {
                    throw new Error('Unexpected revocation grant response');
                }
                sealed = opened.signed.sealed;
                const signing: RevokeSignRequest = { kind: 'revokeSign', walletId: grant.walletId,
                    scope: grant.scope, key, sealed, plan, expires: Date.now() + 120000 };
                const rejected = await run<EvmSigned>({ ...signing, plan: { ...plan, gasLimit: plan.gasLimit + 1 } });
                if (!('failed' in rejected) || rejected.failed !== true || Object.keys(rejected).join() !== 'failed') {
                    throw new Error('Changed revocation budget was not rejected safely');
                }
                return await run<EvmSigned>(signing);
            } finally {
                sealed?.fill(0);
                key.fill(0);
            }
        } finally {
            backup.fill(0);
        }
    }, { path: resolve('dist/src/sign-process.cjs'), payload: { ...request, backup: Array.from(request.backup) } });
}

async function launch(t: import('node:test').TestContext): Promise<ElectronApplication> {
    const dir = await mkdtemp(join(tmpdir(), 'sscpay-signer-'));
    let application: ElectronApplication | undefined;
    t.after(async () => {
        try { await application?.close(); }
        finally { await rm(dir, { recursive: true, force: true }); }
    });
    application = await _electron.launch({
        executablePath: createRequire(import.meta.url)('electron') as string,
        args: [resolve('.'), '--user-data-dir=' + join(dir, 'profile')],
        timeout: 20000,
    });
    await application.firstWindow();
    return application;
}

test('Electron utility signs testnet BTC and LTC in isolation and rejects a wrong password or changed custody', { timeout: 120000 }, async t => {
    const application = await launch(t);
    for (const asset of ['BTC', 'LTC'] as const) {
        const request = await fixture(asset);
        try {
            const reply = await isolatedSign(application, request);
            assert.deepEqual(Object.keys(reply), ['signed']);
            assert.ok('signed' in reply);
            assert.deepEqual(Object.keys(reply.signed).sort(), ['fee', 'output', 'raw', 'total', 'txid', 'vsize']);
            verifySigned(request.spend, reply.signed);
            assert.equal(BigInt(reply.signed.fee) + BigInt(reply.signed.output), 100000n);

            const scope = structuredClone(request.scope);
            scope.binding.owner = 'user:99';
            for (const changed of [{ password: 'incorrect test password' }, { scope }]) {
                const rejected = await isolatedSign(application, { ...request, ...changed });
                assert.deepEqual(Object.keys(rejected), ['failed']);
                assert.ok('failed' in rejected && rejected.failed === true);
            }
        } finally {
            request.backup.fill(0);
        }
    }
});

test('Electron utility signs both Sepolia fee paths for the bound token address without returning recovery material', { timeout: 60000 }, async t => {
    const application = await launch(t);
    const setup = { name: 'Token test', environment: 'testnet', passphrase: 'test' } as const;
    const wallet = newDraft(setup);
    const branch = wallet.branches[3]!;
    const contract = '0x' + '32'.repeat(20);
    const binding: Binding = {
        ref: 'b'.repeat(64), owner: 'user:24', merchant_id: '7', method_id: '10', version: 1,
        environment: setup.environment, network: branch.network, asset: 'USDT', path: branch.path,
        script: branch.script, source_fingerprint: branch.fingerprint, contract_address: contract,
    };
    const origin = 'https://shop.example.test';
    const tx_hash = '1'.repeat(64);
    const position = 'log:2';
    const maxFeePerGas = '2000000000';
    const maxPriorityFeePerGas = '1000000000';
    const intent: EvmIntent = {
        step: 'fund', target: newDraft(setup).branches[2]!.addresses[0]!, feeAddress: wallet.feeAddress!, contract, refund: false,
        scope: { binding, id: scopeId(wallet, origin, binding, false), origin, offline: false,
            timestamp: new Date(Date.now() + 3600000).toISOString() },
        item: { index: 2, address: branch.addresses[2]!, ref: 'c'.repeat(64), request_ref: 'd'.repeat(64),
            credited: true, version: 1, review: false, status: 'credited', evidence: [{ tx_hash, position, units: '123456' }] },
        proofs: [{ tx_hash, position, height: 100, block_hash: '0x' + 'a'.repeat(64) }], minimum: 12,
        snapshot: { sourceWei: '0', tokenUnits: '123456', sourceNonce: 0, feeWei: '10000000000000000', feeNonce: 2,
            gasLimit: 80000, maxFeePerGas, maxPriorityFeePerGas },
        from: wallet.feeAddress!, nonce: 2, gasLimit: 21000, maxFeePerGas, maxPriorityFeePerGas, units: '160000000000000',
        maxCost: '230000000000000', maxFunding: '160000000000000', funded: '0', spent: '0',
    };
    const password = 'electron test password';
    const backup = await encryptBackup(wallet.payload, password);
    const request: EvmSignRequest = { kind: 'evm', intent, expires: Date.now() + 120000, backup, password, passphrase: setup.passphrase };
    try {
        const reply = await isolatedSign(application, request);
        assert.deepEqual(Object.keys(reply), ['signed']);
        assert.ok('signed' in reply);
        assert.deepEqual(Object.keys(reply.signed).sort(), ['raw', 'txid']);
        verifyEvm(intent, reply.signed);
        const sponsored: EvmIntent = { ...intent, step: 'token', units: intent.snapshot.tokenUnits, maxFunding: '0',
            maxCost: '452000000000000', gasLimit: 180000, snapshot: { ...intent.snapshot, gasLimit: 180000 },
            sponsor: { delegate: '0x' + '12'.repeat(20), deadline: Math.floor(Date.now() / 1000) + 900 } };
        const paid = await isolatedSign(application, { ...request, intent: sponsored });
        assert.deepEqual(Object.keys(paid), ['signed']);
        assert.ok('signed' in paid);
        assert.deepEqual(Object.keys(paid.signed).sort(), ['raw', 'revokeSignature', 'txid']);
        const { revokeSignature: signature, ...signed } = paid.signed;
        assert.ok(signature && signed.raw.startsWith('0x04'));
        verifyEvm(sponsored, signed);
        const plan: RevokePlan = { items: [{ id: 'e'.repeat(64), intent: sponsored, signed, signature }],
            nonce: sponsored.nonce + 1, gasLimit: revokeGas(1), maxFeePerGas, maxPriorityFeePerGas };
        const revoked = await isolatedSign(application, { kind: 'revokeGrant', walletId: wallet.summary.id,
            scope: sponsored.scope, plan, password, passphrase: setup.passphrase, backup });
        assert.deepEqual(Object.keys(revoked), ['signed']);
        assert.ok('signed' in revoked);
        assert.deepEqual(Object.keys(revoked.signed).sort(), ['raw', 'txid']);
        verifyRevokeBatch({ plan, signed: revoked.signed });
        intent.item.address = intent.target;
        assert.deepEqual(await isolatedSign(application, { ...request, intent: sponsored }), { failed: true });
        assert.deepEqual(await isolatedSign(application, request), { failed: true });
    } finally {
        backup.fill(0);
    }
});

test('Electron utility signs Stake 2.0 only for the original TRX resource account', { timeout: 60000 }, async t => {
    const application = await launch(t);
    const { fixture } = await import('./auto-grant-fixture.js');
    const { grant, shasta } = fixture(4);
    const { backup, password, passphrase } = grant;
    const { scope, feeAddress, snapshot, item } = shasta().intent;
    const timestamp = Date.now();
    const request: StakeSignRequest = {
        kind: 'tronStakeSign', backup, password, passphrase, expires: timestamp + 120000,
        intent: { scope, feeAddress, step: 'stake', resource: 'energy', units: '1000000', maxCost: '1000000',
            timestamp, expiration: timestamp + 180000, snapshot: {
                ...snapshot.payer, block: snapshot.block, price: snapshot.bandwidthPrice, delayDays: 14, unfreezing: 0,
                energyStaked: '0', bandwidthStaked: '0', energyAvailable: '0', bandwidthAvailable: '0',
                withdrawing: '0', withdrawable: '0',
            } },
    };
    try {
        const reply = await isolatedSign(application, request);
        assert.deepEqual(Object.keys(reply), ['signed']);
        assert.ok('signed' in reply);
        const raw = Buffer.from(reply.signed.rawData, 'hex');
        assert.ok(raw.includes('type.googleapis.com/protocol.FreezeBalanceV2Contract'));
        verifyTronWire(raw, feeAddress, reply.signed);
        request.intent.feeAddress = item.address;
        assert.deepEqual(await isolatedSign(application, request), { failed: true });
    } finally {
        backup.fill(0);
    }
});

test('Electron utility signs a Shasta top-up only for its approved owner, merchant and receipt', { timeout: 60000 }, async t => {
    const application = await launch(t);
    const setup = { name: 'Shasta test', environment: 'testnet', passphrase: 'test' } as const;
    const wallet = newDraft(setup);
    const branch = wallet.branches[4]!;
    const [contract, target] = newDraft(setup).branches[4]!.addresses;
    const binding: Binding = {
        ref: 'b'.repeat(64), owner: 'user:24', merchant_id: '7', method_id: '10', version: 1,
        environment: setup.environment, network: branch.network, asset: 'USDT', path: branch.path,
        script: branch.script, source_fingerprint: branch.fingerprint, contract_address: contract!,
    };
    const origin = 'https://shop.example.test';
    const tx_hash = '1'.repeat(64);
    const position = 'log:2';
    const now = Date.now();
    const intent = buildTronIntent({
        target: target!, feeAddress: wallet.tronFeeAddress!, contract: contract!, genesis: shastaGenesis,
        transferred: false, cleanup: false,
        scope: { binding, id: scopeId(wallet, origin, binding, false), origin, offline: false,
            timestamp: new Date(now + 3600000).toISOString() },
        item: { index: 2, address: branch.addresses[2]!, ref: 'c'.repeat(64), request_ref: 'd'.repeat(64),
            credited: true, version: 1, review: false, status: 'credited', evidence: [{ tx_hash, position, units: '123456' }] },
        proofs: [{ tx_hash, position, height: 100, block_hash: '0000000000000064' + 'a'.repeat(48) }], minimum: 12,
    }, {
        block: { height: 200, hash: '00000000000000c8' + 'b'.repeat(48), timestamp: now - 60000 },
        source: { active: true, sun: '0', energy: 0, bandwidth: 0, freeBandwidth: 600 },
        payer: { active: true, sun: '100000000', energy: 0, bandwidth: 0, freeBandwidth: 600 },
        tokenUnits: '123456', energyRequired: 64000, energyPrice: 100, bandwidthPrice: 1000,
        activationFee: 1000000, activationBandwidthFee: 100000, activationBandwidthRate: 1, maxFeeLimit: '15000000000',
        delegatedSun: '0', delegatableSun: '0', totalEnergyLimit: '80000000000', totalEnergyWeight: '2000000000',
    }, { maxCost: '40000000', maxFunding: '30000000', maxDelegate: '0' }, {
        spent: '0', funded: '0', delegated: '0', didActivate: false, didFund: false, didDelegate: false,
        didRefund: false, didReclaim: false, initialSun: '0', tokenFee: '0',
    }, now);
    const password = 'electron test password';
    const backup = await encryptBackup(wallet.payload, password);
    const request: TronSignRequest = { kind: 'tron', intent, expires: now + 120000, backup, password, passphrase: setup.passphrase };
    try {
        assert.equal(intent.tx.step, 'fund');
        const reply = await isolatedSign(application, request);
        assert.deepEqual(Object.keys(reply), ['signed']);
        assert.ok('signed' in reply);
        assert.deepEqual(Object.keys(reply.signed).sort(), ['raw', 'rawData', 'txid']);
        verifyTron(intent, reply.signed);
        for (const change of [{ owner: 'merchant:7' }, { merchant_id: '8' }]) {
            const altered = structuredClone(intent);
            Object.assign(altered.scope.binding, change);
            assert.deepEqual(await isolatedSign(application, { ...request, intent: altered }), { failed: true });
        }
        intent.tx.to = intent.target;
        assert.deepEqual(await isolatedSign(application, request), { failed: true });
    } finally {
        backup.fill(0);
    }
});

