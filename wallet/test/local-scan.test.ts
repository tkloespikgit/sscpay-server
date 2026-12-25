import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { test, type TestContext } from 'node:test';
import { Address, NETWORK, OutScript, RawTx, Transaction } from '@scure/btc-signer';
import { id, toBeHex, toQuantity, zeroPadValue } from 'ethers';
import type { Scope } from '../src/contracts.js';
import { derivePublicAddress } from '../src/core/hd.js';
import { scanLocal } from '../src/core/local-scan.js';
import { localSource } from '../src/core/local-source.js';
import { mainnetGenesis, tronMainnetGenesis } from '../src/core/mainnet.js';
import { networkPreset } from '../src/core/network-presets.js';
import { contracts } from '../src/core/payment-config.js';
import { hash, sweepEligible, verifyItem } from '../src/core/sync-protocol.js';
import { tronAddressBytes } from '../src/core/tron-codec.js';
import { EsploraNode } from '../src/core/utxo-node.js';
import { newDraft } from '../src/core/wallet.js';

const wallet = newDraft({ environment: 'mainnet', name: 'Local test', passphrase: '' });
const url = 'https://node.invalid/local';
const signal = new AbortController().signal;
const tokens = contracts('mainnet');
const topic = id('Transfer(address,address,uint256)');

function scopeFor(branchIndex: number): Scope {
    return localSource(wallet, { kind: 'scanLocal', fingerprint: wallet.branches[branchIndex]!.fingerprint,
        first: 2, last: 102, nodeUrl: url, contractAddress: '' });
}

function mockNode(t: TestContext, lookup: (path: string, body: Record<string, unknown>) => unknown, base = url) {
    return t.mock.method(globalThis, 'fetch', async (endpoint: string, options: RequestInit) => {
        assert.ok(endpoint.startsWith(base));
        assert.equal(options.credentials, 'omit');
        assert.equal(options.redirect, 'error');
        assert.ok(options.signal);
        const body = options.body ? JSON.parse(String(options.body)) : {};
        const result = lookup(endpoint.slice(base.length), body);
        return typeof result === 'string' ? new Response(result) : Response.json(result);
    });
}

test('a local scan validates origin, allocation range, branch, token and cancellation before sending any requests', async t => {
    const mock = mockNode(t, () => assert.fail('no node access'));
    const scope = scopeFor(3);
    for (const [first, last] of [[0, 3], [1, 1], [3, 2], [2, 102], [102, 103], [2, 2.5]] as const) {
        await assert.rejects(scanLocal(wallet, scope, url, first, last, signal));
    }
    await assert.rejects(scanLocal(wallet, { ...scope, origin: url }, url, 2, 2, signal));
    await assert.rejects(scanLocal(wallet, scope, url, 2, 2, AbortSignal.abort()));
    scope.binding.contract_address = '0x' + '1'.repeat(40);
    scope.binding.ref = hash(JSON.stringify(['local', wallet.summary.id, scope.binding.source_fingerprint, '2-102', scope.binding.contract_address]));
    await assert.rejects(scanLocal(wallet, scope, url, 2, 2, signal));
    assert.equal(mock.mock.callCount(), 0);
});

test('temporary scan nodes from a different network are refused before the first request', async t => {
    const mock = mockNode(t, () => assert.fail('no node access'));
    const wrong = ['bitcoin-testnet', 'bitcoin-mainnet', 'ethereum-sepolia', 'tron-mainnet', 'tron-shasta'];
    for (const [index, network] of wrong.entries()) {
        const endpoint = networkPreset(network)!.url + '/';
        await assert.rejects(scanLocal(wallet, scopeFor(index), endpoint, 2, 2, signal), /其他网络/);
    }
    assert.equal(mock.mock.callCount(), 0);
});

function doubleHash(bytes: Buffer) {
    return createHash('sha256').update(createHash('sha256').update(bytes).digest()).digest();
}

