import { createCipheriv, createDecipheriv, randomBytes } from 'node:crypto';
import { computeAddress, hashAuthorization, keccak256, Signature, SigningKey, Transaction, verifyAuthorization, ZeroAddress } from 'ethers';
import type { Scope } from '../contracts.js';
import { evmChainId, sepoliaChainId } from './evm-network.js';
import {
    revokeBatchSize, revokeGroupKey, revokeGas, type RevokeBatch, type RevokeGrantRequest, type RevokeItem, type RevokePlan, type RevokeSignRequest,
} from './evm-revoke.js';
import { verifyEvm, verifyEvmArchive, withSepoliaFeeKey } from './evm-sign.js';
import type { EvmIntent, EvmSigned } from './evm.js';
import { fields, ref, scopeExpiry, scopeOrigin, verifyBinding } from './sync-protocol.js';
import { scopeId } from './sync-store.js';
import { feeAccounts, InputError, verifiedBackup, type PublicWallet } from './wallet.js';

const nonceSize = 12;
const tagSize = 16;
const keySize = 32;

function check(ok: unknown): asserts ok {
    if (!ok) throw new InputError('Sepolia 撤销委托的账户、交易或授权不符。');
}

function guarded<T>(operation: () => T): T {
    try {
        return operation();
    } catch {
        throw new InputError('无法核实 Sepolia 撤销委托的签名或原归集记录。');
    }
}

// EIP-7702 applies the original authorization before calling the token, even if the call reverts.
function clear(intent: EvmIntent) {
    const { sourceNonce } = intent.snapshot;
    check(intent.sponsor && intent.step === 'token' && intent.from === intent.feeAddress && evmChainId(intent) === sepoliaChainId &&
        Number.isSafeInteger(sourceNonce) && sourceNonce >= 0 && sourceNonce + 2 <= Number.MAX_SAFE_INTEGER);
    return { chainId: sepoliaChainId, address: ZeroAddress, nonce: BigInt(sourceNonce) + 1n };
}

/** The order leaf signs only its next nonce and the zero address. Its caller wipes the key after the sweep. */
export function revokeAuthorization(intent: EvmIntent, orderKey: Uint8Array): string {
    return guarded(() => {
        const authorization = clear(intent);
        const owner = new SigningKey(orderKey);
        check(computeAddress(owner) === intent.item.address);
        return owner.sign(hashAuthorization(authorization)).serialized;
    });
}

function authorization(item: RevokeItem, wallet?: PublicWallet) {
    fields(item, ['id', 'intent', 'signed', 'signature']);
    ref(item.id);
    const { intent, signed, signature } = item;
    const auth = clear(intent);
    if (wallet) verifyEvmArchive(wallet, intent, signed);
    else verifyEvm(intent, signed);
    const reserve = BigInt(intent.gasLimit + revokeGas(1)) * BigInt(intent.maxFeePerGas);
    check(reserve <= BigInt(intent.maxCost) && reserve <= BigInt(intent.snapshot.feeWei));
    check(typeof signature === 'string' && /^0x[a-f0-9]{128}1[bc]$/.test(signature));
    const sig = Signature.from(signature);
    check(sig.isValid() && sig.serialized === signature && verifyAuthorization(auth, sig) === intent.item.address);
    return { ...auth, signature: sig };
}

export function verifyRevokeItem(item: RevokeItem): void {
    guarded(() => { authorization(item); });
}

function transaction(plan: RevokePlan, wallet?: PublicWallet): Transaction {
    fields(plan, ['items', 'nonce', 'gasLimit', 'maxFeePerGas', 'maxPriorityFeePerGas']);
    const { items, nonce, gasLimit, maxFeePerGas, maxPriorityFeePerGas } = plan;
    check(Array.isArray(items) && items.length > 0 && items.length <= revokeBatchSize &&
        Number.isSafeInteger(nonce) && nonce > 0 && gasLimit === revokeGas(items.length));
    check([maxFeePerGas, maxPriorityFeePerGas].every(value => typeof value === 'string' && /^[1-9]\d{0,11}$/.test(value)) &&
        BigInt(maxPriorityFeePerGas) <= BigInt(maxFeePerGas));
    const first = items[0]!.intent;
    const ids = new Set<string>();
    const sources = new Set<string>();
    const nonces = new Set<number>();
    const authorizationList = items.map(item => {
        const auth = authorization(item, wallet);
        const { intent, id } = item;
        check(revokeGroupKey(intent) === revokeGroupKey(first) && intent.nonce < nonce &&
            BigInt(maxFeePerGas) <= BigInt(intent.maxFeePerGas) &&
            BigInt(maxPriorityFeePerGas) <= BigInt(intent.maxPriorityFeePerGas));
        check(!ids.has(id) && !sources.has(intent.item.address) && !nonces.has(intent.nonce));
        ids.add(id);
        sources.add(intent.item.address);
        nonces.add(intent.nonce);
        return auth;
    });
    return Transaction.from({
        type: 4, chainId: sepoliaChainId, nonce, gasLimit, maxFeePerGas, maxPriorityFeePerGas,
        to: first.feeAddress, value: 0n, data: '0x', accessList: [], authorizationList,
    });
}

