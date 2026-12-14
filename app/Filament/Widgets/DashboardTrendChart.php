<?php

namespace App\Filament\Widgets;

use App\Filament\Pages\AdminDashboard;
use App\Services\DashboardService;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\Concerns\InteractsWithPageFilters;

abstract class DashboardTrendChart extends ChartWidget
{
    use InteractsWithPageFilters;

    protected ?string $maxHeight = '260px';

    protected string $metric;

    protected string $totalTranslation;

    protected int $decimalPlaces = 0;

    public function boot(): void
    {
        abort_unless(static::canView(), 403);
    }

    public static function canView(): bool
    {
        return AdminDashboard::canAccess();
    }

    public function getDescription(): string
    {
        $values = $this->getCachedData()['datasets'][0]['data'];

        $description = __($this->totalTranslation, [
            'total' => number_format(array_sum($values), $this->decimalPlaces),
        ]);

        return AdminDashboard::canDrillDown()
            ? $description.' · '.__('admin.dashboard.details.chart_hint')
            : $description;
    }

    protected function getData(): array
    {
        abort_unless(static::canView(), 403);

        $trend = app(DashboardService::class)->trend(DashboardService::viewerMerchantIds(), $this->pageFilters ?? [], completedOnly: (bool) auth()->user()?->is_super_admin);
        $values = array_column($trend, $this->metric);

        return [
            'datasets' => [[...$this->getDatasetStyle(count($values)), 'data' => $values]],
            'labels' => array_column($trend, 'date'),
        ];
    }

    /** @return array<string, mixed> */
    abstract protected function getDatasetStyle(int $pointCount): array;

    protected function getOptions(): array
    {
        return [
            'locale' => str_replace('_', '-', app()->getLocale()),
            'interaction' => ['mode' => 'index', 'axis' => 'x', 'intersect' => false],
            'scales' => [
                'x' => [
                    'offset' => true,
                    'ticks' => ['minRotation' => 0, 'maxRotation' => 0, 'autoSkip' => true, 'maxTicksLimit' => 7],
                ],
                'y' => [
                    'beginAtZero' => true,
                    'ticks' => ['precision' => $this->decimalPlaces, 'maxTicksLimit' => 5],
                ],
            ],
            'plugins' => [
                'legend' => ['display' => false],
                'dashboardTrend' => [
                    'decimalPlaces' => $this->decimalPlaces,
                    'pending' => __('admin.dashboard.stats.pending_day'),
                    'detailMetric' => AdminDashboard::canDrillDown()
                        ? ($this->metric === 'order_count' ? 'created' : 'paid')
                        : null,
                ],
            ],
        ];
    }
}
