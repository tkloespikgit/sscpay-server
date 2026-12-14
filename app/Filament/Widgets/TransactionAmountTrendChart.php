<?php

namespace App\Filament\Widgets;

class TransactionAmountTrendChart extends DashboardTrendChart
{
    protected string $metric = 'amount_usd';

    protected string $totalTranslation = 'admin.dashboard.charts.transaction_amount_trend_total';

    protected int $decimalPlaces = 2;

    public function getHeading(): ?string
    {
        return __('admin.dashboard.charts.transaction_amount_trend');
    }

    protected function getDatasetStyle(int $pointCount): array
    {
        return [
            'label' => __('admin.dashboard.charts.amount_usd'),
            'borderColor' => '#198259',
            'backgroundColor' => '#19825916',
            'borderWidth' => 2,
            'fill' => 'origin',
            'spanGaps' => false,
            'cubicInterpolationMode' => 'monotone',
            'pointRadius' => $pointCount === 1 ? 4 : 0,
            'pointHoverRadius' => 5,
            'pointHoverBackgroundColor' => '#198259',
        ];
    }

    protected function getType(): string
    {
        return 'line';
    }
}
