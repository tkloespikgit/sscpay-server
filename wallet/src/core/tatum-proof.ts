import { createHash } from 'node:crypto';
import { InputError } from './wallet.js';

// Core bounds the transaction count by block weight / minimum transaction weight.
// One requested txid has at most one sibling per level, hence at most 16 hashes
// and 31 traversal bits. Both CompactSize counts must fit in one byte.
const maxTransactions = Math.floor(4_000_000 / (4 * 60));
const maxDepth = Math.ceil(Math.log2(maxTransactions));
const maxBytes = 80 + 4 + 1 + (maxDepth + 1) * 32 + 1 + Math.ceil((2 * maxDepth + 1) / 8);
const zero = Buffer.alloc(32);

function check(condition: unknown): asserts condition {
    if (!condition) throw new InputError('无法核实交易的区块包含证明。');
}

function digest(bytes: Buffer): Buffer {
    const first = createHash('sha256').update(bytes).digest();
    return createHash('sha256').update(first).digest();
}

function display(bytes: Buffer): string {
    return Buffer.from(bytes).reverse().toString('hex');
}

// Decode the CMerkleBlock returned by gettxoutproof [[txid], blockHash].
// The caller separately checks the canonical block at that height and excludes coinbase.
export function tatumProof(hex: string, txid: string, blockHash: string): {
    pos: number; merkle: string[]; merkleRoot: string; header: string;
} {
    check(typeof hex === 'string' && hex.length >= 2 * 119 && hex.length <= 2 * maxBytes &&
        hex.length % 2 === 0 && /^[0-9a-f]+$/i.test(hex));
    for (const id of [txid, blockHash]) {
        check(typeof id === 'string' && /^[0-9a-f]{64}$/.test(id) && !/^0+$/.test(id));
    }
    const bytes = Buffer.from(hex, 'hex');
    const header = bytes.subarray(0, 80);
    check(display(digest(header)) === blockHash);
    const total = bytes.readUInt32LE(80);
    check(total > 0 && total <= maxTransactions);
    const depth = Math.ceil(Math.log2(total));
    const count = bytes[84]!;
    check(count > 0 && count <= total && count <= depth + 1);
    const end = 85 + count * 32;
    const flags = bytes.subarray(end + 1);
    check(flags.length > 0 && flags.length === bytes[end] && flags.length <= Math.ceil((2 * depth + 1) / 8));

    const merkle: string[] = [];
    let offset = 85;
    let bits = 0;
    let pos = -1;
    function visit(level: number, index: number): { hash: Buffer; matched: boolean } {
        check(bits < flags.length * 8);
        const matched = (flags[bits >> 3]! & (1 << (bits % 8))) !== 0;
        bits++;
        if (!matched || level === 0) {
            check(offset < end);
            const hash = bytes.subarray(offset, offset + 32);
            offset += 32;
            check(!hash.equals(zero));
            if (matched) {
                check(pos === -1 && display(hash) === txid);
                pos = index;
            }
            return { hash, matched };
        }

        const left = visit(level - 1, index * 2);
        const width = Math.ceil(total / 2 ** (level - 1));
        const right = index * 2 + 1 < width ? visit(level - 1, index * 2 + 1) : undefined;
        // Each expanded node must lead to exactly one match. Only a missing
        // right child is duplicated, without consuming a hash or flag bit.
        check(left.matched !== !!right?.matched);
        if (right) check(!left.hash.equals(right.hash));
        const rightHash = right?.hash ?? left.hash;
        merkle.push(display(left.matched ? rightHash : left.hash));
        return { hash: digest(Buffer.concat([left.hash, rightHash])), matched };
    }
    const root = visit(depth, 0);
    check(pos >= 0 && pos < total && merkle.length === depth && offset === end && Math.ceil(bits / 8) === flags.length);
    check(bits % 8 === 0 || (flags.at(-1)! >> (bits % 8)) === 0);
    check(root.hash.equals(header.subarray(36, 68)));
    return { pos, merkle, merkleRoot: display(root.hash), header: header.toString('hex') };
}
