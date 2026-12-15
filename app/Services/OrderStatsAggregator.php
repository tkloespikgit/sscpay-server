<?php

namespace App\Services;

use App\Console\Commands\AggregateOrderStats;
use App\Models\MerchantBalanceTransaction;
use App\Models\Order;
use App\Models\OrderDailyStat;
use App\Models\OrderRefund;
use App\Models\OrderStatsRun;
use App\Models\Scopes\MerchantScope;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * 订单每日统计的聚合器（商户 × 应用 × 支付方式），落 order_daily_stats。
 *
 * 【归日口径：事件时间】每个指标按各自事件真正发生的时间归日，而不是下单时间：
 *
 *   | 指标     | 时间锚点                                   | 金额                      |
 *   |----------|--------------------------------------------|---------------------------|
 *   | 支付成功 | orders.paid_at（空则 created_at）          | orders.converted_amount   |
 *   | 失败     | orders.failed_at（空则 created_at）        | orders.converted_amount   |
 *   | 退款     | order_refunds.created_at                   | order_refunds.amount_usd  |
 *   | 拒付     | 拒付本金流水的 created_at                  | 流水金额取绝对值          |
 *
 * 这样过去的日子一旦统计完就基本不再变动（三天前付的款今天退，落进今天那格）。
 * paid_at/failed_at 的 NULL 兜底回 created_at，口径与
 * PaymentService::dailyStatsForMethods() 对历史订单的处理完全一致——两边若不一致，
 * 看板和风控限额会对不上，那正是 DashboardOrderStatsAlignmentTest 盯的那类 bug。
 *
 * 【为什么是 delete-then-insert 而不是 upsert】upsert 只能改写仍然出现在结果集里的
 * 键，抹不掉已经不该存在的行：某天先统计出 (商户1, 应用3, 渠道7) = 5 笔，随后这批
 * 订单被软删除，重算时该键不再出现在任何一条查询结果里，upsert 不会碰它——那 5 笔
 * 就永远留着了。整日删掉重插才是自愈的。
 *
 * 【重算窗口】"事件时间"让绝大多数历史不再变动，但有两个例外必须靠滚动重算兜住：
 * 网关可能带着真实 paid_at 延迟补推（OrderPaymentStatusService 优先采用 payload 里的
 * 时间，会写进过去的某一天），以及定时任务失败一次之后的自愈。所以调度是
 * 每天凌晨重算最近若干天，而不是只算昨天一天。
 *
 * @see AggregateOrderStats
 */
class OrderStatsAggregator
{
    public const DATE_LOCK_PREFIX = 'order-stats:aggregate:';

    /** 分组键的维度列，顺序即 groupBy 顺序。 */
    private const DIMENSIONS = ['merchant_id', 'application_id', 'payment_method_id'];

    /**
     * 重算某一天的统计。整日删掉重插，可反复执行。
     *
     * @return int 写入的统计行数（0 表示当天确实没有任何交易）
     */
    public function aggregateDate(\DateTimeInterface $date): int
    {
        $day = Carbon::parse($date->format('Y-m-d'), config('app.timezone'));

        return Cache::lock(self::DATE_LOCK_PREFIX.$day->toDateString(), 120)
            ->block(0, fn (): int => $this->replaceDailyStats($day));
    }

    private function replaceDailyStats(Carbon $day): int
    {
        $startedAt = microtime(true);
        [$from, $to] = [$day->copy()->startOfDay(), $day->copy()->endOfDay()];

        $buckets = [];

        $this->collectCreated($buckets, $from, $to);
        $this->collectPaid($buckets, $from, $to);
        $this->collectFailed($buckets, $from, $to);
        $this->collectUnpaidTerminal($buckets, $from, $to);
        $this->collectRefunded($buckets, $from, $to);
        $this->collectChargeback($buckets, $from, $to);

        $rows = $this->toRows($buckets, $day);

        DB::transaction(function () use ($day, $rows, $startedAt) {
            OrderDailyStat::query()->where('stat_date', $day->toDateString())->delete();

            foreach (array_chunk($rows, 500) as $chunk) {
                OrderDailyStat::query()->insert($chunk);
            }
            OrderStatsRun::query()->updateOrCreate(
                ['stat_date' => $day->toDateString()],
                [
                    'completed_at' => now(),
                    'rows_written' => count($rows),
                    'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                    'metrics_version' => OrderStatsRun::CURRENT_METRICS_VERSION,
                ],
            );
        });

        return count($rows);
    }

    /**
     * 重算最近 $days 天（含今天）。
     *
     * @return int 写入的总行数
     */
    public function aggregateRecentDays(int $days): int
    {
        $written = 0;

        for ($i = $days - 1; $i >= 0; $i--) {
            $written += $this->aggregateDate(now()->subDays($i));
        }

        return $written;
    }

