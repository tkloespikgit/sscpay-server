import { getAddress, toQuantity, Transaction } from 'ethers';
import { nodeReader } from './balances.js';
import { assertEvmAllowed, ethereumChainId, evmChainId, sepoliaChainId } from './evm-network.js';
import { verifyEvm } from './evm-sign.js';
import { maxFundingGas, nativeGas, type EvmContext, type EvmIntent, type EvmNode, type EvmSigned, type EvmSnapshot, type EvmStatus } from './evm.js';
import type { LocalObservation, LocalPayment } from './local-scan.js';
import { contracts } from './payment-config.js';
import { previousReceipts, type LocalBoundary } from './previous-sweep.js';
import { sweepEligible } from './sync-protocol.js';
import { InputError } from './wallet.js';

type Rpc = (method: string, params: unknown[]) => Promise<unknown>;
type Json = Record<string, unknown>;
type Block = { height: number; hash: string; timestamp: number; base: bigint; transactions: unknown[] };
type Heads = { chainId: bigint; latest: Block; finalized: Block };
type Tag = 'pending' | { blockHash: string; requireCanonical: true };

const transferTopic = '0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef';
const systemAddress = '0xfffffffffffffffffffffffffffffffffffffffe';
const maxGas = 200_000n;

class Conflict extends InputError {}

function check(valid: unknown, message = '无法核实 Ethereum 节点返回的区块、交易或账户数据。'): asserts valid {
    if (!valid) throw new InputError(message);
}

function matches(valid: unknown): asserts valid {
    if (!valid) throw new Conflict('交易与规范区块、原签名或核准来款不一致，请复核。');
}

function obj(value: unknown): Json {
    check(value && typeof value === 'object' && !Array.isArray(value));
    return value as Json;
}

function quantity(value: unknown): bigint {
    check(typeof value === 'string' && /^0x(?:0|[1-9a-fA-F][0-9a-fA-F]{0,63})$/.test(value));
    return BigInt(value);
}

function integer(value: unknown): number {
    const result = Number(quantity(value));
    check(Number.isSafeInteger(result));
    return result;
}

function word(value: unknown): bigint {
    check(typeof value === 'string' && /^0x[0-9a-fA-F]{64}$/.test(value));
    return BigInt(value);
}

// Geth serializes signature scalars as JSON-RPC quantities. Other clients return bytes32.
function scalar(value: unknown): bigint {
    return typeof value === 'string' && value.length === 66 ? word(value) : quantity(value);
}

function hash(value: unknown): string {
    check(typeof value === 'string' && /^0x[0-9a-f]{64}$/.test(value) && word(value) !== 0n);
    return value;
}

function address(value: unknown): string {
    check(typeof value === 'string' && /^0x[0-9a-fA-F]{40}$/.test(value));
    return getAddress(value);
}

function padded(address: string): string {
    return address.slice(2).toLowerCase().padStart(64, '0');
}

function transfer(target: string, units: bigint): string {
    return '0xa9059cbb' + padded(target) + units.toString(16).padStart(64, '0');
}

async function block(rpc: Rpc, tag: string): Promise<Block> {
    const result = obj(await rpc('eth_getBlockByNumber', [tag, false]));
    const height = integer(result.number);
    const timestamp = integer(result.timestamp);
    check(height > 0 && timestamp > 0 && Array.isArray(result.transactions) && (!tag.startsWith('0x') || result.number === tag));
    return { height, hash: hash(result.hash), timestamp, base: quantity(result.baseFeePerGas), transactions: result.transactions };
}

async function heads(rpc: Rpc, chainId: bigint): Promise<Heads> {
    check(quantity(await rpc('eth_chainId', [])) === chainId, 'Ethereum 节点与当前授权网络不符。');
    const [latest, finalized] = await Promise.all([block(rpc, 'latest'), block(rpc, 'finalized')]);
    const now = Math.floor(Date.now() / 1000);
    check(latest.timestamp <= now + 60 && now - latest.timestamp <= 300 && finalized.timestamp <= latest.timestamp &&
        now - finalized.timestamp <= 3600 && latest.height >= finalized.height &&
        (latest.height !== finalized.height || latest.hash === finalized.hash), '节点区块陈旧或最终性异常，请更换节点复核。');
    return { latest, finalized, chainId };
}

