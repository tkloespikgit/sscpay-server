// After npm run build: node test/sponsor-chain.local.mjs /path/to/soljson.js /path/to/anvil
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { randomBytes } from 'node:crypto';
import { once } from 'node:events';
import { existsSync, mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import test from 'node:test';
import { setTimeout as delay } from 'node:timers/promises';
import {
    ContractFactory, getBytes, hashAuthorization, HDNodeWallet, IpcSocketProvider, isError, keccak256, parseEther,
    toQuantity, Transaction, Wallet,
} from 'ethers';
import { compile, source } from '../scripts/compile-sponsor.mjs';
import { encryptBackup } from '../dist/src/core/backup.js';
import { EthereumNode } from '../dist/src/core/evm-node.js';
import { revokeAuthorization, revokeGrant, signRevoke, verifyRevokeBatch } from '../dist/src/core/evm-revoke-sign.js';
import { signEvm } from '../dist/src/core/evm-sign.js';
import { sponsorCodeHash, sponsorRuntime } from '../dist/src/core/evm-sponsor-code.js';
import { signSponsored, verifySponsored } from '../dist/src/core/evm-sponsor.js';
import { feePath } from '../dist/src/core/hd.js';
import { localSource } from '../dist/src/core/local-source.js';
import { hash } from '../dist/src/core/sync-protocol.js';
import { newDraft } from '../dist/src/core/wallet.js';

const mock = `// SPDX-License-Identifier: UNLICENSED
pragma solidity ^0.8.20;
contract Token {
    uint8 public constant decimals = 6;
    mapping(address => uint256) public balanceOf;
    event Transfer(address indexed from, address indexed to, uint256 amount);
    uint256 private mode;
    function setMode(uint256 value) external { mode = value; }
    function credit(address to, uint256 amount) external {
        balanceOf[to] += amount;
        emit Transfer(address(0), to, amount);
    }
    function transfer(address to, uint256 amount) external returns (bool) {
        if (mode == 1) return false;
        if (mode == 2) return true;
        balanceOf[msg.sender] -= amount;
        balanceOf[to] += amount;
        emit Transfer(msg.sender, to, amount);
        if (mode == 3) assembly { return(0, 0) }
        return true;
    }
}`;

// Always start an empty, private chain. No user-supplied URL, environment, config or existing wallet.
async function isolatedChain(t, binary) {
    const dir = mkdtempSync(join(tmpdir(), 'sscpay-7702-'));
    const socket = join(dir, 'chain.ipc');
    const child = spawn(resolve(binary), [
        '--host', '127.0.0.1', '--port', '0', '--ipc', socket, '--chain-id', '11155111',
        '--hardfork', 'prague', '--silent', '--accounts', '0',
    ], { cwd: dir, env: { HOME: dir }, stdio: 'ignore' });
    let rpc;
    let failed;
    child.on('error', error => { failed = error; });
    t.after(async () => {
        rpc?.destroy();
        if (child.pid && child.exitCode === null && !child.signalCode) {
            const ended = once(child, 'exit');
            child.kill();
            const timeout = setTimeout(() => child.kill('SIGKILL'), 2000);
            await ended;
            clearTimeout(timeout);
        }
        rmSync(dir, { recursive: true, force: true });
    });
    for (let i = 0; !existsSync(socket); i++) {
        if (failed) throw failed;
        assert.ok(child.exitCode === null && !child.signalCode && i < 200, 'Unable to start local Anvil IPC');
        await delay(25);
    }
    rpc = new IpcSocketProvider(socket, 11155111, { cacheTimeout: -1 });
    assert.equal(await rpc.send('eth_chainId', []), toQuantity(11155111));
    assert.deepEqual(await rpc.send('eth_accounts', []), []);
    assert.equal(await rpc.getBlockNumber(), 0);
    return rpc;
}

test('local Prague chain checks zero-ETH sweeps, invalid calls, batch revocations and selective authorization skips',
    { timeout: 30000 }, async t => {
    const [soljson, binary] = process.argv.slice(2);
    assert.ok(soljson && binary, 'Provide local paths to soljson.js and anvil');
    const contracts = compile(soljson, { 'RestrictedSweep.sol': { content: source }, 'Token.sol': { content: mock } });
    const implementation = contracts['RestrictedSweep.sol'].RestrictedSweep;
    assert.equal('0x' + implementation.evm.deployedBytecode.object, sponsorRuntime);
    const rpc = await isolatedChain(t, binary);
    // Only replace HTTP transport. The wallet receives unmodified JSON-RPC results from this private IPC socket.
    const endpoint = 'http://127.0.0.1:1/';
    let beforeBroadcast;
    t.mock.method(globalThis, 'fetch', async (url, options) => {
        assert.equal(url, endpoint);
        assert.equal(options.method, 'POST');
        const { id, method, params } = JSON.parse(options.body);
        try {
            if (method === 'eth_sendRawTransaction' && beforeBroadcast) {
                const run = beforeBroadcast;
                beforeBroadcast = undefined;
                await run();
            }
            const result = await rpc.send(method, params);
            return Response.json({ id, result, jsonrpc: '2.0' });
        } catch (error) {
            t.diagnostic(method + ' failed on Anvil: ' + (error.info?.error?.message || error.shortMessage || error.code));
            throw error;
        }
    });
    const node = new EthereumNode(endpoint, t.signal);
    const finalize = () => rpc.send('anvil_mine', ['0x50', '0x0']);
    const mined = async txid => {
        for (let attempts = 0; attempts < 100; attempts++) {
            const receipt = await rpc.getTransactionReceipt(txid);
            if (receipt) return receipt;
            await delay(20);
        }
        assert.fail('Anvil did not mine the transaction');
    };
    const deployer = Wallet.createRandom().connect(rpc);
    const password = 'isolated chain only';
    const wallet = newDraft({ name: 'Prague', environment: 'testnet', passphrase: '' });
    const walletId = wallet.summary.id;
    const backup = await encryptBackup(wallet.payload, password);
    const branch = wallet.branches[3];
    const payer = HDNodeWallet.fromPhrase(wallet.payload.phrase, '', feePath('testnet', 'ETH'));
    const account = index => HDNodeWallet.fromPhrase(wallet.payload.phrase, '', branch.path + '/' + index);
    const order = account(2);
    const target = Wallet.createRandom().address;
    for (const { address } of [deployer, payer]) await rpc.send('anvil_setBalance', [address, toQuantity(parseEther('1'))]);
    const deploy = async artifact => {
        const factory = new ContractFactory(artifact.abi, '0x' + artifact.evm.bytecode.object, deployer);
        const contract = await factory.deploy();
        await contract.waitForDeployment();
        return contract;
    };
    const code = await deploy(implementation);
    const delegate = await code.getAddress();
    assert.equal(keccak256(await rpc.getCode(delegate)), sponsorCodeHash);
    const token = await deploy(contracts['Token.sol'].Token);
    const contract = await token.getAddress();
    const scope = localSource(wallet, { kind: 'scanLocal', fingerprint: branch.fingerprint, first: 2, last: 11,
        nodeUrl: endpoint, contractAddress: contract });
    const key = randomBytes(32);
    const { sealed } = await revokeGrant({ kind: 'revokeGrant', scope, walletId, key: Buffer.from(key),
        password, passphrase: '', backup: Buffer.from(backup) });
    t.after(() => { key.fill(0); sealed.fill(0); backup.fill(0); });
    const amount = 9_007_199_254_740_993n;
    const credit = async (index = 2) => (await token.credit(account(index).address, amount)).wait();
    const make = async (receipt, units = amount, inspect = false, index = 2, previousSweep) => {
        const owner = account(index);
        const event = { tx_hash: receipt.hash.slice(2), position: 'log:' + receipt.logs[0].index, units: String(units) };
        const context = {
            ...(previousSweep ? { previousSweep } : {}),
            scope, item: { ref: hash('item:' + receipt.hash), request_ref: hash('request:' + receipt.hash), index,
                version: 1, address: owner.address, evidence: [event], credited: false, review: false, status: 'confirmed' },
            proofs: [{ tx_hash: event.tx_hash, position: event.position, height: receipt.blockNumber, block_hash: receipt.blockHash }],
            minimum: 5, contract, target, refund: false, feeAddress: payer.address,
            sponsor: { delegate, deadline: Math.floor(Date.now() / 1000) + 600 },
        };
        // Negative contract checks below require deliberately signing calls the wallet would refuse to simulate.
        const snapshot = inspect ? await node.inspect(context) : {
            gasLimit: 250000, maxFeePerGas: '4000000000', maxPriorityFeePerGas: '1000000000',
            feeNonce: await rpc.getTransactionCount(payer.address), sourceNonce: await rpc.getTransactionCount(owner.address),
            tokenUnits: String(units), feeWei: String(await rpc.getBalance(payer.address)), sourceWei: '0',
        };
        const intent = {
            ...context, snapshot, step: 'token', from: payer.address, nonce: snapshot.feeNonce, gasLimit: snapshot.gasLimit,
            maxFeePerGas: snapshot.maxFeePerGas, maxPriorityFeePerGas: snapshot.maxPriorityFeePerGas,
            units: String(units), maxCost: '2000000000000000', maxFunding: '0', funded: '0', spent: '0',
        };
        const ownerKey = getBytes(owner.privateKey);
        const feeKey = getBytes(payer.privateKey);
        try {
            const { revokeSignature: signature, ...signed } = inspect
                ? await signEvm({ kind: 'evm', intent, password, passphrase: '', backup: Buffer.from(backup), expires: Date.now() + 60000 })
                : { ...signSponsored(intent, ownerKey, feeKey), revokeSignature: revokeAuthorization(intent, ownerKey) };
            verifySponsored(intent, signed);
            return { intent, signed, inspect, data: Transaction.from(signed.raw).data,
                item: { id: hash('sweep:' + signed.txid), intent, signed, signature } };
        } finally {
            ownerKey.fill(0);
            feeKey.fill(0);
        }
    };
    const execute = async ({ intent, signed, inspect }, status) => {
        const before = await rpc.getBalance(payer.address);
        if (inspect) {
            let approved = false;
            await node.broadcast(signed, Date.now() + 60000, async () => { approved = true; }, intent);
            assert.ok(approved);
        } else {
            assert.equal(await rpc.send('eth_sendRawTransaction', [signed.raw]), signed.txid);
        }
        const receipt = await mined(signed.txid);
        assert.equal(receipt.type, 4);
        assert.equal(receipt.status, status);
        assert.equal(receipt.from, payer.address);
        assert.equal(receipt.to, intent.item.address);
        assert.ok(receipt.fee > 0n);
        assert.equal(await rpc.getBalance(payer.address), before - receipt.fee);
        assert.equal(await rpc.getBalance(intent.item.address), 0n);
        assert.equal(await rpc.getBalance(target), 0n);
        assert.equal(await rpc.getCode(intent.item.address), '0xef0100' + delegate.slice(2).toLowerCase());
        assert.equal((await node.status(intent, signed)).state, 'pending');
        await finalize();
        assert.deepEqual(await node.status(intent, signed), {
            state: status === 1 ? 'confirmed' : 'failed', fee: String(receipt.fee),
            height: receipt.blockNumber, blockHash: receipt.blockHash, confirmations: 81,
        });
    };
    const initial = await credit();
    await finalize();
    const first = await make(initial, amount, true);
    assert.equal(first.intent.snapshot.sourceWei, '0');
    assert.equal(first.intent.snapshot.tokenUnits, String(amount));
    assert.equal(await rpc.getBalance(order.address), 0n);
    assert.equal(await token.balanceOf(order.address), amount);
    await execute(first, 1);
    assert.equal(await token.balanceOf(order.address), 0n);
    assert.equal(await token.balanceOf(target), amount);
    assert.equal(await rpc.getTransactionCount(order.address), 1);

    // Restore the same token balance so a replay fails on the consumed nonce, not the balance check.
    const deposit = await credit();
    const second = await make(deposit);
    const call = (data, overrides = {}) => rpc.call({ from: payer.address, to: order.address, data, ...overrides });
    const denied = (data, overrides) => assert.rejects(call(data, overrides), error => isError(error, 'CALL_EXCEPTION'));
    assert.equal(await call(second.data), '0x');
    await denied(first.data);
    await denied(second.data, { from: deployer.address });
    await denied(second.data, { value: 1n });
    await denied((await make(deposit, amount - 1n)).data);
    const args = [...code.interface.decodeFunctionData('sweep', second.data)];
    args[1] = deployer.address;
    await denied(code.interface.encodeFunctionData('sweep', args));
    await denied(token.interface.encodeFunctionData('transfer', [deployer.address, amount]));
    await (await token.setMode(1)).wait();
    await execute(second, 0);
    assert.equal(await rpc.getTransactionCount(order.address), 2);
    assert.equal(await token.balanceOf(order.address), amount);
    const third = await make(deposit);
    await (await token.setMode(2)).wait();
    await denied(third.data);
    await (await token.setMode(3)).wait();
    await execute(third, 1);
    assert.equal(await token.balanceOf(target), amount * 2n);

    const pay = async (index, success = true) => {
        const receipt = await credit(index);
        await finalize();
        const payment = await make(receipt, amount, success, index);
        await execute(payment, Number(success));
        return payment.item;
    };
    await (await token.setMode(1)).wait();
    const reverted = await pay(3, false);
    await (await token.setMode(0)).wait();
    const fourth = await pay(4);
    const fifth = await pay(5);
    const sixth = await pay(6);
    const expired = await make(await credit());
    await rpc.send('evm_increaseTime', [901]);
    await rpc.send('evm_mine', []);
    await denied(expired.data);
    assert.equal(await token.balanceOf(order.address), amount);

    // Advance the wallet clock to the simulated block time. A sweep deadline cannot prevent later cleanup.
    const clock = Date.now;
    const offset = (await rpc.getBlock('latest')).timestamp * 1000 - clock();
    t.mock.method(Date, 'now', () => clock() + offset);
    const revoke = async (items, race) => {
        const { plan, cleared } = await node.inspectRevoke(items);
        assert.ok(plan);
        assert.equal(plan.items.length, items.length);
        assert.deepEqual(cleared, []);
        const request = { kind: 'revokeSign', scope, walletId, sealed, plan, expires: Date.now() + 60000 };
        await assert.rejects(signRevoke({ ...request, key: Buffer.from(key), expires: Date.now() - 1 }));
        const signed = await signRevoke({ ...request, key: Buffer.from(key) });
        const batch = { plan, signed };
        verifyRevokeBatch(batch);
        const tx = Transaction.from(signed.raw);
        assert.equal(tx.value, 0n);
        assert.equal(tx.data, '0x');
        assert.equal(tx.from, payer.address);
        assert.equal(tx.to, payer.address);
        assert.equal(tx.authorizationList.length, items.length);
        assert.equal((await node.revokeStatus(batch)).status.state, 'unknown');
        const before = await rpc.getBalance(payer.address);
        await node.broadcastRevoke(batch, () => { beforeBroadcast = race; });
        const receipt = await mined(signed.txid);
        assert.equal((await node.revokeStatus(batch)).status.state, 'pending');
        assert.equal(receipt.status, 1);
        assert.equal(await rpc.getBalance(payer.address), before - receipt.fee);
        await finalize();
        const result = await node.revokeStatus(batch);
        assert.equal(result.status.state, 'confirmed');
        assert.equal(result.status.fee, String(receipt.fee));
        return result.cleared;
    };
    const all = [third.item, reverted, fourth];
    const ids = all.map(item => item.id);
    assert.deepEqual(await revoke(all), ids);
    assert.deepEqual(await node.inspectRevoke(all), { plan: null, cleared: ids });
    for (const { intent, signed } of all) {
        assert.equal(await rpc.getCode(intent.item.address), '0x');
        assert.equal(await rpc.getTransactionCount(intent.item.address), intent.snapshot.sourceNonce + 2);
        assert.equal((await node.status(intent, signed)).state, intent === reverted.intent ? 'failed' : 'confirmed');
    }
    assert.equal(await token.balanceOf(order.address), amount);
    assert.equal(await token.balanceOf(reverted.intent.item.address), amount);

    // Rediscover a second payment to a cleared order, anchored to its original sponsored debit.
    const prior = await mined(fourth.signed.txid);
    const previousSweep = {
        txid: prior.hash, height: prior.blockNumber, blockHash: prior.blockHash,
        startHeight: fourth.intent.proofs[0].height,
        consumed: fourth.intent.proofs.map(proof => proof.tx_hash + ':' + proof.position),
    };
    const reused = fourth.intent.item.address;
    const incoming = await credit(4);
    await finalize();
    assert.deepEqual(await node.discover([reused], false, contract, 5, [previousSweep]), [[{
        tx_hash: incoming.hash.slice(2), position: 'log:' + incoming.logs[0].index,
        height: incoming.blockNumber, block_hash: incoming.blockHash, units: String(amount),
    }]]);
    const repeat = await make(incoming, amount, true, 4, previousSweep);
    assert.equal(repeat.intent.item.address, reused);
    assert.equal(repeat.intent.snapshot.sourceNonce, 2);
    assert.equal(Transaction.from(repeat.signed.raw).authorizationList[0].nonce, 2n);
    const held = await token.balanceOf(target);
    await execute(repeat, 1);
    assert.equal(await rpc.getTransactionCount(reused), 3);
    assert.equal(await token.balanceOf(reused), 0n);
    assert.equal(await token.balanceOf(target), held + amount);
    assert.deepEqual(await revoke([repeat.item]), [repeat.item.id]);
    assert.equal(await rpc.getTransactionCount(reused), 4);
    assert.equal(await rpc.getCode(reused), '0x');
    assert.equal((await node.status(repeat.intent, repeat.signed)).state, 'confirmed');
    assert.equal((await node.status(fourth.intent, fourth.signed)).state, 'confirmed');

    // A competing authorization mines after the final checks and before the batch reaches the chain.
    // The stale tuple is skipped. Its successful outer receipt must not clear that address locally.
    const race = async () => {
        const auth = { chainId: 11155111n, address: delegate, nonce: BigInt(sixth.intent.snapshot.sourceNonce) + 1n };
        const signature = account(6).signingKey.sign(hashAuthorization(auth));
        const competing = await deployer.sendTransaction({ type: 4, to: deployer.address, gasLimit: 46000,
            authorizationList: [{ ...auth, signature }] });
        assert.equal((await competing.wait()).status, 1);
    };
    assert.deepEqual(await revoke([fifth, sixth], race), [fifth.id]);
    assert.equal(await rpc.getCode(fifth.intent.item.address), '0x');
    assert.equal(await rpc.getCode(sixth.intent.item.address), '0xef0100' + delegate.slice(2).toLowerCase());
    assert.deepEqual(await node.inspectRevoke([fifth, sixth]), { plan: null, cleared: [fifth.id], conflicts: [sixth.id] });
});
