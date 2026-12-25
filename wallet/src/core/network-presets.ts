// Keep this literal valid JSON. Packaging removes the other environment's entries
// and retains just their URL digests to reject accidental use as custom nodes.
interface Preset { title: string; provider: string; url: string; tatumUrl?: string }
const catalog: { nodes: Record<string, Preset>; omitted: string[] } = {
    "nodes": {
        "bitcoin-mainnet": { "title": "BTC · 比特币主网", "provider": "Blockstream", "url": "https://blockstream.info/api", "tatumUrl": "https://bitcoin-mainnet.gateway.tatum.io" },
        "bitcoin-testnet": { "title": "BTC · Testnet3", "provider": "Blockstream", "url": "https://blockstream.info/testnet/api", "tatumUrl": "https://bitcoin-testnet.gateway.tatum.io" },
        "litecoin-mainnet": { "title": "LTC · 莱特币主网", "provider": "Litecoin Space", "url": "https://litecoinspace.org/api", "tatumUrl": "https://litecoin-mainnet.gateway.tatum.io" },
        "litecoin-testnet": { "title": "LTC · 莱特币测试网", "provider": "Litecoin Space", "url": "https://litecoinspace.org/testnet/api", "tatumUrl": "https://litecoin-testnet.gateway.tatum.io" },
        "ethereum-mainnet": { "title": "ETH / USDT-ERC20 · 以太坊主网", "provider": "PublicNode", "url": "https://ethereum-rpc.publicnode.com", "tatumUrl": "https://ethereum-mainnet.gateway.tatum.io" },
        "ethereum-sepolia": { "title": "ETH / USDT-ERC20 · Sepolia", "provider": "PublicNode", "url": "https://ethereum-sepolia-rpc.publicnode.com", "tatumUrl": "https://ethereum-sepolia.gateway.tatum.io" },
        "tron-mainnet": { "title": "USDT-TRC20 · 波场主网", "provider": "TronGrid", "url": "https://api.trongrid.io", "tatumUrl": "https://tron-mainnet.gateway.tatum.io" },
        "tron-shasta": { "title": "USDT-TRC20 · Shasta", "provider": "TronGrid", "url": "https://api.shasta.trongrid.io", "tatumUrl": "https://tron-shasta.gateway.tatum.io" }
    },
    "omitted": []
};

export function networkPreset(network: string) {
    return Object.hasOwn(catalog.nodes, network) ? catalog.nodes[network] : undefined;
}

export async function isOtherPreset(network: string, url: string): Promise<boolean> {
    const key = new URL(url).href.replace(/\/+$/, '');
    for (const [name, node] of Object.entries(catalog.nodes)) {
        if (node.url === key || node.tatumUrl === key) return name !== network;
    }
    if (!catalog.omitted.length) return false;
    const digest = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(key));
    return catalog.omitted.includes(Array.from(new Uint8Array(digest), byte => byte.toString(16).padStart(2, '0')).join(''));
}
