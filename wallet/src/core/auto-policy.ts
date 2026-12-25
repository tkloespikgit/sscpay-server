import { getAddress } from 'ethers';
import type { Scope } from '../contracts.js';
import type { AutoPolicy, AutoSettings } from './auto-types.js';
import { parseNodeUrl } from './balances.js';
import { contracts } from './payment-config.js';
import { assertMainnetOwner, fields, hash, ref, scopeExpiry, scopeOrigin, sweepEligible, valid, verifyBinding, type Item } from './sync-protocol.js';
import { scopeId } from './sync-store.js';
import { tronAddressBytes } from './tron-codec.js';
import { scriptFor } from './utxo-sign.js';
import { feeAccounts, InputError, type PublicWallet } from './wallet.js';
import { assertScopeAllowed, mainnetDepth } from './mainnet.js';

const keys = ['target', 'nodeUrl', 'minimum', 'maxAmount', 'dailyAmount', 'maxCost', 'dailyCost', 'maxFunding',
    'dailyFunding', 'maxDelegate', 'nativePrice', 'maxFeeBps', 'maxRate', 'confirmations', 'intervalMinutes', 'durationMinutes'] as const;

// Missing options must stay absent so existing grants and interrupted jobs retain their digest.
function settingsKeys(settings: AutoSettings) {
    const optional = ['maxBandwidth', 'allowCreate', 'waitForResources', 'allowTopUp', 'sponsorDelegate'] as const;
    return [...keys, ...optional.filter(key => Object.hasOwn(settings, key))];
}

export function settingsOf(policy: AutoSettings): AutoSettings {
    return Object.fromEntries(settingsKeys(policy).map(k => [k, policy[k]])) as unknown as AutoSettings;
}

function positive(value: string, zero = false): bigint {
    if (typeof value !== 'string' || !/^(0|[1-9]\d{0,77})$/.test(value) || (!zero && value === '0') || BigInt(value) >= 1n << 256n) {
        throw new InputError('自动归集额度必须是有效的最小单位整数字符串。');
    }
    return BigInt(value);
}

function range(value: number, min: number, max: number): void {
    if (!Number.isSafeInteger(value) || value < min || value > max) throw new InputError('费率、确认门槛、运行频率或授权期限超出范围。');
}

// A renewed grant may resume an interrupted task only with the very same economic and network constraints.
function version(scope: Scope, settings: AutoSettings): string {
    return hash(JSON.stringify(['sscpay-auto-v1', scope.id, settingsOf(settings)]));
}

// A permanent pairing still requires an explicit choice to run continuously.
function expiry(scope: Scope, issuedAt: number, duration: AutoSettings['durationMinutes']): number | null {
    const pairedUntil = scopeExpiry(scope);
    if (duration === 'continuous' || duration === 'unattended') {
        if (pairedUntil !== null) throw new InputError('持续运行适用于独立主网钱包和永久配对的主网钱包。');
        return null;
    }
    range(duration, 5, 1440);
    const end = issuedAt + duration * 60000;
    return pairedUntil === null ? end : Math.min(pairedUntil, end);
}

export function checkPreview(policy: AutoPolicy): void {
    const age = Date.now() - policy.issuedAt;
    if (age < 0 || age > 180000) throw new InputError('试运行已失效，请重新核对。');
}

export function makePolicy(wallet: PublicWallet, scope: Scope, settings: AutoSettings): AutoPolicy {
    fields(settings, settingsKeys(settings));
    const issuedAt = Date.now();
    const expires = expiry(scope, issuedAt, settings.durationMinutes);
    const policy = { ...settingsOf(settings), walletId: wallet.summary.id, scope, version: version(scope, settings), issuedAt, expires };
    checkPolicy(wallet, policy);
    return structuredClone(policy);
}

export function checkPolicy(wallet: PublicWallet, policy: AutoPolicy): void {
    fields(policy, [...settingsKeys(policy), 'scope', 'walletId', 'version', 'issuedAt', 'expires']);
    const { scope, issuedAt, expires, durationMinutes } = policy;
    fields(scope, ['id', 'origin', 'binding', 'offline', 'timestamp']);
    ref(scope.id);
    const b = verifyBinding(wallet, scope.binding, scope.origin);
    assertScopeAllowed(scope, 'auto');
    if (scope.offline !== false || b.environment !== wallet.summary.environment ||
        wallet.summary.id !== policy.walletId || scopeId(wallet, scopeOrigin(scope), b, false) !== scope.id ||
        policy.version !== version(scope, policy)) throw new InputError('请使用原钱包的本地或配对来源。策略或归属变更须重新授权。');
    const now = Date.now();
    if (!Number.isSafeInteger(issuedAt) || issuedAt < 0 || issuedAt > now ||
        expires !== expiry(scope, issuedAt, durationMinutes) ||
        (expires !== null && (!Number.isSafeInteger(expires) || expires <= now))) {
        throw new InputError('自动授权已到期或设备时间异常。');
    }
    verifySettings(wallet, scope, settingsOf(policy), policy.version);
    if (policy.maxFunding !== '0' || policy.allowCreate) assertScopeAllowed(scope, 'fund');
    if (policy.maxDelegate !== '0') assertScopeAllowed(scope, 'delegate');
    if ((policy.maxBandwidth ?? '0') !== '0') assertScopeAllowed(scope, 'bandwidth');
}

