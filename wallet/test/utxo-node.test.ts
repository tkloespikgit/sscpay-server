import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { test, type TestContext } from 'node:test';
import { entropyToMnemonic } from '@scure/bip39';
import { wordlist } from '@scure/bip39/wordlists/english.js';
import { Address, OutScript, RawTx, TEST_NETWORK, Transaction } from '@scure/btc-signer';
import { deriveBranches, derivePublicAddress } from '../src/core/hd.js';
import { networkPreset } from '../src/core/network-presets.js';
import type { Item } from '../src/core/sync-protocol.js';
import { EsploraNode } from '../src/core/utxo-node.js';
import { quoteSpend, signSpend } from '../src/core/utxo-sign.js';
import type { Spend } from '../src/core/utxo.js';

const phrase = entropyToMnemonic(new Uint8Array(32), wordlist);
const testWallet = deriveBranches(phrase, '', 'testnet');
const destinations = deriveBranches(phrase, 'another-wallet', 'testnet');
const genesis = {
    BTC: '000000000933ea01ad0ee984209779baaec3ced90fa3f408719526f8d77f4943',
    LTC: '4966625a4b2851d9fdee139e56211a0d88575f59ed816ff5e6a63deb4e3e29a0',
};
const url = 'https://node.invalid/api';
const tip = 'a'.repeat(64);
const other = '8'.repeat(64);

function doubleHash(bytes: Buffer) {
    const once = createHash('sha256').update(bytes).digest();
    return createHash('sha256').update(once).digest();
}

// Synthetic two-leaf block. Bitcoin's Merkle inclusion proof uses big-endian txid strings.
function proof(txid: string, height: number) {
    const header = Buffer.alloc(80);
    doubleHash(Buffer.concat([Buffer.from(other, 'hex').reverse(), Buffer.from(txid, 'hex').reverse()])).copy(header, 36);
    const hash = doubleHash(header).reverse().toString('hex');
    return {
        status: { confirmed: true, block_hash: hash, block_height: height },
        routes: {
            ['/block-height/' + height]: hash,
            ['/block/' + hash + '/header']: header.toString('hex'),
            ['/tx/' + txid + '/merkle-proof']: { merkle: [other], pos: 1, block_height: height },
        },
    };
}