async function recheck(rpc: Rpc, tip: Heads): Promise<void> {
    for (const head of [tip.finalized, tip.latest]) {
        const current = await block(rpc, toQuantity(head.height));
        check(current.hash === head.hash && current.timestamp === head.timestamp && current.base === head.base,
            '核对过程中区块已变化，请重新查询。');
    }
}

function validate(context: EvmContext) {
    const chainId = evmChainId(context);
    const { scope, item, target, feeAddress, proofs, contract, refund } = context;
    const binding = scope.binding;
    if (context.previousSweep) previousReceipts(context.previousSweep, binding.asset === 'ETH' ? 'eth' : 'erc20', proofs);
    check(sweepEligible(item) && item.index >= 2 &&
        proofs.length > 0 && proofs.length <= 20 && proofs.length === item.evidence.length);
    const addresses = [item.address, target, feeAddress];
    check(new Set(addresses).size === 3 && addresses.every(a => address(a) === a && BigInt(a) > 0xffffn),
        '请核对来源、总钱包和手续费账户地址。');
    if (contract !== null) check(!addresses.includes(address(contract)));
    check(binding.asset === 'USDT' || !refund);
    const seen = new Set<string>();
    let sum = 0n;
    for (const [i, proof] of proofs.entries()) {
        const event = item.evidence[i]!;
        const key = hash('0x' + proof.tx_hash) + ':' + proof.position;
        check(!seen.has(key) && proof.tx_hash === event.tx_hash && proof.position === event.position &&
            Number.isSafeInteger(proof.height) && proof.height > 0 && hash(proof.block_hash) && /^[1-9]\d{0,77}$/.test(event.units));
        check(binding.asset === 'ETH' ? proof.position === 'native:0' : /^log:(0|[1-9]\d{0,9})$/.test(proof.position),
            '仅支持普通 ETH 来款和已登记合约的转账日志。');
        seen.add(key);
        sum += BigInt(event.units);
    }
    check(sum < 2n ** 256n);
    return { sum, chainId };
}

function sameLocation(data: Json, receipt: Json): boolean {
    return data.transactionIndex === receipt.transactionIndex && data.blockHash === receipt.blockHash &&
        data.blockNumber === receipt.blockNumber;
}

async function locate(rpc: Rpc, tip: Heads, receipt: Json, tx: Json, id: string) {
    const height = integer(receipt.blockNumber);
    const index = integer(receipt.transactionIndex);
    const blockHash = hash(receipt.blockHash);
    check(height > 0 && height <= tip.latest.height && (receipt.status === '0x1' || receipt.status === '0x0'));
    const mined = await block(rpc, toQuantity(height));
    matches(mined.hash === blockHash && mined.transactions[index] === id && receipt.transactionHash === id &&
        tx.hash === id && sameLocation(tx, receipt) && address(receipt.from) === address(tx.from) &&
        (receipt.to === null ? tx.to === null : address(receipt.to) === address(tx.to)) &&
        (tx.chainId === undefined ? tip.chainId === sepoliaChainId : quantity(tx.chainId) === tip.chainId) &&
        (height !== tip.finalized.height || tip.finalized.hash === blockHash) &&
        (height !== tip.latest.height || tip.latest.hash === blockHash));
    return { height, blockHash, confirmations: tip.latest.height - height + 1, base: mined.base };
}

function transfers(receipt: Json, contract: string) {
    check(Array.isArray(receipt.logs));
    const indices = new Set<number>();
    const result = [];
    for (const log of receipt.logs.map(obj)) {
        const index = integer(log.logIndex);
        matches(!indices.has(index) && log.removed === false && sameLocation(log, receipt) &&
            log.transactionHash === receipt.transactionHash && Array.isArray(log.topics));
        indices.add(index);
        if (address(log.address) !== address(contract) || log.topics[0] !== transferTopic) continue;
        matches(log.topics.length === 3 && [log.topics[1], log.topics[2]].every(t => typeof t === 'string' && /^0x0{24}[0-9a-fA-F]{40}$/.test(t)));
        const from = address('0x' + log.topics[1].slice(-40));
        const to = address('0x' + log.topics[2].slice(-40));
        result.push({ index, from, to, units: word(log.data) });
    }
    return result;
}

