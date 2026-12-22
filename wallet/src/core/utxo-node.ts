import { assertScopeAllowed, assertNetworkAllowed, mainnetDepth, mainnetGenesis } from './mainnet.js';
import type { Intent } from './sign-request.js';
import { verifySigned } from './utxo-sign.js';
import { sha256 } from '@noble/hashes/sha2.js';
import { bytesToHex, concatBytes, hexToBytes } from '@noble/hashes/utils.js';
import { Address, NETWORK, TEST_NETWORK, Transaction } from '@scure/btc-signer';
import { NodeNotFound, nodeReader, parseEsplora } from './balances.js';
import type { LocalObservation, LocalPayment } from './local-scan.js';
import { type Item, sweepEligible } from './sync-protocol.js';
import type { ChainState, Inspection, Signed, Spend, UtxoInput, UtxoNode } from './utxo.js';
import { InputError } from './wallet.js';

// Pin the testnet generation locally. BTC testnet3 and testnet4 use the same address format.
const profiles = {
    'bitcoin-testnet': { genesis: '000000000933ea01ad0ee984209779baaec3ced90fa3f408719526f8d77f4943', depth: 3, btc: true, params: TEST_NETWORK },
    'litecoin-testnet': { genesis: '4966625a4b2851d9fdee139e56211a0d88575f59ed816ff5e6a63deb4e3e29a0', depth: 3, btc: false, params: TEST_NETWORK },
    'bitcoin-mainnet': { genesis: mainnetGenesis['bitcoin-mainnet'], depth: mainnetDepth('bitcoin-mainnet'), btc: true, params: NETWORK },
    'litecoin-mainnet': { genesis: mainnetGenesis['litecoin-mainnet'], depth: mainnetDepth('litecoin-mainnet'), btc: false, params: { ...NETWORK, pubKeyHash: 0x30 } },
} as const;

type Profile = typeof profiles[keyof typeof profiles];
type Read = ReturnType<typeof nodeReader>;
type Tip = { hash: string; height: number };
type Location = { blockHash: string; height: number; confirmations: number };

class Conflict extends InputError {}

function check(valid: unknown, message = '节点返回的交易、金额或区块不一致，请暂停并复核。'): asserts valid {
    if (!valid) throw new InputError(message);
}

function matches(valid: unknown, message = '交易或确认区块发生冲突。'): asserts valid {
    if (!valid) throw new Conflict(message);
}

function obj(value: unknown): Record<string, unknown> {
    check(value && typeof value === 'object' && !Array.isArray(value));
    return value as Record<string, unknown>;
}

function integer(value: unknown): number {
    check(typeof value === 'number' && Number.isSafeInteger(value) && value >= 0);
    return value;
}

function hash(value: unknown): string {
    check(typeof value === 'string' && /^[0-9a-f]{64}$/.test(value) && !/^0+$/.test(value));
    return value;
}

function txFromHex(raw: string, txid: string): Transaction {
    check(raw.length > 0 && raw.length <= 1048576 && raw.length % 2 === 0 && /^[0-9a-f]+$/.test(raw));
    const tx = Transaction.fromRaw(hexToBytes(raw), { allowUnknownOutputs: true });
    check(tx.id === hash(txid) && tx.hex === raw && tx.inputsLength > 0 && tx.outputsLength > 0);
    return tx;
}

function feeRate(body: string): number {
    // Esplora quotes a decimal number of smallest units per vbyte. Round up without a float fee.
    const estimates = JSON.parse(body, (key: string, value: unknown, context?: { source?: string }) => {
        if (key !== '6') return value;
        const raw = context?.source;
        check(typeof value === 'number' && raw && /^\d{1,6}(?:\.\d+)?$/.test(raw), '无法核实节点的 6 区块费率。');
        const [whole, fraction = ''] = raw.split('.');
        return Number(whole) + Number(/[1-9]/.test(fraction));
    });
    const rate = integer(obj(estimates)['6']);
    check(rate > 0, '节点未返回有效费率。');
    return rate;
}

async function head(read: Read, profile: Profile): Promise<Tip> {
    check((await read('/block-height/0')).trim() === profile.genesis, '节点创世块不符，请核对币种及测试网络代际。');
    const tip = hash((await read('/blocks/tip/hash')).trim());
    const block = obj(parseEsplora(await read('/block/' + tip)));
    const height = integer(block.height);
    const age = Date.now() - integer(block.timestamp) * 1000;
    check(block.id === tip && height > 0 && age >= -7200_000 && age <= 3600_000, '节点区块陈旧或时间异常。');
    return { hash: tip, height };
}

function location(value: unknown, tip: Tip): Location {
    const status = obj(value);
    const height = integer(status.block_height);
    const blockHash = hash(status.block_hash);
    check(status.confirmed === true && height > 0 && height <= tip.height && (height < tip.height || blockHash === tip.hash));
    return { blockHash, height, confirmations: tip.height - height + 1 };
}

