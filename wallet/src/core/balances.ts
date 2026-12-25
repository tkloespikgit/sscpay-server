import timers from 'node:timers/promises';
import { sha256 } from '@noble/hashes/sha2.js';
import { bytesToHex, hexToBytes } from '@noble/hashes/utils.js';
import { bech32, createBase58check } from '@scure/base';
import { Transaction } from '@scure/btc-signer';
import { ethereumAddress } from './hd.js';
import { networkGenesis } from './mainnet.js';
import { isOtherPreset, networkPreset } from './network-presets.js';
import { checkApiKey, tatumEndpoint, type NodeCredentials } from './node-credentials.js';
import { contracts } from './payment-config.js';
import type { Item } from './sync-protocol.js';
import { tatumAddress, tatumAddressScript, tatumUnits } from './tatum-index.js';
import { tatumProof } from './tatum-proof.js';
import { TatumRpc } from './tatum-rpc.js';
import { InputError } from './wallet.js';

/** Network pins come from local configuration, never from a sync response. */
export interface BalanceConfig {
    network: string;
    asset: string;
    nodeUrl: string;
    genesisHash: string;
    contractAddress: string;
    evidence?: Record<string, Item['evidence']>;
}

/** A point-in-time observation, not a spend authorization or evidence of an order payment. */
export interface BalanceObservation {
    address: string;
    units: string;
    height: number;
    blockHash: string;
    observedAt: string;
}

type Header = { height: number; hash: string; milliseconds: number };
type Read = (path: string, body?: object | string, fullBlock?: boolean) => Promise<string>;
const base58 = createBase58check(sha256);
const { ethereum: mainnetErc20, tron: mainnetTrc20 } = contracts('mainnet');

class ObservationError extends Error {}

export class NodeNotFound extends ObservationError {}

function check(valid: unknown, message = '节点数据不完整或不一致，无法核实余额。'): asserts valid {
    if (!valid) throw new ObservationError(message);
}

function record(value: unknown): Record<string, unknown> {
    check(typeof value === 'object' && value !== null && !Array.isArray(value));
    return value as Record<string, unknown>;
}

function integer(value: unknown): number {
    check(typeof value === 'number' && Number.isSafeInteger(value) && value >= 0);
    return value;
}

function hash(value: unknown): string {
    check(typeof value === 'string' && /^[0-9a-fA-F]{64}$/.test(value) && !/^0+$/.test(value));
    return value.toLowerCase();
}

function fresh(header: Header, utxo = false): void {
    const age = Date.now() - header.milliseconds;
    check(header.height > 0 && age <= 3600_000 && age >= (utxo ? -7200_000 : -300_000),
        '节点区块时间异常或数据陈旧，请检查节点及本机时间。');
}