async function verifyIncome(rpc: Rpc, tip: Heads, context: EvmContext): Promise<void> {
    const { item, proofs, contract, minimum } = context;
    for (const [i, proof] of proofs.entries()) {
        const id = '0x' + proof.tx_hash;
        const receipt = obj(await rpc('eth_getTransactionReceipt', [id]));
        const tx = obj(await rpc('eth_getTransactionByHash', [id]));
        const location = await locate(rpc, tip, receipt, tx, id);
        matches(receipt.status === '0x1' && location.height === proof.height && location.blockHash === proof.block_hash);
        check(location.height <= tip.finalized.height && location.confirmations >= minimum, '来款尚未最终确认或确认数不足。');
        const units = BigInt(item.evidence[i]!.units);
        if (proof.position === 'native:0') {
            matches(address(tx.to) === item.address && address(tx.from) !== item.address && quantity(tx.value) === units);
        } else {
            matches(contract && transfers(receipt, contract).some(log => 'log:' + log.index === proof.position &&
                log.to === item.address && log.from !== item.address && log.units === units));
        }
    }
}

function pin(header: Block): Tag {
    return { blockHash: header.hash, requireCanonical: true };
}

async function account(rpc: Rpc, owner: string, tag: Tag) {
    const [balance, count] = await Promise.all([rpc('eth_getBalance', [owner, tag]), rpc('eth_getTransactionCount', [owner, tag])]);
    return { wei: quantity(balance), nonce: integer(count) };
}

// Re-anchor the previous signed payment on this node. Returning the debit lets the
// history reader remove that outgoing movement even if another payment arrived in its block.
async function previousDebit(rpc: Rpc, tip: Heads, source: string, contract: string | null, previous: LocalBoundary) {
    const { txid } = previous;
    const [data, result] = await Promise.all([rpc('eth_getTransactionByHash', [txid]), rpc('eth_getTransactionReceipt', [txid])]);
    const tx = obj(data);
    const receipt = obj(result);
    const location = await locate(rpc, tip, receipt, tx, txid);
    matches(receipt.status === '0x1' && location.height <= tip.finalized.height && location.height === previous.height &&
        location.blockHash === previous.blockHash && address(tx.from) === source && address(tx.to) !== source);
    if (contract) {
        const events = transfers(receipt, contract);
        const transfer = events[0];
        matches(address(tx.to) === address(contract) && events.length === 1 && transfer && transfer.from === source &&
            transfer.to !== source && transfer.units > 0n);
        return transfer.units;
    }
    matches(integer(tx.nonce) + 1 === previous.nonce && quantity(receipt.gasUsed) === 21_000n &&
        tx.input === '0x' && quantity(tx.value) > 0n);
    return quantity(tx.value) + 21_000n * quantity(receipt.effectiveGasPrice);
}

// Ethereum JSON-RPC has no standard address history index. Locate a balance increase by
// bracketing it backwards, then require receipts from that exact block to explain the delta.
async function previousChange(balanceAt: (height: number) => Promise<bigint>, height: number, balance: bigint, floor: number) {
    let upper = height;
    let lower = height;
    let before = balance;
    for (let jump = 1; lower > floor && before === balance; jump *= 2) {
        upper = lower;
        lower = Math.max(floor, height - jump);
        before = await balanceAt(lower);
    }
    if (before >= balance) return null;
    while (upper - lower > 1) {
        const mid = lower + Math.floor((upper - lower) / 2);
        const value = await balanceAt(mid);
        if (value > balance) return null;
        if (value === balance) upper = mid;
        else {
            lower = mid;
            before = value;
        }
    }
    return { height: upper, before };
}

async function incomingTransactions(rpc: Rpc, source: string, contract: string | null, height: number) {
    const tag = toQuantity(height);
    if (contract) {
        const logs = await rpc('eth_getLogs', [{
            fromBlock: tag, toBlock: tag, address: contract, topics: [transferTopic, null, '0x' + padded(source)],
        }]);
        check(Array.isArray(logs));
        return [...new Set(logs.map(log => hash(obj(log).transactionHash)))];
    }
    const mined = obj(await rpc('eth_getBlockByNumber', [tag, true]));
    check(mined.number === tag && Array.isArray(mined.transactions));
    return mined.transactions.map(obj).filter(tx => tx.to !== null && address(tx.to) === source &&
        address(tx.from) !== source && quantity(tx.value) > 0n).map(tx => hash(tx.hash));
}

