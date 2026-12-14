<?php

namespace App\Filament\Widgets;

use App\Filament\Pages\AdminDashboard;
use App\Services\DashboardService;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\Widget;

class MerchantSalesRanking extends Widget
{
    use InteractsWithPageFilters;

    protected string $view = 'filament.widgets.merchant-sales-ranking';

    public static function canView(): bool
    {
        return AdminDashboard::canViewPlatformMetrics();
    }

    protected function getViewData(): array
    {
        abort_unless(static::canView(), 403);

        $dashboard = app(DashboardService::class);
        $merchantIds = DashboardService::viewerMerchantIds();
        $filters = $this->pageFilters ?? [];
        $superAdmin = (bool) auth()->user()?->is_super_admin;
        $rows = $dashboard->merchantSalesRanking($merchantIds, $filters, completedOnly: $superAdmin);

        return [
            'rows' => $rows,
            'total' => $rows === [] ? 0.0 : (float) $dashboard->statsQuery($merchantIds, $filters, completedOnly: $superAdmin)->sum('order_daily_stats.paid_amount'),
            'description' => __($superAdmin ? 'admin.dashboard.ranking.merchant_description' : 'admin.dashboard.ranking.managed_merchant_description'),
            'canOpenReport' => AdminDashboard::canViewPlatformOrderReports(),
        ];
    }
}