for (const branchIndex of [0, 1]) {
    const branch = wallet.branches[branchIndex]!;
    test(branch.asset + ' scans across gaps and verifies each unspent output against its raw transaction and Merkle branch', async t => {
        const endpoint = networkPreset(branch.network)!.url;
        const scope = scopeFor(branchIndex);
        const minimum = branchIndex ? 12 : 6;
        const address = derivePublicAddress(branch, 6);
        const network = branchIndex ? { ...NETWORK, pubKeyHash: 0x30 } : NETWORK;
        const tip = '8'.repeat(64);
        const sibling = Buffer.alloc(32, 4);
        const funding = Transaction.fromRaw(RawTx.encode({
            version: 2, segwitFlag: false, witnesses: undefined, lockTime: 0,
            inputs: [{ txid: sibling, index: 0, finalScriptSig: Uint8Array.of(1), sequence: 0xffffffff }],
            outputs: [{ amount: 1234567n, script: OutScript.encode(Address(network).decode(address)) }],
        }));
        const txid = funding.id;
        const header = Buffer.alloc(80);
        doubleHash(Buffer.concat([sibling, Buffer.from(txid, 'hex').reverse()])).copy(header, 36);
        const block = doubleHash(header).reverse().toString('hex');
        let head = 99 + minimum;
        let units = 1234567;
        let pending = false;
        let spent = false;
        mockNode(t, path => {
            switch (path) {
                case '/fee-estimates': return { '6': 4.3 };
                case '/v1/fees/recommended': return { halfHourFee: 2, hourFee: 1, fastestFee: 3 };
                case '/block-height/0': return mainnetGenesis[branchIndex ? 'litecoin-mainnet' : 'bitcoin-mainnet'];
                case '/blocks/tip/hash': return tip;
                case '/block/' + tip: return { id: tip, height: head, timestamp: Math.floor(Date.now() / 1000) };
                case '/block-height/100': return block;
                case '/block/' + block + '/header': return header.toString('hex');
                case '/tx/' + txid + '/merkle-proof': return { merkle: [sibling.toString('hex')], pos: 1, block_height: 100 };
                case '/tx/' + txid + '/hex': return funding.hex;
                case '/tx/' + txid + '/outspend/0': return { spent };
                case '/address/' + address + '/utxo': return [{ txid, vout: 0, value: units,
                    status: { confirmed: true, block_height: 100, block_hash: block } }];
            }
            const owner = path.split('/')[2];
            assert.ok(path === '/address/' + owner);
            return { address: owner, mempool_stats: { tx_count: Number(pending) }, chain_stats: {
                funded_txo_count: Number(owner === address), funded_txo_sum: owner === address ? units : 0,
                spent_txo_count: 0, spent_txo_sum: 0,
            } };
        }, endpoint);
        const range = await scanLocal(wallet, scope, endpoint, 2, 6, signal);
        assert.deepEqual(range.map(value => value.item.status), ['empty', 'empty', 'empty', 'empty', 'confirmed']);
        const { item, proofs } = range[4]!;
        assert.equal(range[4]!.minimum, minimum);
        assert.equal(verifyItem(wallet, scope.binding, item).credited, false);
        assert.equal(sweepEligible(item), true);
        assert.deepEqual(item.evidence, [{ tx_hash: txid, position: 'vout:0', units: '1234567' }]);
        assert.deepEqual(proofs, [{ tx_hash: txid, position: 'vout:0', height: 100, block_hash: block }]);
        const preview = await new EsploraNode(endpoint, branch.network, signal).inspect([item]);
        assert.equal(preview.rate, branchIndex ? 2 : 5);
        const one = () => scanLocal(wallet, scope, endpoint, 6, 6, signal);
        head--;
        const immature = (await one())[0]!;
        assert.equal(immature.item.ref, item.ref);
        assert.equal(immature.item.status, 'pending');
        assert.equal(sweepEligible(immature.item), false);
        assert.deepEqual(immature.proofs, []);
        head++;
        pending = true;
        assert.equal((await one())[0]!.item.status, 'pending');
        pending = false;
        spent = true;
        await assert.rejects(one(), /占用或花费/);
        spent = false;
        units++;
        await assert.rejects(one(), /不一致/);
    });
}

