import { secp256k1 } from '@noble/curves/secp256k1.js';
import { sha256 } from '@noble/hashes/sha2.js';
import { keccak_256 } from '@noble/hashes/sha3.js';
import { bytesToHex, concatBytes, hexToBytes } from '@noble/hashes/utils.js';
import { HDKey } from '@scure/bip32';
import { bip32Path } from '@scure/btc-signer';
import { mnemonicToSeedSync } from '@scure/bip39';
import { feePath, normalizeMnemonic } from './hd.js';
import { fields, pairingCurrent, ref, scopeExpiry, scopeOrigin, sweepEligible, verifyBinding, verifyItem } from './sync-protocol.js';
import { scopeId } from './sync-store.js';
import { tronAddressBytes, tronRawData, tronWire } from './tron-codec.js';
import { assertTronAuthority, assertTronPolicy } from './tron-policy.js';
import type { TronIntent, TronSigned, TronSignRequest } from './tron.js';
import { feeAccounts, InputError, verifiedBackup, type PublicWallet } from './wallet.js';

function check(value: unknown, message = 'TRON 归集范围、来款证明或交易参数与本次授权不符。'): asserts value {
    if (!value) throw new InputError(message);
}

function guarded<T>(operation: () => T): T {
    try {
        return operation();
    } catch (error) {
        if (error instanceof InputError) throw error;
        throw new InputError('无法核验 TRON 交易或签名。');
    }
}

function checkReceipts({ item, proofs, minimum, snapshot }: TronIntent): void {
    const tip = snapshot.block;
    check(sweepEligible(item));
    check(Number.isSafeInteger(minimum) && minimum > 0 && minimum <= 100000);
    check(Array.isArray(item.evidence) && Array.isArray(proofs) && proofs.length > 0 && proofs.length <= 20 &&
        proofs.length === item.evidence.length);
    const positions = new Set<string>();
    const heights = new Map<string, number>();
    const blocks = new Map<number, string>([[tip.height, tip.hash]]);
    for (const [index, event] of item.evidence.entries()) {
        const proof = proofs[index]!;
        fields(proof, ['tx_hash', 'position', 'height', 'block_hash']);
        ref(proof.tx_hash);
        ref(proof.block_hash);
        check(event.tx_hash === proof.tx_hash && !/^0+$/.test(proof.tx_hash) && event.position === proof.position &&
            typeof event.position === 'string' && /^log:(0|[1-9]\d{0,3})$/.test(event.position));
        const key = event.tx_hash + ':' + event.position;
        check(!positions.has(key) && typeof event.units === 'string' && /^[1-9]\d{0,77}$/.test(event.units));
        check(Number.isSafeInteger(proof.height) && proof.height > 0 && tip.height - proof.height + 1 >= minimum &&
            proof.block_hash.startsWith(proof.height.toString(16).padStart(16, '0')) &&
            (blocks.get(proof.height) ?? proof.block_hash) === proof.block_hash &&
            (heights.get(proof.tx_hash) ?? proof.height) === proof.height);
        positions.add(key);
        blocks.set(proof.height, proof.block_hash);
        heights.set(proof.tx_hash, proof.height);
    }
}

// Rebuild exactly one operation. Historical verification uses the original TAPOS block and timestamp.
function transaction(intent: TronIntent): Uint8Array {
    const { scope, contract, tx, snapshot } = intent;
    fields(scope, ['id', 'origin', 'binding', 'offline', 'timestamp']);
    ref(scope.id);
    scopeExpiry(scope);
    scopeOrigin(scope);
    check(tx.contract === contract);
    fields(snapshot, ['block', 'source', 'payer', 'tokenUnits', 'energyRequired', 'energyPrice', 'bandwidthPrice',
        'activationFee', 'activationBandwidthFee', 'activationBandwidthRate', 'maxFeeLimit', 'delegatableSun',
        'delegatedSun', 'totalEnergyLimit', 'totalEnergyWeight',
        ...['delegatedBandwidthSun', 'delegatableBandwidthSun', 'totalNetLimit', 'totalNetWeight',
            'newAccountFreeBandwidth', 'bandwidthDebt'].filter(k => k in snapshot)]);
    fields(snapshot.block, ['height', 'hash', 'timestamp']);
    for (const account of [snapshot.payer, snapshot.source]) {
        fields(account, ['active', 'sun', 'energy', 'bandwidth', 'freeBandwidth']);
    }
    checkReceipts(intent);
    assertTronPolicy(intent);
    return tronRawData(tx);
}

export function checkTronIntent(wallet: PublicWallet, intent: TronIntent): void {
    assertTronAuthority(intent);
    checkTronRecord(wallet, intent);
}

