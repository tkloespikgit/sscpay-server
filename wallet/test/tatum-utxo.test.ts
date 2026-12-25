import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { test, type TestContext } from 'node:test';
import { Address, NETWORK, OutScript, RawTx, TEST_NETWORK, Transaction } from '@scure/btc-signer';
import { encryptBackup } from '../src/core/backup.js';
import { observeBalances } from '../src/core/balances.js';
import { derivePublicAddress } from '../src/core/hd.js';
import { activateMainnet, clearMainnet, networkGenesis } from '../src/core/mainnet.js';
import { ManualSweeps } from '../src/core/manual-sweeps.js';
import { networkPreset } from '../src/core/network-presets.js';
import { walletCredentials } from '../src/core/node-credentials.js';
import { profileRequest } from '../src/core/profile.js';
import { signRequest } from '../src/core/sign-request.js';
import { SyncStore } from '../src/core/sync-store.js';
import { type SecretStorage, WalletSync } from '../src/core/sync.js';
import { newDraft } from '../src/core/wallet.js';

const tip = 'b'.repeat(64);
const password = 'temporary fixture only';
const apiKey = 'fixture-wallet-key';

function digest(bytes: Buffer) {
    const first = createHash('sha256').update(bytes).digest();
    return createHash('sha256').update(first).digest();
}

// A synthetic two-transaction Core merkleblock. Only the second leaf matches.
function block(tx: Transaction) {
    const pair = Buffer.concat([Buffer.alloc(32, 5), Buffer.from(tx.id, 'hex').reverse()]);
    const header = Buffer.alloc(80);
    digest(pair).copy(header, 36);
    const proof = Buffer.concat([header, Buffer.from([2, 0, 0, 0, 2]), pair, Buffer.from([1, 5])]);
    return { hash: digest(header).reverse().toString('hex'), proof: proof.toString('hex'), tx };
}

