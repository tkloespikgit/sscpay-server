<?php

namespace App\Services;

use App\Models\CryptoAddress;
use App\Models\CryptoAddressCheck;
use App\Models\CryptoChainEvent;
use App\Models\CryptoCheckout;
use App\Models\CryptoPaymentRequest;
use App\Models\CryptoPaymentResolution;
use App\Models\CryptoWebhookReceipt;
use App\Models\Merchant;
use App\Models\Order;
use App\Support\CryptoAmount;
use App\Support\CryptoCheckoutGuard;
use App\Support\CryptoRuntimeSettings;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Re-runnable consumer of persisted chain evidence; balance and payment facts commit together. */
final class CryptoSettlementService
{
    public function __construct(private readonly CryptoBalanceService $balances, private readonly OrderPaymentStatusService $payments) {}

    public function settle(int $merchantId, int $requestId): string
    {
        if (! CryptoRuntimeSettings::get('settlement_enabled') || ! CryptoRuntimeSettings::get('verification_enabled') || ! CryptoRuntimeSettings::get('history_enabled')) {
            throw new DomainException('Automatic crypto settlement is disabled.');
        }
        $snapshot = CryptoPaymentRequest::query()->forMerchant($merchantId)->findOrFail($requestId);

        return DB::transaction(function () use ($merchantId, $snapshot): string {
            Merchant::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($merchantId);
            $order = Order::query()->withoutGlobalScopes()->where('merchant_id', $merchantId)->lockForUpdate()->findOrFail($snapshot->order_id);
            $request = CryptoPaymentRequest::query()->forMerchant($merchantId)->where('order_id', $order->id)->lockForUpdate()->findOrFail($snapshot->id);
            if ($order->payment_type !== 'crypto') {
                throw new DomainException('Cannot apply crypto evidence to a fiat order.');
            }
            $request->update(['settlement_next_attempt_at' => null]);
            if ($request->credited_at !== null && $order->paid_at !== null) {
                $this->payments->recoverCryptoNotification($order);
            }
            $resolution = CryptoPaymentResolution::query()->forMerchant($merchantId)
                ->where('order_id', $order->id)->whereIn('action', ['accept', 'adjust'])->latest('id')->first();
            if ($resolution && $request->review_reason === null && $request->status !== 'review') {
                $evidence = app(CryptoPaymentEvidenceService::class);

                return match ($evidence->compareResolution($resolution, $evidence->capture($order))) {
                    'unchanged' => 'credited',
                    'pending' => 'waiting',
                    default => $this->review($order, $request, 'resolved_evidence_changed'),
                };
            }
            if ($request->status === 'review' || $request->review_reason !== null) {
                CryptoCheckoutGuard::markOrderForReview($order);

                return 'review';
            }
            $receipts = CryptoWebhookReceipt::query()->forMerchant($merchantId)->where('crypto_payment_request_id', $request->id);
            if ((clone $receipts)->where('status', 'review')->exists()) {
                return $this->review($order, $request, 'chain_evidence_review');
            }
            $events = CryptoChainEvent::query()->forMerchant($merchantId)->where('crypto_payment_request_id', $request->id)
                ->whereNull('orphaned_at')->orderBy('block_time')->orderBy('id')->lockForUpdate()->get();
            $scanFrom = $events->isEmpty() ? null : CryptoAddress::query()->forMerchant($merchantId)->where('order_id', $order->id)
                ->where('network', $request->network)->whereKey($request->crypto_address_id)->value('scan_from_block');
            $gross = '0';
            foreach ($events as $event) {
                if ($event->verified_at === null) {
                    continue;
                }
                if ($event->network !== $request->network || $event->asset !== $request->asset
                    || $event->block_time->lt($request->created_at) || $event->block_time->gt($request->expires_at)
                    || $scanFrom === null || $event->block_height < $scanFrom) {
                    return $this->review($order, $request, 'late_or_mismatched_transfer');
                }
                $gross = CryptoAmount::units(bcadd($gross, $event->amount_units, 0));
            }
            if (bccomp($gross, $request->due_units, 0) > 0) {
                return $this->review($order, $request, $request->credited_at ? 'additional_payment' : 'overpayment');
            }
            $unconfirmed = $events->contains(fn ($event) => $event->verified_at === null || $event->confirmed_at === null);
            if ($request->credited_at !== null) {
                if ($order->paid_at === null) {
                    return $this->review($order, $request, 'credit_without_payment_fact');
                }
                if ($unconfirmed || $gross !== $request->due_units) {
                    return $this->review($order, $request, 'credited_evidence_changed');
                }

                return $receipts->where('status', 'pending')->exists() ? 'waiting' : 'credited';
            }
            if (($order->paid_at !== null || $order->status === 'expired') && $gross === '0') {
                return 'waiting';
            }
            $others = CryptoCheckoutGuard::requests($order)->reject(fn ($other) => $other->is($request));
            $otherEvents = CryptoChainEvent::query()->forMerchant($merchantId)->whereIn('crypto_payment_request_id', $others->modelKeys())->whereNull('orphaned_at');
            if ($gross !== '0' && ((clone $otherEvents)->whereNotNull('verified_at')->exists() || $others->contains(fn ($other) => $other->credited_at !== null))) {
                return $this->review($order, $request, 'multiple_requests_received');
            }
            if ($order->status === Order::STATUS_CRYPTO_REVIEW || $others->contains(fn ($other) => $other->status === 'review' || $other->review_reason !== null)) {
                CryptoCheckoutGuard::markOrderForReview($order);

                return 'review';
            }
            if (! CryptoCheckoutGuard::canCreditOrder($order)) {
                return $this->review($order, $request, 'order_not_payable');
            }
            $otherReceipts = CryptoWebhookReceipt::query()->forMerchant($merchantId)->whereIn('crypto_payment_request_id', $others->modelKeys());
            $confirmations = (clone $receipts)->where('status', 'confirming')->select('transaction_hash')
                ->selectRaw('MIN(CASE WHEN last_error_code IS NULL AND confirmation_target_height IS NOT NULL AND next_attempt_at IS NOT NULL THEN 1 ELSE 0 END) AS scheduled')
                ->groupBy('transaction_hash')->pluck('scheduled', 'transaction_hash');
            $incomplete = $request->history_query_state !== null || $request->history_error_code !== null
                || $others->contains(fn ($other) => $other->history_query_state !== null || $other->history_error_code !== null)
                || $events->contains(fn ($event) => $event->verified_at === null) || (clone $otherEvents)->whereNull('verified_at')->exists()
                || $receipts->where('status', 'pending')->exists() || $confirmations->keys()->diff($events->pluck('transaction_hash'))->isNotEmpty()
                || $otherReceipts->whereIn('status', ['pending', 'confirming', 'review'])->exists()
                || ($gross !== '0' && $this->awaitingHandoff($request))
                || CryptoAddressCheck::query()->forMerchant($merchantId)->where('order_id', $order->id)->where('status', 'running')->exists();
            if (! $incomplete && $gross !== '0' && $gross !== $request->due_units) {
                return $this->review($order, $request, $request->expires_at->isPast() ? 'expired_underpayment' : 'underpayment');
            }
            if ($incomplete || $unconfirmed || $confirmations->isNotEmpty()) {
                if ($gross === $request->due_units && $order->status === 'pending') {
                    $order->update(['status' => Order::STATUS_CRYPTO_VERIFYING]);
                }
                $awaitingOnlyConfirmations = ! $incomplete && $unconfirmed && $gross === $request->due_units
                    && $confirmations->every(fn ($scheduled): bool => (bool) $scheduled)
                    && $events->whereNull('confirmed_at')->pluck('transaction_hash')->diff($confirmations->keys())->isEmpty();
                $request->update(['settlement_next_attempt_at' => $awaitingOnlyConfirmations ? null : now()->addMinute(),
                    'status' => $gross !== '0' ? 'confirming' : $request->status]);

                return 'waiting';
            }
            if ($gross === '0') {
                $request->update(['status' => $request->expires_at->isPast() ? 'expired' : $request->status,
                    'settlement_next_attempt_at' => $request->expires_at->isFuture() ? $request->expires_at : null]);

                return 'waiting';
            }
            $request->update(['status' => 'confirmed']);
            $ledger = $this->balances->creditConfirmedRequest($merchantId, $request->id);
            $this->payments->confirmCryptoPayment($order, $request->refresh(), $ledger, $events->last());

            return 'credited';
        }, 3);
    }

    private function review(Order $order, CryptoPaymentRequest $request, string $reason): string
    {
        $request->update(['status' => 'review', 'review_reason' => $reason, 'settlement_next_attempt_at' => null]);
        CryptoCheckoutGuard::markOrderForReview($order);

        return 'review';
    }

    private function awaitingHandoff(CryptoPaymentRequest $request): bool
    {
        if (! isset($request->quote_snapshot['derivation_block_hash'])) {
            return false;
        }
        if ($request->history_checked_at === null || $request->history_error_code !== null) {
            return true;
        }

        return $request->history_checked_at->lt($request->expires_at)
            && CryptoCheckout::query()->forMerchant($request->merchant_id)->where('order_id', $request->order_id)
                ->where('current_request_id', $request->id)->whereIn('status', ['checking', 'failed'])->where('phase', 'subscribing')->exists();
    }
}
