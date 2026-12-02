<?php

namespace App\Services;

use App\Models\Order;
use App\Models\PaymentMethod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * 渠道的日/月金额和每日笔数按跨商户成交统计。
 * 锁定读取保证 MySQL REPEATABLE READ 下等待渠道锁后能读到最新成交。
 */
class PaymentCapacityService
{
    /** @return array{day: ?string, month: ?string, count: ?int} */
    public function remaining(PaymentMethod $method): array
    {
        $now = Carbon::now(config('app.timezone', 'UTC'));
        $day = $this->paidInWindow($method, $now->copy()->startOfDay(), $now->copy()->endOfDay());
        $month = $this->paidInWindow($method, $now->copy()->startOfMonth(), $now->copy()->endOfMonth());

        return [
            'day' => $method->isUnlimited('max_amount_per_day') ? null
                : bcsub((string) $method->max_amount_per_day, (string) (clone $day)->sum('converted_amount'), 2),
            'month' => $method->isUnlimited('max_amount_per_month') ? null
                : bcsub((string) $method->max_amount_per_month, (string) $month->sum('converted_amount'), 2),
            'count' => $method->isUnlimited('max_count_per_day') ? null
                : (int) $method->max_count_per_day - $day->count(),
        ];
    }

    public function permits(PaymentMethod $method, string $amountUsd): bool
    {
        if (bccomp($amountUsd, '0', 2) <= 0
            || (! $method->isUnlimited('max_amount_per_transaction')
                && bccomp($amountUsd, (string) $method->max_amount_per_transaction, 2) > 0)) {
            return false;
        }
        $remaining = $this->remaining($method);

        return ($remaining['day'] === null || bccomp($remaining['day'], $amountUsd, 2) >= 0)
            && ($remaining['month'] === null || bccomp($remaining['month'], $amountUsd, 2) >= 0)
            && ($remaining['count'] === null || $remaining['count'] > 0);
    }

    private function paidInWindow(PaymentMethod $method, Carbon $start, Carbon $end): Builder
    {
        return Order::query()->withoutGlobalScopes()->where('payment_method_id', $method->id)
            ->paidEver()
            ->where(fn (Builder $query) => $query->whereBetween('paid_at', [$start, $end])
                ->orWhere(fn (Builder $legacy) => $legacy->whereNull('paid_at')->whereBetween('created_at', [$start, $end])))->sharedLock();
    }
}
