<?php

namespace App\Services;

use App\Models\CryptoAddress;
use App\Models\CryptoAddressMonitor;
use App\Models\CryptoChainEvent;
use App\Models\CryptoPaymentRequest;
use App\Models\CryptoWebhookReceipt;
use App\Models\Merchant;
use App\Models\Order;
use App\Support\CryptoAssetRegistry;
use App\Support\CryptoCheckoutGuard;
use App\Support\CryptoRuntimeSettings;
use App\Support\CryptoVerificationPolicy;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Durable receipt consumer; never mutates order payment facts or balances. */
final class CryptoReceiptVerificationService
{
    private const MAX_ATTEMPTS = 48;

    private const MAX_AGE_HOURS = 24;

    private const MAX_CONFIRMATION_FAILURES = 3;

    public function __construct(
        private readonly CryptoEvmVerificationService $evm,
        private readonly CryptoUtxoVerificationService $utxo,
        private readonly CryptoTronVerificationService $tron,
        private readonly CryptoAssetRegistry $assets,
        private readonly CryptoBlockHistoryService $blocks,
    ) {}

    public function process(int $merchantId, int $receiptId): bool
    {
        if (! CryptoRuntimeSettings::get('verification_enabled')) {
            throw new DomainException('Crypto verification is disabled.');
        }
        $receipt = CryptoWebhookReceipt::query()->forMerchant($merchantId)->findOrFail($receiptId);
        $lock = Cache::lock('crypto:verify-request:'.$receipt->crypto_payment_request_id, 600);
        if (! $lock->get()) {
            return false;
        }
        try {
            $receipt = CryptoWebhookReceipt::query()->forMerchant($merchantId)->findOrFail($receiptId);
            if (in_array($receipt->status, ['ignored', 'review'], true) || $receipt->next_attempt_at?->isFuture()) {
                return true;
            }
            $request = CryptoPaymentRequest::query()->forMerchant($merchantId)->findOrFail($receipt->crypto_payment_request_id);
            $peerIds = CryptoWebhookReceipt::query()->forMerchant($merchantId)
                ->where('crypto_payment_request_id', $request->id)->where('transaction_hash', $receipt->transaction_hash)
                ->where(fn ($query) => $query->whereIn('status', ['pending', 'confirming'])
                    ->orWhere(fn ($review) => $review->where('status', 'review')->where('last_error_code', 'verification_exhausted')))
                ->pluck('id')->all();
            if (in_array($receipt->status, ['pending', 'confirming'], true) && $receipt->verification_attempts > 0
                && $this->exhausted($receipt) && ! $this->awaitingConfirmations($receipt, $request)) {
                $this->defer($receipt, $request, $peerIds, exhausted: true);

                return true;
            }
            try {
                $address = CryptoAddress::query()->forMerchant($merchantId)->where('order_id', $request->order_id)
                    ->where('payment_method_id', $request->payment_method_id)->where('network', $request->network)->findOrFail($request->crypto_address_id);
                if ($receipt->signature_mode !== 'address_history' || $receipt->crypto_address_monitor_id !== null) {
                    $monitor = CryptoAddressMonitor::query()->forMerchant($merchantId)
                        ->where('crypto_payment_request_id', $request->id)->where('crypto_address_id', $address->id)->findOrFail($receipt->crypto_address_monitor_id);
                    if ($monitor->network !== $request->network
                        || $monitor->environment !== (str_ends_with($request->network, '-mainnet') ? 'mainnet' : 'testnet')) {
                        throw new DomainException('Unsupported receipt network.');
                    }
                }
                $policy = $request->quote_snapshot['verification_policy'] ?? [];
                $config = $request->quote_snapshot['payment_config_snapshot'] ?? [];
                $minimum = $policy['minimum_confirmations'] ?? null;
                $version = CryptoVerificationPolicy::version($request->network);
                $asset = $this->assets->get($request->network.':'.$request->asset);
                if (($policy['version'] ?? null) !== $version
                    || (! is_string($minimum) && ! is_int($minimum)) || ! preg_match('/^[1-9][0-9]{0,5}$/D', (string) $minimum)
                    || (int) $minimum > 100000 || ($config['network'] ?? null) !== $request->network || ($config['asset'] ?? null) !== $request->asset
                    || $request->decimals !== $asset['decimals']) {
                    throw new DomainException('Frozen verification policy is missing or invalid.');
                }
                $genesis = $policy['genesis_hash'] ?? '';
                if ($version !== 'evm-finalized-v1' && (! is_string($genesis) || ! preg_match('/^[a-fA-F0-9]{64}$/D', $genesis))) {
                    throw new DomainException('Frozen genesis hash is missing.');
                }
                $observation = match ($version) {
                    'evm-finalized-v1' => $this->evm->observe($request->network, $request->asset, $address->address,
                        $receipt->transaction_hash, $config['contract_address'] ?? null, (int) $minimum, ($policy['internal_transfers'] ?? false) === true),
                    'utxo-canonical-v1' => $this->utxo->observe($request->network, $request->asset, $address->address,
                        $receipt->transaction_hash, $genesis, (int) $minimum),
                    'tron-solidified-v1' => $this->tron->observe($request->network, $address->address,
                        $receipt->transaction_hash, $config['contract_address'] ?? '', $genesis, (int) $minimum),
                };
                if ($observation['state'] === 'pending') {
                    $prior = $request->chainEvents()->where('merchant_id', $merchantId)->where('transaction_hash', $receipt->transaction_hash)
                        ->whereNotNull('verified_at')->whereNull('orphaned_at')->first(['block_height', 'block_hash']);
                    if ($prior !== null) {
                        if ($this->blocks->canonicalHash($request->network, $prior->block_height) === $prior->block_hash) {
                            throw new DomainException('Previously verified transfer is temporarily missing from the transaction index.');
                        }
                        $observation['state'] = 'reorg';
                    }
                }
                DB::transaction(function () use ($receipt, $request, $observation, $peerIds): void {
                    $this->persist($receipt, $request, $observation);
                    $this->shareResult($receipt->refresh(), $peerIds, $observation['confirmed']);
                }, 3);

                return true;
            } catch (\Throwable) {
                $this->defer($receipt->refresh(), $request, $peerIds);

                return false;
            }
        } finally {
            $lock->release();
        }
    }

