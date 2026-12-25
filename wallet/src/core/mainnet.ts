import { isDeepStrictEqual } from 'node:util';
import type { Scope } from '../contracts.js';
import { contracts } from './payment-config.js';
import { assertMainnetPairing, pairingCurrent, ref, scopeOrigin, valid } from './sync-protocol.js';
import { InputError } from './wallet.js';
import { shastaGenesis } from './tron.js';

export const tronMainnetGenesis = '00000000000000001ebf88508a03865c71d452e25f4d51194196a1d22b6653dc';
export const mainnetGenesis = Object.freeze({
    'bitcoin-mainnet': '000000000019d6689c085ae165831e934ff763ae46a2a6c172b3f1b60a8ce26f',
    'litecoin-mainnet': '12a765e31ffd4059bada1e25190f6e98c99d9714d334efa41a195a7e7e04bfe2',
    'tron-mainnet': tronMainnetGenesis,
});

// BTC testnet3 and testnet4 share an address format. Never infer the network from an address.
export const networkGenesis = Object.freeze({
    ...mainnetGenesis,
    'bitcoin-testnet': '000000000933ea01ad0ee984209779baaec3ced90fa3f408719526f8d77f4943',
    'litecoin-testnet': '4966625a4b2851d9fdee139e56211a0d88575f59ed816ff5e6a63deb4e3e29a0',
    'tron-shasta': shastaGenesis,
});

export interface MainnetPermissions {
    auto: boolean;
    fund: boolean;
    delegate: boolean;
    bandwidth?: boolean;
    stake?: boolean;
}

interface MainnetGrant {
    scope: Scope;
    permissions: MainnetPermissions;
}

// Only the main process can approve a scope. A one-shot signer receives its own scope over the private parent port.
const grants = new Map<string, MainnetGrant>();
const testNetworks = new Set(['bitcoin-testnet', 'litecoin-testnet', 'ethereum-sepolia', 'tron-shasta']);
const denied = '本次解锁未授权该来源或权限，禁止主网签名、补费及广播。';

export function mainnetDepth(network: string): number {
    switch (network) {
        case 'bitcoin-mainnet': return 6;
        case 'litecoin-mainnet': return 12;
        case 'ethereum-mainnet': return 12;
        case 'tron-mainnet': return 20;
        default:
            if (testNetworks.has(network)) return 0;
            throw new InputError('未知网络。');
    }
}

export function clearMainnet(id?: string): void {
    if (id === undefined) grants.clear();
    else grants.delete(id);
}

export function retainAutomaticGrants(active: ReadonlySet<string>): void {
    for (const [id, grant] of grants) {
        if (!grant.permissions.auto || !active.has(id)) grants.delete(id);
        else delete grant.permissions.stake;
    }
}

function current(grant: MainnetGrant): boolean {
    return pairingCurrent(grant.scope);
}

export function activateMainnet(scope: Scope, permissions: MainnetPermissions): void {
    const b = scope.binding;
    ref(scope.id);
    valid(scope.offline === false && scopeOrigin(scope) === scope.origin && b.environment === 'mainnet');
    if (scope.origin !== 'local') assertMainnetPairing(scope);
    const token = b.asset === 'USDT';
    const tron = b.network === 'tron-mainnet';
    valid((b.network === 'bitcoin-mainnet' && b.asset === 'BTC') ||
        (b.network === 'litecoin-mainnet' && b.asset === 'LTC') ||
        (b.network === 'ethereum-mainnet' && (token || b.asset === 'ETH')) || (tron && token));
    valid(b.contract_address === (token ? contracts('mainnet')[tron ? 'tron' : 'ethereum'] : null));
    for (const { scope: prior } of grants.values()) {
        if (prior.origin !== scope.origin || prior.binding.owner !== b.owner) throw new InputError('主网钱包不可跨站点或保管方授权。');
    }
    grants.set(scope.id, { scope: structuredClone(scope), permissions: {
        auto: permissions.auto === true, fund: token && permissions.fund === true, delegate: tron && permissions.delegate === true,
        ...(tron && permissions.bandwidth === true ? { bandwidth: true } : {}),
        ...(tron && permissions.stake === true ? { stake: true } : {}),
    } });
}

export function mainnetGrant(scope: Scope): MainnetGrant | null {
    const grant = grants.get(scope.id);
    return grant && current(grant) && isDeepStrictEqual(grant.scope, scope) ? structuredClone(grant) : null;
}

export function assertScopeAllowed(scope: Scope, operation: 'sweep' | keyof MainnetPermissions = 'sweep'): void {
    if (scope.offline === false && scope.binding.environment === 'testnet' && testNetworks.has(scope.binding.network)) return;
    const grant = mainnetGrant(scope);
    if (!grant || (operation !== 'sweep' && grant.permissions[operation] !== true)) throw new InputError(denied);
}

// For low-level wire codecs which have no Scope. The owning sweep and signer must also check the full scope.
export function assertNetworkAllowed(network: string, asset?: string): void {
    if (testNetworks.has(network)) return;
    for (const grant of grants.values()) {
        const b = grant.scope.binding;
        if (current(grant) && network === b.network && (asset === undefined || asset === b.asset)) return;
    }
    throw new InputError(denied);
}
