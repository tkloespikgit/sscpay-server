import assert from 'node:assert/strict';
import { createHash, createPublicKey, verify } from 'node:crypto';
import { test } from 'node:test';
import { HDKey } from '@scure/bip32';
import { entropyToMnemonic } from '@scure/bip39';
import { wordlist } from '@scure/bip39/wordlists/english.js';
import { Address, NETWORK, OutScript, RawTx, Script, TEST_NETWORK } from '@scure/btc-signer';
import { RawOldTx } from '@scure/btc-signer/script.js';
import { deriveBranches, derivePublicAddress, type Branch } from '../src/core/hd.js';
import type { Spend, UtxoInput } from '../src/core/utxo.js';
import { quoteSpend, signSpend, signSpendWithBranch, verifySigned } from '../src/core/utxo-sign.js';

// Public BIP39 test material. The funding transactions do not exist on a network.
const phrase = entropyToMnemonic(new Uint8Array(32), wordlist);
const passphrase = 'TREZOR';
const other = entropyToMnemonic(new Uint8Array(32).fill(1), wordlist);
const hex = (value: Uint8Array) => Buffer.from(value).toString('hex');
const hash = (data: Uint8Array) => createHash('sha256').update(data).digest();
const doubleHash = (data: Uint8Array) => hash(hash(data));
const uint32 = (n: number) => { const data = Buffer.alloc(4); data.writeUInt32LE(n); return data; };
const uint64 = (n: bigint) => { const data = Buffer.alloc(8); data.writeBigUInt64LE(n); return data; };

function script(branch: Branch, address: string) {
    const main = branch.network.endsWith('-mainnet');
    const network = main ? NETWORK : TEST_NETWORK;
    const decoder = Address(branch.asset === 'LTC' && main ? { ...network, pubKeyHash: 0x30 } : network);
    return OutScript.encode(decoder.decode(address));
}

function funding(branch: Branch, index: number, units = '100000', coinbase = false): UtxoInput {
    const address = derivePublicAddress(branch, index);
    const base = {
        version: 2, lockTime: 0,
        inputs: [{
            txid: Buffer.alloc(32, coinbase ? 0 : index), index: coinbase ? 0xffffffff : 1,
            finalScriptSig: Buffer.from('0101', 'hex'), sequence: 0xffffffff,
        }],
        outputs: [
            { amount: 6000n, script: script(branch, branch.addresses[0]!) },
            { amount: BigInt(units), script: script(branch, address) },
        ],
    };
    const txid = hex(doubleHash(RawOldTx.encode(base)).reverse());
    const raw = hex(index % 2 ? RawTx.encode({ ...base, segwitFlag: true, witnesses: [[Buffer.from([1, 2])]] })
        : RawOldTx.encode(base));
    return { address, index, units, txid, vout: 1, raw };
}

// Independently serialize the two SIGHASH_ALL preimages. Verify the DER signatures with OpenSSL.
function checkSignature(spend: Spend, raw: string, i: number): void {
    const tx = RawTx.decode(Buffer.from(raw, 'hex'));
    const [sig, pub] = tx.witnesses?.[i] ?? Script.decode(tx.inputs[i]!.finalScriptSig);
    assert.ok(sig instanceof Uint8Array && pub instanceof Uint8Array);
    assert.equal(sig.at(-1), 1);
    const secpKey = createPublicKey({
        format: 'der', type: 'spki',
        key: Buffer.concat([Buffer.from('3036301006072a8648ce3d020106052b8104000a032200', 'hex'), pub]),
    });
    const code = Buffer.concat([Buffer.from('1976a914', 'hex'), createHash('ripemd160').update(hash(pub)).digest(), Buffer.from('88ac', 'hex')]);
    const outpoints = spend.inputs.map(v => Buffer.concat([Buffer.from(v.txid, 'hex').reverse(), uint32(v.vout)]));
    const seq = uint32(0xffffffff);
    const dest = tx.outputs[0]!;
    const output = Buffer.concat([uint64(dest.amount), Buffer.from([dest.script.length]), dest.script]);
    const preimage = spend.branch.asset === 'BTC'
        ? [doubleHash(Buffer.concat(outpoints)), doubleHash(Buffer.concat(outpoints.map(() => seq))),
            outpoints[i]!, code, uint64(BigInt(spend.inputs[i]!.units)), seq, doubleHash(output)]
        : [Buffer.from([outpoints.length]), ...outpoints.flatMap((outpoint, j) => [outpoint, i === j ? code : Buffer.of(0), seq]),
            Buffer.of(1), output];
    const first = hash(Buffer.concat([uint32(2), ...preimage, uint32(0), uint32(1)]));
    assert.ok(verify('sha256', first, secpKey, sig.subarray(0, -1)));
}

