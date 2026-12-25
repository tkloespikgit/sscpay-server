import { networkPreset } from './network-presets.js';
import { fields, parseJson, valid } from './sync-protocol.js';
import type { SyncStore } from './sync-store.js';
import type { SecretStorage } from './sync.js';
import { InputError } from './wallet.js';

/** Resolve only inside the main process. Neither policy snapshots nor node URLs contain a key. */
export type NodeCredentials = (network: string) => Promise<string>;

export function checkApiKey(value: unknown): asserts value is string {
    if (typeof value !== 'string' || !/^[a-zA-Z0-9._~+/=-]{1,512}$/.test(value)) {
        throw new InputError('请填写有效的 Tatum API Key，不要包含空格或换行。');
    }
}

export async function openNode(secrets: SecretStorage, wallet: string, network: string, sealed: Buffer) {
    const entry = parseJson(await secrets.unseal(sealed));
    const preset = networkPreset(network);
    const keyed = !!preset?.tatumUrl && entry !== null && typeof entry === 'object' &&
        'nodeUrl' in entry && entry.nodeUrl === preset.tatumUrl;
    fields(entry, ['wallet', 'network', 'nodeUrl', ...(keyed ? ['apiKey'] : [])]);
    valid(entry.wallet === wallet && entry.network === network && typeof entry.nodeUrl === 'string');
    if (keyed) checkApiKey(entry.apiKey);
    return { nodeUrl: entry.nodeUrl, apiKey: entry.apiKey };
}

export function walletCredentials(store: SyncStore, secrets: SecretStorage, walletId: string): NodeCredentials {
    return async network => {
        try {
            const row = store.networkNodes(walletId).find(row => row.network === network);
            valid(row && await secrets.available());
            const { nodeUrl, apiKey } = await openNode(secrets, walletId, network, row.sealed);
            valid(nodeUrl === networkPreset(network)?.tatumUrl);
            checkApiKey(apiKey);
            return apiKey;
        } catch {
            throw new InputError('无法读取本钱包的 Tatum API Key，请检查系统密钥库或重新设置节点。');
        }
    };
}

/** Only these TRON methods and the fixed account index can receive the customer's key. */
const tronMethods = new Set([
    'broadcasthex', 'getaccount', 'getaccountresource', 'getblock', 'getcandelegatedmaxsize',
    'getchainparameters', 'getdelegatedresourcev2', 'gettransactionbyid', 'gettransactioncountbyblocknum',
    'gettransactioninfobyid', 'triggerconstantcontract',
]);

const utxoMethods = new Set([
    'getblockhash', 'getbestblockhash', 'getblockheader', 'getrawtransaction', 'gettxout',
    'gettxoutproof', 'estimatesmartfee', 'sendrawtransaction',
]);

// The index and Core gateway use different hosts. Bind both to the saved network
// before attaching a wallet key, even if an internal caller supplies a bad path.
function utxoIndexPath(network: string, path: string): boolean {
    const [route, query] = path.split('?');
    if (!route || !query || path !== route + '?' + query || !query.startsWith('chain=' + network + '&')) return false;
    const args = query.slice(('chain=' + network + '&').length);
    switch (route) {
        case '/v4/data/blockchains/block/hash': return args === 'blockNumber=0';
        case '/v4/data/blockchains/balance': return /^address=[A-Za-z0-9]{26,62}$/.test(args);
        case '/v4/data/utxos': return /^address=[A-Za-z0-9]{26,62}&totalValue=\d{1,8}\.\d{8}$/.test(args);
        case '/v4/data/blockchains/utxo/info': return /^hash=[0-9a-f]{64}&index=\d{1,9}$/.test(args);
        default: return false;
    }
}

export function tatumEndpoint(network: string, path: string, body?: object | string): string {
    const url = networkPreset(network)?.tatumUrl;
    valid(url && url === 'https://' + network + '.gateway.tatum.io');
    if (network.startsWith('bitcoin-') || network.startsWith('litecoin-')) {
        if (body === undefined) {
            valid(utxoIndexPath(network, path));
            return 'https://api.tatum.io' + path;
        }
        valid(path === '' && typeof body === 'object' && body !== null);
        fields(body, ['jsonrpc', 'id', 'method', 'params']);
        valid(body.jsonrpc === '2.0' && Number.isSafeInteger(body.id) && Array.isArray(body.params) &&
            typeof body.method === 'string' && utxoMethods.has(body.method));
        return url + '/';
    }
    if (network.startsWith('ethereum-')) {
        valid(path === '' && typeof body === 'object' && body !== null);
        return url + '/';
    }
    valid(network.startsWith('tron-'));
    if (body === undefined) {
        valid(/^\/v3\/tron\/transaction\/account\/T[1-9A-HJ-NP-Za-km-z]{33}\/trc20\?onlyTo=true&contractAddress=T[1-9A-HJ-NP-Za-km-z]{33}$/.test(path));
        return 'https://api.tatum.io' + path;
    }
    const method = /^\/wallet(?:solidity)?\/([a-z0-9]+)$/.exec(path)?.[1];
    valid(method && tronMethods.has(method) && typeof body === 'object' && body !== null);
    return url + path;
}
