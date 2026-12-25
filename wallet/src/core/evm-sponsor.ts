import {
    computeAddress, getAddress, hashAuthorization, Interface, keccak256, recoverAddress, Signature, SigningKey,
    Transaction, TypedDataEncoder, verifyAuthorization,
} from 'ethers';
import { evmChainId, sepoliaChainId } from './evm-network.js';
import { sponsorLifetime, tokenGasAllowed, type EvmIntent, type EvmSigned } from './evm.js';
import { fields } from './sync-protocol.js';
import { InputError } from './wallet.js';

const abi = new Interface(['function sweep(address token,address target,uint256 amount,uint256 nonce,uint256 deadline,uint8 v,bytes32 r,bytes32 s)']);
const types = {
    Sweep: [
        { name: 'executor', type: 'address' }, { name: 'token', type: 'address' }, { name: 'target', type: 'address' },
        { name: 'amount', type: 'uint256' }, { name: 'nonce', type: 'uint256' }, { name: 'deadline', type: 'uint256' },
    ],
};
interface Sweep {
    source: string;
    executor: string;
    token: string;
    target: string;
    amount: bigint;
    nonce: bigint;
    deadline: bigint;
}

function check(ok: unknown): asserts ok {
    if (!ok) throw new InputError('Sepolia 代付交易与授权不符。');
}

function guarded<T>(operation: () => T): T {
    try {
        return operation();
    } catch (error) {
        if (error instanceof InputError) throw error;
        throw new InputError('无法核实 Sepolia 代付签名。');
    }
}

function digest({ source, ...order }: Sweep): string {
    return TypedDataEncoder.hash({
        name: 'RestrictedSweep', version: '1', chainId: sepoliaChainId, verifyingContract: source,
    }, types, order);
}

function calldata({ token, target, amount, nonce, deadline }: Sweep, { v, r, s }: Signature): string {
    return abi.encodeFunctionData('sweep', [token, target, amount, nonce, deadline, v, r, s]);
}

function validate(order: Sweep, delegate: string): void {
    const parties = [order.source, order.executor, order.token, order.target, delegate];
    check(parties.every(value => getAddress(value) === value && BigInt(value) > 65535n) && new Set(parties).size === parties.length);
    check(order.amount > 0n && order.amount < 1n << 256n && order.nonce >= 0n && order.nonce <= BigInt(Number.MAX_SAFE_INTEGER) &&
        order.deadline > 0n && order.deadline <= BigInt(Number.MAX_SAFE_INTEGER));
}

// Wallet ownership, order proofs and the local budget are checked in evm-sign before key derivation.
function approved(intent: EvmIntent): Sweep {
    const { sponsor, item, from, target, contract, snapshot, gasLimit, maxFeePerGas, maxPriorityFeePerGas } = intent;
    check(sponsor && evmChainId(intent) === sepoliaChainId && contract && intent.step === 'token' && intent.refund === false);
    fields(sponsor, ['delegate', 'deadline']);
    check(from === intent.feeAddress && Number.isSafeInteger(snapshot.sourceNonce) && Number.isSafeInteger(sponsor.deadline) &&
        Number.isSafeInteger(intent.nonce) && intent.nonce >= 0 && intent.nonce === snapshot.feeNonce);
    check(intent.allowTopUp === undefined && snapshot.fundingGasLimit === undefined && intent.funded === '0' &&
        intent.maxFunding === '0' && intent.spent === '0' && intent.units === snapshot.tokenUnits);
    check(tokenGasAllowed(gasLimit, true) && gasLimit === snapshot.gasLimit &&
        maxFeePerGas === snapshot.maxFeePerGas && maxPriorityFeePerGas === snapshot.maxPriorityFeePerGas);
    check([intent.units, intent.maxCost, snapshot.feeWei, maxFeePerGas, maxPriorityFeePerGas].every(value =>
        typeof value === 'string' && /^[1-9]\d{0,77}$/.test(value)));
    const cost = BigInt(gasLimit) * BigInt(maxFeePerGas);
    check(BigInt(maxPriorityFeePerGas) <= BigInt(maxFeePerGas) && BigInt(maxFeePerGas) <= 500_000_000_000n &&
        cost <= BigInt(snapshot.feeWei) && cost <= BigInt(intent.maxCost) && BigInt(intent.maxCost) <= 100_000_000_000_000_000n);
    const order = { source: item.address, executor: from, token: getAddress(contract), target, amount: BigInt(intent.units),
        nonce: BigInt(snapshot.sourceNonce), deadline: BigInt(sponsor.deadline) };
    validate(order, sponsor.delegate);
    return order;
}