function fixture(t: TestContext, asset: 'BTC' | 'LTC', base = url) {
    const branch = testWallet.find(b => b.asset === asset)!;
    const target = destinations.find(b => b.asset === asset)!.addresses[0]!;
    const addresses = [2, 3].map(i => derivePublicAddress(branch, i));
    const funds = RawTx.encode({
        version: 2, segwitFlag: false, witnesses: undefined, lockTime: 0,
        inputs: [{ txid: Buffer.from(other, 'hex'), index: 0, finalScriptSig: Uint8Array.of(1), sequence: 0xffffffff }],
        outputs: addresses.map((address, index) => ({
            amount: BigInt(11000 + index), script: OutScript.encode(Address(TEST_NETWORK).decode(address)),
        })),
    });
    const funding = Transaction.fromRaw(funds);
    const txid = funding.id;
    const items: Item[] = addresses.map((address, vout) => ({
        ref: String(vout + 1).repeat(64), request_ref: String(vout + 5).repeat(64), version: 1, index: 2 + vout,
        address, status: vout ? 'credited' : 'resolved', credited: true, review: false,
        evidence: [{ tx_hash: txid, position: 'vout:' + vout, units: String(11000 + vout) }],
    }));
    const inputs = items.map(({ index, address }, vout) => ({ txid, vout, units: String(11000 + vout), address, index, raw: funding.hex }));
    const spend: Spend = { branch, inputs, target, maxFee: '5000', maxRate: 9, rate: 3 };
    const signed = signSpend(spend, phrase, '');
    const source = proof(txid, 95);
    const destination = proof(signed.txid, 98);
    const epoch = Math.floor(Date.now() / 1000);
    const outputStatus = destination.status;
    const finalTx = {
        txid: signed.txid, status: outputStatus, fee: Number(signed.fee),
        vin: inputs.map(i => ({ txid, vout: i.vout, prevout: { value: Number(i.units), scriptpubkey_address: i.address } })),
        vout: [{ value: Number(signed.output), scriptpubkey_address: target }],
    };
    const outspends = inputs.map(i => '/tx/' + txid + '/outspend/' + i.vout);
    const routes: Record<string, unknown> = {
        '/block-height/0': genesis[asset],
        '/blocks/tip/hash': tip,
        ['/block/' + tip]: { id: tip, height: 100, timestamp: epoch },
        '/fee-estimates': { '6': 2.00001 },
        ['/tx/' + txid + '/hex']: funding.hex,
        ...source.routes,
        ...destination.routes,
        ['/tx/' + signed.txid + '/hex']: signed.raw,
        ['/tx/' + signed.txid]: new Response('Transaction not found', { status: 404 }),
        '/tx': signed.txid,
    };
    for (const [vin, input] of inputs.entries()) {
        const path = '/address/' + input.address;
        routes[path] = {
            address: input.address, mempool_stats: { tx_count: 0 },
            chain_stats: { funded_txo_count: 1, funded_txo_sum: Number(input.units), spent_txo_count: 0, spent_txo_sum: 0 },
        };
        routes[path + '/utxo'] = [{ txid, vout: input.vout, value: Number(input.units), status: source.status }];
        routes[outspends[vin]!] = { spent: false };
    }
    function markSpent() {
        routes['/tx/' + signed.txid] = finalTx;
        outspends.forEach((path, vin) => {
            routes[path] = { spent: true, vin, txid: signed.txid, status: outputStatus };
        });
    }
    const calls: string[] = [];
    const posts: string[] = [];
    const controller = new AbortController();
    t.mock.method(globalThis, 'fetch', async (endpoint: string, options: RequestInit) => {
        assert.equal(options.redirect, 'error');
        assert.equal(options.credentials, 'omit');
        assert.ok(options.signal);
        assert.ok(endpoint.startsWith(base + '/'));
        const path = endpoint.slice(base.length);
        calls.push(path);
        if (options.method === 'POST') {
            assert.equal(path, '/tx');
            assert.equal(new Headers(options.headers).get('Content-Type'), 'text/plain');
            posts.push(String(options.body));
        }
        const value = routes[path];
        if (value instanceof Error) throw value;
        if (value instanceof Response) return value;
        if (typeof value === 'function') return new Response(value());
        return typeof value === 'string' ? new Response(value) : Response.json(value);
    });
    const adapter = new EsploraNode(base, branch.network, controller.signal);
    return { adapter, items, inputs, spend, signed, routes, outspends, markSpent, calls, posts, controller, txid, finalTx, outputStatus };
}

test('Litecoin Space uses its local recommended fee, keeps spend limits and never falls back on errors', async t => {
    const endpoint = networkPreset('litecoin-testnet')!.url;
    const { items, routes, calls, posts, spend, controller } = fixture(t, 'LTC', endpoint);
    const node = new EsploraNode(endpoint + '/', spend.branch.network, controller.signal);
    const path = '/v1/fees/recommended';
    routes[path] = { halfHourFee: 2.00001, fastestFee: 6, hourFee: 1 };
    const { rate } = await node.inspect(items);
    assert.equal(rate, 3);
    assert.throws(() => quoteSpend({ ...spend, rate, maxRate: 2 }), /费率/);
    assert.throws(() => quoteSpend({ ...spend, rate, maxFee: '1' }), /矿工费/);
    for (const invalid of [null, { fastestFee: 2 }, { halfHourFee: 0 }, { halfHourFee: -2 }, { halfHourFee: '2' },
        { halfHourFee: 1000000 }, new Response('Service Unavailable', { status: 503 })]) {
        routes[path] = invalid;
        await assert.rejects(node.inspect(items), /Litecoin Space/);
    }
    assert.ok(!calls.includes('/fee-estimates'));
    assert.equal(posts.length, 0);
});

