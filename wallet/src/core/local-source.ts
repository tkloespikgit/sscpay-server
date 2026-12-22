import type { Scope, SyncAction } from '../contracts.js';
import { contracts } from './payment-config.js';
import { hash, localRange, valid, verifyBinding, type Binding } from './sync-protocol.js';
import { scopeId } from './sync-store.js';
import { InputError, type PublicWallet } from './wallet.js';

export function localSource(wallet: PublicWallet, action: Extract<SyncAction, { kind: 'scanLocal' }>): Scope {
    const { first, last, fingerprint, contractAddress } = action;
    const branch = wallet.branches.find(b => b.fingerprint === fingerprint);
    valid(branch && typeof contractAddress === 'string');
    if (!Number.isSafeInteger(first) || !Number.isSafeInteger(last) || first < 2 || last < first ||
        last > 2147483647 || last - first >= 1000) {
        throw new InputError('请从索引 2 起选择连续的收款地址，每个范围最多 1000 个。');
    }
    const { asset, network, path, script } = branch;
    const { environment, id } = wallet.summary;
    const token = asset === 'USDT';
    const evm = network.startsWith('ethereum-');
    valid(token && environment === 'testnet' ? contractAddress.length > 0 : contractAddress === '');
    const contract = token ? (environment === 'mainnet' ? contracts(environment)[evm ? 'ethereum' : 'tron'] : contractAddress) : null;
    const method = first + '-' + last;
    const binding: Binding = {
        ref: hash(JSON.stringify(['local', id, fingerprint, method, contract])),
        owner: 'local:' + id, merchant_id: 'local', method_id: method, version: 1, environment, network, asset,
        source_fingerprint: fingerprint, path, script, contract_address: contract,
    };
    verifyBinding(wallet, binding, 'local');
    return { id: scopeId(wallet, 'local', binding, false), origin: 'local', binding, offline: false, timestamp: null };
}

export function checkRange(scope: Scope, sources: Scope[]): void {
    const { first, last } = localRange(scope.binding);
    for (const other of sources) {
        if (other.origin !== 'local' || other.id === scope.id ||
            other.binding.source_fingerprint !== scope.binding.source_fingerprint) continue;
        const range = localRange(other.binding);
        if (first <= range.last && last >= range.first) {
            throw new InputError('扫描范围与已有来源重叠。请刷新原范围或添加不重叠的范围。');
        }
    }
}
