import { assertNetworkAllowed } from './mainnet.js';
import { secp256k1 } from '@noble/curves/secp256k1.js';
import { equalBytes } from '@noble/curves/utils.js';
import { sha256 } from '@noble/hashes/sha2.js';
import { bytesToHex, concatBytes, hexToBytes } from '@noble/hashes/utils.js';
import { HARDENED_OFFSET, HDKey } from '@scure/bip32';
import { mnemonicToSeedSync } from '@scure/bip39';
import {
    Address, bip32Path, DEFAULT_SEQUENCE, NETWORK, OutScript, p2pkh, p2wpkh, RawTx, Script, SigHash,
    TEST_NETWORK, Transaction, type TxOpts,
} from '@scure/btc-signer';
import { RawOldTx } from '@scure/btc-signer/script.js';
import { derivePublicAddress, normalizeMnemonic, type Branch } from './hd.js';
import type { Quote, Signed, Spend, UtxoInput } from './utxo.js';
import { checkPassphrase, InputError } from './wallet.js';

const options: TxOpts = {
    version: 2, lockTime: 0, PSBTVersion: 0, strictPrevoutValidation: true, unknown: 'strict', proprietary: 'strict',
};

function check(condition: unknown, message = '归集交易与核准的输入、目标或金额不符。'): asserts condition {
    if (!condition) throw new InputError(message);
}

export function scriptFor(branch: Branch, address: string) {
    const bitcoin = branch.asset === 'BTC';
    const network = branch.network.endsWith('-mainnet') ? NETWORK : TEST_NETWORK;
    const coder = Address(bitcoin ? network : { ...network, pubKeyHash: network === NETWORK ? 0x30 : 0x6f });
    try {
        check(typeof address === 'string' && address.length <= 90);
        const decoded = coder.decode(address);
        check(decoded.type === (bitcoin ? 'wpkh' : 'pkh') && coder.encode(decoded) === address && decoded.hash.some(Boolean));
        return OutScript.encode(decoded);
    } catch {
        throw new InputError(bitcoin ? '请使用当前 BTC 网络的原生 P2WPKH 地址。' : '请使用当前 LTC 网络的透明 P2PKH 地址。');
    }
}

function amount(value: string): bigint {
    check(typeof value === 'string' && /^[1-9]\d{0,15}$/.test(value), '数量和手续费上限须为最小单位的正整数。');
    return BigInt(value);
}

function previous(input: UtxoInput, script: Uint8Array, maximum: bigint) {
    const { txid, vout, raw } = input;
    check(typeof txid === 'string' && /^[\da-f]{64}$/.test(txid) && Number.isSafeInteger(vout) && vout >= 0);
    check(typeof raw === 'string' && raw.length <= 1_048_576 && /^[\da-f]+$/.test(raw));
    const tx = RawTx.decode(hexToBytes(raw));
    check(bytesToHex(RawTx.encode(tx)) === raw && tx.inputs.length > 0 && tx.outputs.length > vout);
    const seen = new Set<string>();
    for (const prev of tx.inputs) {
        const id = bytesToHex(prev.txid) + ':' + prev.index;
        check(prev.txid.some(Boolean) && prev.index !== 0xffffffff && !seen.has(id), '不支持区块奖励或重复的前序输入。');
        seen.add(id);
    }
    let sum = 0n;
    for (const output of tx.outputs) {
        sum += output.amount;
        check(output.amount >= 0n && sum <= maximum);
    }
    const output = tx.outputs[vout]!;
    check(output.amount === amount(input.units) && equalBytes(output.script, script), '前序输出金额或锁定脚本不符。');
    return tx;
}