    /**
     * 重算 [$from, $to] 闭区间内的每一天（含首尾），返回写入的总行数。
     *
     * 供后台「订单统计」页的手动刷新使用：刷新范围要跟着用户当前选择的
     * 统计周期走（当天 / 昨天 / 当月 / 上一月），而周期是日期区间而不是
     * 「最近 N 天」，所以这里不能直接复用 aggregateRecentDays()。
     *
     * 逐日调用已有的 aggregateDate()，不另写一套取数逻辑——手动刷新与
     * 定时任务（AggregateOrderStats）必须落在同一条代码路径上，否则两边
     * 的统计口径迟早会漂移出差异，而这种差异极难排查。
     *
     * 日期解析统一走系统时区，与 aggregateDate() 内部保持一致。
     *
     * @return int{0, int} 写入的总行数
     */
    public function aggregateDateRange(\DateTimeInterface $from, \DateTimeInterface $to): int
    {
        $timezone = config('app.timezone');
        $start = Carbon::parse($from->format('Y-m-d'), $timezone)->startOfDay();
        $end = Carbon::parse($to->format('Y-m-d'), $timezone)->endOfDay();

        // 传反了区间（理论上不该发生，但 $from/$to 来自筛选器）就直接不动表，
        // 静默把两个日期对调会算出一批天没意义的统计。
        if ($start->greaterThan($end)) {
            return 0;
        }

        $written = 0;

        // 用副本推进游标，避免改动入参对象（Carbon 是可变对象）。
        for ($cursor = $start->copy(); $cursor->lessThanOrEqualTo($end); $cursor->addDay()) {
            $written += $this->aggregateDate($cursor->copy());
        }

        return $written;
    }

    // ------------------------------------------------------------------
    // 每日指标的取数
    // ------------------------------------------------------------------

    /** 未软删除的支付订单按创建日计数，包含仍在等待支付的订单。 */
    private function collectCreated(array &$buckets, Carbon $from, Carbon $to): void
    {
        $rows = $this->orders()->whereBetween('created_at', [$from, $to])
            ->selectRaw(implode(',', self::DIMENSIONS).', COUNT(*) as c')
            ->groupBy(self::DIMENSIONS)->get();

        $this->merge($buckets, $rows, 'created_orders');
    }

    /** 失败按 failed_at（缺省创建日），取消和过期按创建日；pending 不参与终态。 */
    private function collectUnpaidTerminal(array &$buckets, Carbon $from, Carbon $to): void
    {
        $rows = $this->orders()->where(function (Builder $query) use ($from, $to): void {
            $query->where(fn (Builder $failed): Builder => $failed
                ->where('status', 'failed')
                ->where(fn (Builder $event): Builder => $this->whereEventBetween($event, 'failed_at', $from, $to)))
                ->orWhere(fn (Builder $other): Builder => $other
                    ->whereIn('status', ['cancelled', 'expired'])
                    ->whereBetween('created_at', [$from, $to]));
        })->selectRaw(implode(',', self::DIMENSIONS).', COUNT(*) as c')
            ->groupBy(self::DIMENSIONS)->get();

        $this->merge($buckets, $rows, 'unpaid_terminal_orders');
    }

    /**
     * 支付成功：口径是 Order::scopePaidEver()（NEVER_PAID_STATUSES 的补集），
     * 只要支付成功过就算，不看订单终态——订单一发货状态就流转成 shipped，
     * 只数 status='paid' 会把已发货/已完成的成交额全漏掉。
     */
    private function collectPaid(array &$buckets, Carbon $from, Carbon $to): void
    {
        $rows = $this->orders()
            ->paidEver()
            ->where(fn (Builder $q) => $this->whereEventBetween($q, 'paid_at', $from, $to))
            ->selectRaw(implode(',', self::DIMENSIONS).', COUNT(*) as c, COALESCE(SUM(converted_amount), 0) as a')
            ->groupBy(self::DIMENSIONS)
            ->get();

        $this->merge($buckets, $rows, 'paid_orders', 'paid_amount');
    }

    /** 失败：只数 status='failed'，不含 cancelled/expired（业务方指定口径）。 */
    private function collectFailed(array &$buckets, Carbon $from, Carbon $to): void
    {
        $rows = $this->orders()
            ->where('status', 'failed')
            ->where(fn (Builder $q) => $this->whereEventBetween($q, 'failed_at', $from, $to))
            ->selectRaw(implode(',', self::DIMENSIONS).', COUNT(*) as c, COALESCE(SUM(converted_amount), 0) as a')
            ->groupBy(self::DIMENSIONS)
            ->get();

        $this->merge($buckets, $rows, 'failed_orders', 'failed_amount');
    }

    /**
     * 退款：按退款单归日。订单数用 COUNT(DISTINCT order_id)——同一单当天多次
     * 部分退款算一单（用户问的是"退款订单笔数"）。这个数事后无法从日汇总反推，
     * 所以必须在这里就定死口径。
     */
    private function collectRefunded(array &$buckets, Carbon $from, Carbon $to): void
    {
        $rows = $this->joinedToOrders(OrderRefund::query()->withoutGlobalScopes()->toBase(), 'order_refunds')
            ->whereBetween('order_refunds.created_at', [$from, $to])
            ->selectRaw($this->orderDimensions().', COUNT(DISTINCT order_refunds.order_id) as c, COALESCE(SUM(order_refunds.amount_usd), 0) as a')
            ->groupBy($this->orderDimensionColumns())
            ->get();

        $this->merge($buckets, $rows, 'refunded_orders', 'refunded_amount');
    }

