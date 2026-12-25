import { getAddress, keccak256, Signature, toBeHex, toQuantity, Transaction } from 'ethers';
import { networkReader } from './balances.js';
import { assertEvmAllowed, ethereumChainId, evmChainId, sepoliaChainId } from './evm-network.js';
import { revokeBatchSize, revokeGroupKey, revokeGas, type RevokeBatch, type RevokeItem, type RevokeNode, type RevokePlan } from './evm-revoke.js';
import { verifyRevokeBatch, verifyRevokeItem } from './evm-revoke-sign.js';
import { verifyEvm } from './evm-sign.js';
import { sponsorCodeHash } from './evm-sponsor-code.js';
import { verifySponsoredTransfer } from './evm-sponsor.js';
import { maxFundingGas, maxTokenGas, nativeGas, sponsorLifetime, sponsorOverhead, tokenGasAllowed, type EvmContext, type EvmFundingBudget, type EvmIntent, type EvmNode, type EvmSigned, type EvmSnapshot, type EvmStatus } from './evm.js';
import type { LocalObservation, LocalPayment } from './local-scan.js';
import type { NodeCredentials } from './node-credentials.js';
import { contracts } from './payment-config.js';
import { previousReceipts, type LocalBoundary } from './previous-sweep.js';
import { ResourceWait } from './sweep-errors.js';
import { sweepEligible } from './sync-protocol.js';
import { InputError } from './wallet.js';

type Rpc = (method: string, params: unknown[]) => Promise<unknown>;
type Json = Record<string, unknown>;
type Block = { height: number; hash: string; timestamp: number; base: bigint; transactions: unknown[] };
type Heads = { chainId: bigint; latest: Block; finalized: Block };
type Tag = 'pending' | { blockHash: string; requireCanonical: true };

const transferTopic = '0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef';
const systemAddress = '0xfffffffffffffffffffffffffffffffffffffffe';
const maxGas = BigInt(maxTokenGas);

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
    if (context.sponsor !== undefined) {
        const sponsor = obj(context.sponsor);
        check(chainId === sepoliaChainId && binding.asset === 'USDT' && contract && !refund &&
            Object.keys(sponsor).length === 2 && address(sponsor.delegate) === sponsor.delegate &&
            BigInt(sponsor.delegate) > 0xffffn && !addresses.includes(sponsor.delegate) &&
            sponsor.delegate !== address(contract) && sponsor.delegate.toLowerCase() !== contracts('mainnet').ethereum &&
            typeof sponsor.deadline === 'number' &&
            Number.isSafeInteger(sponsor.deadline) && sponsor.deadline > 0, '仅允许 Sepolia USDT 使用独立的代付合约。');
    }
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

function delegation(delegate: string): string {
    return '0xef0100' + delegate.slice(2).toLowerCase();
}

async function sponsorCode(rpc: Rpc, delegate: string, tag: Tag): Promise<boolean> {
    const code = await rpc('eth_getCode', [delegate, tag]);
    return typeof code === 'string' && /^0x(?:[a-f0-9]{2})+$/i.test(code) && keccak256(code) === sponsorCodeHash;
}

