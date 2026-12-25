import { createCipheriv, createDecipheriv, randomBytes } from 'node:crypto';
import { isDeepStrictEqual as same } from 'node:util';
import { HDKey } from '@scure/bip32';
import { mnemonicToSeedSync } from '@scure/bip39';
import { bip32Path } from '@scure/btc-signer';
import { amountOf, checkAmount, checkPolicy, checkPreview } from './auto-policy.js';
import type { AutoGrant, AutoGrantRequest, AutoPolicy, AutoSignRequest, ChainRequest, ChainSigned } from './auto-types.js';
import { verifyNodeUrl } from './balances.js';
import { checkEvmIntent, signEvmWithKey } from './evm-sign.js';
import { checkIntent } from './sign-request.js';
import { fields, valid } from './sync-protocol.js';
import { checkTronIntent, signTronWithKey } from './tron-sign.js';
import { signSpendWithBranch } from './utxo-sign.js';
import { feeAccounts, InputError, verifiedBackup, type PublicWallet } from './wallet.js';
import { feePath, versions, type Environment } from './hd.js';

const nonceSize = 12;
const tagSize = 16;
const keySize = 32;

// Every policy has a fresh wrapping key. Only explicitly unattended grants can be sealed for the next login.
function associatedData(policy: AutoPolicy): Buffer {
    return Buffer.from(JSON.stringify(['sscpay-auto-grant-v1', policy]));
}

function validate(wallet: PublicWallet, policy: AutoPolicy) {
    checkPolicy(wallet, policy);
    const branch = wallet.branches.find(b => b.fingerprint === policy.scope.binding.source_fingerprint);
    valid(branch && branch.xpub.startsWith(wallet.summary.environment === 'mainnet' ? 'xpub' : 'tpub'));
    return branch;
}

function payerPath(policy: AutoPolicy): string | null {
    const { asset, network, environment } = policy.scope.binding;
    if (policy.sponsorDelegate !== undefined) {
        valid(asset === 'USDT' && environment === 'testnet' && network === 'ethereum-sepolia' &&
            policy.maxFunding === '0' && policy.dailyFunding === '0' && policy.allowTopUp === undefined);
        return feePath(environment, 'ETH');
    }
    if (asset !== 'USDT' || (policy.maxFunding === '0' && policy.maxDelegate === '0' &&
        (policy.maxBandwidth ?? '0') === '0' && !policy.allowCreate)) return null;
    if (network === (environment === 'mainnet' ? 'ethereum-mainnet' : 'ethereum-sepolia')) return feePath(environment, 'ETH');
    valid(network === (environment === 'mainnet' ? 'tron-mainnet' : 'tron-shasta'));
    return feePath(environment, 'TRX');
}

// The receiving path is selected from a verified backup. The optional payer path ends at one leaf.
function deriveSecret(seed: Uint8Array, environment: Environment, path: string, expectedPublic?: string): Uint8Array {
    let key = HDKey.fromMasterSeed(seed, versions[environment]);
    try {
        for (const component of bip32Path(path)) {
            const parent = key;
            key = parent.deriveChild(component);
            parent.wipePrivateData();
            valid(key.index === component);
        }
        if (expectedPublic) valid(key.depth === 4 && key.publicExtendedKey === expectedPublic);
        const secret = key.privateKey;
        valid(secret);
        return secret;
    } finally {
        key.wipePrivateData();
    }
}

export async function autoGrant(request: AutoGrantRequest): Promise<AutoGrant> {
    const { key, policy, backup, password, passphrase } = request;
    let seed: Uint8Array | undefined;
    let receiving: Uint8Array | undefined;
    let payer: Uint8Array | undefined;
    try {
        fields(request, ['kind', 'policy', 'key', 'backup', 'password', 'passphrase']);
        valid(request.kind === 'autoGrant' && key instanceof Uint8Array && key.length === keySize && key.some(Boolean));
        await verifyNodeUrl(policy.scope.binding.network, policy.nodeUrl);
        const restored = await verifiedBackup(backup, password, passphrase);
        const branch = validate(restored, policy);
        checkPreview(policy);
        const { summary } = restored;
        const fees = feeAccounts(restored);
        const wallet: PublicWallet = { summary, branches: [branch],
            ...(summary.environment === 'mainnet' ? { mainnetFees: fees } : fees) };
        seed = mnemonicToSeedSync(restored.payload.phrase, passphrase);
        receiving = deriveSecret(seed, summary.environment, branch.path, branch.xpub);
        const path = payerPath(policy);
        if (path) payer = deriveSecret(seed, summary.environment, path);
        const nonce = randomBytes(nonceSize);
        const cipher = createCipheriv('aes-256-gcm', key, nonce, { authTagLength: tagSize });
        cipher.setAAD(associatedData(policy));
        const parts = [cipher.update(receiving)];
        if (payer) parts.push(cipher.update(payer));
        parts.push(cipher.update(JSON.stringify(wallet), 'utf8'), cipher.final());
        validate(wallet, policy);
        checkPreview(policy);
        return { sealed: Buffer.concat([nonce, cipher.getAuthTag(), ...parts]) };
    } catch {
        throw new InputError('无法建立本次自动归集授权。请检查钱包、密码、配对范围及策略。');
    } finally {
        seed?.fill(0);
        receiving?.fill(0);
        payer?.fill(0);
        if (key instanceof Uint8Array) key.fill(0);
        if (backup instanceof Uint8Array) backup.fill(0);
    }
}

