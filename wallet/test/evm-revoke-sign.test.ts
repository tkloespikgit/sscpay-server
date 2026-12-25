import assert from 'node:assert/strict';
import { randomBytes } from 'node:crypto';
import { test } from 'node:test';
import { getBytes, HDNodeWallet, keccak256, Transaction, verifyAuthorization, ZeroAddress } from 'ethers';
import { encryptBackup } from '../src/core/backup.js';
import { revokeGas, type RevokeGrantRequest, type RevokeItem, type RevokePlan, type RevokeSignRequest } from '../src/core/evm-revoke.js';
import { revokeAuthorization, revokeGrant, signRevoke, verifyRevokeBatch, verifyRevokeItem } from '../src/core/evm-revoke-sign.js';
import { signSponsored } from '../src/core/evm-sponsor.js';
import type { EvmIntent } from '../src/core/evm.js';
import { feePath } from '../src/core/hd.js';
import { localSource } from '../src/core/local-source.js';
import { hash } from '../src/core/sync-protocol.js';
import { scopeId } from '../src/core/sync-store.js';
import { InputError, newDraft } from '../src/core/wallet.js';

const passphrase = 'local passphrase';
const password = 'local test only';
const wallet = newDraft({ name: '授权清除测试', environment: 'testnet', passphrase });
const backup = await encryptBackup(wallet.payload, password);
const walletId = wallet.summary.id;
const branch = wallet.branches[3]!;
const payer = HDNodeWallet.fromPhrase(wallet.payload.phrase, passphrase, feePath('testnet', 'ETH'));
const contract = '0x' + '11'.repeat(20);
const delegate = '0x' + '44'.repeat(20);
const target = '0x' + '55'.repeat(20);
const scope = localSource(wallet, { kind: 'scanLocal', fingerprint: branch.fingerprint, first: 2, last: 13,
    contractAddress: contract, nodeUrl: 'https://node.example.test' });
const origin = 'https://merchant.example.test';
const binding = { ...scope.binding, owner: 'merchant:1', merchant_id: '1', method_id: '2', ref: hash('paired') };
const paired = { binding, origin, offline: false, id: scopeId(wallet, origin, binding, false),
    timestamp: new Date(Date.now() + 300_000).toISOString() };
const key = randomBytes(32);

function item(index: number, selected = scope, implementation = delegate, treasury = target): RevokeItem {
    const order = HDNodeWallet.fromPhrase(wallet.payload.phrase, passphrase, branch.path + '/' + index);
    const tx_hash = hash('incoming:' + index);
    const units = '9007199254740993';
    const gas = { gasLimit: 180000, maxFeePerGas: '2000000000', maxPriorityFeePerGas: '1000000000' };
    const local = selected.origin === 'local';
    const intent: EvmIntent = {
        scope: selected, contract, target: treasury, minimum: 5, refund: false, from: payer.address, feeAddress: payer.address,
        sponsor: { delegate: implementation, deadline: Math.floor(Date.now() / 1000) + 300 },
        item: { ref: hash('item:' + index), request_ref: hash('request:' + index), index, address: order.address,
            status: local ? 'confirmed' : 'credited', credited: !local, review: false, version: 1,
            evidence: [{ tx_hash, position: 'log:2', units }] },
        proofs: [{ tx_hash, position: 'log:2', height: 1, block_hash: '0x' + '3'.repeat(64) }],
        step: 'token', units, ...gas, nonce: index, maxCost: '452000000000000', maxFunding: '0', funded: '0', spent: '0',
        snapshot: { ...gas, sourceWei: '0', sourceNonce: index - 2, feeNonce: index, feeWei: '452000000000000', tokenUnits: units },
    };
    const sourceKey = getBytes(order.privateKey);
    const feeKey = getBytes(payer.privateKey);
    try {
        const signed = signSponsored(intent, sourceKey, feeKey);
        return { id: hash('sweep:' + index), signed, intent, signature: revokeAuthorization(intent, sourceKey) };
    } finally {
        sourceKey.fill(0);
        feeKey.fill(0);
    }
}

function grant(): RevokeGrantRequest {
    return { kind: 'revokeGrant', key: Buffer.from(key), walletId, backup: Buffer.from(backup), password, passphrase, scope };
}

const original = grant();
const { sealed } = await revokeGrant(original);
const orders = [item(2), item(3)];
function request(items = orders): RevokeSignRequest {
    const plan: RevokePlan = { items: structuredClone(items), nonce: 14, gasLimit: revokeGas(items.length),
        maxFeePerGas: '1900000000', maxPriorityFeePerGas: '900000000' };
    return { kind: 'revokeSign', key: Buffer.from(key), sealed: Buffer.from(sealed), scope: structuredClone(items[0]!.intent.scope),
        walletId, expires: Date.now() + 60000, plan };
}

