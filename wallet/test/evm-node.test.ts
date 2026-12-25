import assert from 'node:assert/strict';
import { test, type TestContext } from 'node:test';
import { Interface, Signature, Transaction, Wallet, ZeroAddress, getBytes, id, toBeHex, toQuantity, zeroPadValue } from 'ethers';
import type { EvmContext, EvmIntent, EvmSigned, EvmStep } from '../src/core/evm.js';
import { evmState } from '../src/core/evm-journal.js';
import { EthereumNode } from '../src/core/evm-node.js';
import type { RevokeItem, RevokePlan } from '../src/core/evm-revoke.js';
import { revokeAuthorization } from '../src/core/evm-revoke-sign.js';
import { signSponsored } from '../src/core/evm-sponsor.js';
import { sponsorRuntime } from '../src/core/evm-sponsor-code.js';
import { activateMainnet, clearMainnet } from '../src/core/mainnet.js';
import { networkPreset } from '../src/core/network-presets.js';
import { contracts } from '../src/core/payment-config.js';
import { ResourceWait } from '../src/core/sweep-errors.js';

const source = new Wallet(id('rpc fixture source'));
const payer = new Wallet(id('rpc fixture fee payer'));
const target = new Wallet(id('rpc fixture destination')).address;
const delegate = new Wallet(id('rpc fixture delegate')).address;
const delegatedCode = '0xef0100' + delegate.slice(2).toLowerCase();
const contract = '0x5555555555555555555555555555555555555555';
const abi = new Interface(['function transfer(address recipient, uint256 units)']);
const rpcUrl = 'https://node.invalid/rpc';
const incomingId = id('receipt');
const native = 1_000_000_000_000_000_001n;
const tokens = 55_000_007n;
const hashes = (height: number) => id('block ' + height);
const word = (value: bigint) => toBeHex(value, 32);
type Call = { id: number; method: string; params: unknown[] };
type Json = Record<string, unknown>;

function location(height: number) {
    return { blockHash: hashes(height), blockNumber: toQuantity(height), transactionIndex: '0x0' };
}

function event(height: number, txid: string, from: string, to: string, address = contract) {
    const topic = (address: string) => zeroPadValue(address, 32);
    return { ...location(height), address, transactionHash: txid, removed: false, logIndex: '0x7',
        topics: [id('Transfer(address,address,uint256)'), topic(from), topic(to)], data: word(tokens) };
}

function fixture(t: TestContext, asset: 'ETH' | 'USDT' = 'ETH', mainnet = false) {
    const token = asset === 'USDT';
    const tokenAddress = mainnet ? contracts('mainnet').ethereum : contract;
    const chainId = mainnet ? '0x1' : '0xaa36a7';
    const position = token ? 'log:7' : 'native:0';
    const evidence = { tx_hash: incomingId.slice(2), position, units: String(token ? tokens : native) };
    const context: EvmContext = {
        scope: { id: '1'.repeat(64), origin: 'https://pay.example.test', timestamp: mainnet ? null : new Date(Date.now() + 3600_000).toISOString(),
            offline: false, binding: { ref: '2'.repeat(64), method_id: '42', owner: 'merchant:1', merchant_id: '1',
                version: 1, network: mainnet ? 'ethereum-mainnet' : 'ethereum-sepolia', asset,
                environment: mainnet ? 'mainnet' : 'testnet', source_fingerprint: '3'.repeat(64),
                path: "m/44'/60'/" + ((mainnet ? 0 : 2) + Number(token)) + "'/0", script: 'eip55', contract_address: token ? tokenAddress : null } },
        item: { ref: '4'.repeat(64), request_ref: '5'.repeat(64), index: 2, address: source.address, status: 'credited',
            credited: true, review: false, version: 1, evidence: [evidence] },
        proofs: [{ tx_hash: evidence.tx_hash, position, height: 10, block_hash: hashes(10) }], minimum: mainnet ? 12 : 5,
        target, feeAddress: payer.address, contract: tokenAddress, refund: false,
    };
    if (mainnet) {
        activateMainnet(context.scope, { auto: false, fund: token, delegate: false });
        t.after(() => clearMainnet());
    }
    const incoming = { ...location(10), hash: incomingId, from: target, to: token ? tokenAddress : source.address,
        value: toQuantity(token ? 0n : native), chainId };
    const receipt = { ...incoming, transactionHash: incomingId, status: '0x1',
        logs: token ? [event(10, incomingId, target, source.address, tokenAddress)] : [] };
    const state = { latest: 25, confirmed: 18, wei: token ? 5n : native, tokens: token ? tokens : 0n, sourceNonce: 0,
        spent: null as Json | null, receipt: null as Json | null, outgoingId: id('another transaction') };
    const now = Math.floor(Date.now() / 1000);
    function reply({ method, params: [first, second] }: Call): unknown {
        switch (method) {
            case 'eth_chainId': return chainId;
            case 'eth_getBlockByNumber': {
                const n = first === 'latest' ? state.latest : first === 'finalized' ? state.confirmed : Number(first);
                const transactions = n === 10 ? [incomingId] : n === 18 ? [state.outgoingId] : [];
                return { number: toQuantity(n), hash: hashes(n), timestamp: toQuantity(now - (25 - n) * 12),
                    baseFeePerGas: '0x64', transactions };
            }
            case 'eth_maxPriorityFeePerGas': return '0xa';
            case 'eth_getTransactionByHash': return first === incomingId ? incoming : state.spent;
            case 'eth_getTransactionReceipt': return first === incomingId ? receipt : state.receipt;
            case 'eth_getBalance': return toQuantity(first === source.address ? state.wei : native);
            case 'eth_getTransactionCount': return toQuantity(first === source.address ? state.sourceNonce : 2);
            case 'eth_getCode': return first === tokenAddress ? '0x6001' : '0x';
            case 'eth_call': {
                const { data } = first as { data: string };
                if (data === '0x313ce567') return word(6n);
                if (data.startsWith('0x70a08231')) return word(state.tokens);
                if (data.startsWith('0xa9059cbb')) return mainnet ? '0x' : word(1n);
                break;
            }
            case 'eth_estimateGas': return toQuantity((first as Json).data === '0x' ? 21000 : 50001);
            case 'eth_sendRawTransaction': return state.outgoingId;
        }
        throw new Error('Unexpected RPC method ' + method + ' ' + String(second));
    }
    const calls: Call[] = [];
    const mock = { respond: reply };
    t.mock.method(globalThis, 'fetch', async (url: string, options: RequestInit) => {
        assert.equal(url, rpcUrl);
        assert.equal(options.redirect, 'error');
        assert.equal(options.credentials, 'omit');
        assert.equal(options.method, 'POST');
        assert.ok(options.signal);
        const call: Call = JSON.parse(String(options.body));
        calls.push(call);
        const result = mock.respond(call);
        return result instanceof Response ? result : Response.json({ jsonrpc: '2.0', id: call.id, result });
    });
    const controller = new AbortController();
    const node = new EthereumNode(rpcUrl, controller.signal);
    const posted = () => calls.filter(call => call.method === 'eth_sendRawTransaction').map(call => call.params[0]);
    return { node, context, incoming, receipt, calls, posted, mock, reply, state, controller };
}

test('fee account balance and gas estimate use a pinned canonical Ethereum head and exact wei', async t => {
    const { node, calls, posted } = fixture(t);
    assert.deepEqual(await node.feeBalance(false, payer.address), { balance: String(native), rate: '210' });
    assert.deepEqual(calls.find(c => c.method === 'eth_getBalance')?.params,
        [payer.address, { blockHash: hashes(25), requireCanonical: true }]);
    await assert.rejects(node.feeBalance(true, payer.address), /网络不符/);
    assert.equal(calls.filter(c => c.method === 'eth_getBalance').length, 1);
    assert.deepEqual(posted(), []);
});

