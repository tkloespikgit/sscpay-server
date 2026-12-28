import type { Summary } from './contracts.js';

const shapes = {
    grid: '<rect x="3" y="3" width="7" height="7" rx="1.4"/><rect x="14" y="3" width="7" height="7" rx="1.4"/><rect x="3" y="14" width="7" height="7" rx="1.4"/><rect x="14" y="14" width="7" height="7" rx="1.4"/>',
    arrow: 'M9 5l7 7-7 7',
    up: 'M6 15l6-6 6 6',
    node: '<rect x="3" y="3" width="18" height="7" rx="2"/><rect x="3" y="14" width="18" height="7" rx="2"/><path d="M7 6.5h.5M7 17.5h.5"/>',
    wallet: 'M20 8V5a2 2 0 0 0-2-2H6a3 3 0 0 0-3 3v12a3 3 0 0 0 3 3h13a2 2 0 0 0 2-2v-3M3 6a2 2 0 0 0 2 2h14a2 2 0 0 1 2 2v2m0 0h-5a2 2 0 0 0 0 4h5z',
    target: 'M4 7h16M4 17h16M17 4l3 3-3 3M7 14l-3 3 3 3',
    send: 'M21 3 3 10l7 3 4 8 7-18ZM10 13 21 3',
    scan: 'M8 3H5a2 2 0 0 0-2 2v3m13-5h3a2 2 0 0 1 2 2v3M3 16v3a2 2 0 0 0 2 2h3m8 0h3a2 2 0 0 0 2-2v-3M4 12h16',
    refresh: 'M20.5 11A8.5 8.5 0 1 0 18 18M20.5 4.5V11h-6.3',
    copy: '<rect x="8.5" y="8.5" width="12.5" height="12.5" rx="2"/><path d="M15 5V4a1.5 1.5 0 0 0-1.5-1.5h-9a2 2 0 0 0-2 2v9A1.5 1.5 0 0 0 4 15h1"/>',
    report: 'M3 3v16a2 2 0 0 0 2 2h16M8 15V9m5 6V5m5 10v-4',
    settings: '<path d="m10 2-.8 2.5-2 .9-2.2-.9-2.1 3.6L4.7 10v4l-1.8 1.9L5 19.5l2.2-.9 2 .9L10 22h4l.8-2.5 2-.9 2.2.9 2.1-3.6-1.8-1.9v-4l1.8-1.9L19 4.5l-2.2.9-2-.9L14 2Z"/><circle cx="12" cy="12" r="3.4"/>',
    bell: 'M6 9a6 6 0 0 1 12 0c0 7 3 6 3 8H3c0-2 3-1 3-8M10 20a2.3 2.3 0 0 0 4 0',
    clock: '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l4 2"/>',
    check: '<circle cx="12" cy="12" r="9"/><path d="m8.2 12 2.6 2.6 5-5"/>',
    lock: '<rect x="4.5" y="10" width="15" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3m-4 4v3"/>',
    shield: 'M12 2 4 5v6c0 5 4 9 8 11 4-2 8-6 8-11V5zM8.7 12l2.3 2.3 4.8-5',
    link: 'M9 15l6-6m-4-2 2.5-2.5a4.25 4.25 0 0 1 6 6L17 13M7 11l-2.5 2.5a4.25 4.25 0 0 0 6 6L13 17',
    info: '<circle cx="12" cy="12" r="9"/><path d="M12 11v5m0-9v.2"/>',
    exit: 'M10 3H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h5m-1-9h12m-5-5 5 5-5 5',
    stop: 'M8 2h8l6 6v8l-6 6H8l-6-6V8Z M12 7v6m0 3v.2',
    download: 'M12 3v12m-5-5 5 5 5-5M4 15v4a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-4',
    export: 'M12 15V3m-5 5 5-5 5 5M4 12v7a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-7',
    sliders: '<path d="M3 6h2m4 0h12M3 12h11m4 0h3M3 18h4m4 0h10"/><circle cx="7" cy="6" r="2"/><circle cx="16" cy="12" r="2"/><circle cx="9" cy="18" r="2"/>'
};

export type IconName = keyof typeof shapes;

// Only fixed SVG paths from the wallet design are inserted as markup.
export function icon(name: IconName, size = 18) {
    const node = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    const shape = shapes[name];
    for (const [k, v] of Object.entries({ 'aria-hidden': 'true', width: String(size), height: String(size),
        viewBox: '0 0 24 24', fill: 'none', stroke: 'currentColor', 'stroke-width': '1.8',
        'stroke-linecap': 'round', 'stroke-linejoin': 'round' })) node.setAttribute(k, v);
    node.innerHTML = shape.startsWith('<') ? shape : '<path d="' + shape + '"/>';
    return node;
}

const marks = {
    BTC: { color: '#f89a18',
        shape: '<text x="14" y="21" text-anchor="middle" fill="white" font-size="19" font-family="Arial" font-weight="700" transform="rotate(12 14 14)">₿</text>' },
    LTC: { color: '#4169af',
        shape: '<path d="M12.8 5h4.1l-2.1 8 3.6-1.4-.6 2.2-3.6 1.4-1 3.8h7.7l-.9 3H8l1.5-5.3-2.5 1 .6-2.3 2.5-1Z" fill="white"/>' },
    ETH: { color: '#607bea',
        shape: '<path d="m14 3-6.3 11 6.3 3.7 6.3-3.7Z M14 19l-6.3-3.7L14 25l6.3-9.7Z" fill="white"/><path d="M14 3v14.7l6.3-3.7ZM14 19v6l6.3-9.7Z" fill="#cfdaff"/>' },
    USDT: { color: '#079e80',
        shape: '<path d="M6 6h16v3H16v13h-4V9H6Z" fill="white"/><ellipse cx="14" cy="13.3" rx="9.6" ry="2.2" fill="none" stroke="white" stroke-width="1.2"/>' },
    TRX: { color: '#e74245',
        shape: '<path d="M4 4 20 7l4 4-10 14L4 4l12 8 4-5-6 18 2-13 8-1" stroke="white" stroke-width="1.8" stroke-linejoin="round" fill="none"/>' },
};

function mark(asset: keyof typeof marks) {
    const { color, shape } = marks[asset];
    return '<svg aria-hidden="true" viewBox="0 0 28 28"><circle cx="14" cy="14" r="14" fill="' + color + '"/>' + shape + '</svg>';
}

export const networkNames: Record<string, string> = {
    'bitcoin-mainnet': 'Bitcoin 主网', 'litecoin-mainnet': 'Litecoin 主网',
    'ethereum-mainnet': 'Ethereum 主网', 'tron-mainnet': 'TRON 主网',
    'bitcoin-testnet': 'Bitcoin Testnet3', 'litecoin-testnet': 'Litecoin Testnet',
    'ethereum-sepolia': 'Ethereum Sepolia', 'tron-shasta': 'TRON Shasta',
};

export function label(network: string, asset: string): string {
    return asset === 'USDT' ? (network.startsWith('tron-') ? 'USDT-TRC20' : 'USDT-ERC20') : asset;
}

export function coin(branch: Summary['branches'][number]) {
    const symbol = document.createElement('span');
    symbol.className = 'coin';
    symbol.innerHTML = mark(branch.asset);
    if (branch.asset === 'USDT') {
        const chain = document.createElement('span');
        chain.className = 'chain';
        chain.innerHTML = mark(branch.network.startsWith('tron-') ? 'TRX' : 'ETH');
        symbol.append(chain);
    }
    return symbol;
}