    /** @param array{state: string, confirmed: bool, confirmations?: int, solid_receipt_missing?: bool, block?: array{hash: string, height: int, time: CarbonImmutable}, transfers: list<array{position: string, units: string}>} $observation */
    private function persist(CryptoWebhookReceipt $receipt, CryptoPaymentRequest $request, array $observation): void
    {
        if (isset($observation['block'])) {
            $observation['block']['time'] = $observation['block']['time']->setTimezone(config('app.timezone'));
        }
        DB::transaction(function () use ($receipt, $request, $observation): void {
            Merchant::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($receipt->merchant_id);
            $order = Order::query()->withoutGlobalScopes()->where('merchant_id', $receipt->merchant_id)->lockForUpdate()->findOrFail($request->order_id);
            $request = CryptoPaymentRequest::query()->forMerchant($receipt->merchant_id)->where('order_id', $order->id)->lockForUpdate()->findOrFail($request->id);
            $receipt = CryptoWebhookReceipt::query()->forMerchant($receipt->merchant_id)->where('crypto_payment_request_id', $request->id)->lockForUpdate()->findOrFail($receipt->id);
            if ($order->payment_type !== 'crypto') {
                throw new DomainException('Receipt is not bound to a crypto order.');
            }
            $request->update(['settlement_next_attempt_at' => now()]);
            $existing = CryptoChainEvent::query()->forMerchant($receipt->merchant_id)->where('crypto_payment_request_id', $request->id)
                ->where('transaction_hash', $receipt->transaction_hash)->orderBy('id')->lockForUpdate()->get();
            $changes = ['verification_attempts' => min(4294967295, $receipt->verification_attempts + 1), 'last_checked_at' => now(),
                'last_error_code' => null, 'processed_at' => null, 'next_attempt_at' => $this->retryAt($receipt, $request),
                'confirmation_block_height' => null, 'confirmation_target_height' => null, 'observed_confirmations' => null, 'confirmation_failures' => 0];
            if ($observation['state'] === 'pending') {
                $missingCredit = $request->credited_at !== null && $existing->isNotEmpty();
                foreach ($existing as $event) {
                    $event->update(['confirmed_at' => null]);
                }
                $receipt->update([...$changes, 'status' => $missingCredit ? 'review' : 'pending',
                    'last_error_code' => $missingCredit ? 'credited_transaction_unavailable' : null]);
                $this->stopExhausted($receipt, $request, $order);

                return;
            }
            $positions = array_column($observation['transfers'], 'position');
            foreach ($existing as $event) {
                if (! in_array($event->event_position, $positions, true)) {
                    if ($event->orphaned_at === null) {
                        $this->flagForReview($request, $order, $request->credited_at ? 'credited_chain_reorg' : 'canonical_block_changed');
                    }
                    $event->update(['orphaned_at' => $event->orphaned_at ?? now(), 'confirmed_at' => null]);
                }
            }
            if ($observation['state'] === 'reorg') {
                $receipt->update([...$changes, 'status' => $request->credited_at ? 'review' : 'pending', 'last_error_code' => 'canonical_block_changed']);
                $this->stopExhausted($receipt, $request, $order);

                return;
            }
            $reviewReason = null;
            $address = CryptoAddress::query()->forMerchant($receipt->merchant_id)->findOrFail($request->crypto_address_id);
            foreach ($observation['transfers'] as $transfer) {
                $event = CryptoChainEvent::query()->forMerchant($receipt->merchant_id)->firstOrCreate([
                    'network' => $request->network, 'transaction_hash' => $receipt->transaction_hash, 'event_position' => $transfer['position'],
                ], [
                    'merchant_id' => $receipt->merchant_id, 'crypto_payment_request_id' => $request->id, 'asset' => $request->asset,
                    'amount_units' => $transfer['units'], 'block_hash' => $observation['block']['hash'], 'block_height' => $observation['block']['height'],
                    'block_time' => $observation['block']['time'],
                ]);
                if ((int) $event->crypto_payment_request_id !== (int) $request->id || $event->asset !== $request->asset) {
                    throw new DomainException('Economic event is already bound to a different payment.');
                }
                if ($event->amount_units !== $transfer['units']) {
                    $event->update(['orphaned_at' => $event->orphaned_at ?? now(), 'confirmed_at' => null]);
                    $reviewReason = 'economic_event_changed';

                    continue;
                }
                $blockChanged = ! $event->wasRecentlyCreated && $event->block_hash !== $observation['block']['hash'];
                if ($blockChanged) {
                    $this->flagForReview($request, $order, $request->credited_at ? 'credited_chain_reorg' : 'canonical_block_changed');
                }
                $event->update(['block_hash' => $observation['block']['hash'], 'block_height' => $observation['block']['height'],
                    'block_time' => $observation['block']['time'], 'verified_at' => now(), 'orphaned_at' => null,
                    'confirmed_at' => $observation['confirmed'] ? ($blockChanged ? now() : ($event->confirmed_at ?? now())) : null,
                ]);
                if ($observation['block']['time']->lt($request->created_at) || $observation['block']['time']->gt($request->expires_at)
                    || $observation['block']['height'] < $address->scan_from_block) {
                    $reviewReason ??= 'late_or_mismatched_transfer';
                }
            }
            if ($existing->contains(fn (CryptoChainEvent $event): bool => $event->orphaned_at !== null) && $request->credited_at) {
                $reviewReason ??= 'credited_chain_reorg';
            }
            if ($reviewReason !== null) {
                $this->flagForReview($request, $order, $reviewReason);
            }
            // Finality polling is independent of the original payment's accounting status.
            if ($reviewReason === 'late_or_mismatched_transfer' && ! $observation['confirmed']
                && $observation['block']['time']->gt($request->expires_at) && $observation['block']['height'] >= $address->scan_from_block
                && ($request->credited_at === null
                    ? $order->status === Order::STATUS_CRYPTO_REVIEW && in_array($request->review_reason, CryptoPaymentRequest::PAYMENT_DISCREPANCIES, true)
                    : $order->paid_at !== null && ! in_array($order->status, Order::NEVER_PAID_STATUSES, true)
                        && in_array($request->review_reason, CryptoPaymentRequest::POSSIBLE_ADDITIONAL_PAYMENTS, true))) {
                $reviewReason = null;
            }
            $status = $reviewReason !== null ? 'review' : ($positions === [] ? 'ignored' : ($observation['confirmed'] ? 'verified' : 'confirming'));
            if (in_array($status, ['confirming', 'verified'], true)) {
                $height = $observation['block']['height'];
                $changes['confirmation_block_height'] = $height;
                $changes['confirmation_target_height'] = $height + (int) $request->quote_snapshot['verification_policy']['minimum_confirmations'] - 1;
                $changes['observed_confirmations'] = $observation['confirmations'];
                $changes['next_attempt_at'] = $this->retryAt($receipt, $request, waitingForBlocks: true);
            }
            $receipt->update([...$changes, 'status' => $status, 'processed_at' => in_array($status, ['ignored', 'verified', 'review'], true) ? now() : null,
                'next_attempt_at' => in_array($status, ['ignored', 'verified', 'review'], true) ? null
                    : $changes['next_attempt_at'],
                'last_error_code' => match ($reviewReason) {
                    'economic_event_changed' => $reviewReason,
                    null => ($observation['solid_receipt_missing'] ?? false) ? 'solid_receipt_unavailable' : null,
                    default => 'manual_review_required',
                },
            ]);
            $this->stopExhausted($receipt, $request, $order);
        }, 3);
    }

