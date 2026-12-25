import { HDKey } from '@scure/bip32';
import { mnemonicToSeedSync } from '@scure/bip39';
import { bip32Path } from '@scure/btc-signer';
import { computeAddress, getAddress, hexlify, Interface, keccak256, SigningKey, Transaction } from 'ethers';
import { assertEvmAllowed, evmChainId } from './evm-network.js';
import { revokeGas } from './evm-revoke.js';
import { revokeAuthorization } from './evm-revoke-sign.js';
import { signSponsored, verifySponsored } from './evm-sponsor.js';
import { maxFundingGas, nativeGas, sponsorLifetime, tokenGasAllowed, type EvmIntent, type EvmSigned, type EvmSignRequest } from './evm.js';
import { feePath, normalizeMnemonic, type Environment } from './hd.js';
import { contracts } from './payment-config.js';
import { previousReceipts } from './previous-sweep.js';
import { fields, pairingCurrent, ref, scopeExpiry, scopeOrigin, sweepEligible, verifyBinding, verifyItem } from './sync-protocol.js';
import { scopeId } from './sync-store.js';
import { checkPassphrase, feeAccounts, InputError, verifiedBackup, type PublicWallet } from './wallet.js';

const token = new Interface(['function transfer(address recipient, uint256 amount)']);

function check(value: unknown, message = '归集范围、收款证据或交易参数与授权不符。'): asserts value {
    if (!value) throw new InputError(message);
}

function guarded<T>(operation: () => T): T {
    try {
        return operation();
    } catch (error) {
        if (error instanceof InputError) throw error;
        throw new InputError('无法核验 Ethereum 交易或签名。');
    }
}

// Only the verified receiving branch or a local, hardened fee path may reach this function.
function withKey<T>(phrase: string, passphrase: string, path: string, use: (key: HDKey) => T): T {
    checkPassphrase(passphrase);
    const seed = mnemonicToSeedSync(normalizeMnemonic(phrase), passphrase);
    let key: HDKey | undefined;
    try {
        key = HDKey.fromMasterSeed(seed);
        for (const part of bip32Path(path)) {
            const parent: HDKey = key;
            key = parent.deriveChild(part);
            parent.wipePrivateData();
            check(key.index === part);
        }
        return use(key);
    } finally {
        key?.wipePrivateData();
        seed.fill(0);
    }
}

export function withSepoliaFeeKey<T>(phrase: string, passphrase: string, use: (secret: Uint8Array) => T): T {
    return withKey(phrase, passphrase, feePath('testnet', 'ETH'), key => {
        const secret = key.privateKey;
        check(secret);
        try { return use(secret); } finally { secret.fill(0); }
    });
}

export function feeAddress(phrase: string, passphrase: string, environment: Environment = 'testnet'): string {
    return guarded(() => withKey(phrase, passphrase, feePath(environment, 'ETH'), key => computeAddress(hexlify(key.publicKey!))));
}

function amount(value: string): bigint {
    check(typeof value === 'string' && /^(0|[1-9]\d{0,77})$/.test(value));
    const result = BigInt(value);
    check(result < 1n << 256n);
    return result;
}

function approvedUnits(intent: EvmIntent): bigint {
    const { item, proofs } = intent;
    check(sweepEligible(item));
    check(Array.isArray(proofs) && proofs.length > 0 && proofs.length <= 20 && proofs.length === item.evidence.length);
    const positions = new Set<string>();
    const blocks = new Map<string, string>();
    const heights = new Map<number, string>();
    let total = 0n;
    for (const [i, event] of item.evidence.entries()) {
        const proof = proofs[i]!;
        fields(proof, ['tx_hash', 'position', 'height', 'block_hash']);
        ref(proof.tx_hash);
        check(proof.tx_hash === event.tx_hash && !/^0+$/.test(proof.tx_hash) && proof.position === event.position);
        const position = event.tx_hash + ':' + event.position;
        check(!positions.has(position));
        positions.add(position);
        check(intent.step === 'eth' ? event.position === 'native:0' : /^log:(0|[1-9]\d{0,9})$/.test(event.position));
        check(Number.isSafeInteger(proof.height) && proof.height > 0 && /^0x[0-9a-f]{64}$/.test(proof.block_hash) &&
            !/^0x0+$/.test(proof.block_hash));
        const location = proof.height + ':' + proof.block_hash;
        check((blocks.get(proof.tx_hash) ?? location) === location && (heights.get(proof.height) ?? proof.block_hash) === proof.block_hash);
        blocks.set(proof.tx_hash, location);
        heights.set(proof.height, proof.block_hash);
        total += amount(event.units);
    }
    check(total > 0n && total < 1n << 256n);
    return total;
}