function sponsoredFixture(t: TestContext) {
    const fixtureData = fixture(t, 'USDT');
    const { context, state, mock, reply } = fixtureData;
    context.sponsor = { delegate, deadline: Math.floor(Date.now() / 1000) + 900 };
    state.wei = 0n;
    const code = { source: '0x', runtime: sponsorRuntime };
    const respond = (call: Call) => {
        if (call.method === 'eth_getCode' && call.params[0] === delegate) return code.runtime;
        if (call.method === 'eth_getCode' && call.params[0] === source.address) return code.source;
        return reply(call);
    };
    mock.respond = respond;
    return { ...fixtureData, code, respond };
}

function typedTransaction(signed: EvmSigned, height: number) {
    const tx = Transaction.from(signed.raw);
    return { ...location(height), hash: signed.txid, chainId: toQuantity(tx.chainId), type: '0x4', value: toQuantity(tx.value),
        nonce: toQuantity(tx.nonce), from: tx.from!, to: tx.to!, gas: toQuantity(tx.gasLimit), input: tx.data, accessList: [],
        maxFeePerGas: toQuantity(tx.maxFeePerGas!), maxPriorityFeePerGas: toQuantity(tx.maxPriorityFeePerGas!),
        authorizationList: tx.authorizationList!.map(auth => ({
            chainId: toQuantity(auth.chainId), address: auth.address, nonce: toQuantity(auth.nonce),
            yParity: toQuantity(auth.signature.yParity), r: toQuantity(auth.signature.r), s: auth.signature.s,
        })),
        r: toQuantity(tx.signature!.r), s: tx.signature!.s, v: toQuantity(tx.signature!.yParity) };
}

async function sponsoredTransaction(t: TestContext) {
    const data = sponsoredFixture(t);
    const { context, node, state, code } = data;
    const snapshot = await node.inspect(context);
    const intent: EvmIntent = { ...context, snapshot, step: 'token', from: payer.address, nonce: snapshot.feeNonce,
        units: String(tokens), maxCost: '90000000', maxFunding: '0', funded: '0', spent: '0', gasLimit: snapshot.gasLimit,
        maxFeePerGas: snapshot.maxFeePerGas, maxPriorityFeePerGas: snapshot.maxPriorityFeePerGas };
    const signed = signSponsored(intent, getBytes(source.privateKey), getBytes(payer.privateKey));
    state.outgoingId = signed.txid;
    const observed = typedTransaction(signed, 18);
    const authorization = observed.authorizationList[0]!;
    const mined = { ...location(18), transactionHash: signed.txid, type: '0x4', from: payer.address, to: source.address,
        contractAddress: null, status: '0x1', gasUsed: toQuantity(95000), effectiveGasPrice: '0x6e',
        logs: [event(18, signed.txid, source.address, target)] };
    const confirm = () => {
        state.spent = observed;
        state.receipt = mined;
        state.sourceNonce = 1;
        code.source = delegatedCode;
    };
    const status = () => node.status(intent, signed);
    const send = (before = async () => {}) => node.broadcast(signed, Date.now() + 60000, before, intent);
    return { ...data, intent, signed, authorization, observed, mined, status, confirm, send };
}

test('Sepolia sponsorship quotes only the token call, reserves execution gas and uses the fee account even when ETH is present', async t => {
    const { context, node, state, calls, code, posted } = sponsoredFixture(t);
    const quote = await node.inspect(context);
    assert.deepEqual(quote, { sourceWei: '0', sourceNonce: 0, feeNonce: 2, feeWei: String(native), tokenUnits: String(tokens),
        gasLimit: 160002, maxFeePerGas: '210', maxPriorityFeePerGas: '10' });
    assert.deepEqual(await node.inspect(context, quote), quote);
    const simulations = calls.filter(c => c.method === 'eth_estimateGas' || (c.method === 'eth_call' && obj(c.params[0]).from));
    assert.equal(simulations.length, 4);
    for (const call of simulations) {
        const gas = call.method === 'eth_estimateGas' ? 200000n : 60002n;
        assert.deepEqual(call.params[0], { from: source.address, to: contract, data: abi.encodeFunctionData('transfer', [target, tokens]),
            value: '0x0', gas: toQuantity(gas), maxFeePerGas: '0xd2', maxPriorityFeePerGas: '0xa' });
        assert.deepEqual(call.params[2], { [source.address]: { balance: toQuantity(gas * 210n) } });
    }
    assert.deepEqual(calls.filter(c => c.method === 'eth_getCode' && c.params[0] === delegate).slice(0, 3).map(c => c.params[1]),
        [{ blockHash: hashes(25), requireCanonical: true }, { blockHash: hashes(18), requireCanonical: true }, 'pending']);
    code.source = delegatedCode;
    state.wei = native;
    state.sourceNonce = 5;
    const alreadyDelegated = await node.inspect(context);
    assert.equal(alreadyDelegated.gasLimit, quote.gasLimit);
    assert.equal(alreadyDelegated.sourceNonce, 5);
    delete context.sponsor;
    await assert.rejects(node.inspect(context), /普通地址/);
    assert.deepEqual(posted(), []);
});

test('Sepolia sponsorship requires independent accounts, stable code, both nonces, payer funds and a live deadline', async t => {
    const { context, node, mock, calls, posted, respond } = sponsoredFixture(t);
    for (const other of [contract, target, source.address, payer.address]) {
        await assert.rejects(node.inspect({ ...context, sponsor: { ...context.sponsor!, delegate: other } }));
    }
    await assert.rejects(node.inspect({ ...context, refund: true }));
    assert.equal(calls.length, 0);
    const quote = await node.inspect(context);
    for (const deadline of [1, Math.floor(Date.now() / 1000) + 1800]) {
        await assert.rejects(node.inspect({ ...context, sponsor: { delegate, deadline } }), /期限/);
    }
    for (const change of [{ feeNonce: 1 }, { feeWei: '0' }, { fundingGasLimit: 21000 }, { gasLimit: 300001 }, { gasLimit: 160001 }]) {
        await assert.rejects(node.inspect(context, { ...quote, ...change }));
    }
    for (const [method, account, value] of [
        ['eth_getCode', delegate, '0x6001'], ['eth_getCode', source.address, delegatedCode],
        ['eth_getCode', source.address, '0xef0100' + '11'.repeat(20)], ['eth_getCode', payer.address, delegatedCode],
        ['eth_getCode', target, '0x6001'], ['eth_getTransactionCount', source.address, '0x1'],
        ['eth_getTransactionCount', payer.address, '0x3'], ['eth_getBalance', payer.address, '0x1'],
    ]) {
        mock.respond = call => call.method === method && call.params[0] === account && call.params[1] === 'pending' ? value : respond(call);
        await assert.rejects(node.inspect(context));
    }
    mock.respond = call => call.method === 'eth_getBalance' && call.params[0] === payer.address ? '0x1' : respond(call);
    await assert.rejects(node.inspect(context), ResourceWait);
    mock.respond = call => call.method === 'eth_estimateGas' ? toQuantity(166667) : respond(call);
    await assert.rejects(node.inspect(context), /Gas/);
    assert.deepEqual(posted(), []);
});

for (const mainnet of [true, false]) {
    test((mainnet ? 'mainnet USDT' : 'native ETH') + ' refuses sponsorship before contacting the node', async t => {
        const { context, node, calls } = fixture(t, mainnet ? 'USDT' : 'ETH', mainnet);
        await assert.rejects(node.inspect({ ...context, sponsor: { delegate, deadline: Math.floor(Date.now() / 1000) + 600 } }));
        assert.deepEqual(calls, []);
    });
}

