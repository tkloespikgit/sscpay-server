<?php

namespace App\Filament\Widgets;

use App\Filament\Pages\AdminDashboard;
use App\Services\DashboardService;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\Widget;
use Livewire\Attributes\Locked;

class PaymentMethodRanking extends Widget
{
    use InteractsWithPageFilters;

    protected string $view = 'filament.widgets.payment-method-ranking';

    private const METRICS = ['paid', 'amount', 'failed'];

    #[Locked]
    public string $metric = 'paid';

    public static function canView(): bool
    {
        return AdminDashboard::canViewPlatformMetrics();
    }

    public function selectMetric(string $metric): void
    {
        abort_unless(static::canView(), 403);
        abort_unless(in_array($metric, self::METRICS, true), 422);

        $this->metric = $metric;
    }

    protected function getViewData(): array
    {
        abort_unless(static::canView(), 403);

        return [
            'metrics' => self::METRICS,
            'canOpenReport' => AdminDashboard::canViewPlatformOrderReports(),
            'rows' => app(DashboardService::class)->paymentMethodRanking(
                DashboardService::viewerMerchantIds(),
                $this->pageFilters ?? [],
                $this->metric,
                completedOnly: (bool) auth()->user()?->is_super_admin,
                alwaysShowCode: (bool) auth()->user()?->isMerchantManager(),
            ),
        ];
    }
}
