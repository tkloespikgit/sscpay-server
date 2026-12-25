import assert from 'node:assert/strict';
import { test } from 'node:test';
import { Address, NETWORK, TEST_NETWORK } from '@scure/btc-signer';
import { tatumAddress, tatumUnits, TooManyOutputs } from '../src/core/tatum-index.js';
import { InputError } from '../src/core/wallet.js';

const txid = 'ab'.repeat(32);
const account = { balance: '3002', incoming: '93002', outgoing: '90000', incomingPending: '0', outgoingPending: '0' };

function fixture(chain = 'bitcoin-mainnet') {
    const btc = chain.startsWith('bitcoin-');
    const params = chain.endsWith('-testnet') ? TEST_NETWORK : btc ? NETWORK : { ...NETWORK, pubKeyHash: 0x30 };
    const address = Address(params).encode({ type: btc ? 'wpkh' : 'pkh', hash: new Uint8Array(20).fill(7) });
    const script = btc ? '0014' + '07'.repeat(20) : '76a914' + '07'.repeat(20) + '88ac';
    const query = '?chain=' + chain + '&address=' + address;
    const balancePath = '/v4/data/blockchains/balance' + query;
    const listPath = '/v4/data/utxos' + query + '&totalValue=0.00003002';
    const infoPath = '/v4/data/blockchains/utxo/info?chain=' + chain + '&hash=' + txid + '&index=';
    const first = { chain, address, txHash: txid, index: 0, value: 1e-8, valueAsString: '0.00000001' };
    const second = { chain, address, txHash: '0x' + txid, index: 2, value: 3.001e-5, valueAsString: '3.001e-5' };
    const info = { hash: txid, index: 2, address, script, value: 3001, height: 51 };
    const routes = new Map([
        [balancePath, JSON.stringify(account)],
        [listPath, JSON.stringify([first, second])],
        [infoPath + '0', JSON.stringify({ ...info, index: 0, value: 1 })],
        [infoPath + '2', JSON.stringify(info)],
    ]);
    const calls: string[] = [];
    async function read(path: string) {
        calls.push(path);
        const body = routes.get(path);
        assert.notEqual(body, undefined, 'unexpected path ' + path);
        return body!;
    }
    return { read, calls, address, chain, routes, first, second, info, balancePath, listPath, infoPath };
}

test('BTC and LTC V4 reads cover the confirmed balance and verify each outpoint in the requested network', async () => {
    for (const chain of ['bitcoin-mainnet', 'bitcoin-testnet', 'litecoin-mainnet', 'litecoin-testnet']) {
        const { read, address, calls, routes } = fixture(chain);
        assert.deepEqual(await tatumAddress(read, chain, address), {
            balance: 3002n, pending: false,
            outputs: [{ txid, vout: 0, value: 1n, height: 51 }, { txid, vout: 2, value: 3001n, height: 51 }],
        });
        assert.deepEqual(calls, [...routes.keys()]);
    }
});

test('decimal and scientific coin tokens are exact and sub-satoshi or negative amounts are rejected', () => {
    for (const [raw, units] of [
        ['0', 0n], ['0.000000000', 0n], ['1e-8', 1n], ['3.001e-5', 3001n], ['10E-9', 1n],
        ['0.00001000', 1000n], ['1.1000000000', 110000000n], ['1.2e+1', 1200000000n],
        ['83999999.99999999', 8399999999999999n],
    ] as const) assert.equal(tatumUnits(raw), units);
    for (const raw of ['-1', '-0', '1e-9', '0.000000001', 'NaN', 'Infinity', '01', '.5', '1.', ' 1', '+1', '1e999999'])
        assert.throws(() => tatumUnits(raw), InputError);
});

test('an explicit coin balance must agree with both the UTXO list and integer output values', async () => {
    const { read, chain, address, balancePath, routes, listPath, infoPath, info } = fixture('litecoin-mainnet');
    const coins = { ...account, balance: '0.00003002', incoming: '1', outgoing: '0.99996998' };
    routes.set(balancePath, JSON.stringify(coins));
    assert.equal((await tatumAddress(read, chain, address)).balance, 3002n);
    routes.set(infoPath + '2', JSON.stringify({ ...info, value: 3002 }));
    await assert.rejects(tatumAddress(read, chain, address), InputError);
    routes.set(infoPath + '2', JSON.stringify(info));
    routes.set(listPath.replace('0.00003002', '0.00003001'), routes.get(listPath)!);
    for (const bad of [
        { balance: '0.000030021' }, { balance: '0.00003001', outgoing: '0.99996999' },
        { incoming: '1e0' }, { incoming: '100000000' }, { balance: '3002' },
    ]) {
        routes.set(balancePath, JSON.stringify({ ...coins, ...bad }));
        await assert.rejects(tatumAddress(read, chain, address), InputError);
    }
});

