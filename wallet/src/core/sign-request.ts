import { assertScopeAllowed } from './mainnet.js';
import { isDeepStrictEqual } from 'node:util';
import type { Scope } from '../contracts.js';
import { scopeId } from './sync-store.js';
import { assertSingleAssignment, trustedOrigin, valid, verifyBinding, verifyItem, type Item } from './sync-protocol.js';
import { quoteSpend, signSpend } from './utxo-sign.js';
import type { Quote, Signed, Spend } from './utxo.js';
import { verifiedBackup, InputError, type PublicWallet } from './wallet.js';

export interface Intent {
    scope: Scope;
    items: Item[];
    spend: Spend;
}

export interface SignRequest extends Intent {
    backup: Uint8Array;
    password: string;
    passphrase: string;
    expires: number;
    quote: Quote;
}

// Repeated inside the short-lived signer against the branch rebuilt from the backup.
export function checkIntent(wallet: PublicWallet, intent: Intent): Quote {
    assertScopeAllowed(intent.scope);
    return verifyIntent(wallet, intent);
}

// Archive integrity and chain status remain available after revocation or expiry.
export function verifyIntent(wallet: PublicWallet, { scope, items, spend }: Intent): Quote {
    const binding = verifyBinding(wallet, scope.binding);
    valid(!scope.offline && scopeId(wallet, trustedOrigin(scope.origin), binding, false) === scope.id);
    valid(['bitcoin-testnet', 'litecoin-testnet', 'bitcoin-mainnet', 'litecoin-mainnet'].includes(binding.network));
    valid(isDeepStrictEqual(wallet.branches.find(b => b.fingerprint === binding.source_fingerprint), spend.branch));
    valid(items.length > 0 && items.length <= 5 && new Set(items.map(item => item.ref)).size === items.length &&
        new Set(items.map(item => item.index)).size === items.length);
    assertSingleAssignment(items);
    const matches = new Set<string>();
    for (const original of items) {
        const item = verifyItem(wallet, binding, original);
        valid(item.credited && !item.review && ['credited', 'resolved'].includes(item.status) && item.evidence.length);
        for (const proof of item.evidence) {
            const input = spend.inputs.find(i => i.txid === proof.tx_hash && 'vout:' + i.vout === proof.position);
            valid(input && input.units === proof.units && input.index === item.index && input.address === item.address);
            const key = input.txid + ':' + input.vout;
            valid(!matches.has(key));
            matches.add(key);
        }
    }
    valid(matches.size === spend.inputs.length && spend.maxRate <= 100000 && BigInt(spend.maxFee) <= 100000000n);
    const quote = quoteSpend(spend);
    if (BigInt(quote.fee) * 20n > BigInt(quote.total)) throw new InputError('矿工费超过本批输入的 5%，请等待费率降低。');
    return quote;
}

export async function signRequest(request: SignRequest): Promise<Signed> {
    try {
        valid(request.expires > Date.now() && request.expires <= Date.now() + 180000);
        const wallet = await verifiedBackup(request.backup, request.password, request.passphrase);
        const quote = checkIntent(wallet, request);
        valid(isDeepStrictEqual(quote, request.quote) && request.expires > Date.now());
        return signSpend(request.spend, wallet.payload.phrase, request.passphrase);
    } finally {
        request.backup.fill(0);
    }
}
