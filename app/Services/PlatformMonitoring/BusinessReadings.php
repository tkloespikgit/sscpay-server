<?php

namespace App\Services\PlatformMonitoring;

use App\Models\CryptoPaymentRequest;
use App\Models\CryptoWebhookReceipt;
use App\Models\MerchantFundFreeze;
use App\Models\Order;
use App\Models\OrderAccountingTask;
use App\Models\OrderSettlement;
use App\Support\CryptoRuntimeSettings;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

final class BusinessReadings
{
    public const WARNING_WAIT_SECONDS = 300;

    public const CRITICAL_WAIT_SECONDS = 900;

    public function __construct(private readonly MonitorStore $store) {}

    public function collect(): void
    {
        foreach (MonitorCatalog::BUSINESS as $key) {
            try {
                $reading = $this->reading($key);
                if ($reading === null) {
                    $this->store->observe($key, 'disabled');

                    continue;
                }
                $this->store->observe($key, match (true) {
                    $reading['seconds'] >= self::CRITICAL_WAIT_SECONDS => 'critical',
                    $reading['seconds'] >= self::WARNING_WAIT_SECONDS => 'warning',
                    default => 'healthy',
                }, $reading);
            } catch (Throwable) {
                $this->store->observe($key, 'unknown');
            }
        }

        $manual = OrderAccountingTask::query()->withoutGlobalScopes()
            ->where('status', OrderAccountingTask::STATUS_MANUAL_REVIEW)->count();
        $this->store->observe('manual-accounting', $manual > 0 ? 'attention' : 'healthy', ['count' => $manual]);
    }

    private function reading(string $key): ?array
    {
        $now = now();
        if ($key === 'crypto-verify' && ! CryptoRuntimeSettings::get('verification_enabled')) {
            return null;
        }
        if ($key === 'crypto-settlement' && (! CryptoRuntimeSettings::get('settlement_enabled')
            || ! CryptoRuntimeSettings::get('verification_enabled') || ! CryptoRuntimeSettings::get('history_enabled'))) {
            return null;
        }

        [$query, $oldest] = $this->backlog($key, $now) ?? match ($key) {
            'crypto-verify' => [
                CryptoWebhookReceipt::query()->withoutGlobalScopes()->whereIn('status', ['pending', 'confirming'])
                    ->where(fn (Builder $q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', $now)
                        ->orWhereNotNull('last_error_code'))
                    ->where(fn (Builder $q) => $q->where('status', 'pending')->orWhereNull('confirmation_target_height')->orWhereNotNull('last_error_code')),
                'received_at',
            ],
            'crypto-settlement' => [
                CryptoPaymentRequest::query()->withoutGlobalScopes()->whereNull('credited_at')->whereNull('review_reason')
                    ->where('settlement_next_attempt_at', '<=', $now)
                    ->whereHas('chainEvents', fn (Builder $events) => $events->withoutGlobalScopes()
                        ->whereColumn('crypto_chain_events.merchant_id', 'crypto_payment_requests.merchant_id')
                        ->whereNull('orphaned_at')->whereNotNull('verified_at')->whereNotNull('confirmed_at')),
                'settlement_next_attempt_at',
            ],
        };

        $seconds = fn (?string $at): int => $at === null ? 0 : max(0, $now->timestamp - Carbon::parse($at)->timestamp);
        if ($key === 'crypto-verify') {
            $groups = $query->select('merchant_id', 'crypto_payment_request_id')
                ->selectRaw('MIN(received_at) as eligible_at')
                ->groupBy('merchant_id', 'crypto_payment_request_id', 'transaction_hash');
            $networks = DB::query()->fromSub($groups->toBase(), 'due_receipts')
                ->join('crypto_payment_requests as payment', function ($join): void {
                    $join->on('payment.id', '=', 'due_receipts.crypto_payment_request_id')
                        ->on('payment.merchant_id', '=', 'due_receipts.merchant_id');
                })
                ->groupBy('payment.network')->select('payment.network')
                ->selectRaw('COUNT(*) as count, MIN(eligible_at) as oldest')->get();
        } elseif ($key === 'crypto-settlement') {
            $networks = $query->groupBy('network')->select('network')
                ->selectRaw('COUNT(*) as count, MIN(settlement_next_attempt_at) as oldest')->toBase()->get();
        } else {
            $row = $query->selectRaw('COUNT(*) as count, MIN('.$oldest.') as oldest')->toBase()->first();

            return ['count' => (int) $row->count, 'seconds' => $seconds($row->oldest), 'stage' => 'business'];
        }

        return [
            'count' => (int) $networks->sum('count'),
            'seconds' => $seconds($networks->min('oldest')),
            'stage' => 'business',
            'networks' => $networks->mapWithKeys(fn ($network) => [
                $network->network => ['count' => (int) $network->count, 'seconds' => $seconds($network->oldest)],
            ])->all(),
        ];
    }

    /** @return array{0: Builder, 1: string}|null */
    public function backlog(string $key, CarbonInterface $now): ?array
    {
        return match ($key) {
            'accounting' => [
                OrderAccountingTask::query()->withoutGlobalScopes()->where('status', OrderAccountingTask::STATUS_PENDING)
                    ->where(fn (Builder $q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', $now)
                        ->orWhereNotNull('last_error'))
                    ->where(fn (Builder $q) => $q->whereNull('last_error')
                        ->orWhere('last_error', '!=', OrderAccountingTask::REFUND_DETAIL_REQUIRED)),
                'created_at',
            ],
            'settlement' => [
                OrderSettlement::query()->withoutGlobalScopes()->where('status', 'pending')->where('due_at', '<=', $now)
                    ->whereHas('order', fn (Builder $q) => $this->eligibleOrder($q)->whereIn('status', ['paid', 'pending_settlement', 'shipped', 'completed', 'partially_refunded'])),
                'due_at',
            ],
            'fund-freeze' => [
                MerchantFundFreeze::query()->withoutGlobalScopes()->dueForAutoRelease($now)
                    ->where(fn (Builder $q) => $q->whereNull('order_id')->orWhereHas('order', fn (Builder $order) => $this->eligibleOrder($order)
                        ->whereNotIn('status', ['disputing', Order::STATUS_DISPUTE_REVIEW]))),
                'release_at',
            ],
            default => null,
        };
    }

    private function eligibleOrder(Builder $query): Builder
    {
        return $query->withoutGlobalScopes()->whereNull('orders.deleted_at')
            ->withoutUnresolvedGatewayReversal()->withCompletedCombinedPayment()
            ->where(fn (Builder $gateway) => $gateway->whereNull('gateway_status')->orWhere('gateway_status', '!=', 'disputing'))
            ->whereDoesntHave('activeDisputeEvent', fn (Builder $events) => $events->withoutGlobalScopes())
            ->whereDoesntHave('accountingTasks', fn (Builder $tasks) => $tasks->withoutGlobalScopes()->unsettledReversals());
    }
}