function address(value: string): void {
    check(typeof value === 'string' && /^0x[0-9a-fA-F]{40}$/.test(value) && getAddress(value) === value && BigInt(value) > 65535n,
        '请核对 EIP-55 校验地址，不能使用零地址或保留地址。');
}

function checkDeadline(deadline: number): void {
    const now = Math.floor(Date.now() / 1000);
    check(deadline > now && deadline <= now + sponsorLifetime, '代付归集授权须在未来 15 分钟内到期。');
}

// Validate both formats here. A sponsored transaction needs a separate signature from the receiving address.
function transaction(intent: EvmIntent, archive = false): Transaction | null {
    fields(intent, ['scope', 'item', 'proofs', 'minimum', 'target', 'feeAddress', 'contract', 'refund',
        'step', 'snapshot', 'gasLimit', 'maxFeePerGas', 'maxPriorityFeePerGas', 'from', 'nonce', 'units',
        'maxCost', 'maxFunding', 'funded', 'spent', ...(intent.previousSweep ? ['previousSweep'] : []),
        ...(intent.allowTopUp === undefined ? [] : ['allowTopUp']), ...(intent.sponsor === undefined ? [] : ['sponsor'])]);
    const { scope, step, snapshot, target, item, gasLimit, nonce, from, contract, sponsor } = intent;
    const { binding } = scope;
    const chainId = evmChainId(intent);
    check(['eth', 'fund', 'token', 'refund'].includes(step) && intent.refund === (step === 'refund'));
    check(binding.asset === (step === 'eth' ? 'ETH' : 'USDT'));
    address(item.address);
    address(intent.feeAddress);
    address(target);
    const parties = [item.address, intent.feeAddress, target];
    if (contract !== null) parties.push(getAddress(contract));
    if (sponsor !== undefined) {
        fields(sponsor, ['delegate', 'deadline']);
        check(binding.environment === 'testnet' && binding.network === 'ethereum-sepolia' && step === 'token' &&
            intent.allowTopUp === undefined && intent.maxFunding === '0' && intent.funded === '0' && intent.spent === '0',
        '代付仅限 Sepolia USDT 转出，不能与补费合用。');
        address(sponsor.delegate);
        check(sponsor.delegate.toLowerCase() !== contracts('mainnet').ethereum);
        parties.push(sponsor.delegate);
        check(Number.isSafeInteger(sponsor.deadline) && sponsor.deadline > 0);
        if (!archive) checkDeadline(sponsor.deadline);
    }
    check(new Set(parties).size === parties.length);
    const approved = approvedUnits(intent);
    if (intent.previousSweep) previousReceipts(intent.previousSweep, step === 'eth' ? 'eth' : 'erc20', intent.proofs);
    const fundingGas = snapshot.fundingGasLimit ?? nativeGas;
    fields(snapshot, ['sourceWei', 'tokenUnits', 'sourceNonce', 'feeWei', 'feeNonce', 'gasLimit', 'maxFeePerGas', 'maxPriorityFeePerGas',
        ...(snapshot.fundingGasLimit === undefined ? [] : ['fundingGasLimit'])]);
    const source = amount(snapshot.sourceWei);
    const tokens = amount(snapshot.tokenUnits);
    const reserve = amount(snapshot.feeWei);
    check([snapshot.sourceNonce, snapshot.feeNonce].every(n => Number.isSafeInteger(n) && n >= 0));
    const paysFee = step === 'fund' || sponsor !== undefined;
    check(from === (paysFee ? intent.feeAddress : item.address) &&
        nonce === (paysFee ? snapshot.feeNonce : snapshot.sourceNonce));
    const maxFeePerGas = amount(intent.maxFeePerGas);
    const maxPriorityFeePerGas = amount(intent.maxPriorityFeePerGas);
    check(maxFeePerGas <= 500000000000n && maxPriorityFeePerGas > 0n && maxPriorityFeePerGas <= maxFeePerGas &&
        intent.maxFeePerGas === snapshot.maxFeePerGas && intent.maxPriorityFeePerGas === snapshot.maxPriorityFeePerGas);
    check(step === 'token' || step === 'fund'
        ? tokenGasAllowed(snapshot.gasLimit, !!sponsor) : snapshot.gasLimit === nativeGas);
    check(snapshot.fundingGasLimit === undefined ||
        (step === 'fund' && Number.isSafeInteger(fundingGas) && fundingGas > nativeGas && fundingGas <= maxFundingGas));
    check(gasLimit === (step === 'fund' ? fundingGas : snapshot.gasLimit));
    const fee = maxFeePerGas * BigInt(gasLimit);
    const nextFee = step === 'fund' ? BigInt(snapshot.gasLimit) * maxFeePerGas : 0n;
    const maxCost = amount(intent.maxCost);
    const maxFunding = amount(intent.maxFunding);
    check(intent.allowTopUp === undefined || (typeof intent.allowTopUp === 'boolean' && binding.asset === 'USDT' &&
        (!intent.allowTopUp || maxFunding > 0n)));
    const funded = amount(intent.funded);
    const spent = amount(intent.spent);
    const units = amount(intent.units);
    check(units > 0n && maxCost <= 100000000000000000n && maxFunding <= 50000000000000000n &&
        funded <= maxFunding && fee + nextFee + spent <= maxCost, 'Gas 或补费超出本次授权预算。');
    if (sponsor) {
        const total = fee + BigInt(revokeGas(1)) * maxFeePerGas;
        check(tokens === approved && units === tokens && reserve >= total && maxCost >= total,
            '代币金额与凭证不符，或代付专户余额及预算不足以覆盖归集和撤销。');
        return null;
    }
    let to = target;
    let data = '0x';
    let value = units;
    if (step === 'eth') {
        const previous = intent.previousSweep;
        check((!previous || previous.nonce === nonce) && source === approved + BigInt(previous?.remainingWei ?? '0') &&
            tokens === 0n && !funded && units + fee === approved && fee * 20n <= approved,
            'ETH 余额与核准来款不符、有待归集代币，或手续费超过余额的 5%。');
    } else if (step === 'fund') {
        const first = !funded && !spent;
        const topUp = intent.allowTopUp === true && funded > 0n && funded <= source && spent > 0n;
        check(tokens === approved && (first || topUp) && source + units === nextFee &&
            funded + units <= maxFunding && units + fee <= reserve, '补费须在累计授权额度内，且金额必须等于本次代币转账的 Gas 缺口。');
        to = item.address;
    } else if (step === 'token') {
        check(tokens === approved && units === tokens && source >= fee);
        to = getAddress(contract!);
        value = 0n;
        data = token.encodeFunctionData('transfer', [target, units]);
    } else {
        check(spent > 0n && tokens === 0n && source <= funded && units + fee === source && units > fee,
            '余费来源无法确认或不足以经济回收。');
        to = intent.feeAddress;
    }
    return Transaction.from({ type: 2, chainId, nonce, to, value, data, gasLimit, maxFeePerGas, maxPriorityFeePerGas, accessList: [] });
}

