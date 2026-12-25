import type { Scope } from '../contracts.js';
import { EthereumNode } from './evm-node.js';
import type { EvmProof } from './evm.js';
import { derivePublicAddress } from './hd.js';
import { mainnetDepth, tronMainnetGenesis } from './mainnet.js';
import type { NodeCredentials } from './node-credentials.js';
import { networkPreset } from './network-presets.js';
import type { LocalBoundary } from './previous-sweep.js';
import { hash, type Item, localRange, scopeOrigin, valid, verifyBinding } from './sync-protocol.js';
import { TronRpcNode } from './tron-node.js';
import { shastaGenesis } from './tron.js';
import { EsploraNode } from './utxo-node.js';
import { InputError, type PublicWallet } from './wallet.js';

export interface LocalReceipt {
    item: Item;
    proofs: EvmProof[];
    minimum: number;
}

export type { LocalBoundary } from './previous-sweep.js';
export type LocalPayment = EvmProof & { units: string };
export type LocalObservation = LocalPayment[] | 'empty' | 'pending' | 'unsupported';

function receipt(scope: Scope, index: number, address: string, observation: LocalObservation, minimum: number): LocalReceipt {
    const key = JSON.stringify([scope.id, index, address]);
    const item: Item = {
        index, address, ref: hash('local-address:' + key), request_ref: hash('local-receipt:' + key),
        version: 1, status: Array.isArray(observation) ? 'confirmed' : observation,
        credited: false, review: false, evidence: [],
    };
    const proofs: EvmProof[] = [];
    if (Array.isArray(observation)) {
        valid(observation.length > 0 && observation.length <= 20);
        const seen = new Set<string>();
        // A new query may return the same transaction set in another order.
        observation.sort((a, b) => a.height - b.height || a.tx_hash.localeCompare(b.tx_hash) ||
            a.position.localeCompare(b.position));
        for (const { units, tx_hash, position, height, block_hash } of observation) {
            const event = tx_hash + ':' + position;
            valid(!seen.has(event) && /^[1-9]\d{0,77}$/.test(units));
            seen.add(event);
            item.evidence.push({ tx_hash, position, units });
            proofs.push({ tx_hash, position, height, block_hash });
        }
    }
    return { item, proofs, minimum };
}

/** Read only locally derived children. No wallet identifiers, public branches or server credentials go to a node. */
export async function scanLocal(wallet: PublicWallet, scope: Scope, endpoint: string, first: number, last: number,
    signal: AbortSignal, boundaries?: ReadonlyMap<number, LocalBoundary>, credentials?: NodeCredentials): Promise<LocalReceipt[]> {
    if (!Number.isSafeInteger(first) || !Number.isSafeInteger(last) || first < 2 || last < first ||
        last > 2147483647 || last - first >= 100) throw new InputError('每批扫描 1 至 100 个地址，起始索引至少为 2。');
    signal.throwIfAborted();
    valid(scopeOrigin(scope) === 'local');
    const binding = verifyBinding(wallet, scope.binding, scope.origin);
    const range = localRange(binding);
    valid(first >= range.first && last <= range.last);
    const { network, contract_address, environment, asset } = binding;
    const branch = wallet.branches.find(b => binding.source_fingerprint === b.fingerprint);
    valid(branch);
    const minimum = Math.max(3, mainnetDepth(network));
    const results: LocalReceipt[] = [];
    const stop = new AbortController();
    const deadline = AbortSignal.any([stop.signal, signal]);
    try {
        // Bound simultaneous requests and keep each page on a recently validated chain head.
        for (let start = first; start <= last; start += 4) {
            deadline.throwIfAborted();
            const addresses = Array.from({ length: Math.min(last - start + 1, 4) },
                (_, offset) => derivePublicAddress(branch, start + offset));
            const previous = addresses.map((_, offset) => boundaries?.get(start + offset));
            let observations: LocalObservation[];
            if (network.startsWith('ethereum-')) {
                observations = await new EthereumNode(endpoint, deadline, credentials).discover(addresses, environment === 'mainnet',
                    asset === 'USDT' ? contract_address : null, minimum, previous);
            } else if (network.startsWith('tron-')) {
                valid(contract_address);
                observations = await new TronRpcNode(endpoint, deadline, credentials).discover(addresses, contract_address,
                    environment === 'mainnet' ? tronMainnetGenesis : shastaGenesis, minimum, previous);
            } else {
                observations = await new EsploraNode(endpoint, network, deadline, credentials).discover(addresses);
            }
            deadline.throwIfAborted();
            valid(observations.length === addresses.length);
            observations.forEach((result, offset) => results.push(receipt(scope, start + offset, addresses[offset]!, result, minimum)));
        }
        return results;
    } catch (error) {
        signal.throwIfAborted();
        if (error instanceof InputError) throw error;
        const service = networkPreset(network)?.tatumUrl === endpoint ? 'Tatum 节点和地址索引' :
            network.startsWith('tron-') ? 'TRON 节点及转账索引' :
            network.startsWith('ethereum-') ? '支持历史状态和最终确认的 Ethereum RPC' : 'Esplora 索引节点';
        throw new InputError('扫描未完成，请检查' + service + '以及网络连接。');
    } finally {
        stop.abort();
    }
}
