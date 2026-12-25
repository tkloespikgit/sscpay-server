import assert from 'node:assert/strict';
import { randomBytes } from 'node:crypto';
import { test } from 'node:test';
import { secp256k1 } from '@noble/curves/secp256k1.js';
import { keccak_256 } from '@noble/hashes/sha3.js';
import { entropyToMnemonic } from '@scure/bip39';
import { wordlist } from '@scure/bip39/wordlists/english.js';
import { getBytes, HDNodeWallet, keccak256, Transaction, verifyAuthorization, ZeroAddress } from 'ethers';
import { autoGrant, autoSign } from '../src/core/auto-grant.js';
import { makePolicy } from '../src/core/auto-policy.js';
import { encryptBackup } from '../src/core/backup.js';
import { checkEvmIntent, feeAddress, signEvm, verifyEvm, verifyEvmArchive } from '../src/core/evm-sign.js';
import type { EvmIntent, EvmSignRequest, EvmStep } from '../src/core/evm.js';
import { derivePublicAddress } from '../src/core/hd.js';
import { activateMainnet, clearMainnet } from '../src/core/mainnet.js';
import { contracts } from '../src/core/payment-config.js';
import type { Binding } from '../src/core/sync-protocol.js';
import { scopeId } from '../src/core/sync-store.js';
import { feeAccounts, newDraft } from '../src/core/wallet.js';

const phrase = entropyToMnemonic(new Uint8Array(32), wordlist);
const setup = { name: 'Test', environment: 'testnet', passphrase: 'local test only' } as const;
const password = 'test-only backup password';
const wallet = newDraft(setup, { phrase, expectedId: '' });
const backup = await encryptBackup(wallet.payload, password);
const production = newDraft({ ...setup, environment: 'mainnet' }, { phrase, expectedId: '' });
const productionBackup = await encryptBackup(production.payload, password);
const origin = 'https://checkout.example.test';
const target = HDNodeWallet.fromPhrase(phrase, 'independent test destination').address;
const contract = '0x' + '31'.repeat(20);
const treasury = HDNodeWallet.fromPhrase(phrase, setup.passphrase, "m/44'/60'/4'/0/0").address;

function plan(step: EvmStep, selected = wallet): EvmIntent {
    const native = step === 'eth';
    const funding = step === 'fund';
    const refund = step === 'refund';
    const branch = selected.branches[native ? 2 : 3]!;
    const { environment } = selected.summary;
    const paymentToken = environment === 'mainnet' ? contracts('mainnet').ethereum : contract;
    const payer = feeAccounts(selected).feeAddress;
    const binding: Binding = {
        ref: 'b'.repeat(64), version: 1, owner: native ? 'merchant:8' : 'user:42',
        merchant_id: !native && environment === 'mainnet' ? 'channel' : '8', method_id: '4',
        environment, network: branch.network, asset: branch.asset, path: branch.path, script: branch.script,
        source_fingerprint: branch.fingerprint, contract_address: native ? null : paymentToken,
    };
    const address = derivePublicAddress(branch, 8);
    const tx_hash = '1'.repeat(64);
    const position = native ? 'native:0' : 'log:9';
    const sourceWei = { eth: '1000000000000000000', fund: '10000000000000', token: '180000000000000', refund: '100000000000000' }[step];
    const maxFeePerGas = '2000000000';
    const maxPriorityFeePerGas = '1000000000';
    const tokenUnits = '5000056';
    return {
        scope: { binding, id: scopeId(selected, origin, binding, false), origin, offline: false,
            timestamp: environment === 'mainnet' ? null : new Date(Date.now() + 3600000).toISOString() },
        item: { address, index: 8, ref: 'c'.repeat(64), request_ref: 'd'.repeat(64), version: 1, credited: true,
            ...(binding.merchant_id === 'channel' ? { merchant_id: '8', assignment_id: '35' } : {}),
            review: false, status: 'credited', evidence: [{ tx_hash, position, units: native ? sourceWei : tokenUnits }] },
        proofs: [{ tx_hash, position, height: 1234, block_hash: '0x' + 'a'.repeat(64) }], minimum: 12, step,
        target, contract: paymentToken, feeAddress: payer, from: funding ? payer : address, refund,
        snapshot: { sourceWei, tokenUnits: native || refund ? '0' : tokenUnits, sourceNonce: refund ? 4 : 3, feeNonce: 12,
            feeWei: '1000000000000000', gasLimit: native || refund ? 21000 : 90000, maxFeePerGas, maxPriorityFeePerGas },
        gasLimit: step === 'token' ? 90000 : 21000, maxFeePerGas, maxPriorityFeePerGas,
        nonce: funding ? 12 : refund ? 4 : 3,
        units: { eth: '999958000000000000', fund: '170000000000000', token: tokenUnits, refund: '58000000000000' }[step],
        maxCost: '240000000000000', maxFunding: '180000000000000', funded: native || funding ? '0' : '170000000000000',
        spent: native || funding ? '0' : refund ? '111500000000000' : '31500000000000',
    };
}

