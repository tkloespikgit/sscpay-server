<?php

namespace App\Services;

use App\Exceptions\BalanceOperationException;
use App\Models\CryptoChainEvent;
use App\Models\CryptoLedgerEntry;
use App\Models\CryptoPaymentRequest;
use App\Models\CryptoWebhookReceipt;
use App\Models\Order;
use App\Support\CryptoAmount;
use App\Support\CryptoCheckoutGuard;

final class CryptoPaymentEvidenceService
{
    /**
     * Fingerprint economic facts, not scan timestamps or mutable workflow labels.
     * No HTTP here: a fresh, complete historical scan is required before human reconciliation.
     *
     * @return array{hash: string, snapshot: array, gross: string, confirmed_gross: string, request: CryptoPaymentRequest, last_event: ?CryptoChainEvent, healthy: bool, issue: ?string}
     */
    public function capture(Order $order, bool $requireHealthy = false): array
    {
        $requests = CryptoCheckoutGuard::requests($order);
        if ($order->payment_type !== 'crypto' || $requests->isEmpty() || $requests->count() > 50) {
            throw new BalanceOperationException(__('crypto.review.errors.evidence'));
        }
        $income = CryptoLedgerEntry::query()->forMerchant($order->merchant_id)->where('order_id', $order->id)->first();
        $requests->load(['chainEvents' => fn ($q) => $q->forMerchant($order->merchant_id)->orderBy('id'), 'cryptoAddress']);
        $root = $income ? $requests->firstWhere('id', $income->crypto_payment_request_id)
            : ($requests->first(fn ($r) => $r->chainEvents->contains(fn ($e) => $e->orphaned_at === null && $e->confirmed_at !== null)) ?? $requests->first());
        if (! $root) {
            throw new BalanceOperationException(__('crypto.review.errors.evidence'));
        }
        $snapshot = [];
        $issues = [];
        $gross = '0';
        $confirmedGross = '0';
        $last = null;
        foreach ($requests as $request) {
            $address = $request->cryptoAddress;
            $sameAsset = $request->network === $root->network && $request->asset === $root->asset;
            if (! $sameAsset || ! $address || (int) $address->merchant_id !== (int) $order->merchant_id
                || (int) $address->order_id !== (int) $order->id || $address->network !== $request->network) {
                $issues['evidence'] = true;
            }
            if (! CryptoCheckoutGuard::covered($request)) {
                $issues['history'] = true;
            }
            $events = [];
            foreach ($request->chainEvents as $event) {
                $events[] = [$event->id, $event->transaction_hash, $event->event_position, $event->network, $event->asset,
                    $event->amount_units, $event->block_height, $event->block_hash, $event->block_time?->toIso8601String(),
                    $event->verified_at !== null, $event->confirmed_at !== null, $event->orphaned_at !== null];
                if ($event->orphaned_at !== null) {
                    continue;
                }
                $amount = CryptoAmount::units($event->amount_units);
                $gross = CryptoAmount::units(bcadd($gross, $amount, 0));
                if (! $sameAsset || $event->network !== $root->network || $event->asset !== $root->asset) {
                    $issues['evidence'] = true;
                } elseif ($event->verified_at === null) {
                    $issues['verifying'] = true;
                } elseif ($event->confirmed_at === null) {
                    $issues['confirming'] = true;
                } else {
                    $confirmedGross = bcadd($confirmedGross, $amount, 0);
                }
                if ($event->block_time === null || $event->block_time->lt($request->created_at)
                    || $event->block_height < ($address?->scan_from_block ?? PHP_INT_MAX)) {
                    $issues['evidence'] = true;
                }
                if ($event->block_height > ($request->history_to_block ?? -1)) {
                    $issues['history'] = true;
                }
                if ($request->id === $root->id && ($last === null || $event->block_time?->gt($last->block_time))) {
                    $last = $event;
                }
            }
            $receipts = CryptoWebhookReceipt::query()->forMerchant($order->merchant_id)
                ->where('crypto_payment_request_id', $request->id)->orderBy('id')->get();
            foreach ($receipts as $receipt) {
                if ($receipt->last_error_code === 'credited_transaction_unavailable'
                    && ! $request->chainEvents->contains(fn ($e) => $e->transaction_hash === $receipt->transaction_hash && $e->orphaned_at !== null)) {
                    $issues['evidence'] = true;
                }
                if (in_array($receipt->status, ['verified', 'ignored'], true)
                    || ($receipt->status === 'review' && in_array($receipt->last_error_code, ['manual_review_required', 'canonical_block_changed', 'credited_transaction_unavailable'], true))) {
                    continue;
                }
                $issue = match ($receipt->status) {
                    'pending' => 'verifying',
                    'confirming' => 'confirming',
                    'review' => $receipt->last_error_code === 'verification_exhausted' ? 'exhausted' : 'evidence',
                    default => 'evidence',
                };
                $issues[$issue] = true;
            }
            $snapshot[] = ['request_id' => $request->id, 'address_id' => $request->crypto_address_id,
                'network' => $request->network, 'asset' => $request->asset, 'quote' => $request->quote_snapshot,
                'events' => $events, 'receipts' => $receipts->map(fn ($r) => [$r->id, $r->transaction_hash, $r->status, $r->last_error_code])->all()];
        }
        $issue = match (true) {
            isset($issues['evidence']) => 'evidence',
            isset($issues['exhausted']) => 'exhausted',
            isset($issues['history']) => 'history',
            default => array_key_first($issues),
        };
        if ($requireHealthy && $issue !== null) {
            throw new BalanceOperationException(__('crypto.review.errors.'.$issue));
        }

        $economic = array_map(function (array $item): array {
            $receipts = array_unique(array_map(fn (array $r): string => json_encode(array_slice($r, 1), JSON_THROW_ON_ERROR), $item['receipts']));
            sort($receipts);
            $item['receipts'] = array_values($receipts);

            return $item;
        }, $snapshot);

        return ['hash' => hash('sha256', json_encode($economic, JSON_THROW_ON_ERROR)), 'snapshot' => $snapshot,
            'gross' => $gross, 'confirmed_gross' => $confirmedGross, 'request' => $root, 'last_event' => $last,
            'healthy' => $issue === null, 'issue' => $issue];
    }
}
