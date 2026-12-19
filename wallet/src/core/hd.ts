import { secp256k1 } from '@noble/curves/secp256k1.js';
import { ripemd160 } from '@noble/hashes/legacy.js';
import { sha256 } from '@noble/hashes/sha2.js';
import { keccak_256 } from '@noble/hashes/sha3.js';
import { bytesToHex, concatBytes, utf8ToBytes } from '@noble/hashes/utils.js';
import { bech32, createBase58check } from '@scure/base';
import { HARDENED_OFFSET, HDKey } from '@scure/bip32';
import { generateMnemonic, mnemonicToSeedSync, validateMnemonic } from '@scure/bip39';
import { wordlist } from '@scure/bip39/wordlists/english.js';

export type Environment = 'mainnet' | 'testnet';

export type Branch = {
    asset: 'BTC' | 'LTC' | 'ETH' | 'USDT';
    network: string;
    path: string;
    script: string;
    fingerprint: string;
    xpub: string;
    addresses: string[];
};

type Script = 'p2wpkh' | 'p2pkh' | 'eip55' | 'tron-base58check';
const base58check = createBase58check(sha256);
export const versions = Object.freeze({
    mainnet: Object.freeze({ public: 0x0488b21e, private: 0x0488ade4 }),
    testnet: Object.freeze({ public: 0x043587cf, private: 0x04358394 }),
});

function profile(asset: Branch['asset'], network: string, script: Script, purpose: number, coin: number, account: number) {
    return {
        asset, network, script,
        path: `m/${purpose}'/${coin}'/${account}'/0`,
        hardened: [purpose, coin, account],
    };
}

// Part of the sscpay-hd-v1 recovery format. Never change a path in place.
const profiles = {
    mainnet: [
        profile('BTC', 'bitcoin-mainnet', 'p2wpkh', 84, 0, 0),
        profile('LTC', 'litecoin-mainnet', 'p2pkh', 44, 2, 0),
        profile('ETH', 'ethereum-mainnet', 'eip55', 44, 60, 0),
        profile('USDT', 'ethereum-mainnet', 'eip55', 44, 60, 1),
        profile('USDT', 'tron-mainnet', 'tron-base58check', 44, 195, 0),
    ],
    testnet: [
        profile('BTC', 'bitcoin-testnet', 'p2wpkh', 84, 1, 0),
        profile('LTC', 'litecoin-testnet', 'p2pkh', 44, 1, 1),
        profile('ETH', 'ethereum-sepolia', 'eip55', 44, 60, 2),
        profile('USDT', 'ethereum-sepolia', 'eip55', 44, 60, 3),
        profile('USDT', 'tron-shasta', 'tron-base58check', 44, 195, 1),
    ],
};

export function createMnemonic(): string {
    return generateMnemonic(wordlist, 256);
}

export function normalizeMnemonic(phrase: string): string {
    const normalized = typeof phrase === 'string'
        ? phrase.normalize('NFKD').trim().toLowerCase().replace(/\s+/gu, ' ') : '';
    if (normalized.split(' ').length !== 24 || !validateMnemonic(normalized, wordlist)) {
        throw new Error('请输入校验和正确的 24 个英文助记词。');
    }
    return normalized;
}

function validateIndex(index: number): void {
    if (!Number.isSafeInteger(index) || index < 0 || index >= HARDENED_OFFSET) {
        throw new RangeError('地址索引须为 0 至 2147483647 的整数。');
    }
}

function exactChild(parent: HDKey, index: number): HDKey {
    const child = parent.deriveChild(index);
    // BIP32 may retry the next index. SSCPay reserves exactly one immutable index.
    if (child.index !== index) {
        child.wipePrivateData();
        throw new Error('无法派生指定索引。');
    }
    return child;
}

function receivingKey(root: HDKey, hardened: readonly number[]): HDKey {
    let key = root;
    try {
        for (const component of hardened) {
            const parent = key;
            key = exactChild(parent, component + HARDENED_OFFSET);
            if (parent !== root) parent.wipePrivateData();
        }
    } finally {
        if (key !== root) key.wipePrivateData();
    }
    // Both the receiving branch and every address below it use CKDpub.
    return exactChild(key, 0);
}

// The account numbers are permanent recovery data, disjoint from every receiving branch.
const payers = {
    testnet: { ETH: [44, 60, 4], TRX: [44, 195, 2] },
    mainnet: { ETH: [44, 60, 5], TRX: [44, 195, 3] },
};

export function feePath(environment: Environment, currency: 'ETH' | 'TRX'): string {
    return "m/" + payers[environment][currency].join("'/") + "'/0/0";
}

