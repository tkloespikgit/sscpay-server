import { createCipheriv, createDecipheriv, randomBytes } from 'node:crypto';
import { isDeepStrictEqual as same } from 'node:util';
import type { AutoPolicy } from './auto-types.js';
import { fields, valid } from './sync-protocol.js';
import type { SyncStore } from './sync-store.js';
import type { SecretStorage } from './sync.js';
import { feeAccounts, type PublicWallet } from './wallet.js';

// Authenticate both local pairing records, including the per-pair token. A fresh pairing on the
// same computer may have the same scope and device key, but must never inherit an old approval.
function binding(store: SyncStore, wallet: PublicWallet, policy: AutoPolicy, revision: number): Buffer {
    const { scope, sealed } = store.load(wallet, policy.scope.id);
    const device = store.mainnetDevice(wallet, scope);
    valid(sealed && device && same(scope, policy.scope) && policy.durationMinutes === 'unattended' &&
        policy.expires === null && scope.timestamp === null && scope.binding.merchant_id === 'channel' &&
        scope.binding.environment === 'mainnet' && wallet.summary.id === policy.walletId);
    return Buffer.from(JSON.stringify(['sscpay-unattended-v1', revision, policy, wallet,
        sealed.toString('base64'), device.toString('base64')]));
}

// The OS vault only receives a random envelope key. The inner signer still authenticates its
// own policy independently. Neither the password nor the original backup enters this module.
export async function sealGrant(store: SyncStore, secrets: SecretStorage, source: PublicWallet, policy: AutoPolicy,
    revision: number, key: Buffer, sealed: Uint8Array): Promise<Buffer> {
    const wallet = { summary: source.summary, branches: source.branches, mainnetFees: feeAccounts(source) };
    const aad = binding(store, wallet, policy, revision);
    valid(await secrets.available() && key.length === 32 && sealed.length > 32 && sealed.length <= 16384);
    const wrapping = randomBytes(32);
    const nonce = randomBytes(12);
    try {
        const wrapped = await secrets.seal(wrapping.toString('base64'));
        valid(wrapped.length > 0 && await secrets.unseal(wrapped) === wrapping.toString('base64'));
        const cipher = createCipheriv('aes-256-gcm', wrapping, nonce);
        cipher.setAAD(aad);
        const ciphertext = Buffer.concat([cipher.update(key), cipher.update(sealed), cipher.final()]);
        const data = JSON.stringify({ wallet, policy, wrapped: wrapped.toString('base64'),
            body: Buffer.concat([nonce, cipher.getAuthTag(), ciphertext]).toString('base64') });
        const record = await secrets.seal(data);
        valid(record.length > 0 && record.length <= 131072 && await secrets.unseal(record) === data);
        return record;
    } finally {
        wrapping.fill(0);
    }
}

export async function openGrant(store: SyncStore, secrets: SecretStorage, id: string, record: Buffer) {
    valid(await secrets.available());
    const data: { wallet: PublicWallet; policy: AutoPolicy; wrapped: string; body: string } =
        JSON.parse(await secrets.unseal(record));
    fields(data, ['wallet', 'policy', 'wrapped', 'body']);
    const { policy, wallet } = data;
    valid(policy.scope.id === id && typeof data.wrapped === 'string' && typeof data.body === 'string');
    const revision = store.auto.authorizedAt(wallet.summary.id, id);
    const aad = binding(store, wallet, policy, revision);
    const body = Buffer.from(data.body, 'base64');
    valid(body.length > 92 && body.length <= 16444);
    const wrapping = Buffer.from(await secrets.unseal(Buffer.from(data.wrapped, 'base64')), 'base64');
    let plain: Buffer | undefined;
    try {
        const cipher = createDecipheriv('aes-256-gcm', wrapping, body.subarray(0, 12));
        cipher.setAAD(aad);
        cipher.setAuthTag(body.subarray(12, 28));
        plain = cipher.update(body.subarray(28));
        valid(cipher.final().length === 0 && record.equals(store.auto.credential(id)));
        return { wallet, policy, key: Buffer.from(plain.subarray(0, 32)), sealed: Buffer.from(plain.subarray(32)) };
    } finally {
        wrapping.fill(0);
        plain?.fill(0);
    }
}
