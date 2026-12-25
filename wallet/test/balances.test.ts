import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test, type TestContext } from 'node:test';
import { createBase58check } from '@scure/base';
import { sha256 } from '@noble/hashes/sha2.js';
import { networkReader, observeBalances, type BalanceConfig } from '../src/core/balances.js';
import { mainnetGenesis, networkGenesis, tronMainnetGenesis } from '../src/core/mainnet.js';
import { networkPreset } from '../src/core/network-presets.js';

type Call = { path: string; body: Record<string, unknown> };
const now = Math.floor(Date.now() / 1000);
const genesis = '0'.repeat(16) + 'a'.repeat(48);
const hash = '000000000000002a' + 'b'.repeat(48);
const evmBlock = { number: '0x2a', hash: '0x' + hash, timestamp: '0x' + now.toString(16) };
const large = (1n << 200n) + 7n;
const txid = 'e'.repeat(64);
const transfer = 'ddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef';
const word = (value: bigint) => value.toString(16).padStart(64, '0');

function fixture(tag: string, environment = 'mainnet') {
    const path = new URL('../../test/fixtures/' + environment + '.json', import.meta.url);
    const entry = JSON.parse(readFileSync(path, 'utf8')).entries.find((e: { template_tag: string }) => e.template_tag === tag);
    const config: BalanceConfig = {
        network: entry.config.network, asset: entry.config.asset,
        genesisHash: entry.config.network.startsWith('ethereum-') ? '' :
            networkGenesis[entry.config.network as keyof typeof networkGenesis]!,
        contractAddress: entry.config.contract_address ?? '', nodeUrl: 'https://fixture.invalid/api/',
    };
    return { config, address: entry.config.recovery_address_0 as string, other: entry.config.recovery_address_1 as string };
}

function node(t: TestContext, respond: (call: Call) => unknown) {
    const calls: Call[] = [];
    t.mock.method(globalThis, 'fetch', async (url: string, options: RequestInit) => {
        assert.equal(options.redirect, 'error');
        assert.equal(options.credentials, 'omit');
        assert.ok(options.signal);
        const call = {
            path: new URL(url).pathname.replace(/^\/api/, ''),
            body: options.body ? JSON.parse(String(options.body)) : {},
        };
        calls.push(call);
        const data = respond(call);
        if (data instanceof Response) return data;
        return typeof data === 'string' ? new Response(data) : Response.json(data);
    });
    return calls;
}

function rpc(body: Call['body'], result: unknown) {
    return { id: body.id, jsonrpc: '2.0', result };
}

test('public TronGrid only retries a throttled read once, releasing the response and respecting Retry-After', async t => {
    t.mock.timers.enable({ apis: ['setTimeout'] });
    const requests: { url: string; body: unknown }[] = [];
    let released = 0;
    let retryAfter = '';
    const transport = t.mock.method(globalThis, 'fetch', async (url: string, options: RequestInit) => {
        requests.push({ url, body: options.body });
        if (requests.length % 2 === 0) return new Response('ok');
        return new Response(new ReadableStream({ cancel() { released++; } }),
            { status: 429, headers: retryAfter ? { 'Retry-After': retryAfter } : {} });
    });
    for (const [network, path, body, header, wait] of [
        ['tron-mainnet', '/wallet/getaccount', { visible: true }, '', 1700],
        ['tron-shasta', '/walletsolidity/triggerconstantcontract', { visible: false }, '2', 2000],
        ['tron-mainnet', '/v1/accounts/TExample/transactions/trc20?only_confirmed=true', undefined, '1', 1000],
    ] as const) {
        const endpoint = networkPreset(network)!.url;
        const read = await networkReader(network, endpoint, new AbortController().signal);
        retryAfter = header;
        const before = requests.length;
        const pending = read(path, body);
        await new Promise(resolve => setImmediate(resolve));
        assert.equal(released, before / 2 + 1);
        t.mock.timers.tick(wait - 1);
        await new Promise(resolve => setImmediate(resolve));
        assert.equal(transport.mock.callCount(), before + 1);
        t.mock.timers.tick(1);
        await new Promise(resolve => setImmediate(resolve));
        assert.equal(transport.mock.callCount(), before + 2);
        assert.equal(await pending, 'ok');
        assert.equal(requests[before]?.url, endpoint + path);
        assert.deepEqual(requests[before + 1], requests[before]);
    }
});