    /**
     * 拒付：按拒付本金流水归日（金额取绝对值，流水里是负数）。
     * 只取 TYPE_CHARGEBACK 不取 TYPE_CHARGEBACK_FEE——手续费是平台收的，
     * 不是被拒付的订单金额。
     */
    private function collectChargeback(array &$buckets, Carbon $from, Carbon $to): void
    {
        $rows = $this->joinedToOrders(
            MerchantBalanceTransaction::query()->withoutGlobalScopes()->toBase(),
            'merchant_balance_transactions'
        )
            ->where('merchant_balance_transactions.type', MerchantBalanceTransaction::TYPE_CHARGEBACK)
            ->whereBetween('merchant_balance_transactions.created_at', [$from, $to])
            ->selectRaw($this->orderDimensions().', COUNT(DISTINCT merchant_balance_transactions.order_id) as c, COALESCE(SUM(ABS(merchant_balance_transactions.amount)), 0) as a')
            ->groupBy($this->orderDimensionColumns())
            ->get();

        $this->merge($buckets, $rows, 'chargeback_orders', 'chargeback_amount');
    }

    // ------------------------------------------------------------------
    // 查询构造
    // ------------------------------------------------------------------

    /**
     * 统计用的订单查询。
     *
     * 只摘 MerchantScope（统计本来就是全平台口径，且命令行没有登录态），
     * **不能用不带参的 withoutGlobalScopes()**——那会把软删除作用域一起摘掉，
     * 把已删除的订单算进来。软删除订单一律排除，与 DashboardService 对齐。
     */
    private function orders(): Builder
    {
        // 人工尾款是履约凭证；已关联的真实支付订单自行计入渠道成交。
        return Order::query()->withoutGlobalScopes([MerchantScope::class])->withoutCombinedReceipts();
    }

    /**
     * 事件时间落在窗口内。历史订单该时间戳为 NULL，回退用 created_at 判断——
     * 写法照搬 PaymentService::dailyStatsForMethods()，两边口径必须一致。
     */
    private function whereEventBetween(Builder $query, string $column, Carbon $from, Carbon $to): Builder
    {
        return $query->whereBetween($column, [$from, $to])
            ->orWhere(fn (Builder $legacy) => $legacy
                ->whereNull($column)
                ->whereBetween('created_at', [$from, $to]));
    }

    /**
     * 把退款单/余额流水 join 回 orders 取维度（应用、支付方式）。
     *
     * 用 join 而不是 leftJoin：orders 是财务记录，外键都是 restrictOnDelete，
     * 不会出现孤儿退款单。但要显式排除软删除订单，口径与 orders() 一致。
     */
    private function joinedToOrders(QueryBuilder $query, string $table): QueryBuilder
    {
        return $query
            ->join('orders', 'orders.id', '=', $table.'.order_id')
            ->whereNull('orders.deleted_at');
    }

    /** join 场景下的维度取值，payment_method_id 为空时归到 0（未知渠道）。 */
    private function orderDimensions(): string
    {
        return 'orders.merchant_id, orders.application_id, COALESCE(orders.payment_method_id, 0) as payment_method_id';
    }

    /** @return array<int, Expression|string> */
    private function orderDimensionColumns(): array
    {
        return ['orders.merchant_id', 'orders.application_id', DB::raw('COALESCE(orders.payment_method_id, 0)')];
    }

    // ------------------------------------------------------------------
    // 合并与落库
    // ------------------------------------------------------------------

    /**
     * 把一次分组查询的结果并进 $buckets，键为 "商户|应用|渠道"。
     *
     * @param  iterable<object>  $rows
     */
    private function merge(array &$buckets, iterable $rows, string $countColumn, ?string $amountColumn = null): void
    {
        foreach ($rows as $row) {
            $merchantId = (int) $row->merchant_id;
            $applicationId = (int) $row->application_id;
            $paymentMethodId = (int) ($row->payment_method_id ?? 0);

            $key = "{$merchantId}|{$applicationId}|{$paymentMethodId}";

            $buckets[$key] ??= [
                'merchant_id' => $merchantId,
                'application_id' => $applicationId,
                'payment_method_id' => $paymentMethodId,
            ] + array_fill_keys(OrderDailyStat::METRIC_COLUMNS, 0);

            $buckets[$key][$countColumn] = (int) $row->c;

            if ($amountColumn !== null) {
                $buckets[$key][$amountColumn] = (string) $row->a;
            }
        }
    }

    /**
     * 补上 stat_date / 时间戳，转成可直接 insert 的行。
     *
     * @return array<int, array<string, mixed>>
     */
    private function toRows(array $buckets, Carbon $day): array
    {
        $now = now();

        return array_values(array_map(fn (array $bucket) => $bucket + [
            'stat_date' => $day->toDateString(),
            'created_at' => $now,
            'updated_at' => $now,
        ], $buckets));
    }
}