async function discoverAddress(rpc: Rpc, tip: Heads, source: string, contract: string | null, minimum: number,
    previous?: LocalBoundary): Promise<LocalObservation> {
    check(address(source) === source);
    const read = async (tag: Tag | string): Promise<bigint> => {
        if (!contract) return quantity(await rpc('eth_getBalance', [source, tag]));
        const result = await rpc('eth_call', [{ to: contract, data: '0x70a08231' + padded(source) }, tag]);
        if (result === '0x' && typeof tag === 'string' && await rpc('eth_getCode', [contract, tag]) === '0x') return 0n;
        return word(result);
    };
    const [latest, confirmed] = await Promise.all([read(pin(tip.latest)), read(pin(tip.finalized))]);
    if (latest !== confirmed) return 'pending';
    const spent = previous && previousReceipts(previous, contract ? 'erc20' : 'eth');
    const remaining = BigInt(previous?.remainingWei ?? '0');
    if (confirmed < remaining) return 'unsupported';
    if (confirmed === remaining) return 'empty';
    if (await rpc('eth_getCode', [source, pin(tip.latest)]) !== '0x') return 'unsupported';
    const debit = previous ? await previousDebit(rpc, tip, source, contract, previous) : 0n;
    if (previous && !contract && integer(await rpc('eth_getTransactionCount', [source, pin(tip.finalized)])) !== previous.nonce) {
        return 'unsupported';
    }
    const floor = previous ? (previous.startHeight ?? previous.height) - 1 : 0;
    const history = async (height: number) => {
        if (previous && height === floor) return 0n;
        try {
            // Before the last transfer the source still held its output and gas.
            // Measure only changes above that baseline. Earlier incoming events are
            // excluded below by hash and position, including in the boundary block.
            const held = remaining + (previous && height < previous.height ? debit : 0n);
            return await read(toQuantity(height)) - held;
        } catch {
            throw new InputError('无法读取 Ethereum 历史余额，请使用支持历史状态的归档节点。');
        }
    };
    const payments: LocalPayment[] = [];
    let height = tip.finalized.height;
    let balance = confirmed - remaining;
    while (balance > 0n) {
        if (payments.length === 20) return 'unsupported';
        const change = await previousChange(history, height, balance, floor);
        if (!change || change.before < 0n) return 'unsupported';
        if (tip.latest.height - change.height + 1 < minimum) return 'pending';
        const ids = await incomingTransactions(rpc, source, contract, change.height);
        if (ids.length > 20 + (spent?.size ?? 0)) return 'unsupported';
        let incoming = 0n;
        for (const id of ids) {
            const [receiptData, txData] = await Promise.all([
                rpc('eth_getTransactionReceipt', [id]), rpc('eth_getTransactionByHash', [id]),
            ]);
            const receipt = obj(receiptData);
            const tx = obj(txData);
            const location = await locate(rpc, tip, receipt, tx, id);
            matches(location.height === change.height);
            if (receipt.status === '0x0') continue;
            const events = contract ? transfers(receipt, contract)
                .filter(log => log.to === source && log.from !== source && log.units > 0n)
                .map(log => ({ position: 'log:' + log.index, units: log.units })) :
                [{ position: 'native:0', units: quantity(tx.value) }];
            if (!contract) matches(address(tx.to) === source && address(tx.from) !== source);
            for (const { position, units } of events) {
                if (spent?.has(id.slice(2) + ':' + position)) continue;
                if (payments.length === 20) return 'unsupported';
                incoming += units;
                payments.push({ tx_hash: id.slice(2), position, units: String(units),
                    height: location.height, block_hash: location.blockHash });
            }
        }
        // Internal ETH transfers and addresses with mixed spending history require individual review.
        if (incoming !== balance - change.before) return 'unsupported';
        height = change.height - 1;
        balance = change.before;
    }
    return payments;
}

async function tokenCode(rpc: Rpc, contract: string, tag: Tag) {
    const code = await rpc('eth_getCode', [contract, tag]);
    check(typeof code === 'string' && /^0x(?:[\da-fA-F]{2})+$/.test(code) && !code.toLowerCase().startsWith('0xef0100'),
        'USDT 合约缺失或存在委托执行。');
    check(word(await rpc('eth_call', [{ to: contract, data: '0x313ce567' }, tag])) === 6n, 'USDT 合约精度不符。');
    return code;
}

