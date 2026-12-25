import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import {
    computeAddress, getBytes, hashAuthorization, id, Interface, keccak256, Signature, SigningKey, Transaction,
    verifyAuthorization, verifyTypedData,
} from 'ethers';
import { sponsorCodeHash, sponsorRuntime, sponsorSourceHash } from '../src/core/evm-sponsor-code.js';
import { signSponsored, verifySponsored, verifySponsoredTransfer } from '../src/core/evm-sponsor.js';
import type { EvmIntent } from '../src/core/evm.js';

const owner = new SigningKey(id('order account for local sponsor tests'));
const payer = new SigningKey(id('fee account for local sponsor tests'));
const source = computeAddress(owner);
const executor = computeAddress(payer);
const token = '0x' + '12'.repeat(20);
const target = '0x' + '34'.repeat(20);
const delegate = '0x' + '56'.repeat(20);
const chainId = 11155111n;
const abi = new Interface(['function sweep(address,address,uint256,uint256,uint256,uint8,bytes32,bytes32)']);

function plan(): EvmIntent {
    const tx_hash = '1'.repeat(64);
    const units = '9007199254740993';
    const gas = { gasLimit: 250000, maxFeePerGas: '2000000000', maxPriorityFeePerGas: '1000000000' };
    return {
        sponsor: { delegate, deadline: Math.floor(Date.now() / 1000) + 600 },
        scope: { id: '1'.repeat(64), origin: 'https://merchant.example.test', offline: false,
            timestamp: new Date(Date.now() + 3600000).toISOString(),
            binding: { ref: 'a'.repeat(64), version: 1, owner: 'merchant:8', merchant_id: '8', method_id: '4',
                environment: 'testnet', network: 'ethereum-sepolia', asset: 'USDT', script: 'eip55', path: "m/44'/60'/3'/0",
                source_fingerprint: '2'.repeat(64), contract_address: token } },
        item: { ref: 'b'.repeat(64), request_ref: 'c'.repeat(64), version: 1, index: 8, address: source, status: 'credited',
            credited: true, review: false, evidence: [{ tx_hash, position: 'log:1', units }] },
        proofs: [{ tx_hash, position: 'log:1', height: 1234, block_hash: '0x' + '2'.repeat(64) }],
        minimum: 12, step: 'token', target, contract: token, refund: false, from: executor, feeAddress: executor, units,
        snapshot: { ...gas, sourceWei: '0', tokenUnits: units, feeWei: '500000000000000', sourceNonce: 0, feeNonce: 17 },
        ...gas, nonce: 17, maxCost: '500000000000000', maxFunding: '0', funded: '0', spent: '0',
    };
}

function sign(intent: EvmIntent) {
    return signSponsored(intent, getBytes(owner.privateKey), getBytes(payer.privateKey));
}

test('the Sepolia runtime pin and source digest match the checked-in contract', () => {
    assert.equal(id(readFileSync(new URL('../../src/core/RestrictedSweep.sol', import.meta.url), 'utf8')), sponsorSourceHash);
    assert.equal(keccak256(sponsorRuntime), sponsorCodeHash);
});

test('Sepolia sponsor binds the order delegation and typed sweep to different nonces and a single fee payer', () => {
    const intent = plan();
    const signed = sign(intent);
    verifySponsored(intent, signed);
    const tx = Transaction.from(signed.raw);
    const amount = BigInt(intent.units);
    const deadline = BigInt(intent.sponsor!.deadline);
    verifySponsoredTransfer(tx, source, token, target, amount);
    assert.equal(signed.txid, keccak256(signed.raw));
    assert.equal(tx.type, 4);
    assert.equal(tx.chainId, chainId);
    assert.equal(tx.from, executor);
    assert.equal(tx.nonce, 17);
    assert.equal(tx.to, source);
    assert.equal(tx.value, 0n);
    assert.equal(tx.gasLimit, 250000n);
    assert.deepEqual(tx.accessList, []);
    assert.equal(tx.authorizationList?.length, 1);
    const auth = tx.authorizationList![0]!;
    assert.equal(auth.address, delegate);
    assert.equal(auth.chainId, chainId);
    assert.equal(auth.nonce, 0n);
    assert.equal(verifyAuthorization(auth, auth.signature), source);
    const [asset, recipient, units, nonce, expiry, v, r, s] = abi.decodeFunctionData('sweep', tx.data);
    assert.deepEqual([asset, recipient, units, nonce, expiry], [token, target, amount, 0n, deadline]);
    const signature = Signature.from({ v: Number(v), r, s });
    const domain = { name: 'RestrictedSweep', version: '1', chainId, verifyingContract: source };
    const types = { Sweep: [
        { name: 'executor', type: 'address' }, { name: 'token', type: 'address' }, { name: 'target', type: 'address' },
        { name: 'amount', type: 'uint256' }, { name: 'nonce', type: 'uint256' }, { name: 'deadline', type: 'uint256' },
    ] };
    const message = { executor, token, target, amount, nonce, deadline };
    assert.equal(verifyTypedData(domain, types, message, signature), source);
    assert.notEqual(verifyTypedData(domain, types, { ...message, executor: delegate }, signature), source);
});