function checkWallet(wallet: PublicWallet, intent: EvmIntent): void {
    guarded(() => {
        const { scope, item } = intent;
        const binding = verifyBinding(wallet, scope.binding, scope.origin);
        scopeExpiry(scope);
        check(feeAccounts(wallet).feeAddress === intent.feeAddress &&
            scope.id === scopeId(wallet, scopeOrigin(scope), binding, false));
        verifyItem(wallet, binding, item);
        check(!wallet.branches.some(branch => branch.addresses.includes(intent.target)), '总钱包不能使用本钱包的核对地址。');
        if (intent.sponsor) {
            const { delegate } = intent.sponsor;
            check(!wallet.summary.branches.some(branch => branch.addresses.includes(delegate) || branch.addresses.includes(intent.target)),
                '代付合约和总钱包不能使用本钱包的核对地址。');
        }
    });
}

export function checkEvmIntent(wallet: PublicWallet, intent: EvmIntent): void {
    checkWallet(wallet, intent);
    assertEvmAllowed(intent.scope, intent.step);
    guarded(() => transaction(intent));
}

// Viewing a sealed archive does not authorize re-signing or broadcasting it.
export function verifyEvmArchive(wallet: PublicWallet, intent: EvmIntent, signed: EvmSigned): void {
    checkWallet(wallet, intent);
    verifyEvm(intent, signed);
}