for (const asset of ['BTC', 'LTC'] as const) {
    test(asset + ' verifies two outputs, broadcasts the exact signed bytes once and reconciles both inputs at depth three', async t => {
        const { adapter, items, inputs, spend, signed, routes, posts, markSpent, outputStatus } = fixture(t, asset);
        assert.deepEqual(await adapter.inspect(items), { inputs, rate: 3,
            blocks: inputs.map(() => ({ height: 95, blockHash: routes['/block-height/95'], confirmations: 6 })) });
        await adapter.broadcast(signed, Date.now() + 60_000);
        assert.deepEqual(posts, [signed.raw]);
        assert.deepEqual(await adapter.status(spend, signed), { state: 'unknown' });
        markSpent();
        outputStatus.confirmed = false;
        assert.deepEqual(await adapter.status(spend, signed), { state: 'pending' });
        outputStatus.confirmed = true;
        const tipBlock = routes['/block/' + tip] as { height: number };
        tipBlock.height = 99;
        const location = { blockHash: outputStatus.block_hash, height: 98 };
        assert.deepEqual(await adapter.status(spend, signed), { state: 'pending', confirmations: 2, ...location });
        tipBlock.height = 100;
        assert.deepEqual(await adapter.status(spend, signed), { state: 'confirmed', confirmations: 3, ...location });
        assert.equal(posts.length, 1);
    });

    test(asset + ' rejects wrong networks and mismatched, missing, unconfirmed or already spent outputs', async t => {
        const { adapter, items, inputs, routes, outspends, calls, txid, posts } = fixture(t, asset);
        const item = items[0]!;
        const current = { txid, vout: 0, value: Number(inputs[0]!.units) };
        const path = '/address/' + item.address;
        const wrongChain = asset === 'BTC' ? genesis.LTC : genesis.BTC;
        routes['/block-height/0'] = wrongChain;
        await assert.rejects(adapter.inspect(items), /创世/);
        assert.deepEqual(calls, ['/block-height/0']);
        routes['/block-height/0'] = genesis[asset];
        for (const [key, change] of [
            [path + '/utxo', []],
            [path + '/utxo', [current, current]],
            [path + '/utxo', [{ ...current, txid: other }]],
            [path + '/utxo', [{ ...current, value: current.value + 1 }]],
            [path + '/utxo', [{ ...current, status: { confirmed: false } }]],
            [path + '/utxo', [{ ...current, status: { confirmed: true, block_height: 99, block_hash: other } }]],
            [path, { address: item.address, mempool_stats: { tx_count: 1 } }],
            ['/tx/' + txid + '/hex', 'deadbeef'],
            ['/tx/' + txid + '/merkle-proof', { pos: 0, merkle: [other], block_height: 95 }],
            ['/tx/' + txid + '/merkle-proof', { pos: 1, merkle: [tip], block_height: 95 }],
            ['/block-height/95', other],
            ['/block/' + tip, { id: tip, height: 100, timestamp: 4 }],
            [outspends[1]!, { spent: true, txid: other }],
            ['/fee-estimates', { '6': 0 }],
            ['/fee-estimates', { '6': '3' }],
            ['/fee-estimates', { '6': -1 }],
        ] as const) {
            const old = routes[key];
            routes[key] = change;
            await assert.rejects(adapter.inspect(items), key);
            routes[key] = old;
        }
        assert.equal(posts.length, 0);
    });

    test(asset + ' refuses an input reused across addresses or not supported by approved evidence before querying', async t => {
        const { adapter, items, calls } = fixture(t, asset);
        const [first, second] = [items[0]!, items[1]!];
        for (const change of [
            { credited: false }, { review: true }, { status: 'waiting' }, { evidence: [] },
            { address: '../token' }, { address: second.address }, { index: second.index },
            { evidence: second.evidence }, { evidence: Array(21).fill(first.evidence[0]) },
            { evidence: [{ ...first.evidence[0]!, position: 'log:0' }] },
            { evidence: [{ ...first.evidence[0]!, units: '-1' }] },
        ]) await assert.rejects(adapter.inspect([{ ...first, ...change }, second]));
        assert.deepEqual(calls, []);
    });

    test(asset + ' never posts if the plan expires while reading the tip or has an invalid deadline', async t => {
        const { adapter, signed, routes, posts, calls } = fixture(t, asset);
        let now = Date.now();
        const expires = now + 1000;
        t.mock.method(Date, 'now', () => now);
        const block = JSON.stringify(routes['/block/' + tip]);
        routes['/block/' + tip] = () => {
            now = expires;
            return block;
        };
        await assert.rejects(adapter.broadcast(signed, expires));
        assert.deepEqual(calls, ['/block-height/0', '/blocks/tip/hash', '/block/' + tip]);
        await assert.rejects(adapter.broadcast(signed, now + 1000, async () => { throw new Error('authorization revoked'); }));
        for (const invalid of [now - 1, now + 1.5, Number.NaN, Infinity, Number.MAX_SAFE_INTEGER, Number.MAX_SAFE_INTEGER + 1]) {
            await assert.rejects(adapter.broadcast(signed, invalid));
        }
        assert.deepEqual(posts, []);
    });

    test(asset + ' keeps uncertain broadcast responses from sending another transaction', async t => {
        const { adapter, signed, routes, posts } = fixture(t, asset);
        for (const response of [new Error('sensitive marker'), new Response('', { status: 503 }), other]) {
            routes['/tx'] = response;
            await assert.rejects(adapter.broadcast(signed, Date.now() + 60_000), /广播结果/);
        }
        assert.deepEqual(posts, [signed.raw, signed.raw, signed.raw]);
        routes['/block-height/0'] = other;
        await assert.rejects(adapter.broadcast(signed, Date.now() + 60_000));
        assert.equal(posts.length, 3);
    });

    test(asset + ' detects a foreign spend, wrong vin, reorg or mismatched target, fee, amount and raw bytes', async t => {
        const { adapter, signed, spend, routes, outspends, markSpent, finalTx, posts } = fixture(t, asset);
        markSpent();
        const output = finalTx.vout[0]!;
        const path = '/tx/' + signed.txid;
        for (const [key, change] of [
            [outspends[1]!, { spent: true, txid: other, vin: 1 }],
            [outspends[0]!, { spent: true, txid: signed.txid, vin: 1 }],
            ['/block-height/98', other],
            [path + '/hex', signed.raw + '00'],
            [path, { ...finalTx, fee: finalTx.fee + 1 }],
            [path, { ...finalTx, vout: [{ ...output, value: output.value + 1 }] }],
            [path, { ...finalTx, vout: [{ ...output, scriptpubkey_address: spend.inputs[0]!.address }] }],
            [path, { ...finalTx, vout: [output, output] }],
            [path, { ...finalTx, vin: [...finalTx.vin].reverse() }],
        ] as const) {
            const old = routes[key];
            routes[key] = change;
            assert.deepEqual(await adapter.status(spend, signed), { state: 'conflict' }, key);
            routes[key] = old;
        }
        assert.equal(posts.length, 0);
    });
}