function digest(bytes: Uint8Array): Uint8Array {
    return sha256(sha256(bytes));
}

// Esplora's Electrum-style Merkle branch uses display-order hashes. Header roots are little endian.
async function verifyInclusion(read: Read, txid: string, { blockHash, height }: Location): Promise<void> {
    matches(hash((await read('/block-height/' + height)).trim()) === blockHash, '检测到区块重组，请重新核查交易。');
    const header = hexToBytes((await read('/block/' + blockHash + '/header')).trim());
    check(header.length === 80 && bytesToHex(digest(header).reverse()) === blockHash);
    const proof = obj(parseEsplora(await read('/tx/' + txid + '/merkle-proof')));
    let position = integer(proof.pos);
    check(proof.block_height === height && Array.isArray(proof.merkle) && proof.merkle.length <= 24 && position > 0);
    let root: Uint8Array = hexToBytes(txid).reverse();
    for (const siblingHash of proof.merkle) {
        const sibling = hexToBytes(hash(siblingHash)).reverse();
        root = digest(position % 2 ? concatBytes(sibling, root) : concatBytes(root, sibling));
        position = Math.floor(position / 2);
    }
    check(position === 0 && bytesToHex(root) === bytesToHex(header.slice(36, 68)), '无法核实交易的区块包含证明。');
}

function checkAddress(profile: Profile, address: string): void {
    check(typeof address === 'string' && /^[a-zA-Z0-9]{26,62}$/.test(address));
    check(Address(profile.params).decode(address)?.type === (profile.btc ? 'wpkh' : 'pkh'));
}

function approved(profile: Profile, items: Item[]): UtxoInput[] {
    check(items.length > 0 && items.length <= 20);
    const inputs: UtxoInput[] = [];
    const indices = new Set<number>();
    const addresses = new Set<string>();
    const seen = new Set<string>();
    for (const item of items) {
        check(sweepEligible(item) && item.evidence.length + inputs.length <= 20, '请选择已核实的来款，每次最多 20 个输入。');
        checkAddress(profile, item.address);
        check(integer(item.index) >= 2 && item.index <= 2147483647 && !indices.has(item.index) && !addresses.has(item.address));
        indices.add(item.index);
        addresses.add(item.address);
        for (const event of item.evidence) {
            check(/^vout:(0|[1-9]\d{0,8})$/.test(event.position) && /^[1-9]\d{0,15}$/.test(event.units));
            const txid = hash(event.tx_hash);
            const vout = Number(event.position.slice(5));
            const key = txid + ':' + vout;
            check(!seen.has(key));
            seen.add(key);
            inputs.push({ txid, vout, index: item.index, address: item.address, units: event.units, raw: '' });
        }
    }
    const total = inputs.reduce((sum, input) => sum + BigInt(input.units), 0n);
    check(total <= (profile.btc ? 2100000000000000n : 8400000000000000n));
    return inputs;
}

async function unspent(read: Read, profile: Profile, address: string, txid: string, vout: number, value: bigint, block: Location) {
    await verifyInclusion(read, txid, block);
    const path = '/tx/' + txid;
    const raw = (await read(path + '/hex')).trim();
    const previous = txFromHex(raw, txid);
    const funding = previous.getOutput(vout);
    check(funding.amount === value && previous.getOutputAddress(vout, profile.params) === address);
    const outspend = obj(parseEsplora(await read(path + '/outspend/' + vout)));
    check(outspend.spent === false && outspend.txid == null && outspend.vin == null, '输入已被占用或花费。');
    return raw;
}

async function discoverAddress(read: Read, profile: Profile, tip: Tip, address: string): Promise<LocalObservation> {
    checkAddress(profile, address);
    const path = '/address/' + address;
    const account = obj(parseEsplora(await read(path)));
    check(account.address === address);
    if (integer(obj(account.mempool_stats).tx_count) !== 0) return 'pending';
    const stats = obj(account.chain_stats);
    const count = integer(stats.funded_txo_count) - integer(stats.spent_txo_count);
    check(count >= 0 && typeof stats.funded_txo_sum === 'bigint' && typeof stats.spent_txo_sum === 'bigint');
    const units = stats.funded_txo_sum - stats.spent_txo_sum;
    check(units >= 0n && units <= (profile.btc ? 2100000000000000n : 8400000000000000n));
    if (count === 0) {
        check(units === 0n);
        return 'empty';
    }
    if (count > 20) return 'unsupported';
    const outputs = parseEsplora(await read(path + '/utxo'));
    check(Array.isArray(outputs) && outputs.length === count);
    const payments: LocalPayment[] = [];
    let total = 0n;
    for (const output of outputs.map(obj)) {
        const txid = hash(output.txid);
        const vout = integer(output.vout);
        const block = location(output.status, tip);
        if (block.confirmations < profile.depth) return 'pending';
        check(typeof output.value === 'bigint' && vout <= 999999999);
        if (!output.value) return 'unsupported';
        await unspent(read, profile, address, txid, vout, output.value, block);
        total += output.value;
        payments.push({ tx_hash: txid, position: 'vout:' + vout, units: String(output.value),
            height: block.height, block_hash: block.blockHash });
    }
    check(total === units, '地址余额与未花费输出合计不符。');
    return payments;
}