// Synchronous syntax check for archived policies. All live reads use networkReader.
export function parseNodeUrl(endpoint: string): URL {
    try {
        check(typeof endpoint === 'string' && endpoint.length <= 2048 && !/[\s\\?#]/u.test(endpoint));
        const url = new URL(endpoint);
        const local = ['localhost', '127.0.0.1', '[::1]'].includes(url.hostname);
        check(!url.username && !url.password && (url.protocol === 'https:' || (local && url.protocol === 'http:')));
        return url;
    } catch {
        throw new InputError('节点须使用 HTTPS 或本机 HTTP，网址不得包含账号、密码、查询参数或片段。');
    }
}

export async function verifyNodeUrl(network: string, endpoint: string): Promise<URL> {
    const url = parseNodeUrl(endpoint);
    if (await isOtherPreset(network, url.href)) throw new InputError('此预设节点属于其他网络，请核对所选网络。');
    if (/(^|\.)tatum\.io\.?$/.test(url.hostname) && endpoint !== networkPreset(network)?.tatumUrl) {
        throw new InputError('请在节点设置中选择当前网络的 Tatum 预设，密钥不能填写在网址中。');
    }
    return url;
}

function tronRead(path: string, body: object | string | undefined): boolean {
    if (body === undefined) return /^\/v1\/accounts\/[A-Za-z0-9]+\/transactions\/trc20(?:\?[^#]*)?$/.test(path);
    return typeof body === 'object' && /^\/wallet(?:solidity)?\/(?:get[a-z0-9]+|triggerconstantcontract)$/.test(path);
}

function utxoRead(path: string, body: object | string | undefined): boolean {
    if (!body) return path.startsWith('/v4/data/');
    return typeof body === 'object' && 'method' in body && (body.method === 'estimatesmartfee' ||
        (typeof body.method === 'string' && body.method.startsWith('get')));
}

function retryDelay(header: string | null): number {
    if (!header) return 1700;
    const ms = /^\d+$/.test(header) ? Number(header) * 1000 : Date.parse(header) - Date.now();
    if (Number.isNaN(ms) || ms < 0) return 1700;
    check(ms <= 5000, '节点访问过于频繁，请稍后重试。');
    return ms;
}

// Bind the immutable endpoint before the first request. Reuse the reader through
// the final broadcast so no extra async work occurs after the signing guard.
export async function networkReader(network: string, endpoint: string, signal: AbortSignal, credentials?: NodeCredentials): Promise<Read> {
    const url = await verifyNodeUrl(network, endpoint);
    signal.throwIfAborted();
    const preset = networkPreset(network);
    let apiKey: string | undefined;
    if (preset?.tatumUrl === endpoint) {
        if (!credentials) throw new InputError('请先设置本钱包的 Tatum API Key。');
        apiKey = await credentials(network);
        signal.throwIfAborted();
        checkApiKey(apiKey);
    }
    const tronGrid = preset?.provider === 'TronGrid' && preset.url === url.href.replace(/\/$/, '');
    const tatumUtxo = !!apiKey && (network.startsWith('bitcoin-') || network.startsWith('litecoin-'));
    return async (path, body, fullBlock = false) => {
        // Full blocks include every transaction. Keep ordinary responses on the smaller budget.
        const maxResponse = fullBlock ? 8 * 1024 * 1024 : 512 * 1024;
        signal.throwIfAborted();
        const address = apiKey ? tatumEndpoint(network, path, body) : path ? url.href.replace(/\/$/, '') + path : url.href;
        const options: RequestInit = {
            ...(body ? {
                method: 'POST', headers: { 'Content-Type': typeof body === 'string' ? 'text/plain' : 'application/json' },
                body: typeof body === 'string' ? body : JSON.stringify(body),
            } : {}),
            signal, redirect: 'error', credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer',
        };
        if (apiKey) options.headers = { ...options.headers, 'x-api-key': apiKey };
        let response = await fetch(address, options);
        if (response.status === 429 && !response.redirected &&
            ((tronGrid && tronRead(path, body)) || (tatumUtxo && utxoRead(path, body)))) {
            await response.body?.cancel();
            await timers.setTimeout(retryDelay(response.headers.get('retry-after')), undefined, { signal });
            signal.throwIfAborted();
            response = await fetch(address, options);
        }
        if (apiKey && [401, 403, 429].includes(response.status)) {
            await response.body?.cancel();
            if (response.status === 403 && path.startsWith('/v4/data/blockchains/utxo/info?')) {
                throw new InputError('Tatum 无法核实未花费输出，该输出可能已花费。请重新查链并核对访问权限。');
            }
            throw new InputError(response.status === 429 ? 'Tatum 请求已限流，请稍后重试。' :
                'Tatum 拒绝访问，请核对 API Key 所属网络、访问限制与套餐权限。');
        }
        const legacyLookupError = response.status === 500 && tatumUtxo && path === '' && typeof body === 'object' &&
            body && 'method' in body && body.method === 'getrawtransaction' && 'params' in body &&
            Array.isArray(body.params) && body.params.length === 2 && body.params[1] === true;
        if ((response.status !== 200 && !legacyLookupError) || response.redirected) {
            await response.body?.cancel();
            if (response.status === 404 && !response.redirected && !body) throw new NodeNotFound('节点未找到该记录。');
            throw new ObservationError('节点暂不可用。');
        }
        check(response.body);
        const stream = response.body.getReader();
        const chunks: Uint8Array[] = [];
        let size = 0;
        try {
            check(Number(response.headers.get('content-length')) <= maxResponse);
            while (true) {
                const chunk = await stream.read();
                if (chunk.done) break;
                size += chunk.value.byteLength;
                check(size <= maxResponse);
                chunks.push(chunk.value);
            }
        } finally {
            await stream.cancel();
        }
        const text = new TextDecoder('utf-8', { fatal: true }).decode(Buffer.concat(chunks));
        if (legacyLookupError) {
            const envelope = record(JSON.parse(text));
            check(envelope.result === null && record(envelope.error).code === -5 && !('jsonrpc' in envelope));
        }
        return text;
    };
}

function observation(header: Header, address: string, balance: bigint): BalanceObservation {
    return {
        address, units: balance.toString(), height: header.height, blockHash: header.hash,
        observedAt: new Date().toISOString(),
    };
}

function quantity(value: unknown): bigint {
    check(typeof value === 'string' && /^0x(?:0|[1-9a-fA-F][0-9a-fA-F]{0,63})$/.test(value));
    return BigInt(value);
}

function word(value: unknown): bigint {
    check(typeof value === 'string' && /^0x[0-9a-fA-F]{64}$/.test(value));
    return BigInt(value);
}

function evmAddress(value: string): void {
    check(/^0x[0-9a-fA-F]{40}$/.test(value) && !/^0x0+$/.test(value));
    const hex = value.slice(2);
    check(hex === hex.toLowerCase() || hex === hex.toUpperCase() || value === ethereumAddress(hexToBytes(hex)));
}

function payments(config: BalanceConfig, address: string) {
    const events = config.evidence?.[address] ?? [];
    check(events.length <= 5, '单地址收款笔数超过核查上限，请人工复核。');
    return events.map(event => {
        const kind = config.asset === 'ETH' ? 'native' : config.asset === 'USDT' ? 'log' : 'vout';
        check(event.position.startsWith(kind + ':') && /^(native|log|vout):(0|[1-9]\d{0,9})$/.test(event.position));
        const index = integer(Number(event.position.split(':')[1]));
        check(kind !== 'native' || index === 0);
        return { tx: hash(event.tx_hash.replace(/^0x/, '')), index, units: BigInt(event.units) };
    });
}

function verifyTransfer(log: Record<string, unknown>, recipient: string, units: bigint, prefix: '' | '0x'): void {
    const topics = log.topics;
    check(Array.isArray(topics) && topics.length === 3 && topics.every(t => typeof t === 'string' && t.startsWith(prefix)));
    check(topics[0].toLowerCase() === prefix + 'ddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef');
    check(/^0{24}[a-f0-9]{40}$/i.test(topics[1].slice(prefix.length)) && topics[1].toLowerCase() !== topics[2].toLowerCase());
    check(topics[2].toLowerCase() === prefix + recipient.toLowerCase().padStart(64, '0'));
    check(typeof log.data === 'string' && log.data.startsWith(prefix) && word('0x' + log.data.slice(prefix.length)) === units);
}

async function ethereum(read: Read, config: BalanceConfig, addresses: string[]): Promise<BalanceObservation[]> {
    const { network, asset, contractAddress: contract } = config;
    check((asset === 'ETH' || asset === 'USDT') && !config.genesisHash);
    addresses.forEach(evmAddress);
    check(new Set(addresses.map(address => address.toLowerCase())).size === addresses.length);
    if (asset === 'USDT') {
        evmAddress(contract);
        check((network === 'ethereum-mainnet') === (contract.toLowerCase() === mainnetErc20), 'USDT 合约与网络不符。');
    }
    let serial = 0;
    const rpc = async (method: string, params: unknown[]): Promise<unknown> => {
        const id = ++serial;
        const response = record(JSON.parse(await read('', { jsonrpc: '2.0', id, method, params })));
        check(response.jsonrpc === '2.0' && response.id === id && !('error' in response));
        return response.result;
    };
    const chainId = network === 'ethereum-mainnet' ? 1n : 11155111n;
    check(quantity(await rpc('eth_chainId', [])) === chainId, 'Ethereum 链 ID 不符。');
    const block = record(await rpc('eth_getBlockByNumber', ['finalized', false]));
    check(typeof block.hash === 'string' && block.hash.startsWith('0x'));
    const header = {
        height: integer(Number(quantity(block.number))), hash: hash(block.hash.slice(2)),
        milliseconds: integer(Number(quantity(block.timestamp)) * 1000),
    };
    fresh(header);
    // EIP-1898 pins every read to the same finalized block, including token metadata.
    const pin = { blockHash: block.hash, requireCanonical: true };
    const call = async (data: string) => word(await rpc('eth_call', [{ to: contract, data }, pin]));
    if (asset === 'USDT') check(await call('0x313ce567') === 6n, 'USDT 合约精度不符。');
    const results = await Promise.all(addresses.map(async address => {
        const units = asset === 'ETH' ? quantity(await rpc('eth_getBalance', [address, pin]))
            : await call('0x70a08231' + address.slice(2).toLowerCase().padStart(64, '0'));
        for (const event of payments(config, address)) {
            const id = '0x' + event.tx;
            const receipt = record(await rpc('eth_getTransactionReceipt', [id]));
            const height = integer(Number(quantity(receipt.blockNumber)));
            const index = integer(Number(quantity(receipt.transactionIndex)));
            check(receipt.transactionHash === id && receipt.status === '0x1' && height > 0 && height <= header.height);
            const mined = height === header.height ? block : record(await rpc('eth_getBlockByNumber', [receipt.blockNumber, false]));
            check(mined.number === receipt.blockNumber && typeof mined.hash === 'string' && /^0x[0-9a-f]{64}$/.test(mined.hash)
                && mined.hash === receipt.blockHash && Array.isArray(mined.transactions) && mined.transactions[index] === id);
            const sameBlock = (data: Record<string, unknown>) => data.blockHash === mined.hash &&
                data.blockNumber === mined.number && data.transactionIndex === receipt.transactionIndex;
            if (asset === 'ETH') {
                const tx = record(await rpc('eth_getTransactionByHash', [id]));
                check(sameBlock(tx) && tx.hash === id && (tx.chainId === undefined || quantity(tx.chainId) === chainId));
                check(typeof tx.from === 'string' && typeof tx.to === 'string' && tx.to.toLowerCase() === address.toLowerCase()
                    && tx.from.toLowerCase() !== address.toLowerCase() && quantity(tx.value) === event.units);
                evmAddress(tx.from);
            } else {
                check(Array.isArray(receipt.logs));
                const logs = receipt.logs.map(record).filter(log => quantity(log.logIndex) === BigInt(event.index));
                const [log] = logs;
                check(logs.length === 1 && log && sameBlock(log) && log.transactionHash === id && log.removed === false &&
                    typeof log.address === 'string' && log.address.toLowerCase() === contract.toLowerCase());
                verifyTransfer(log, address.slice(2), event.units, '0x');
            }
        }
        return observation(header, address, units);
    }));
    const canonical = record(await rpc('eth_getBlockByNumber', [block.number, false]));
    check(canonical.hash === block.hash && canonical.number === block.number && canonical.timestamp === block.timestamp);
    fresh(header);
    return results;
}

function tronHex(address: string): string {
    check(/^T[1-9A-HJ-NP-Za-km-z]{33}$/.test(address));
    const bytes = base58.decode(address);
    check(bytes.length === 21 && bytes[0] === 0x41 && bytes.subarray(1).some(byte => byte !== 0));
    return bytesToHex(bytes.subarray(1));
}

async function tron(read: Read, config: BalanceConfig, addresses: string[]): Promise<BalanceObservation[]> {
    const contract = config.contractAddress;
    check(config.asset === 'USDT' && (config.network === 'tron-mainnet') === (contract === mainnetTrc20),
        'TRON 资产或合约与网络不符。');
    tronHex(contract);
    const parameters = addresses.map(address => tronHex(address).padStart(64, '0'));
    const genesis = hash(config.genesisHash);
    const getBlock = async (first = false): Promise<Header> => {
        const block = record(JSON.parse(await read('/walletsolidity/getblock', first
            ? { detail: false, id_or_num: '0' } : { detail: false })));
        const raw = record(record(block.block_header).raw_data);
        const id = hash(block.blockID);
        const height = integer(raw.number ?? (first ? 0 : null));
        check(!('Error' in block) && id.startsWith(height.toString(16).padStart(16, '0')));
        if (first) check(height === 0 && id === genesis, 'TRON 创世块不符。');
        return { height, hash: id, milliseconds: first ? 0 : integer(raw.timestamp) };
    };
    const call = async (owner: string, selector: string, parameter: string) => {
        const response = record(JSON.parse(await read('/walletsolidity/triggerconstantcontract', {
            owner_address: owner, contract_address: contract, function_selector: selector, parameter, visible: true,
        })));
        check(!('Error' in response) && record(response.result).result === true);
        // The transport can report success even when the simulated execution failed.
        const ret = record(response.transaction).ret;
        if (ret !== undefined) {
            check(Array.isArray(ret));
            for (const outcome of ret) {
                const result = record(outcome);
                check(result.ret === undefined || result.ret === 'SUCESS' || result.ret === 'SUCCESS');
                check(result.contractRet === undefined || result.contractRet === 'SUCCESS');
            }
        }
        const values = response.constant_result;
        check(Array.isArray(values) && values.length === 1 && typeof values[0] === 'string');
        return word('0x' + values[0]);
    };
    await getBlock(true);
    // Validate historical receipts before the short solidified-state balance window.
    let receiptHeight = 0;
    for (const address of addresses) {
        for (const event of payments(config, address)) {
            const info = record(JSON.parse(await read('/walletsolidity/gettransactioninfobyid', { value: event.tx })));
            check(hash(info.id) === event.tx && integer(info.blockNumber) > 0 && record(info.receipt).result === 'SUCCESS'
                && (!info.result || info.result === 'SUCCESS') && Array.isArray(info.log));
            receiptHeight = Math.max(receiptHeight, integer(info.blockNumber));
            const log = record(info.log[event.index]);
            check(typeof log.address === 'string' && log.address.toLowerCase().replace(/^41(?=.{40}$)/, '') === tronHex(contract));
            verifyTransfer(log, tronHex(address), event.units, '');
        }
    }
    const header = await getBlock();
    check(header.height >= receiptHeight);
    fresh(header);
    const [owner] = addresses;
    check(owner && await call(owner, 'decimals()', '') === 6n, 'USDT 合约精度不符。');
    const results = await Promise.all(addresses.map(async (address, index) =>
        observation(header, address, await call(address, 'balanceOf(address)', parameters[index]!))));
    // SolidityNode queries use its current solidified state, with no per-call block pin.
    const after = await getBlock();
    check(after.hash === header.hash && after.milliseconds === header.milliseconds, '固化区块已变化，请重新查询。');
    fresh(header);
    return results;
}

function validateUtxoAddress(address: string, bitcoin: boolean, mainnet: boolean): void {
    if (bitcoin && /^(bc|tb)1/.test(address)) {
        const { prefix, words } = bech32.decode(address);
        check(prefix === (mainnet ? 'bc' : 'tb') && words[0] === 0 && bech32.fromWords(words.slice(1)).length === 20);
        return;
    }
    const bytes = base58.decode(address);
    check(bytes.length === 21 && bytes[0] === (mainnet ? (bitcoin ? 0 : 0x30) : 0x6f));
}

// Esplora reports satoshis as JSON integers. Cumulative flows can exceed 2^53.
export function parseEsplora(text: string): unknown {
    return JSON.parse(text, (key: string, value: unknown, context?: { source?: string }) => {
        if (key === 'value' || key === 'fee' || key === 'funded_txo_sum' || key === 'spent_txo_sum') {
            check(typeof value === 'number' && context?.source && /^(0|[1-9]\d{0,77})$/.test(context.source));
            return BigInt(context.source);
        }
        return value;
    });
}

async function tatumBalances(read: Read, config: BalanceConfig, addresses: string[]): Promise<BalanceObservation[]> {
    const rpc = new TatumRpc(read, config.network);
    check(await rpc.blockHash(0) === config.genesisHash, '节点创世块不符。');
    const tip = await rpc.bestHash();
    const block = await rpc.header(tip);
    const header = { height: block.height, hash: tip, milliseconds: block.timestamp * 1000 };
    fresh(header, true);
    const results: BalanceObservation[] = [];
    for (const address of addresses) {
        const script = tatumAddressScript(config.network, address);
        // A paired receipt can already be spent. Prove its original transfer separately
        // from the address's current unspent balance.
        for (const event of payments(config, address)) {
            const found = await rpc.transaction(event.tx);
            check(found.blockHash && found.confirmations <= block.height &&
                await rpc.blockHash(block.height - found.confirmations + 1) === found.blockHash);
            const proof = tatumProof(await rpc.proof(event.tx, found.blockHash), event.tx, found.blockHash);
            check(proof.pos > 0 && found.raw.length <= 1048576);
            const tx = Transaction.fromRaw(hexToBytes(found.raw), { allowUnknownOutputs: true });
            const output = tx.getOutput(event.index);
            check(tx.id === event.tx && tx.hex === found.raw && output.amount === event.units &&
                output.script && bytesToHex(output.script) === script);
        }
        const data = await tatumAddress(read, config.network, address);
        check(!data.pending, '地址有未确认交易。');
        for (const { txid, vout, value, height } of data.outputs) {
            const out = await rpc.output(txid, vout, tip);
            check(out && out.script === script && tatumUnits(out.amount) === value && height <= block.height &&
                out.confirmations === block.height - height + 1);
        }
        results.push(observation(header, address, data.balance));
    }
    check(await rpc.bestHash() === tip, '链头已变化，请重新查询。');
    fresh(header, true);
    return results;
}

async function utxo(read: Read, config: BalanceConfig, addresses: string[]): Promise<BalanceObservation[]> {
    const bitcoin = config.network.startsWith('bitcoin-');
    check(config.asset === (bitcoin ? 'BTC' : 'LTC'));
    addresses.forEach(address => validateUtxoAddress(address, bitcoin, config.network.endsWith('-mainnet')));
    if (config.nodeUrl === networkPreset(config.network)?.tatumUrl) return tatumBalances(read, config, addresses);
    const genesis = hash(config.genesisHash);
    check(hash((await read('/block-height/0')).trim()) === genesis, '节点创世块不符。');
    const tip = hash((await read('/blocks/tip/hash')).trim());
    const block = record(JSON.parse(await read('/block/' + tip)));
    check(hash(block.id) === tip);
    const header = { height: integer(block.height), hash: tip, milliseconds: integer(block.timestamp) * 1000 };
    fresh(header, true);
    const results: BalanceObservation[] = [];
    const seen = new Set<string>();
    for (const address of addresses) {
        const path = '/address/' + address;
        for (const event of payments(config, address)) {
            const tx = record(parseEsplora(await read('/tx/' + event.tx)));
            const status = record(tx.status);
            const height = integer(status.block_height);
            check(hash(tx.txid) === event.tx && Array.isArray(tx.vout) && status.confirmed === true && height > 0 && height <= header.height);
            const blockHash = height === header.height ? tip : hash((await read('/block-height/' + height)).trim());
            const output = record(tx.vout[event.index]);
            check(hash(status.block_hash) === blockHash && output.scriptpubkey_address === address && output.value === event.units);
        }
        const account = record(parseEsplora(await read(path)));
        check(account.address === address && record(account.mempool_stats).tx_count === 0, '地址不匹配或有未确认交易。');
        const stats = record(account.chain_stats);
        const count = integer(stats.funded_txo_count) - integer(stats.spent_txo_count);
        check(count >= 0 && count <= 500, '未花费输出数量异常或超过单地址查询上限。');
        check(typeof stats.funded_txo_sum === 'bigint' && typeof stats.spent_txo_sum === 'bigint');
        const outputs = parseEsplora(await read(path + '/utxo'));
        check(Array.isArray(outputs) && outputs.length === count);
        let balance = 0n;
        for (const value of outputs) {
            const output = record(value);
            const status = record(output.status);
            const outpoint = hash(output.txid) + ':' + integer(output.vout);
            const height = integer(status.block_height);
            const blockHash = hash(status.block_hash);
            check(status.confirmed === true && height > 0 && height <= header.height &&
                (height !== header.height || blockHash === tip) && !seen.has(outpoint));
            seen.add(outpoint);
            check(typeof output.value === 'bigint');
            balance += output.value;
        }
        check(balance === stats.funded_txo_sum - stats.spent_txo_sum &&
            balance <= (bitcoin ? 2100000000000000n : 8400000000000000n));
        results.push(observation(header, address, balance));
    }
    check(hash((await read('/blocks/tip/hash')).trim()) === tip, '链头已变化，请重新查询。');
    fresh(header, true);
    return results;
}

/** Query one bounded page of rederived addresses. The caller marks the whole page stale on failure. */
export async function observeBalances(config: BalanceConfig, addresses: string[], signal?: AbortSignal,
    credentials?: NodeCredentials): Promise<BalanceObservation[]> {
    const stop = new AbortController();
    try {
        const settings = { ...config };
        if (Object.hasOwn(networkGenesis, settings.network)) {
            check(settings.genesisHash === networkGenesis[settings.network as keyof typeof networkGenesis], '网络起始区块不符。');
        }
        check(Array.isArray(addresses) && addresses.length > 0 && addresses.length <= 5, '每批查询 1 至 5 个地址。');
        const batch = [...addresses];
        check(batch.every(a => typeof a === 'string' && a.length > 0 && a.length <= 100) && new Set(batch).size === batch.length);
        check(typeof settings.genesisHash === 'string' && typeof settings.contractAddress === 'string' &&
            (settings.asset === 'USDT' ? settings.contractAddress.length > 0 : settings.contractAddress === ''));
        const deadline = AbortSignal.any([stop.signal, AbortSignal.timeout(25_000), ...(signal ? [signal] : [])]);
        const read = await networkReader(settings.network, settings.nodeUrl, deadline, credentials);
        switch (settings.network) {
            case 'bitcoin-mainnet':
            case 'bitcoin-testnet':
            case 'litecoin-mainnet':
            case 'litecoin-testnet':
                return await utxo(read, settings, batch);
            case 'ethereum-mainnet':
            case 'ethereum-sepolia':
                return await ethereum(read, settings, batch);
            case 'tron-mainnet':
            case 'tron-shasta':
                return await tron(read, settings, batch);
            default:
                throw new ObservationError('不支持的查询网络。');
        }
    } catch (error) {
        if (error instanceof ObservationError) throw error;
        throw new ObservationError('无法核实链上余额，请检查节点、网络和地址。');
    } finally {
        stop.abort();
    }
}
