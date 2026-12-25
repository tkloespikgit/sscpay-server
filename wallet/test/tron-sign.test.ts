import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { test } from 'node:test';
import { entropyToMnemonic } from '@scure/bip39';
import { wordlist } from '@scure/bip39/wordlists/english.js';
import { encryptBackup } from '../src/core/backup.js';
import { derivePublicAddress } from '../src/core/hd.js';
import type { Binding } from '../src/core/sync-protocol.js';
import { scopeId } from '../src/core/sync-store.js';
import { tronAddressBytes, tronSize } from '../src/core/tron-codec.js';
import { buildTronIntent } from '../src/core/tron-policy.js';
import { checkTronIntent, signTron, verifyTron } from '../src/core/tron-sign.js';
import { shastaGenesis, type TronIntent, type TronSignRequest, type TronStep } from '../src/core/tron.js';
import { newDraft } from '../src/core/wallet.js';

const phrase = entropyToMnemonic(new Uint8Array(32), wordlist);
const setup = { name: 'Test', environment: 'testnet', passphrase: 'test TRON only' } as const;
const password = 'test-only backup password';
const wallet = newDraft(setup, { phrase, expectedId: '' });
const branch = wallet.branches[4]!;
const backup = await encryptBackup(wallet.payload, password);
const origin = 'https://shop.example.test';
const contract = 'TBaMsCRNTxUD6jdncyoSaLRggXJfPSYyX5';
const target = 'TMe2V9iefa91zZ2uuCGbXv7Zg4XdEQaAiR';
const feeAddress = 'TXcPxEJzt7VdHa9627EdFyrShd9jG5enZp';
const timestamp = 1_800_000_000_000;

function plan(step: TronStep, owner = 'user:42'): TronIntent {
    const binding: Binding = {
        ref: 'c'.repeat(64), version: 1, owner, merchant_id: '8', method_id: '4',
        environment: setup.environment, network: branch.network, asset: branch.asset, path: branch.path,
        script: branch.script, source_fingerprint: branch.fingerprint, contract_address: contract,
    };
    const tx_hash = '5'.repeat(64);
    const evidence = [
        { tx_hash, position: 'log:2', units: '9007199254740992' },
        { tx_hash, position: 'log:9', units: '1' },
    ];
    const cleanup = step === 'refund' || step === 'reclaim' || step === 'reclaimBandwidth';
    const refund = step === 'refund';
    const active = step !== 'activate' && step !== 'create';
    const net = step === 'delegateBandwidth' || step === 'reclaimBandwidth';
    const delegated = step === 'reclaim' ? '1800000000' : '0';
    const initialSun = step === 'token' ? '7200000' : '0';
    return buildTronIntent({
        scope: { binding, id: scopeId(wallet, origin, binding, false), origin, offline: false,
            timestamp: new Date(timestamp + 3600000).toISOString() },
        item: { ref: 'a'.repeat(64), request_ref: 'b'.repeat(64), version: 1, index: 8, address: derivePublicAddress(branch, 8),
            status: 'credited', credited: true, review: false, evidence },
        proofs: evidence.map(({ position }) => ({ tx_hash, position, height: 100, block_hash: '0000000000000064' + 'd'.repeat(48) })),
        minimum: 20, target, genesis: shastaGenesis, feeAddress, contract, transferred: cleanup, cleanup,
    }, {
        block: { height: 0x1234567, hash: '0000000001234567fedcba9876543210' + '0'.repeat(32), timestamp: timestamp - 54000 },
        source: { active, sun: refund ? '2200000' : initialSun, bandwidth: 0, freeBandwidth: active && !net ? 600 : 0, energy: 0 },
        payer: { active: true, sun: '100000000', bandwidth: 0, freeBandwidth: 600, energy: 100000 },
        tokenUnits: cleanup ? '0' : '9007199254740993', energyRequired: 60000, energyPrice: 100, bandwidthPrice: 1000,
        activationFee: 1000000, activationBandwidthFee: 100000, activationBandwidthRate: 1, maxFeeLimit: '15000000000',
        delegatableSun: step === 'delegate' ? '2000000000' : '0', delegatedSun: delegated,
        totalEnergyLimit: '80000000000', totalEnergyWeight: '2000000000',
        ...(net ? { totalNetLimit: '10000000000', totalNetWeight: '10000000',
            delegatableBandwidthSun: '1000000', delegatedBandwidthSun: cleanup ? '1000000' : '0' } : {}),
    }, { maxCost: '80000000', maxFunding: '50000000', maxDelegate: '2000000000',
        ...(step === 'create' ? { allowCreate: true } : {}), ...(net ? { maxBandwidth: '1000000' } : {}) }, {
        spent: refund ? '5000000' : '0', funded: refund ? '7200000' : '0', delegated, didFund: refund,
        didDelegate: step === 'reclaim', didActivate: false, didReclaim: false, didRefund: false, initialSun,
        tokenFee: refund ? '5000000' : '0',
        ...(step === 'reclaimBandwidth' ? { didDelegateBandwidth: true, delegatedBandwidth: '1000000' } : {}),
    }, timestamp);
}