export function checkTronRecord(wallet: PublicWallet, intent: TronIntent): void {
    guarded(() => {
        const { scope, item } = intent;
        const binding = verifyBinding(wallet, scope.binding, scope.origin);
        check(wallet.summary.environment === binding.environment && feeAccounts(wallet).tronFeeAddress === intent.feeAddress &&
            scope.id === scopeId(wallet, scopeOrigin(scope), binding, false));
        verifyItem(wallet, binding, item);
        check(!wallet.branches.some(branch => branch.addresses.includes(intent.target)), '总钱包不能使用本钱包的核对地址。');
        transaction(intent);
    });
}

function checkSigner(publicKey: Uint8Array, address: string): void {
    const point = secp256k1.Point.fromBytes(publicKey).toBytes(false);
    const account = keccak_256(point.subarray(1)).subarray(-20);
    check(bytesToHex(account) === bytesToHex(tronAddressBytes(address).subarray(1)), '签名账户与授权地址不符。');
}

export function verifyTron(intent: TronIntent, signed: TronSigned): void {
    guarded(() => verifyTronWire(transaction(intent), intent.tx.from, signed));
}

export function verifyTronWire(data: Uint8Array, from: string, signed: TronSigned): void {
    guarded(() => {
        const digest = sha256(data);
        fields(signed, ['txid', 'raw', 'rawData']);
        check(signed.txid === bytesToHex(digest) && signed.rawData === bytesToHex(data) &&
            typeof signed.raw === 'string' && /^[0-9a-f]{130,1024}$/.test(signed.raw));
        // One 65-byte signature must be the last and only field after raw_data. Compare the whole wire image.
        const signature = hexToBytes(signed.raw.slice(-130));
        const recovery = signature[64]! - 27;
        check((recovery === 0 || recovery === 1) && signed.raw === bytesToHex(tronWire(data, signature)));
        const compact = signature.subarray(0, 64);
        const recovered = concatBytes(Uint8Array.of(recovery), compact);
        const key = secp256k1.recoverPublicKey(recovered, digest, { prehash: false });
        check(secp256k1.verify(compact, digest, key, { prehash: false, format: 'compact', lowS: true }));
        checkSigner(key, from);
    });
}

function checkExpiry(request: TronSignRequest): void {
    const now = Date.now();
    const { expires, intent: { tx, scope } } = request;
    check(Number.isSafeInteger(expires) && expires <= now + 180000 && now < expires &&
        tx.timestamp <= now && now < tx.timestamp + 120000 && now < tx.expiration &&
        pairingCurrent(scope, now), 'TRON 操作或配对授权已过期，请重新核对。');
}

export function signTronWithKey(request: TronSignRequest, key: HDKey, automatic = true): TronSigned {
    checkExpiry(request);
    const { intent } = request;
    assertTronAuthority(intent, automatic);
    const signed = signTronWire(transaction(intent), intent.tx.from, key);
    checkExpiry(request);
    return signed;
}

export function signTronWire(data: Uint8Array, from: string, key: HDKey): TronSigned {
    const secret = key.privateKey;
    try {
        check(key.publicKey && secret);
        checkSigner(key.publicKey, from);
        const digest = sha256(data);
        const recovered = secp256k1.sign(digest, secret, { prehash: false, format: 'recovered', lowS: true });
        // TronWeb serializes r || s || (27 + recovery), while noble puts recovery first.
        const signature = concatBytes(recovered.subarray(1), Uint8Array.of(27 + recovered[0]!));
        const signed = { txid: bytesToHex(digest), rawData: bytesToHex(data), raw: bytesToHex(tronWire(data, signature)) };
        verifyTronWire(data, from, signed);
        return signed;
    } finally {
        secret?.fill(0);
    }
}

// The seed can reach only the selected network's receiving key or its hardened fee account.
function sign(request: TronSignRequest, phrase: string): TronSigned {
    checkExpiry(request);
    const { tx, item, scope } = request.intent;
    const source = tx.step === 'token' || tx.step === 'refund';
    const path = source ? scope.binding.path + '/' + item.index : feePath(scope.binding.environment, 'TRX');
    return withTronKey(phrase, request.passphrase, path, key => signTronWithKey(request, key, false));
}

export function withTronKey(phrase: string, passphrase: string, path: string, callback: (key: HDKey) => TronSigned): TronSigned {
    const seed = mnemonicToSeedSync(normalizeMnemonic(phrase), passphrase);
    let key: HDKey | undefined;
    try {
        key = HDKey.fromMasterSeed(seed);
        for (const part of bip32Path(path)) {
            const parent: HDKey = key;
            key = parent.deriveChild(part);
            parent.wipePrivateData();
            check(key.index === part);
        }
        return callback(key);
    } finally {
        key?.wipePrivateData();
        seed.fill(0);
    }
}

export async function signTron(request: TronSignRequest): Promise<TronSigned> {
    try {
        check(request.kind === 'tron');
        guarded(() => checkExpiry(request));
        const wallet = await verifiedBackup(request.backup, request.password, request.passphrase);
        checkTronIntent(wallet, request.intent);
        return guarded(() => sign(request, wallet.payload.phrase));
    } finally {
        request.backup.fill(0);
    }
}