// The authorization is applied before execution, including when the delegated call reverts.
async function applied(rpc: Rpc, tip: Heads, blockHash: string, source: string, delegate: string, nonce: bigint) {
    const tag: Tag = { blockHash, requireCanonical: true };
    matches(await rpc('eth_getCode', [source, tag]) === delegation(delegate) && await sponsorCode(rpc, delegate, tag) &&
        quantity(await rpc('eth_getTransactionCount', [source, tag])) === nonce + 1n);
    if (tip.finalized.hash !== blockHash) {
        const final = pin(tip.finalized);
        const code = await rpc('eth_getCode', [source, final]);
        // Clearing the designation is a later authorization. It cannot invalidate
        // the original transfer, but it must have consumed another order nonce.
        if (code === '0x') matches(quantity(await rpc('eth_getTransactionCount', [source, final])) > nonce + 1n);
        else matches(code === delegation(delegate) && await sponsorCode(rpc, delegate, final));
    }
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
        location.blockHash === previous.blockHash);
    if (tx.type === '0x4' || receipt.type === '0x4') {
        matches(contract && tip.chainId === sepoliaChainId && receipt.type === '0x4' && receipt.contractAddress === null);
        const signed = observedAuthorizations(tx);
        const logs = transfers(receipt, contract);
        const log = logs[0];
        matches(logs.length === 1 && log && log.from === source && log.to !== source && log.units > 0n);
        verifySponsoredTransfer(signed, source, contract, log.to, log.units);
        const auth = signed.authorizationList![0]!;
        await applied(rpc, tip, location.blockHash, source, auth.address, auth.nonce);
        return { units: log.units, delegate: auth.address };
    }
    matches(address(tx.from) === source && address(tx.to) !== source);
    if (contract) {
        const events = transfers(receipt, contract);
        const transfer = events[0];
        matches(address(tx.to) === address(contract) && events.length === 1 && transfer && transfer.from === source &&
            transfer.to !== source && transfer.units > 0n);
        return { units: transfer.units };
    }
    matches(integer(tx.nonce) + 1 === previous.nonce && quantity(receipt.gasUsed) === 21_000n &&
        tx.input === '0x' && quantity(tx.value) > 0n);
    return { units: quantity(tx.value) + 21_000n * quantity(receipt.effectiveGasPrice) };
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
    const debit = previous ? await previousDebit(rpc, tip, source, contract, previous) : undefined;
    const code = await rpc('eth_getCode', [source, pin(tip.latest)]);
    if (code !== '0x' && (!debit?.delegate || code !== delegation(debit.delegate))) return 'unsupported';
    if (debit?.delegate && await rpc('eth_getCode', [source, pin(tip.finalized)]) !== code) return 'pending';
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
            const held = remaining + (previous && height < previous.height ? debit!.units : 0n);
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
    tag: Tag, locked: EvmSnapshot | undefined, funded: EvmFundingBudget | undefined, floor: bigint) {
    const from = context.item.address;
    const tx = { from, to: context.contract, data: transfer(context.target, units), value: '0x0',
        maxPriorityFeePerGas: toQuantity(priority) };
    // Only the caller's simulated balance can change. No override ever enters the signed transaction.
    const params = (gas: bigint) => {
        const request = [{ ...tx, maxFeePerGas: toQuantity(cap), gas: toQuantity(gas) }, tag];
        return balance >= cap * gas ? request : [...request, { [from]: { balance: toQuantity(cap * gas) } }];
    };
    const estimate = quantity(await rpc('eth_estimateGas', params(maxGas)));
    const estimateWithMargin = (estimate * 120n + 99n) / 100n;
    // Simulate the transfer only. Neither the authorization nor the order signature
    // may leave the wallet as part of an estimate or an eth_call.
    const overhead = context.sponsor ? BigInt(sponsorOverhead) : 0n;
    const limit = locked ? BigInt(locked.gasLimit) - overhead : estimateWithMargin;
    check(estimate >= 21_000n && estimateWithMargin <= limit && limit <= maxGas, 'USDT 预计 Gas 超出限制，暂停归集。');
    if (!context.sponsor && locked && balance < cap * limit) {
        check(estimateWithMargin === limit, 'USDT 补费缺口已变化，请重新预览。');
    }
    if (funded) {
        // A fresh 2 × base fee quote can exceed the funded balance even when the current block is affordable.
        const affordable = [funded.maxFeePerGas, balance / limit, funded.remainingCost / limit]
            .reduce((a, b) => a < b ? a : b);
        if (affordable >= floor) {
            if (locked && cap > affordable) throw new ResourceWait('费率已变化，请重新核对 USDT 转出，不再补差。');
            if (!locked) cap = affordable;
        } else {
            if (!funded.allowTopUp || balance >= floor * limit || funded.remainingCost < floor * limit) {
                throw new ResourceWait('补费后可用额度仍不足，等待 Ethereum 费率回落。');
            }
            // An authorized second payment covers the current shortfall without doubling the base fee again.
            if (!locked) cap = floor;
            if (cap * (limit + BigInt(nativeGas)) > funded.remainingCost || cap * limit - balance > funded.remainingFunding) {
                throw new ResourceWait('补差将超出累计补款或总手续费上限，请等待费率回落。');
            }
        }
    }
    const result = await rpc('eth_call', params(limit));
    // Tether's original Ethereum transfer has no return value. Never extend that exception to test tokens.
    const noReturn = context.scope.binding.network === 'ethereum-mainnet' &&
        context.contract === contracts('mainnet').ethereum && result === '0x';
    check(noReturn || word(result) === 1n, '模拟 USDT 转账未返回成功，暂停归集。');
    return { gasLimit: Number(limit + overhead), cap };
}

function liveSponsor(deadline: number, tip: Heads) {
    const now = Math.floor(Date.now() / 1000);
    check(deadline > Math.max(now, tip.latest.timestamp) && deadline <= now + sponsorLifetime, 'Sepolia 代付执行期限已过或过长。');
}