test('TronGrid never delays or repeats writes, custom nodes, other failures or long rate limits', async t => {
    const endpoint = networkPreset('tron-shasta')!.url;
    let status = 429;
    let retry = '0';
    const calls = node(t, () => new Response('', { status, headers: { 'Retry-After': retry } }));
    const signal = new AbortController().signal;
    const read = await networkReader('tron-shasta', endpoint, signal);
    for (const path of ['/wallet/broadcasthex', '/wallet/broadcasttransaction', '/wallet/triggersmartcontract',
        '/wallet/freezebalancev2', '/v1/accounts/TExample/transactions/trc20']) {
        const before = calls.length;
        await assert.rejects(read(path, {}));
        assert.equal(calls.length, before + 1);
    }
    const custom = await networkReader('tron-shasta', endpoint + '/custom', signal);
    const before = calls.length;
    await assert.rejects(custom('/wallet/getblock', {}));
    status = 503;
    await assert.rejects(read('/wallet/getblock', {}));
    status = 429;
    retry = '120';
    await assert.rejects(read('/wallet/getblock', {}));
    assert.equal(calls.length, before + 3);
    retry = '0';
    await assert.rejects(read('/wallet/getblock', {}));
    assert.equal(calls.length, before + 5);
});

test('locking during a TronGrid rate limit cancels the delayed read', async t => {
    const controller = new AbortController();
    const calls = node(t, () => new Response('', { status: 429 }));
    const read = await networkReader('tron-mainnet', networkPreset('tron-mainnet')!.url, controller.signal);
    const pending = read('/walletsolidity/getblock', {});
    await new Promise(resolve => setImmediate(resolve));
    controller.abort();
    await assert.rejects(pending, { name: 'AbortError' });
    assert.equal(calls.length, 1);
});

test('ETH uses a canonical finalized block pin and preserves every wei', async t => {
    const { config, address } = fixture('crypto_ethereum_eth');
    const calls = node(t, ({ body }) => {
        if (body.method === 'eth_chainId') return rpc(body, '0x1');
        if (body.method === 'eth_getBlockByNumber') return rpc(body, evmBlock);
        return rpc(body, '0x' + large.toString(16));
    });
    const [balance] = await observeBalances(config, [address]);
    assert.deepEqual(calls.map(c => c.body.method), ['eth_chainId', 'eth_getBlockByNumber', 'eth_getBalance', 'eth_getBlockByNumber']);
    assert.deepEqual(calls[1]?.body.params, ['finalized', false]);
    assert.deepEqual(calls[2]?.body.params, [address, { blockHash: evmBlock.hash, requireCanonical: true }]);
    assert.deepEqual(calls[3]?.body.params, ['0x2a', false]);
    assert.equal(balance?.address, address);
    assert.equal(balance?.units, large.toString());
    assert.equal(balance?.height, 42);
    assert.equal(balance?.blockHash, hash);
    assert.ok(balance && Number.isFinite(Date.parse(balance.observedAt)));
});

for (const env of ['mainnet', 'testnet']) {
    test('ERC20 reads decimals and balanceOf at the pinned contract on ' + env, async t => {
        const { config, address } = fixture('crypto_ethereum_usdt', env);
        const calls = node(t, ({ body }) => {
            if (body.method === 'eth_chainId') return rpc(body, env === 'mainnet' ? '0x1' : '0xaa36a7');
            if (body.method === 'eth_getBlockByNumber') return rpc(body, evmBlock);
            return rpc(body, '0x' + word(calls.length === 3 ? 6n : large));
        });
        const [balance] = await observeBalances(config, [address]);
        assert.equal(balance?.units, large.toString());
        const pin = { blockHash: evmBlock.hash, requireCanonical: true };
        assert.deepEqual(calls.filter(c => c.body.method === 'eth_call').map(c => c.body.params), [
            [{ to: config.contractAddress, data: '0x313ce567' }, pin],
            [{ to: config.contractAddress, data: '0x70a08231' + '0'.repeat(24) + address.slice(2).toLowerCase() }, pin],
        ]);
    });
}