/** Reconstruct the entire PSBT locally. No user-provided PSBT, script, change or extra output is accepted. */
function prepare({ branch, inputs, target, rate, maxRate, maxFee }: Spend) {
    const bitcoin = branch.asset === 'BTC';
    check(bitcoin || branch.asset === 'LTC', '当前仅支持 BTC 和 LTC 手动归集。');
    check(Array.isArray(inputs) && inputs.length >= 1 && inputs.length <= 20, '每批须选择 1 至 20 个输入。');
    check(Number.isSafeInteger(rate) && Number.isSafeInteger(maxRate) && rate > 0 && rate <= maxRate, '费率无效或超过上限。');
    const destination = scriptFor(branch, target);
    check([0, 1, 2].every(index => derivePublicAddress(branch, index) !== target), '总钱包不能使用当前接收分支的核对地址。');
    const maximum = bitcoin ? 2_100_000_000_000_000n : 8_400_000_000_000_000n;
    // One output, compact counts, compressed public keys and low-S DER signatures including SIGHASH_ALL.
    const marginal = bitcoin ? 68 : 148;
    const vsize = (bitcoin ? 42 : 44) + inputs.length * marginal;
    const fee = BigInt(vsize) * BigInt(rate);
    check(fee <= amount(maxFee), '预计矿工费超过本次上限。');
    const transaction = new Transaction(options);
    const used = new Set<string>();
    let bytes = 0;
    let total = 0n;
    for (const input of inputs) {
        const id = input.txid + ':' + input.vout;
        check(!used.has(id), '同一笔未花费输出不能重复归集。');
        used.add(id);
        check(input.index >= 2 && input.index < HARDENED_OFFSET && input.address !== target &&
            derivePublicAddress(branch, input.index) === input.address, '来源地址与接收分支不符或与目标相同。');
        bytes += input.raw.length / 2;
        check(bytes <= 4 * 1024 * 1024, '前序交易资料过大，请减少输入。');
        const units = amount(input.units);
        total += units;
        check(total <= maximum && units > BigInt(marginal) * BigInt(rate), '输入金额无效或不足以支付新增矿工费。');
        const script = scriptFor(branch, input.address);
        const prior = previous(input, script, maximum);
        // strictPrevoutValidation also verifies the txid, including the witness-stripped serialization.
        transaction.addInput({
            txid: input.txid, index: input.vout, sequence: DEFAULT_SEQUENCE, sighashType: SigHash.ALL,
            nonWitnessUtxo: prior, ...(bitcoin ? { witnessUtxo: { script, amount: units } } : {}),
        });
    }
    const output = total - fee;
    // Bitcoin Core P2WPKH at 3,000 sat/kvB and Litecoin Core P2PKH at 30,000 litoshi/kvB.
    check(output >= (bitcoin ? 294n : 5460n), '扣除矿工费后低于粉尘门槛，请调整批次。');
    transaction.addOutput({ script: destination, amount: output });
    check(transaction.fee === fee);
    return { bitcoin, transaction, quote: { total: String(total), fee: String(fee), output: String(output), vsize } };
}

function guarded<T>(action: () => T): T {
    try {
        return action();
    } catch (error) {
        if (error instanceof InputError) throw error;
        throw new InputError('无法核实交易格式、前序交易或签名。');
    }
}

export function quoteSpend(spend: Spend): Quote {
    return guarded(() => prepare(spend).quote);
}

function prepareSigning(spend: Spend): ReturnType<typeof prepare> {
    const { network, asset } = spend.branch;
    assertNetworkAllowed(network, asset);
    check(asset === 'BTC' ? ['bitcoin-mainnet', 'bitcoin-testnet'].includes(network)
        : asset === 'LTC' && ['litecoin-mainnet', 'litecoin-testnet'].includes(network));
    return guarded(() => prepare(spend));
}

/** Only the one-shot manual path receives the recovery material. */
export function signSpend(spend: Spend, phrase: string, passphrase: string): Signed {
    // Validate the entire request before deriving any path from the seed.
    const prepared = prepareSigning(spend);
    checkPassphrase(passphrase);
    const seed = mnemonicToSeedSync(normalizeMnemonic(phrase), passphrase);
    let key: HDKey | undefined;
    try {
        key = HDKey.fromMasterSeed(seed);
        for (const index of bip32Path(spend.branch.path)) {
            const parent: HDKey = key;
            key = parent.deriveChild(index);
            parent.wipePrivateData();
            check(key.index === index);
        }
        return finalizeSpend(spend, key, prepared);
    } finally {
        key?.wipePrivateData();
        seed.fill(0);
    }
}

