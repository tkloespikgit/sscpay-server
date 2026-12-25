import { bytesToHex } from '@noble/hashes/utils.js';
import { Address, NETWORK, OutScript, TEST_NETWORK } from '@scure/btc-signer';
import { InputError } from './wallet.js';

export class TooManyOutputs extends InputError {}

export type TatumAddress = {
    balance: bigint;
    pending: boolean;
    outputs: { txid: string; vout: number; value: bigint; height: number }[];
};

function check(valid: unknown, message = 'Tatum 返回的地址、金额或未花费输出不一致，请重新核对。'): asserts valid {
    if (!valid) throw new InputError(message);
}

// Use the original JSON token, including scientific notation for small amounts.
export function tatumUnits(raw: string): bigint {
    check(typeof raw === 'string' && raw.length <= 96);
    const match = /^(0|[1-9]\d*)(?:\.(\d+))?(?:[eE]([+-]?\d+))?$/.exec(raw);
    check(match);
    const fraction = match[2] ?? '';
    const scale = 8 + Number(match[3] ?? '0') - fraction.length;
    check(Math.abs(scale) <= 96);
    const digits = BigInt(match[1]! + fraction);
    const factor = 10n ** BigInt(Math.abs(scale));
    if (scale >= 0) return digits * factor;
    check(digits % factor === 0n, 'Tatum 金额超过最小单位精度。');
    return digits / factor;
}

function integer(raw: unknown): bigint {
    check(typeof raw === 'string' && /^(0|[1-9]\d{0,77})$/.test(raw));
    return BigInt(raw);
}

// V4 BalanceUtxo specifies strings with integer examples. Non-zero balances
// require an explicit decimal point to switch the entire aggregate to coins.
function coinAmount(raw: unknown): bigint {
    check(typeof raw === 'string' && /^(0|[1-9]\d*)(?:\.\d+)?$/.test(raw));
    return tatumUnits(raw);
}

function parse(body: string, coins = false): unknown {
    try {
        return JSON.parse(body, (key: string, value: unknown, context?: { source?: string }) => {
            if (key === 'value') {
                check(typeof value === 'number' && context?.source);
                return coins ? tatumUnits(context.source) : integer(context.source);
            }
            if (key === 'index' || key === 'height') {
                check(typeof value === 'number' && Number.isSafeInteger(value) && String(value) === context?.source);
            }
            return value;
        });
    } catch {
        throw new InputError('Tatum 返回的数据格式或金额精度异常。');
    }
}

function object(value: unknown): Record<string, unknown> {
    check(value && typeof value === 'object' && !Array.isArray(value));
    return value as Record<string, unknown>;
}

function hash(value: unknown): string {
    check(typeof value === 'string' && /^(?:0x)?[0-9a-f]{64}$/i.test(value));
    const txid = value.slice(-64).toLowerCase();
    check(!/^0+$/.test(txid));
    return txid;
}

export function tatumAddressScript(network: string, address: string): string {
    check(typeof network === 'string' && /^(bitcoin|litecoin)-(mainnet|testnet)$/.test(network) &&
        typeof address === 'string' && /^[A-Za-z0-9]{26,62}$/.test(address));
    const btc = network.startsWith('bitcoin-');
    const params = network.endsWith('-testnet') ? TEST_NETWORK : btc ? NETWORK : { ...NETWORK, pubKeyHash: 0x30 };
    try {
        const coder = Address(params);
        const decoded = coder.decode(address);
        check((decoded.type === 'pkh' || (btc && decoded.type === 'wpkh')) && coder.encode(decoded) === address);
        return bytesToHex(OutScript.encode(decoded));
    } catch {
        throw new InputError('请核对 Tatum 网络与收款地址。');
    }
}

// The v4 balance aggregates include pending flows in incoming/outgoing only.
// The UTXO list quotes whole coins, while UTXO info identifies the output in satoshis.
export async function tatumAddress(read: (path: string) => Promise<string>, network: string, address: string,
    maxOutputs = 500): Promise<TatumAddress> {
    check(Number.isSafeInteger(maxOutputs) && maxOutputs > 0 && maxOutputs <= 500);
    const script = tatumAddressScript(network, address);
    const account = '?chain=' + network + '&address=' + address;
    const row = object(parse(await read('/v4/data/blockchains/balance' + account)));
    check((row.chain === undefined || row.chain === network) && (row.address === undefined || row.address === address));
    // Zero has the same unit value either way, including when only a pending flow is fractional.
    const amount = typeof row.balance === 'string' && (row.balance.includes('.') || row.balance === '0')
        ? coinAmount : integer;
    const balance = amount(row.balance);
    const incoming = amount(row.incoming);
    const outgoing = amount(row.outgoing);
    const received = amount(row.incomingPending);
    const sent = amount(row.outgoingPending);
    const limit = network.startsWith('bitcoin-') ? 2100000000000000n : 8400000000000000n;
    check(incoming >= received && outgoing >= sent && balance <= limit &&
        balance === (incoming - received) - (outgoing - sent));
    if (received || sent) return { balance, pending: true, outputs: [] };
    if (!balance) return { balance, pending: false, outputs: [] };

    // This endpoint selects up to totalValue, not by page. Demand full coverage before looking up any input.
    const total = String(balance).padStart(9, '0');
    const path = '/v4/data/utxos' + account + '&totalValue=' + total.slice(0, -8) + '.' + total.slice(-8);
    const items = parse(await read(path), true);
    check(Array.isArray(items) && items.length > 0, '未花费输出缺失，请核对地址。');
    if (items.length > maxOutputs) throw new TooManyOutputs('未花费输出超过本次查询上限，请核对地址。');
    const seen = new Set<string>();
    const candidates = items.map(item => {
        const output = object(item);
        const { index: vout, value, valueAsString } = output;
        check(output.chain === network && output.address === address);
        const txid = hash(output.txHash);
        check(typeof vout === 'number' && vout >= 0 && vout <= 999999999);
        const key = txid + ':' + vout;
        check(!seen.has(key));
        seen.add(key);
        check(typeof value === 'bigint' && value > 0n && typeof valueAsString === 'string' &&
            tatumUnits(valueAsString) === value);
        return { txid, vout, value };
    });
    check(candidates.reduce((sum, output) => sum + output.value, 0n) === balance,
        'Tatum 地址余额与未花费输出合计不符，请重新查询。');

    const outputs: TatumAddress['outputs'] = [];
    for (const output of candidates) {
        // A spent output may return HTTP 403. Propagate every read failure, never skip a missing input.
        const details = object(parse(await read('/v4/data/blockchains/utxo/info?chain=' + network +
            '&hash=' + output.txid + '&index=' + output.vout)));
        check((details.chain === undefined || details.chain === network) && hash(details.hash) === output.txid &&
            details.index === output.vout && details.address === address &&
            details.value === output.value && typeof details.script === 'string' && details.script.toLowerCase() === script);
        const height = details.height;
        if (height === -1) return { balance, pending: true, outputs: [] };
        check(typeof height === 'number' && height > 0);
        outputs.push({ ...output, height });
    }
    return { balance, pending: false, outputs };
}
