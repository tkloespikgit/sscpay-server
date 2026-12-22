import { randomBytes } from 'node:crypto';
import { Address, NETWORK, OutScript, RawTx, TEST_NETWORK, Transaction } from '@scure/btc-signer';
import { makePolicy } from '../src/core/auto-policy.js';
import type { AutoGrantRequest, AutoSettings } from '../src/core/auto-types.js';
import { encryptBackup } from '../src/core/backup.js';
import type { EvmSignRequest } from '../src/core/evm.js';
import type { SignRequest } from '../src/core/sign-request.js';
import type { Binding, Item } from '../src/core/sync-protocol.js';
import { scopeId } from '../src/core/sync-store.js';
import { buildTronIntent } from '../src/core/tron-policy.js';
import { shastaGenesis, type TronSignRequest } from '../src/core/tron.js';
import { quoteSpend } from '../src/core/utxo-sign.js';
import { feeAccounts, newDraft } from '../src/core/wallet.js';
import { activateMainnet, mainnetDepth, tronMainnetGenesis } from '../src/core/mainnet.js';
import { contracts } from '../src/core/payment-config.js';

const setup = { name: '自动签名测试', environment: 'testnet', passphrase: 'offline-test' } as const;
const password = 'offline temporary tests only';
async function prepare(environment: 'testnet' | 'mainnet') {
    const wallet = newDraft({ ...setup, environment });
    const targetWallet = newDraft({ ...setup, environment });
    const backup = await encryptBackup(wallet.payload, password);
    return { wallet, targetWallet, backup };
}
const test = await prepare('testnet');
const live = await prepare('mainnet');
const origin = 'https://pay.example.test';