for (const environment of ['testnet', 'mainnet'] as const) {
    const branches = deriveBranches(phrase, passphrase, environment);
    const cold = deriveBranches(other, '', environment);
    for (const [i, branch] of branches.slice(0, 2).entries()) {
        const bitcoin = branch.asset === 'BTC';
        const name = branch.network;
        const target = cold[i]!.addresses[0]!;
        const first = funding(branch, 2);
        const second = funding(branch, 3, '90000');
        const spend: Spend = { branch, inputs: [first, second], target, rate: 2, maxRate: 3, maxFee: '1000' };
        if (environment === 'mainnet') {
            test(name + ' allows public estimates but refuses both private signing entry points', () => {
                assert.equal(quoteSpend(spend).total, '190000');
                const publicKey = HDKey.fromExtendedKey(branch.xpub);
                assert.throws(() => signSpend(spend, phrase, passphrase), /禁止主网签名/);
                assert.throws(() => signSpendWithBranch(spend, publicKey), /禁止主网签名/);
            });
            continue;
        }
        test(name + ' verifies two outpoints, a single treasury output and both signatures', () => {
            const quote = quoteSpend(spend);
            assert.deepEqual(quote, bitcoin
                ? { total: '190000', fee: '356', output: '189644', vsize: 178 }
                : { total: '190000', fee: '680', output: '189320', vsize: 340 });
            const signed = signSpend(spend, phrase, passphrase);
            verifySigned(spend, signed);

            const tx = RawTx.decode(Buffer.from(signed.raw, 'hex'));
            const stripped = RawOldTx.encode({ version: tx.version, inputs: tx.inputs, outputs: tx.outputs, lockTime: tx.lockTime });
            assert.equal(signed.txid, hex(doubleHash(stripped).reverse()));
            assert.equal(signed.vsize, Math.ceil((stripped.length * 3 + signed.raw.length / 2) / 4));
            assert.ok(signed.vsize <= quote.vsize);
            assert.deepEqual(tx.outputs, [{ amount: BigInt(quote.output), script: Buffer.from(script(branch, target)) }]);
            assert.equal(tx.outputs[0]!.amount + BigInt(signed.fee), BigInt(signed.total));
            assert.equal(tx.inputs.length, 2);
            for (const j of [0, 1]) checkSignature(spend, signed.raw, j);
        });

        test(name + ' signs two distinct outputs of the same funding transaction once each', () => {
            const fundingTx = RawOldTx.decode(Buffer.from(first.raw, 'hex'));
            fundingTx.outputs[0] = { amount: BigInt(second.units), script: script(branch, second.address) };
            const raw = RawOldTx.encode(fundingTx);
            const common = { raw: hex(raw), txid: hex(doubleHash(raw).reverse()) };
            const combined = { ...spend, inputs: [{ ...first, ...common }, { ...second, ...common, vout: 0 }] };
            const signed = signSpend(combined, phrase, passphrase);
            assert.equal(signed.total, '190000');
            assert.deepEqual(RawTx.decode(Buffer.from(signed.raw, 'hex')).inputs.map(input => input.index), [1, 0]);
            for (const j of [0, 1]) checkSignature(combined, signed.raw, j);
        });

        test(name + ' rejects a modified signature even with a recomputed transaction ID', () => {
            const signed = signSpend(spend, phrase, passphrase);
            const tx = RawTx.decode(Buffer.from(signed.raw, 'hex'));
            const data = bitcoin ? tx.witnesses![0]![0]! : tx.inputs[0]!.finalScriptSig;
            data[10] = data[10]! ^ 1;
            const raw = hex(RawTx.encode(tx));
            const txid = bitcoin ? signed.txid : hex(doubleHash(Buffer.from(raw, 'hex')).reverse());
            assert.throws(() => verifySigned(spend, { ...signed, raw, txid }), /签名/);
            assert.throws(() => verifySigned({ ...spend, target: cold[i]!.addresses[1]! }, signed));
            assert.throws(() => verifySigned({ ...spend, inputs: [second, first] }, signed));
            assert.throws(() => verifySigned(spend, { ...signed, output: '1' }));
            assert.throws(() => verifySigned(spend, { ...signed, fee: '0' }));
            assert.throws(() => verifySigned(spend, { ...signed, vsize: 1 }));
        });

        test(name + ' refuses unverified origins, unsupported targets and incorrect signing material', () => {
            for (const address of [first.address, branch.addresses[0]!, cold[1 - i]!.addresses[0]!,
                deriveBranches(other, '', 'mainnet')[i]!.addresses[0]!]) {
                assert.throws(() => quoteSpend({ ...spend, target: address }));
            }
            for (const change of [{ fingerprint: 'b'.repeat(64) }, { path: cold[1 - i]!.path }, { xpub: cold[i]!.xpub }]) {
                assert.throws(() => quoteSpend({ ...spend, branch: { ...branch, ...change } }));
            }
            assert.throws(() => signSpend(spend, phrase, 'wrong'));
            assert.throws(() => signSpend(spend, other, passphrase));
        });

        test(name + ' rejects coinbase, misleading prevouts, duplicate spends and unsupported extension flags', () => {
            const sameAmount = funding(branch, 4);
            for (const input of [
                funding(branch, 2, '100000', true), funding(branch, 1), { ...first, vout: 0 }, { ...first, vout: -1 },
                { ...first, units: '100001' }, { ...first, index: 3 }, { ...first, txid: second.txid },
                { ...first, raw: sameAmount.raw, txid: sameAmount.txid }, { ...first, raw: first.raw + '00' },
                { ...second, raw: second.raw.slice(0, 8) + '0008' + second.raw.slice(12) },
            ]) assert.throws(() => quoteSpend({ ...spend, inputs: [input] }));
            assert.throws(() => quoteSpend({ ...spend, inputs: [first, first] }));
            assert.throws(() => quoteSpend({ ...spend, inputs: [] }));
            assert.throws(() => quoteSpend({ ...spend, inputs: Array(21).fill(first) }));
        });

        test(name + ' enforces its own dust threshold, spend cost, fee and rate limits', () => {
            const threshold = bitcoin ? 294 : 5460;
            const fee = bitcoin ? 220 : 384;
            const inputs = [funding(branch, 2, String(threshold + fee))];
            assert.equal(quoteSpend({ ...spend, inputs }).output, String(threshold));
            assert.throws(() => quoteSpend({ ...spend, inputs: [funding(branch, 2, String(threshold + fee - 1))] }));
            assert.throws(() => quoteSpend({ ...spend, inputs: [first, funding(branch, 3, bitcoin ? '136' : '296')] }));
            for (const change of [{ rate: 1.1 }, { rate: 0 }, { maxRate: 1 }, { maxFee: '100' }, { maxFee: '1e4' }]) {
                assert.throws(() => quoteSpend({ ...spend, ...change }));
            }
        });
    }
}

test('LTC rechecks the maximum rate using the shorter final DER encodings', () => {
    const branch = deriveBranches(phrase, passphrase, 'testnet')[1]!;
    const target = deriveBranches(other, '', 'testnet')[1]!.addresses[0]!;
    const inputs = Array.from({ length: 20 }, (_, i) => funding(branch, i + 2));
    const spend = { branch, target, inputs, rate: 2, maxRate: 3, maxFee: '6100' };
    const quote = quoteSpend(spend);
    const signed = signSpend(spend, phrase, passphrase);
    assert.ok(signed.vsize < quote.vsize);
    assert.equal(signed.fee, quote.fee);
    assert.throws(() => verifySigned({ ...spend, maxRate: 2 }, signed), /实际费率/);
});