async function tokenBalance(rpc: Rpc, source: string, contract: string, tag: Tag) {
    const code = await tokenCode(rpc, contract, tag);
    const units = word(await rpc('eth_call', [{ to: contract, data: '0x70a08231' + padded(source) }, tag]));
    return { code, units };
}

async function tokenGas(rpc: Rpc, context: EvmContext, units: bigint, balance: bigint, cap: bigint, priority: bigint,
    tag: Tag, locked?: EvmSnapshot) {
    const from = context.item.address;
    const tx = { from, to: context.contract, data: transfer(context.target, units), value: '0x0',
        maxFeePerGas: toQuantity(cap), maxPriorityFeePerGas: toQuantity(priority) };
    // Only the caller's simulated balance can change. No override ever enters the signed transaction.
    const params = (gas: bigint) => {
        const request = [{ ...tx, gas: toQuantity(gas) }, tag];
        return balance >= cap * gas ? request : [...request, { [from]: { balance: toQuantity(cap * gas) } }];
    };
    const estimate = quantity(await rpc('eth_estimateGas', params(maxGas)));
    const estimateWithMargin = (estimate * 120n + 99n) / 100n;
    const limit = locked ? BigInt(locked.gasLimit) : estimateWithMargin;
    check(estimate >= 21_000n && estimateWithMargin <= limit && limit <= maxGas, 'USDT 预计 Gas 超出限制，暂停补费。');
    if (locked && balance < cap * limit) {
        check(estimateWithMargin === limit, 'USDT 补费缺口已变化，请重新预览。');
    }
    const result = await rpc('eth_call', params(limit));
    // Tether's original Ethereum transfer has no return value. Never extend that exception to test tokens.
    const noReturn = context.scope.binding.network === 'ethereum-mainnet' &&
        context.contract === contracts('mainnet').ethereum && result === '0x';
    check(noReturn || word(result) === 1n, '模拟 USDT 转账未返回成功，暂停补费。');
    return Number(limit);
}