    private function retryAt(CryptoWebhookReceipt $receipt, CryptoPaymentRequest $request, bool $waitingForBlocks = false): CarbonImmutable
    {
        $interval = match ($request->network) {
            'bitcoin-mainnet', 'bitcoin-testnet' => 600,
            'litecoin-mainnet', 'litecoin-testnet' => 150,
            default => 60,
        };

        $retryAt = now()->toImmutable()->addSeconds(min(3600, $interval * (2 ** min(7, $receipt->verification_attempts))));
        $deadline = $receipt->received_at->addHours(self::MAX_AGE_HOURS);
        if ($waitingForBlocks && $deadline->isPast() && $receipt->last_error_code === null) {
            return now()->toImmutable()->addHours(6);
        }

        return ! $waitingForBlocks && $retryAt->gt($deadline) ? $deadline : $retryAt;
    }

    private function exhausted(CryptoWebhookReceipt $receipt): bool
    {
        return $receipt->verification_attempts >= self::MAX_ATTEMPTS
            || $receipt->received_at->lte(now()->subHours(self::MAX_AGE_HOURS));
    }

    /** Called under the merchant, order and request locks; never treats a timeout as payment evidence. */
    private function stopExhausted(CryptoWebhookReceipt $receipt, CryptoPaymentRequest $request, Order $order, ?CryptoWebhookReceipt $previous = null): void
    {
        if (! in_array($receipt->status, ['pending', 'confirming'], true) || (! $this->exhausted($receipt) && ! ($previous && $this->exhausted($previous)))
            || $this->awaitingConfirmations($receipt, $request)) {
            return;
        }
        $receipt->update(['status' => 'review', 'processed_at' => now(), 'next_attempt_at' => null, 'last_error_code' => 'verification_exhausted']);
        $this->flagForReview($request, $order, 'verification_exhausted');
    }

