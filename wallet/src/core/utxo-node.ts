import { assertScopeAllowed, assertNetworkAllowed, mainnetDepth, mainnetGenesis, networkGenesis } from './mainnet.js';
import type { Intent } from './sign-request.js';
import { verifySigned } from './utxo-sign.js';
import { sha256 } from '@noble/hashes/sha2.js';
import { bytesToHex, concatBytes, hexToBytes } from '@noble/hashes/utils.js';
import { Address, NETWORK, TEST_NETWORK, Transaction } from '@scure/btc-signer';
import { NodeNotFound, networkReader, parseEsplora } from './balances.js';
import type { LocalObservation, LocalPayment } from './local-scan.js';
import type { NodeCredentials } from './node-credentials.js';
import { TatumRpc, TransactionMissing } from './tatum-rpc.js';
import { tatumProof } from './tatum-proof.js';
import { tatumAddress, tatumUnits, TooManyOutputs } from './tatum-index.js';
import { networkPreset } from './network-presets.js';
import { type Item, sweepEligible } from './sync-protocol.js';
import type { ChainState, Inspection, Signed, Spend, UtxoInput, UtxoNode } from './utxo.js';
import { InputError } from './wallet.js';

// Pin the testnet generation locally. BTC testnet3 and testnet4 use the same address format.
const profiles = {
    'bitcoin-testnet': { genesis: networkGenesis['bitcoin-testnet'], depth: 3, btc: true, params: TEST_NETWORK },
    'litecoin-testnet': { genesis: networkGenesis['litecoin-testnet'], depth: 3, btc: false, params: TEST_NETWORK },
    'bitcoin-mainnet': { genesis: mainnetGenesis['bitcoin-mainnet'], depth: mainnetDepth('bitcoin-mainnet'), btc: true, params: NETWORK },
    'litecoin-mainnet': { genesis: mainnetGenesis['litecoin-mainnet'], depth: mainnetDepth('litecoin-mainnet'), btc: false, params: { ...NETWORK, pubKeyHash: 0x30 } },
} as const;

type Profile = typeof profiles[keyof typeof profiles];
type Read = Awaited<ReturnType<typeof networkReader>> | TatumRpc;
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

function feeRate(body: string, field: '6' | 'halfHourFee'): number {
    // Esplora quotes a decimal number of smallest units per vbyte. Round up without a float fee.
    const estimates = JSON.parse(body, (key: string, value: unknown, context?: { source?: string }) => {
        if (key !== field) return value;
        const raw = context?.source;
        check(typeof value === 'number' && raw && /^\d{1,6}(?:\.\d+)?$/.test(raw), '无法核实节点费率。');
        const [whole, fraction = ''] = raw.split('.');
        return Number(whole) + Number(/[1-9]/.test(fraction));
    });
    const rate = integer(obj(estimates)[field]);
    check(rate > 0, '节点未返回有效费率。');
    return rate;
}

function bestHash(read: Read): Promise<string> {
    return read instanceof TatumRpc ? read.bestHash() : read('/blocks/tip/hash').then(text => hash(text.trim()));
}