async function snapshot(rpc: Rpc, tip: Heads, context: EvmContext, sum: bigint, locked?: EvmSnapshot): Promise<EvmSnapshot> {
    const { target, feeAddress, contract, refund } = context;
    const source = context.item.address;
    const token = context.scope.binding.asset === 'USDT' && !refund;
    const latest = pin(tip.latest);
    // Keep the authorized EIP-1559 prices across blocks, including a replay after a lost response.
    if (locked) {
        check(/^[1-9]\d{0,11}$/.test(locked.maxFeePerGas) && /^[1-9]\d{0,11}$/.test(locked.maxPriorityFeePerGas) &&
            Number.isSafeInteger(locked.gasLimit) && (token ? locked.gasLimit > 21_000 : locked.gasLimit === 21_000));
    }
    const priority = locked ? BigInt(locked.maxPriorityFeePerGas) : quantity(await rpc('eth_maxPriorityFeePerGas', []));
    const cap = locked ? BigInt(locked.maxFeePerGas) : 2n * tip.latest.base + priority;
    check(priority > 0n && cap <= 500_000_000_000n, '无法估算 Ethereum 手续费或费率过高。');
    check(tip.latest.base + priority <= cap, '当前基础费加锁定的优先费已超过原上限，请重新核对。');
    const [origin, fee] = await Promise.all([account(rpc, source, latest), account(rpc, feeAddress, latest)]);
    const expected = token ? sum : 0n;
    if (locked) {
        check(locked.sourceWei === String(origin.wei) && locked.sourceNonce === origin.nonce &&
            locked.tokenUnits === String(expected), '来源余额或交易序号与原计划不符。');
    }
    if (!token && !refund) check(origin.wei === sum + BigInt(context.previousSweep?.remainingWei ?? '0') &&
        (!context.previousSweep || origin.nonce === context.previousSweep.nonce), 'ETH 余额、序号与核准来款不符，请核对追加或内部转账。');
    let contractCode: string | undefined;
    let heldDuringRefund: bigint | undefined;
    for (const tag of [latest, pin(tip.finalized), 'pending'] as const) {
        await Promise.all([source, target, feeAddress].map(async owner => {
            check(await rpc('eth_getCode', [owner, tag]) === '0x', '来源、总钱包和手续费账户必须是无代码的普通地址。');
        }));
        if (tag !== latest) {
            const observed = await account(rpc, source, tag);
            check(observed.wei === origin.wei && observed.nonce === origin.nonce, '来源存在未最终确认的金额或交易序号变化。');
        }
        if (contract) {
            const state = await tokenBalance(rpc, source, contract, tag);
            // A refund returns only proven ETH to the fee account. Any later USDT
            // stays in the source and is excluded from this operation's tokenUnits.
            if (refund && origin.nonce > 0) heldDuringRefund ??= state.units;
            check(state.units === (heldDuringRefund ?? expected) && (!contractCode || state.code === contractCode),
                'USDT 余额或合约发生变化，请复核。');
            contractCode = state.code;
        }
    }
    let gasLimit = nativeGas;
    let fundingGasLimit: number | undefined;
    if (token) gasLimit = await tokenGas(rpc, context, sum, origin.wei, cap, priority, latest, locked);
    const budget = BigInt(gasLimit) * cap;
    if (!token || budget > origin.wei) {
        const to = token ? source : refund ? feeAddress : target;
        const amount = token ? budget - origin.wei : (refund ? origin.wei : sum) - budget;
        check(amount > 0n, '余额不足以支付 ETH 转账费用。');
        if (token) {
            assertEvmAllowed(context.scope, 'fund');
            if (locked) {
                check(locked.feeWei === String(fee.wei) && locked.feeNonce === fee.nonce,
                    '手续费账户余额或交易序号与原计划不符。');
            }
            for (const tag of [pin(tip.finalized), 'pending'] as const) {
                const observed = await account(rpc, feeAddress, tag);
                check(observed.wei === fee.wei && observed.nonce === fee.nonce, '手续费账户有未最终确认的交易。');
            }
            check(fee.wei >= amount + BigInt(nativeGas) * cap, '手续费账户余额不足。');
        }
        const tx = { from: token ? feeAddress : source, to, value: toQuantity(amount), data: '0x',
            maxFeePerGas: toQuantity(cap), maxPriorityFeePerGas: toQuantity(priority) };
        const estimate = quantity(await rpc('eth_estimateGas', [tx, latest]));
        const approvedFundingGas = locked ? locked.fundingGasLimit ?? nativeGas : maxFundingGas;
        const allowedGas = token ? approvedFundingGas : nativeGas;
        check(estimate >= BigInt(nativeGas) && estimate <= BigInt(allowedGas), 'ETH 转账估费超出允许范围，请重新核对。');
        if (token) {
            const fundingGas = locked ? allowedGas : Number(estimate);
            check(fee.wei >= amount + BigInt(fundingGas) * cap, '手续费账户余额不足。');
            if (fundingGas > nativeGas) fundingGasLimit = fundingGas;
        }
    }
    return { sourceWei: String(origin.wei), sourceNonce: origin.nonce, feeWei: String(fee.wei), feeNonce: fee.nonce,
        tokenUnits: String(expected), gasLimit, maxFeePerGas: String(cap), maxPriorityFeePerGas: String(priority),
        ...(fundingGasLimit === undefined ? {} : { fundingGasLimit }) };
}

function decode(signed: EvmSigned) {
    check(typeof signed.raw === 'string' && /^0x02[\da-f]{2,1024}$/.test(signed.raw));
    const tx = Transaction.from(signed.raw);
    check(tx.isLondon() && tx.isSigned() && (tx.chainId === sepoliaChainId || tx.chainId === ethereumChainId) && tx.hash === hash(signed.txid) &&
        tx.serialized === signed.raw && tx.accessList.length === 0 && tx.to && tx.to !== tx.from &&
        BigInt(tx.to) > 0xffffn && tx.maxPriorityFeePerGas > 0n && tx.maxFeePerGas <= 500_000_000_000n &&
        tx.maxPriorityFeePerGas <= tx.maxFeePerGas);
    check(tx.data === '0x' ? tx.value > 0n && tx.gasLimit >= BigInt(nativeGas) && tx.gasLimit <= BigInt(maxFundingGas) :
        tx.value === 0n && tx.gasLimit >= 21_000n && tx.gasLimit <= maxGas &&
        /^0xa9059cbb0{24}[\da-f]{104}$/.test(tx.data) && BigInt('0x' + tx.data.slice(-64)) > 0n);
    return tx;
}

type Decoded = ReturnType<typeof decode>;