function request(intent: TronIntent): TronSignRequest {
    return { kind: 'tron', intent, expires: timestamp + 120000, backup: Buffer.from(backup), password, passphrase: setup.passphrase };
}

// Independent offline TronWeb 6.5.2 vectors. txJsonToPb + txPbToTxID, then signTransaction
// and SHA-256 of the full serialized protobuf with its signature. No SDK or network needed at test time.
const vectors = {
    activate: ['a4064c245ed4ba9f97654d691b31328daa7976423b28e86eaa7d91c85e7c168e',
        '5b6d07096ae1949f81a234a07751b86f10e65689e6512ec2a9e22312e23e1859'],
    fund: ['0d1dc64107c183d50876e770be1be228206133bb39f243c4f142de233e239d1c',
        '16a61894ee445d48674395787edd1015757947a435bb60ede0e463526b3d9b31'],
    delegate: ['7f9df5b8b06117982a28501b0301a6c2b304d5ff5061a72755f2660dbf6a498b',
        '933beb15f1a17f54fca4373c31dba4c2781af6af2385325ad6e591c9e9991b89'],
    token: ['514994d8230ddb823a133842979939dbea337c35a5a26c6751ea196d09386ae0',
        '25d2620894302ea2fef6041bf5d8fe680d21627a28d06c72062af95d3f0527f9'],
    reclaim: ['851052edda7a10ea9c8bc66d50ba50f11266b3de49a9de7eb11a323294200375',
        '2bbb6ca38db19900e033a6b39634f10cc9011eb4b3556dde3cf8ce882dbf654c'],
    refund: ['875059b98f1d7ab855c5e177f867959f6182d73ad91b1d7e9ac45e4dc42ce677',
        'edb026bfc37c84fc2720cd587e536fad76b518badc358fc344ddf804e63645f5'],
} as const;

for (const step of Object.keys(vectors) as (keyof typeof vectors)[]) {
    test('Shasta ' + step + ' matches the TronWeb transaction ID and full signed bytes', async t => {
        t.mock.timers.enable({ apis: ['Date'], now: timestamp });
        const intent = plan(step);
        assert.equal(intent.tx.step, step);
        const payload = request(intent);
        const result = await signTron(payload);
        assert.ok(!payload.backup.some(Boolean));
        assert.deepEqual(Object.keys(result).sort(), ['raw', 'rawData', 'txid']);
        const [txid, wireHash] = vectors[step];
        assert.equal(result.txid, txid);
        assert.equal(createHash('sha256').update(Buffer.from(result.rawData, 'hex')).digest('hex'), txid);
        assert.equal(createHash('sha256').update(Buffer.from(result.raw, 'hex')).digest('hex'), wireHash);
        assert.equal(tronSize(intent.tx), result.raw.length / 2);
        assert.equal(intent.bandwidth, result.raw.length / 2 + 64);
        t.mock.timers.tick(3600001);
        verifyTron(intent, result);
    });
}

