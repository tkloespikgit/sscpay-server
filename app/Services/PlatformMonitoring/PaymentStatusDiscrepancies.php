<?php

namespace App\Services\PlatformMonitoring;

use App\Models\Order;
use App\Models\OrderGatewayStatusEvent;
use App\Models\PlatformMonitorAlert;
use App\Services\OrderPaymentStatusService;
use App\Support\PlatformMonitoringSettings;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class PaymentStatusDiscrepancies
{
    public const KEY = 'payment-status-mismatch';

    private const UNPAID_TERMINAL = ['failed', 'cancelled', 'expired'];

    public function __construct(private readonly MonitorStore $store) {}

    public static function enabled(): bool
    {
        return (bool) config('platform-monitoring.payment_discrepancies_enabled');
    }

    public function capture(Order $order, OrderGatewayStatusEvent $event, ?int $queriedChannelId): void
    {
        if (! self::enabled()) {
            return;
        }

        $paidLocally = $order->paid_at !== null || ! in_array($order->status, Order::NEVER_PAID_STATUSES, true);
        $paidRemotely = $event->status === 'paid';
        $mismatch = $paidLocally !== $paidRemotely;
        $confirmedOutcome = in_array($event->outcome, ['accepted', 'duplicate'], true);
        $confirmedQuery = $event->source === 'query' && $queriedChannelId !== null
            && ($confirmedOutcome || in_array($event->outcome, ['protected', 'amount_mismatch'], true));

        if ((! $paidRemotely && ! in_array($event->status, self::UNPAID_TERMINAL, true))
            || ($mismatch ? ! $confirmedQuery : ! $confirmedOutcome)
            || ($event->source === 'query' && ! $confirmedQuery)
            || ! PlatformMonitoringSettings::enabled()) {
            return;
        }

        $query = OrderGatewayStatusEvent::query()->withoutGlobalScopes()
            ->where('merchant_id', $order->merchant_id)->where('order_id', $order->id)
            ->where('gateway_reference', $event->gateway_reference);
        if (! $mismatch && ! (clone $query)->where('monitor_pending', true)->exists()
            && ! $this->current($order->id, $event->gateway_reference)->exists()) {
            return;
        }

        $method = $order->paymentMethodConfig();
        if (! $method || ($event->source === 'query' && (int) $method->id !== $queriedChannelId)) {
            return;
        }

        $event->forceFill([
            'monitor_pending' => true,
            'monitor_snapshot' => [
                'mismatch' => $mismatch,
                'platform_status' => $order->status,
                'platform_paid' => $paidLocally,
                'payment_method_id' => $method->id,
                'channel' => $method->name ?: $method->method_code,
            ],
        ])->save();
    }

    public function collect(): void
    {
        if (! self::enabled()) {
            return;
        }

        OrderGatewayStatusEvent::query()->withoutGlobalScopes()->where('monitor_pending', true)
            ->orderBy('id')->limit(500)->get()->each(fn (OrderGatewayStatusEvent $event) => $this->process($event));

        $open = DB::table('platform_payment_discrepancies')->whereNull('resolved_at');
        $count = (clone $open)->distinct()->count('order_id');
        $oldest = $open->min('first_seen_at');
        $this->store->observe(self::KEY, $count > 0 ? 'critical' : 'healthy', [
            'count' => $count,
            'seconds' => $oldest ? (int) Carbon::parse($oldest)->diffInSeconds(now()) : 0,
            'stage' => self::KEY,
        ], trackAlert: false);
    }

    private function process(OrderGatewayStatusEvent $event): void
    {
        $snapshot = $event->monitor_snapshot;
        $key = self::KEY.':'.$snapshot['payment_method_id'];
        DB::transaction(function () use ($event, $snapshot, $key): void {
            $reading = DB::table('platform_monitor_readings');
            $reading->insertOrIgnore(['key' => $key, 'status' => 'unknown', 'details' => '{}']);
            $reading->where('key', $key)->lockForUpdate()->first();

            $order = Order::query()->withoutGlobalScopes()->withTrashed()
                ->where('merchant_id', $event->merchant_id)->lockForUpdate()->find($event->order_id);
            $pending = OrderGatewayStatusEvent::query()->withoutGlobalScopes()
                ->whereKey($event->id)->where('monitor_pending', true);
            if (! $pending->toBase()->update(['monitor_pending' => false])) {
                return;
            }

            if (! $order || $order->trashed() || $order->gatewayOrderReference() !== $event->gateway_reference
                || (int) $order->paymentMethodConfig()?->id !== (int) $snapshot['payment_method_id']
                || OrderGatewayStatusEvent::query()->withoutGlobalScopes()
                    ->where('merchant_id', $event->merchant_id)->where('order_id', $event->order_id)
                    ->where('gateway_reference', $event->gateway_reference)->where('id', '>', $event->id)
                    ->whereNotNull('monitor_snapshot')->exists()) {
                return;
            }

            $current = $this->current($order->id, $event->gateway_reference)
                ->where('payment_method_id', $snapshot['payment_method_id'])->lockForUpdate()->first();
            $mismatch = $snapshot['mismatch'];
            if (! $mismatch && ! $current) {
                return;
            }

            $active = DB::table('platform_payment_discrepancies')
                ->where('payment_method_id', $snapshot['payment_method_id'])->whereNull('resolved_at');
            $count = (clone $active)->when(! $mismatch, fn ($rows) => $rows->where('id', '!=', $current->id))
                ->distinct()->count('order_id');
            if ($mismatch && ! $current && ! (clone $active)->where('order_id', $order->id)->exists()) {
                $count++;
            }
            $oldest = $active->when(! $mismatch, fn ($rows) => $rows->where('id', '!=', $current->id))->min('first_seen_at')
                ?? ($mismatch ? $event->created_at : null);
            $this->store->observe($key, $count > 0 ? 'critical' : 'healthy', [
                'count' => $count,
                'channel' => $snapshot['channel'],
                'stage' => self::KEY,
                'seconds' => $oldest ? (int) Carbon::parse($oldest)->diffInSeconds(now()) : 0,
            ], immediate: true);

            if ($current) {
                DB::table('platform_payment_discrepancies')->where('id', $current->id)->update([
                    'last_event_id' => $event->id,
                    'resolved_at' => $mismatch ? null : now(),
                ]);
            } else {
                DB::table('platform_payment_discrepancies')->insert([
                    'alert_id' => PlatformMonitorAlert::query()->where('key', $key)->whereNull('resolved_at')->sole()->id,
                    'order_id' => $order->id,
                    'gateway_reference' => $event->gateway_reference,
                    'payment_method_id' => $snapshot['payment_method_id'],
                    'first_event_id' => $event->id,
                    'last_event_id' => $event->id,
                    'first_seen_at' => $event->created_at,
                    'recheck_at' => now()->addMinutes(5),
                ]);
            }

            DB::afterCommit(fn () => Log::log($mismatch ? 'warning' : 'info', 'payment-status-mismatch: '.$event->outcome, [
                'order_no' => $order->order_no,
                'payment_method_id' => $snapshot['payment_method_id'],
                'platform_status' => $snapshot['platform_status'],
                'platform_paid' => $snapshot['platform_paid'],
                'gateway_status' => $event->status,
                'result' => $mismatch ? 'confirmed_mismatch' : 'resolved',
            ]));
        }, 3);
    }

    public function recheckDue(OrderPaymentStatusService $payments): void
    {
        if (! self::enabled()) {
            return;
        }

        $due = DB::table('platform_payment_discrepancies')->whereNull('resolved_at')
            ->where('recheck_at', '<=', now())->orderBy('recheck_at')->orderBy('id')->limit(5)->get();
        foreach ($due as $item) {
            $minutes = match ($item->rechecks) {
                0 => 15,
                1 => 30,
                default => 60,
            };
            $claimed = DB::table('platform_payment_discrepancies')->where('id', $item->id)
                ->whereNull('resolved_at')->where('rechecks', $item->rechecks)
                ->increment('rechecks', 1, ['recheck_at' => now()->addMinutes($minutes)]);
            if (! $claimed) {
                continue;
            }

            $merchantId = OrderGatewayStatusEvent::query()->withoutGlobalScopes()
                ->whereKey($item->first_event_id)->value('merchant_id');
            $order = Order::query()->withoutGlobalScopes()->whereNull('deleted_at')
                ->where('merchant_id', $merchantId)->find($item->order_id);
            if (! $order || $order->gatewayOrderReference() !== $item->gateway_reference
                || (int) $order->paymentMethodConfig()?->id !== (int) $item->payment_method_id) {
                DB::table('platform_payment_discrepancies')->where('id', $item->id)->update(['recheck_at' => null]);

                continue;
            }

            try {
                $payments->queryAndApply($order, requiredGatewayReference: $item->gateway_reference,
                    requiredPaymentMethodId: (int) $item->payment_method_id);
            } catch (Throwable $e) {
                Log::warning('payment-status-mismatch: recheck failed', [
                    'order_no' => $order->order_no, 'exception_class' => $e::class,
                ]);
            }
        }
    }

    public function ordersFor(PlatformMonitorAlert $alert, int $page): LengthAwarePaginator
    {
        return DB::table('platform_payment_discrepancies as differences')->where('differences.alert_id', $alert->id)
            ->join('order_gateway_status_events as original', 'original.id', '=', 'differences.first_event_id')
            ->join('order_gateway_status_events as latest', 'latest.id', '=', 'differences.last_event_id')
            ->join('orders', function ($join): void {
                $join->on('orders.id', '=', 'differences.order_id')->on('orders.merchant_id', '=', 'latest.merchant_id');
            })
            ->leftJoin('merchants', 'merchants.id', '=', 'latest.merchant_id')
            ->orderByRaw('CASE WHEN differences.resolved_at IS NULL THEN 0 ELSE 1 END')
            ->orderByDesc('differences.id')
            ->paginate(10, [
                'differences.*', 'orders.order_no', 'orders.merchant_order_no', 'orders.deleted_at',
                'merchants.name as merchant', 'latest.status as gateway_status', 'latest.gateway_updated_at',
                'latest.created_at as checked_at', 'latest.monitor_snapshot', 'original.status as original_gateway_status',
            ], 'impactPage', $page);
    }

    private function current(int $orderId, string $reference): Builder
    {
        return DB::table('platform_payment_discrepancies')->where('order_id', $orderId)
            ->where('gateway_reference', $reference)->whereNull('resolved_at');
    }
}