/** Both paths sign a freshly rebuilt transaction with the exact receiving branch. */
export function signSpendWithBranch(spend: Spend, branch: HDKey): Signed {
    return finalizeSpend(spend, branch, prepareSigning(spend));
}

function finalizeSpend(spend: Spend, branch: HDKey, { transaction, quote }: ReturnType<typeof prepare>): Signed {
    return guarded(() => {
        const tx = Transaction.fromPSBT(transaction.toPSBT(0), options);
        check(equalBytes(tx.unsignedTx, transaction.unsignedTx) && tx.fee === transaction.fee);
        for (const [i, input] of spend.inputs.entries()) {
            const child = branch.deriveChild(input.index);
            const secret = child.privateKey;
            try {
                check(child.index === input.index && secret && tx.signIdx(secret, i, [SigHash.ALL]));
            } finally {
                secret?.fill(0);
                child.wipePrivateData();
            }
        }
        tx.finalize();
        const signed = { ...quote, txid: tx.id, raw: bytesToHex(tx.extract()), vsize: tx.vsize };
        verifySigned(spend, signed);
        return signed;
    });
}

/** Legacy SIGHASH_ALL commits to every outpoint, sequence and output, with only the selected scriptCode. */
function legacyDigest(raw: Uint8Array, index: number, script: Uint8Array): Uint8Array {
    const { version, inputs, outputs, lockTime } = RawTx.decode(raw);
    const preimage = RawOldTx.encode({
        version, outputs, lockTime,
        inputs: inputs.map((input, i) => ({ ...input, finalScriptSig: i === index ? script : new Uint8Array() })),
    });
    return sha256(sha256(concatBytes(preimage, Uint8Array.of(SigHash.ALL, 0, 0, 0))));
}

/** Recheck the bytes after signing, on recovery and before handing them to the broadcaster. */
export function verifySigned(spend: Spend, signed: Signed): void {
    guarded(() => {
        const { bitcoin, transaction, quote } = prepare(spend);
        check(typeof signed.raw === 'string' && signed.raw.length <= 16_384);
        const raw = hexToBytes(signed.raw);
        const tx = Transaction.fromRaw(raw);
        check(tx.hex === signed.raw && tx.isFinal && tx.id === signed.txid && tx.hasWitnesses === bitcoin &&
            equalBytes(tx.unsignedTx, transaction.unsignedTx));
        check(signed.output === quote.output && signed.total === quote.total && signed.fee === quote.fee &&
            tx.vsize === signed.vsize && tx.vsize <= quote.vsize);
        check(BigInt(quote.fee) <= BigInt(tx.vsize) * BigInt(spend.maxRate), '签名后的实际费率超过上限，请重新预览。');
        for (const [i, input] of spend.inputs.entries()) {
            const { finalScriptSig, finalScriptWitness } = tx.getInput(i);
            check(finalScriptSig);
            const stack = bitcoin ? finalScriptWitness : Script.decode(finalScriptSig);
            check(stack?.length === 2);
            const [signature, pub] = stack;
            check(signature instanceof Uint8Array && signature.at(-1) === SigHash.ALL && pub instanceof Uint8Array && pub.length === 33);
            check(bitcoin ? !finalScriptSig.length : equalBytes(finalScriptSig, Script.encode([signature, pub])));
            const code = p2pkh(pub).script;
            check(equalBytes(bitcoin ? p2wpkh(pub).script : code, scriptFor(spend.branch, input.address)));
            const digest = bitcoin ? tx.preimageWitnessV0(i, code, SigHash.ALL, amount(input.units)) : legacyDigest(raw, i, code);
            check(secp256k1.verify(signature.subarray(0, -1), digest, pub, { format: 'der', prehash: false, lowS: true }),
                '归集签名校验失败。');
        }
    });
}