export function validateTarget(wallet: PublicWallet, b: Pick<Scope['binding'], 'network' | 'source_fingerprint' | 'contract_address'>, target: string): void {
    const evm = b.network.startsWith('ethereum-');
    const tron = b.network.startsWith('tron-');
    try {
        valid(typeof target === 'string' && target.length <= 90 && target !== b.contract_address &&
            !wallet.branches.some(branch => branch.addresses.includes(target)));
        if (evm) {
            valid(target.toLowerCase() !== feeAccounts(wallet).feeAddress.toLowerCase() && /^0x[0-9a-fA-F]{40}$/.test(target) &&
                getAddress(target) === target && BigInt(target) > 65535n && target.toLowerCase() !== contracts('mainnet').ethereum.toLowerCase());
        } else if (tron) {
            valid(target !== feeAccounts(wallet).tronFeeAddress && target !== contracts('mainnet').tron);
            tronAddressBytes(target);
        } else scriptFor(wallet.branches.find(branch => branch.fingerprint === b.source_fingerprint)!, target);
    } catch { throw new InputError('请使用独立且符合当前网络的总钱包地址。'); }
}

// Archived settings must remain verifiable without granting a new session.
export function verifySettings(wallet: PublicWallet, scope: Scope, settings: AutoSettings, digest: string): void {
    fields(settings, settingsKeys(settings));
    valid(digest === version(scope, settings));
    const { binding: b } = scope;
    const { target, nodeUrl } = settings;
    const policy = { ...settings, scope };
    if (settings.durationMinutes === 'continuous' || settings.durationMinutes === 'unattended') {
        // Restored online records are deliberately expired until the new device pairs.
        const end = scopeExpiry(scope);
        valid(!scope.offline && b.environment === 'mainnet' && (end === null || end === 0));
        if (scope.origin === 'local') valid(settings.durationMinutes === 'continuous');
        else assertMainnetOwner(b);
    } else range(settings.durationMinutes, 5, 1440);
    range(policy.intervalMinutes, 1, 60);
    range(policy.confirmations, Math.max(1, mainnetDepth(b.network)), 100000);
    range(policy.maxFeeBps, 1, 500);
    parseNodeUrl(nodeUrl);
    const token = b.asset === 'USDT';
    const evm = b.network.startsWith('ethereum-');
    const tron = b.network.startsWith('tron-');
    const utxo = b.network.startsWith('bitcoin-') || b.network.startsWith('litecoin-');
    valid(utxo || evm || tron);
    validateTarget(wallet, b, target);
    const amount = positive(policy.maxAmount);
    const cost = positive(policy.maxCost);
    const funding = positive(policy.maxFunding, true);
    const stake = positive(policy.maxDelegate, true);
    if (Object.hasOwn(settings, 'sponsorDelegate')) {
        const address = settings.sponsorDelegate;
        valid(b.environment === 'testnet' && b.network === 'ethereum-sepolia' && token &&
            !funding && settings.dailyFunding === '0' && settings.allowTopUp === undefined &&
            typeof address === 'string' && /^0x[0-9a-fA-F]{40}$/.test(address) && BigInt(address) > 65535n);
        try {
            valid(getAddress(address) === address && address !== target && address !== feeAccounts(wallet).feeAddress &&
                address.toLowerCase() !== contracts('mainnet').ethereum.toLowerCase() &&
                address !== getAddress(b.contract_address!) && !wallet.branches.some(branch => branch.addresses.includes(address)));
        } catch { throw new InputError('请使用独立的测试网代付合约地址。'); }
    }
    if (Object.hasOwn(settings, 'maxBandwidth')) {
        const bandwidth = positive(policy.maxBandwidth!, true);
        valid(tron && bandwidth <= 10000000000n && bandwidth % 1000000n === 0n);
    }
    for (const key of ['allowCreate', 'waitForResources'] as const) {
        if (Object.hasOwn(settings, key)) valid(tron && typeof settings[key] === 'boolean');
    }
    if (Object.hasOwn(settings, 'allowTopUp')) {
        valid(evm && token && typeof settings.allowTopUp === 'boolean' && (!settings.allowTopUp || funding > 0n));
    }
    const price = positive(policy.nativePrice, true);
    range(policy.maxRate, utxo ? 1 : 0, utxo ? 100000 : 0);
    if (positive(policy.minimum) > amount || amount > positive(policy.dailyAmount) || cost > positive(policy.dailyCost) ||
        funding > positive(policy.dailyFunding, true) || (!token && (price || funding || policy.dailyFunding !== '0')) ||
        (token && !price) || (stake && (!tron || stake > 10000000000n || stake % 1000000n)) ||
        cost > (evm ? 100000000000000000n : tron ? 200000000n : 100000000n) ||
        funding > (evm ? 50000000000000000n : 100000000n)) {
        throw new InputError('请检查最小金额、单笔及每日限额、手续费币种和补费授权。');
    }
    checkAmount(policy, policy.maxAmount);
}

export function amountOf(item: Item): string {
    valid(sweepEligible(item) && item.evidence.length <= 20);
    return item.evidence.reduce((total, e) => total + positive(e.units), 0n).toString();
}

export function checkAmount(policy: AutoSettings & { scope: Scope }, units: string): void {
    const amount = positive(units);
    if (amount < BigInt(policy.minimum) || amount > BigInt(policy.maxAmount)) throw new InputError('来款超出自动归集金额范围。');
    const token = policy.scope.binding.asset === 'USDT';
    const scale = token ? policy.scope.binding.network.startsWith('tron-') ? 1000000n : 1000000000000000000n : 1n;
    const price = token ? BigInt(policy.nativePrice) : 1n;
    if (BigInt(policy.maxCost) * 10000n * price > amount * BigInt(policy.maxFeeBps) * scale) {
        throw new InputError('按本次完整费用上限计算，手续费占比超过授权。');
    }
}