for (const failure of ['identity', 'rpc id', 'rpc error', 'stale', 'precision', 'partial', 'reorg']) {
    test('rejects the entire EVM batch on ' + failure, async t => {
        const { config, address, other } = fixture('crypto_ethereum_usdt');
        const calls = node(t, ({ body }) => {
            if (failure === 'rpc id') return { ...rpc(body, '0x1'), id: 99 };
            if (failure === 'rpc error') return { ...rpc(body, '0x1'), error: { code: -1 } };
            if (body.method === 'eth_chainId') return rpc(body, failure === 'identity' ? '0xaa36a7' : '0x1');
            if (body.method === 'eth_getBlockByNumber') {
                if (failure === 'stale') return rpc(body, { ...evmBlock, timestamp: '0x1' });
                if (failure === 'reorg' && calls.length > 2) return rpc(body, { ...evmBlock, hash: '0x' + 'd'.repeat(64) });
                return rpc(body, evmBlock);
            }
            if (failure === 'partial' && calls.length === 5) return rpc(body, '0x');
            return rpc(body, '0x' + word(failure === 'precision' ? 18n : 6n));
        });
        await assert.rejects(observeBalances(config, [address, other]));
        if (failure === 'identity') assert.equal(calls.length, 1);
    });
}

function tronNode(t: TestContext, failure = '', receipt?: object) {
    let heads = 0;
    return node(t, ({ path, body }) => {
        if (path === '/walletsolidity/gettransactioninfobyid' && body.value === txid) return receipt;
        if (path === '/walletsolidity/getblock') {
            if (body.id_or_num === '0') return { blockID: failure === 'genesis' ? tronMainnetGenesis : failure ? networkGenesis['tron-shasta'] : tronMainnetGenesis, block_header: { raw_data: {} } };
            const number = failure === 'tip' && heads++ ? 43 : 42;
            return {
                blockID: number.toString(16).padStart(16, '0') + 'b'.repeat(48),
                block_header: { raw_data: { number, timestamp: now * 1000 } },
            };
        }
        return {
            result: { result: true },
            transaction: { ret: failure === 'reverted' ? [{ ret: 'FAILED' }] : [{}] },
            constant_result: [word(body.function_selector === 'decimals()' ? 6n : large)],
        };
    });
}

test('TRC20 reads solidified state and encodes a 20-byte account in the ABI word', async t => {
    const { config, address } = fixture('crypto_tron_usdt');
    const calls = tronNode(t);
    const [balance] = await observeBalances(config, [address]);
    assert.equal(balance?.units, large.toString());
    assert.equal(balance?.blockHash, hash);
    assert.deepEqual(calls.map(c => c.path), [
        '/walletsolidity/getblock', '/walletsolidity/getblock', '/walletsolidity/triggerconstantcontract',
        '/walletsolidity/triggerconstantcontract', '/walletsolidity/getblock',
    ]);
    const transfer = calls[3]?.body;
    assert.equal(transfer?.function_selector, 'balanceOf(address)');
    assert.equal(transfer?.contract_address, config.contractAddress);
    assert.equal(transfer?.owner_address, address);
    assert.match(String(transfer?.parameter), /^0{24}[a-f0-9]{40}$/);
});

for (const failure of ['genesis', 'tip', 'reverted']) {
    test('rejects an unverified TRON observation on ' + failure, async t => {
        const { config, address } = fixture('crypto_tron_usdt', 'testnet');
        const calls = tronNode(t, failure);
        await assert.rejects(observeBalances(config, [address]));
        assert.equal(calls.length, failure === 'genesis' ? 1 : failure === 'tip' ? 5 : 3);
    });
}

