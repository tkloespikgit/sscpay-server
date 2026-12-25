import type { FeeSnapshot, ProfileAction, Result, WalletProfile } from '../contracts.js';
import { validateTarget } from './auto-policy.js';
import { maxTokenGas, nativeGas, sponsorOverhead } from './evm.js';
import { revokeGas } from './evm-revoke.js';
import { EthereumNode } from './evm-node.js';
import { tronMainnetGenesis } from './mainnet.js';
import { walletCredentials } from './node-credentials.js';
import { contracts } from './payment-config.js';
import type { WalletSync } from './sync.js';
import { fields, parseJson, valid } from './sync-protocol.js';
import { estimateCapacity } from './tron-capacity.js';
import { TronRpcNode } from './tron-node.js';
import { stakeAccount } from './tron-stake-node.js';
import { shastaGenesis } from './tron.js';
import { EsploraNode } from './utxo-node.js';
import { feeAccounts, InputError, type PublicWallet, restoreBackup, walletName } from './wallet.js';

type Context = WalletSync['profile'];

function checkSettings(settings: Omit<WalletProfile, 'targets'>): void {
    walletName(settings.name);
    for (const amount of [settings.lowEth, settings.lowTrx]) {
        valid(typeof amount === 'string' && /^(0|[1-9]\d{0,35})$/.test(amount));
    }
    valid(Number.isSafeInteger(settings.lowCapacity) && settings.lowCapacity >= 0 && settings.lowCapacity <= 1000000 &&
        [0, 5, 15, 30, 60].includes(settings.scanMinutes));
}

async function read(wallet: PublicWallet, { store, secrets }: Context): Promise<WalletProfile> {
    const { id, name } = wallet.summary;
    const sealed = store.profile(id);
    if (!sealed) return { name, lowEth: '0', lowTrx: '0', lowCapacity: 10, scanMinutes: 0, targets: [] };
    try {
        valid(await secrets.available());
        const entry = parseJson(await secrets.unseal(sealed));
        fields(entry, ['wallet', 'profile']);
        valid(entry.wallet === id);
        const profile = entry.profile as WalletProfile;
        fields(profile, ['name', 'lowEth', 'lowTrx', 'lowCapacity', 'scanMinutes', 'targets']);
        checkSettings(profile);
        valid(Array.isArray(profile.targets));
        for (const target of profile.targets) {
            fields(target, ['fingerprint', 'scope', 'address', 'note']);
            valid([target.fingerprint, target.scope, target.address, target.note].every(v => typeof v === 'string'));
            valid(wallet.branches.some(b => b.fingerprint === target.fingerprint));
        }
        return profile;
    } catch {
        throw new InputError('无法读取本机钱包设置，请核对系统密钥库。原设置已保留。');
    }
}

// Read-only estimates never enter a signing request or change an approved budget.
async function fees(wallet: PublicWallet, { network, nodeUrl }: Extract<ProfileAction, { kind: 'feeSnapshot' }>,
    { store, secrets, signal }: Context): Promise<FeeSnapshot> {
    valid(typeof nodeUrl === 'string' && wallet.branches.some(branch => branch.network === network));
    const mainnet = wallet.summary.environment === 'mainnet';
    const credentials = walletCredentials(store, secrets, wallet.summary.id);
    const timeout = AbortSignal.any([signal, AbortSignal.timeout(30000)]);
    if (network.startsWith('ethereum-')) {
        const data = await new EthereumNode(nodeUrl, timeout, credentials).feeBalance(mainnet, feeAccounts(wallet).feeAddress);
        // One standard top-up followed by the token transfer, or the maximum supported
        // test sponsorship including an unbatched revoke. Never use this as a quote.
        const gas = mainnet ? nativeGas + maxTokenGas : maxTokenGas + sponsorOverhead + revokeGas(1);
        const cost = BigInt(gas) * BigInt(data.rate);
        const capacity = cost > 0n ? BigInt(data.balance) / cost : null;
        return { ...data, capacity: capacity !== null && capacity <= Number.MAX_SAFE_INTEGER ? Number(capacity) : null,
            reason: '按当前费率上限、每地址 ' + gas + ' Gas 估算，未扣除在途占用或每日限额。' };
    }
    if (network.startsWith('tron-')) {
        const { tronFeeAddress } = feeAccounts(wallet);
        const genesis = mainnet ? tronMainnetGenesis : shastaGenesis;
        const rpc = await new TronRpcNode(nodeUrl, timeout, credentials).rpc(genesis);
        const account = await stakeAccount(rpc, tronFeeAddress, genesis);
        const contract = mainnet ? contracts('mainnet').tron : store.sources(wallet)
            .find(s => !s.offline && s.binding.network === network)?.binding.contract_address ?? null;
        const { count, reason } = estimateCapacity(account, tronFeeAddress, contract);
        const s = account.snapshot;
        return { balance: s.sun, capacity: count, reason, energy: s.energy, bandwidth: s.bandwidth + s.freeBandwidth,
            staked: String(BigInt(s.energyStaked) + BigInt(s.bandwidthStaked)) };
    }
    const rate = await new EsploraNode(nodeUrl, network, timeout, credentials).feeEstimate();
    return { rate: String(rate) };
}