    private function flagForReview(CryptoPaymentRequest $request, Order $order, string $reason): void
    {
        if ($request->review_reason === null) {
            $request->update(['status' => 'review', 'review_reason' => $reason, 'settlement_next_attempt_at' => now()]);
        }
        CryptoCheckoutGuard::markOrderForReview($order);
    }

    private function awaitingConfirmations(CryptoWebhookReceipt $receipt, CryptoPaymentRequest $request): bool
    {
        if ($receipt->status !== 'confirming' || $request->credited_at !== null || $request->review_reason !== null
            || $request->status === 'review' || $receipt->confirmation_failures >= self::MAX_CONFIRMATION_FAILURES
            || ($receipt->last_error_code !== null && ($receipt->last_error_code !== 'verification_failed' || $receipt->confirmation_target_height === null))) {
            return false;
        }
        $order = $request->order;
        if (! $order || ! CryptoCheckoutGuard::canCreditOrder($order)) {
            return false;
        }
        $gross = '0';
        $waiting = false;
        foreach ($request->chainEvents()->where('merchant_id', $request->merchant_id)->whereNull('orphaned_at')->get() as $event) {
            if ($event->verified_at === null || $event->network !== $request->network || $event->asset !== $request->asset
                || $event->block_time->lt($request->created_at) || $event->block_time->gt($request->expires_at)) {
                return false;
            }
            $waiting = $waiting || ($event->transaction_hash === $receipt->transaction_hash && $event->confirmed_at === null);
            $gross = bcadd($gross, $event->amount_units, 0);
        }

        return $waiting && bccomp($gross, $request->due_units, 0) === 0;
    }

