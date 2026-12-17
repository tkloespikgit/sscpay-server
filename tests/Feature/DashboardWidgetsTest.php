<?php

namespace Tests\Feature;

use App\Filament\Pages\AdminDashboard;
use App\Filament\Widgets\MerchantBalanceOverview;
use App\Filament\Widgets\MerchantSalesRanking;
use App\Filament\Widgets\OrderStatsBreakdownTable;
use App\Filament\Widgets\OrderTrendChart;
use App\Filament\Widgets\PaymentMethodBreakdownChart;
use App\Filament\Widgets\PaymentMethodRanking;
use App\Filament\Widgets\PaymentSuccessRate;
use App\Filament\Widgets\StatsOverview;
use App\Filament\Widgets\TransactionAmountTrendChart;
use App\Models\Application;
use App\Models\Merchant;
use App\Models\MerchantWithdrawal;
use App\Models\OrderDailyStat;
use App\Models\OrderStatsRun;
use App\Models\User;
use App\Services\DashboardService;
use App\Services\OrderStatsAggregator;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Filament\Widgets\ChartWidget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionMethod;
use Tests\Concerns\CreatesTestOrders;
use Tests\TestCase;

class DashboardWidgetsTest extends TestCase
{
    use CreatesTestOrders;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');
        $this->travelTo(now()->setDate(2026, 11, 3)->setTime(12, 0));
    }

    public function test_summary_receives_the_selected_period_and_manager_scope_and_displays_missing_data(): void
    {
        $this->createMerchantAndApplication();
        $manager = $this->manager();
        $this->dailyStat('2026-11-02', [
            'created_orders' => 42, 'paid_orders' => 10, 'paid_amount' => '1234.56',
            'failed_orders' => 4, 'unpaid_terminal_orders' => 4,
        ]);
        $this->dailyStat('2026-11-03', ['created_orders' => 99, 'paid_orders' => 99, 'paid_amount' => '9000.00']);
        $this->otherMerchantStat('2026-11-02', ['created_orders' => 50, 'paid_orders' => 50, 'paid_amount' => '5000.00']);
        $this->actingAs($manager);

        Livewire::withoutLazyLoading()->test(StatsOverview::class, ['pageFilters' => ['period' => 'yesterday']])
            ->assertOk()
            ->assertSee(__('admin.dashboard.stats.created_orders'))
            ->assertSee(__('admin.dashboard.success_rate.rate'))
            ->assertSee(__('admin.dashboard.comparison.no_change_data'))
            ->assertSee(__('admin.dashboard.stats.incomplete'))
            ->assertSee('$1,234.56')
            ->assertDontSee('$5,000.00')->assertDontSee('$9,000.00')
            ->assertDontSee(__('admin.dashboard.details.view_created'))
            ->assertDontSee(__('admin.dashboard.stats.total_merchants'));
    }

    public function test_manager_comparison_cards_use_only_owned_merchants_in_both_periods(): void
    {
        $this->createMerchantAndApplication();
        $manager = $this->manager();
        $manager->givePermissionTo(Permissions::ORDERS_VIEW);
        foreach (['2026-11-01', '2026-11-02'] as $date) {
            OrderStatsRun::create(['stat_date' => $date, 'completed_at' => now(), 'metrics_version' => OrderStatsRun::CURRENT_METRICS_VERSION]);
        }
        $this->dailyStat('2026-11-01', ['created_orders' => 10, 'paid_orders' => 4, 'paid_amount' => '100.00', 'unpaid_terminal_orders' => 4]);
        $this->dailyStat('2026-11-02', ['created_orders' => 12, 'paid_orders' => 6, 'paid_amount' => '125.00', 'failed_orders' => 2, 'unpaid_terminal_orders' => 2]);
        $this->otherMerchantStat('2026-11-01', ['created_orders' => 80, 'paid_orders' => 3, 'paid_amount' => '500.00', 'unpaid_terminal_orders' => 50]);
        $this->otherMerchantStat('2026-11-02', ['created_orders' => 60, 'paid_orders' => 40, 'paid_amount' => '600.00', 'unpaid_terminal_orders' => 40]);
        $this->actingAs($manager);

        Livewire::withoutLazyLoading()->test(StatsOverview::class, ['pageFilters' => ['period' => 'yesterday']])
            ->assertSee(__('admin.dashboard.comparison.percent', ['change' => '+20.0']))
            ->assertSee(__('admin.dashboard.comparison.percent', ['change' => '+50.0']))
            ->assertSee(__('admin.dashboard.comparison.percent', ['change' => '+25.0']))
            ->assertSee(__('admin.dashboard.comparison.points', ['change' => '+25.0']))
            ->assertSee(__('admin.dashboard.details.view_created'))
            ->assertSee(__('admin.dashboard.details.view_paid'))
            ->assertSee(__('admin.dashboard.details.view_amount'))
            ->assertSee(__('admin.dashboard.details.view_failed', ['count' => '2']));
    }

    public function test_merchant_comparisons_use_only_its_own_orders_in_the_selected_dimensions(): void
    {
        $this->createMerchantAndApplication();
        $method = $this->makePaymentMethod('merchant_comparison');
        foreach (['2026-11-01', '2026-11-02'] as $date) {
            OrderStatsRun::create(['stat_date' => $date, 'completed_at' => now(), 'metrics_version' => OrderStatsRun::CURRENT_METRICS_VERSION]);
            $this->otherMerchantStat($date, ['created_orders' => 50, 'paid_orders' => 20, 'paid_amount' => '5000.00', 'payment_method_id' => $method->id]);
        }
        $this->dailyStat('2026-11-01', ['created_orders' => 10, 'paid_orders' => 4, 'paid_amount' => '100.00', 'failed_orders' => 2, 'payment_method_id' => $method->id]);
        $this->dailyStat('2026-11-02', ['created_orders' => 12, 'paid_orders' => 6, 'paid_amount' => '125.00', 'failed_orders' => 1, 'payment_method_id' => $method->id]);
        $this->dailyStat('2026-11-02', ['created_orders' => 40, 'paid_orders' => 30, 'paid_amount' => '4000.00', 'failed_orders' => 5]);
        $this->actingAs($this->merchantUser());
        Filament::setCurrentPanel('merchant');

        Livewire::withoutLazyLoading()->test(StatsOverview::class, ['pageFilters' => [
            'period' => 'yesterday',
            'application_id' => $this->application->id,
            'payment_method_id' => $method->id,
        ]])
            ->assertSee('$125.00')
            ->assertSee(__('admin.dashboard.comparison.percent', ['change' => '+20.0']))
            ->assertSee(__('admin.dashboard.comparison.percent', ['change' => '+50.0']))
            ->assertSee(__('admin.dashboard.comparison.percent', ['change' => '+25.0']))
            ->assertSee(__('admin.dashboard.comparison.percent', ['change' => '-50.0']))
            ->assertDontSee(__('admin.dashboard.details.view_created'));
    }

    public function test_success_rate_uses_the_same_page_filter_and_merchant_scope(): void
    {
        $this->createMerchantAndApplication();
        $this->dailyStat('2026-11-02', ['created_orders' => 4, 'paid_orders' => 2, 'paid_amount' => '200.00', 'unpaid_terminal_orders' => 2]);
        $this->dailyStat('2026-10-20', ['created_orders' => 100, 'paid_orders' => 100, 'paid_amount' => '1000.00']);
        $this->otherMerchantStat('2026-11-02', ['created_orders' => 20, 'paid_orders' => 20, 'paid_amount' => '2000.00']);
        $this->actingAs($this->manager());

        Livewire::withoutLazyLoading()->test(PaymentSuccessRate::class, ['pageFilters' => ['period' => 'last_7_days']])
            ->assertOk()->assertSee('50%')->assertSee(__('admin.dashboard.success_rate.terminal_orders'));
    }

    public function test_transaction_widgets_display_the_same_aggregated_day(): void
    {
        $this->travelTo(now()->startOfDay()->addHours(12));
        $this->createMerchantAndApplication();
        $method = $this->makePaymentMethod('dashboard_period');
        Http::preventStrayRequests();
        $this->makeOrder('DASH-TODAY-PAID', 'DT-P', [
            'status' => 'shipped', 'paid_at' => now(), 'created_at' => now(),
            'payment_method_id' => $method->id, 'payment_method' => $method->method_code,
        ]);
        $this->makeOrder('DASH-TODAY-FAILED', 'DT-F', [
            'status' => 'failed', 'failed_at' => now(), 'created_at' => now(),
            'payment_method_id' => $method->id, 'payment_method' => $method->method_code,
        ]);
        $yesterdayOrder = $this->makeOrder('DASH-YESTERDAY', 'DY-P', [
            'status' => 'paid', 'paid_at' => now()->subDay(), 'created_at' => now()->subDay(),
            'converted_amount' => '200.00', 'payment_method_id' => $method->id, 'payment_method' => $method->method_code,
        ]);
        $yesterdayOrder->forceFill(['created_at' => now()->subDay()])->saveQuietly();
        app(OrderStatsAggregator::class)->aggregateRecentDays(2);
        $this->actingAs($this->merchantUser());

        Livewire::withoutLazyLoading()->test(StatsOverview::class, ['pageFilters' => ['period' => 'today']])
            ->assertOk()->assertSee('$100.00')->assertDontSee('$200.00');
        Livewire::withoutLazyLoading()->test(PaymentSuccessRate::class, ['pageFilters' => ['period' => 'today']])
            ->assertOk()->assertSee('50%');
        $todayOrders = Livewire::withoutLazyLoading()->test(OrderTrendChart::class, ['pageFilters' => ['period' => 'today']]);
        $todayAmount = Livewire::withoutLazyLoading()->test(TransactionAmountTrendChart::class, ['pageFilters' => ['period' => 'today']]);
        $yesterdayAmount = Livewire::withoutLazyLoading()->test(TransactionAmountTrendChart::class, ['pageFilters' => ['period' => 'yesterday']]);

        $this->assertSame([2], $this->chartData($todayOrders->instance())['datasets'][0]['data']);
        $this->assertSame([100.0], $this->chartData($todayAmount->instance())['datasets'][0]['data']);
        $this->assertSame([200.0], $this->chartData($yesterdayAmount->instance())['datasets'][0]['data']);
        Http::assertNothingSent();
    }

    #[TestWith([OrderTrendChart::class, [3, 7]])]
    #[TestWith([TransactionAmountTrendChart::class, [10.5, 20.0]])]
    public function test_order_and_amount_trends_have_separate_datasets_and_share_the_custom_period(string $widgetClass, array $expected): void
    {
        $this->createMerchantAndApplication();
        $this->dailyStat('2026-11-01', ['created_orders' => 3, 'paid_orders' => 1, 'paid_amount' => '10.50']);
        $this->dailyStat('2026-11-02', ['created_orders' => 7, 'paid_orders' => 2, 'paid_amount' => '20.00']);
        $this->dailyStat('2026-11-03', ['created_orders' => 100, 'paid_orders' => 10, 'paid_amount' => '1000.00']);
        $this->otherMerchantStat('2026-11-01', ['created_orders' => 70, 'paid_orders' => 70, 'paid_amount' => '700.00']);
        $this->actingAs($this->manager());
        $filters = ['period' => 'custom', 'date_from' => '2026-11-01', 'date_to' => '2026-11-02'];

        $component = Livewire::withoutLazyLoading()->test($widgetClass, ['pageFilters' => $filters])->assertOk();
        $data = $this->chartData($component->instance());

        $this->assertCount(1, $data['datasets']);
        $this->assertSame($expected, $data['datasets'][0]['data']);
        $this->assertSame(['2026-11-01', '2026-11-02'], $data['labels']);
    }

    public function test_payment_method_breakdown_receives_the_selected_period(): void
    {
        $this->createMerchantAndApplication();
        $method = $this->makePaymentMethod('stripe');
        $this->dailyStat('2026-10-20', ['created_orders' => 4, 'paid_orders' => 4, 'paid_amount' => '400.00', 'payment_method_id' => $method->id]);
        $this->dailyStat('2026-11-02', ['created_orders' => 99, 'paid_orders' => 99, 'paid_amount' => '9900.00', 'payment_method_id' => $method->id]);
        $this->otherMerchantStat('2026-10-20', ['created_orders' => 50, 'paid_orders' => 50, 'paid_amount' => '5000.00']);
        $this->actingAs($this->manager());

        $component = Livewire::withoutLazyLoading()->test(PaymentMethodBreakdownChart::class, ['pageFilters' => ['period' => 'last_month']])->assertOk();
        $data = $this->chartData($component->instance());

        $this->assertSame(['stripe'], $data['labels']);
        $this->assertSame([4], $data['datasets'][0]['data']);
    }

    public function test_super_administrator_ranking_receives_the_selected_period(): void
    {
        OrderStatsRun::create(['stat_date' => '2026-11-02', 'completed_at' => now(), 'metrics_version' => OrderStatsRun::CURRENT_METRICS_VERSION]);
        $this->createMerchantAndApplication();
        $this->merchant->update(['name' => 'Ranked Merchant']);
        $this->dailyStat('2026-11-02', ['created_orders' => 8, 'paid_orders' => 8, 'paid_amount' => '800.00']);
        $this->dailyStat('2026-10-31', ['created_orders' => 99, 'paid_orders' => 99, 'paid_amount' => '9900.00']);
        $this->otherMerchantStat('2026-11-02', ['created_orders' => 4, 'paid_orders' => 4, 'paid_amount' => '400.00']);
        $this->actingAs(User::factory()->create(['merchant_id' => null, 'is_super_admin' => true, 'status' => true]));

        Livewire::withoutLazyLoading()->test(MerchantSalesRanking::class, ['pageFilters' => ['period' => 'this_month']])
            ->assertOk()
            ->assertSee(__('admin.dashboard.ranking.view_merchant_report'))
            ->assertSeeInOrder(['Ranked Merchant', '$800.00', '66.7%', 'Other Merchant', '$400.00', '33.3%'])
            ->assertDontSee('$9,900.00');
    }

    public function test_payment_ranking_switches_to_failures_and_distinguishes_channels_with_the_same_name(): void
    {
        $this->createMerchantAndApplication();
        $highVolume = $this->makePaymentMethod('stripe_primary');
        $failedOnly = $this->makePaymentMethod('stripe_secondary');
        $unique = $this->makePaymentMethod('distinct_channel_code');
        $highVolume->update(['method_name' => 'Stripe', 'display_name' => 'Card Checkout']);
        $failedOnly->update(['method_name' => 'Stripe']);
        $unique->update(['method_name' => 'Distinct Channel', 'display_name' => ' ']);
        $this->dailyStat('2026-11-02', ['payment_method_id' => $highVolume->id, 'paid_orders' => 20, 'paid_amount' => '200.00', 'failed_orders' => 2, 'unpaid_terminal_orders' => 5]);
        $this->dailyStat('2026-11-02', ['payment_method_id' => $failedOnly->id, 'failed_orders' => 3, 'unpaid_terminal_orders' => 4]);
        $this->dailyStat('2026-11-02', ['payment_method_id' => $unique->id, 'paid_orders' => 1, 'paid_amount' => '10.00']);
        $this->dailyStat('2026-11-01', ['payment_method_id' => $highVolume->id, 'failed_orders' => 99, 'unpaid_terminal_orders' => 99]);
        OrderStatsRun::create(['stat_date' => '2026-11-02', 'completed_at' => now(), 'metrics_version' => OrderStatsRun::CURRENT_METRICS_VERSION]);
        $this->actingAs(User::factory()->create(['merchant_id' => null, 'is_super_admin' => true, 'status' => true]));

        Livewire::withoutLazyLoading()->test(PaymentMethodRanking::class, ['pageFilters' => ['period' => 'this_month']])
            ->assertSeeInOrder(['Card Checkout', 'stripe_primary'])
            ->assertDontSee('stripe_secondary')
            ->assertSee('Distinct Channel')
            ->assertDontSee('distinct_channel_code')
            ->call('selectMetric', 'amount')
            ->assertSee('$200.00')
            ->call('selectMetric', 'failed')
            ->assertSeeInOrder(['stripe_secondary', '75.0%', 'stripe_primary', '8.0%'])
            ->assertDontSeeHtml('>99<');
    }

    public function test_manager_dashboard_ranks_only_owned_merchants_and_their_share_of_shared_channels(): void
    {
        $this->createMerchantAndApplication();
        $manager = $this->manager();
        $manager->givePermissionTo(Permissions::ORDERS_VIEW);
        $this->merchant->update(['name' => 'Managed Merchant']);
        $shared = $this->makePaymentMethod('shared_ranking');
        $shared->update(['merchant_id' => null, 'method_name' => 'Shared Backend Channel', 'display_name' => 'Shared Ranking Channel']);
        $own = $this->makePaymentMethod('managed_ranking');
        $own->update(['method_name' => 'Managed Ranking Channel']);
        $this->dailyStat('2026-11-03', ['payment_method_id' => $shared->id, 'paid_orders' => 8, 'paid_amount' => '800.00', 'failed_orders' => 2, 'unpaid_terminal_orders' => 4]);
        $this->dailyStat('2026-11-03', ['payment_method_id' => $own->id, 'paid_orders' => 2, 'paid_amount' => '200.00', 'failed_orders' => 1, 'unpaid_terminal_orders' => 1]);
        $outsideStat = $this->otherMerchantStat('2026-11-03', ['payment_method_id' => $shared->id, 'paid_orders' => 60, 'paid_amount' => '6000.00', 'failed_orders' => 30, 'unpaid_terminal_orders' => 30]);
        $this->actingAs($manager);

        Livewire::withoutLazyLoading()->test(AdminDashboard::class)
            ->assertOk()
            ->assertSee(__('admin.dashboard.ranking.merchant_heading'))
            ->assertSee(__('admin.dashboard.ranking.heading'))
            ->assertDontSee(__('admin.dashboard.charts.payment_method_breakdown'));

        Livewire::withoutLazyLoading()->test(MerchantSalesRanking::class)
            ->assertSeeInOrder(['Managed Merchant', '$1,000.00', '100.0%'])
            ->assertSee(__('admin.dashboard.ranking.view_merchant_report'))
            ->assertDontSee('Other Merchant');

        $ranking = Livewire::withoutLazyLoading()->test(PaymentMethodRanking::class)
            ->assertSeeInOrder(['Shared Ranking Channel', 'shared_ranking', '80.0%', 'Managed Ranking Channel', 'managed_ranking', '20.0%'])
            ->assertDontSee('Shared Backend Channel');

        $foreignMethod = $this->makePaymentMethod('outside_ranking');
        $foreignMethod->update(['merchant_id' => $outsideStat->merchant_id, 'method_name' => $own->method_name]);
        $ranking->call('selectMetric', 'amount')
            ->assertSeeInOrder(['Shared Ranking Channel', '$800.00', '80.0%'])
            ->assertSee('managed_ranking')
            ->assertDontSee('outside_ranking')
            ->call('selectMetric', 'failed')
            ->assertSeeInOrder(['Shared Ranking Channel', '66.7%', '16.7%', 'Managed Ranking Channel', '33.3%']);

        Livewire::withoutLazyLoading()->test(MerchantSalesRanking::class, ['pageFilters' => ['period' => 'yesterday']])
            ->assertSee(__('admin.order_stats.empty'));
    }

    public function test_payment_ranking_shows_the_first_ten_channels_in_each_mode(): void
    {
        $this->createMerchantAndApplication();
        $date = '2026-11-02';
        OrderStatsRun::create(['stat_date' => $date, 'completed_at' => now(), 'metrics_version' => OrderStatsRun::CURRENT_METRICS_VERSION]);
        foreach (range(1, 11) as $count) {
            $method = $this->makePaymentMethod('rank_channel_'.$count);
            $this->dailyStat($date, ['payment_method_id' => $method->id, 'paid_orders' => $count, 'paid_amount' => (string) $count, 'failed_orders' => $count, 'unpaid_terminal_orders' => $count]);
        }

        foreach (['paid', 'amount', 'failed'] as $mode) {
            $rows = app(DashboardService::class)->paymentMethodRanking([$this->merchant->id], ['period' => 'yesterday'], $mode);

            $this->assertSame(array_map('floatval', range(11, 2)), array_column($rows, 'value'));
            $this->assertEqualsWithDelta(100 * 11 / 66, $rows[0]['share'], 0.001);
        }
    }

    public function test_dashboard_defaults_to_the_overview_and_reuses_filters_across_report_tabs(): void
    {
        OrderStatsRun::create(['stat_date' => '2026-11-02', 'completed_at' => now(), 'metrics_version' => OrderStatsRun::CURRENT_METRICS_VERSION]);
        OrderStatsRun::create(['stat_date' => '2026-11-03', 'completed_at' => now(), 'metrics_version' => OrderStatsRun::CURRENT_METRICS_VERSION]);
        app()->setLocale('zh_CN');
        $this->createMerchantAndApplication();
        $agent = $this->manager();
        $method = $this->makePaymentMethod('dashboard_method');
        $this->dailyStat('2026-11-03', ['payment_method_id' => $method->id, 'paid_orders' => 1, 'paid_amount' => '600.00']);
        $this->dailyStat('2026-11-02', ['payment_method_id' => $method->id, 'paid_orders' => 1, 'paid_amount' => '234.56']);
        $this->dailyStat('2026-11-02', ['paid_orders' => 1, 'paid_amount' => '400.00']);
        $this->actingAs(User::factory()->create(['merchant_id' => null, 'is_super_admin' => true, 'status' => true]));

        $page = Livewire::withoutLazyLoading()->test(AdminDashboard::class)
            ->assertOk()
            ->assertSet('activeReport', 'overview')
            ->assertSeeHtml('id="data-reports"')
            ->assertSeeInOrder([
                '数据统计',
                '代理统计',
                '商户统计',
                '应用统计',
                '支付统计',
            ])
            ->assertSee(__('admin.dashboard.stats.created_orders'))
            ->assertSee(__('admin.dashboard.details.view_created'))
            ->assertSee(__('admin.dashboard.details.view_paid'))
            ->assertSee(__('admin.dashboard.details.view_amount'))
            ->assertSee(__('admin.dashboard.charts.order_trend'))
            ->assertSee('$1,234.56')
            ->assertDontSee(__('admin.order_stats.amount_order_hint'))
            ->callAction('customDateRange', data: ['date_from' => '2026-11-01', 'date_to' => '2026-11-02'])
            ->assertHasNoActionErrors()
            ->set('dimensionFilters.owner_id', $agent->id)
            ->set('dimensionFilters.merchant_id', $this->merchant->id)
            ->set('dimensionFilters.application_id', $this->application->id)
            ->set('dimensionFilters.payment_method_id', $method->id)
            ->assertHasNoErrors();

        $dimensions = [
            'owner_id' => $agent->id,
            'merchant_id' => $this->merchant->id,
            'application_id' => $this->application->id,
            'payment_method_id' => $method->id,
        ];
        $filters = [
            'period' => 'custom',
            'date_from' => '2026-11-01',
            'date_to' => '2026-11-02',
            ...$dimensions,
        ];

        foreach ([
            'payment_method' => $method->method_name,
            'application' => $this->application->name,
            'merchant' => $this->merchant->name,
            'owner' => $agent->name,
        ] as $tab => $rowLabel) {
            Livewire::withoutLazyLoading();

            $page->set('activeReport', $tab)
                ->assertSet('filters', $filters)
                ->assertSet('dimensionFilters', $dimensions)
                ->assertSee(__('admin.order_stats.amount_order_hint'))
                ->assertSee(__('admin.dashboard.details.view_orders'))
                ->assertSee('$234.56')
                ->assertDontSee('$400.00')
                ->assertDontSee('$600.00')
                ->assertDontSee(__('admin.dashboard.charts.order_trend'));

            $this->assertMatchesRegularExpression('~<td\b[^>]*>\s*'.preg_quote(e($rowLabel), '~').'\s*</td>~', preg_replace('~<!--.*?-->~s', '', $page->html()));
        }

        Livewire::withoutLazyLoading();

        $page->set('activeReport', 'overview')
            ->assertSet('filters', $filters)
            ->assertSee(__('admin.dashboard.charts.order_trend'))
            ->assertSee('$234.56')
            ->assertDontSee(__('admin.order_stats.amount_order_hint'));
    }

    public function test_agent_report_combines_merchants_by_current_owner_and_includes_platform_managed_orders(): void
    {
        OrderStatsRun::create(['stat_date' => '2026-11-02', 'completed_at' => now(), 'metrics_version' => OrderStatsRun::CURRENT_METRICS_VERSION]);
        $this->createMerchantAndApplication();
        $agent = $this->manager();
        $otherAgent = User::factory()->create(['merchant_id' => null, 'is_super_admin' => false, 'status' => true]);
        $this->dailyStat('2026-11-02', ['paid_orders' => 1, 'paid_amount' => '110.00']);
        $reassigned = $this->otherMerchantStat('2026-11-02', ['paid_orders' => 2, 'paid_amount' => '120.00']);
        Merchant::findOrFail($reassigned->merchant_id)->update(['owner_id' => $agent->id]);
        $managed = $this->otherMerchantStat('2026-11-02', ['paid_orders' => 3, 'paid_amount' => '130.00']);
        Merchant::findOrFail($managed->merchant_id)->update(['owner_id' => $otherAgent->id]);
        $this->otherMerchantStat('2026-11-02', ['paid_orders' => 4, 'paid_amount' => '140.00']);
        $this->actingAs(User::factory()->create(['merchant_id' => null, 'is_super_admin' => true, 'status' => true]));

        Livewire::withoutLazyLoading()->test(OrderStatsBreakdownTable::class, [
            'fixedDimension' => 'owner_id',
            'pageFilters' => ['period' => 'yesterday'],
        ])->assertOk()
            ->assertSeeInOrder([$agent->name, '$230.00'])
            ->assertSeeInOrder([$otherAgent->name, '$130.00'])
            ->assertSeeInOrder([__('admin.dashboard.direct_management'), '$140.00'])
            ->assertDontSee('$110.00')
            ->assertDontSee('$120.00');
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_only_super_administrators_can_mount_the_agent_report_directly(bool $isMerchantUser): void
    {
        $this->createMerchantAndApplication();
        $viewer = $isMerchantUser ? $this->merchantUser() : $this->manager();
        $viewer->givePermissionTo(Permissions::ORDERS_VIEW);
        $this->actingAs($viewer);

        Livewire::withoutLazyLoading()->test(OrderStatsBreakdownTable::class, ['fixedDimension' => 'owner_id'])
            ->assertForbidden();
    }

    public function test_application_breakdown_obeys_a_custom_range_and_the_viewer_scope(): void
    {
        $this->createMerchantAndApplication();
        $method = $this->makePaymentMethod('dashboard_breakdown');
        $this->dailyStat('2026-11-01', ['payment_method_id' => $method->id, 'paid_orders' => 2, 'paid_amount' => '234.56']);
        $this->dailyStat('2026-11-02', ['paid_orders' => 1, 'paid_amount' => '400.00']);
        $this->dailyStat('2026-11-03', ['payment_method_id' => $method->id, 'paid_orders' => 1, 'paid_amount' => '600.00']);
        $this->otherMerchantStat('2026-11-01', ['payment_method_id' => $method->id, 'paid_orders' => 3, 'paid_amount' => '800.00']);
        $manager = $this->manager();
        $manager->givePermissionTo(Permissions::ORDERS_VIEW);
        $this->actingAs($manager);

        Livewire::withoutLazyLoading()->test(OrderStatsBreakdownTable::class, [
            'fixedDimension' => 'application_id',
            'pageFilters' => ['period' => 'custom', 'date_from' => '2026-11-01', 'date_to' => '2026-11-02', 'payment_method_id' => $method->id],
        ])->assertOk()
            ->assertSee($this->application->name)
            ->assertSee('$234.56')
            ->assertDontSee('Other Application')
            ->assertDontSee('$400.00')
            ->assertDontSee('$600.00');
    }

    #[TestWith([StatsOverview::class])]
    #[TestWith([PaymentSuccessRate::class])]
    #[TestWith([OrderTrendChart::class])]
    #[TestWith([TransactionAmountTrendChart::class])]
    #[TestWith([PaymentMethodBreakdownChart::class])]
    #[TestWith([MerchantSalesRanking::class])]
    #[TestWith([PaymentMethodRanking::class])]
    #[TestWith([MerchantBalanceOverview::class])]
    public function test_guests_cannot_mount_dashboard_widgets_directly(string $widgetClass): void
    {
        Livewire::withoutLazyLoading()->test($widgetClass)->assertForbidden();
    }

    #[TestWith([MerchantSalesRanking::class])]
    #[TestWith([PaymentMethodRanking::class])]
    public function test_merchant_user_cannot_mount_platform_rankings_directly(string $widgetClass): void
    {
        $this->createMerchantAndApplication();
        $this->actingAs($this->merchantUser());

        Livewire::withoutLazyLoading()->test($widgetClass)->assertForbidden();
    }

    public function test_merchant_balances_use_current_account_values_and_classify_legacy_withdrawal_holds(): void
    {
        $this->createMerchantAndApplication();
        $this->merchant->update([
            'balance' => '1000.00', 'frozen_balance' => '200.00',
            'pending_settlement_balance' => '100.00', 'pending_withdrawal_balance' => '50.00',
        ]);
        $other = Merchant::create(['name' => 'Other Rich Merchant', 'balance' => '9999.00']);
        $user = $this->merchantUser();
        MerchantWithdrawal::create([
            'merchant_id' => $this->merchant->id, 'amount' => '120.00', 'status' => 'pending',
            'requested_by' => $user->id, 'uses_pending_balance' => false,
        ]);
        $this->actingAs($user);
        Http::preventStrayRequests();

        $component = Livewire::withoutLazyLoading()->test(MerchantBalanceOverview::class, [
            'pageFilters' => ['period' => 'yesterday', 'merchant_id' => $other->id],
        ])->assertOk()
            ->assertSee('$1,000.00')->assertSee('$650.00')->assertSee('$100.00')
            ->assertSee('$170.00')->assertSee('$80.00')->assertDontSee('$9,999.00');

        $this->merchant->update(['balance' => '1100.00']);
        $component->call('$refresh')->assertOk()->assertSee('$1,100.00')->assertSee('$750.00');

        Http::assertNothingSent();
    }

    #[TestWith([false, true, true, true])]
    #[TestWith([true, false, true, true])]
    #[TestWith([true, true, false, true])]
    #[TestWith([true, true, true, false])]
    public function test_balance_widget_rejects_platform_accounts_disabled_accounts_and_missing_finance_permission(bool $isMerchantUser, bool $isEnabled, bool $isMerchantEnabled, bool $hasFinancePermission): void
    {
        $this->createMerchantAndApplication();
        $this->merchant->update(['status' => $isMerchantEnabled]);
        $user = User::factory()->create([
            'merchant_id' => $isMerchantUser ? $this->merchant->id : null,
            'status' => $isEnabled, 'is_super_admin' => ! $isMerchantUser,
        ]);

        if ($hasFinancePermission) {
            $user->givePermissionTo(Permissions::FINANCE_VIEW);
        }

        $this->actingAs($user);

        $this->assertFalse(MerchantBalanceOverview::canView());
        Livewire::withoutLazyLoading()->test(MerchantBalanceOverview::class)->assertForbidden();
    }

    public function test_open_balance_widget_rechecks_finance_permission_on_every_request(): void
    {
        $this->createMerchantAndApplication();
        $user = $this->merchantUser();
        $this->actingAs($user);
        $component = Livewire::withoutLazyLoading()->test(MerchantBalanceOverview::class)->assertOk();
        $user->revokePermissionTo(Permissions::FINANCE_VIEW);
        $this->actingAs($user->fresh());

        $component->call('$refresh')->assertForbidden();
    }

    private function manager(): User
    {
        $manager = User::factory()->create(['merchant_id' => null, 'is_super_admin' => false, 'status' => true]);
        $this->merchant->update(['owner_id' => $manager->id]);

        return $manager;
    }

    private function merchantUser(): User
    {
        $user = User::factory()->create(['merchant_id' => $this->merchant->id, 'is_super_admin' => false, 'status' => true]);
        $user->givePermissionTo(Permissions::FINANCE_VIEW);

        return $user;
    }

    private function chartData(ChartWidget $widget): array
    {
        return (new ReflectionMethod($widget, 'getCachedData'))->invoke($widget);
    }

    /**
     * 按聚合器的 DATE 格式写入，避免 SQLite 将 date cast 保存为带时间的字符串。
     *
     * @param  array<string, int|string>  $values
     */
    private function dailyStat(string $date, array $values): OrderDailyStat
    {
        $stat = new OrderDailyStat;
        $stat->setDateFormat('Y-m-d');
        $stat->fill([
            'stat_date' => $date,
            'merchant_id' => $this->merchant->id,
            'application_id' => $this->application->id,
            'payment_method_id' => 0,
            ...$values,
        ]);
        $stat->save();

        return $stat;
    }

    /** @param array<string, int|string> $values */
    private function otherMerchantStat(string $date, array $values): OrderDailyStat
    {
        $merchant = Merchant::create(['name' => 'Other Merchant']);
        $application = Application::createWithCredentials([
            'merchant_id' => $merchant->id, 'name' => 'Other Application', 'website' => 'https://other.example.com',
        ]);

        return $this->dailyStat($date, [
            'merchant_id' => $merchant->id, 'application_id' => $application->id, ...$values,
        ]);
    }
}
