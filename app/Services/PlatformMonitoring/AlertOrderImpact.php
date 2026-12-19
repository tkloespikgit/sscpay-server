<?php

namespace App\Services\PlatformMonitoring;

use App\Models\PlatformMonitorAlert;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

final readonly class AlertOrderImpact
{
    private const PER_PAGE = 15;

    private const CALLBACK = 'queue:notifications:SendOrderNotificationJob';

    public function __construct(private BusinessReadings $business, private QueueReadings $queues) {}

    public function forAlert(PlatformMonitorAlert $alert, User $viewer, int $page): ?array
    {
        abort_unless($viewer->is_super_admin && $viewer->status, 403);

        if (! in_array($alert->key, [self::CALLBACK, 'accounting', 'settlement', 'fund-freeze'], true)) {
            return null;
        }
        if ($alert->resolved_at !== null) {
            return ['state' => 'resolved'];
        }

        $now = now();

        if ($alert->key === self::CALLBACK) {
            try {
                return $this->callbacks($page, $now);
            } catch (Throwable) {
                return ['state' => 'unavailable'];
            }
        }

        return $this->businessTasks($alert->key, $page, $now);
    }

    private function businessTasks(string $key, int $page, Carbon $now): array
    {
        [$query, $oldest] = $this->business->backlog($key, $now);
        $query->select(['id', 'merchant_id', 'order_id', $oldest.' as since']);
        if ($key === 'accounting') {
            $query->addSelect(['next_attempt_at', 'type'])->selectRaw('CASE WHEN last_error IS NULL THEN 0 ELSE 1 END AS had_error');
        }

        return DB::transaction(function () use ($query, $key, $page, $now): array {
            $tasks = $this->withOrder(DB::query()->fromSub($query->toBase(), 'tasks'));
            $counts = (clone $tasks)->selectRaw('COUNT(*) AS tasks, COUNT(DISTINCT impact_order.id) AS orders')->first();
            $total = (int) $counts->tasks;
            $page = $this->page($page, $total);
            $rows = $tasks->select(['tasks.*', 'impact_order.id AS matched_order_id', 'impact_order.order_no', 'impact_order.merchant_order_no', 'impact_merchant.name AS merchant_name'])
                ->orderBy('tasks.since')->orderBy('tasks.id')
                ->offset(($page - 1) * self::PER_PAGE)->limit(self::PER_PAGE)->get()
                ->map(function (object $row) use ($key, $now): array {
                    $stage = match (true) {
                        $key !== 'accounting' => $key,
                        $row->next_attempt_at !== null && Carbon::parse($row->next_attempt_at)->gt($now) => 'accounting_retry_scheduled',
                        (bool) $row->had_error => 'accounting_retry',
                        default => 'accounting',
                    };

                    return [
                        'task_id' => $row->id,
                        'order_id' => $row->matched_order_id,
                        'order_no' => $row->order_no,
                        'merchant_order_no' => $row->merchant_order_no,
                        'merchant' => $row->merchant_name,
                        'combined' => false,
                        'stage' => $stage,
                        'since' => $row->since,
                        'retry_at' => $row->next_attempt_at ?? null,
                        'accounting_type' => $row->type ?? null,
                    ];
                })->all();

            return $this->result($rows, $total, (int) $counts->orders, $page, $now);
        });
    }

    private function callbacks(int $page, Carbon $now): array
    {
        $sample = $this->queues->notificationTasks();
        $tasks = collect($sample['tasks'])->sortBy('since')->values();
        $ids = $tasks->pluck('attemptId')->filter()->unique()->all();
        $attempts = $ids === [] ? collect() : $this->withOrder(DB::table('order_notification_attempts as tasks'))
            ->leftJoin('combined_orders as impact_combined', fn (JoinClause $join) => $join
                ->on('impact_combined.id', '=', 'tasks.combined_order_id')
                ->on('impact_combined.merchant_id', '=', 'tasks.merchant_id')
                ->whereNull('impact_combined.deleted_at'))
            ->whereNull('tasks.deleted_at')->whereIn('tasks.id', $ids)
            ->get([
                'tasks.id', 'tasks.status', 'tasks.attempt_number', 'tasks.combined_order_id',
                'impact_merchant.name AS merchant_name',
                'impact_order.id AS matched_order_id', 'impact_order.order_no', 'impact_order.merchant_order_no',
                'impact_combined.id AS matched_combined_id', 'impact_combined.order_no AS combined_no',
                'impact_combined.merchant_order_no AS combined_merchant_no',
            ])->keyBy('id');

        $rows = $tasks->map(function (array $task) use ($attempts, $now): array {
            $attempt = $task['attemptId'] === null ? null : $attempts->get($task['attemptId']);
            $combined = ($attempt->combined_order_id ?? null) !== null;
            $stage = match (true) {
                $attempt === null => 'callback_'.$task['stage'],
                ! in_array($attempt->status, ['pending', 'processing'], true) => 'callback_finished',
                $task['stage'] === 'running' && $attempt->status === 'processing' => 'callback_sending',
                $task['stage'] === 'retry', $task['stage'] === 'waiting' && $attempt->attempt_number > 1 => 'callback_retry',
                default => 'callback_'.$task['stage'],
            };

            return [
                'task_id' => $task['attemptId'],
                'order_id' => $combined ? $attempt->matched_combined_id : ($attempt->matched_order_id ?? null),
                'order_no' => $combined ? $attempt->combined_no : ($attempt->order_no ?? null),
                'merchant_order_no' => $combined ? $attempt->combined_merchant_no : ($attempt->merchant_order_no ?? null),
                'merchant' => $attempt->merchant_name ?? null,
                'combined' => $combined,
                'stage' => $stage,
                'since' => Carbon::createFromTimestamp(min($task['since'], $now->timestamp), $now->timezone)->toDateTimeString(),
                'retry_at' => null,
                'attempt_number' => $attempt->attempt_number ?? null,
            ];
        });
        $total = $rows->count();
        $page = $this->page($page, $total);
        $orders = $rows->filter(fn (array $row): bool => $row['order_id'] !== null && $row['stage'] !== 'callback_finished')
            ->unique(fn (array $row): string => ($row['combined'] ? 'combined:' : 'order:').$row['order_id'])->count();

        return $this->result($rows->forPage($page, self::PER_PAGE)->all(), $total, $orders, $page, $now)
            + ['sampled' => $sample['sampled']];
    }

    private function withOrder(Builder $tasks): Builder
    {
        return $tasks->leftJoin('orders as impact_order', fn (JoinClause $join) => $join
            ->on('impact_order.id', '=', 'tasks.order_id')
            ->on('impact_order.merchant_id', '=', 'tasks.merchant_id')
            ->whereNull('impact_order.deleted_at'))
            ->leftJoin('merchants as impact_merchant', 'impact_merchant.id', '=', 'tasks.merchant_id');
    }

    private function page(int $page, int $total): int
    {
        return min(max(1, $page), max(1, (int) ceil($total / self::PER_PAGE)));
    }

    private function result(array $rows, int $total, int $orders, int $page, Carbon $now): array
    {
        return [
            'state' => 'available',
            'rows' => $rows,
            'total' => $total,
            'orders' => $orders,
            'page' => $page,
            'last_page' => max(1, (int) ceil($total / self::PER_PAGE)),
            'as_of' => $now->toDateTimeString(),
        ];
    }
}