export async function profileRequest(wallet: PublicWallet, backup: Uint8Array | undefined, action: ProfileAction,
    context: Context, active: () => boolean, warnFee?: (asset: 'ETH' | 'TRX') => void): Promise<Result> {
    const { store, secrets, signal } = context;
    const { id } = wallet.summary;
    if (action.kind === 'feeSnapshot') {
        fields(action, ['kind', 'network', 'nodeUrl']);
        try {
            const data = await fees(wallet, action, context);
            if (data.balance !== undefined && warnFee) {
                const settings = await read(wallet, context);
                const tron = action.network.startsWith('tron-');
                const low = BigInt(data.balance) < BigInt(tron ? settings.lowTrx : settings.lowEth);
                if (active() && !signal.aborted && (low || (data.capacity != null && data.capacity < settings.lowCapacity))) {
                    warnFee(tron ? 'TRX' : 'ETH');
                }
            }
            return { kind: 'feeSnapshot', data };
        } catch { throw new InputError('无法核实节点费率或专户状态，请检查网络、节点和调用额度。'); }
    }
    const profile = await read(wallet, context);
    if (action.kind === 'walletProfile') return { kind: 'walletProfile', profile };
    if (action.kind === 'saveProfile') {
        fields(action, ['kind', 'name', 'lowEth', 'lowTrx', 'lowCapacity', 'scanMinutes']);
        checkSettings(action);
        const { name, lowEth, lowTrx, lowCapacity, scanMinutes } = action;
        Object.assign(profile, { name: walletName(name), lowEth, lowTrx, lowCapacity, scanMinutes });
    } else {
        fields(action, ['kind', 'fingerprint', 'scope', 'address', 'confirm', 'note', 'password', 'passphrase']);
        const { fingerprint, scope, address, confirm, note } = action;
        const branch = wallet.branches.find(b => b.fingerprint === fingerprint);
        valid(backup && branch && typeof scope === 'string' && typeof address === 'string' && typeof note === 'string');
        if (address !== confirm) throw new InputError('两次填写的归集地址不一致。');
        const sources = store.sources(wallet).filter(s => !s.offline && s.binding.source_fingerprint === fingerprint);
        if (scope && !sources.some(s => s.id === scope)) throw new InputError('收款来源已变更，请重新选择。');
        if (address) {
            validateTarget(wallet, { network: branch.network, source_fingerprint: fingerprint, contract_address: null }, address);
            if (store.isOrderAddress(address) || store.sources(wallet).some(s => s.binding.contract_address?.toLowerCase() === address.toLowerCase())) {
                throw new InputError('归集目标不能是订单地址或代币合约。');
            }
        }
        const verified = await restoreBackup(backup, action.password, action.passphrase);
        valid(verified.summary.id === id);
        profile.targets = profile.targets.filter(t => t.fingerprint !== fingerprint || t.scope !== scope);
        if (address) profile.targets.push({ fingerprint, scope, address, note: note.trim() ? walletName(note) : '' });
    }
    if (!active() || signal.aborted) return { kind: 'locked' };
    try {
        valid(await secrets.available());
        const payload = JSON.stringify({ wallet: id, profile });
        const sealed = await secrets.seal(payload);
        valid(Buffer.isBuffer(sealed) && sealed.length && await secrets.unseal(sealed) === payload);
        if (!active() || signal.aborted) return { kind: 'locked' };
        store.saveProfile(id, sealed);
    } catch {
        throw new InputError('无法安全保存设置，请检查本机系统密钥库。');
    }
    return { kind: 'walletProfile', profile };
}