test('Sepolia type 4 rechecks proofs, code, nonces and the signed intent before its only submission', async t => {
    const { context, state, node, code, intent, signed, status, send, observed, posted, calls, receipt } = await sponsoredTransaction(t);
    assert.deepEqual(await status(), { state: 'unknown' });
    const expires = Date.now() + 60000;
    await assert.rejects(node.broadcast(signed, expires));
    await assert.rejects(node.broadcast(signed, expires, undefined, intent));
    await assert.rejects(node.broadcast(signed, expires, async () => {}, { ...intent, target: payer.address }));
    receipt.status = '0x0';
    await assert.rejects(send());
    receipt.status = '0x1';
    state.sourceNonce++;
    assert.deepEqual(await status(), { state: 'conflict' });
    await assert.rejects(send());
    state.sourceNonce--;
    code.runtime = '0x6001';
    await assert.rejects(send());
    code.runtime = sponsorRuntime;
    state.spent = { ...observed, blockHash: null, blockNumber: null, transactionIndex: null };
    assert.equal((await status()).state, 'pending');
    await assert.rejects(send());
    state.spent = null;
    await assert.rejects(send(async () => { throw new Error('cancelled'); }));
    assert.deepEqual(posted(), []);
    assert.ok(!JSON.stringify(calls).includes(observed.input));
    assert.ok(!JSON.stringify(calls).includes(signed.raw));
    await send();
    assert.deepEqual(posted(), [signed.raw]);
    assert.equal(intent.step, 'token');
    assert.equal(intent.from, context.feeAddress);
});

test('Sepolia type 4 authenticates the authorization and the order-to-treasury event, including finalized delegation state', async t => {
    const { state, code, confirm, status, observed, authorization, mined, posted, mock, respond } = await sponsoredTransaction(t);
    confirm();
    const summary = { height: 18, confirmations: 8, blockHash: hashes(18), fee: '10450000' };
    state.confirmed = 17;
    assert.deepEqual(await status(), { state: 'pending', ...summary });
    state.confirmed = 19;
    assert.deepEqual(await status(), { state: 'confirmed', ...summary });
    for (const change of [
        { to: contract }, { type: '0x2' }, { input: '0x' }, { value: '0x1' }, { from: source.address }, { nonce: '0x3' },
        { authorizationList: [] }, { authorizationList: [authorization, authorization] },
        ...[{ chainId: '0x0' }, { address: target }, { nonce: '0x1' }, { r: '0x1' }, { yParity: '0x2' }]
            .map(value => ({ authorizationList: [{ ...authorization, ...value }] })),
    ]) {
        state.spent = { ...observed, ...change };
        assert.equal((await status()).state, 'conflict');
    }
    state.spent = observed;
    for (const change of [{ type: '0x2' }, { to: contract }, { logs: [] }, { logs: [event(18, observed.hash, payer.address, target)] },
        { logs: [event(18, observed.hash, source.address, payer.address)] }, { logs: [{ ...mined.logs[0], data: word(tokens + 1n) }] }]) {
        state.receipt = { ...mined, ...change };
        assert.equal((await status()).state, 'conflict');
    }
    state.receipt = mined;
    for (const height of [18, 19]) {
        mock.respond = call => call.method === 'eth_getCode' && call.params[0] === source.address &&
            obj(call.params[1]).blockHash === hashes(height) ? '0x' : respond(call);
        assert.equal((await status()).state, 'conflict');
    }
    mock.respond = respond;
    code.runtime = '0x6001';
    assert.equal((await status()).state, 'conflict');
    code.runtime = sponsorRuntime;
    state.sourceNonce = 0;
    assert.equal((await status()).state, 'conflict');
    assert.deepEqual(posted(), []);
});

test('a reverted sponsored transfer still consumes its authorization and remains verifiable after expiry', async t => {
    const { confirm, intent, state, status, send, mined, posted } = await sponsoredTransaction(t);
    let now = Date.now();
    t.mock.method(Date, 'now', () => now);
    await assert.rejects(send(async () => { now = intent.sponsor!.deadline * 1000; }));
    confirm();
    state.receipt = { ...mined, status: '0x0', logs: [] };
    state.latest += 75;
    state.confirmed = state.latest - 5;
    assert.equal((await status()).state, 'failed');
    await assert.rejects(send());
    assert.deepEqual(posted(), []);
});

test('Sepolia discovery and the next sweep verify the prior type 4 debit even after a later revocation', async t => {
    const { confirm, state, context, node, mock, respond, observed, authorization, mined, posted, status } = await sponsoredTransaction(t);
    confirm();
    const consumed = [id('prior order').slice(2) + ':log:7'];
    const previous = { txid: observed.hash, height: 18, blockHash: hashes(18), startHeight: 10, consumed };
    context.previousSweep = previous;
    assert.equal((await node.inspect(context)).sourceNonce, 1);
    const discover = () => node.discover([source.address], false, contract, 5, [previous]);
    let cleared = false;
    mock.respond = call => {
        const [request, tag] = call.params;
        if (cleared && request === source.address && (tag === 'pending' || obj(tag).blockHash !== hashes(18))) {
            if (call.method === 'eth_getCode') return '0x';
            if (call.method === 'eth_getTransactionCount') return '0x2';
        }
        if (call.method === 'eth_call' && typeof tag === 'string' && String(obj(request).data).startsWith('0x70a08231')) {
            return word(Number(tag) < 18 ? 2n * tokens : tokens);
        }
        if (call.method === 'eth_getLogs') return [{ transactionHash: incomingId }];
        return respond(call);
    };
    assert.deepEqual(await discover(), [[{ ...context.proofs[0], units: String(tokens) }]]);
    cleared = true;
    assert.deepEqual(await discover(), ['pending']);
    state.confirmed = 19;
    assert.equal((await status()).state, 'confirmed');
    assert.equal((await node.inspect(context)).sourceNonce, 2);
    assert.deepEqual(await discover(), [[{ ...context.proofs[0], units: String(tokens) }]]);
    state.spent = { ...observed, authorizationList: [{ ...authorization, nonce: '0x1' }] };
    await assert.rejects(node.inspect(context));
    await assert.rejects(discover());
    state.spent = observed;
    state.receipt = { ...mined, logs: [event(18, observed.hash, source.address, delegate)] };
    await assert.rejects(node.inspect(context));
    assert.deepEqual(posted(), []);
});

function signClear(plan: RevokePlan) {
    const tx = Transaction.from({
        type: 4, chainId: 11155111, nonce: plan.nonce, gasLimit: plan.gasLimit,
        maxFeePerGas: plan.maxFeePerGas, maxPriorityFeePerGas: plan.maxPriorityFeePerGas,
        to: payer.address, value: 0n, data: '0x', accessList: [],
        authorizationList: plan.items.map(item => ({ chainId: 11155111n, address: ZeroAddress,
            nonce: BigInt(item.intent.snapshot.sourceNonce + 1), signature: Signature.from(item.signature) })),
    });
    tx.signature = payer.signingKey.sign(tx.unsignedHash);
    return { plan, signed: { raw: tx.serialized, txid: tx.hash! } };
}