function esplora(t: TestContext, address: string, failure = '') {
    let tips = 0;
    return node(t, ({ path }) => {
        if (path === '/block-height/0') return address.startsWith('bc1') ? mainnetGenesis['bitcoin-mainnet']
            : address.startsWith('L') ? mainnetGenesis['litecoin-mainnet']
                : failure === 'genesis' ? mainnetGenesis['bitcoin-mainnet'] : networkGenesis['bitcoin-testnet'];
        if (path === '/blocks/tip/hash') return failure === 'tip' && tips++ ? 'c'.repeat(64) : hash;
        if (path === '/block/' + hash) return { id: hash, height: 42, timestamp: now };
        if (path === '/tx/' + txid) return { txid, status: { block_height: 41, block_hash: 'd'.repeat(64), confirmed: true },
            vout: [{ scriptpubkey_address: address, value: 17 }] };
        if (path === '/block-height/41') return failure === 'reorg' ? hash : 'd'.repeat(64);
        if (path === '/address/' + address) {
            const count = failure === 'duplicate' ? 2 : 1;
            const pending = failure === 'pending' ? 1 : 0;
            return `{"address":"${address}","chain_stats":{"funded_txo_count":${count + 1},"spent_txo_count":1,
                "funded_txo_sum":9007199254740993,"spent_txo_sum":9007199254740992},"mempool_stats":{"tx_count":${pending}}}`;
        }
        const output = {
            txid: 'e'.repeat(64), vout: 0, value: failure === 'difference' ? 2 : 1,
            status: { confirmed: failure !== 'unconfirmed', block_height: 42, block_hash: hash },
        };
        return failure === 'duplicate' ? [output, { ...output, value: 0 }] : [output];
    });
}

for (const tag of ['crypto_bitcoin_btc', 'crypto_litecoin_ltc']) {
    test(tag + ' uses a bounded Esplora index and checks outputs against exact cumulative flows above 2^53', async t => {
        const { config, address } = fixture(tag);
        const calls = esplora(t, address);
        const [balance] = await observeBalances(config, [address]);
        assert.equal(balance?.units, '1');
        assert.deepEqual(calls.map(c => c.path), [
            '/block-height/0', '/blocks/tip/hash', '/block/' + hash, '/address/' + address, '/address/' + address + '/utxo', '/blocks/tip/hash',
        ]);
    });
}

for (const failure of ['genesis', 'tip', 'pending', 'unconfirmed', 'difference', 'duplicate']) {
    test('rejects ambiguous UTXO observations on ' + failure, async t => {
        const { config, address } = fixture('crypto_bitcoin_btc', 'testnet');
        const calls = esplora(t, address, failure);
        await assert.rejects(observeBalances(config, [address]));
        if (failure === 'genesis') assert.equal(calls.length, 1);
    });
}

test('invalid identity, credential URLs, cancellation and out-of-budget batches make no node requests', async t => {
    const calls = node(t, () => null);
    const { config, address } = fixture('crypto_ethereum_eth');
    for (const nodeUrl of ['http://example.com', 'https://a:b@example.com', 'https://example.com/?secret=1', 'file:///tmp/data',
        networkPreset('ethereum-sepolia')!.url]) {
        await assert.rejects(observeBalances({ ...config, nodeUrl }, [address]));
    }
    for (const batch of [[], [address, address], ['invalid'], Array.from({ length: 6 }, (_, i) => '0x' + String(i + 1).repeat(40))]) {
        await assert.rejects(observeBalances(config, batch));
    }
    for (const tag of ['crypto_ethereum_usdt', 'crypto_tron_usdt']) {
        const token = fixture(tag);
        token.config.contractAddress = fixture(tag, 'testnet').config.contractAddress;
        await assert.rejects(observeBalances(token.config, [token.address]));
    }
    for (const tag of ['crypto_bitcoin_btc', 'crypto_litecoin_ltc', 'crypto_tron_usdt']) {
        const entry = fixture(tag);
        await assert.rejects(observeBalances({ ...entry.config, genesisHash: genesis }, [entry.address]));
        const testEntry = fixture(tag, 'testnet');
        await assert.rejects(observeBalances({ ...testEntry.config, genesisHash: entry.config.genesisHash }, [testEntry.address]));
    }
    await assert.rejects(observeBalances(config, [address], AbortSignal.abort()));
    assert.equal(calls.length, 0);
});

