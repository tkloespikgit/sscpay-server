<?php

namespace App\Filament\Widgets;

use App\Filament\Pages\AdminDashboard;
use App\Services\DashboardService;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Computed;

class StatsOverview extends StatsOverviewWidget
{
    use InteractsWithPageFilters;

    public function boot(): void
    {
        abort_unless(static::canView(), 403);
    }

    public static function canView(): bool
    {
        return AdminDashboard::canAccess();
    }

    protected function getColumns(): int|array|null
    {
        return 4;
    }

    #[Computed]
    public function periodComparison(): ?array
    {
        abort_unless(AdminDashboard::canViewPlatformMetrics(), 403);

        return app(DashboardService::class)->comparison(DashboardService::viewerMerchantIds(), $this->pageFilters ?? []);
    }

    protected function getDescription(): ?string
    {
        if (! AdminDashboard::canViewPlatformMetrics()) {
            return null;
        }

        $comparison = $this->periodComparison;

        return $comparison === null ? __('admin.dashboard.comparison.unavailable')
            : __('admin.dashboard.comparison.range', [
                'current' => implode(' – ', $comparison['current_range']),
                'previous' => implode(' – ', $comparison['previous_range']),
                'days' => $comparison['days'],
            ]);
    }

    protected function getStats(): array
    {
        abort_unless(static::canView(), 403);

        $superAdmin = (bool) auth()->user()?->is_super_admin;
        $stats = app(DashboardService::class)->summary(DashboardService::viewerMerchantIds(), $this->pageFilters ?? [], completedOnly: $superAdmin);

        if (AdminDashboard::canViewPlatformMetrics()) {
            $terminal = $stats['paid_orders'] + $stats['unpaid_terminal_orders'];
            $createdNote = __('admin.dashboard.stats.by_created_date');
            if (! $superAdmin && ! $stats['is_complete']) {
                $createdNote .= ' · '.__('admin.dashboard.stats.incomplete');
            }

            return [
                $this->comparisonStat('total_orders', __('admin.dashboard.stats.created_orders'), number_format($stats['total_orders']), $createdNote, __('admin.dashboard.details.view_created')),
                $this->comparisonStat('paid_orders', __('admin.dashboard.stats.paid_orders'), number_format($stats['paid_orders']), __('admin.dashboard.stats.by_paid_date'), __('admin.dashboard.details.view_paid')),
                $this->comparisonStat('total_amount_usd', __('admin.dashboard.stats.total_amount_usd'), '$'.number_format($stats['total_amount_usd'], 2), __('admin.dashboard.stats.by_paid_date'), __('admin.dashboard.details.view_amount')),
                $this->comparisonStat('success_rate', __('admin.dashboard.success_rate.rate'), $terminal ? number_format(100 * $stats['paid_orders'] / $terminal, 1).'%' : '—', __('admin.dashboard.stats.success_sample', ['paid' => number_format($stats['paid_orders']), 'terminal' => number_format($terminal)]), __('admin.dashboard.details.view_failed', ['count' => number_format($stats['failed_orders'])])),
            ];
        }

        $cards = [
            Stat::make(__('admin.dashboard.stats.total_orders'), number_format($stats['total_orders'])),
            Stat::make(__('admin.dashboard.stats.paid_orders'), number_format($stats['paid_orders'])),
            Stat::make(__('admin.dashboard.stats.total_amount_usd'), '$'.number_format($stats['total_amount_usd'], 2)),
            Stat::make(__('admin.dashboard.stats.failed_orders'), number_format($stats['failed_orders'])),
        ];

        if (! ($stats['is_complete'] ?? true)) {
            $cards[0]->description(__('admin.dashboard.stats.incomplete'))->descriptionColor('warning');
        }

        return $cards;
    }

    private function comparisonStat(string $key, string $label, string $value, string $note, string $detailLabel): Stat
    {
        $comparison = $this->periodComparison;
        $stat = Stat::make($label, $value);
        $description = e($note);
        $detail = '';
        if (AdminDashboard::canViewPlatformOrderReports()) {
            $metric = match ($key) {
                'total_orders' => 'created',
                'success_rate' => 'failed',
                default => 'paid',
            };
            $stat->url('#')->extraAttributes([
                'x-data' => '{}',
                'x-on:click.prevent' => "\$dispatch('dashboard-order-detail', { metric: '{$metric}' })",
                'title' => $detailLabel,
            ]);
            $detail = '<span style="display: block; margin-top: .45rem; color: var(--primary-600); font-weight: 600;">'.e($detailLabel).'</span>';
        }
        $description = '<span style="display: block; color: var(--gray-500);">'.$description.'</span>';
        if ($comparison === null) {
            $changeText = auth()->user()?->isMerchantManager() ? e(__('admin.dashboard.comparison.no_change_data')) : '';

            return $stat->description(new HtmlString($description.$changeText.$detail));
        }

        $metric = static function (array $totals) use ($key): ?float {
            if ($key !== 'success_rate') {
                return $totals[$key];
            }

            $terminal = $totals['paid_orders'] + $totals['unpaid_terminal_orders'];

            return $terminal > 0 ? 100 * $totals['paid_orders'] / $terminal : null;
        };
        $current = $metric($comparison['current']);
        $previous = $metric($comparison['previous']);
        if ($current === null || $previous === null || ($previous == 0 && $key !== 'success_rate')) {
            return $stat->description(new HtmlString($description.e(__('admin.dashboard.comparison.no_baseline')).$detail));
        }

        $change = round($key === 'success_rate' ? $current - $previous : 100 * ($current - $previous) / $previous, 1);
        $changeText = __($key === 'success_rate' ? 'admin.dashboard.comparison.points' : 'admin.dashboard.comparison.percent', [
            'change' => ($change > 0 ? '+' : '').number_format($change, 1),
        ]);

        return $stat->description(new HtmlString($description.e($changeText).$detail))->descriptionColor(match (true) {
            $change > 0 => 'success',
            $change < 0 => 'danger',
            default => 'gray',
        });
    }
}