async function revocationFixture(t: TestContext) {
    const f = await sponsoredTransaction(t);
    const { state, intent, mock, node, signed, mined, respond } = f;
    f.confirm();
    state.confirmed = 22;
    const other = new Wallet(id('second order'));
    const second = structuredClone(intent);
    second.item.address = other.address;
    second.item.index = 3;
    second.nonce = second.snapshot.feeNonce = 3;
    second.snapshot.sourceNonce = 4;
    second.maxFeePerGas = second.snapshot.maxFeePerGas = '190';
    second.maxPriorityFeePerGas = second.snapshot.maxPriorityFeePerGas = '8';
    const otherSigned = signSponsored(second, getBytes(other.privateKey), getBytes(payer.privateKey));
    const items: RevokeItem[] = [
        { id: id('first sweep').slice(2), intent, signed, signature: revokeAuthorization(intent, getBytes(source.privateKey)) },
        { id: id('failed sweep').slice(2), intent: second, signed: otherSigned,
            signature: revokeAuthorization(second, getBytes(other.privateKey)) },
    ];
    const accounts = {
        first: { nonce: 1, code: delegatedCode }, second: { nonce: 5, code: delegatedCode },
        fee: { nonce: 4, code: '0x' }, balance: native,
    };
    const batch = signClear({ items, nonce: 4, gasLimit: 71000, maxFeePerGas: '190', maxPriorityFeePerGas: '8' });
    const observed = typedTransaction(batch.signed, 20);
    const receipt = { ...location(20), transactionHash: observed.hash, from: payer.address, to: payer.address,
        contractAddress: null, type: '0x4', gasUsed: toQuantity(56800), effectiveGasPrice: '0x6c', status: '0x1', logs: [] };
    const chain = { tx: null as Json | null, result: null as Json | null };
    const read = (call: Call) => {
        const [address, tag] = call.params;
        if (call.method === 'eth_getBlockByNumber') {
            const block = obj(respond(call));
            if (block.number === '0x13') block.transactions = [otherSigned.txid];
            if (block.number === '0x14') block.transactions = [observed.hash];
            return block;
        }
        if (call.method === 'eth_getTransactionByHash' && address === otherSigned.txid) return typedTransaction(otherSigned, 19);
        if (call.method === 'eth_getTransactionReceipt' && address === otherSigned.txid) {
            return { ...mined, ...location(19), to: other.address, transactionHash: otherSigned.txid,
                status: '0x0', logs: [], effectiveGasPrice: '0x6c' };
        }
        if (call.method === 'eth_getTransactionByHash' && address === observed.hash) return chain.tx;
        if (call.method === 'eth_getTransactionReceipt' && address === observed.hash) return chain.result;
        if (call.method === 'eth_sendRawTransaction') return observed.hash;
        const owner = address === source.address ? accounts.first : address === other.address ? accounts.second :
            address === payer.address ? accounts.fee : undefined;
        if (owner) {
            const historical = tag !== 'pending' && (obj(tag).blockHash === hashes(18) || obj(tag).blockHash === hashes(19));
            if (call.method === 'eth_getCode') return historical && owner !== accounts.fee ? delegatedCode : owner.code;
            if (call.method === 'eth_getTransactionCount') {
                return toQuantity(historical ? owner === accounts.first ? 1 : 5 : owner.nonce);
            }
            if (call.method === 'eth_getBalance') return toQuantity(owner === accounts.fee ? accounts.balance : 0n);
        }
        return respond(call);
    };
    mock.respond = read;
    const inspect = () => node.inspectRevoke(items);
    const status = () => node.revokeStatus(batch);
    const send = (guard = () => {}) => node.broadcastRevoke(batch, guard);
    return { ...f, batch, items, accounts, chain, observed, receipt, inspect, status, send, read };
}

test('Sepolia revocation includes reverted transfers, isolates stale nonces and skips independently cleared orders', async t => {
    const { items, batch, accounts, node, inspect, calls, posted } = await revocationFixture(t);
    const [first, second] = items.map(item => item.id);
    calls.length = 0;
    assert.deepEqual(await inspect(), { plan: batch.plan, cleared: [] });
    assert.ok(!JSON.stringify(calls).includes(items[0]!.signature));
    assert.ok(!calls.some(call => call.method === 'eth_estimateGas'));
    await assert.rejects(node.inspectRevoke([items[0]!, items[0]!]));
    accounts.second.nonce++;
    const partial = await inspect();
    assert.deepEqual(partial.conflicts, [second]);
    assert.deepEqual(partial.plan?.items, [items[0]]);
    assert.equal(partial.plan?.gasLimit, 46000);
    accounts.second.code = '0x';
    assert.deepEqual((await inspect()).cleared, [second]);
    accounts.first.nonce++;
    accounts.first.code = '0x';
    assert.deepEqual(await inspect(), { plan: null, cleared: [first, second] });
    assert.deepEqual(posted(), []);
});

test('Sepolia revocation checks all three account views, the original fees and sender again before POST', async t => {
    const { batch, accounts, node, mock, read, send, inspect, posted, code } = await revocationFixture(t);
    for (const [method, account, value] of [
        ['eth_getTransactionCount', source.address, '0x3'], ['eth_getTransactionCount', payer.address, '0x5'],
        ['eth_getBalance', payer.address, '0x0'], ['eth_getCode', source.address, '0x'], ['eth_getCode', payer.address, '0x6001'],
    ]) {
        mock.respond = call => call.method === method && call.params[0] === account && call.params[1] === 'pending' ? value : read(call);
        await assert.rejects(send(), ResourceWait);
    }
    mock.respond = call => call.method === 'eth_getBlockByNumber' && ['latest', '0x19'].includes(String(call.params[0]))
        ? { ...obj(read(call)), baseFeePerGas: toQuantity(183) } : read(call);
    await assert.rejects(inspect(), ResourceWait);
    mock.respond = read;
    accounts.balance = 1n;
    await assert.rejects(send(), ResourceWait);
    accounts.balance = native;
    accounts.fee.nonce++;
    await assert.rejects(send());
    accounts.fee.nonce--;
    code.runtime = '0x6001';
    await assert.rejects(send());
    code.runtime = sponsorRuntime;
    await assert.rejects(send(() => { throw new Error('authorization cancelled'); }));
    await assert.rejects(node.broadcast(batch.signed, Date.now() + 60000));
    assert.deepEqual(posted(), []);
    await send();
    assert.deepEqual(posted(), [batch.signed.raw]);
});

test('Sepolia confirms the exact self-transaction but reports only cleared authorizations after finality', async t => {
    const { accounts, items, chain, observed, receipt, state, status, send, posted } = await revocationFixture(t);
    assert.deepEqual(await status(), { status: { state: 'unknown' }, cleared: [] });
    accounts.fee.nonce++;
    assert.equal((await status()).status.state, 'conflict');
    chain.tx = { ...observed, blockHash: null, blockNumber: null, transactionIndex: null };
    assert.equal((await status()).status.state, 'pending');
    chain.tx = observed;
    chain.result = receipt;
    accounts.first.code = '0x';
    accounts.first.nonce++;
    state.confirmed = 19;
    assert.equal((await status()).status.state, 'pending');
    assert.deepEqual((await status()).cleared, []);
    state.confirmed = 22;
    const summary = { height: 20, blockHash: hashes(20), confirmations: 6, fee: String(56800 * 108) };
    assert.deepEqual(await status(), { status: { state: 'confirmed', ...summary }, cleared: [items[0]!.id] });
    accounts.second.code = '0x';
    assert.deepEqual((await status()).cleared, [items[0]!.id]);
    accounts.second.nonce++;
    chain.result = { ...receipt, status: '0x0' };
    assert.deepEqual(await status(), { status: { state: 'failed', ...summary }, cleared: items.map(item => item.id) });
    for (const altered of [{ input: '0x00' }, { to: target }, { value: '0x1' }, { type: '0x2' },
        { authorizationList: observed.authorizationList.slice().reverse() }]) {
        chain.tx = { ...observed, ...altered };
        assert.deepEqual(await status(), { status: { state: 'conflict' }, cleared: [] });
    }
    chain.tx = observed;
    for (const altered of [{ logs: [event(20, observed.hash, source.address, target)] }, { gasUsed: '0xfffff' }, { blockHash: hashes(21) }]) {
        chain.result = { ...receipt, ...altered };
        assert.deepEqual(await status(), { status: { state: 'conflict' }, cleared: [] });
    }
    await assert.rejects(send());
    assert.deepEqual(posted(), []);
});

test('Sepolia verifies exact native wei and pins confirmed and pending account reads', async t => {
    const { node, context, calls, posted } = fixture(t);
    const quote = await node.inspect(context);
    assert.deepEqual(quote, { sourceWei: String(native), sourceNonce: 0, tokenUnits: '0', feeWei: String(native), feeNonce: 2,
        gasLimit: 21000, maxFeePerGas: '210', maxPriorityFeePerGas: '10' });
    const balances = calls.filter(c => c.method === 'eth_getBalance' && c.params[0] === source.address);
    assert.deepEqual(balances.map(c => c.params[1]), [
        { blockHash: hashes(25), requireCanonical: true }, { blockHash: hashes(18), requireCanonical: true }, 'pending',
    ]);
    assert.deepEqual(posted(), []);
});

