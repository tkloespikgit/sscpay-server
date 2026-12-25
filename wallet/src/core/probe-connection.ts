import { networkReader } from './balances.js';
import { networkGenesis } from './mainnet.js';
import type { NodeCredentials } from './node-credentials.js';
import { networkPreset } from './network-presets.js';
import { TatumRpc } from './tatum-rpc.js';
import { InputError } from './wallet.js';

/** Only check network identity. Address, payment and transaction checks still run on every operation. */
export async function checkConnection(network: string, nodeUrl: string, signal: AbortSignal, credentials?: NodeCredentials): Promise<void> {
    const deadline = AbortSignal.any([signal, AbortSignal.timeout(10_000)]);
    let matches = false;
    try {
        const read = await networkReader(network, nodeUrl, deadline, credentials);
        if (network === 'ethereum-mainnet' || network === 'ethereum-sepolia') {
            const reply = JSON.parse(await read('', { jsonrpc: '2.0', method: 'eth_chainId', params: [], id: 1 }));
            matches = reply.jsonrpc === '2.0' && reply.id === 1 && !('error' in reply)
                && reply.result === (network === 'ethereum-mainnet' ? '0x1' : '0xaa36a7');
        } else if (Object.hasOwn(networkGenesis, network)) {
            const expected = networkGenesis[network as keyof typeof networkGenesis];
            if (network.startsWith('tron-')) {
                const reply = JSON.parse(await read('/walletsolidity/getblock', { detail: false, id_or_num: '0' }));
                matches = !('Error' in reply) && reply.blockID === expected;
            } else if (nodeUrl === networkPreset(network)?.tatumUrl) {
                matches = await new TatumRpc(read, network).blockHash(0) === expected;
                // Some gateways also serve anonymous RPC. Verify the authenticated
                // index separately before replacing a working key, without sending an address.
                if (matches) {
                    const path = '/v4/data/blockchains/block/hash?chain=' + network + '&blockNumber=0';
                    const reply = JSON.parse(await read(path));
                    matches = reply?.hash === expected && !('error' in reply);
                }
            } else {
                matches = (await read('/block-height/0')).trim() === expected;
            }
        }
        deadline.throwIfAborted();
    } catch (error) {
        signal.throwIfAborted();
        if (error instanceof InputError) throw error;
        throw new InputError('连接失败或服务暂时限流。请稍后重试，或更换节点。');
    }
    if (!matches) throw new InputError('无法确认这是所选网络，请检查节点和网络是否匹配。');
}
