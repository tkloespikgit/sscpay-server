import { sha256 } from '@noble/hashes/sha2.js';
import { hexToBytes } from '@noble/hashes/utils.js';
import { createBase58check } from '@scure/base';
import type { TestContracts } from '../contracts.js';
import { derivePublicAddress, ethereumAddress, type Branch, type Environment } from './hd.js';
import { InputError } from './wallet.js';

export const paymentConfigFilename = 'sscpay-payment-config.json';

// Keep in sync with CryptoPaymentConfigurationService and CryptoPaymentTemplatesSeeder.
const mainnet = Object.freeze({
    ethereum: '0xdac17f958d2ee523a2206206994597c13d831ec7',
    tron: 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t',
});
const templates = [
    'crypto_bitcoin_btc', 'crypto_litecoin_ltc', 'crypto_ethereum_eth',
    'crypto_ethereum_usdt', 'crypto_tron_usdt',
];

function validSepolia(value: string): boolean {
    if (!/^0x[0-9a-fA-F]{40}$/.test(value) || value.toLowerCase() === mainnet.ethereum || /^0x0+$/.test(value)) {
        return false;
    }
    const hex = value.slice(2);
    return hex === hex.toLowerCase() || hex === hex.toUpperCase() || ethereumAddress(hexToBytes(hex)) === value;
}

function validShasta(value: string): boolean {
    if (!/^T[1-9A-HJ-NP-Za-km-z]{33}$/.test(value) || value === mainnet.tron) return false;
    try {
        const bytes = createBase58check(sha256).decode(value);
        return bytes.length === 21 && bytes[0] === 0x41 && bytes.subarray(1).some(byte => byte !== 0);
    } catch {
        return false;
    }
}

export function contracts(environment: Environment, test?: TestContracts) {
    if (environment === 'mainnet' && test === undefined) return mainnet;
    if (environment === 'testnet' && test === undefined) return { ethereum: '', tron: '' };
    if (environment !== 'testnet' || !test || Object.getPrototypeOf(test) !== Object.prototype ||
        Object.keys(test).length !== 2 || !Object.hasOwn(test, 'sepolia') || !Object.hasOwn(test, 'shasta') ||
        typeof test.sepolia !== 'string' || typeof test.shasta !== 'string') {
        throw new InputError('请核对钱包网络和测试合约字段。');
    }
    if (test.sepolia && !validSepolia(test.sepolia)) {
        throw new InputError('请填写有效的 Sepolia 测试合约，或留空跳过 USDT-ERC20。');
    }
    if (test.shasta && !validShasta(test.shasta)) {
        throw new InputError('请填写有效的 Shasta 测试合约，或留空跳过 USDT-TRC20。');
    }
    return { ethereum: test.sepolia, tron: test.shasta };
}

export function createPaymentConfig(
    environment: Environment, branches: readonly Branch[], test?: TestContracts, exportedAt = new Date(),
): { json: string; count: number } {
    const tokens = contracts(environment, test);
    if (branches.length !== templates.length || new Set(branches.map(b => b.fingerprint)).size !== templates.length) {
        throw new InputError('接收分支缺失或来源重复。');
    }
    const entries = [];
    for (const [index, branch] of branches.entries()) {
        const { network, asset, xpub, fingerprint, path, script } = branch;
        const family = network.split('-')[0];
        const template = templates[index];
        if (template !== 'crypto_' + family + '_' + asset.toLowerCase() ||
            !xpub.startsWith(environment === 'mainnet' ? 'xpub' : 'tpub')) {
            throw new InputError('接收分支与钱包网络或支付模板不符。');
        }
        const first = derivePublicAddress(branch, 0);
        const second = derivePublicAddress(branch, 1);
        if (first === second || branch.addresses[0] !== first || branch.addresses[1] !== second) {
            throw new InputError('恢复地址核对失败，请重新打开钱包。');
        }
        const contract = asset === 'USDT' ? (family === 'ethereum' ? tokens.ethereum : tokens.tron) : undefined;
        if (contract === '') continue;
        // Project only public fields. Never serialize a wallet, backup or IPC request.
        entries.push({
            template_tag: template,
            source_fingerprint: fingerprint,
            path, script,
            config: {
                config_version: '1',
                network, asset,
                extended_public_key: xpub,
                derivation_profile: 'tatum-v3-' + family + '-v1',
                recovery_address_0: first,
                recovery_address_1: second,
                confirmation_policy: family + '-configured-v1',
                ...(contract ? { contract_address: contract } : {}),
            },
        });
    }
    const json = JSON.stringify({ package_version: '1', environment, exported_at: exportedAt.toISOString(), entries });
    if (Buffer.byteLength(json) >= 32 * 1024) throw new InputError('支付配置包过大。');
    return { json, count: entries.length };
}