for (const step of ['create', 'delegateBandwidth', 'reclaimBandwidth'] as const) {
    test('TRON ' + step + ' omits zero-valued protobuf enums and binds the fee account and recipient', async t => {
        t.mock.timers.enable({ apis: ['Date'], now: timestamp });
        const intent = plan(step);
        assert.equal(intent.tx.step, step);
        const signed = await signTron(request(intent));
        const hex = (value: string) => Buffer.from(tronAddressBytes(value)).toString('hex');
        const owner = '0a15' + hex(feeAddress);
        const source = hex(intent.item.address);
        const create = step === 'create';
        const type = create ? '' : step === 'delegateBandwidth' ? '0839' : '083a';
        const name = create ? 'AccountCreateContract' : step === 'delegateBandwidth' ? 'DelegateResourceContract' : 'UnDelegateResourceContract';
        const payload = owner + (create ? '1215' : '18c0843d2215') + source;
        const field = (value: string) => (value.length / 2).toString(16) + value;
        const url = Buffer.from('type.googleapis.com/protocol.' + name).toString('hex');
        const parameter = '0a' + field(url) + '12' + field(payload);
        assert.ok(signed.rawData.includes('5a' + field(type + '12' + field(parameter))));
        assert.equal(intent.tx.units, create ? '0' : '1000000');
        verifyTron(intent, signed);
        intent.tx.step = create ? 'activate' : 'delegate';
        assert.throws(() => verifyTron(intent, signed));
    });
}

test('Shasta binds the fee account, payment branch, owner, using merchant and method to the paired wallet', () => {
    assert.equal(wallet.tronFeeAddress, feeAddress);
    assert.ok(!JSON.stringify(wallet.payload).includes(feeAddress));
    assert.equal(newDraft({ ...setup, environment: 'mainnet' }).tronFeeAddress, undefined);
    for (const owner of ['merchant:8', 'user:42', 'user:1']) {
        const intent = plan('fund', owner);
        checkTronIntent(wallet, intent);
        for (const change of [{ owner: 'user:97' }, { merchant_id: '9' }, { method_id: '5' }, { ref: '1'.repeat(64) },
            { network: 'tron-mainnet' }, { asset: 'TRX' }, { path: "m/44'/195'/2'/0" }, { source_fingerprint: wallet.branches[3]!.fingerprint }]) {
            const changed = structuredClone(intent);
            Object.assign(changed.scope.binding, change);
            assert.throws(() => checkTronIntent(wallet, changed));
        }
        assert.throws(() => checkTronIntent({ ...wallet, tronFeeAddress: target }, intent));
    }
});

test('Shasta signing excludes each consumed log position from later transfers', () => {
    const intent = plan('token');
    intent.previousSweep = { height: 97, blockHash: '0000000000000061' + 'f'.repeat(48), txid: 'a'.repeat(64),
        startHeight: 50, consumed: ['1'.repeat(64) + ':log:2'] };
    checkTronIntent(wallet, intent);
    intent.previousSweep.consumed = [intent.proofs[0]!.tx_hash + ':log:2'];
    assert.throws(() => checkTronIntent(wallet, intent));
});