function request(intent: EvmIntent): EvmSignRequest {
    return { kind: 'evm', intent, backup: Buffer.from(intent.scope.binding.environment === 'mainnet' ? productionBackup : backup),
        password, passphrase: setup.passphrase, expires: Date.now() + 120000 };
}

function sponsored(selected = wallet): EvmIntent {
    const intent = plan('token', selected);
    intent.sponsor = { delegate: '0x' + '71'.repeat(20), deadline: Math.floor(Date.now() / 1000) + 900 };
    intent.snapshot.sourceWei = intent.maxFunding = intent.spent = intent.funded = '0';
    intent.gasLimit = intent.snapshot.gasLimit = 300000;
    intent.maxCost = '692000000000000';
    intent.from = intent.feeAddress;
    intent.nonce = intent.snapshot.feeNonce;
    return intent;
}

test('Sepolia sponsorship uses the order authorization and an independent gas payer, with no native payment', async t => {
    t.mock.timers.enable({ apis: ['Date'], now: Date.now() });
    const intent = sponsored();
    const input = request(intent);
    const { revokeSignature, ...signed } = await signEvm(input);
    assert.ok(revokeSignature);
    assert.equal(verifyAuthorization({ chainId: 11155111, address: ZeroAddress, nonce: intent.snapshot.sourceNonce + 1 },
        revokeSignature), intent.item.address);
    assert.ok(!input.backup.some(Boolean));
    assert.deepEqual(Object.keys(signed).sort(), ['raw', 'txid']);
    const tx = Transaction.from(signed.raw);
    assert.equal(tx.type, 4);
    assert.equal(tx.chainId, 11155111n);
    assert.equal(tx.from, treasury);
    assert.equal(tx.to, intent.item.address);
    assert.equal(tx.nonce, intent.snapshot.feeNonce);
    assert.equal(tx.value, 0n);
    assert.equal(tx.authorizationList?.length, 1);
    const authorization = tx.authorizationList![0]!;
    assert.equal(authorization.address, intent.sponsor!.delegate);
    assert.equal(authorization.chainId, tx.chainId);
    assert.equal(authorization.nonce, BigInt(intent.snapshot.sourceNonce));
    assert.equal(verifyAuthorization(authorization, authorization.signature), intent.item.address);
    assert.throws(() => verifyEvm({ ...intent, snapshot: { ...intent.snapshot, sourceNonce: 4 } }, signed));
    assert.throws(() => verifyEvm({ ...intent, sponsor: { ...intent.sponsor!, deadline: intent.sponsor!.deadline - 1 } }, signed));
    t.mock.timers.tick(900000);
    verifyEvmArchive(wallet, intent, signed);
    assert.throws(() => checkEvmIntent(wallet, intent));
    await assert.rejects(signEvm(request(intent)));
});