export function fixture(number: number, mainnet = false, durationMinutes: AutoSettings['durationMinutes'] = 15,
    owner: 'channel' | 'merchant' = 'channel') {
    const { wallet, targetWallet, backup } = mainnet ? live : test;
    const { feeAddress, tronFeeAddress } = feeAccounts(wallet);
    const branch = wallet.branches[number]!;
    const target = targetWallet.branches[number]!.addresses[0]!;
    const token = branch.asset === 'USDT';
    const tron = branch.network.startsWith('tron-');
    const utxo = number < 2;
    const maxCost = utxo ? '1000' : tron ? '10000000' : '300000000000000';
    const maxFunding = token ? tron ? '9000000' : '200000000000000' : '0';
    const nativePrice = token ? tron ? '100000' : '3000000000' : '0';
    const units = utxo ? '100000' : token ? '100000000' : '1000000000000000000';
    const merchantOwned = mainnet ? owner === 'merchant' : utxo;
    const binding: Binding = {
        ref: 'c'.repeat(64), version: 1, owner: merchantOwned ? 'merchant:7' : 'user:42',
        merchant_id: mainnet && owner === 'channel' ? 'channel' : '7', method_id: '21',
        environment: wallet.summary.environment, network: branch.network, asset: branch.asset, path: branch.path,
        script: branch.script, source_fingerprint: branch.fingerprint,
        contract_address: token ? mainnet ? contracts('mainnet')[tron ? 'tron' : 'ethereum'] : targetWallet.branches[number]!.addresses[1]! : null,
    };
    const scope = { binding, id: scopeId(wallet, origin, binding, false), origin, offline: false,
        timestamp: mainnet ? null : new Date(Date.now() + 3600000).toISOString() };
    if (mainnet) activateMainnet(scope, { auto: true, fund: token, delegate: false });
    const confirmations = Math.max(mainnetDepth(branch.network), 3);
    const policy = makePolicy(wallet, scope, {
        target, nodeUrl: 'https://node.example.test', minimum: '1', maxAmount: units, dailyAmount: units,
        maxCost, dailyCost: maxCost, maxFunding, dailyFunding: maxFunding, nativePrice, maxDelegate: '0',
        maxFeeBps: 300, maxRate: utxo ? 10 : 0, confirmations, intervalMinutes: 3, durationMinutes,
    });
    const key = randomBytes(32);
    const grant: AutoGrantRequest = { kind: 'autoGrant', policy, key: Buffer.from(key),
        backup: Buffer.from(backup), password, passphrase: setup.passphrase };
    const address = branch.addresses[2]!;
    const tx_hash = '1'.repeat(64);
    const position = token ? 'log:6' : 'native:0';
    const item: Item = { address, index: 2, ref: '2'.repeat(64), request_ref: '3'.repeat(64), version: 1,
        ...(binding.merchant_id === 'channel' ? { merchant_id: '7', assignment_id: '31' } : {}),
        status: 'credited', credited: true, review: false, evidence: [{ tx_hash, position, units }] };
    const common = { backup: Buffer.alloc(0), password: '', passphrase: '', expires: Date.now() + 120000 };
    const proof = { tx_hash, position, height: 123 };
    function bitcoin(): SignRequest {
        const params = mainnet ? (number === 0 ? NETWORK : { ...NETWORK, pubKeyHash: 0x30 }) : TEST_NETWORK;
        const previous = Transaction.fromRaw(RawTx.encode({
            version: 2, segwitFlag: false, witnesses: undefined, lockTime: 0,
            inputs: [{ txid: Buffer.alloc(32, 2), index: 1, finalScriptSig: Uint8Array.of(1), sequence: 0xffffffff }],
            outputs: [{ amount: BigInt(units), script: OutScript.encode(Address(params).decode(address)) }],
        }));
        const input = { txid: previous.id, vout: 0, units, address, index: 2, raw: previous.hex };
        const spend = { branch, inputs: [input], target, rate: 3, maxRate: 10, maxFee: maxCost };
        const evidence = [{ tx_hash: previous.id, position: 'vout:0', units }];
        return { ...common, scope, items: [{ ...item, evidence }], spend, quote: quoteSpend(spend) };
    }
    function ethereum(fund = false): EvmSignRequest {
        const maxFeePerGas = '2000000000';
        const maxPriorityFeePerGas = '1000000000';
        const sourceWei = fund ? '0' : token ? '180000000000000' : units;
        return { ...common, kind: 'evm', intent: {
            scope, item, minimum: Math.max(confirmations, 10), proofs: [{ ...proof, block_hash: '0x' + 'a'.repeat(64) }],
            step: fund ? 'fund' : token ? 'token' : 'eth', refund: false,
            target, feeAddress, contract: mainnet ? contracts('mainnet').ethereum : binding.contract_address,
            from: fund ? feeAddress : address, nonce: fund ? 12 : 3,
            snapshot: { sourceWei, tokenUnits: token ? units : '0', sourceNonce: 3, feeNonce: 12,
                feeWei: '1000000000000000', gasLimit: token ? 90000 : 21000, maxFeePerGas, maxPriorityFeePerGas },
            gasLimit: token && !fund ? 90000 : 21000, maxFeePerGas, maxPriorityFeePerGas,
            units: fund ? '180000000000000' : token ? units : '999958000000000000',
            maxCost, maxFunding, funded: '0', spent: '0',
        } };
    }
    function shasta(fund = false): TronSignRequest {
        const now = Date.now();
        const initialSun = fund ? '0' : '8000000';
        const intent = buildTronIntent({
            scope, item, target, minimum: confirmations, genesis: mainnet ? tronMainnetGenesis : shastaGenesis, feeAddress: tronFeeAddress,
            contract: binding.contract_address!, transferred: false, cleanup: false,
            proofs: [{ ...proof, block_hash: '000000000000007b' + 'a'.repeat(48) }],
        }, {
            block: { height: 400, hash: '0000000000000190' + 'd'.repeat(48), timestamp: now - 50000 },
            source: { active: true, sun: initialSun, bandwidth: 0, freeBandwidth: 600, energy: 0 },
            payer: { active: true, sun: '100000000', bandwidth: 0, freeBandwidth: 600, energy: 100000 },
            tokenUnits: units, energyRequired: 60000, energyPrice: 100, bandwidthPrice: 1000, activationFee: 1000000,
            activationBandwidthFee: 100000, activationBandwidthRate: 1, maxFeeLimit: '15000000000',
            delegatableSun: '0', delegatedSun: '0', totalEnergyLimit: '80000000000', totalEnergyWeight: '2000000000',
        }, { maxCost, maxFunding, maxDelegate: '0' }, {
            spent: '0', funded: '0', delegated: '0', didFund: false, didDelegate: false,
            didActivate: false, didReclaim: false, didRefund: false, initialSun, tokenFee: '0',
        }, now);
        return { ...common, kind: 'tron', intent };
    }
    return { grant, key, policy, bitcoin, ethereum, shasta };
}
