<?php

namespace App\Filament\Widgets;

class OrderTrendChart extends DashboardTrendChart
{
    protected string $metric = 'order_count';

    protected string $totalTranslation = 'admin.dashboard.charts.order_trend_total';

    public function getHeading(): ?string
    {
        return __('admin.dashboard.charts.order_trend');
    }

    protected function getDatasetStyle(int $pointCount): array
    {
        return [
            'label' => __('admin.dashboard.charts.order_count'),
            'backgroundColor' => '#a89ceb',
            'hoverBackgroundColor' => '#6454cf',
            'borderWidth' => 0,
            'borderRadius' => 4,
            'maxBarThickness' => 30,
        ];
    }

    protected function getType(): string
    {
        return 'bar';
    }
}