async function head(read: Read, profile: Profile): Promise<Tip> {
    const genesis = read instanceof TatumRpc ? await read.blockHash(0) : (await read('/block-height/0')).trim();
    check(genesis === profile.genesis, '节点创世块不符，请核对币种及测试网络代际。');
    const tip = await bestHash(read);
    const block = read instanceof TatumRpc ? await read.header(tip) : obj(parseEsplora(await read('/block/' + tip)));
    check(block.id === tip);
    const height = integer(block.height);
    const age = Date.now() - integer(block.timestamp) * 1000;
    check(height > 0 && age >= -7200_000 && age <= 3600_000, '节点区块陈旧或时间异常。');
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
    if (read instanceof TatumRpc) {
        matches(await read.blockHash(height) === blockHash, '检测到区块重组，请重新核查交易。');
        const proof = tatumProof(await read.proof(txid, blockHash), txid, blockHash);
        check(proof.pos > 0, '不支持归集区块奖励。');
        return;
    }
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

function checkFunding(profile: Profile, raw: string, address: string, txid: string, vout: number, value: bigint) {
    const previous = txFromHex(raw, txid);
    const output = previous.getOutput(vout);
    check(output.amount === value && previous.getOutputAddress(vout, profile.params) === address && output.script);
    return bytesToHex(output.script);
}

async function unspent(read: Read, profile: Profile, tip: Tip, address: string, txid: string, vout: number, value: bigint, block: Location) {
    await verifyInclusion(read, txid, block);
    const path = '/tx/' + txid;
    const raw = read instanceof TatumRpc ? await read.raw(txid, block.blockHash) : (await read(path + '/hex')).trim();
    const script = checkFunding(profile, raw, address, txid, vout, value);
    if (read instanceof TatumRpc) {
        const output = await read.output(txid, vout, tip.hash);
        check(output && output.script === script && tatumUnits(output.amount) === value &&
            output.confirmations === block.confirmations, '节点未能确认原输出仍可用，请复核来款与已花费记录。');
    } else {
        const outspend = obj(parseEsplora(await read(path + '/outspend/' + vout)));
        check(outspend.spent === false && outspend.txid == null && outspend.vin == null, '输入已被占用或花费。');
    }
    return raw;
}

type Output = { txid: string; vout: number; value: bigint; block: Location };

async function addressOutputs(read: Read, profile: Profile, tip: Tip, address: string): Promise<Output[] | 'pending' | 'unsupported'> {
    const outputs: Output[] = [];
    let units: bigint;
    if (read instanceof TatumRpc) {
        let data;
        try {
            data = await tatumAddress(read.read, read.network, address, 20);
        } catch (error) {
            if (error instanceof TooManyOutputs) return 'unsupported';
            throw error;
        }
        if (data.pending) return 'pending';
        units = data.balance;
        for (const { txid, vout, value, height } of data.outputs) {
            const blockHash = await read.blockHash(height);
            const block = location({ confirmed: true, block_hash: blockHash, block_height: height }, tip);
            outputs.push({ txid, vout, value, block });
        }
    } else {
        const path = '/address/' + address;
        const account = obj(parseEsplora(await read(path)));
        check(account.address === address);
        if (integer(obj(account.mempool_stats).tx_count) !== 0) return 'pending';
        const stats = obj(account.chain_stats);
        const count = integer(stats.funded_txo_count) - integer(stats.spent_txo_count);
        check(count >= 0 && typeof stats.funded_txo_sum === 'bigint' && typeof stats.spent_txo_sum === 'bigint');
        units = stats.funded_txo_sum - stats.spent_txo_sum;
        if (count > 20) return 'unsupported';
        if (count) {
            const rows = parseEsplora(await read(path + '/utxo'));
            check(Array.isArray(rows) && rows.length === count);
            for (const row of rows.map(obj)) {
                check(typeof row.value === 'bigint');
                outputs.push({ txid: hash(row.txid), vout: integer(row.vout), value: row.value, block: location(row.status, tip) });
            }
        }
    }
    check(units >= 0n && units <= (profile.btc ? 2100000000000000n : 8400000000000000n));
    const seen = new Set<string>();
    let total = 0n;
    for (const { txid, vout, value } of outputs) {
        const key = txid + ':' + vout;
        check(vout <= 999999999 && !seen.has(key));
        seen.add(key);
        total += value;
    }
    check(total === units, '地址余额与未花费输出合计不符。');
    return outputs;
}

async function discoverAddress(read: Read, profile: Profile, tip: Tip, address: string): Promise<LocalObservation> {
    checkAddress(profile, address);
    const outputs = await addressOutputs(read, profile, tip, address);
    if (typeof outputs === 'string') return outputs;
    if (!outputs.length) return 'empty';
    const payments: LocalPayment[] = [];
    for (const { txid, vout, value, block } of outputs) {
        if (block.confirmations < profile.depth) return 'pending';
        if (!value) return 'unsupported';
        await unspent(read, profile, tip, address, txid, vout, value, block);
        payments.push({ tx_hash: txid, position: 'vout:' + vout, units: String(value),
            height: block.height, block_hash: block.blockHash });
    }
    return payments;
}

async function inspectAddress(read: Read, profile: Profile, tip: Tip, inputs: UtxoInput[], blocks: Location[]): Promise<void> {
    const address = inputs[0]!.address;
    const outputs = await addressOutputs(read, profile, tip, address);
    check(outputs !== 'pending', '地址不符或存在待确认交易。');
    check(Array.isArray(outputs) && outputs.length === inputs.length, '地址余额与核准来款不一致，请核对是否有追加或已花费资金。');
    for (const input of inputs) {
        const output = outputs.find(value => value.txid === input.txid && value.vout === input.vout);
        check(output && output.value === BigInt(input.units), '未花费输出与核准来款不符。');
        const { block } = output;
        check(block.confirmations >= profile.depth, '来款尚未达到归集所需的确认数。');
        input.raw = await unspent(read, profile, tip, address, input.txid, input.vout, output.value, block);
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

    constructor(private readonly nodeUrl: string, private readonly network: string, private readonly signal: AbortSignal,
        private readonly credentials?: NodeCredentials) {
        check(Object.hasOwn(profiles, network), '归集仅支持指定的 Bitcoin 和 Litecoin 网络。');
        this.profile = profiles[network as keyof typeof profiles];
    }

    private async reader(): Promise<Read> {
        const read = await networkReader(this.network, this.nodeUrl, AbortSignal.any([this.signal, AbortSignal.timeout(60_000)]), this.credentials);
        return this.nodeUrl === networkPreset(this.network)?.tatumUrl ? new TatumRpc(read, this.network) : read;
    }

    private async estimate(read: Read): Promise<number> {
        if (read instanceof TatumRpc) {
            const perKiloByte = tatumUnits(await read.feePerKiloByte());
            const rate = (perKiloByte + 999n) / 1000n;
            check(rate > 0n && rate <= 1000000n, '无法核实 Tatum 节点费率。');
            return Number(rate);
        }
        const preset = networkPreset(this.network);
        if (!this.profile.btc && preset?.provider === 'Litecoin Space' &&
            new URL(this.nodeUrl).href.replace(/\/$/, '') === preset.url) {
            try {
                return feeRate(await read('/v1/fees/recommended'), 'halfHourFee');
            } catch {
                throw new InputError('无法核实 Litecoin Space 推荐费率，请稍后重试或更换节点。');
            }
        }
        return feeRate(await read('/fee-estimates'), '6');
    }

    async feeEstimate(): Promise<number> {
        const read = await this.reader();
        await head(read, this.profile);
        return this.estimate(read);
    }

    async discover(addresses: string[]): Promise<LocalObservation[]> {
        const read = await this.reader();
        const tip = await head(read, this.profile);
        const results = await Promise.all(addresses.map(address => discoverAddress(read, this.profile, tip, address)));
        check(await bestHash(read) === tip.hash, '链头发生变化，请重新扫描。');
        return results;
    }

    async inspect(items: Item[]): Promise<Inspection> {
        try {
            const inputs = approved(this.profile, items);
            const read = await this.reader();
            const tip = await head(read, this.profile);
            const rate = await this.estimate(read);
            const blocks: Location[] = [];
            for (const address of new Set(inputs.map(i => i.address))) {
                await inspectAddress(read, this.profile, tip, inputs.filter(i => i.address === address), blocks);
            }
            check(inputs.reduce((sum, input) => sum + input.raw.length, 0) <= 8388608);
            check(await bestHash(read) === tip.hash, '链头发生变化，请重新预览。');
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
            const read = await this.reader();
            await head(read, this.profile);
            if (beforeSend) await beforeSend();
            if (intent) assertScopeAllowed(intent.scope);
            this.signal.throwIfAborted();
            // The plan can expire while waiting for the node. Do not yield again before starting the POST.
            check(Number.isSafeInteger(expires) && Number.isFinite(new Date(expires).getTime()) && Date.now() < expires);
            // One POST only. A timeout or an unexpected id does not prove the transaction failed.
            const sent = read instanceof TatumRpc ? await read.broadcast(raw) : (await read('/tx', raw)).trim();
            check(sent === txid);
        } catch {
            throw new InputError('无法确认广播结果，请先查询原交易，勿重复归集。');
        }
    }

    private async reconcile(read: Read, tip: Tip, spend: Spend, signed: Signed): Promise<ChainState> {
        const tx = checkedTransaction(signed, this.profile);
        check(spend.branch.network === this.network && tx.getOutputAddress(0, this.profile.params) === spend.target &&
            tx.inputsLength === spend.inputs.length && spend.inputs.reduce((sum, input) => sum + BigInt(input.units), 0n) === BigInt(signed.total));
        if (read instanceof TatumRpc) return this.reconcileTatum(read, tip, spend, signed, tx);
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

    private async reconcileTatum(read: TatumRpc, tip: Tip, spend: Spend, signed: Signed, tx: Transaction): Promise<ChainState> {
        // Core has no Esplora outspend index. Match the exact signed wire transaction to
        // every archived funding transaction, and check every input including mempool spends.
        let available = 0;
        for (const [vin, input] of spend.inputs.entries()) {
            const prev = tx.getInput(vin);
            check(prev.txid && bytesToHex(prev.txid) === hash(input.txid) && prev.index === integer(input.vout));
            const value = BigInt(input.units);
            const script = checkFunding(this.profile, input.raw, input.address, input.txid, input.vout, value);
            const output = await read.output(input.txid, input.vout, tip.hash);
            if (output) {
                check(output.script === script && tatumUnits(output.amount) === value && output.confirmations > 0);
                available++;
            }
        }
        let found;
        try {
            found = await read.transaction(signed.txid);
        } catch (error) {
            if (!(error instanceof TransactionMissing)) throw error;
            check(available === spend.inputs.length, '原交易尚未查到，部分输入已占用，请稍后复核，勿重复归集。');
            return { state: 'unknown' };
        }
        txFromHex(found.raw, signed.txid);
        matches(found.raw === signed.raw, '链上交易与签名原文不一致。');
        check(!available, '节点已有原交易，但输入状态尚不一致，请稍后重查。');
        if (!found.blockHash) return { state: 'pending' };
        const header = await read.header(found.blockHash);
        const block = location({ confirmed: true, block_hash: found.blockHash, block_height: header.height }, tip);
        check(block.confirmations === found.confirmations, '节点之间的确认高度暂不一致，请稍后重查。');
        await verifyInclusion(read, signed.txid, block);
        return { state: block.confirmations >= this.profile.depth ? 'confirmed' : 'pending', ...block };
    }

    async status(spend: Spend, signed: Signed): Promise<ChainState> {
        try {
            const read = await this.reader();
            const tip = await head(read, this.profile);
            let state: ChainState;
            try {
                state = await this.reconcile(read, tip, spend, signed);
            } catch (error) {
                if (!(error instanceof Conflict)) throw error;
                state = { state: 'conflict' };
            }
            check(await bestHash(read) === tip.hash, '查询过程中链头发生变化，请重查原交易。');
            return state;
        } catch (error) {
            this.signal.throwIfAborted();
            if (error instanceof InputError) throw error;
            throw new InputError('暂时无法核实交易，请稍后重查。');
        }
    }
}