/** Separate hardened fee accounts are never exported as payment sources. */
export function deriveFeeAddresses(phrase: string, passphrase: string, environment: Environment) {
    const seed = mnemonicToSeedSync(normalizeMnemonic(phrase), passphrase);
    let root: HDKey | undefined;
    try {
        root = HDKey.fromMasterSeed(seed, versions[environment]);
        return {
            feeAddress: address(receivingKey(root, payers[environment].ETH), 0, 'eip55', environment),
            tronFeeAddress: address(receivingKey(root, payers[environment].TRX), 0, 'tron-base58check', environment),
        };
    } finally {
        root?.wipePrivateData();
        seed.fill(0);
    }
}

export function testFeeAddresses(phrase: string, passphrase: string) {
    return deriveFeeAddresses(phrase, passphrase, 'testnet');
}

function publicKeys(phrase: string, passphrase: string, environment: Environment) {
    const seed = mnemonicToSeedSync(phrase, passphrase);
    try {
        const root = HDKey.fromMasterSeed(seed, versions[environment]);
        try {
            return profiles[environment].map(({ hardened, ...spec }) => ({
                ...spec, key: receivingKey(root, hardened),
            }));
        } finally {
            root.wipePrivateData();
        }
    } finally {
        seed.fill(0);
    }
}

function fingerprint(network: string, key: HDKey): string {
    const { chainCode, publicKey } = key;
    if (!chainCode || !publicKey) throw new Error('接收分支公钥无效。');
    // App\Support\CryptoPublicKey hashes the family and the last 65 payload bytes as hex.
    const source = network.split('-')[0] + ':' + bytesToHex(concatBytes(chainCode, publicKey));
    return bytesToHex(sha256(utf8ToBytes(source)));
}

function address(key: HDKey, index: number, script: Script, environment: Environment): string {
    const compressed = exactChild(key, index).publicKey;
    if (!compressed) throw new Error('地址公钥无效。');
    if (script === 'p2wpkh' || script === 'p2pkh') {
        const hash = ripemd160(sha256(compressed));
        if (script === 'p2wpkh') {
            return bech32.encode(environment === 'mainnet' ? 'bc' : 'tb', [0, ...bech32.toWords(hash)]);
        }
        return base58check.encode(concatBytes(Uint8Array.of(environment === 'mainnet' ? 0x30 : 0x6f), hash));
    }

    const point = secp256k1.Point.fromBytes(compressed).toBytes(false);
    const account = keccak_256(point.subarray(1)).subarray(-20);
    if (script === 'tron-base58check') {
        return base58check.encode(concatBytes(Uint8Array.of(0x41), account));
    }
    return ethereumAddress(account);
}

export function ethereumAddress(account: Uint8Array): string {
    if (account.length !== 20) throw new Error('Ethereum 地址长度无效。');
    const hex = bytesToHex(account);
    const checksum = bytesToHex(keccak_256(utf8ToBytes(hex)));
    return '0x' + hex.replace(/[a-f]/g, (letter: string, i: number) =>
        parseInt(checksum.charAt(i), 16) >= 8 ? letter.toUpperCase() : letter);
}

export function derivePublicAddress(branch: Branch, index: number): string {
    validateIndex(index);
    try {
        const { xpub, network, asset, path, script } = branch;
        if (typeof xpub !== 'string' || !/^(xpub|tpub)[1-9A-HJ-NP-Za-km-z]{107}$/.test(xpub)) throw new Error();
        const environment = xpub.startsWith('xpub') ? 'mainnet' : 'testnet';
        const spec = profiles[environment].find(p =>
            p.network === network && p.asset === asset && p.path === path && p.script === script);
        if (!spec) throw new Error();
        const key = HDKey.fromExtendedKey(xpub, versions[environment]);
        if (key.depth !== 4 || key.index !== 0 || fingerprint(network, key) !== branch.fingerprint) throw new Error();
        return address(key, index, spec.script, environment);
    } catch {
        throw new Error('无法从指定接收分支派生地址。');
    }
}

export function deriveBranches(
    phrase: string, passphrase: string, environment: Environment, indices: readonly number[] = [0, 1, 2],
): Branch[] {
    if (environment !== 'mainnet' && environment !== 'testnet') throw new Error('钱包环境无效。');
    if (typeof passphrase !== 'string' || !passphrase.isWellFormed()) throw new Error('附加口令无效。');
    if (!Array.isArray(indices)) throw new Error('地址索引列表无效。');
    const selected = [...indices];
    for (const index of selected) validateIndex(index);
    const normalized = normalizeMnemonic(phrase);
    try {
        const keys = publicKeys(normalized, passphrase, environment);
        return keys.map(({ asset, network, path, script, key }) => ({
            asset, network, path, script,
            fingerprint: fingerprint(network, key),
            xpub: key.publicExtendedKey,
            addresses: selected.map(i => address(key, i, script, environment)),
        }));
    } catch {
        throw new Error('无法派生钱包接收分支。');
    }
}