test('the in-memory fee grant signs exactly one self-payment with only the next zero-address authorizations', async () => {
    assert.ok(!original.key.some(Boolean) && !original.backup.some(Boolean));
    assert.ok(!Buffer.from(sealed).includes(Buffer.from(getBytes(payer.privateKey))));
    const input = request();
    const signed = await signRevoke(input);
    assert.ok(!input.key.some(Boolean));
    assert.deepEqual(Object.keys(signed).sort(), ['raw', 'txid']);
    verifyRevokeBatch({ plan: input.plan, signed });
    const tx = Transaction.from(signed.raw);
    assert.equal(tx.type, 4);
    assert.equal(tx.chainId, 11155111n);
    assert.equal(tx.from, payer.address);
    assert.equal(tx.to, payer.address);
    assert.equal(tx.nonce, 14);
    assert.equal(tx.value, 0n);
    assert.equal(tx.data, '0x');
    assert.deepEqual(tx.accessList, []);
    assert.equal(tx.gasLimit, 71000n);
    assert.equal(tx.authorizationList?.length, 2);
    for (const [i, auth] of tx.authorizationList!.entries()) {
        assert.equal(auth.chainId, 11155111n);
        assert.equal(auth.address, ZeroAddress);
        assert.equal(auth.nonce, BigInt(i + 1));
        assert.equal(verifyAuthorization(auth, auth.signature), orders[i]!.intent.item.address);
    }
});

test('the same test wallet can clear another scope after the original order and pairing expire, but never mix scopes', async t => {
    const payment = item(5, paired);
    const now = Date.now() + 3600_000;
    t.mock.method(Date, 'now', () => now);
    const input = request([payment]);
    verifyRevokeBatch({ plan: input.plan, signed: await signRevoke(input) });
    await assert.rejects(signRevoke(request([orders[0]!, payment])), InputError);
    await assert.rejects(signRevoke({ ...request([payment]), scope }), InputError);
    await assert.rejects(signRevoke({ ...input, key: Buffer.from(key), expires: now }), InputError);
});

test('the grant and signing requests reject substituted wallets, invalid envelopes and stale requests and erase copies', async () => {
    for (const change of [{ password: 'wrong' }, { walletId: 'a'.repeat(24) }, { key: Buffer.alloc(32) },
        { scope: { ...scope, binding: { ...scope.binding, network: 'ethereum-mainnet' } } }]) {
        const input = { ...grant(), ...change };
        await assert.rejects(revokeGrant(input), InputError);
        assert.ok(!input.key.some(Boolean) && !input.backup.some(Boolean));
    }
    for (const change of [{ key: randomBytes(32) }, { walletId: 'b'.repeat(24) }, { sealed: randomBytes(sealed.length) },
        { expires: Date.now() - 1 }, { expires: Date.now() + 300_000 }]) {
        const input = { ...request(), ...change };
        await assert.rejects(signRevoke(input), InputError);
        assert.ok(!input.key.some(Boolean));
    }
});

test('revocation rejects foreign leaves, forged sweeps, mixed delegates, duplicate items and excessive prices', async () => {
    assert.throws(() => revokeAuthorization(orders[0]!.intent, getBytes(payer.privateKey)), InputError);
    for (const change of [
        { id: 'bad' }, { signature: orders[1]!.signature }, { signed: orders[1]!.signed },
        { signed: { ...orders[0]!.signed, txid: '0x' + '0'.repeat(64) } },
    ]) assert.throws(() => verifyRevokeItem({ ...orders[0]!, ...change }), InputError);
    const otherTreasury = item(4, scope, delegate, '0x' + '67'.repeat(20));
    await assert.rejects(signRevoke(request([orders[0]!, otherTreasury])), InputError);
    const alternative = item(4, scope, '0x' + '66'.repeat(20));
    await assert.rejects(signRevoke(request([orders[0]!, alternative])), InputError);
    const reject = async (...mutations: ((plan: RevokePlan) => void)[]) => {
        for (const mutate of mutations) {
            const input = request();
            mutate(input.plan);
            await assert.rejects(signRevoke(input), InputError, String(mutate));
            assert.ok(!input.key.some(Boolean));
        }
    };
    await reject(p => p.items[0]!.id = p.items[1]!.id, p => p.items[0] = p.items[1]!,
        p => p.items[0]!.intent.item.index++, p => p.items[0]!.intent.snapshot.sourceNonce++,
        p => p.items[0]!.intent.maxCost = '451999999999999', p => p.items[1]!.intent.snapshot.feeWei = '451999999999999',
        p => p.items[1]!.intent.scope.binding.network = 'ethereum-mainnet', p => p.items.length = 0,
        p => { p.items.length = 11; p.gasLimit = revokeGas(11); },
        p => p.nonce = 3, p => p.gasLimit++, p => p.maxFeePerGas = '2000000001',
        p => p.maxPriorityFeePerGas = '1000000001', p => p.maxPriorityFeePerGas = '0');
});

test('the wire verifier rejects re-signed transfers, data and changed or missing clearances', async () => {
    const requestData = request();
    const { plan } = requestData;
    const signed = await signRevoke(requestData);
    const reject = (...mutations: ((tx: Transaction) => void)[]) => {
        for (const mutate of mutations) {
            const tx = Transaction.from(signed.raw);
            mutate(tx);
            tx.signature = payer.signingKey.sign(tx.unsignedHash);
            const raw = tx.serialized;
            assert.throws(() => verifyRevokeBatch({ plan, signed: { raw, txid: keccak256(raw) } }), InputError, String(mutate));
        }
    };
    reject(tx => tx.to = target, tx => tx.value = 1n, tx => tx.data = '0x00', tx => tx.chainId = 1n,
        tx => tx.nonce++, tx => tx.authorizationList!.reverse(), tx => tx.authorizationList!.pop(),
        tx => tx.authorizationList![0]!.address = delegate, tx => tx.authorizationList![0]!.chainId = 0n,
        tx => tx.authorizationList![0]!.nonce++, tx => tx.accessList = [{ address: target, storageKeys: [] }]);
});
