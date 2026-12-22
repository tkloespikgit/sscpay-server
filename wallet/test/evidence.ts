// Offline preflight for one ordinary testnet receipt, one sweep and a separate withdrawal.
// The operator supplies the digest from a separately verified package manifest.
import { readFileSync } from 'node:fs';
import { contracts } from '../src/core/payment-config.js';
import { readLocalFile } from '../src/core/local-file.js';
import { fields, hash, valid } from '../src/core/sync-protocol.js';
import { mainnetGenesis, tronMainnetGenesis } from '../src/core/mainnet.js';
import { shastaGenesis } from '../src/core/tron.js';

const version: string = JSON.parse(readFileSync(new URL('../../package.json', import.meta.url), 'utf8')).version;
export const networks = {
    BTC: ['bitcoin-testnet', '000000000933ea01ad0ee984209779baaec3ced90fa3f408719526f8d77f4943', 'BTC'],
    LTC: ['litecoin-testnet', '4966625a4b2851d9fdee139e56211a0d88575f59ed816ff5e6a63deb4e3e29a0', 'LTC'],
    ETH: ['ethereum-sepolia', '11155111', 'ETH'],
    'USDT-ERC20': ['ethereum-sepolia', '11155111', 'ETH'],
    'USDT-TRC20': ['tron-shasta', shastaGenesis, 'TRX'],
} as const;
const mainnets = {
    BTC: ['bitcoin-mainnet', mainnetGenesis['bitcoin-mainnet'], 'BTC'],
    LTC: ['litecoin-mainnet', mainnetGenesis['litecoin-mainnet'], 'LTC'],
    ETH: ['ethereum-mainnet', '1', 'ETH'],
    'USDT-ERC20': ['ethereum-mainnet', '1', 'ETH'],
    'USDT-TRC20': ['tron-mainnet', tronMainnetGenesis, 'TRX'],
} as const;
type Asset = keyof typeof networks;

function digest(value: unknown): asserts value is string {
    valid(typeof value === 'string' && /^[0-9a-f]{64}$/.test(value) && !/^0+$/.test(value));
}

function units(value: unknown): bigint {
    valid(typeof value === 'string' && /^(0|[1-9]\d{0,77})$/.test(value) && BigInt(value) < 2n ** 256n);
    return BigInt(value);
}

export function template(asset: Asset, archiveSha256: string, mainnet = false) {
    valid(Object.hasOwn(networks, asset));
    digest(archiveSha256);
    const [network, chainIdOrGenesis, feeAsset] = (mainnet ? mainnets : networks)[asset];
    return {
        format: mainnet ? 'sscpay-wallet-canary-v1' : 'sscpay-wallet-evidence-v1', version, archiveSha256, asset, network, chainIdOrGenesis, feeAsset,
        testContract: mainnet && asset.startsWith('USDT') ? contracts('mainnet')[asset === 'USDT-ERC20' ? 'ethereum' : 'tron'] : '', orderDigest: '', scopeDigest: '', callbackDigest: '', withdrawalTx: '',
        receiptTx: '', receiptHeight: '', receiptBlock: '', sweepTx: '', sweepHeight: '', sweepBlock: '',
        sourceBefore: '', sourceAfter: '', treasuryBefore: '', treasuryAfter: '', networkFee: '',
        ledgerBeforeDigest: '', ledgerAfterDigest: '', notificationsBefore: '', notificationsAfter: '',
        recoveryDigest: '', isolationDigest: '', feeReportDigest: '', operatorDigest: '', reviewerDigest: '',
        independentReviewDigest: '', unresolvedFindings: '', result: 'pending',
    };
}