async function inspectAddress(read: Read, profile: Profile, tip: Tip, inputs: UtxoInput[], blocks: Location[]): Promise<void> {
    const address = inputs[0]!.address;
    const path = '/address/' + address;
    const account = obj(parseEsplora(await read(path)));
    check(account.address === address && obj(account.mempool_stats).tx_count === 0, '地址不符或存在待确认交易。');
    const stats = obj(account.chain_stats);
    const outputs = parseEsplora(await read(path + '/utxo'));
    const expected = inputs.reduce((sum, input) => sum + BigInt(input.units), 0n);
    check(Array.isArray(outputs) && outputs.length === inputs.length &&
        integer(stats.funded_txo_count) - integer(stats.spent_txo_count) === inputs.length &&
        typeof stats.funded_txo_sum === 'bigint' && typeof stats.spent_txo_sum === 'bigint' &&
        stats.funded_txo_sum - stats.spent_txo_sum === expected, '地址余额与核准来款不一致，请核对是否有追加或已花费资金。');
    for (const input of inputs) {
        const output = outputs.map(obj).find(value => value.txid === input.txid && value.vout === input.vout);
        check(output && output.value === BigInt(input.units), '未花费输出与核准来款不符。');
        const block = location(output.status, tip);
        check(block.confirmations >= profile.depth, '来款尚未达到归集所需的确认数。');
        input.raw = await unspent(read, profile, address, input.txid, input.vout, output.value, block);
        blocks.push(block);
    }
}

function checkedTransaction(signed: Signed, profile: Profile): Transaction {
    const tx = txFromHex(signed.raw, signed.txid);
    check(tx.inputsLength <= 20 && tx.isFinal && tx.outputsLength === 1 && tx.vsize === signed.vsize &&
        tx.hasWitnesses === profile.btc && tx.getOutput(0).amount === BigInt(signed.output) &&
        BigInt(signed.fee) > 0n && BigInt(signed.output) > 0n && BigInt(signed.fee) + BigInt(signed.output) === BigInt(signed.total));
    checkAddress(profile, tx.getOutputAddress(0, profile.params) ?? '');
    return tx;
}

export class EsploraNode implements UtxoNode {
    private readonly profile: Profile;

    constructor(private readonly nodeUrl: string, private readonly network: string, private readonly signal: AbortSignal) {
        check(Object.hasOwn(profiles, network), '归集仅支持指定的 Bitcoin 和 Litecoin 网络。');
        this.profile = profiles[network as keyof typeof profiles];
    }

    private reader(): Read {
        return nodeReader(this.nodeUrl, AbortSignal.any([this.signal, AbortSignal.timeout(60_000)]));
    }

    async discover(addresses: string[]): Promise<LocalObservation[]> {
        const read = this.reader();
        const tip = await head(read, this.profile);
        const results = await Promise.all(addresses.map(address => discoverAddress(read, this.profile, tip, address)));
        check((await read('/blocks/tip/hash')).trim() === tip.hash, '链头发生变化，请重新扫描。');
        return results;
    }

    async inspect(items: Item[]): Promise<Inspection> {
        try {
            const inputs = approved(this.profile, items);
            const read = this.reader();
            const tip = await head(read, this.profile);
            const rate = feeRate(await read('/fee-estimates'));
            const blocks: Location[] = [];
            for (const address of new Set(inputs.map(i => i.address))) {
                await inspectAddress(read, this.profile, tip, inputs.filter(i => i.address === address), blocks);
            }
            check(inputs.reduce((sum, input) => sum + input.raw.length, 0) <= 8388608);
            check((await read('/blocks/tip/hash')).trim() === tip.hash, '链头发生变化，请重新预览。');
            return { inputs, rate, blocks };
        } catch (error) {
            this.signal.throwIfAborted();
            if (error instanceof InputError) throw error;
            throw new InputError('无法核实交易输入，请检查链、节点及网络连接。');
        }
    }