test('zero balance requires complete consistent aggregates, including historical flows beyond safe JS numbers', async () => {
    const { read, chain, address, balancePath, routes, calls } = fixture();
    const zero = { ...account, balance: '0', incoming: '9007199254740993', outgoing: '9007199254740993' };
    routes.set(balancePath, JSON.stringify(zero));
    assert.deepEqual(await tatumAddress(read, chain, address), { balance: 0n, pending: false, outputs: [] });
    assert.deepEqual(calls, [balancePath]);
    for (const bad of [
        {}, { balance: '0' }, { ...zero, incomingPending: undefined }, { ...zero, outgoingPending: 0 },
        { ...zero, incoming: '9007199254740992' }, { ...zero, incoming: '-1' }, { ...zero, outgoing: '1.5' },
        { ...zero, chain: 'bitcoin-testnet' }, { ...zero, address: 'another' },
        { ...zero, balance: '2100000000000001', incoming: '2100000000000001', outgoing: '0' },
    ]) {
        routes.set(balancePath, JSON.stringify(bad));
        await assert.rejects(tatumAddress(read, chain, address), InputError);
    }
    routes.set(balancePath, '{invalid');
    await assert.rejects(tatumAddress(read, chain, address), InputError);
});

test('incoming or outgoing mempool activity prevents use even at zero net change or zero confirmed balance', async () => {
    const { read, chain, address, balancePath, routes, calls } = fixture();
    for (const pending of [
        { ...account, balance: '0', incoming: '90003', incomingPending: '3' },
        { ...account, balance: '0', incoming: '0.00000001', outgoing: '0', incomingPending: '0.00000001' },
        { ...account, outgoing: '93002', outgoingPending: '3002' },
        { ...account, incomingPending: '1', outgoingPending: '1' },
        { balance: '130000', incoming: '150000', outgoing: '30000', incomingPending: '5000', outgoingPending: '15000' },
    ]) {
        routes.set(balancePath, JSON.stringify(pending));
        assert.deepEqual(await tatumAddress(read, chain, address),
            { balance: BigInt(pending.balance), pending: true, outputs: [] });
    }
    assert.ok(calls.every(path => path === balancePath));
});

test('exceeding the scan or balance limit is distinct from an invalid UTXO response', async () => {
    for (const limit of [20, 500]) {
        const { read, chain, address, routes, calls, balancePath, listPath, first } = fixture();
        const outputs = Array.from({ length: limit + 1 }, (_, index) => ({ ...first, index }));
        const remainder = '0.0000' + (3002 - limit);
        outputs[limit] = { ...first, index: limit, value: Number(remainder), valueAsString: remainder };
        routes.set(listPath, JSON.stringify(outputs));
        await assert.rejects(tatumAddress(read, chain, address, limit === 20 ? limit : undefined), TooManyOutputs);
        assert.deepEqual(calls, [balancePath, listPath]);
    }
});

test('a missing, truncated, duplicated or inconsistent UTXO list fails before any info lookups', async () => {
    const { read, chain, address, listPath, routes, calls, infoPath, first, second } = fixture();
    for (const bad of [null, [], [first], [first, { ...second, index: 0 }], ...[
        { txHash: '0'.repeat(64) }, { txHash: txid + '&address=another' }, { index: -1 }, { index: 0.1 },
        { chain: 'litecoin-mainnet' }, { address: 'another' }, { valueAsString: '0.00003' },
        { value: 0, valueAsString: '0' }, { value: '0.00003001' }, { valueAsString: undefined },
    ].map(change => [first, { ...second, ...change }])]) {
        routes.set(listPath, JSON.stringify(bad));
        await assert.rejects(tatumAddress(read, chain, address), error =>
            error instanceof InputError && !(error instanceof TooManyOutputs));
    }
    routes.set(listPath, JSON.stringify([first, second]).replace('1e-8', '1.000000000000000000001e-8'));
    await assert.rejects(tatumAddress(read, chain, address), InputError);
    assert.ok(!calls.some(path => path.startsWith(infoPath)));
});

test('an unconfirmed second input invalidates the complete list and a spent or unavailable input is never skipped', async () => {
    const { read, chain, address, routes, infoPath, info } = fixture('litecoin-testnet');
    const last = infoPath + '2';
    routes.set(last, JSON.stringify({ ...info, height: -1 }));
    assert.deepEqual(await tatumAddress(read, chain, address), { balance: 3002n, pending: true, outputs: [] });
    const spent = new InputError('403');
    await assert.rejects(tatumAddress(async path => {
        if (path === last) throw spent;
        return read(path);
    }, chain, address), error => error === spent);
    for (const bad of [
        { hash: 'f'.repeat(64) }, { index: 0 }, { value: 0.00003001 }, { value: 3000 }, { height: 0 },
        { height: -2 }, { height: 1.5 }, { address: 'another' }, { script: '00' }, { chain: 'bitcoin-testnet' },
    ]) {
        routes.set(last, JSON.stringify({ ...info, ...bad }));
        await assert.rejects(tatumAddress(read, chain, address), InputError);
    }
});

test('unknown chains, injected query parameters and wrong-network addresses never reach the reader', async () => {
    const { read, calls, chain, address } = fixture();
    for (const network of ['bitcoin-testnet', 'litecoin-mainnet', 'doge-mainnet', chain + '&key=secret'])
        await assert.rejects(tatumAddress(read, network, address), InputError);
    await assert.rejects(tatumAddress(read, chain, address + '&other=a'), InputError);
    await assert.rejects(tatumAddress(read, chain, address, 501), InputError);
    assert.deepEqual(calls, []);
});