function sign(wallet: PublicWallet, policy: AutoPolicy, receiving: HDKey, payer: Uint8Array | null, request: ChainRequest): ChainSigned {
    valid(request.backup instanceof Uint8Array && request.backup.length === 0 && request.password === '' && request.passphrase === '');
    const common = ['backup', 'password', 'passphrase', 'expires'];
    if (!('kind' in request)) {
        fields(request, [...common, 'scope', 'items', 'spend', 'quote']);
        const { spend, items } = request;
        valid(same(request.scope, policy.scope) && spend.target === policy.target && spend.maxRate === policy.maxRate &&
            spend.maxFee === policy.maxCost && items.length === 1 && same(checkIntent(wallet, request), request.quote));
        checkAmount(policy, amountOf(items[0]!));
        return signSpendWithBranch(spend, receiving);
    }
    fields(request, [...common, 'kind', 'intent']);
    const { intent } = request;
    valid(same(intent.scope, policy.scope) && intent.target === policy.target && intent.maxCost === policy.maxCost &&
        intent.maxFunding === policy.maxFunding && intent.minimum >= policy.confirmations);
    let usePayer: boolean;
    if (request.kind === 'evm') {
        valid(request.intent.allowTopUp === policy.allowTopUp && request.intent.sponsor?.delegate === policy.sponsorDelegate);
        checkEvmIntent(wallet, request.intent);
        usePayer = request.intent.step === 'fund';
    } else {
        valid(request.kind === 'tron' && request.intent.maxDelegate === policy.maxDelegate &&
            request.intent.maxBandwidth === policy.maxBandwidth && request.intent.allowCreate === policy.allowCreate &&
            request.intent.waitForResources === policy.waitForResources);
        checkTronIntent(wallet, request.intent);
        usePayer = request.intent.tx.from === request.intent.feeAddress;
    }
    checkAmount(policy, amountOf(intent.item));
    const sponsored = request.kind === 'evm' && request.intent.sponsor !== undefined;
    if ((usePayer || sponsored) && !payer) throw new InputError('未授权手续费账户。');
    const leaf = usePayer ? new HDKey({ privateKey: payer! }) : receiving.deriveChild(intent.item.index);
    let feeLeaf: HDKey | undefined;
    try {
        valid(usePayer || leaf.index === intent.item.index);
        if (sponsored) feeLeaf = new HDKey({ privateKey: payer! });
        return request.kind === 'evm' ? signEvmWithKey(request.intent, leaf, true, feeLeaf) : signTronWithKey(request, leaf);
    } finally {
        feeLeaf?.wipePrivateData();
        leaf.wipePrivateData();
    }
}

/** This one-shot process authenticates the policy and derives only keys for its fixed branch. */
export async function autoSign(input: AutoSignRequest): Promise<ChainSigned> {
    const { key, policy, sealed, request } = input;
    let plaintext: Buffer | undefined;
    let receiving: HDKey | undefined;
    try {
        fields(input, ['kind', 'key', 'sealed', 'policy', 'request']);
        await verifyNodeUrl(policy.scope.binding.network, policy.nodeUrl);
        const now = Date.now();
        valid(input.kind === 'autoSign' && key instanceof Uint8Array && key.length === keySize && key.some(Boolean) &&
            sealed instanceof Uint8Array && sealed.length <= 16384 && Number.isSafeInteger(request.expires) &&
            now < request.expires && request.expires <= now + 180000);
        const decipher = createDecipheriv('aes-256-gcm', key, sealed.subarray(0, nonceSize), { authTagLength: tagSize });
        decipher.setAAD(associatedData(policy));
        decipher.setAuthTag(sealed.subarray(nonceSize, nonceSize + tagSize));
        plaintext = decipher.update(sealed.subarray(nonceSize + tagSize));
        valid(decipher.final().length === 0);
        const payer = payerPath(policy) ? plaintext.subarray(keySize, keySize * 2) : null;
        const wallet: PublicWallet = JSON.parse(plaintext.toString('utf8', payer ? keySize * 2 : keySize));
        const branch = validate(wallet, policy);
        const version = versions[wallet.summary.environment];
        const pub = HDKey.fromExtendedKey(branch.xpub, version);
        const { chainCode, depth, index, parentFingerprint } = pub;
        valid(chainCode && depth === 4 && index === 0);
        receiving = new HDKey({ versions: version, chainCode, depth, index, parentFingerprint, privateKey: plaintext.subarray(0, keySize) });
        valid(receiving.publicExtendedKey === branch.xpub);
        const signed = sign(wallet, policy, receiving, payer, request);
        checkPolicy(wallet, policy);
        valid(Date.now() < request.expires);
        return signed;
    } catch {
        throw new InputError('自动签名未通过，请检查授权有效期、收款范围、交易和预算。');
    } finally {
        receiving?.wipePrivateData();
        plaintext?.fill(0);
        if (key instanceof Uint8Array) key.fill(0);
    }
}