async function snapshot(rpc: Rpc, tip: Heads, context: EvmContext, sum: bigint, locked?: EvmSnapshot,
    funded?: EvmFundingBudget): Promise<EvmSnapshot> {
    const { target, feeAddress, contract, refund, sponsor } = context;
    const source = context.item.address;
    const token = context.scope.binding.asset === 'USDT' && !refund;
    const latest = pin(tip.latest);
    if (sponsor) {
        check(token && tip.chainId === sepoliaChainId && !funded && locked?.fundingGasLimit === undefined);
        liveSponsor(sponsor.deadline, tip);
    }
    // Keep the authorized EIP-1559 prices across blocks, including a replay after a lost response.
    if (locked) {
        check(/^[1-9]\d{0,11}$/.test(locked.maxFeePerGas) && /^[1-9]\d{0,11}$/.test(locked.maxPriorityFeePerGas) &&
            Number.isSafeInteger(locked.gasLimit) && (token ? locked.gasLimit > 21_000 : locked.gasLimit === 21_000));
    }
    const priority = locked ? BigInt(locked.maxPriorityFeePerGas) :
        funded?.maxPriorityFeePerGas ?? quantity(await rpc('eth_maxPriorityFeePerGas', []));
    const floor = tip.latest.base + priority;
    let cap = locked ? BigInt(locked.maxFeePerGas) : funded ? floor : 2n * tip.latest.base + priority;
    if (funded) check(token && priority === funded.maxPriorityFeePerGas);
    if (token && priority > 0n && (cap > 500_000_000_000n || floor > cap)) {
        throw new ResourceWait('当前基础费或报价过高，等待 Ethereum 费率回落至授权上限内。');
    }
    check(priority > 0n && cap <= 500_000_000_000n, '无法估算 Ethereum 手续费或费率过高。');
    check(tip.latest.base + priority <= cap, '当前基础费加锁定的优先费已超过原上限，请重新核对。');
    const [origin, fee] = await Promise.all([account(rpc, source, latest), account(rpc, feeAddress, latest)]);
    if (funded) check(origin.wei === funded.sourceWei && origin.nonce === funded.sourceNonce, '补费后的余额或交易序号不符，请复核。');
    const expected = token ? sum : 0n;
    if (locked) {
        check(locked.sourceWei === String(origin.wei) && locked.sourceNonce === origin.nonce &&
            locked.tokenUnits === String(expected), '来源余额或交易序号与原计划不符。');
    }
    if (!token && !refund) check(origin.wei === sum + BigInt(context.previousSweep?.remainingWei ?? '0') &&
        (!context.previousSweep || origin.nonce === context.previousSweep.nonce), 'ETH 余额、序号与核准来款不符，请核对追加或内部转账。');
    let contractCode: string | undefined;
    let heldDuringRefund: bigint | undefined;
    let sourceCode: string | undefined;
    for (const tag of [latest, pin(tip.finalized), 'pending'] as const) {
        await Promise.all([source, target, feeAddress].map(async owner => {
            const code = await rpc('eth_getCode', [owner, tag]);
            if (sponsor && owner === source) {
                check((code === '0x' || code === delegation(sponsor.delegate)) &&
                    (sourceCode === undefined || sourceCode === code), '来源已有其他委托或存在未确认的委托变化。');
                sourceCode = code;
            } else check(code === '0x', '来源、总钱包和手续费账户必须是无代码的普通地址。');
        }));
        if (sponsor) check(await sponsorCode(rpc, sponsor.delegate, tag), 'Sepolia 代付合约代码不符或尚未最终确认。');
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
    if (token) {
        ({ gasLimit, cap } = await tokenGas(rpc, context, sum, origin.wei, cap, priority, latest, locked, funded, floor));
    }
    const budget = BigInt(gasLimit) * cap;
    if (sponsor || (token && budget > origin.wei)) {
        if (!sponsor) assertEvmAllowed(context.scope, 'fund');
        if (locked) {
            check(locked.feeWei === String(fee.wei) && locked.feeNonce === fee.nonce,
                '手续费账户余额或交易序号与原计划不符。');
        }
        for (const tag of [pin(tip.finalized), 'pending'] as const) {
            const observed = await account(rpc, feeAddress, tag);
            check(observed.wei === fee.wei && observed.nonce === fee.nonce, '手续费账户有未最终确认的交易。');
        }
    }
    if (sponsor) {
        if (fee.wei < budget) throw new ResourceWait('手续费账户 ETH 不足，等待补充代付费用。');
    } else if (!token || budget > origin.wei) {
        const to = token ? source : refund ? feeAddress : target;
        const amount = token ? budget - origin.wei : (refund ? origin.wei : sum) - budget;
        check(amount > 0n, '余额不足以支付 ETH 转账费用。');
        if (token) check(fee.wei >= amount + BigInt(nativeGas) * cap, '手续费账户余额不足。');
        const tx = { from: token ? feeAddress : source, to, value: toQuantity(amount), data: '0x',
            maxFeePerGas: toQuantity(cap), maxPriorityFeePerGas: toQuantity(priority) };
        const estimate = quantity(await rpc('eth_estimateGas', [tx, latest]));
        const approvedFundingGas = locked ? locked.fundingGasLimit ?? nativeGas : maxFundingGas;
        const allowedGas = token ? approvedFundingGas : nativeGas;
        check(estimate >= BigInt(nativeGas) && estimate <= BigInt(allowedGas), 'ETH 转账估费超出允许范围，请重新核对。');
        if (token) {
            const fundingGas = locked ? allowedGas : Number(estimate);
            if (funded && budget + BigInt(fundingGas) * cap > funded.remainingCost) {
                throw new ResourceWait('补差将超出总手续费上限，请等待费率回落。');
            }
            check(fee.wei >= amount + BigInt(fundingGas) * cap, '手续费账户余额不足。');
            if (fundingGas > nativeGas) fundingGasLimit = fundingGas;
        }
    }
    return { sourceWei: String(origin.wei), sourceNonce: origin.nonce, feeWei: String(fee.wei), feeNonce: fee.nonce,
        tokenUnits: String(expected), gasLimit, maxFeePerGas: String(cap), maxPriorityFeePerGas: String(priority),
        ...(fundingGasLimit === undefined ? {} : { fundingGasLimit }) };
}

async function review(rpc: Rpc, tip: Heads, context: EvmContext, sum: bigint, locked?: EvmSnapshot,
    funded?: EvmFundingBudget) {
    if (context.previousSweep) await previousDebit(rpc, tip, context.item.address,
        context.scope.binding.asset === 'ETH' ? null : context.contract, context.previousSweep);
    await verifyIncome(rpc, tip, context);
    const state = await snapshot(rpc, tip, context, sum, locked, funded);
    await recheck(rpc, tip);
    return state;
}

function decode(signed: EvmSigned) {
    check(typeof signed.raw === 'string' && /^0x(?:02[\da-f]{2,1024}|04[\da-f]{2,2048})$/.test(signed.raw));
    const tx = Transaction.from(signed.raw);
    check((tx.type === 2 || tx.type === 4) && tx.isSigned() &&
        (tx.chainId === sepoliaChainId || tx.chainId === ethereumChainId) && tx.hash === hash(signed.txid) &&
        tx.serialized === signed.raw && tx.accessList?.length === 0 && tx.to && tx.to !== tx.from &&
        tx.maxFeePerGas !== null && tx.maxPriorityFeePerGas !== null && BigInt(tx.to) > 0xffffn &&
        tx.maxPriorityFeePerGas > 0n && tx.maxFeePerGas <= 500_000_000_000n &&
        tx.maxPriorityFeePerGas <= tx.maxFeePerGas);
    if (tx.type === 4) {
        check(tx.chainId === sepoliaChainId && tx.value === 0n && tx.authorizationList?.length === 1 &&
            tokenGasAllowed(Number(tx.gasLimit), true));
    } else {
        check(tx.data === '0x' ? tx.value > 0n && tx.gasLimit >= BigInt(nativeGas) && tx.gasLimit <= BigInt(maxFundingGas) :
            tx.value === 0n && tx.gasLimit >= 21_000n && tx.gasLimit <= maxGas &&
            /^0xa9059cbb0{24}[\da-f]{104}$/.test(tx.data) && BigInt('0x' + tx.data.slice(-64)) > 0n);
    }
    return tx as typeof tx & { maxFeePerGas: bigint; maxPriorityFeePerGas: bigint };
}

type Decoded = ReturnType<typeof decode>;

function matchIntent(intent: EvmIntent, tx: Decoded): void {
    check(!intent.sponsor && tx.type === 2);
    const { step, item, feeAddress, contract, target } = intent;
    const to = step === 'token' ? contract : step === 'fund' ? item.address : step === 'refund' ? feeAddress : target;
    check(intent.from === (step === 'fund' ? feeAddress : item.address) && tx.from === intent.from && tx.to === address(to) &&
        tx.nonce === intent.nonce && tx.gasLimit === BigInt(intent.gasLimit) && tx.maxFeePerGas === BigInt(intent.maxFeePerGas) &&
        tx.maxPriorityFeePerGas === BigInt(intent.maxPriorityFeePerGas) && tx.value === (step === 'token' ? 0n : BigInt(intent.units)) &&
        tx.data === (step === 'token' ? transfer(target, BigInt(intent.units)) : '0x'));
}

// Rebuild all signed type-4 fields. Comparing only the outer hash supplied by
// the RPC would not authenticate the order's authorization or its nonce.
function observedAuthorizations(data: Json, revokeCount?: number): Transaction {
    const signature = (entry: Json) => {
        const parity = integer(entry.yParity ?? entry.v);
        matches((parity === 0 || parity === 1) && (entry.v === undefined || integer(entry.v) === parity));
        return Signature.from({ yParity: parity, r: toBeHex(scalar(entry.r), 32), s: toBeHex(scalar(entry.s), 32) });
    };
    try {
        matches(data.type === '0x4' && quantity(data.chainId) === sepoliaChainId &&
            Array.isArray(data.accessList) && !data.accessList.length &&
            Array.isArray(data.authorizationList) && data.authorizationList.length === (revokeCount ?? 1) &&
            typeof data.input === 'string' && (revokeCount ? data.input === '0x' : /^0x[0-9a-f]{8,1024}$/.test(data.input)));
        const tx = Transaction.from({
            type: 4, chainId: sepoliaChainId, nonce: integer(data.nonce), to: address(data.to), value: quantity(data.value),
            maxFeePerGas: quantity(data.maxFeePerGas), maxPriorityFeePerGas: quantity(data.maxPriorityFeePerGas),
            gasLimit: quantity(data.gas), data: data.input, accessList: [], signature: signature(data),
            authorizationList: data.authorizationList.map(obj).map(auth => ({
                chainId: quantity(auth.chainId), address: address(auth.address),
                nonce: quantity(auth.nonce), signature: signature(auth),
            })),
        });
        matches(tx.hash === hash(data.hash) && tx.from === address(data.from));
        return tx;
    } catch {
        throw new Conflict('链上代付交易或订单授权与原签名不符。');
    }
}

function matchChainTransaction(tx: Decoded, observed: Json): void {
    if (tx.type === 4) {
        matches(observedAuthorizations(observed).serialized === tx.serialized);
        return;
    }
    matches(observed.hash === tx.hash && quantity(observed.chainId) === tx.chainId && observed.type === '0x2' &&
        address(observed.from) === tx.from && address(observed.to) === tx.to && observed.input === tx.data &&
        quantity(observed.value) === tx.value && quantity(observed.gas) === tx.gasLimit && integer(observed.nonce) === tx.nonce &&
        quantity(observed.maxFeePerGas) === tx.maxFeePerGas && quantity(observed.maxPriorityFeePerGas) === tx.maxPriorityFeePerGas &&
        Array.isArray(observed.accessList) && !observed.accessList.length && integer(observed.v) === tx.signature.yParity &&
        (observed.yParity === undefined || integer(observed.yParity) === tx.signature.yParity) &&
        scalar(observed.r) === BigInt(tx.signature.r) && scalar(observed.s) === BigInt(tx.signature.s));
}

async function execution(rpc: Rpc, tip: Heads, tx: Transaction, receipt: Json, observed: Json) {
    check(tx.hash && tx.maxPriorityFeePerGas !== null && tx.maxFeePerGas !== null);
    const { height, blockHash, confirmations, base } = await locate(rpc, tip, receipt, observed, tx.hash);
    const gas = quantity(receipt.gasUsed);
    const price = quantity(receipt.effectiveGasPrice);
    const offered = base + tx.maxPriorityFeePerGas;
    matches(receipt.type === (tx.type === 4 ? '0x4' : '0x2') && receipt.contractAddress === null &&
        gas >= 21_000n && gas <= tx.gasLimit && tx.maxFeePerGas >= base &&
        price === (offered > tx.maxFeePerGas ? tx.maxFeePerGas : offered) &&
        (observed.gasPrice === undefined || quantity(observed.gasPrice) === price));
    return { height, blockHash, confirmations, fee: String(gas * price) };
}

async function reconcile(rpc: Rpc, tip: Heads, tx: Decoded, intent: EvmIntent, reconcileNativeLog: boolean): Promise<EvmStatus> {
    const [found, result] = await Promise.all([rpc('eth_getTransactionByHash', [tx.hash]), rpc('eth_getTransactionReceipt', [tx.hash])]);
    if (found === null && result === null) {
        for (const tag of [pin(tip.latest), 'pending']) {
            matches(integer(await rpc('eth_getTransactionCount', [tx.from, tag])) === tx.nonce);
            if (intent.sponsor) matches(integer(await rpc('eth_getTransactionCount', [intent.item.address, tag])) === intent.snapshot.sourceNonce);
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
    const summary = await execution(rpc, tip, tx, receipt, observed);
    const { height, blockHash, confirmations } = summary;
    matches(Array.isArray(receipt.logs));
    if (receipt.status === '0x1' && intent.step === 'token') {
        const logs = transfers(receipt, intent.contract!);
        const [log] = logs;
        if (logs.length !== 1 || !log || log.from !== intent.item.address || log.to !== intent.target || log.units !== BigInt(intent.units)) {
            return { state: 'conflict', ...summary };
        }
    } else if (receipt.logs.length) {
        matches(receipt.status === '0x1' && tx.data === '0x' && receipt.logs.length === 1);
        const [log] = transfers(receipt, systemAddress);
        matches(log && log.from === tx.from && log.to === tx.to && log.units === tx.value);
    }
    if (height > tip.finalized.height || confirmations < intent.minimum) return { state: 'pending', ...summary };
    if (intent.sponsor) await applied(rpc, tip, blockHash, intent.item.address, intent.sponsor.delegate, BigInt(intent.snapshot.sourceNonce));
    if (reconcileNativeLog && intent.step === 'eth' && receipt.status === '0x1' && receipt.logs.length) {
        return { state: 'confirmed', ...summary, reconciledNativeLog: true };
    }
    return { state: receipt.status === '0x1' ? 'confirmed' : 'failed', ...summary };
}

// Each inspection has its own cache. Original receipts, block headers and code
// reads can overlap across orders, but a later signature or POST gets fresh data.
function sharedReads(rpc: Rpc): Rpc {
    const reads = new Map<string, Promise<unknown>>();
    return (method, params) => {
        const key = JSON.stringify([method, params]);
        const result = reads.get(key) ?? rpc(method, params);
        reads.set(key, result);
        return result;
    };
}

function revokeGroup(items: RevokeItem[]) {
    check(Array.isArray(items) && items.length > 0 && items.length <= revokeBatchSize);
    const sources = new Set<string>();
    const ids = new Set<string>();
    const nonces = new Set<number>();
    const first = items[0]!.intent;
    for (const item of items) {
        verifyRevokeItem(item);
        const { intent, id } = item;
        check(validate(intent).chainId === sepoliaChainId && intent.sponsor &&
            revokeGroupKey(intent) === revokeGroupKey(first) && !ids.has(id) &&
            !sources.has(intent.item.address) && !nonces.has(intent.nonce), '撤销计划包含重复地址或不同授权范围。');
        ids.add(id);
        sources.add(intent.item.address);
        nonces.add(intent.nonce);
    }
}

async function revokeAccount(rpc: Rpc, tip: Heads, owner: string) {
    const read = async (tag: Tag) => {
        const [state, code] = await Promise.all([account(rpc, owner, tag), rpc('eth_getCode', [owner, tag])]);
        check(typeof code === 'string' && /^0x(?:[\da-f]{2})*$/.test(code));
        return { ...state, code };
    };
    const current = await read(pin(tip.latest));
    for (const tag of [pin(tip.finalized), 'pending'] as const) {
        const other = await read(tag);
        if (current.code !== other.code || current.nonce !== other.nonce || current.wei !== other.wei) {
            throw new ResourceWait('账户委托、余额或交易序号尚未最终确认，请稍后复核。');
        }
    }
    return current;
}

async function revokeMember(rpc: Rpc, tip: Heads, { intent, signed }: RevokeItem) {
    try {
        const result = await reconcile(rpc, tip, decode(signed), intent, false);
        if (result.state === 'conflict') return 'conflict';
        if (result.state !== 'confirmed' && result.state !== 'failed') throw new ResourceWait('原代付交易尚未最终确认。');
        const owner = await revokeAccount(rpc, tip, intent.item.address);
        const expected = intent.snapshot.sourceNonce + 1;
        if (owner.code === '0x' && owner.nonce > expected) return 'cleared';
        return owner.code === delegation(intent.sponsor!.delegate) && owner.nonce === expected ? 'active' : 'conflict';
    } catch (error) {
        if (error instanceof Conflict) return 'conflict';
        throw error;
    }
}

async function revokeQuote(rpc: Rpc, tip: Heads, items: RevokeItem[], locked?: RevokePlan) {
    const states = await Promise.all(items.map(item => revokeMember(rpc, tip, item)));
    const active = items.filter((_, i) => states[i] === 'active');
    const cleared = items.filter((_, i) => states[i] === 'cleared').map(item => item.id);
    const conflicts = items.filter((_, i) => states[i] === 'conflict').map(item => item.id);
    const result = { cleared, ...(conflicts.length ? { conflicts } : {}) };
    check(!locked || active.length === items.length, '订单委托发生变化，不能使用原撤销计划。');
    if (!active.length) return { plan: null, ...result };
    const { feeAddress, sponsor } = active[0]!.intent;
    const [payer, ...implementations] = await Promise.all([revokeAccount(rpc, tip, feeAddress),
        ...([pin(tip.latest), pin(tip.finalized), 'pending'] as const).map(tag => sponsorCode(rpc, sponsor!.delegate, tag))] as const);
    check(implementations.every(Boolean) && payer.code === '0x' && active.every(({ intent }) => intent.nonce < payer.nonce) &&
        (!locked || locked.nonce === payer.nonce), '代付合约、专户代码或交易序号与撤销记录不符。');
    const minimum = (a: bigint, b: bigint) => a < b ? a : b;
    const priority = locked ? BigInt(locked.maxPriorityFeePerGas) : active.map(i => BigInt(i.intent.maxPriorityFeePerGas)).reduce(minimum);
    const cap = locked ? BigInt(locked.maxFeePerGas) :
        active.map(i => BigInt(i.intent.maxFeePerGas)).reduce(minimum, 2n * tip.latest.base + priority);
    const gasLimit = revokeGas(active.length);
    if (tip.latest.base + priority > cap) throw new ResourceWait('当前费率超过原代付授权，等待费率回落。');
    if (payer.wei < BigInt(gasLimit) * cap) throw new ResourceWait('手续费专户 ETH 不足，等待补充撤销费用。');
    return { plan: { items: active, nonce: payer.nonce, gasLimit,
        maxFeePerGas: String(cap), maxPriorityFeePerGas: String(priority) }, ...result };
}

async function reconcileRevoke(rpc: Rpc, tip: Heads, { plan, signed }: RevokeBatch): ReturnType<RevokeNode['revokeStatus']> {
    const { items } = plan;
    const [found, result] = await Promise.all([
        rpc('eth_getTransactionByHash', [signed.txid]), rpc('eth_getTransactionReceipt', [signed.txid]),
    ]);
    if (found === null && result === null) {
        const payer = items[0]!.intent.feeAddress;
        for (const tag of [pin(tip.latest), 'pending']) {
            matches(integer(await rpc('eth_getTransactionCount', [payer, tag])) === plan.nonce);
        }
        return { status: { state: 'unknown' }, cleared: [] };
    }
    const observed = obj(found);
    const tx = observedAuthorizations(observed, items.length);
    matches(tx.serialized === signed.raw);
    if (result === null) {
        check(observed.blockHash === null && observed.blockNumber === null && observed.transactionIndex === null,
            '节点尚未提供已打包撤销交易的回执，请稍后重查。');
        return { status: { state: 'pending' }, cleared: [] };
    }
    const receipt = obj(result);
    const summary = await execution(rpc, tip, tx, receipt, observed);
    matches(Array.isArray(receipt.logs) && receipt.logs.length === 0);
    if (summary.height > tip.finalized.height || items.some(item => summary.confirmations < item.intent.minimum)) {
        return { status: { state: 'pending', ...summary }, cleared: [] };
    }
    // Each tuple is processed separately. The outer transaction can succeed with
    // skipped authorizations, and another transaction may have cleared one first.
    const settled = await Promise.all(items.map(async ({ intent }) => {
        const tag = pin(tip.finalized);
        const owner = intent.item.address;
        const [code, count] = await Promise.all([rpc('eth_getCode', [owner, tag]), rpc('eth_getTransactionCount', [owner, tag])]);
        check(typeof code === 'string' && /^0x(?:[\da-f]{2})*$/.test(code));
        const nonce = quantity(count);
        return code === '0x' && nonce >= BigInt(intent.snapshot.sourceNonce) + 2n;
    }));
    return { status: { state: receipt.status === '0x1' ? 'confirmed' : 'failed', ...summary },
        cleared: items.filter((_, i) => settled[i]).map(item => item.id) };
}

export class EthereumNode implements EvmNode, RevokeNode {
    constructor(private readonly url: string, private readonly signal: AbortSignal, private readonly credentials?: NodeCredentials) {}

    private async rpc(chainId: bigint): Promise<Rpc> {
        check(chainId === ethereumChainId || chainId === sepoliaChainId);
        const read = await networkReader(chainId === ethereumChainId ? 'ethereum-mainnet' : 'ethereum-sepolia',
            this.url, AbortSignal.any([this.signal, AbortSignal.timeout(60_000)]), this.credentials);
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

    async feeBalance(mainnet: boolean, payer: string): Promise<{ balance: string; rate: string }> {
        const owner = address(payer);
        const chainId = mainnet ? ethereumChainId : sepoliaChainId;
        const rpc = await this.rpc(chainId);
        const tip = await heads(rpc, chainId);
        const [balance, priority] = await Promise.all([
            rpc('eth_getBalance', [owner, pin(tip.latest)]), rpc('eth_maxPriorityFeePerGas', []),
        ]);
        await recheck(rpc, tip);
        return { balance: String(quantity(balance)), rate: String(2n * tip.latest.base + quantity(priority)) };
    }

    private async revokeRead<T>(rpc: Rpc, use: (read: Rpc, tip: Heads) => Promise<T>): Promise<T> {
        try {
            const tip = await heads(rpc, sepoliaChainId);
            const result = await use(sharedReads(rpc), tip);
            await recheck(rpc, tip);
            return result;
        } catch (error) {
            this.signal.throwIfAborted();
            if (error instanceof InputError) throw error;
            throw new InputError('暂时无法核实 Sepolia 委托撤销状态，请稍后重查。');
        }
    }

    async inspectRevoke(items: RevokeItem[]) {
        const orders = structuredClone(items);
        revokeGroup(orders);
        return this.revokeRead(await this.rpc(sepoliaChainId), (read, tip) => revokeQuote(read, tip, orders));
    }

    async broadcastRevoke(batch: RevokeBatch, guard: () => void): Promise<void> {
        const approved = structuredClone(batch);
        verifyRevokeBatch(approved);
        const { plan, signed } = approved;
        const rpc = await this.rpc(sepoliaChainId);
        await this.revokeRead(rpc, async (read, tip) => {
            await revokeQuote(read, tip, plan.items, plan);
            check(await read('eth_getTransactionByHash', [signed.txid]) === null &&
                await read('eth_getTransactionReceipt', [signed.txid]) === null, '已找到原撤销交易，请直接查链。');
        });
        await guard();
        this.signal.throwIfAborted();
        try {
            check(await rpc('eth_sendRawTransaction', [signed.raw]) === signed.txid);
        } catch {
            this.signal.throwIfAborted();
            throw new InputError('无法确认撤销交易的广播结果，请按原交易哈希查链。');
        }
    }

    async revokeStatus(batch: RevokeBatch): ReturnType<RevokeNode['revokeStatus']> {
        const approved = structuredClone(batch);
        verifyRevokeBatch(approved);
        return this.revokeRead(await this.rpc(sepoliaChainId), async (read, tip) => {
            try {
                return await reconcileRevoke(read, tip, approved);
            } catch (error) {
                if (!(error instanceof Conflict)) throw error;
                return { status: { state: 'conflict' as const }, cleared: [] };
            }
        });
    }

    async discover(addresses: string[], mainnet: boolean, contract: string | null, minimum: number,
        previous: (LocalBoundary | undefined)[] = []): Promise<LocalObservation[]> {
        const chainId = mainnet ? ethereumChainId : sepoliaChainId;
        const rpc = await this.rpc(chainId);
        const tip = await heads(rpc, chainId);
        if (contract !== null) await tokenCode(rpc, contract, pin(tip.finalized));
        const results = await Promise.all(addresses.map((source, i) => discoverAddress(rpc, tip, source, contract, minimum, previous[i])));
        await recheck(rpc, tip);
        return results;
    }

    async inspect(context: EvmContext, locked?: EvmSnapshot, funded?: EvmFundingBudget): Promise<EvmSnapshot> {
        try {
            const { sum, chainId } = validate(context);
            assertEvmAllowed(context.scope);
            const rpc = await this.rpc(chainId);
            const tip = await heads(rpc, chainId);
            return await review(rpc, tip, context, sum, locked, funded);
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
            if (tx.type === 4) check(approved?.sponsor && beforeSend);
            if (tx.chainId === ethereumChainId || (tx.data === '0x' && tx.gasLimit > BigInt(nativeGas))) check(approved && beforeSend);
            if (approved) {
                assertEvmAllowed(approved.scope, approved.step);
                verifyEvm(approved, { raw, txid });
            }
            const rpc = await this.rpc(tx.chainId);
            const tip = await heads(rpc, tx.chainId);
            if (approved?.sponsor) {
                const { sum, chainId } = validate(approved);
                check(tx.type === 4 && chainId === tx.chainId);
                await review(rpc, tip, approved, sum, approved.snapshot);
                check(await rpc('eth_getTransactionByHash', [txid]) === null && await rpc('eth_getTransactionReceipt', [txid]) === null);
            } else {
                for (const tag of [pin(tip.latest), 'pending']) {
                    check(integer(await rpc('eth_getTransactionCount', [tx.from, tag])) === tx.nonce);
                }
            }
            if (beforeSend) await beforeSend();
            this.signal.throwIfAborted();
            if (approved) assertEvmAllowed(approved.scope, approved.step);
            if (approved?.sponsor) liveSponsor(approved.sponsor.deadline, tip);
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
            if (intent.sponsor) verifyEvm(intent, signed);
            else matchIntent(intent, tx);
            const rpc = await this.rpc(chainId);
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
