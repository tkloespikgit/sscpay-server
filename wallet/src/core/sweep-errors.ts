import { InputError } from './wallet.js';

// Recovery is optional only when the original top-up is fully reconciled and the change is uneconomic.
export class UneconomicRefund extends InputError {}

// No transaction is authorized until a later synchronization clears the review.
export class AwaitingConfirmations extends InputError {}

// The signed bytes were retained, but the final authorization checks prevented a POST.
export class AutomaticBlocked extends InputError {
    constructor() {
        super('主网广播前核对未通过，已暂停自动归集。原签名已保留，请先核对授权、交易和额度。');
    }
}