for (const asset of ['ETH', 'USDT'] as const) {
    test('a second ' + asset + ' sweep verifies the canonical debit, isolates prior gas and rejects a replaced block', async t => {
        const { node, context, state, calls } = fixture(t, asset);
        const previous = state.outgoingId;
        const nativeTransfer = asset === 'ETH';
        const residual = 1_234n;
        context.previousSweep = { txid: previous, height: 18, blockHash: hashes(18), startHeight: 5,
            consumed: [id('earlier').slice(2) + (nativeTransfer ? ':native:0' : ':log:7')],
            ...(nativeTransfer ? { nonce: 1, remainingWei: String(residual) } : {}) };
        state.spent = { ...location(18), hash: previous, chainId: '0xaa36a7', from: source.address,
            to: nativeTransfer ? target : contract, nonce: '0x0', input: '0x', value: toQuantity(nativeTransfer ? native : 0n) };
        state.receipt = { ...state.spent, status: '0x1', transactionHash: previous, gasUsed: toQuantity(21000n), effectiveGasPrice: '0x64',
            logs: nativeTransfer ? [] : [event(18, previous, source.address, target)] };
        state.sourceNonce = 1;
        if (nativeTransfer) state.wei += residual;
        const observed = await node.inspect(context);
        assert.equal(observed.sourceWei, String(state.wei));
        if (nativeTransfer) {
            const estimate = calls.find(c => c.method === 'eth_estimateGas')?.params[0] as Json;
            assert.equal(estimate.value, toQuantity(native - 21_000n * 210n));
            state.wei++;
            await assert.rejects(node.inspect(context), /余额/);
            state.wei--;
            state.sourceNonce++;
            await assert.rejects(node.inspect(context), /序号/);
            state.sourceNonce--;
        }
        context.previousSweep.blockHash = hashes(19);
        await assert.rejects(node.inspect(context), /规范区块/);
    });
}

test('Sepolia simulates only transfer, pads gas by 20% and estimates funding of the exact shortfall', async t => {
    const { node, context, calls, state } = fixture(t, 'USDT');
    const quote = await node.inspect(context);
    assert.equal(quote.gasLimit, 60002);
    assert.equal(quote.tokenUnits, String(tokens));
    const [token, funding] = calls.filter(c => c.method === 'eth_estimateGas');
    assert.deepEqual(token?.params[2], { [source.address]: { balance: toQuantity(200000n * 210n) } });
    const request = token?.params[0] as Json;
    assert.equal(request.from, source.address);
    assert.equal(request.to, contract);
    assert.equal(request.data, abi.encodeFunctionData('transfer', [target, tokens]));
    assert.equal(request.value, '0x0');
    const simulation = calls.find(c => c.method === 'eth_call' && obj(c.params[0]).data === request.data);
    assert.equal(obj(simulation?.params[0]).gas, toQuantity(60002));
    assert.deepEqual(simulation?.params[2], { [source.address]: { balance: toQuantity(60002n * 210n) } });
    assert.deepEqual(funding?.params[0], { from: payer.address, to: source.address, data: '0x',
        value: toQuantity(60002n * 210n - 5n), maxFeePerGas: '0xd2', maxPriorityFeePerGas: '0xa' });
    state.wei = 60_002n * 210n;
    calls.length = 0;
    await node.inspect(context);
    assert.equal(calls.filter(c => c.method === 'eth_estimateGas').length, 1);
    context.refund = true;
    await assert.rejects(node.inspect(context), /USDT/);
    state.tokens = 0n;
    calls.length = 0;
    const refund = await node.inspect(context);
    assert.equal(refund.gasLimit, 21000);
    assert.equal(refund.sourceWei, String(state.wei));
    assert.equal((calls.find(c => c.method === 'eth_estimateGas')?.params[0] as Json).to, payer.address);
    state.sourceNonce = 1;
    state.tokens = tokens + 1n;
    calls.length = 0;
    const afterTopup = await node.inspect(context);
    assert.equal(afterTopup.tokenUnits, '0');
    const returnTx = calls.find(c => c.method === 'eth_estimateGas')?.params[0] as Json;
    assert.equal(returnTx.to, payer.address);
    assert.equal(returnTx.data, '0x');
});

test('a later block can change the base fee, but the approved shortfall and both EIP-1559 prices stay fixed', async t => {
    const { node, context, mock, reply, calls, state } = fixture(t, 'USDT');
    const locked = await node.inspect(context);
    let base = 1;
    let estimate = 50001;
    mock.respond = call => {
        const [param] = call.params;
        if (call.method === 'eth_getBlockByNumber' && (param === 'latest' || param === '0x1a')) {
            const block = obj(reply({ ...call, params: ['0x1a', false] }));
            return { ...block, baseFeePerGas: toQuantity(base) };
        }
        if (call.method === 'eth_estimateGas' && obj(param).to === contract) return toQuantity(estimate);
        if (call.method === 'eth_maxPriorityFeePerGas') throw new Error('must not reprice');
        return reply(call);
    };
    for (base of [1, 199, 200]) {
        calls.length = 0;
        assert.deepEqual(await node.inspect(context, locked), locked);
        const estimates = calls.filter(c => c.method === 'eth_estimateGas').map(c => obj(c.params[0]));
        assert.equal(estimates.length, 2);
        assert.ok(estimates.every(tx => tx.maxFeePerGas === '0xd2' && tx.maxPriorityFeePerGas === '0xa'));
        assert.equal(estimates[1]!.value, toQuantity(60002n * 210n - state.wei));
        assert.ok(calls.some(c => c.method === 'eth_getTransactionCount' && c.params[0] === payer.address && c.params[1] === 'pending'));
    }
    base = 201;
    await assert.rejects(node.inspect(context, locked), /基础费/);
    base = 100;
    estimate = 50002;
    await assert.rejects(node.inspect(context, locked), /超出/);
    estimate = 50000;
    await assert.rejects(node.inspect(context, locked), /补费缺口/);
    estimate = 50001;
    await assert.rejects(node.inspect(context, { ...locked, feeNonce: 3 }), /手续费账户/);
    state.wei++;
    await assert.rejects(node.inspect(context, locked), /来源余额/);
});

test('an already funded token transfer simulates with its locked gas limit and rejects a higher estimate', async t => {
    const { node, context, mock, reply, calls, state } = fixture(t, 'USDT');
    state.wei = native;
    const locked = await node.inspect(context);
    calls.length = 0;
    let estimate = 49000;
    mock.respond = call => call.method === 'eth_estimateGas' ? toQuantity(estimate) : reply(call);
    assert.deepEqual(await node.inspect(context, locked), locked);
    const simulation = calls.find(c => c.method === 'eth_call' && obj(c.params[0]).from === source.address);
    assert.equal(obj(simulation?.params[0]).gas, toQuantity(locked.gasLimit));
    assert.equal(simulation?.params.length, 2);
    estimate = 51000;
    await assert.rejects(node.inspect(context, locked), /超出/);
});