export function verifyRevokeBatch(batch: RevokeBatch): void {
    guarded(() => {
        fields(batch, ['plan', 'signed']);
        fields(batch.signed, ['raw', 'txid']);
        const { raw, txid } = batch.signed;
        check(typeof raw === 'string' && /^0x04(?:[a-f0-9]{2}){1,2048}$/.test(raw) && keccak256(raw) === txid);
        const expected = transaction(batch.plan);
        const tx = Transaction.from(raw);
        check(tx.signature?.isValid() && tx.from === expected.to && tx.hash === txid && tx.serialized === raw &&
            tx.unsignedSerialized === expected.unsignedSerialized);
    });
}

function checkScope(wallet: PublicWallet, walletId: string, scope: Scope): void {
    fields(scope, ['id', 'origin', 'binding', 'offline', 'timestamp']);
    check(wallet.summary.id === walletId && wallet.summary.environment === 'testnet' && scope.offline === false);
    const binding = verifyBinding(wallet, scope.binding, scope.origin);
    check(binding.network === 'ethereum-sepolia' && binding.asset === 'USDT' &&
        scope.id === scopeId(wallet, scopeOrigin(scope), binding, false));
    // A recorded delegation may need clearing even after the original pairing expires.
    scopeExpiry(scope);
}

function associatedData(walletId: string, key: Uint8Array): Buffer {
    check(typeof walletId === 'string' && /^[a-f0-9]{24}$/.test(walletId) &&
        key instanceof Uint8Array && key.length === keySize && key.some(Boolean));
    return Buffer.from(JSON.stringify(['sscpay-sepolia-revoke-v1', walletId]));
}

/** Session-only envelope. Encrypt the single fee leaf and public verification data, never the order branch or seed. */
export async function revokeGrant(request: RevokeGrantRequest): Promise<{ sealed: Uint8Array }> {
    const { key, backup, password, passphrase, walletId, scope } = request;
    try {
        fields(request, ['kind', 'scope', 'walletId', 'key', 'backup', 'password', 'passphrase']);
        check(request.kind === 'revokeGrant');
        const aad = associatedData(walletId, key);
        const { payload, ...wallet } = await verifiedBackup(backup, password, passphrase);
        checkScope(wallet, walletId, scope);
        return withSepoliaFeeKey(payload.phrase, passphrase, secret => {
            check(computeAddress(new SigningKey(secret)) === feeAccounts(wallet).feeAddress);
            const nonce = randomBytes(nonceSize);
            const cipher = createCipheriv('aes-256-gcm', key, nonce, { authTagLength: tagSize });
            cipher.setAAD(aad);
            const parts = [cipher.update(secret), cipher.update(JSON.stringify(wallet), 'utf8'), cipher.final()];
            return { sealed: Buffer.concat([nonce, cipher.getAuthTag(), ...parts]) };
        });
    } catch {
        throw new InputError('无法为当前测试钱包建立撤销委托授权。');
    } finally {
        if (key instanceof Uint8Array) key.fill(0);
        if (backup instanceof Uint8Array) backup.fill(0);
    }
}

export async function signRevoke(request: RevokeSignRequest): Promise<EvmSigned> {
    const { key, sealed, walletId, scope, plan, expires } = request;
    let plaintext: Buffer | undefined;
    try {
        fields(request, ['kind', 'scope', 'walletId', 'key', 'sealed', 'plan', 'expires']);
        const now = Date.now();
        check(request.kind === 'revokeSign' && Number.isSafeInteger(expires) && now < expires && expires <= now + 180_000);
        const aad = associatedData(walletId, key);
        check(sealed instanceof Uint8Array && sealed.length > nonceSize + tagSize + keySize && sealed.length <= 16_384);
        const decipher = createDecipheriv('aes-256-gcm', key, sealed.subarray(0, nonceSize), { authTagLength: tagSize });
        decipher.setAAD(aad);
        decipher.setAuthTag(sealed.subarray(nonceSize, nonceSize + tagSize));
        plaintext = decipher.update(sealed.subarray(nonceSize + tagSize));
        check(decipher.final().length === 0);
        const wallet: PublicWallet = JSON.parse(plaintext.toString('utf8', keySize));
        checkScope(wallet, walletId, scope);
        const tx = transaction(plan, wallet);
        check(plan.items[0]!.intent.scope.id === scope.id && tx.to === feeAccounts(wallet).feeAddress);
        const payer = new SigningKey(plaintext.subarray(0, keySize));
        check(computeAddress(payer) === tx.to && Date.now() < expires);
        tx.signature = payer.sign(tx.unsignedHash);
        const signed = { raw: tx.serialized, txid: keccak256(tx.serialized) };
        verifyRevokeBatch({ plan, signed });
        check(Date.now() < expires);
        return signed;
    } catch {
        throw new InputError('撤销委托签名未通过，请检查账户、原归集授权、费用和时效。');
    } finally {
        plaintext?.fill(0);
        if (key instanceof Uint8Array) key.fill(0);
    }
}