test('Shasta rejects a substituted scope, receipt, target, policy, TAPOS or extra operation before signing', () => {
    const mutations: ((intent: TronIntent) => void)[] = [
        i => i.scope.offline = true, i => i.scope.origin = 'https://other.example.test', i => i.genesis = '0'.repeat(64),
        i => i.item.index++, i => i.item.credited = false, i => i.item.review = true, i => i.item.status = 'unpaid',
        i => i.item.evidence[0]!.units = '9007199254740993', i => i.item.evidence[0]!.position = i.proofs[0]!.position = 'log:9',
        i => i.item.evidence[0]!.position = i.proofs[0]!.position = 'log:10000', i => i.proofs.pop(),
        i => {
            for (let n = 10; n < 29; n++) {
                i.item.evidence.push({ ...i.item.evidence[1]!, position: 'log:' + n });
                i.proofs.push({ ...i.proofs[1]!, position: 'log:' + n });
            }
            i.item.evidence[0]!.units = '9007199254740973';
        },
        i => i.proofs[0]!.block_hash = '0000000000000064' + 'f'.repeat(48),
        i => i.proofs[0]!.height = i.snapshot.block.height, i => i.minimum = 0, i => i.proofs[0]!.tx_hash = '0'.repeat(64),
        i => i.tx.to = feeAddress, i => i.tx.from = feeAddress, i => i.contract = i.tx.contract = target,
        i => i.tx.units = '9007199254740992', i => i.tx.feeLimit = '7200001', i => i.maxCost = '1',
        i => i.snapshot.block.hash = '0'.repeat(64), i => i.snapshot.block.timestamp -= 300000,
        i => i.tx.expiration++, i => i.tx.step = 'refund', i => Object.assign(i.tx, { data: 'deadbeef' }),
    ];
    const baseline = plan('token');
    for (const mutate of mutations) {
        const intent = structuredClone(baseline);
        mutate(intent);
        assert.throws(() => checkTronIntent(wallet, intent), String(mutate));
    }
    for (const value of [feeAddress, contract, baseline.item.address, branch.addresses[0]!, 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t',
        'T9yD14Nj9j7xAB4dbGeiX9h8unkKHxuWwb', target.slice(0, -1) + '1']) {
        const intent = structuredClone(baseline);
        intent.target = intent.tx.to = value;
        assert.throws(() => checkTronIntent(wallet, intent));
    }
});

test('Shasta verifies the full wire image, low-S signature and expected signer', async t => {
    t.mock.timers.enable({ apis: ['Date'], now: timestamp });
    const intent = plan('token');
    const signed = await signTron(request(intent));
    const { raw, rawData, txid } = signed;
    const flipped = raw.endsWith('1b') ? '1c' : '1b';
    const order = 0xfffffffffffffffffffffffffffffffebaaedce6af48a03bbfd25e8cd0364141n;
    const high = (order - BigInt('0x' + raw.slice(-66, -2))).toString(16);
    for (const change of [
        { rawData: rawData + '00' }, { txid: txid.toUpperCase() }, { raw: raw.slice(0, -2) + flipped },
        { raw: raw.slice(0, -66) + high + flipped }, { raw: raw.slice(0, -2) + 'ff' }, { raw: raw.slice(0, -2) },
        { raw: raw + '1241' + raw.slice(-130) }, { raw: '00' + raw.slice(2) }, { raw: raw.toUpperCase() },
        { raw: raw.replace(rawData, rawData.slice(0, -2) + '00') }, { extra: true },
    ]) assert.throws(() => verifyTron(intent, { ...signed, ...change }));
});

test('Shasta checks plan freshness, pairing and wallet secrets and clears rejected backups', async t => {
    t.mock.timers.enable({ apis: ['Date'], now: timestamp });
    const intent = plan('delegate');
    const expired = structuredClone(intent);
    expired.scope.timestamp = new Date(timestamp).toISOString();
    const future = structuredClone(intent);
    future.tx.timestamp++;
    future.tx.expiration++;
    for (const change of [{ expires: timestamp }, { expires: timestamp + 180001 }, { intent: expired }, { intent: future },
        { passphrase: 'another wallet' }, { password: 'incorrect test password' }]) {
        const payload = { ...request(intent), ...change };
        await assert.rejects(signTron(payload));
        assert.ok(!payload.backup.some(Boolean));
    }
    t.mock.timers.tick(120000);
    await assert.rejects(signTron({ ...request(intent), expires: timestamp + 180000 }));
});