test('confirmed ERC20 funding uses its authorized tip and caps a fresh simulation by balance and remaining cost', async t => {
    const { node, context, state, calls, mock, reply } = fixture(t, 'USDT');
    const gas = 60_002n;
    state.wei = gas * 180n + 1n;
    const funded = { sourceWei: state.wei, sourceNonce: 0, maxFeePerGas: 200n, maxPriorityFeePerGas: 10n,
        remainingCost: gas * 230n, remainingFunding: 0n, allowTopUp: false };
    mock.respond = call => {
        if (call.method === 'eth_maxPriorityFeePerGas') throw new Error('must preserve the original tip');
        return reply(call);
    };

    const quote = await node.inspect(context, undefined, funded);
    assert.equal(quote.maxFeePerGas, '180');
    assert.equal(quote.maxPriorityFeePerGas, '10');
    const simulation = calls.find(call => call.method === 'eth_call' && obj(call.params[0]).from === source.address);
    assert.equal(obj(simulation?.params[0]).maxFeePerGas, toQuantity(180));
    assert.equal(simulation?.params.length, 2);
    assert.equal(quote.fundingGasLimit, undefined);
    assert.deepEqual(await node.inspect(context, quote, funded), quote);

    funded.remainingCost = gas * 150n;
    assert.equal((await node.inspect(context, undefined, funded)).maxFeePerGas, '150');
    funded.maxFeePerGas = 130n;
    assert.equal((await node.inspect(context, undefined, funded)).maxFeePerGas, '130');
    funded.remainingCost = gas * 110n - 1n;
    await assert.rejects(node.inspect(context, undefined, funded), ResourceWait);
    state.sourceNonce++;
    await assert.rejects(node.inspect(context, undefined, funded), /序号/);
});

test('only a permitted shortage estimates a second payment and a lower base fee cancels it before signing', async t => {
    const { node, context, state, calls, mock, reply } = fixture(t, 'USDT');
    const gas = 60_002n;
    state.wei = gas * 100n;
    const funded = { sourceWei: state.wei, sourceNonce: 0, maxFeePerGas: 100n, maxPriorityFeePerGas: 10n,
        remainingCost: gas * 300n, remainingFunding: gas * 10n, allowTopUp: false };
    await assert.rejects(node.inspect(context, undefined, funded), ResourceWait);
    assert.ok(!calls.some(c => c.method === 'eth_estimateGas' && obj(c.params[0]).data === '0x'));

    funded.allowTopUp = true;
    funded.remainingFunding--;
    await assert.rejects(node.inspect(context, undefined, funded), ResourceWait);
    funded.remainingFunding++;
    const quote = await node.inspect(context, undefined, funded);
    assert.equal(quote.maxFeePerGas, '110');
    const payment = calls.find(c => c.method === 'eth_estimateGas' && obj(c.params[0]).data === '0x');
    assert.equal(obj(payment?.params[0]).value, toQuantity(gas * 10n));
    assert.deepEqual(await node.inspect(context, quote, funded), quote);
    mock.respond = call => call.method === 'eth_estimateGas' && obj(call.params[0]).data === '0x'
        ? toQuantity(207391) : reply(call);
    await assert.rejects(node.inspect(context, undefined, funded), ResourceWait);
    mock.respond = call => call.method === 'eth_getBlockByNumber'
        ? { ...obj(reply(call)), baseFeePerGas: toQuantity(90) } : reply(call);
    await assert.rejects(node.inspect(context, quote, funded), ResourceWait);
    assert.equal((await node.inspect(context, undefined, funded)).maxFeePerGas, '100');
});

test('Sepolia uses the estimate for funding a new address and rechecks the approved gas', async t => {
    const { node, context, mock, reply } = fixture(t, 'USDT');
    let fundingGas = 207391;
    mock.respond = call => call.method === 'eth_estimateGas' && obj(call.params[0]).data === '0x'
        ? toQuantity(fundingGas) : reply(call);
    const snapshot = await node.inspect(context);
    assert.equal(snapshot.gasLimit, 60002);
    assert.equal(snapshot.fundingGasLimit, fundingGas);
    assert.deepEqual(await node.inspect(context, snapshot), snapshot);
    fundingGas++;
    await assert.rejects(node.inspect(context, snapshot), /估费超出/);
    fundingGas = 500001;
    await assert.rejects(node.inspect(context), /估费超出/);
    fundingGas = 207391;
    mock.respond = call => call.method === 'eth_getBalance' && call.params[0] === payer.address
        ? toQuantity(20_000_000n) : call.method === 'eth_estimateGas' && obj(call.params[0]).data === '0x'
            ? toQuantity(fundingGas) : reply(call);
    await assert.rejects(node.inspect(context), /手续费账户余额不足/);
});

test('Sepolia rejects other networks, offline sources, internal ETH, reused destinations and unbound tokens before RPC', async t => {
    const { node, context, calls, controller } = fixture(t);
    for (const change of [
        { offline: true }, { network: 'ethereum-mainnet' }, { environment: 'mainnet' }, { internal: true },
        { invalidContract: true }, { invalidTarget: true }, { duplicate: true }, { unapproved: true },
    ]) {
        const input = structuredClone(context);
        if (change.offline) input.scope.offline = true;
        if (change.network) input.scope.binding.network = change.network;
        if (change.environment) input.scope.binding.environment = 'mainnet';
        if (change.internal) input.proofs[0]!.position = input.item.evidence[0]!.position = 'trace:0.1';
        if (change.invalidContract) input.contract = '0xdac17f958d2ee523a2206206994597c13d831ec7';
        if (change.invalidTarget) input.target = source.address;
        if (change.duplicate) {
            input.item.evidence.push(input.item.evidence[0]!);
            input.proofs.push(input.proofs[0]!);
        }
        if (change.unapproved) input.item.review = true;
        await assert.rejects(node.inspect(input));
    }
    for (const url of ['http://node.invalid', rpcUrl + '?key=x', 'https://name@node.invalid']) {
        await assert.rejects(new EthereumNode(url, controller.signal).inspect(context));
    }
    controller.abort();
    await assert.rejects(node.inspect(context));
    assert.deepEqual(calls, []);
});

test('Sepolia stops on an altered or nonfinal deposit, pending nonce, delegated account or unseen token balance', async t => {
    const { node, context, mock, reply, posted } = fixture(t);
    for (const [method, result] of [
        ['eth_chainId', '0x1'], ['eth_chainId', new Response('bad gateway', { status: 503 })],
        ['eth_chainId', Response.json({ id: 2, jsonrpc: '2.0', result: '0xaa36a7' })],
        ['eth_chainId', Response.json({ id: 1, jsonrpc: '2.0', result: '0xaa36a7', error: {} })],
        ['eth_maxPriorityFeePerGas', '0x0'], ['eth_estimateGas', '0x5209'],
    ]) {
        mock.respond = call => call.method === method ? result : reply(call);
        await assert.rejects(node.inspect(context));
    }
    for (const [method, field, value] of [
        ['eth_getTransactionReceipt', 'blockHash', id('new block')], ['eth_getTransactionReceipt', 'status', '0x0'],
        ['eth_getTransactionByHash', 'value', '0x1'], ['eth_getTransactionByHash', 'to', target],
        ['eth_getBlockByNumber', 'timestamp', '0x1'], ['eth_getBlockByNumber', 'transactions', []],
    ] as const) {
        mock.respond = call => call.method === method ? { ...obj(reply(call)), [field]: value } : reply(call);
        await assert.rejects(node.inspect(context), field);
    }
    for (const owner of [target, payer.address, source.address]) {
        mock.respond = call => call.method === 'eth_getCode' && call.params[0] === owner && call.params[1] === 'pending'
            ? '0xef0100' + '12'.repeat(20) : reply(call);
        await assert.rejects(node.inspect(context), /普通地址/);
    }
    for (const method of ['eth_getTransactionCount', 'eth_getBalance']) {
        mock.respond = call => call.method === method && call.params[1] === 'pending' ? '0x1' : reply(call);
        await assert.rejects(node.inspect(context), /未最终确认/);
    }
    mock.respond = call => call.method === 'eth_call' && call.params[1] === 'pending' ? word(6n) : reply(call);
    await assert.rejects(node.inspect(context), /USDT/);
    mock.respond = call => call.method === 'eth_getBlockByNumber' && call.params[0] === '0x19'
        ? { ...obj(reply(call)), hash: hashes(26) } : reply(call);
    await assert.rejects(node.inspect(context), /区块已变化/);
    mock.respond = reply;
    await assert.rejects(node.inspect({ ...context, minimum: 17 }), /确认数/);
    assert.deepEqual(posted(), []);
});