for (const branchIndex of [2, 3]) {
    const branch = wallet.branches[branchIndex]!;
    const token = branch.asset === 'USDT';
    test(branch.asset + ' discovers two historical Ethereum transfers and reproduces finalized block proofs', async t => {
        const scope = scopeFor(branchIndex);
        const address = derivePublicAddress(branch, 7);
        const latest = 440;
        const first = 84;
        const second = 410;
        const amount = 9007199254740993n;
        const payer = '0x' + '7'.repeat(40);
        const txid = (height: number) => id('tx-' + height);
        const block = (height: number) => id('block-' + height);
        const location = (height: number) => ({
            blockNumber: toQuantity(height), blockHash: block(height), transactionIndex: '0x0',
        });
        const transaction = (height: number) => ({
            ...location(height), hash: txid(height), from: payer, to: token ? tokens.ethereum : address,
            value: toQuantity(token ? 0n : amount), chainId: '0x1',
        });
        const transfer = (height: number) => ({
            ...location(height), transactionHash: txid(height), address: tokens.ethereum, removed: false, logIndex: '0x6',
            topics: [topic, zeroPadValue(payer, 32), zeroPadValue(address, 32)], data: toBeHex(amount, 32),
        });
        let wrong = false;
        let unconfirmed = false;
        let unavailable = false;
        let wrongContract = false;
        let internal = false;
        let priorHeight: number | undefined;
        let replenish = true;
        const priorID = id('previous sweep');
        const residual = token ? 0n : 999n;
        const at = (tag: unknown) => {
            if (typeof tag === 'string') {
                const height = Number(tag);
                if (unavailable) throw new Error('archive unavailable');
                const firstBalance = height < first ? 0n : priorHeight && height >= priorHeight ? residual : amount;
                return firstBalance + (height >= second && replenish ? amount : 0n);
            }
            const pointer = tag as { blockHash: string; requireCanonical: boolean };
            assert.ok(pointer.requireCanonical);
            return (priorHeight ? residual : amount) + (replenish ? amount : 0n) +
                BigInt(unconfirmed && pointer.blockHash === block(latest));
        };
        mockNode(t, (path, request) => {
            assert.equal(path, '');
            const [param, tag] = request.params as unknown[];
            const height = param === txid(first) ? first : second;
            const answer = () => {
                if (priorHeight && param === priorID) {
                    const tx = { ...location(priorHeight), transactionIndex: '0x1', hash: priorID, from: address,
                        to: token ? tokens.ethereum : payer, input: '0x', nonce: '0x2',
                        value: toQuantity(token ? 0n : amount - 21_000n - residual), chainId: '0x1' };
                    if (request.method === 'eth_getTransactionByHash') return tx;
                    assert.equal(request.method, 'eth_getTransactionReceipt');
                    return { ...tx, transactionHash: priorID, status: '0x1', gasUsed: toQuantity(21000n),
                        effectiveGasPrice: '0x1', logs: token ? [{ ...transfer(priorHeight), transactionHash: priorID,
                            transactionIndex: '0x1', topics: [topic, zeroPadValue(address, 32), zeroPadValue(payer, 32)] }] : [] };
                }
                switch (request.method) {
                    case 'eth_chainId': return '0x1';
                    case 'eth_getTransactionCount': return '0x3';
                    case 'eth_getBlockByNumber': {
                        const n = param === 'latest' ? latest : param === 'finalized' ? latest - 10 : Number(param);
                        return { hash: block(n), number: toQuantity(n), baseFeePerGas: '0x64',
                            timestamp: toQuantity(Math.floor(Date.now() / 1000) - 12 * (latest - n)),
                            transactions: internal && tag === true ? [] : [tag === true ? transaction(n) : txid(n),
                                ...(n === priorHeight ? [tag === true ? { from: address, to: payer } : priorID] : [])] };
                    }
                    case 'eth_getCode': return param === tokens.ethereum ? '0x6001' : '0x';
                    case 'eth_getBalance': return toQuantity(at(tag));
                    case 'eth_call': {
                        const { data, to } = param as { data: string; to: string };
                        assert.equal(to, tokens.ethereum);
                        if (data === '0x313ce567') return toBeHex(wrongContract ? 8 : 6, 32);
                        assert.equal(data, '0x70a08231' + address.slice(2).toLowerCase().padStart(64, '0'));
                        return toBeHex(at(tag), 32);
                    }
                    case 'eth_getLogs': {
                        const query = param as { address: string; fromBlock: string; toBlock: string; topics: unknown[] };
                        assert.equal(query.address, tokens.ethereum);
                        assert.equal(query.fromBlock, query.toBlock);
                        assert.deepEqual(query.topics, [topic, null, zeroPadValue(address, 32)]);
                        return [transfer(Number(query.fromBlock))];
                    }
                    case 'eth_getTransactionByHash': return transaction(height);
                    case 'eth_getTransactionReceipt': return {
                        ...transaction(height), transactionHash: param, status: '0x1',
                        blockHash: wrong ? id('wrong') : block(height), logs: token ? [transfer(height)] : [],
                    };
                    default: assert.fail('Unexpected RPC method');
                }
            };
            return { id: request.id, jsonrpc: '2.0', result: answer() };
        });
        const scan = () => scanLocal(wallet, scope, url, 7, 7, signal);
        const result = (await scan())[0]!;
        assert.equal(result.minimum, 12);
        assert.equal(sweepEligible(verifyItem(wallet, scope.binding, result.item)), true);
        const position = token ? 'log:6' : 'native:0';
        assert.deepEqual(result.proofs, [first, second].map(height => ({
            tx_hash: txid(height).slice(2), position, height, block_hash: block(height),
        })));
        assert.deepEqual(result.item.evidence, [first, second].map(height => ({
            tx_hash: txid(height).slice(2), position, units: String(amount),
        })));
        unconfirmed = true;
        assert.equal((await scan())[0]!.item.status, 'pending');
        unconfirmed = false;
        if (!token) {
            internal = true;
            const unverified = (await scan())[0]!;
            assert.equal(unverified.item.status, 'unsupported');
            assert.equal(sweepEligible(unverified.item), false);
            internal = false;
        }
        wrong = true;
        await assert.rejects(scan(), /规范区块/);
        wrong = false;
        unavailable = true;
        await assert.rejects(scan(), /归档节点/);
        unavailable = false;
        for (priorHeight of [second - 5, second, second + 5]) {
            const boundary = { txid: priorID, height: priorHeight, blockHash: block(priorHeight), startHeight: first,
                consumed: [txid(first).slice(2) + ':' + position], ...(token ? {} : { nonce: 3, remainingWei: String(residual) }) };
            const rescan = () => scanLocal(wallet, scope, url, 7, 7, signal, new Map([[7, boundary]]));
            const repeated = (await rescan())[0]!;
            assert.deepEqual(repeated.item.evidence, [result.item.evidence[1]]);
            assert.deepEqual(repeated.proofs, [result.proofs[1]]);
            replenish = false;
            assert.equal((await rescan())[0]!.item.status, 'empty');
            replenish = true;
            boundary.blockHash = id('orphaned');
            await assert.rejects(rescan(), /规范区块/);
        }
        if (token) {
            wrongContract = true;
            await assert.rejects(scan(), /合约精度/);
        }
    });
}