async function fixture(t: TestContext, asset: 'BTC' | 'LTC', environment: 'testnet' | 'mainnet') {
    const setup = { environment, name: 'Tatum integration', passphrase: '' };
    const wallet = newDraft(setup);
    const branch = wallet.branches.find(b => b.asset === asset)!;
    const target = newDraft(setup).branches.find(b => b.asset === asset)!.addresses[0]!;
    const network = branch.network;
    const genesisHash = networkGenesis[network as keyof typeof networkGenesis];
    const nodeUrl = networkPreset(network)!.tatumUrl!;
    const store = new SyncStore(':memory:');
    t.after(() => { clearMainnet(); store.close(); });
    const vault = new Map<string, string>();
    const secrets: SecretStorage = {
        async available() { return true; },
        async seal(data) {
            const id = 'sealed-' + vault.size;
            vault.set(id, data);
            return Buffer.from(id);
        },
        async unseal(data) { return vault.get(data.toString())!; },
    };
    const backend = t.mock.fn(async () => assert.fail('independent sweep contacted a platform'));
    const sync = new WalletSync(store, secrets, async () => undefined, backend);
    t.after(() => assert.equal(backend.mock.callCount(), 0));
    const params = environment === 'testnet' ? TEST_NETWORK : asset === 'BTC' ? NETWORK : { ...NETWORK, pubKeyHash: 0x30 };
    const address = derivePublicAddress(branch, 2);
    const script = OutScript.encode(Address(params).decode(address));
    const scriptHex = Buffer.from(script).toString('hex');
    const funding = block(Transaction.fromRaw(RawTx.encode({
        version: 2, segwitFlag: false, witnesses: undefined, lockTime: 0,
        inputs: [{ txid: Buffer.alloc(32, 9), index: 0, finalScriptSig: Uint8Array.of(1), sequence: 0xffffffff }],
        outputs: [{ amount: 100001n, script }],
    })));
    const txid = funding.tx.id;
    const state = {
        amount: 0.00100001, rate: 0.00002001, script: scriptHex, proof: funding.proof, depth: 51,
        tip, sent: [] as string[], stage: 'missing', spent: false, timeout: false, corruptId: false, forbidden: false,
        limitRead: false, limitSend: false, excess: false,
    };
    const query = '?chain=' + network + '&address=' + address;
    const balance = { balance: '100001', incoming: '100001', outgoing: '0', incomingPending: '0', outgoingPending: '0' };
    const index = new Map<string, unknown>([
        ['/v4/data/blockchains/block/hash?chain=' + network + '&blockNumber=0', { hash: genesisHash }],
        ['/v4/data/blockchains/balance' + query, balance],
        ['/v4/data/utxos' + query + '&totalValue=0.00100001', [
            { chain: network, address, txHash: txid, index: 0, value: 0.00100001, valueAsString: '0.00100001' },
        ]],
        ['/v4/data/blockchains/utxo/info?chain=' + network + '&hash=' + txid + '&index=0',
            { hash: txid, index: 0, script: scriptHex, address, height: 50, value: 100001 }],
    ]);
    let transfer: ReturnType<typeof block> | undefined;
    const calls: string[] = [];
    t.mock.method(globalThis, 'fetch', async (url: string, options: RequestInit) => {
        assert.equal(new Headers(options.headers).get('x-api-key'), apiKey);
        assert.equal(options.redirect, 'error');
        assert.equal(options.credentials, 'omit');
        assert.ok(options.signal);
        assert.ok(!url.includes(apiKey) && !url.includes(wallet.summary.id));
        if (url.startsWith('https://api.tatum.io/')) {
            const path = url.slice('https://api.tatum.io'.length);
            assert.ok(!options.body && index.has(path), path);
            calls.push(path);
            if (state.forbidden && path.includes('/utxo/info?')) return new Response(null, { status: 403 });
            if (state.excess && path.includes('/utxos?')) return Response.json(Array(21).fill({}));
            return Response.json(index.get(path));
        }
        assert.equal(url, nodeUrl + '/');
        assert.equal(options.method, 'POST');
        const { method, id, params, jsonrpc } = JSON.parse(String(options.body));
        assert.equal(jsonrpc, '2.0');
        calls.push(method);
        const ok = (result: unknown) => Response.json({ id: state.corruptId ? id + 1 : id, jsonrpc, result });
        switch (method) {
            case 'getblockhash':
                if (params[0] === 0) return ok(genesisHash);
                if (params[0] === 50) return ok(funding.hash);
                if (params[0] === 75) return ok(transfer!.hash);
                break;
            case 'getbestblockhash': return ok(tip);
            case 'getblockheader':
                if (transfer && params[0] === transfer.hash) {
                    return ok({ hash: transfer.hash, height: 75, time: Math.floor(Date.now() / 1000) - 600 });
                }
                assert.deepEqual(params, [tip, true]);
                return ok({ hash: tip, height: 100, time: Math.floor(Date.now() / 1000) });
            case 'getrawtransaction':
                if (params[0] === txid) {
                    if (!params[1]) {
                        assert.deepEqual(params, [txid, false, funding.hash]);
                        return ok(funding.tx.hex);
                    }
                    return ok({ txid, hex: funding.tx.hex, blockhash: funding.hash, confirmations: 51 });
                }
                assert.deepEqual(params, [transfer!.tx.id, true]);
                if (state.stage === 'error') return new Response(null, { status: 404 });
                if (state.stage === 'indexing') return Response.json({ id, error: { code: -5,
                    message: 'Blockchain transactions are still in the process of being indexed' }, result: null });
                if (state.stage === 'missing') return Response.json({ id, error: { code: -5,
                    message: 'No such mempool or blockchain transaction. Use gettransaction for wallet transactions.' },
                result: null }, { status: environment === 'mainnet' ? 500 : 200 });
                return ok({ txid: transfer!.tx.id, hex: state.stage === 'corrupt' ? 'deadbeef' : transfer!.tx.hex,
                    ...(['confirmed', 'stale'].includes(state.stage) ?
                        { blockhash: transfer!.hash, confirmations: state.stage === 'stale' ? 27 : 26 } : {}) });
            case 'gettxoutproof':
                if (params[1] === funding.hash) {
                    assert.deepEqual(params[0], [txid]);
                    return ok(state.proof);
                }
                assert.deepEqual(params, [[transfer!.tx.id], transfer!.hash]);
                return ok(transfer!.proof);
            case 'estimatesmartfee':
                assert.deepEqual(params, [6]);
                if (state.limitRead) {
                    state.limitRead = false;
                    return new Response(null, { status: 429, headers: { 'retry-after': '0' } });
                }
                return ok({ feerate: state.rate, blocks: 6 });
            case 'gettxout':
                assert.deepEqual(params, [txid, 0, true]);
                return ok(state.spent ? null : { coinbase: false, bestblock: state.tip, value: state.amount,
                    confirmations: state.depth, scriptPubKey: { hex: state.script } });
            case 'sendrawtransaction':
                state.sent.push(params[0]);
                transfer = block(Transaction.fromRaw(Buffer.from(params[0], 'hex')));
                if (state.timeout) throw new Error('lost broadcast response');
                if (state.limitSend) return new Response(null, { status: 429, headers: { 'retry-after': '0' } });
                return ok(transfer.tx.id);
        }
        assert.fail('unexpected RPC ' + method);
    });
    const saved = await sync.execute(wallet, { kind: 'saveNetwork', network, nodeUrl, apiKey });
    assert.deepEqual(saved, { kind: 'networkSettings', nodes: { [network]: nodeUrl } });
    const scan = () => sync.execute(wallet, { kind: 'scanLocal', fingerprint: branch.fingerprint, first: 2,
        last: 2, nodeUrl, contractAddress: '' });
    const paired = () => observeBalances({ network, asset, nodeUrl, genesisHash, contractAddress: '',
        evidence: { [address]: [{ tx_hash: txid, position: 'vout:0', units: '100001' }] } },
    [address], undefined, walletCredentials(store, secrets, wallet.summary.id));
    const fee = () => profileRequest(wallet, undefined, { kind: 'feeSnapshot', nodeUrl, network }, sync.profile, () => true);
    return { wallet, sync, state, balance, scan, paired, fee, nodeUrl, store, secrets, target, calls };
}