function obj(value: unknown): Json {
    assert.ok(value && typeof value === 'object');
    return value as Json;
}

test('Sepolia refuses token funding if evidence, precision, simulation, balance override or estimate cannot be verified', async t => {
    const { node, context, mock, reply, posted, receipt } = fixture(t, 'USDT');
    await assert.rejects(node.inspect({ ...context, contract: target }));
    const log = receipt.logs[0]!;
    for (const altered of [{ removed: true }, { address: target }, { logIndex: '0x6' }, { data: word(tokens - 1n) },
        { topics: [log.topics[0]!, log.topics[1]!, log.topics[1]!] }]) {
        receipt.logs[0] = { ...log, ...altered };
        await assert.rejects(node.inspect(context));
    }
    receipt.logs[0] = log;
    for (const failure of ['decimals', 'transfer', 'empty', 'unsupported', 'gas', 'pending', 'balance', 'code']) {
        mock.respond = call => {
            const { method, params: [tx, tag] } = call;
            if (method === 'eth_call') {
                const data = String(obj(tx).data);
                if (data === '0x313ce567' && failure === 'decimals') return word(18n);
                if (data.startsWith('0xa9059cbb') && failure === 'transfer') return word(0n);
                if (data.startsWith('0xa9059cbb') && failure === 'empty') return '0x';
            }
            if (method === 'eth_estimateGas' && failure === 'unsupported') throw new Error('secret');
            if (method === 'eth_estimateGas' && failure === 'gas') return toQuantity(180000);
            if (method === 'eth_getTransactionCount' && tx === payer.address && tag === 'pending' && failure === 'pending') return '0x4';
            if (method === 'eth_getBalance' && tx === payer.address && failure === 'balance') return '0x0';
            if (method === 'eth_getCode' && tx === contract && failure === 'code') return '0x';
            return reply(call);
        };
        await assert.rejects(node.inspect(context), { message: /^(?!.*secret)/ }, failure);
    }
    assert.deepEqual(posted(), []);
});

async function signedFixture(t: TestContext, step: EvmStep, mainnet = false) {
    const data = fixture(t, step === 'eth' ? 'ETH' : 'USDT', mainnet);
    const { context, state, node } = data;
    const token = step === 'token';
    const fund = step === 'fund';
    if (token || step === 'refund') state.wei = 50_000_000n;
    if (step === 'refund') {
        context.refund = true;
        state.tokens = 0n;
        state.sourceNonce = 1;
    }
    const snapshot = await node.inspect(context);
    const { maxFeePerGas, maxPriorityFeePerGas } = snapshot;
    const gasLimit = fund ? 21000 : snapshot.gasLimit;
    const signer = fund ? payer : source;
    const nonce = fund ? snapshot.feeNonce : snapshot.sourceNonce;
    const units = token ? tokens : fund ? 60002n * 210n - state.wei : state.wei - 21000n * 210n;
    const to = token ? context.contract! : fund ? source.address : step === 'refund' ? payer.address : target;
    const intent: EvmIntent = { ...context, step, snapshot, from: signer.address, units: String(units), gasLimit, nonce,
        maxFeePerGas, maxPriorityFeePerGas, maxCost: '90000000', maxFunding: '50000000',
        funded: step === 'refund' ? '50000000' : '0', spent: step === 'refund' ? '7000000' : '0' };
    const unsigned = { chainId: mainnet ? 1 : 11155111, type: 2, nonce, gasLimit, to, value: token ? 0n : units,
        maxFeePerGas, maxPriorityFeePerGas, data: token ? abi.encodeFunctionData('transfer', [target, units]) : '0x' };
    const raw = await signer.signTransaction(unsigned);
    const tx = Transaction.from(raw);
    const txid = tx.hash!;
    const signed = { raw, txid };
    const signature = tx.signature!;
    state.outgoingId = txid;
    const from = signer.address;
    const observed = { ...location(18), from, to, hash: txid, chainId: toQuantity(unsigned.chainId), type: '0x2',
        input: tx.data, value: toQuantity(unsigned.value), nonce: toQuantity(nonce), gas: toQuantity(gasLimit),
        maxFeePerGas: '0xd2', maxPriorityFeePerGas: '0xa', accessList: [], gasPrice: '0x6e',
        r: toQuantity(signature.r), s: toQuantity(signature.s), v: toQuantity(signature.yParity) };
    const mined = { ...location(18), transactionHash: txid, from, to, type: '0x2', contractAddress: null,
        gasUsed: toQuantity(token ? 43000 : 21000), effectiveGasPrice: '0x6e', status: '0x1',
        logs: token ? [event(18, txid, from, target, context.contract!)] : [] };
    const status = () => node.status(intent, signed);
    return { ...data, signed, intent, status, observed, mined };
}

test('an existing signed transaction never reaches a preset for a different chain or environment', async t => {
    const { intent, signed, controller } = await signedFixture(t, 'token');
    const transport = t.mock.method(globalThis, 'fetch', async () => assert.fail('no requests to a foreign preset'));
    for (const network of ['ethereum-mainnet', 'tron-shasta']) {
        const wrong = new EthereumNode(networkPreset(network)!.url, controller.signal);
        await assert.rejects(wrong.status(intent, signed), /其他网络/);
        await assert.rejects(wrong.broadcast(signed, Date.now() + 60_000));
    }
    assert.equal(transport.mock.callCount(), 0);
});

for (const step of ['eth', 'fund', 'token', 'refund'] as const) {
    test('Sepolia ' + step + ' broadcasts exact bytes and verifies the mined fee, depth and finality', async t => {
        const { node, signed, state, status, posted, observed, mined, intent } = await signedFixture(t, step);
        assert.deepEqual(await status(), { state: 'unknown' });
        await node.broadcast(signed, Date.now() + 60_000);
        assert.deepEqual(posted(), [signed.raw]);
        state.spent = { ...observed, blockHash: null, blockNumber: null, transactionIndex: null };
        assert.deepEqual(await status(), { state: 'pending' });
        state.spent = observed;
        await assert.rejects(status(), /回执/);
        state.receipt = mined;
        const final = { height: 18, confirmations: 8, blockHash: hashes(18), fee: step === 'token' ? '4730000' : '2310000' };
        state.confirmed = 17;
        assert.deepEqual(await status(), { state: 'pending', ...final });
        state.confirmed = 18;
        intent.minimum = 9;
        assert.deepEqual(await status(), { state: 'pending', ...final });
        intent.minimum = 8;
        assert.deepEqual(await status(), { state: 'confirmed', ...final });
        assert.deepEqual(posted(), [signed.raw]);
    });
}

test('a reverted token transfer records the actual fee, and false successes are conflicts', async t => {
    const { state, observed, mined, status } = await signedFixture(t, 'token');
    state.spent = observed;
    state.receipt = { ...mined, status: '0x0', logs: [] };
    assert.deepEqual(await status(), { state: 'failed', height: 18, confirmations: 8, blockHash: hashes(18), fee: '4730000' });
    const log = mined.logs[0]!;
    for (const logs of [[], [log, { ...log, logIndex: '0x8' }], [{ ...log, address: payer.address }],
        [{ ...log, data: word(tokens + 1n) }], [{ ...log, removed: true }], [event(18, observed.hash, payer.address, target)],
        [event(18, observed.hash, source.address, payer.address)]]) {
        state.receipt = { ...mined, logs };
        assert.equal((await status()).state, 'conflict');
    }
});