for (const provider of ['TronGrid', 'Tatum']) test(provider + ' TRC20 uses only indexed transaction IDs and rechecks the receipt against a solidified canonical block', async t => {
    const scope = scopeFor(4);
    const source = derivePublicAddress(wallet.branches[4]!, 4);
    const amount = 9007199254740993n;
    const height = 180;
    const now = Date.now();
    const hex = (value: string) => Buffer.from(tronAddressBytes(value)).toString('hex');
    const receiver = hex(source).slice(2).padStart(64, '0');
    const contract = hex(tokens.tron);
    const block = (n: number) => n === 0 ? tronMainnetGenesis : n.toString(16).padStart(16, '0') + 'c'.repeat(48);
    const timestamp = (n: number) => now - 3000 * (220 - n);
    const transfer = (key: string) => ({ txID: hash(key), raw_data_hex: Buffer.from(key).toString('hex'), ret: [{ contractRet: 'SUCCESS' }] });
    const tx = transfer('income');
    const old = transfer('first income');
    const swept = transfer('first sweep');
    const transactions = new Map([[170, old], [height, tx], [181, swept]]);
    let repeated = false;
    let solidHeight = 200;
    let indexUnavailable = false;
    let wrong = false;
    const endpoint = provider === 'Tatum' ? networkPreset('tron-mainnet')!.tatumUrl! : url;
    const key = 'fixture-tron-test';
    const historyUrl = 'https://api.tatum.io/v3/tron/transaction/account/' + source + '/trc20?onlyTo=true&contractAddress=' + tokens.tron;
    const mock = t.mock.method(globalThis, 'fetch', async (address: string, options: RequestInit) => {
        assert.equal(new Headers(options.headers).get('x-api-key'), provider === 'Tatum' ? key : null);
        assert.equal(options.redirect, 'error');
        if (provider === 'Tatum' && address === historyUrl) {
            assert.equal(options.body, undefined);
            return Response.json({ transactions: indexUnavailable ? [] : (repeated ? [old.txID, tx.txID] : [tx.txID]).map(txID => ({
                type: 'Transfer', to: source, tokenInfo: { address: tokens.tron }, txID, value: '1',
            })) });
        }
        assert.ok(address.startsWith(endpoint + '/'));
        const body = options.body ? JSON.parse(String(options.body)) : {};
        return Response.json(lookup(address.slice(endpoint.length), body));
    });
    function lookup(path: string, body: Record<string, unknown>) {
        const solid = path.startsWith('/walletsolidity/');
        if (path.endsWith('/getblock')) {
            const n = Number(body.id_or_num ?? (solid ? solidHeight : 220));
            return { blockID: block(n), block_header: { raw_data: { number: n, timestamp: timestamp(n) } },
                transactions: transactions.has(n) && body.detail ? [transactions.get(n)] : [] };
        }
        if (path.endsWith('/triggerconstantcontract')) {
            assert.equal(body.contract_address, contract);
            const decimals = body.function_selector === 'decimals()';
            if (!decimals) assert.equal(body.parameter, receiver);
            return { result: { result: true }, transaction: {}, constant_result: [(decimals ? 6n : amount).toString(16).padStart(64, '0')] };
        }
        if (path.startsWith('/v1/accounts/')) {
            assert.equal(path, '/v1/accounts/' + source + '/transactions/trc20?only_confirmed=true&only_to=true&limit=100&contract_address=' + tokens.tron);
            const history = repeated ? [old.txID, tx.txID, ...Array.from({ length: 20 }, (_, i) => hash(String(i)))] : [tx.txID];
            return { success: true, data: indexUnavailable ? [] : history.map(transaction_id => ({
                type: 'Transfer', to: source, token_info: { address: tokens.tron }, transaction_id, value: '1',
            })) };
        }
        assert.equal(path, '/walletsolidity/gettransactioninfobyid');
        const outgoing = body.value === swept.txID;
        const at = outgoing ? 181 : body.value === old.txID ? 170 : height;
        assert.equal(body.value, transactions.get(at)!.txID);
        const counterparty = '1'.repeat(40).padStart(64, '0');
        return { id: body.value, blockNumber: at, blockTimeStamp: timestamp(at), receipt: { result: 'SUCCESS' },
            log: [{}, { address: contract.slice(2), data: amount.toString(16).padStart(64, '0'),
                topics: [topic.slice(2), outgoing ? receiver : counterparty, outgoing ? counterparty : wrong ? 'a'.repeat(64) : receiver] }] };
    }
    const credentials = async (network: string) => {
        assert.equal(network, 'tron-mainnet');
        return key;
    };
    const scan = () => scanLocal(wallet, scope, endpoint, 4, 4, signal, undefined, credentials);
    const result = (await scan())[0]!;
    assert.equal(mock.mock.calls.some(call => String(call.arguments[0]) === historyUrl), provider === 'Tatum');
    assert.equal(result.minimum, 20);
    assert.equal(sweepEligible(verifyItem(wallet, scope.binding, result.item)), true);
    assert.deepEqual(result.item.evidence, [{ tx_hash: tx.txID, position: 'log:1', units: String(amount) }]);
    assert.deepEqual(result.proofs, [{ tx_hash: tx.txID, position: 'log:1', height, block_hash: block(height) }]);
    solidHeight = 198;
    assert.equal((await scan())[0]!.item.status, 'pending');
    solidHeight = 200;
    wrong = true;
    await assert.rejects(scan(), /余额与已核验来款不一致/);
    wrong = false;
    indexUnavailable = true;
    await assert.rejects(scan(), /余额与已核验来款不一致/);
    indexUnavailable = false;
    repeated = true;
    const previous = { height: 181, txid: swept.txID, blockHash: block(181), startHeight: 170, consumed: [old.txID + ':log:1'] };
    const rescan = () => scanLocal(wallet, scope, endpoint, 4, 4, signal, new Map([[4, previous]]), credentials);
    assert.deepEqual((await rescan())[0]!.item.evidence, result.item.evidence);
    previous.blockHash = block(181).slice(0, 16) + 'd'.repeat(48);
    await assert.rejects(rescan(), /回执与原记录不一致/);
});
