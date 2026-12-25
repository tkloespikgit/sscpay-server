import { sha256 } from '@noble/hashes/sha2.js';
import { concatBytes, hexToBytes, utf8ToBytes } from '@noble/hashes/utils.js';
import { createBase58check } from '@scure/base';
import type { TronBlock, TronTx } from './tron.js';
import { InputError } from './wallet.js';

const base58 = createBase58check(sha256);

function check(value: unknown): asserts value {
    if (!value) throw new InputError('TRON 交易格式、金额或地址无效。');
}

export function tronAddressBytes(address: string): Uint8Array {
    check(typeof address === 'string' && /^T[1-9A-HJ-NP-Za-km-z]{33}$/.test(address));
    const account = base58.decode(address);
    check(account.length === 21 && account[0] === 0x41 && account.subarray(1).some(Boolean));
    return account;
}

// Only the positive int64 and length-delimited fields used by the supported TRON contracts.
function varint(value: bigint): Uint8Array {
    check(value >= 0n && value < 1n << 63n);
    const bytes = [];
    while (value >= 128n) {
        bytes.push(Number(value & 127n) | 128);
        value >>= 7n;
    }
    return Uint8Array.from([...bytes, Number(value)]);
}

export function integer(field: number, value: bigint): Uint8Array {
    return concatBytes(varint(BigInt(field * 8)), varint(value));
}

export function bytes(field: number, value: Uint8Array): Uint8Array {
    return concatBytes(varint(BigInt(field * 8 + 2)), varint(BigInt(value.length)), value);
}

export function contract(type: number, name: string, value: Uint8Array): Uint8Array {
    const parameter = concatBytes(bytes(1, utf8ToBytes('type.googleapis.com/protocol.' + name)), bytes(2, value));
    // Proto3 omits the default enum value (AccountCreateContract).
    return type === 0 ? bytes(2, parameter) : concatBytes(integer(1, BigInt(type)), bytes(2, parameter));
}

function operation(tx: TronTx): Uint8Array {
    const owner = bytes(1, tronAddressBytes(tx.from));
    const destination = tronAddressBytes(tx.to);
    check(tx.from !== tx.to && typeof tx.units === 'string');
    if (tx.step === 'create') {
        check(tx.units === '0');
        return contract(0, 'AccountCreateContract', concatBytes(owner, bytes(2, destination)));
    }
    check(/^[1-9]\d{0,77}$/.test(tx.units));
    const amount = BigInt(tx.units);
    switch (tx.step) {
        case 'activate':
        case 'fund':
        case 'refund':
            return contract(1, 'TransferContract', concatBytes(owner, bytes(2, destination), integer(3, amount)));
        case 'token': {
            // transfer(address,uint256) uses only the 20-byte account, without the TRON network prefix.
            check(amount < 1n << 256n);
            const data = concatBytes(hexToBytes('a9059cbb'), new Uint8Array(12), destination.subarray(1),
                hexToBytes(amount.toString(16).padStart(64, '0')));
            return contract(31, 'TriggerSmartContract', concatBytes(owner, bytes(2, tronAddressBytes(tx.contract)), bytes(4, data)));
        }
        case 'delegate':
        case 'reclaim':
        case 'delegateBandwidth':
        case 'reclaimBandwidth': {
            // ENERGY = 1, BANDWIDTH = 0 (omitted). Neither resource is locked.
            const energy = tx.step === 'delegate' || tx.step === 'reclaim';
            const resource = concatBytes(owner, energy ? integer(2, 1n) : new Uint8Array(), integer(3, amount), bytes(4, destination));
            return tx.step === 'delegate' || tx.step === 'delegateBandwidth' ? contract(57, 'DelegateResourceContract', resource)
                : contract(58, 'UnDelegateResourceContract', resource);
        }
        default:
            throw new InputError('不支持此 TRON 交易类型。');
    }
}

/** protocol.Transaction.raw is rebuilt locally. Never accept a node-provided wire payload. */
export function tronRawData(tx: TronTx): Uint8Array {
    check(typeof tx.feeLimit === 'string' && (tx.step === 'token' ? /^[1-9]\d{0,18}$/.test(tx.feeLimit) : tx.feeLimit === '0'));
    return tronTransactionData(tx.block, tx.timestamp, tx.expiration, operation(tx), BigInt(tx.feeLimit));
}

export function tronTransactionData({ hash, height }: TronBlock, timestamp: number, expiration: number,
    payload: Uint8Array, feeLimit = 0n): Uint8Array {
    check(Number.isSafeInteger(height) && height > 0 && typeof hash === 'string' && /^[a-f0-9]{64}$/.test(hash) &&
        hash.startsWith(height.toString(16).padStart(16, '0')));
    check(Number.isSafeInteger(timestamp) && timestamp > 0 && Number.isSafeInteger(expiration) && expiration > timestamp);
    return concatBytes(bytes(1, hexToBytes(hash.slice(12, 16))), bytes(4, hexToBytes(hash.slice(16, 32))),
        integer(8, BigInt(expiration)), bytes(11, payload), integer(14, BigInt(timestamp)),
        feeLimit ? integer(18, feeLimit) : new Uint8Array());
}

export function tronWire(rawData: Uint8Array, signature: Uint8Array): Uint8Array {
    check(signature.length === 65);
    return concatBytes(bytes(1, rawData), bytes(2, signature));
}

export function tronSize(tx: TronTx): number {
    return tronWire(tronRawData(tx), new Uint8Array(65)).length;
}
