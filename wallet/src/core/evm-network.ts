import { getAddress } from 'ethers';
import type { Scope } from '../contracts.js';
import type { EvmContext, EvmStep } from './evm.js';
import { assertNetworkAllowed, assertScopeAllowed, mainnetDepth } from './mainnet.js';
import { contracts } from './payment-config.js';
import { InputError } from './wallet.js';

export const sepoliaChainId = 11155111n;
export const ethereumChainId = 1n;

// These checks are also used for read-only verification of archived transactions.
export function evmChainId({ scope, minimum, contract, sponsor }: EvmContext): bigint {
    const { environment, network, asset, contract_address, path, script } = scope.binding;
    const mainnet = environment === 'mainnet';
    const token = asset === 'USDT';
    if (sponsor !== undefined && (mainnet || !token || network !== 'ethereum-sepolia')) {
        throw new InputError('直接代付仅限 Sepolia 测试配置。');
    }
    const account = (mainnet ? 0 : 2) + Number(token);
    if (scope.offline !== false || (!mainnet && environment !== 'testnet') ||
        network !== (mainnet ? 'ethereum-mainnet' : 'ethereum-sepolia') ||
        (!token && asset !== 'ETH') || script !== 'eip55' || path !== "m/44'/60'/" + account + "'/0" ||
        !Number.isSafeInteger(minimum) || minimum < Math.max(1, mainnetDepth(network)) || minimum > 100000) {
        throw new InputError('Ethereum 网络、接收分支或确认数与归集要求不符。');
    }
    // Native ETH must also check the official token balance before emptying its source.
    if ((mainnet && contract !== contracts('mainnet').ethereum) ||
        (token ? !contract || !contract_address || getAddress(contract_address) !== getAddress(contract)
            : contract_address !== null)) {
        throw new InputError('USDT 合约与当前网络及授权不符。');
    }
    if (!mainnet && contract !== null && !contracts('testnet', { sepolia: contract, shasta: '' }).ethereum) {
        throw new InputError('测试合约无效。');
    }
    return mainnet ? ethereumChainId : sepoliaChainId;
}

export function assertEvmAllowed(scope: Scope, step?: EvmStep, automatic = false): void {
    assertNetworkAllowed(scope.binding.network, scope.binding.asset);
    assertScopeAllowed(scope, automatic ? 'auto' : 'sweep');
    if (step === 'fund') assertScopeAllowed(scope, 'fund');
}