test('oversized bodies, redirects and transport errors do not expose node details', async t => {
    const { config, address } = fixture('crypto_ethereum_eth');
    let count = 0;
    node(t, () => {
        if (++count === 1) return new Response('x'.repeat(512 * 1024 + 1));
        if (count === 2) return Response.redirect('https://fixture.invalid/secret');
        throw new Error('sensitive-marker');
    });
    for (let i = 0; i < 3; i++) {
        await assert.rejects(observeBalances(config, [address]), error =>
            error instanceof Error && !/sensitive-marker|fixture.invalid/.test(error.message));
    }
    assert.equal(count, 3);
});

for (const tag of ['crypto_bitcoin_btc', 'crypto_litecoin_ltc']) {
    test(tag + ' checks historical outputs even if already spent', async t => {
        const { config, address } = fixture(tag);
        esplora(t, address);
        const event = { tx_hash: txid, position: 'vout:0', units: '17' };
        config.evidence = { [address]: [event] };
        assert.equal((await observeBalances(config, [address]))[0]?.units, '1');
        event.position = 'vout:1';
        await assert.rejects(observeBalances(config, [address]));
        event.position = 'vout:0';
        event.units = '1';
        await assert.rejects(observeBalances(config, [address]));
        event.units = '17';
        t.mock.restoreAll();
        esplora(t, address, 'reorg');
        await assert.rejects(observeBalances(config, [address]));
    });
}

test('TRC20 checks the exact solidified Transfer log, contract, amount and recipient', async t => {
    const { config, address, other } = fixture('crypto_tron_usdt');
    const hex = (value: string) => Buffer.from(createBase58check(sha256).decode(value).slice(1)).toString('hex');
    const log = { address: hex(config.contractAddress), topics: [transfer, word(1n), hex(address).padStart(64, '0')], data: word(17n) };
    const receipt = { id: txid, blockNumber: 41, receipt: { result: 'SUCCESS' }, log: [{}, log] };
    tronNode(t, '', receipt);
    config.evidence = { [address]: [{ tx_hash: txid, position: 'log:1', units: '17' }] };
    assert.equal((await observeBalances(config, [address]))[0]?.units, large.toString());
    for (const change of [{ address: hex(other) }, { topics: [transfer, word(1n), hex(other).padStart(64, '0')] }, { data: word(16n) }]) {
        receipt.log[1] = { ...log, ...change };
        await assert.rejects(observeBalances(config, [address]));
    }
    receipt.log[1] = log;
    receipt.blockNumber = 43;
    await assert.rejects(observeBalances(config, [address]));
});

for (const native of [true, false]) {
    test((native ? 'ETH' : 'ERC20') + ' checks the canonical receipt and position independently of the current balance', async t => {
        const { config, address, other } = fixture(native ? 'crypto_ethereum_eth' : 'crypto_ethereum_usdt');
        const transactionHash = '0x' + txid;
        const location = { transactionHash, blockHash: evmBlock.hash, blockNumber: evmBlock.number, transactionIndex: '0x0' };
        const log = { ...location, logIndex: '0x9', removed: false, address: config.contractAddress,
            topics: ['0x' + transfer, '0x' + word(1n), '0x' + address.slice(2).padStart(64, '0')], data: '0x' + word(17n) };
        const receipt = { ...location, logs: [log], status: '0x1' };
        const tx = { ...location, hash: transactionHash, from: other, to: address, value: '0x11' };
        node(t, ({ body }) => {
            if (body.method === 'eth_chainId') return rpc(body, '0x1');
            if (body.method === 'eth_getBlockByNumber') return rpc(body, { ...evmBlock, transactions: [transactionHash] });
            if (body.method === 'eth_getTransactionReceipt') return rpc(body, receipt);
            if (body.method === 'eth_getTransactionByHash') return rpc(body, tx);
            return rpc(body, native ? '0x6' : '0x' + word(6n));
        });
        const event = { tx_hash: txid, position: native ? 'native:0' : 'log:9', units: '17' };
        config.evidence = { [address]: [event] };
        assert.equal((await observeBalances(config, [address]))[0]?.units, '6');
        event.units = '6';
        await assert.rejects(observeBalances(config, [address]));
        event.units = '17';
        receipt.status = '0x0';
        await assert.rejects(observeBalances(config, [address]));
        receipt.status = '0x1';
        tx.to = other;
        log.removed = true;
        await assert.rejects(observeBalances(config, [address]));
    });
}
