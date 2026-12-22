import { fields, valid } from './sync-protocol.js';

/** Last confirmed treasury transfer. Fee-account operations never advance this boundary. */
export interface LocalBoundary {
    height: number;
    blockHash: string;
    txid: string;
    remainingWei?: string;
    nonce?: number;
    startHeight?: number;
    consumed?: string[];
}

// An incoming transfer can be mined while the last signed sweep is waiting for its block.
// In that window only previously unspent transaction positions can enter the next round.
export function previousReceipts(previous: LocalBoundary, asset: 'eth' | 'erc20' | 'trc20',
    proofs: { tx_hash: string; position: string; height: number; block_hash: string }[] = []): Set<string> {
    fields(previous, ['height', 'blockHash', 'txid', 'startHeight', 'consumed', ...(asset === 'eth' ? ['remainingWei', 'nonce'] : [])]);
    const { height, blockHash, txid, remainingWei, nonce, startHeight, consumed } = previous;
    const pattern = asset === 'trc20' ? /^[0-9a-f]{64}$/ : /^0x[0-9a-f]{64}$/;
    valid(Number.isSafeInteger(height) && height > 0 && typeof blockHash === 'string' && pattern.test(blockHash) &&
        typeof txid === 'string' && pattern.test(txid) && !/^(0x)?0+$/.test(txid) && !/^(0x)?0+$/.test(blockHash));
    if (asset === 'eth') {
        valid(typeof remainingWei === 'string' && /^(0|[1-9]\d{0,77})$/.test(remainingWei) &&
            BigInt(remainingWei) < 1n << 256n && typeof nonce === 'number' && Number.isSafeInteger(nonce) && nonce > 0);
    }
    if (asset === 'trc20') valid(blockHash.startsWith(height.toString(16).padStart(16, '0')));
    valid(typeof startHeight === 'number' && Number.isSafeInteger(startHeight) && startHeight > 0 && startHeight <= height &&
        Array.isArray(consumed) && consumed.length > 0 && consumed.length <= 20);
    const spent = new Set<string>();
    const position = asset === 'eth' ? /^[0-9a-f]{64}:native:0$/ : /^[0-9a-f]{64}:log:(?:0|[1-9]\d{0,9})$/;
    for (const key of consumed) {
        valid(typeof key === 'string' && position.test(key));
        spent.add(key);
    }
    valid(spent.size === consumed.length);
    for (const proof of proofs) {
        valid(proof.height >= startHeight && (proof.height !== height || proof.block_hash === blockHash) &&
            !spent.has(proof.tx_hash + ':' + proof.position));
    }
    return spent;
}