    async broadcast(signed: Signed, expires: number, beforeSend?: () => Promise<void>, intent?: Intent): Promise<void> {
        assertNetworkAllowed(this.network);
        if (this.network.endsWith('-mainnet')) {
            check(beforeSend && intent && intent.scope.binding.network === this.network &&
                intent.spend.branch.network === this.network && intent.scope.binding.source_fingerprint === intent.spend.branch.fingerprint);
            assertScopeAllowed(intent.scope);
            verifySigned(intent.spend, signed);
        }
        try {
            checkedTransaction(signed, this.profile);
            const { txid, raw } = signed;
            const read = this.reader();
            await head(read, this.profile);
            if (beforeSend) await beforeSend();
            if (intent) assertScopeAllowed(intent.scope);
            this.signal.throwIfAborted();
            // The plan can expire while waiting for the node. Do not yield again before starting the POST.
            check(Number.isSafeInteger(expires) && Number.isFinite(new Date(expires).getTime()) && Date.now() < expires);
            // One POST only. A timeout or an unexpected id does not prove the transaction failed.
            check((await read('/tx', raw)).trim() === txid);
        } catch {
            throw new InputError('无法确认广播结果，请先查询原交易，勿重复归集。');
        }
    }

    private async reconcile(read: Read, tip: Tip, spend: Spend, signed: Signed): Promise<ChainState> {
        const tx = checkedTransaction(signed, this.profile);
        check(spend.branch.network === this.network && tx.getOutputAddress(0, this.profile.params) === spend.target &&
            tx.inputsLength === spend.inputs.length && spend.inputs.reduce((sum, input) => sum + BigInt(input.units), 0n) === BigInt(signed.total));
        const spending: Record<string, unknown>[] = [];
        for (const [vin, input] of spend.inputs.entries()) {
            const prev = tx.getInput(vin);
            check(prev.txid && bytesToHex(prev.txid) === hash(input.txid) && prev.index === integer(input.vout));
            const out = obj(parseEsplora(await read('/tx/' + input.txid + '/outspend/' + input.vout)));
            if (out.spent === false) {
                check(out.txid == null && out.vin == null);
                continue;
            }
            check(out.spent === true);
            matches(hash(out.txid) === signed.txid && integer(out.vin) === vin);
            spending.push(obj(out.status));
        }
        const path = '/tx/' + signed.txid;
        // Absence from the outspend index alone cannot authorize a retry. Check the exact txid too.
        if (spending.length === 0) {
            try {
                await read(path);
            } catch (error) {
                if (error instanceof NodeNotFound) return { state: 'unknown' };
                throw error;
            }
            throw new InputError('节点已有原交易，但输入状态尚不一致，请稍后重查。');
        }
        check(spending.length === spend.inputs.length);
        const raw = (await read(path + '/hex')).trim();
        check(/^[0-9a-f]+$/.test(raw) && raw.length % 2 === 0);
        matches(raw === signed.raw, '链上交易与签名原文不一致。');
        const result = obj(parseEsplora(await read(path)));
        check(Array.isArray(result.vout) && Array.isArray(result.vin) && typeof result.fee === 'bigint');
        matches(hash(result.txid) === signed.txid && result.fee === BigInt(signed.fee) &&
            result.vout.length === 1 && result.vin.length === spend.inputs.length);
        const output = obj(result.vout[0]);
        check(typeof output.value === 'bigint' && typeof output.scriptpubkey_address === 'string');
        matches(output.value === BigInt(signed.output) && output.scriptpubkey_address === spend.target);
        for (const [vin, input] of spend.inputs.entries()) {
            const previous = obj(result.vin[vin]);
            const funding = obj(previous.prevout);
            check(typeof funding.value === 'bigint' && typeof funding.scriptpubkey_address === 'string');
            matches(hash(previous.txid) === input.txid && integer(previous.vout) === input.vout &&
                funding.value === BigInt(input.units) && funding.scriptpubkey_address === input.address);
        }
        const status = obj(result.status);
        if (status.confirmed === false && spending.every(s => s.confirmed === false)) return { state: 'pending' };
        const block = location(status, tip);
        check(spending.every(s => s.confirmed === true && s.block_height === block.height && s.block_hash === block.blockHash));
        await verifyInclusion(read, signed.txid, block);
        return { state: block.confirmations >= this.profile.depth ? 'confirmed' : 'pending', ...block };
    }

    async status(spend: Spend, signed: Signed): Promise<ChainState> {
        try {
            const read = this.reader();
            const tip = await head(read, this.profile);
            let state: ChainState;
            try {
                state = await this.reconcile(read, tip, spend, signed);
            } catch (error) {
                if (!(error instanceof Conflict)) throw error;
                state = { state: 'conflict' };
            }
            check((await read('/blocks/tip/hash')).trim() === tip.hash, '查询过程中链头发生变化，请重查原交易。');
            return state;
        } catch (error) {
            this.signal.throwIfAborted();
            if (error instanceof InputError) throw error;
            throw new InputError('暂时无法核实交易，请稍后重查。');
        }
    }
}