export function review(asset: Asset, expectedDigest: string, text: string, mainnet = false) {
    const current = template(asset, expectedDigest, mainnet);
    const report: unknown = JSON.parse(text);
    fields(report, Object.keys(current));
    // No whitespace inside field values. This also rejects duplicate keys and unreviewed extra fields.
    valid(Object.values(report).every(v => typeof v === 'string') && JSON.stringify(report) === text.replace(/\s/g, ''));
    for (const key of ['format', 'version', 'asset', 'archiveSha256', 'network', 'chainIdOrGenesis', 'feeAsset'] as const) {
        valid(report[key] === current[key]);
    }
    const row = report as unknown as typeof current;
    const evm = row.network.startsWith('ethereum-');
    const token = asset.startsWith('USDT');
    if (mainnet) valid(row.testContract === current.testContract);
    else if (token) {
        valid(row.testContract.length > 0);
        contracts('testnet', { sepolia: evm ? row.testContract : '', shasta: evm ? '' : row.testContract });
    } else valid(row.testContract === '');
    for (const [name, value] of Object.entries(row)) {
        if (name.endsWith('Digest')) digest(value);
    }
    for (const hash of [row.receiptTx, row.receiptBlock, row.sweepTx, row.sweepBlock, row.withdrawalTx]) {
        valid(hash.startsWith('0x') === evm);
        digest(evm ? hash.slice(2) : hash);
    }
    valid(new Set([row.receiptTx, row.sweepTx, row.withdrawalTx, row.receiptBlock, row.sweepBlock]).size === 5);
    valid(units(row.receiptHeight) > 0n && units(row.receiptHeight) < units(row.sweepHeight));
    const debit = units(row.sourceBefore) - units(row.sourceAfter);
    const received = units(row.treasuryAfter) - units(row.treasuryBefore);
    const fee = units(row.networkFee);
    if (!token || evm) valid(fee > 0n);
    valid(received > 0n && debit === received + (token ? 0n : fee));
    valid(row.ledgerBeforeDigest === row.ledgerAfterDigest && units(row.notificationsBefore) === 1n &&
        row.notificationsBefore === row.notificationsAfter);
    valid(row.operatorDigest !== row.reviewerDigest && row.result === 'reviewed' && row.unresolvedFindings === '0');
    return row;
}

// Only merchant-owned wallets use deployment pins. It never writes config, contacts the server or enables funds movement.
export function approval(asset: Asset, archive: string, scope: string, testnet: string, canary?: string): string {
    valid(/^[1-9][0-9]{0,17}\.[1-9][0-9]{0,17}\.[0-9a-f]{64}$/.test(scope));
    const scopeDigest = scope.split('.')[2];
    digest(scopeDigest);
    const baseline = review(asset, archive, testnet);
    if (canary !== undefined) {
        const live = review(asset, archive, canary, true);
        valid(live.scopeDigest === scopeDigest && live.scopeDigest !== baseline.scopeDigest &&
            live.orderDigest !== baseline.orderDigest && live.independentReviewDigest !== baseline.independentReviewDigest &&
            live.receiptTx !== baseline.receiptTx && live.sweepTx !== baseline.sweepTx && live.withdrawalTx !== baseline.withdrawalTx);
    }
    return ['v1', version, asset.toLowerCase().replace('-', '_'), scope, archive, hash(testnet),
        canary === undefined ? '-' : hash(canary)].join(':');
}

if (import.meta.main) {
    const [command, asset, sha, path, testnetPath, canaryPath] = process.argv.slice(2);
    try {
        valid(asset && sha && Object.hasOwn(networks, asset));
        const read = async (file: string) => (await readLocalFile(file, 16384)).toString('utf8');
        if (['template', 'canary-template'].includes(command ?? '') && process.argv.length === 5) {
            console.log(JSON.stringify(template(asset as Asset, sha, command === 'canary-template'), null, 2));
        } else if (command === 'approve') {
            valid(path && testnetPath && [7, 8].includes(process.argv.length) && canaryPath !== '');
            console.log(approval(asset as Asset, sha, path, await read(testnetPath), canaryPath ? await read(canaryPath) : undefined));
        } else {
            valid(command === 'check' && path && process.argv.length === 6);
            review(asset as Asset, sha, await read(path));
            console.log(asset, '测试网证据字段及金额核对通过。仍需独立核实原件、链上事实与复核人身份。主网保持关闭。');
        }
    } catch {
        console.error('未通过。请核对资产、候选包摘要、测试链证据、费用、账务和独立复核。主网保持关闭。');
        process.exitCode = 1;
    }
}