test('sponsorship rejects mixed modes, unrelated keys, overspending and stale or ambiguous approvals', async t => {
    t.mock.timers.enable({ apis: ['Date'], now: Date.now() });
    t.after(() => clearMainnet());
    const intent = sponsored();
    const { sponsor, snapshot } = intent;
    for (const delegate of [treasury, target, contract, intent.item.address, wallet.branches[2]!.addresses[0]!,
        wallet.branches[3]!.addresses[1]!, '0x' + '0'.repeat(40), target.toLowerCase()]) {
        assert.throws(() => checkEvmIntent(wallet, { ...intent, sponsor: { ...sponsor!, delegate } }));
    }
    for (const change of [
        { step: 'fund' as const }, { from: intent.item.address }, { nonce: snapshot.sourceNonce },
        { maxFunding: '1' }, { funded: '1' }, { spent: '1', maxCost: '692000000000001' }, { allowTopUp: false },
        { maxCost: '691999999999999' }, { snapshot: { ...snapshot, feeWei: '691999999999999' } },
        { gasLimit: 121000, snapshot: { ...snapshot, gasLimit: 121000 } },
        { maxCost: '692002000000000', gasLimit: 300001, snapshot: { ...snapshot, gasLimit: 300001 } },
        { snapshot: { ...snapshot, fundingGasLimit: 30000 } }, { units: '1' }, { proofs: [] },
        { sponsor: { ...sponsor!, deadline: sponsor!.deadline + 1 } }, { sponsor: { ...sponsor!, arbitrary: true } },
    ]) assert.throws(() => checkEvmIntent(wallet, { ...intent, ...change }));
    const mainnet = sponsored(production);
    activateMainnet(mainnet.scope, { auto: true, fund: true, delegate: false });
    await assert.rejects(signEvm(request(mainnet)), /Sepolia/);
});

test('the fee account is a distinct hardened Sepolia account and does not change the original backup format', () => {
    assert.equal(feeAddress(phrase, setup.passphrase), treasury);
    assert.equal(wallet.feeAddress, treasury);
    assert.ok(!JSON.stringify(wallet.payload).includes(treasury));
    assert.notEqual(feeAddress(phrase, ''), treasury);
    assert.equal(feeAddress(phrase, setup.passphrase, 'mainnet'), feeAccounts(production).feeAddress);
    assert.equal(newDraft({ ...setup, environment: 'mainnet' }).feeAddress, undefined);
});

for (const step of ['eth', 'fund', 'token', 'refund'] as const) {
    test('Sepolia ' + step + ' recovers the exact signer and permits only the approved EIP-1559 output', async () => {
        const intent = plan(step);
        const payload = request(intent);
        const result = await signEvm(payload);
        assert.ok(!payload.backup.some(Boolean));
        assert.deepEqual(Object.keys(result).sort(), ['raw', 'txid']);
        verifyEvm(intent, result);
        const tx = Transaction.from(result.raw);
        const account = step === 'eth' ? "2'/0/8" : step === 'fund' ? "4'/0/0" : "3'/0/8";
        const expected = HDNodeWallet.fromPhrase(phrase, setup.passphrase, "m/44'/60'/" + account);
        assert.equal(tx.from, expected.address);
        assert.equal(tx.type, 2);
        assert.equal(tx.chainId, 11155111n);
        assert.equal(tx.nonce, step === 'fund' ? 12 : step === 'refund' ? 4 : 3);
        assert.deepEqual(tx.accessList, []);
        assert.equal(tx.maxFeePerGas, 2000000000n);
        assert.equal(tx.maxPriorityFeePerGas, 1000000000n);
        assert.equal(tx.gasLimit, step === 'token' ? 90000n : 21000n);
        assert.equal(tx.to, { eth: target, token: contract, fund: intent.item.address, refund: treasury }[step]);
        assert.equal(tx.value, step === 'token' ? 0n : BigInt(intent.units));
        assert.equal(tx.data, step === 'token' ? '0xa9059cbb' + target.slice(2).toLowerCase().padStart(64, '0') +
            (5000056).toString(16).padStart(64, '0') : '0x');
        const sig = getBytes(tx.signature!.serialized).slice(0, 64);
        assert.ok(secp256k1.verify(sig, keccak_256(getBytes(tx.unsignedSerialized)), getBytes(expected.publicKey),
            { prehash: false, lowS: true }));
        assert.equal(result.txid, keccak256(result.raw));
    });
}