test('temporary lookup failure or a changing chain tip cannot overwrite a previous confirmation', async t => {
    const { adapter, items, spend, signed, routes, markSpent, outspends } = fixture(t, 'BTC');
    let calls = 0;
    routes['/blocks/tip/hash'] = () => calls++ % 2 === 0 ? tip : other;
    await assert.rejects(adapter.inspect(items), /链头/);
    markSpent();
    await assert.rejects(adapter.status(spend, signed), /链头/);
    routes['/blocks/tip/hash'] = tip;
    routes[outspends[1]!] = new Error('sensitive marker');
    await assert.rejects(adapter.status(spend, signed), /暂时/);
    routes[outspends[1]!] = { spent: false };
    await assert.rejects(adapter.status(spend, signed));
});

test('unspent inputs alone cannot permit replay while the original transaction exists or lookup fails', async t => {
    const { adapter, spend, signed, routes, finalTx, posts } = fixture(t, 'BTC');
    routes['/tx/' + signed.txid] = finalTx;
    await assert.rejects(adapter.status(spend, signed), /已有原交易/);
    routes['/tx/' + signed.txid] = new Response('', { status: 503 });
    await assert.rejects(adapter.status(spend, signed), /暂时/);
    assert.deepEqual(posts, []);
});

test('forbids mainnet broadcast, altered transaction identity, insecure endpoints and cancelled work', async t => {
    const { adapter, items, signed, calls, controller } = fixture(t, 'BTC');
    for (const network of ['bitcoin-mainnet', 'litecoin-mainnet']) {
        await assert.rejects(new EsploraNode(url, network, controller.signal).broadcast(signed, Date.now() + 60_000), /主网/);
    }
    await assert.rejects(adapter.broadcast({ ...signed, txid: other }, Date.now() + 60_000));
    for (const endpoint of ['http://node.invalid', 'https://user@node.invalid', 'https://node.invalid/?token=x']) {
        await assert.rejects(new EsploraNode(endpoint, 'bitcoin-testnet', controller.signal).inspect(items));
    }
    controller.abort();
    await assert.rejects(adapter.inspect(items));
    assert.deepEqual(calls, []);
});

