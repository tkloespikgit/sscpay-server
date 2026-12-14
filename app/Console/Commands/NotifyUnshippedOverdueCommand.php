<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Models\Scopes\MerchantScope;
use App\Services\TelegramNotificationRouter;
use App\Support\OrderTelegramSummary;
use App\Support\TelegramNotificationKind;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * 按商户汇总超期未发货订单，排除支付后起算的订单。物流跟踪开关不影响提醒。
 * 链上订单没有法币结算模式，人工确认时用 normal_status 记录支付后起算。
 */
class NotifyUnshippedOverdueCommand extends Command
{
    protected $signature = 'orders:notify-unshipped-overdue';

    protected $description = '汇总超期未发货订单并发送商户 Telegram 通知';

    public function handle(TelegramNotificationRouter $routes): int
    {
        $settings = $routes->settings(TelegramNotificationKind::UnshippedOverdue);

        if (! $settings['enabled']) {
            return self::SUCCESS;
        }

        $hours = $settings['unshipped_days'] * 24;
        $deadline = now()->subHours($hours);

        $orders = Order::query()->withoutGlobalScope(MerchantScope::class)
            ->paidUnshipped()
            ->withCompletedCombinedPayment()
            ->where(fn (Builder $query): Builder => $query->whereNull('settlement_mode')
                ->orWhere('settlement_mode', '!=', 'immediate'))
            ->where(fn (Builder $query): Builder => $query->where('payment_type', '!=', 'crypto')
                ->orWhereNull('normal_status')
                ->orWhere('normal_status', '!=', Order::STATUS_PENDING_SETTLEMENT))
            ->whereNotNull('paid_at')
            ->where('paid_at', '<=', $deadline)
            ->orderBy('paid_at')
            ->get(['id', 'merchant_id', 'order_no', 'merchant_order_no', 'transaction_id', 'payment_method_id', 'payment_method', 'paid_at', 'currency', 'amount']);

        if ($orders->isEmpty()) {
            $this->info('No overdue unshipped orders.');

            return self::SUCCESS;
        }

        $sent = 0;

        $orders->groupBy('merchant_id')->each(function (Collection $group, $merchantId) use ($routes, $hours, &$sent): void {
            $rows = array_map(fn (array $details): array => ['order' => $details], OrderTelegramSummary::detailsForOrders($group));
            $batches = $routes->messages(TelegramNotificationKind::UnshippedOverdue, [
                'count' => $group->count(),
                'hours' => $hours,
            ], $rows);
            $notified = false;

            foreach ($batches as $batch) {
                $notified = $routes->send(TelegramNotificationKind::UnshippedOverdue, $batch['message'], (int) $merchantId)->sent || $notified;
            }

            if ($notified) {
                $sent++;
            }
        });

        $this->info("Notified {$sent} merchant(s); {$orders->count()} order(s) overdue.");

        return self::SUCCESS;
    }
}