function deny(step: EvmStep, ...changes: ((intent: EvmIntent) => void)[]): void {
    for (const change of changes) {
        const intent = plan(step);
        change(intent);
        assert.throws(() => checkEvmIntent(wallet, intent), String(change));
    }
}

test('offline, mainnet, mixed merchant or stale evidence cannot enter the signer', () => {
    deny('eth', i => i.scope.offline = true, i => i.scope.binding.merchant_id = '9', i => i.scope.origin = 'https://other.test',
        i => i.scope.binding.network = 'ethereum-mainnet', i => i.scope.binding.path = "m/44'/60'/4'/0",
        i => i.item.index++, i => i.item.credited = false, i => i.item.review = true, i => i.item.status = 'pending',
        i => i.proofs[0]!.tx_hash = 'a'.repeat(64), i => i.proofs[0]!.block_hash = '0x' + '0'.repeat(64),
        i => i.proofs[0]!.position = 'native:1', i => i.proofs.length = 0, i => i.minimum = 0,
        i => i.item.evidence[0]!.units = '9007199254740993', i => i.item.evidence.push(i.item.evidence[0]!));
    deny('token', i => i.scope.binding.owner = 'user:43', i => i.scope.binding.merchant_id = '9',
        i => i.contract = '0x' + '22'.repeat(20), i => i.target = contract, i => i.item.address = plan('eth').item.address);
});

test('ETH and token amounts, gas limits, priority fees, nonces and destinations are constrained independently', () => {
    deny('eth', i => i.target = i.item.address, i => i.target = treasury, i => i.target = '0x' + '0'.repeat(40),
        i => i.target = target.toLowerCase(), i => i.target = wallet.branches[3]!.addresses[0]!,
        i => i.feeAddress = i.item.address, i => i.from = treasury, i => i.nonce++, i => i.snapshot.tokenUnits = '1',
        i => i.units = '999958000000000001', i => i.gasLimit++, i => i.snapshot.sourceNonce = i.nonce = -1,
        i => i.maxCost = '100000000000000001', i => i.maxCost = '41999999999999', i => i.units = '01',
        i => i.snapshot.maxPriorityFeePerGas = i.maxPriorityFeePerGas = '0',
        i => i.snapshot.maxFeePerGas = i.maxFeePerGas = '500000000001', i => i.maxPriorityFeePerGas = '3000000000',
        i => { i.snapshot.sourceWei = i.item.evidence[0]!.units = '420000000000000'; i.units = '378000000000000'; });
    deny('token', i => i.units = '1', i => i.snapshot.tokenUnits = '5000057', i => i.snapshot.sourceWei = '179999999999999',
        i => i.snapshot.gasLimit = i.gasLimit = 200001, i => i.maxCost = '211499999999999', i => i.nonce = i.snapshot.feeNonce,
        i => Object.assign(i, { data: '0x095ea7b3' }));
});

