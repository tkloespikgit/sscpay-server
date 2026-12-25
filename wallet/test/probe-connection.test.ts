import assert from 'node:assert/strict';
import { test } from 'node:test';
import { networkReader } from '../src/core/balances.js';
import { networkGenesis } from '../src/core/mainnet.js';
import { networkPreset } from '../src/core/network-presets.js';
import { checkConnection } from '../src/core/probe-connection.js';

const utxoPairs = [
    ['bitcoin-mainnet', 'bitcoin-testnet'], ['litecoin-mainnet', 'litecoin-testnet'],
] as const;
const pairs = [
    ...utxoPairs,
    ['ethereum-mainnet', 'ethereum-sepolia'], ['tron-mainnet', 'tron-shasta'],
] as const;

for (const pair of pairs) for (const network of pair) {
    test(network + ' probes only its network identity and rejects the opposite network', async t => {
        const url = networkPreset(network)!.url;
        const other = pair[network === pair[0] ? 1 : 0];
        const signal = new AbortController().signal;
        let reply: typeof pair[number] = network;
        const requests = t.mock.method(globalThis, 'fetch', async (path: string, options: RequestInit) => {
            assert.equal(options.redirect, 'error');
            assert.equal(options.credentials, 'omit');
            if (network.startsWith('ethereum-')) {
                assert.equal(path, url + '/');
                assert.deepEqual(JSON.parse(String(options.body)), { jsonrpc: '2.0', id: 1, method: 'eth_chainId', params: [] });
                return Response.json({ jsonrpc: '2.0', id: 1, result: reply === 'ethereum-mainnet' ? '0x1' : '0xaa36a7' });
            }
            const genesis = networkGenesis[reply as keyof typeof networkGenesis];
            if (network.startsWith('tron-')) {
                assert.equal(path, url + '/walletsolidity/getblock');
                assert.deepEqual(JSON.parse(String(options.body)), { detail: false, id_or_num: '0' });
                return Response.json({ blockID: genesis });
            }
            assert.equal(path, url + '/block-height/0');
            assert.equal(options.body, undefined);
            return new Response(genesis);
        });
        await checkConnection(network, url, signal);
        reply = other;
        await assert.rejects(checkConnection(network, url, signal), /所选网络/);
        await assert.rejects(checkConnection(network, networkPreset(other)!.url, signal));
        await assert.rejects(checkConnection(network, url, AbortSignal.abort()));
        assert.equal(requests.mock.callCount(), 2);
    });
}

for (const pair of utxoPairs) for (const network of pair) {
    test(network + ' Tatum checks Core first and authenticates the same genesis on the Data API', async t => {
        const other = pair[network === pair[0] ? 1 : 0];
        const url = networkPreset(network)!.tatumUrl!;
        const signal = new AbortController().signal;
        const credentials = t.mock.fn(async (selected: string) => {
            assert.equal(selected, network);
            return 'fixture-' + selected;
        });
        const result = networkGenesis[network];
        let reply: object = { jsonrpc: '2.0', id: 1, result };
        const dataUrl = 'https://api.tatum.io/v4/data/blockchains/block/hash?chain=' + network + '&blockNumber=0';
        let data: object = { hash: result };
        const requests = t.mock.method(globalThis, 'fetch', async (path: string, options: RequestInit) => {
            assert.equal(options.redirect, 'error');
            assert.equal(options.credentials, 'omit');
            assert.equal(options.referrerPolicy, 'no-referrer');
            assert.equal(new Headers(options.headers).get('x-api-key'), 'fixture-' + network);
            if (path === dataUrl) {
                assert.equal(options.method ?? 'GET', 'GET');
                assert.equal(options.body, undefined);
                return Response.json(data);
            }
            assert.equal(path, url + '/');
            assert.equal(options.method, 'POST');
            assert.deepEqual(JSON.parse(String(options.body)), { jsonrpc: '2.0', id: 1, method: 'getblockhash', params: [0] });
            return Response.json(reply);
        });
        await assert.rejects(checkConnection(network, url, signal), /API Key/);
        await assert.rejects(checkConnection(network, networkPreset(other)!.tatumUrl!, signal, credentials), /其他网络/);
        assert.equal(credentials.mock.callCount(), 0);
        assert.equal(requests.mock.callCount(), 0);

        await checkConnection(network, url, signal, credentials);
        reply = { id: 1, error: null, result };
        await checkConnection(network, url, signal, credentials);
        assert.deepEqual(requests.mock.calls.map(call => call.arguments[0]), [url + '/', dataUrl, url + '/', dataUrl]);
        for (const invalid of [{ hash: networkGenesis[other] }, { result }, { hash: result, error: 'denied' }]) {
            data = invalid;
            requests.mock.resetCalls();
            await assert.rejects(checkConnection(network, url, signal, credentials), /所选网络/);
            assert.deepEqual(requests.mock.calls.map(call => call.arguments[0]), [url + '/', dataUrl]);
        }

        requests.mock.resetCalls();
        reply = { jsonrpc: '2.0', id: 1, result: networkGenesis[other] };
        await assert.rejects(checkConnection(network, url, signal, credentials), /所选网络/);
        reply = { jsonrpc: '2.0', id: 2, result };
        await assert.rejects(checkConnection(network, url, signal, credentials), /节点响应/);
        assert.deepEqual(requests.mock.calls.map(call => call.arguments[0]), [url + '/', url + '/']);
    });

    test(network + ' Tatum keys stay bound to approved RPC and same-network index requests', async t => {
        const url = networkPreset(network)!.tatumUrl!;
        const key = 'fixture-' + network;
        const read = await networkReader(network, url, new AbortController().signal, async () => key);
        const balance = '/v4/data/blockchains/balance?chain=' + network + '&address=' + 'a'.repeat(34);
        const blockHash = '/v4/data/blockchains/block/hash?chain=' + network + '&blockNumber=0';
        const rpc = { jsonrpc: '2.0', id: 1, method: 'getblockhash', params: [0] };
        const requests = t.mock.method(globalThis, 'fetch', async (path: string, options: RequestInit) => {
            assert.equal(path, 'https://api.tatum.io' + balance);
            assert.equal(options.body, undefined);
            assert.equal(new Headers(options.headers).get('x-api-key'), key);
            return new Response('ok');
        });
        for (const path of ['//unknown.invalid', '/rpc', '/v4/data/other', balance + '&extra=1',
            balance.replace(network, pair[network === pair[0] ? 1 : 0]), balance.replace('balance', '../balance'),
            blockHash.replace(network, pair[network === pair[0] ? 1 : 0]), blockHash.replace('=0', '=1'), blockHash + '&extra=1']) {
            await assert.rejects(read(path));
            await assert.rejects(read(path, rpc));
        }
        await assert.rejects(read('', { ...rpc, method: 'getwalletinfo' }));
        await assert.rejects(read('', JSON.stringify(rpc)));
        assert.equal(requests.mock.callCount(), 0);
        assert.equal(await read(balance), 'ok');
        assert.equal(requests.mock.callCount(), 1);
    });
}

test('outages fail without switching to a different service or reporting a saved URL', async t => {
    const requests = t.mock.method(globalThis, 'fetch', async () => new Response('private', { status: 503 }));
    await assert.rejects(checkConnection('litecoin-testnet', 'https://example.test/private', new AbortController().signal),
        (error: Error) => error.message.includes('连接失败') && !error.message.includes('private'));
    assert.equal(requests.mock.callCount(), 1);
});