export function verifyEvm(intent: EvmIntent, signed: EvmSigned): void {
    guarded(() => {
        const expected = transaction(intent, true);
        fields(signed, ['raw', 'txid']);
        if (!expected) return verifySponsored(intent, signed);
        check(typeof signed.raw === 'string' && /^0x02[0-9a-f]{2,1024}$/.test(signed.raw) && signed.txid === keccak256(signed.raw));
        const tx = Transaction.from(signed.raw);
        check(tx.serialized === signed.raw && tx.unsignedSerialized === expected.unsignedSerialized &&
            tx.hash === signed.txid && tx.from === intent.from, '已签名交易与本次授权不符。');
    });
}

/** Each key is a single leaf. Only a sponsored transaction may receive both leaves. */
export function signEvmWithKey(intent: EvmIntent, key: HDKey, automatic = true, payer?: HDKey): EvmSigned {
    return guarded(() => {
        assertEvmAllowed(intent.scope, intent.step, automatic);
        const tx = transaction(intent);
        const secret = key.privateKey;
        const feeSecret = payer?.privateKey;
        try {
            if (!tx) {
                check(intent.sponsor && secret && key.publicKey && computeAddress(hexlify(key.publicKey)) === intent.item.address &&
                    feeSecret && payer?.publicKey && computeAddress(hexlify(payer.publicKey)) === intent.feeAddress);
                const signed = signSponsored(intent, secret, feeSecret);
                verifyEvm(intent, signed);
                checkDeadline(intent.sponsor.deadline);
                return { ...signed, revokeSignature: revokeAuthorization(intent, secret) };
            }
            check(!payer && secret && key.publicKey && computeAddress(hexlify(key.publicKey)) === intent.from);
            tx.signature = new SigningKey(secret).sign(tx.unsignedHash);
            const signed = { raw: tx.serialized, txid: keccak256(tx.serialized) };
            verifyEvm(intent, signed);
            return signed;
        } finally {
            secret?.fill(0);
            feeSecret?.fill(0);
        }
    });
}

export async function signEvm(request: EvmSignRequest): Promise<EvmSigned> {
    try {
        check(request.kind === 'evm' && Number.isSafeInteger(request.expires) &&
            request.expires > Date.now() && request.expires <= Date.now() + 180000);
        const wallet = await verifiedBackup(request.backup, request.password, request.passphrase);
        const { intent } = request;
        checkEvmIntent(wallet, intent);
        return guarded(() => {
            check(request.expires > Date.now() && pairingCurrent(intent.scope));
            const path = intent.step === 'fund' ? feePath(wallet.summary.environment, 'ETH')
                : intent.scope.binding.path + '/' + intent.item.index;
            const signed = withKey(wallet.payload.phrase, request.passphrase, path, key => intent.sponsor
                ? withKey(wallet.payload.phrase, request.passphrase, feePath(wallet.summary.environment, 'ETH'),
                    payer => signEvmWithKey(intent, key, false, payer))
                : signEvmWithKey(intent, key, false));
            check(request.expires > Date.now());
            assertEvmAllowed(intent.scope, intent.step);
            return signed;
        });
    } finally {
        request.backup.fill(0);
    }
}