test('a second ETH signature cannot include leftover gas, a previously consumed receipt, or a changed nonce', () => {
    const intent = plan('eth');
    const prior = { height: 1200, blockHash: '0x' + 'e'.repeat(64), txid: '0x' + 'd'.repeat(64), nonce: 3,
        remainingWei: '3242', startHeight: 1100, consumed: ['2'.repeat(64) + ':native:0'] };
    intent.previousSweep = prior;
    intent.snapshot.sourceWei = String(BigInt(intent.snapshot.sourceWei) + 3242n);
    checkEvmIntent(wallet, intent);
    assert.throws(() => checkEvmIntent(wallet, { ...intent, units: String(BigInt(intent.units) + 3242n) }));
    for (const changes of [{ nonce: 4 }, { remainingWei: '3243' }, { startHeight: 1235 },
        { consumed: [] }, { consumed: ['2'.repeat(64) + ':log:2'] }, { height: intent.proofs[0]!.height, blockHash: '0x' + '1'.repeat(64) },
        { consumed: [intent.item.evidence[0]!.tx_hash + ':native:0'] }, { metadata: 'forged' }]) {
        assert.throws(() => checkEvmIntent(wallet, { ...intent, previousSweep: { ...prior, ...changes } }));
    }
});

test('only the exact token deficit is eligible for fee funding and only proven economical gas can return', () => {
    deny('fund', i => i.funded = '1', i => i.spent = '1', i => i.units = '170000000000001',
        i => i.maxFunding = '169999999999999', i => i.maxFunding = '50000000000000001', i => i.maxCost = '221999999999999',
        i => i.snapshot.feeWei = '211999999999999', i => i.nonce = i.snapshot.sourceNonce, i => i.from = i.item.address);
    deny('refund', i => i.funded = '99999999999999', i => i.refund = false, i => i.snapshot.tokenUnits = '1',
        i => { i.snapshot.sourceWei = '84000000000000'; i.units = '42000000000000'; });
});

test('the signer checks explicit top-up authorization and both cumulative budgets independently', () => {
    const intent = plan('fund');
    intent.allowTopUp = true;
    intent.funded = '10000000000000';
    intent.spent = '18000000000000';
    checkEvmIntent(wallet, intent);
    for (const changes of [
        { allowTopUp: false }, { maxFunding: '179999999999999' }, { maxCost: '239999999999999' },
        { spent: '0' }, { funded: '0' }, { funded: '10000000000001', maxFunding: '190000000000000' },
    ]) {
        assert.throws(() => checkEvmIntent(wallet, { ...intent, ...changes }));
    }
    deny('eth', i => i.allowTopUp = true);
});

test('modified signatures, identifiers, approve calldata and changed payees fail even after rehashing', async () => {
    const intent = plan('token');
    const signed = await signEvm(request(intent));
    assert.throws(() => verifyEvm(intent, { ...signed, txid: '0x' + '1'.repeat(64) }));
    const tx = Transaction.from(signed.raw);
    for (const raw of [
        signed.raw.replace('a9059cbb', '095ea7b3'),
        signed.raw.replace(contract.slice(2), '22'.repeat(20)),
        signed.raw.replace(target.slice(2).toLowerCase(), '33'.repeat(20)),
        signed.raw.slice(0, -2) + (signed.raw.endsWith('01') ? '02' : '01'),
    ]) {
        assert.notEqual(raw, tx.serialized);
        assert.throws(() => verifyEvm(intent, { raw, txid: keccak256(raw) }));
    }
});

test('wrong credentials, an expired authorization or a forged fee account prevents signing and wipes the backup copy', async () => {
    for (const change of [
        (q: EvmSignRequest) => q.password += '!',
        (q: EvmSignRequest) => q.passphrase += '!',
        (q: EvmSignRequest) => q.expires = Date.now() - 1,
        (q: EvmSignRequest) => q.intent.scope.timestamp = new Date(0).toISOString(),
        (q: EvmSignRequest) => q.intent.feeAddress = q.intent.from = wallet.branches[2]!.addresses[1]!,
    ]) {
        const payload = request(plan('fund'));
        change(payload);
        await assert.rejects(signEvm(payload));
        assert.ok(!payload.backup.some(Boolean));
    }
});