function matchIntent(intent: EvmIntent, tx: Decoded): void {
    const { step, item, feeAddress, contract, target } = intent;
    const to = step === 'token' ? contract : step === 'fund' ? item.address : step === 'refund' ? feeAddress : target;
    check(intent.from === (step === 'fund' ? feeAddress : item.address) && tx.from === intent.from && tx.to === address(to) &&
        tx.nonce === intent.nonce && tx.gasLimit === BigInt(intent.gasLimit) && tx.maxFeePerGas === BigInt(intent.maxFeePerGas) &&
        tx.maxPriorityFeePerGas === BigInt(intent.maxPriorityFeePerGas) && tx.value === (step === 'token' ? 0n : BigInt(intent.units)) &&
        tx.data === (step === 'token' ? transfer(target, BigInt(intent.units)) : '0x'));
}

function matchChainTransaction(tx: Decoded, observed: Json): void {
    matches(observed.hash === tx.hash && quantity(observed.chainId) === tx.chainId && observed.type === '0x2' &&
        address(observed.from) === tx.from && address(observed.to) === tx.to && observed.input === tx.data &&
        quantity(observed.value) === tx.value && quantity(observed.gas) === tx.gasLimit && integer(observed.nonce) === tx.nonce &&
        quantity(observed.maxFeePerGas) === tx.maxFeePerGas && quantity(observed.maxPriorityFeePerGas) === tx.maxPriorityFeePerGas &&
        Array.isArray(observed.accessList) && !observed.accessList.length && integer(observed.v) === tx.signature.yParity &&
        (observed.yParity === undefined || integer(observed.yParity) === tx.signature.yParity) &&
        scalar(observed.r) === BigInt(tx.signature.r) && scalar(observed.s) === BigInt(tx.signature.s));
}

async function reconcile(rpc: Rpc, tip: Heads, tx: Decoded, intent: EvmIntent, reconcileNativeLog: boolean): Promise<EvmStatus> {
    const [found, result] = await Promise.all([rpc('eth_getTransactionByHash', [tx.hash]), rpc('eth_getTransactionReceipt', [tx.hash])]);
    if (found === null && result === null) {
        for (const tag of [pin(tip.latest), 'pending']) {
            matches(integer(await rpc('eth_getTransactionCount', [tx.from, tag])) === tx.nonce);
        }
        return { state: 'unknown' };
    }
    const observed = obj(found);
    matchChainTransaction(tx, observed);
    if (result === null) {
        check(observed.blockHash === null && observed.blockNumber === null && observed.transactionIndex === null,
            '节点尚未提供已打包交易的回执，请稍后重查。');
        return { state: 'pending' };
    }
    const receipt = obj(result);
    const { height, blockHash, confirmations, base } = await locate(rpc, tip, receipt, observed, tx.hash!);
    const gas = quantity(receipt.gasUsed);
    const price = quantity(receipt.effectiveGasPrice);
    const offered = base + tx.maxPriorityFeePerGas;
    matches(receipt.type === '0x2' && receipt.contractAddress === null && gas >= 21_000n && gas <= tx.gasLimit &&
        tx.maxFeePerGas >= base && price === (offered > tx.maxFeePerGas ? tx.maxFeePerGas : offered) &&
        (observed.gasPrice === undefined || quantity(observed.gasPrice) === price) && Array.isArray(receipt.logs));
    const summary = { height, blockHash, confirmations, fee: String(gas * price) };
    if (receipt.status === '0x1' && intent.step === 'token') {
        const logs = transfers(receipt, intent.contract!);
        const [log] = logs;
        if (logs.length !== 1 || !log || log.from !== tx.from || log.to !== intent.target || log.units !== BigInt(intent.units)) {
            return { state: 'conflict', ...summary };
        }
    } else if (receipt.logs.length) {
        matches(receipt.status === '0x1' && tx.data === '0x' && receipt.logs.length === 1);
        const [log] = transfers(receipt, systemAddress);
        matches(log && log.from === tx.from && log.to === tx.to && log.units === tx.value);
    }
    if (height > tip.finalized.height || confirmations < intent.minimum) return { state: 'pending', ...summary };
    if (reconcileNativeLog && intent.step === 'eth' && receipt.status === '0x1' && receipt.logs.length) {
        return { state: 'confirmed', ...summary, reconciledNativeLog: true };
    }
    return { state: receipt.status === '0x1' ? 'confirmed' : 'failed', ...summary };
}

export class EthereumNode implements EvmNode {
    constructor(private readonly url: string, private readonly signal: AbortSignal) {}