test('sponsor refuses native ETH, mainnet, mismatched keys, top-ups, stale orders and changed budgets', t => {
    let now = Math.floor(Date.now() / 1000);
    t.mock.method(Date, 'now', () => now * 1000);
    const intent = plan();
    assert.throws(() => signSponsored(intent, getBytes(payer.privateKey), getBytes(owner.privateKey)));
    const reject = (...changes: ((i: EvmIntent) => void)[]) => {
        for (const change of changes) {
            const modified = plan();
            change(modified);
            assert.throws(() => sign(modified), String(change));
        }
    };
    reject(i => i.scope.binding.network = 'ethereum-mainnet', i => i.scope.binding.environment = 'mainnet',
        i => i.scope.binding.asset = 'ETH', i => i.step = 'eth', i => i.step = 'fund', i => i.refund = true,
        i => i.sponsor!.delegate = source, i => i.sponsor!.delegate = target, i => i.sponsor!.delegate = token,
        i => i.sponsor!.deadline = now, i => i.sponsor!.deadline = now + 901, i => i.maxFunding = '1',
        i => i.allowTopUp = true, i => i.snapshot.feeNonce++, i => i.snapshot.sourceNonce = -1,
        i => i.snapshot.feeWei = '499999999999999', i => i.maxCost = '499999999999999', i => i.units = '1');
    const signed = sign(intent);
    now += 601;
    assert.throws(() => sign(intent));
    verifySponsored(intent, signed);
});

test('even a valid payer signature cannot replace the approved calldata, authorization, or wire fields', () => {
    const intent = plan();
    intent.snapshot.sourceNonce = 9;
    const signed = sign(intent);
    assert.throws(() => verifySponsored(intent, { ...signed, txid: id('wrong hash') }));
    const reject = (change: (tx: Transaction) => void, historical = true) => {
        const tx = Transaction.from(signed.raw);
        change(tx);
        tx.signature = payer.sign(tx.unsignedHash);
        const raw = tx.serialized;
        assert.throws(() => verifySponsored(intent, { raw, txid: keccak256(raw) }), String(change));
        if (historical) assert.throws(() => verifySponsoredTransfer(tx, source, token, target, BigInt(intent.units)), String(change));
    };
    reject(tx => tx.value = 1n);
    reject(tx => tx.chainId = 1n);
    reject(tx => tx.to = token);
    reject(tx => tx.accessList = [{ address: target, storageKeys: [] }]);
    reject(tx => tx.authorizationList = []);
    reject(tx => tx.authorizationList = [...tx.authorizationList!, ...tx.authorizationList!]);
    reject(tx => tx.authorizationList![0]!.signature = payer.sign(hashAuthorization(tx.authorizationList![0]!)));
    reject(tx => tx.authorizationList![0]!.chainId = 0n);
    reject(tx => tx.data += '00');
    for (const [index, replacement] of [delegate, delegate, 1n, 10n, 1n, 1, id('bad r'), id('bad s')].entries()) {
        reject(tx => {
            const args = [...abi.decodeFunctionData('sweep', tx.data)];
            args[index] = replacement;
            tx.data = abi.encodeFunctionData('sweep', args);
        });
    }
    reject(tx => tx.nonce++, false);
    reject(tx => tx.gasLimit++, false);
    reject(tx => tx.maxFeePerGas = 3_000_000_000n, false);
    const wrong = structuredClone(intent);
    wrong.sponsor!.deadline++;
    assert.throws(() => verifySponsored(wrong, signed));
    wrong.sponsor = { ...intent.sponsor!, delegate: '0x' + '77'.repeat(20) };
    assert.throws(() => verifySponsored(wrong, signed));
});
