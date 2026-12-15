<?php

namespace App\Services;

use App\Events\OrderStatusChanged;
use App\Exceptions\BalanceOperationException;
use App\Filament\Support\FinanceSecurity;
use App\Models\CombinedOrder;
use App\Models\CombinedReceipt;
use App\Models\CombinedReceiptStatement;
use App\Models\Merchant;
use App\Models\Order;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Throwable;

final readonly class CombinedReceiptService
{
    private const UNPAID = ['pending', 'failed', 'cancelled', 'expired'];

    public function __construct(
        private OrderCreationService $creation,
        private OrderPaymentStatusService $payments,
        private CombinedReceiptReconciliationService $reconciliation,
    ) {}

    public static function canViewReceipt(User $user, CombinedOrder $parent): bool
    {
        return $user->status && ($user->is_super_admin || ($user->merchant_id !== null
            && (int) $user->merchant_id === (int) $parent->merchant_id
            && $user->can(Permissions::COMBINED_ORDERS_VIEW)
            && $user->can(Permissions::COMBINED_ORDERS_CONFIRM)));
    }

    public static function canConfirm(User $user, CombinedOrder $parent): bool
    {
        return self::canViewReceipt($user, $parent) && ! $parent->trashed()
            && (in_array($parent->status, ['partially_paid', 'expired'], true)
                || ($parent->status === 'review' && $parent->last_error_code === 'COMBINE_REVIEW_REQUIRED'
                    && $parent->current_order_id !== null))
            && bccomp($parent->paid_amount, '0', 2) > 0 && bccomp($parent->remaining_amount, '0', 2) > 0
            && $parent->paid_at === null && ! $parent->receipt()->forMerchant($parent->merchant_id)->exists();
    }

    /** @param array{source:string,reference:string,reason:string,mfa_code:string,version:int,proof?:?UploadedFile} $data */
    public function confirm(User $user, CombinedOrder $parent, array $data): CombinedReceipt
    {
        $expectedOrderId = $parent->current_order_id;
        $actor = User::query()->findOrFail($user->id);
        $parent = CombinedOrder::query()->forMerchant($parent->merchant_id)->findOrFail($parent->id);
        $this->authorize($actor, $parent);
        $data = Validator::make($data, [
            'version' => ['required', 'integer', 'min:0'],
            'source' => ['required', 'string', Rule::in(['order', 'platform', 'merchant'])],
            'reference' => ['required', 'string', 'max:128', 'regex:/\A[^\p{C}]+\z/u'],
            'reason' => ['required', 'string', 'max:500'],
            'proof' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
            'mfa_code' => ['required', 'string'],
        ])->validate();
        if ((int) $data['version'] !== $parent->version || $expectedOrderId !== $parent->current_order_id) {
            throw new BalanceOperationException(__('combined_receipt.changed'));
        }
        FinanceSecurity::assertVerified($actor, $data['mfa_code']);

        try {
            return Cache::lock('combined-payment:'.$parent->id, 900)->block(10, function () use ($actor, $parent, $data, $expectedOrderId): CombinedReceipt {
                $parent->refresh();
                if ($parent->version !== (int) $data['version'] || $parent->current_order_id !== $expectedOrderId) {
                    throw new BalanceOperationException(__('combined_receipt.changed'));
                }
                $this->authorize($actor, $parent);
                $original = $this->checkOriginal($parent);
                $path = ($data['proof'] ?? null)?->store('combined-receipts/'.$parent->merchant_id, 'local');
                if ($path === false) {
                    throw new BalanceOperationException(__('combined_receipt.upload'));
                }

                try {
                    return DB::transaction(fn (): CombinedReceipt => $this->record($actor, $parent, $original, $data, $path), 3);
                } catch (Throwable $error) {
                    if ($path && ! CombinedReceipt::forMerchant($parent->merchant_id)->where('proof_path', $path)->exists()) {
                        Storage::disk('local')->delete($path);
                    }
                    throw $error;
                }
            });
        } catch (LockTimeoutException) {
            throw new BalanceOperationException(__('combined_receipt.unresolved'));
        } catch (UniqueConstraintViolationException) {
            throw new BalanceOperationException(__('combined_receipt.reused'));
        }
    }

    private function authorize(User $actor, CombinedOrder $parent): void
    {
        if (! self::canViewReceipt($actor, $parent) || ! $parent->merchant?->status
            || ! $parent->application?->status || (int) $parent->application->merchant_id !== (int) $parent->merchant_id) {
            throw new AuthorizationException;
        }
        if (! self::canConfirm($actor, $parent)) {
            throw new BalanceOperationException(__('combined_receipt.changed'));
        }
    }

    /** 和收银台共用付款锁，远端查单放在资金事务之外，真实收款优先落地。 */
    private function checkOriginal(CombinedOrder $parent): ?Order
    {
        if ($parent->current_order_id === null) {
            return null;
        }
        $current = $parent->children()->forMerchant($parent->merchant_id)->find($parent->current_order_id);
        if (! $current || $current->paid_at !== null || $current->payment_type !== 'fiat'
            || ! in_array($current->status, self::UNPAID, true)) {
            throw new BalanceOperationException(__('combined_receipt.changed'));
        }
        $reference = $current->gatewayOrderReference();
        $methodId = $current->payment_method_id;
        try {
            $result = $this->payments->queryAndApply($current, checkingReceipt: true);
        } catch (\RuntimeException $error) {
            throw new BalanceOperationException(__('combined_receipt.unresolved'), previous: $error);
        }
        if ($result['mapped_status'] === 'paid') {
            throw new BalanceOperationException($current->paid_at !== null
                ? __('combined_receipt.original_paid')
                : __('combined_receipt.changed'));
        }
        if ($current->gatewayOrderReference() !== $reference || $current->payment_method_id !== $methodId
            || ! in_array($result['mapped_status'], self::UNPAID, true)
            || ! in_array($current->status, self::UNPAID, true)) {
            throw new BalanceOperationException(__('combined_receipt.unresolved'));
        }

        return $current;
    }

    /** @param array{version:int,source:string,reference:string,reason:string} $data */
    private function record(User $actor, CombinedOrder $snapshot, ?Order $original, array $data, ?string $path): CombinedReceipt
    {
        $merchant = Merchant::query()->lockForUpdate()->findOrFail($snapshot->merchant_id);
        $parent = CombinedOrder::forMerchant($merchant->id)->lockForUpdate()->findOrFail($snapshot->id);
        $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
        $this->authorize($actor, $parent);
        if ($parent->version !== (int) $data['version'] || $parent->current_order_id !== $snapshot->current_order_id) {
            throw new BalanceOperationException(__('combined_receipt.changed'));
        }

        $paid = $this->checkChildrenAndCloseOriginal($parent, $original);
        $reference = trim($data['reference']);
        $linked = $data['source'] === 'order' ? $this->linkedOrder($parent, $reference) : null;
        $child = $this->creation->createReceiptChild($parent, $paid, $data['source']);
        $receipt = CombinedReceipt::create([
            'merchant_id' => $merchant->id, 'combined_order_id' => $parent->id, 'order_id' => $child->id,
            'original_order_id' => $parent->current_order_id, 'linked_order_id' => $linked?->id,
            'operator_id' => $actor->id, 'source' => $data['source'], 'reference' => $linked?->order_no ?? $reference,
            'currency' => $parent->currency, 'amount' => $child->amount, 'converted_amount' => $child->converted_amount,
            'proof_path' => $path, 'reason' => trim($data['reason']),
        ]);

        $parent->update([
            'current_order_id' => $child->id, 'next_sequence' => $parent->next_sequence + 1,
            'status' => 'partially_paid', 'current_quote' => null,
        ]);
        $this->payments->confirmReceipt($child);
        if ($receipt->source === 'platform' && ! $this->reconciliation->reconcile($receipt)
            && CombinedReceiptStatement::forMerchant($merchant->id)->where('reference_hash', $receipt->reference_hash)->exists()) {
            throw new BalanceOperationException(__('combined_receipt.conflict'));
        }

        return $receipt->refresh();
    }

    /** 校验两种币种的实付合计，防止误将历史退款、争议或缺失的子单当成尾款。 */
    private function checkChildrenAndCloseOriginal(CombinedOrder $parent, ?Order $original): Order
    {
        $children = $parent->children()->forMerchant($parent->merchant_id)->withTrashed()
            ->withExists($this->reviewChecks($parent->merchant_id))->lockForUpdate()->get();
        if ($parent->current_order_id !== null && ! $children->contains('id', $parent->current_order_id)) {
            throw new BalanceOperationException(__('combined_receipt.changed'));
        }
        $paid = $converted = '0.00';
        $lastPaid = null;
        foreach ($children as $child) {
            if ($child->trashed() || $child->currency !== $parent->currency || $child->payment_type !== 'fiat'
                || $child->application_id !== $parent->application_id || $child->isCombinedReceipt()
                || $this->requiresReview($child)) {
                throw new BalanceOperationException(__('combined_receipt.review'));
            }
            if ($child->id === $parent->current_order_id) {
                $this->closeOriginal($child, $original);

                continue;
            }
            if (! $child->paid_at || in_array($child->status, Order::NEVER_PAID_STATUSES, true)) {
                throw new BalanceOperationException(__('combined_receipt.review'));
            }
            $paid = bcadd($paid, $child->amount, 2);
            $converted = bcadd($converted, $child->converted_amount, 2);
            $lastPaid = $child;
        }
        if (! $lastPaid || $paid !== $parent->paid_amount || $converted !== $parent->paid_converted_amount
            || bcadd($paid, $parent->remaining_amount, 2) !== $parent->amount
            || bcadd($converted, $parent->remaining_converted_amount, 2) !== $parent->converted_amount
            || bccomp($parent->remaining_converted_amount, '0', 2) <= 0) {
            throw new BalanceOperationException(__('combined_receipt.changed'));
        }

        return $lastPaid;
    }

    /** 仅关闭本地入口。保留原网关状态及交易引用，后续到账仍能关联到这笔付款。 */
    private function closeOriginal(Order $child, ?Order $original): void
    {
        if (! $original || ! $child->is($original) || $child->paid_at !== null
            || $child->status !== $original->status || $child->gateway_status_version !== $original->gateway_status_version
            || $child->gatewayOrderReference() !== $original->gatewayOrderReference()
            || $child->payment_method_id !== $original->payment_method_id || $child->amount !== $original->amount) {
            throw new BalanceOperationException(__('combined_receipt.changed'));
        }

        $pending = $child->status === 'pending';
        if ($pending) {
            $child->status = 'cancelled';
            $child->normal_status = null;
        }
        $child->pay_url = null;
        if ($child->risk_reservation_status === 'held') {
            $child->risk_reservation_status = 'released';
        }
        $child->save();
        if ($pending) {
            DB::afterCommit(fn () => event(new OrderStatusChanged($child, 'pending', 'cancelled')));
        }
    }

    private function linkedOrder(CombinedOrder $parent, string $reference): Order
    {
        $order = Order::forMerchant($parent->merchant_id)->where('order_no', $reference)
            ->withExists($this->reviewChecks($parent->merchant_id))
            ->whereNull('combined_order_id')->where('payment_type', 'fiat')->whereNotNull('paid_at')
            ->where('amount', $parent->remaining_amount)->where('currency', $parent->currency)
            ->paidEver()->lockForUpdate()->first();
        if (! $order || $order->isCombinedReceipt() || $this->requiresReview($order)) {
            throw new BalanceOperationException(__('combined_receipt.invalid_order'));
        }

        return $order;
    }

    /** @return array<string, \Closure> */
    private function reviewChecks(int $merchantId): array
    {
        return [
            'activeDisputeEvent as open_dispute' => fn (Builder $query) => $query->forMerchant($merchantId),
            'gatewayRefunds as open_refund' => fn (Builder $query) => $query->forMerchant($merchantId)->unsettled(),
            'accountingTasks as open_reversal' => fn (Builder $query) => $query->forMerchant($merchantId)->unsettledReversals(),
            'gatewayStatusEvents as unmatched_payment' => fn (Builder $query) => $query->forMerchant($merchantId)
                ->where('outcome', 'amount_mismatch'),
        ];
    }

    private function requiresReview(Order $order): bool
    {
        return bccomp((string) $order->refunded_amount, '0', 2) > 0
            || in_array($order->status, ['refunded', 'partially_refunded', 'chargeback', 'disputing', Order::STATUS_DISPUTE_REVIEW], true)
            || in_array($order->gateway_status, ['refunded', 'chargeback', 'disputing'], true)
            || $order->open_dispute || $order->open_refund || $order->open_reversal || $order->unmatched_payment;
    }
}