test('Sepolia accepts the exact EIP-7708 system log and requires finality to resolve a native conflict', async t => {
    const { node, intent, signed, state, observed, mined, posted } = await signedFixture(t, 'eth');
    state.spent = observed;
    const log = { ...event(18, signed.txid, intent.from, intent.target, '0xfffffffffffffffffffffffffffffffffffffffe'),
        data: word(BigInt(intent.units)) };
    state.receipt = { ...mined, logs: [log] };
    state.confirmed = 17;
    assert.equal((await node.status(intent, signed, true)).state, 'pending');
    state.confirmed = 18;
    assert.equal((await node.status(intent, signed)).state, 'confirmed');
    const recovered = await node.status(intent, signed, true);
    assert.equal(recovered.reconciledNativeLog, true);
    const priorBlockConflict = { ...recovered, state: 'conflict' as const, blockHash: hashes(17) };
    delete priorBlockConflict.reconciledNativeLog;
    assert.deepEqual(evmState(priorBlockConflict, recovered), priorBlockConflict);
    for (const logs of [[{ ...log, address: contract }], [{ ...log, data: word(1n) }], [log, log],
        [{ ...log, removed: true }], [{ ...log, transactionHash: incomingId }]]) {
        state.receipt = { ...mined, logs };
        assert.deepEqual(await node.status(intent, signed, true), { state: 'conflict' });
    }
    assert.deepEqual(posted(), []);
});

test('Sepolia detects a changed signature, intent, gas charge or canonical block without resubmission', async t => {
    const { state, observed, mined, status, intent, posted, mock, reply } = await signedFixture(t, 'token');
    state.receipt = mined;
    for (const change of [{ value: '0x1' }, { to: payer.address }, { nonce: '0x1' }, { input: '0x' }, { gas: '0x5208' },
        { chainId: '0x1' }, { r: '0x1' }, { maxFeePerGas: '0xd3' }, { hash: id('other tx') }]) {
        state.spent = { ...observed, ...change };
        assert.equal((await status()).state, 'conflict');
    }
    state.spent = observed;
    for (const change of [{ effectiveGasPrice: '0x6d' }, { gasUsed: '0xffffff' }, { blockHash: id('orphaned') }]) {
        state.receipt = { ...mined, ...change };
        assert.equal((await status()).state, 'conflict');
    }
    state.receipt = mined;
    mock.respond = call => call.method === 'eth_getBlockByNumber' && call.params[0] === '0x12'
        ? { ...obj(reply(call)), transactions: [id('reorg')] } : reply(call);
    assert.equal((await status()).state, 'conflict');
    intent.target = new Wallet(id('unapproved')).address;
    await assert.rejects(status());
    assert.deepEqual(posted(), []);
});

test('Sepolia only allows unknown when both lookups confirm absence and both nonces are unchanged', async t => {
    const { node, signed, status, posted, mock, reply, state, mined } = await signedFixture(t, 'eth');
    state.receipt = mined;
    await assert.rejects(status());
    state.receipt = null;
    mock.respond = call => call.method === 'eth_getTransactionByHash' ? new Response('', { status: 404 }) : reply(call);
    await assert.rejects(status());
    for (const pending of [true, false]) {
        mock.respond = call => call.method === 'eth_getTransactionCount' && (call.params[1] === 'pending') === pending
            ? '0x1' : reply(call);
        assert.deepEqual(await status(), { state: 'conflict' });
        await assert.rejects(node.broadcast(signed, Date.now() + 60_000));
    }
    assert.deepEqual(posted(), []);
});

test('Sepolia checks expiry immediately before submitting and never retries a lost or altered reply', async t => {
    const { node, signed, mock, reply, posted } = await signedFixture(t, 'eth');
    let now = Date.now();
    t.mock.method(Date, 'now', () => now);
    const expires = now + 1000;
    await assert.rejects(node.broadcast(signed, expires, async () => { throw new Error('authorization revoked'); }));
    assert.deepEqual(posted(), []);
    await assert.rejects(node.broadcast({ ...signed, txid: id('altered') }, expires));
    mock.respond = call => call.method === 'eth_chainId' ? '0x1' : reply(call);
    await assert.rejects(node.broadcast(signed, expires));
    mock.respond = call => {
        if (call.method === 'eth_getTransactionCount' && call.params[1] === 'pending') now = expires;
        return reply(call);
    };
    await assert.rejects(node.broadcast(signed, expires));
    assert.deepEqual(posted(), []);
    mock.respond = call => call.method === 'eth_sendRawTransaction' ? id('wrong hash') : reply(call);
    await assert.rejects(node.broadcast(signed, now + 1000), /广播结果/);
    assert.deepEqual(posted(), [signed.raw]);
    mock.respond = call => {
        if (call.method === 'eth_sendRawTransaction') throw new Error('sensitive error');
        return reply(call);
    };
    await assert.rejects(node.broadcast(signed, now + 1000), /广播结果/);
    assert.deepEqual(posted(), [signed.raw, signed.raw]);
});

test('Sepolia broadcasts only the bytes validated before asynchronous checks', async t => {
    const { node, signed, posted } = await signedFixture(t, 'eth');
    const expected = signed.raw;
    const sending = node.broadcast(signed, Date.now() + 60_000);
    signed.raw = '0xdeadbeef';
    signed.txid = id('tampered transaction');
    await sending;
    assert.deepEqual(posted(), [expected]);
});

test('mainnet ETH requires a matching chain, the official USDT balance check and twelve confirmations', async t => {
    const { node, context, mock, reply, state, calls, incoming } = fixture(t, 'ETH', true);
    await assert.rejects(node.inspect({ ...context, contract: null }));
    await assert.rejects(node.inspect({ ...context, minimum: 11 }));
    assert.equal(calls.length, 0);
    mock.respond = call => call.method === 'eth_chainId' ? '0xaa36a7' : reply(call);
    await assert.rejects(node.inspect(context), /网络/);
    mock.respond = reply;
    incoming.chainId = '0xaa36a7';
    await assert.rejects(node.inspect(context));
    incoming.chainId = '0x1';
    state.tokens = 1n;
    await assert.rejects(node.inspect(context), /USDT/);
    state.tokens = 0n;
    assert.equal((await node.inspect(context)).sourceWei, String(native));
});

test('only official mainnet USDT permits an empty transfer response and top-up needs its own authorization', async t => {
    const { node, context, mock, reply, posted, state } = fixture(t, 'USDT', true);
    assert.equal((await node.inspect(context)).gasLimit, 60002);
    await assert.rejects(node.inspect({ ...context, contract }));
    mock.respond = call => call.method === 'eth_call' && String(obj(call.params[0]).data).startsWith('0xa9059cbb')
        ? word(0n) : reply(call);
    await assert.rejects(node.inspect(context), /模拟/);
    mock.respond = reply;
    activateMainnet(context.scope, { auto: false, fund: false, delegate: false });
    await assert.rejects(node.inspect(context), /授权/);
    state.wei = native;
    assert.equal((await node.inspect(context)).tokenUnits, String(tokens));
    assert.deepEqual(posted(), []);
});

for (const step of ['eth', 'fund', 'token', 'refund'] as const) {
    test('mainnet ' + step + ' binds broadcast to an authorized intent, then reconciles read-only after revocation', async t => {
        const { node, signed, state, status, posted, observed, mined, intent } = await signedFixture(t, step, true);
        const expires = Date.now() + 60_000;
        const approved = async () => {};
        await assert.rejects(node.broadcast(signed, expires));
        await assert.rejects(node.broadcast(signed, expires, approved, { ...intent, units: '1' }));
        await assert.rejects(node.broadcast(signed, expires, async () => clearMainnet(), intent));
        await assert.rejects(node.broadcast(signed, expires, approved, intent));
        assert.deepEqual(posted(), []);
        activateMainnet(intent.scope, { auto: false, fund: step === 'fund', delegate: false });
        await node.broadcast(signed, expires, approved, intent);
        clearMainnet();
        state.spent = observed;
        state.receipt = mined;
        assert.equal((await status()).state, 'pending');
        state.latest = 29;
        assert.equal((await status()).state, 'confirmed');
        if (step === 'token') {
            mined.logs[0]!.address = contract;
            assert.equal((await status()).state, 'conflict');
        }
        assert.deepEqual(posted(), [signed.raw]);
    });
}