for (const asset of ['BTC', 'LTC'] as const) for (const environment of ['testnet', 'mainnet'] as const) {
    test(asset + ' ' + environment + ' Tatum covers address scans, paired receipts, fees, signing and confirmation', async t => {
        const { wallet, sync, state, scan, paired, fee, nodeUrl, store, secrets, target } = await fixture(t, asset, environment);
        const data = await scan();
        assert.ok(data.kind === 'addresses');
        const { rows, scope } = data.data;
        const item = rows[0]!.item;
        assert.equal(item.status, 'confirmed');
        assert.equal(item.evidence[0]!.units, '100001');
        assert.equal((await paired())[0]!.units, '100001');
        assert.deepEqual(await fee(), { kind: 'feeSnapshot', data: { rate: '3' } });
        const backup = await encryptBackup(wallet.payload, password);
        const service = new ManualSweeps(store, secrets, sync, async () => true, signRequest);
        const plan = () => service.execute(wallet, backup, { kind: 'planSweep', id: scope.id, nodeUrl, target,
            refs: [item.ref], maxRate: '9', maxFee: '5000' });
        if (environment === 'mainnet') {
            await assert.rejects(plan(), /主网/);
            activateMainnet(scope, { auto: false, fund: false, delegate: false });
        }
        const preview = await plan();
        assert.ok(preview.kind === 'sweepPreview');
        assert.equal(preview.plan.total, '100001');
        assert.equal(state.sent.length, 0);
        const id = preview.plan.id;
        state.timeout = asset === 'LTC' && environment === 'mainnet';
        state.limitSend = asset === 'LTC' && environment === 'testnet';
        const result = await service.execute(wallet, backup, { kind: 'confirmSweep', id, password, target, passphrase: '' });
        assert.ok(result.kind === 'sweepRecords');
        assert.equal(result.records[0]!.state, state.timeout || state.limitSend ? 'unknown' : 'pending');
        assert.equal(state.sent.length, 1);
        const wire = Transaction.fromRaw(Buffer.from(state.sent[0]!, 'hex'));
        assert.equal(wire.id, result.records[0]!.txid);
        assert.equal(wire.getOutput(0).amount, BigInt(preview.plan.output));
        assert.ok(!JSON.stringify([data, preview, result]).includes(apiKey));
        const check = async () => {
            const status = await service.execute(wallet, backup, { kind: 'checkSweep', id, nodeUrl });
            assert.ok(status.kind === 'sweepRecords');
            return status.records[0]!.state;
        };
        for (const stage of ['error', 'indexing']) {
            state.stage = stage;
            await assert.rejects(check());
        }
        state.stage = 'missing';
        if (state.timeout || state.limitSend) assert.equal(await check(), 'unknown');
        state.spent = true;
        await assert.rejects(check(), /部分输入已占用/);
        state.stage = 'pending';
        assert.equal(await check(), 'pending');
        for (const stage of ['corrupt', 'stale']) {
            state.stage = stage;
            await assert.rejects(check());
        }
        state.stage = 'confirmed';
        assert.equal(await check(), 'confirmed');
        assert.equal(state.sent.length, 1);
    });
}

test('Tatum stops on inconsistent index, proof, mempool, response id, fee or Core output without broadcasting', async t => {
    const { state, balance, paired, scan, fee, calls } = await fixture(t, 'BTC', 'testnet');
    const original = { ...state };
    for (const change of [{ amount: 0.001 }, { proof: 'abab' }, { script: '00' }, { depth: 49 },
        { tip: 'c'.repeat(64) }, { corruptId: true }, { spent: true }]) {
        Object.assign(state, original, change);
        await assert.rejects(scan());
        await assert.rejects(paired());
    }
    Object.assign(state, original);
    state.excess = true;
    const oversized = await scan();
    assert.ok(oversized.kind === 'addresses');
    assert.equal(oversized.data.rows[0]!.item.status, 'unsupported');
    state.excess = false;
    state.limitRead = true;
    assert.deepEqual(await fee(), { kind: 'feeSnapshot', data: { rate: '3' } });
    assert.equal(calls.filter(method => method === 'estimatesmartfee').length, 2);
    state.forbidden = true;
    await assert.rejects(scan(), /可能已花费/);
    state.forbidden = false;
    balance.incomingPending = '1';
    balance.incoming = '100002';
    const pending = await scan();
    assert.ok(pending.kind === 'addresses');
    assert.equal(pending.data.rows[0]!.item.status, 'pending');
    await assert.rejects(paired());
    for (const bad of [0, -1, 0.000000001, 999]) {
        state.rate = bad;
        await assert.rejects(fee());
    }
    assert.equal(calls.includes('sendrawtransaction'), false);
});