    /** @param list<int> $peerIds */
    private function defer(CryptoWebhookReceipt $receipt, CryptoPaymentRequest $request, array $peerIds, bool $exhausted = false): void
    {
        DB::transaction(function () use ($receipt, $request, $peerIds, $exhausted): void {
            Merchant::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($receipt->merchant_id);
            $order = Order::query()->withoutGlobalScopes()->where('merchant_id', $receipt->merchant_id)->lockForUpdate()->findOrFail($request->order_id);
            $request = CryptoPaymentRequest::query()->forMerchant($receipt->merchant_id)->lockForUpdate()->findOrFail($request->id);
            $receipt = CryptoWebhookReceipt::query()->forMerchant($receipt->merchant_id)->lockForUpdate()->findOrFail($receipt->id);
            $previous = null;
            if (! $exhausted) {
                $previous = CryptoWebhookReceipt::query()->forMerchant($receipt->merchant_id)
                    ->where('crypto_payment_request_id', $request->id)->where('transaction_hash', $receipt->transaction_hash)
                    ->whereIn('id', $peerIds)->where('status', 'confirming')->whereNotNull('confirmation_target_height')
                    ->orderByDesc('last_checked_at')->orderByDesc('confirmation_failures')->orderBy('received_at')->first();
                if ($previous !== null) {
                    $receipt->fill($previous->only(['confirmation_block_height', 'confirmation_target_height', 'observed_confirmations', 'confirmation_failures']));
                }
                $nextAttempt = $this->retryAt($receipt, $request);
                if ($receipt->confirmation_target_height !== null && ($this->exhausted($receipt) || ($previous && $this->exhausted($previous)))) {
                    $nextAttempt = now()->toImmutable()->addMinutes(5);
                }
                $receipt->update([
                    'status' => $previous !== null || $receipt->status === 'verified' ? 'confirming' : $receipt->status,
                    'processed_at' => null, 'next_attempt_at' => $nextAttempt,
                    'confirmation_failures' => min(255, $receipt->confirmation_failures + 1),
                    'verification_attempts' => min(4294967295, $receipt->verification_attempts + 1),
                    'last_checked_at' => now(), 'last_error_code' => 'verification_failed',
                ]);
            }
            $this->stopExhausted($receipt, $request, $order, $previous);
            // Share only attempted observations so a fresh address check keeps its first attempt.
            if (! $exhausted) {
                $this->shareResult($receipt, $peerIds);
            }
        }, 3);
    }

    /** Share only with deliveries that existed before this observation; later callbacks still trigger fresh reads.
     * @param  list<int>  $peerIds
     */
    private function shareResult(CryptoWebhookReceipt $receipt, array $peerIds, bool $confirmed = false): void
    {
        $resolvesExhaustion = in_array($receipt->status, ['verified', 'ignored'], true)
            || ($confirmed && $receipt->status === 'review' && $receipt->last_error_code === 'manual_review_required');
        $peers = CryptoWebhookReceipt::query()->forMerchant($receipt->merchant_id)
            ->where('crypto_payment_request_id', $receipt->crypto_payment_request_id)->where('transaction_hash', $receipt->transaction_hash)
            ->whereIn('id', $peerIds)->whereKeyNot($receipt->id)->orderBy('id')->lockForUpdate()->get();
        foreach ($peers as $peer) {
            if (! in_array($peer->status, ['pending', 'confirming'], true)
                && ! ($resolvesExhaustion && $peer->status === 'review' && $peer->last_error_code === 'verification_exhausted')) {
                continue;
            }
            $peer->update([
                ...$receipt->only(['confirmation_block_height', 'confirmation_target_height', 'observed_confirmations', 'confirmation_failures']),
                'status' => $receipt->status, 'processed_at' => $receipt->processed_at, 'last_checked_at' => $receipt->last_checked_at,
                'last_error_code' => $receipt->last_error_code, 'next_attempt_at' => $receipt->next_attempt_at,
                'verification_attempts' => min(4294967295, $peer->verification_attempts + 1),
            ]);
        }
    }
}