function transaction(intent: EvmIntent, order: Sweep, authorization: Signature, approval: Signature): Transaction {
    return Transaction.from({
        type: 4, chainId: sepoliaChainId, nonce: intent.nonce, gasLimit: intent.gasLimit, maxFeePerGas: intent.maxFeePerGas,
        maxPriorityFeePerGas: intent.maxPriorityFeePerGas, to: order.source, value: 0n, accessList: [], data: calldata(order, approval),
        authorizationList: [{ address: intent.sponsor!.delegate, chainId: sepoliaChainId, nonce: order.nonce, signature: authorization }],
    });
}

// The 7702 authorization signs only the delegation. Separately verify the full account-bound sweep instruction.
function recover(tx: Transaction, source: string, contract: string, target: string, units: bigint) {
    const executor = tx.from;
    check(tx.type === 4 && tx.chainId === sepoliaChainId && tx.to === source && tx.value === 0n && tx.signature?.isValid() &&
        executor && tx.accessList?.length === 0 && tx.authorizationList?.length === 1);
    const auth = tx.authorizationList[0]!;
    check(auth.chainId === sepoliaChainId && auth.signature.isValid() && verifyAuthorization(auth, auth.signature) === source);
    const { deadline, v, r, s } = abi.decodeFunctionData('sweep', tx.data);
    const order = { source, executor, token: getAddress(contract), target, amount: units, nonce: auth.nonce, deadline };
    validate(order, auth.address);
    const approval = Signature.from({ v: Number(v), r, s });
    check(approval.isValid() && tx.data === calldata(order, approval) && recoverAddress(digest(order), approval) === source);
    return { authorization: auth.signature, approval };
}

/** Used only with a previously recorded transaction hash. A historical instruction may already have expired. */
export function verifySponsoredTransfer(tx: Transaction, source: string, contract: string, target: string, units: bigint): void {
    guarded(() => { recover(tx, source, contract, target, units); });
}

export function verifySponsored(intent: EvmIntent, signed: EvmSigned): void {
    guarded(() => {
        const order = approved(intent);
        fields(signed, ['raw', 'txid']);
        check(typeof signed.raw === 'string' && /^0x04(?:[0-9a-f]{2}){1,1024}$/.test(signed.raw) && keccak256(signed.raw) === signed.txid);
        const tx = Transaction.from(signed.raw);
        check(tx.serialized === signed.raw && tx.hash === signed.txid && tx.from === order.executor);
        const { authorization, approval } = recover(tx, order.source, order.token, order.target, order.amount);
        check(tx.unsignedSerialized === transaction(intent, order, authorization, approval).unsignedSerialized);
    });
}

/** Both caller-owned single-account keys are cleared by evm-sign immediately after use. */
export function signSponsored(intent: EvmIntent, orderKey: Uint8Array, payerKey: Uint8Array): EvmSigned {
    return guarded(() => {
        const order = approved(intent);
        const now = BigInt(Math.floor(Date.now() / 1000));
        check(order.deadline > now && order.deadline <= now + BigInt(sponsorLifetime));
        const owner = new SigningKey(orderKey);
        const payer = new SigningKey(payerKey);
        check(computeAddress(owner) === order.source && computeAddress(payer) === order.executor);
        const authorization = owner.sign(hashAuthorization({
            address: intent.sponsor!.delegate, chainId: sepoliaChainId, nonce: order.nonce,
        }));
        const tx = transaction(intent, order, authorization, owner.sign(digest(order)));
        tx.signature = payer.sign(tx.unsignedHash);
        const signed = { raw: tx.serialized, txid: keccak256(tx.serialized) };
        verifySponsored(intent, signed);
        return signed;
    });
}