    private rpc(): Rpc {
        const read = nodeReader(this.url, AbortSignal.any([this.signal, AbortSignal.timeout(60_000)]));
        let serial = 0;
        return async (method, params) => {
            const id = ++serial;
            const data = obj(JSON.parse(await read('', { id, jsonrpc: '2.0', method, params },
                method === 'eth_getBlockByNumber' && params[1] === true)));
            check(data.id === id && data.jsonrpc === '2.0' && !('error' in data) && 'result' in data,
                'RPC 请求失败，请核对节点是否支持最终性、区块哈希查询及覆盖余额估费。');
            return data.result;
        };
    }

    async discover(addresses: string[], mainnet: boolean, contract: string | null, minimum: number,
        previous: (LocalBoundary | undefined)[] = []): Promise<LocalObservation[]> {
        const rpc = this.rpc();
        const tip = await heads(rpc, mainnet ? ethereumChainId : sepoliaChainId);
        if (contract !== null) await tokenCode(rpc, contract, pin(tip.finalized));
        const results = await Promise.all(addresses.map((source, i) => discoverAddress(rpc, tip, source, contract, minimum, previous[i])));
        await recheck(rpc, tip);
        return results;
    }

    async inspect(context: EvmContext, locked?: EvmSnapshot): Promise<EvmSnapshot> {
        try {
            const { sum, chainId } = validate(context);
            assertEvmAllowed(context.scope);
            const rpc = this.rpc();
            const tip = await heads(rpc, chainId);
            if (context.previousSweep) await previousDebit(rpc, tip, context.item.address,
                context.scope.binding.asset === 'ETH' ? null : context.contract, context.previousSweep);
            await verifyIncome(rpc, tip, context);
            const state = await snapshot(rpc, tip, context, sum, locked);
            await recheck(rpc, tip);
            return state;
        } catch (error) {
            this.signal.throwIfAborted();
            if (error instanceof InputError) throw error;
            throw new InputError('暂时无法核实 Ethereum 来款、账户和费用。');
        }
    }

    async broadcast(signed: EvmSigned, expires: number, beforeSend?: () => Promise<void>, intent?: EvmIntent): Promise<void> {
        try {
            const { raw, txid } = signed;
            const tx = decode({ raw, txid });
            const approved = intent && structuredClone(intent);
            if (tx.chainId === ethereumChainId || (tx.data === '0x' && tx.gasLimit > BigInt(nativeGas))) check(approved && beforeSend);
            if (approved) {
                assertEvmAllowed(approved.scope, approved.step);
                verifyEvm(approved, { raw, txid });
            }
            const rpc = this.rpc();
            const tip = await heads(rpc, tx.chainId);
            for (const tag of [pin(tip.latest), 'pending']) {
                check(integer(await rpc('eth_getTransactionCount', [tx.from, tag])) === tx.nonce);
            }
            if (beforeSend) await beforeSend();
            this.signal.throwIfAborted();
            if (approved) assertEvmAllowed(approved.scope, approved.step);
            const now = Date.now();
            check(tip.latest.base + tx.maxPriorityFeePerGas <= tx.maxFeePerGas &&
                Number.isSafeInteger(expires) && now < expires && expires <= now + 180_000);
            check(await rpc('eth_sendRawTransaction', [raw]) === txid);
        } catch {
            this.signal.throwIfAborted();
            throw new InputError('无法确认 Ethereum 广播结果，请按原交易哈希查链，切勿重新签名。');
        }
    }

    async status(intent: EvmIntent, signed: EvmSigned, reconcileNativeLog = false): Promise<EvmStatus> {
        try {
            const { chainId } = validate(intent);
            const tx = decode(signed);
            check(tx.chainId === chainId);
            matchIntent(intent, tx);
            const rpc = this.rpc();
            const tip = await heads(rpc, chainId);
            let state: EvmStatus;
            try {
                state = await reconcile(rpc, tip, tx, intent, reconcileNativeLog);
            } catch (error) {
                if (!(error instanceof Conflict)) throw error;
                state = { state: 'conflict' };
            }
            await recheck(rpc, tip);
            return state;
        } catch (error) {
            this.signal.throwIfAborted();
            if (error instanceof InputError) throw error;
            throw new InputError('暂时无法核实 Ethereum 交易，请稍后重查。');
        }
    }
}

export { EthereumNode as SepoliaNode };