for (const step of ['eth', 'fund', 'token', 'refund'] as const) {
    test('Ethereum ' + step + ' uses a dedicated mainnet branch and exact local approval', async t => {
        t.after(() => clearMainnet());
        const intent = plan(step, production);
        const { scope } = intent;
        assert.throws(() => checkEvmIntent(production, intent));
        activateMainnet(scope, { auto: false, fund: step === 'fund', delegate: false });
        const tx = Transaction.from((await signEvm(request(intent))).raw);
        const branch = step === 'eth' ? "0'/0/8" : step === 'fund' ? "5'/0/0" : "1'/0/8";
        const payer = HDNodeWallet.fromPhrase(phrase, setup.passphrase, "m/44'/60'/5'/0/0").address;
        assert.equal(tx.chainId, 1n);
        assert.equal(tx.from, HDNodeWallet.fromPhrase(phrase, setup.passphrase, "m/44'/60'/" + branch).address);
        assert.equal(tx.to!.toLowerCase(), { eth: target, token: contracts('mainnet').ethereum,
            fund: intent.item.address, refund: payer }[step].toLowerCase());
        assert.notEqual(payer, treasury);
        assert.throws(() => checkEvmIntent(production, { ...intent, contract }));
        assert.throws(() => checkEvmIntent(production, { ...intent, feeAddress: treasury }));
        assert.throws(() => checkEvmIntent(production, { ...intent, minimum: 11 }));
        assert.throws(() => checkEvmIntent(wallet, intent));
        const changed = structuredClone(intent);
        changed.scope.binding.owner = 'user:88';
        changed.scope.id = scopeId(production, origin, changed.scope.binding, false);
        assert.throws(() => checkEvmIntent(production, changed));
        clearMainnet();
        await assert.rejects(signEvm(request(intent)));
    });
}

for (const step of ['eth', 'fund', 'token'] as const) {
    test('automatic mainnet ' + step + ' signing needs a separate live grant and cannot substitute a payer', async t => {
        t.after(() => clearMainnet());
        const intent = plan(step, production);
        const { scope, maxCost } = intent;
        const funding = step === 'fund';
        const maxFunding = intent.maxFunding = funding ? intent.maxFunding : '0';
        if (!funding) intent.funded = intent.spent = '0';
        const units = intent.item.evidence[0]!.units;
        const settings = { target, nodeUrl: 'https://node.example.test', minimum: '1', maxAmount: units, dailyAmount: units,
            maxCost, dailyCost: maxCost, maxFunding, dailyFunding: maxFunding, maxDelegate: '0',
            nativePrice: step === 'eth' ? '0' : '500000000', maxFeeBps: 300, maxRate: 0, confirmations: 12,
            intervalMinutes: 3, durationMinutes: 15 };
        activateMainnet(scope, { auto: false, fund: funding, delegate: false });
        assert.throws(() => makePolicy(production, scope, settings));
        activateMainnet(scope, { auto: true, fund: funding, delegate: false });
        const policy = makePolicy(production, scope, settings);
        const key = randomBytes(32);
        const envelope = await autoGrant({ kind: 'autoGrant', policy, key: Buffer.from(key),
            backup: Buffer.from(productionBackup), password, passphrase: setup.passphrase });
        const sign = (intent: EvmIntent) => autoSign({ kind: 'autoSign', key: Buffer.from(key), policy, ...envelope,
            request: { kind: 'evm', intent, backup: Buffer.alloc(0), password: '', passphrase: '', expires: Date.now() + 90000 } });
        const result = await sign(intent);
        assert.ok('raw' in result);
        verifyEvm(intent, result);
        await assert.rejects(sign({ ...intent, feeAddress: treasury }));
        activateMainnet(scope, { auto: funding, fund: false, delegate: false });
        await assert.rejects(sign(intent));
    });
}
