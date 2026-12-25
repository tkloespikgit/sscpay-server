import { InputError } from './wallet.js';

type Read = (path: string, body?: object, fullBlock?: boolean) => Promise<string>;

export class TransactionMissing extends InputError {}

function check(ok: unknown): asserts ok {
    if (!ok) throw new InputError('无法核实 Tatum 节点响应，请核对网络后重试。');
}

function hash(value: unknown): string {
    check(typeof value === 'string' && /^[a-f0-9]{64}$/.test(value) && !/^0+$/.test(value));
    return value;
}

function record(value: unknown): Record<string, unknown> {
    check(typeof value === 'object' && value !== null && !Array.isArray(value));
    return value as Record<string, unknown>;
}

function integer(value: unknown): number {
    check(typeof value === 'number' && Number.isSafeInteger(value) && value >= 0);
    return value;
}

// One instance per operation. A lookup may report a missing transaction only
// through a matching Core RPC error, never via a timeout or HTTP 404.
export class TatumRpc {
    private sequence = 0;
    constructor(readonly read: Read, readonly network: string) {}

    private async call(method: string, params: unknown[]): Promise<unknown> {
        const id = ++this.sequence;
        const text = await this.read('', { jsonrpc: '2.0', method, params, id }, method === 'getrawtransaction');
        const reply = record(JSON.parse(text, (key: string, value: unknown, context?: { source?: string }) => {
            if ((method === 'gettxout' && key === 'value') || (method === 'estimatesmartfee' && key === 'feerate')) {
                check(typeof value === 'number' && context?.source);
                return context.source;
            }
            return value;
        }));
        // Older Core servers return the v1 envelope even for a v2 request.
        check(reply.id === id && (reply.jsonrpc === '2.0' || (!('jsonrpc' in reply) && 'error' in reply)));
        if (reply.error != null) {
            const error = record(reply.error);
            if (method === 'getrawtransaction' && params.length === 2 && reply.result == null && error.code === -5 &&
                typeof error.message === 'string' && /^No such mempool or blockchain transaction\.(?: Use gettransaction for wallet transactions\.)?$/.test(error.message)) {
                throw new TransactionMissing('节点未找到原交易。');
            }
            throw new InputError('Tatum 节点未能执行请求，请核对网络、节点权限与交易状态。');
        }
        check(Object.hasOwn(reply, 'result'));
        return reply.result;
    }

    async blockHash(height: number) {
        return hash(await this.call('getblockhash', [integer(height)]));
    }

    async bestHash() {
        return hash(await this.call('getbestblockhash', []));
    }

    async header(block: string) {
        const header = record(await this.call('getblockheader', [hash(block), true]));
        check(header.hash === block);
        return { id: block, height: integer(header.height), timestamp: integer(header.time) };
    }

    async feePerKiloByte() {
        const estimate = record(await this.call('estimatesmartfee', [6]));
        if (typeof estimate.feerate !== 'string' || (estimate.errors != null &&
            (!Array.isArray(estimate.errors) || estimate.errors.length))) {
            throw new InputError('Tatum 尚未提供有效的 6 区块费率，请稍后再试或更换节点。');
        }
        return estimate.feerate;
    }

    async proof(txid: string, blockHash: string) {
        const proof = await this.call('gettxoutproof', [[hash(txid)], hash(blockHash)]);
        check(typeof proof === 'string');
        return proof;
    }

    async raw(txid: string, blockHash: string) {
        const raw = await this.call('getrawtransaction', [hash(txid), false, hash(blockHash)]);
        check(typeof raw === 'string');
        return raw;
    }

    async transaction(txid: string) {
        const tx = record(await this.call('getrawtransaction', [hash(txid), true]));
        check(tx.txid === txid && typeof tx.hex === 'string' && tx.hex.length <= 1048576 && tx.hex.length % 2 === 0 &&
            /^[a-f0-9]+$/.test(tx.hex) && tx.in_active_chain !== false);
        if (!('blockhash' in tx)) {
            check(!('confirmations' in tx) || tx.confirmations === 0);
            return { raw: tx.hex, confirmations: 0, blockHash: null };
        }
        const confirmations = integer(tx.confirmations);
        check(confirmations > 0);
        return { raw: tx.hex, confirmations, blockHash: hash(tx.blockhash) };
    }

    async output(txid: string, vout: number, tip: string) {
        const value = await this.call('gettxout', [hash(txid), integer(vout), true]);
        if (value === null) return null;
        const out = record(value);
        const script = record(out.scriptPubKey).hex;
        check(out.bestblock === tip && typeof out.value === 'string' && typeof script === 'string' && out.coinbase === false);
        return { script, amount: out.value, confirmations: integer(out.confirmations) };
    }

    async broadcast(raw: string) {
        return hash(await this.call('sendrawtransaction', [raw]));
    }
}
