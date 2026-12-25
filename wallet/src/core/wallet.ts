import { createHash, randomInt } from 'node:crypto';
import { isDeepStrictEqual } from 'node:util';
import { createMnemonic, deriveBranches, deriveFeeAddresses, normalizeMnemonic, type Branch } from './hd.js';
import { decryptBackup } from './backup.js';
import type { Setup, Summary } from '../contracts.js';

export class InputError extends Error {}

export interface PublicWallet {
    summary: Summary;
    branches: Branch[];
    feeAddress?: string;
    tronFeeAddress?: string;
    mainnetFees?: ReturnType<typeof deriveFeeAddresses>;
}

export function feeAccounts(wallet: PublicWallet): ReturnType<typeof deriveFeeAddresses> {
    const accounts = wallet.summary.environment === 'mainnet' ? wallet.mainnetFees : wallet;
    if (!accounts?.feeAddress || !accounts.tronFeeAddress) throw new InputError('当前网络缺少独立的手续费账户。');
    return { feeAddress: accounts.feeAddress, tronFeeAddress: accounts.tronFeeAddress };
}

export interface Draft extends PublicWallet {
    payload: ReturnType<typeof assemble>['payload'];
    positions: number[];
}

export function checkPassphrase(passphrase: string): void {
    if (typeof passphrase !== 'string' || !passphrase.isWellFormed() ||
        passphrase.length > 512 || [...passphrase].length > 256) {
        throw new InputError('附加口令最多 256 个字符。');
    }
}

export function walletName(name: string): string {
    if (typeof name !== 'string' || !name.isWellFormed() || name.length > 96 ||
        !name.trim() || [...name.trim()].length > 48 || /[\p{Cc}\p{Cf}]/u.test(name)) {
        throw new InputError('请输入 1 到 48 个字符的钱包名称，不要使用控制字符。');
    }
    return name.trim();
}

function assemble(setup: Setup, phrase: string, createdAt: string) {
    const name = walletName(setup?.name);
    const { environment, passphrase } = setup;
    if (environment !== 'mainnet' && environment !== 'testnet') {
        throw new InputError('请选择测试网络或正式网络。');
    }
    checkPassphrase(passphrase);
    const branches = deriveBranches(phrase, passphrase, environment);
    // Identity covers the ordered public source fingerprints, independent of name and backup password.
    const source = ['sscpay-hd-v1', environment, ...branches.map(b => b.fingerprint)].join(':');
    const id = createHash('sha256').update(source).digest('hex').slice(0, 24);
    const summary: Summary = {
        id, name, environment, createdAt, usesPassphrase: passphrase.length > 0,
        branches: branches.map(({ asset, network, path, script, fingerprint, addresses }) =>
            ({ asset, network, path, script, fingerprint, addresses })),
    };
    const fees = deriveFeeAddresses(phrase, passphrase, environment);
    return {
        summary, branches,
        ...(environment === 'testnet' ? fees : { mainnetFees: fees }),
        payload: { format: 'sscpay-hd-v1', seedType: 'bip39-en-24', phrase, ...summary },
    };
}

export function newDraft(setup: Setup, recovery?: { phrase: string; expectedId: string }): Draft {
    let phrase: string;
    if (recovery) {
        try {
            if (typeof recovery.phrase !== 'string' || recovery.phrase.length > 1024) {
                throw new Error();
            }
            phrase = normalizeMnemonic(recovery.phrase);
        } catch {
            throw new InputError('请输入完整的 24 个英文助记词，并检查拼写、顺序和校验和。');
        }
    } else {
        phrase = createMnemonic();
    }
    const result = assemble(setup, phrase, new Date().toISOString());
    if (recovery) {
        if (typeof recovery.expectedId !== 'string' || recovery.expectedId.length > 64) {
            throw new InputError('钱包 ID 无效。');
        }
        const expected = recovery.expectedId.replace(/[\s-]/gu, '').toLowerCase();
        if (expected && result.summary.id !== expected) {
            throw new InputError('钱包 ID 不一致，请检查助记词、网络和附加口令。');
        }
    }
    const positions = new Set<number>();
    if (!recovery) {
        while (positions.size < 4) positions.add(randomInt(24));
    }
    return { ...result, positions: [...positions].sort((a, b) => a - b) };
}

export function verifyWords(draft: Draft, answers: string[]): boolean {
    const words = draft.payload.phrase.split(' ');
    return Array.isArray(answers) && answers.length === 4 && draft.positions.length === 4 &&
        draft.positions.every((p, i) => {
            const value = answers[i];
            return typeof value === 'string' && value.length <= 32 &&
                value.trim().toLowerCase() === words[p];
        });
}

export async function restoreBackup(data: Uint8Array, password: string, passphrase: string): Promise<PublicWallet> {
    const { payload: _payload, ...wallet } = await verifiedBackup(data, password, passphrase);
    return wallet;
}

/** Recovery and one-shot signing are the only consumers of decrypted backup data. */
export async function verifiedBackup(data: Uint8Array, password: string, passphrase: string): Promise<ReturnType<typeof assemble>> {
    checkPassphrase(passphrase);
    try {
        const payload = await decryptBackup(data, password);
        if (!payload || typeof payload !== 'object') throw new Error();
        const { format, seedType, name, createdAt, phrase, environment } = payload as Draft['payload'];
        if (format !== 'sscpay-hd-v1' || seedType !== 'bip39-en-24' ||
            typeof createdAt !== 'string' || new Date(createdAt).toISOString() !== createdAt ||
            typeof phrase !== 'string' || phrase.length > 1024 || normalizeMnemonic(phrase) !== phrase) {
            throw new Error();
        }
        const rebuilt = assemble({ name, environment, passphrase }, phrase, createdAt);
        // Never trust even an authenticated backup's stored addresses, script or derivation path.
        if (!isDeepStrictEqual(payload, rebuilt.payload)) throw new Error();
        return rebuilt;
    } catch {
        throw new InputError('恢复失败。请检查备份密码、BIP39 附加口令和备份文件版本或完整性。');
    }
}
