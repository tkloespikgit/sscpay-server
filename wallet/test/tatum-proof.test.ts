import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { test } from 'node:test';
import { mainnetGenesis, networkGenesis } from '../src/core/mainnet.js';
import { tatumProof } from '../src/core/tatum-proof.js';
import { InputError } from '../src/core/wallet.js';

function reverse(hex: string): string {
    return Buffer.from(hex, 'hex').reverse().toString('hex');
}

function digest(hex: string): string {
    const first = createHash('sha256').update(hex, 'hex').digest();
    return createHash('sha256').update(first).digest('hex');
}

function uint32(n: number): string {
    const bytes = Buffer.alloc(4);
    bytes.writeUInt32LE(n);
    return bytes.toString('hex');
}

// Bitcoin developer reference, seven-transaction merkleblock example.
// https://developer.bitcoin.org/reference/p2p_networking.html#merkleblock
const btcHeader = '0100000082bb869cf3a793432a66e826e05a6fc37469f8efb7421dc88067010000000000' +
    '7f16c5962e8bd963659c793ce370d95f093bc7e367117b3c30c1f8fdd0d9728776381b4d4c86041b554b8529';
const block = '000000000000b731f2eef9e8c63173adfb07e41bd53eb0ef0a6b720d6cb6dea4';
const left = '3612262624047ee87660be1a707519a443b1c1ce3d248cbfc6c15870f6c5daa2';
const leaf = '019f5b01d4195ecbc9398fbf3c3b1fa9bb3183301d7a1fb3bd174fcfa40a2b65';
const sibling = '41ed70551dd7e841883ab8f0b16bf04176b7d1480e4f0af9f3d4c3595768d068';
const right = '20d2a7bc994987302e5b1ac80fc425fe25f8b63169ea78e68fbaaefa59379bbf';
const hashes = left + leaf + sibling + right;
const btcProof = btcHeader + '0700000004' + hashes + '011d';
const txid = reverse(leaf);

test('Bitcoin Core proof yields a display-order Esplora branch from the matched leaf to the header', () => {
    const expected = { pos: 4, merkle: [sibling, right, left].map(reverse),
        merkleRoot: reverse(btcHeader.slice(72, 136)), header: btcHeader };
    assert.deepEqual(tatumProof(btcProof, txid, block), expected);
    assert.deepEqual(tatumProof(btcProof.toUpperCase(), txid, block), expected);
});

test('Litecoin Core block identifiers and single-transaction trees use the serialized 80-byte header', () => {
    // Genesis constants from https://github.com/litecoin-project/litecoin/blob/master/src/chainparams.cpp
    const merkleRoot = '97ddfbbae6be97fd6cdf3e7ca13232a3afff2353e29badfab7f73011edd4ced9';
    for (const [time, nonce, hash] of [
        [1317972665, 2084524493, mainnetGenesis['litecoin-mainnet']],
        [1486949366, 293345, networkGenesis['litecoin-testnet']],
    ] as const) {
        const header = uint32(1) + '00'.repeat(32) + reverse(merkleRoot) + uint32(time) + uint32(0x1e0ffff0) + uint32(nonce);
        const proof = header + '0100000001' + reverse(merkleRoot) + '0101';
        assert.deepEqual(tatumProof(proof, merkleRoot, hash), { pos: 0, merkle: [], merkleRoot, header });
    }
});

function headerFor(root: string): string {
    return '00'.repeat(36) + root + '00'.repeat(12);
}

test('an odd last leaf produces an implicit sibling at each missing level', () => {
    const parent = digest(leaf + leaf);
    const root = digest(left + digest(parent + parent));
    const header = headerFor(root);
    const proof = header + '0500000002' + left + leaf + '011d';
    assert.deepEqual(tatumProof(proof, txid, reverse(digest(header))),
        { pos: 4, merkle: [txid, reverse(parent), reverse(left)], merkleRoot: reverse(root), header });
});

test('the maximum transaction count fits a single path with flags spanning four bytes', () => {
    const branch = Array.from({ length: 15 }, (_, i) => digest(uint32(i)));
    const root = branch.reduce((hash, other, i) => digest(i === 0 ? other + hash : hash + other), leaf);
    const header = headerFor(root);
    const hash = reverse(digest(header));
    const data = '10' + branch[0] + leaf + branch.slice(1).join('') + '04ff7f0100';
    assert.deepEqual(tatumProof(header + uint32(16666) + data, txid, hash),
        { pos: 1, merkle: branch.map(reverse), merkleRoot: reverse(root), header });
    assert.throws(() => tatumProof(header + uint32(16667) + data, txid, hash), InputError);
    assert.throws(() => tatumProof(header + uint32(16666) + data.slice(0, -2), txid, hash), InputError);
});

test('proofs must match the requested transaction, block identifier and committed root', () => {
    assert.throws(() => tatumProof(btcProof, reverse(sibling), block), InputError);
    assert.throws(() => tatumProof(btcProof, txid, reverse(block)), InputError);
    assert.throws(() => tatumProof(btcProof.replace(sibling, left), txid, block), InputError);
    assert.throws(() => tatumProof('ff' + btcProof.slice(2), txid, block), InputError);
    assert.throws(() => tatumProof(btcProof, txid.slice(2), block), InputError);
    assert.throws(() => tatumProof(btcProof, txid, block + '00'), InputError);
});

test('single-match decoding rejects malformed counts, omitted or excess data, unused bits and additional matches', () => {
    const tree = btcHeader + uint32(7);
    for (const malformed of [
        '', '00'.repeat(603), btcProof.slice(1), btcProof.slice(0, -2), btcProof + '00', 'xx' + btcProof.slice(2),
        btcHeader + uint32(0) + '04' + hashes + '011d', tree + '00' + hashes + '011d',
        tree + 'fd0400' + hashes + '011d', tree + '04' + hashes + 'fd01001d',
        tree + '04' + hashes + '021d00', tree + '04' + hashes + '001d',
        tree + '04' + hashes + '019d', tree + '04' + hashes + '0100',
        tree + '04' + hashes + '013d', tree + '04' + hashes + '011f',
        tree + '03' + hashes.slice(0, -64) + '011d', tree + '05' + hashes + left + '011d',
    ]) assert.throws(() => tatumProof(malformed, txid, block), InputError);
});

test('a supplied duplicate sibling cannot substitute for an absent right child', () => {
    const header = headerFor(digest(leaf + leaf));
    const proof = header + '0200000002' + leaf + leaf + '0105';
    assert.throws(() => tatumProof(proof, txid, reverse(digest(header))), InputError);
});
