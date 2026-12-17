<?php

namespace Tests\Feature;

use App\Filament\Pages\AdminDashboard;
use App\Filament\Pages\OrderStats;
use App\Filament\Resources\ChargebackOrders\ChargebackOrderResource;
use App\Filament\Resources\OrderResource;
use App\Filament\Resources\RefundOrders\RefundOrderResource;
use App\Filament\Widgets\OrderStatsBreakdownTable;
use App\Models\Application;
use App\Models\Merchant;
use App\Models\OrderStatsRun;
use App\Models\User;
use App\Services\OrderStatsAggregator;
use App\Support\Permissions;
use Database\Seeders\PermissionSeeder;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\Concerns\CreatesTestOrders;
use Tests\TestCase;

class AdminDashboardTest extends TestCase
{
    use CreatesTestOrders;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        Filament::setCurrentPanel('admin');
        $this->travelTo(Carbon::parse('2026-11-03 12:00:00', config('app.timezone')));
    }

    public function test_dashboard_uses_quick_period_buttons(): void
    {
        $this->actingAs($this->administrator());

        $page = Livewire::test(AdminDashboard::class)
            ->assertOk()
            ->assertSet('filters.period', 'last_30_days')
            ->assertSee(__('admin.dashboard.periods.today'))
            ->assertSee(__('admin.dashboard.periods.yesterday'))
            ->assertSee(__('admin.dashboard.periods.last_7_days'))
            ->assertSee(__('admin.dashboard.periods.last_30_days'))
            ->assertSee(__('admin.dashboard.periods.this_month'))
            ->assertSee(__('admin.dashboard.periods.last_month'))
            ->assertSee(__('admin.dashboard.periods.custom'));

        $page->call('selectPeriod', 'last_7_days')
            ->assertHasNoErrors()
            ->assertSet('filters.period', 'last_7_days')
            ->assertSet('filters.date_from', null)
            ->assertSet('filters.date_to', null)
            ->call('resetDashboardFilters')
            ->assertSet('filters.period', 'last_30_days');
    }

    public function test_dashboard_order_details_match_the_clicked_metric_date_and_active_filters(): void
    {
        $this->createMerchantAndApplication();
        $method = $this->makePaymentMethod('dashboard_details');
        $other = $this->makePaymentMethod('other_details');
        $yesterday = now()->subDay();
        $this->makeOrder('RANK-PAID-YESTERDAY', 'PAID', ['status' => 'shipped', 'paid_at' => $yesterday, 'payment_method_id' => $method->id]);
        $this->makeOrder('RANK-OTHER-CHANNEL', 'OTHER', ['status' => 'paid', 'paid_at' => $yesterday, 'payment_method_id' => $other->id]);
        $this->makeOrder('RANK-PENDING-DAY', 'PENDING', ['status' => 'paid', 'paid_at' => now(), 'payment_method_id' => $method->id]);
        $this->makeOrder('RANK-FAILED-YESTERDAY', 'FAILED', ['status' => 'failed', 'failed_at' => $yesterday, 'payment_method_id' => $method->id]);
        app(OrderStatsAggregator::class)->aggregateDate($yesterday);
        $this->actingAs($this->administrator());
        $dashboard = Livewire::test(AdminDashboard::class)
            ->set('dimensionFilters.payment_method_id', $method->id)
            ->call('mountAction', 'orderDetails', ['metric' => 'paid', 'date' => $yesterday->toDateString()])
            ->assertOk()
            ->assertActionMounted('orderDetails')
            ->assertDispatched('sync-action-modals');
        $rows = fn () => $dashboard->instance()->getMountedAction()->getModalContent()->getData()['orders']->getCollection()->pluck('order_no')->all();
        $this->assertSame(['RANK-PAID-YESTERDAY'], $rows());
        $this->assertStringContainsString('RANK-PAID-YESTERDAY', $dashboard->instance()->getMountedAction()->getModalContent()->render());

        $dashboard->call('unmountAction')
            ->call('mountAction', 'orderDetails', ['metric' => 'failed']);
        $this->assertSame(['RANK-FAILED-YESTERDAY'], $rows());

        $dashboard->call('unmountAction')
            ->call('mountAction', 'orderDetails', ['metric' => 'paid', 'date' => '2026-11-03']);
        $this->assertSame([], $rows());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_metric_orders_are_scoped_to_the_viewer_and_active_filters(bool $isMerchant): void
    {
        $this->createMerchantAndApplication();
        $manager = User::factory()->create(['merchant_id' => null, 'is_super_admin' => false, 'status' => true]);
        $manager->givePermissionTo(Permissions::ORDERS_VIEW);
        $this->merchant->update(['owner_id' => $manager->id]);
        $outside = Merchant::create(['name' => 'Outside metric scope']);
        $outsideApp = Application::createWithCredentials([
            'merchant_id' => $outside->id, 'name' => 'Outside app', 'website' => 'https://outside.example.com',
        ]);
        $secondApp = Application::createWithCredentials([
            'merchant_id' => $this->merchant->id, 'name' => 'Second app', 'website' => 'https://second.example.com',
        ]);
        $this->makeOrder('MANAGER-METRIC-PAID', 'OWN-PAID', ['status' => 'paid', 'paid_at' => now()]);
        $this->makeOrder('MANAGER-METRIC-FAILED', 'OWN-FAILED', ['status' => 'failed', 'failed_at' => now()]);
        $this->makeOrder('MANAGER-OUTSIDE-MERCHANT', 'OUTSIDE', [
            'merchant_id' => $outside->id, 'application_id' => $outsideApp->id, 'status' => 'paid', 'paid_at' => now(),
        ]);
        $this->makeOrder('MANAGER-OUTSIDE-APPLICATION', 'SECOND', [
            'application_id' => $secondApp->id, 'status' => 'paid', 'paid_at' => now(),
        ]);
        $viewer = $manager;
        if ($isMerchant) {
            Filament::setCurrentPanel('merchant');
            $viewer = User::factory()->create(['merchant_id' => $this->merchant->id, 'is_super_admin' => false, 'status' => true]);
            $viewer->givePermissionTo(Permissions::ORDERS_VIEW);
        }
        $this->actingAs($viewer);

        $dashboard = Livewire::withoutLazyLoading()->test(AdminDashboard::class)
            ->assertSet('filters.period', 'today')
            ->assertSee(__('admin.dashboard.details.view_created'))
            ->assertDontSee(__('admin.dashboard.charts.payment_method_breakdown'))
            ->call('mountAction', 'orderDetails', ['metric' => 'created'])
            ->assertActionMounted('orderDetails');

        if ($isMerchant) {
            $dashboard->assertSee(__('admin.dashboard.success_rate.description'))
                ->assertDontSee(__('admin.dashboard.ranking.merchant_heading'))
                ->assertDontSee(__('admin.dashboard.ranking.heading'));
            $this->assertStringContainsString(
                __('admin.dashboard.details.merchant_live_note'),
                $dashboard->instance()->getMountedAction()->getModalContent()->render(),
            );
        } else {
            $dashboard->assertDontSee(__('admin.dashboard.success_rate.description'));
        }

        $rows = fn () => $dashboard->instance()->getMountedAction()->getModalContent()->getData()['orders']->getCollection()->pluck('order_no')->all();
        $this->assertEqualsCanonicalizing(['MANAGER-METRIC-PAID', 'MANAGER-METRIC-FAILED', 'MANAGER-OUTSIDE-APPLICATION'], $rows());

        foreach (['paid' => 'MANAGER-METRIC-PAID', 'failed' => 'MANAGER-METRIC-FAILED'] as $metric => $orderNo) {
            $dashboard->call('unmountAction')
                ->set('dimensionFilters.application_id', $this->application->id)
                ->call('mountAction', 'orderDetails', ['metric' => $metric])
                ->assertActionMounted('orderDetails');
            $this->assertSame([$orderNo], $rows());
        }

        $dashboard->call('unmountAction')
            ->call('mountAction', 'orderDetails', ['metric' => 'created', 'report' => 'merchant', 'id' => $outside->id])
            ->assertForbidden();
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_metric_order_details_require_order_permission(bool $isMerchant): void
    {
        $this->createMerchantAndApplication();
        $viewer = User::factory()->create([
            'merchant_id' => $isMerchant ? $this->merchant->id : null, 'is_super_admin' => false, 'status' => true,
        ]);
        if ($isMerchant) {
            Filament::setCurrentPanel('merchant');
        }
        $this->actingAs($viewer);

        Livewire::withoutLazyLoading()->test(AdminDashboard::class)
            ->assertDontSee(__('admin.dashboard.details.view_created'))
            ->call('mountAction', 'orderDetails', ['metric' => 'created'])
            ->assertActionNotMounted();
    }

    public function test_ranking_drill_down_opens_the_report_and_keeps_the_current_filters(): void
    {
        $this->createMerchantAndApplication();
        $agent = User::factory()->create(['merchant_id' => null, 'is_super_admin' => false, 'status' => true]);
        $this->merchant->update(['owner_id' => $agent->id]);
        $method = $this->makePaymentMethod('dashboard_ranking');
        $this->makeOrder('RANK-PRESERVE-SCOPE', 'SCOPED', ['status' => 'paid', 'paid_at' => now(), 'payment_method_id' => $method->id]);
        app(OrderStatsAggregator::class)->aggregateDate(now());
        $this->actingAs($this->administrator());

        Livewire::test(AdminDashboard::class)
            ->call('selectPeriod', 'today')
            ->set('dimensionFilters.owner_id', $agent->id)
            ->set('dimensionFilters.application_id', $this->application->id)
            ->call('openDashboardRanking', 'merchant')
            ->assertSet('activeReport', 'merchant')
            ->assertSet('filters.merchant_id', null)
            ->assertSet('filters.application_id', $this->application->id)
            ->call('openDashboardRanking', 'merchant', $this->merchant->id)
            ->assertSet('activeReport', 'merchant')
            ->assertSet('filters.merchant_id', $this->merchant->id)
            ->assertSet('filters.application_id', $this->application->id)
            ->call('openDashboardRanking', 'payment_method', $method->id)
            ->assertSet('activeReport', 'payment_method')
            ->assertSet('filters.period', 'today')
            ->assertSet('filters.owner_id', $agent->id)
            ->assertSet('filters.merchant_id', $this->merchant->id)
            ->assertSet('filters.application_id', $this->application->id)
            ->assertSet('filters.payment_method_id', $method->id)
            ->call('openDashboardRanking', 'payment_method', PHP_INT_MAX)
            ->assertStatus(404);
    }

    public function test_manager_can_open_scoped_ranking_reports_but_cannot_select_another_merchants_row(): void
    {
        $this->createMerchantAndApplication();
        $manager = User::factory()->create(['merchant_id' => null, 'is_super_admin' => false, 'status' => true]);
        $manager->givePermissionTo(Permissions::ORDERS_VIEW);
        $this->merchant->update(['owner_id' => $manager->id]);
        $other = Merchant::create(['name' => 'Outside Ranking Scope']);
        $otherApplication = Application::createWithCredentials([
            'merchant_id' => $other->id, 'name' => 'Other ranking app', 'website' => 'https://other.example.com',
        ]);
        $method = $this->makePaymentMethod('shared_dashboard_ranking');
        $method->forceFill(['merchant_id' => null, 'owner_id' => $manager->id])->save();
        $privateMethod = $this->makePaymentMethod('private_dashboard_ranking');
        $this->makeOrder('PRIVATE-RANKING-ORDER', 'PRIVATE', [
            'status' => 'paid', 'paid_at' => now(), 'payment_method_id' => $privateMethod->id, 'converted_amount' => '120.00',
        ]);
        $outsideOwner = User::factory()->create(['name' => 'Outside Channel Owner', 'merchant_id' => null, 'is_super_admin' => false]);
        $outsideMethod = $this->makePaymentMethod('outside_dashboard_ranking');
        $outsideMethod->forceFill(['merchant_id' => null, 'owner_id' => $outsideOwner->id])->save();
        $this->makeOrder('HISTORICAL-RANKING-ORDER', 'HISTORICAL', [
            'status' => 'paid', 'paid_at' => now(), 'payment_method_id' => $outsideMethod->id, 'converted_amount' => '50.00',
        ]);
        $this->makeOrder('OWN-RANKING-ORDER', 'RANK-1', [
            'status' => 'paid', 'paid_at' => now(), 'payment_method_id' => $method->id, 'converted_amount' => '210.00',
        ]);
        $this->makeOrder('OTHER-RANKING-ORDER', 'RANK-2', [
            'merchant_id' => $other->id, 'application_id' => $otherApplication->id,
            'status' => 'paid', 'paid_at' => now(), 'payment_method_id' => $method->id, 'converted_amount' => '840.00',
        ]);
        app(OrderStatsAggregator::class)->aggregateDate(now());
        $this->actingAs($manager);

        $dashboard = Livewire::withoutLazyLoading()->test(AdminDashboard::class)
            ->call('selectPeriod', 'last_7_days')
            ->call('openDashboardRanking', 'merchant')
            ->assertSet('activeReport', 'merchant')
            ->assertSet('filters.merchant_id', null);

        Livewire::withoutLazyLoading()->test(OrderStatsBreakdownTable::class, [
            'fixedDimension' => 'payment_method_id',
            'pageFilters' => ['period' => 'last_7_days'],
        ])
            ->assertSee(__('admin.payment_method.fields.merchant_or_owner'))
            ->assertSeeInOrder([$method->method_name, $manager->name, '$210.00', $privateMethod->method_name, $this->merchant->name, '$120.00'])
            ->assertSeeInOrder([$outsideMethod->method_name, '$50.00'])
            ->assertDontSee($outsideOwner->name);

        Livewire::withoutLazyLoading();
        $dashboard->call('openDashboardRanking', 'payment_method', $method->id)
            ->assertSet('activeReport', 'payment_method')
            ->assertSet('filters.period', 'last_7_days')
            ->assertSet('filters.payment_method_id', $method->id)
            ->assertSee('$210.00')
            ->assertDontSee('$840.00')
            ->assertDontSee(__('admin.dashboard.details.view_orders'))
            ->call('openDashboardRanking', 'merchant', $this->merchant->id)
            ->assertSet('activeReport', 'merchant')
            ->assertSet('filters.merchant_id', $this->merchant->id)
            ->assertSet('filters.payment_method_id', $method->id)
            ->call('openDashboardRanking', 'merchant', $other->id)
            ->assertNotFound();
    }

    public function test_dashboard_payment_report_shows_channel_ownership_to_the_super_administrator(): void
    {
        $this->createMerchantAndApplication();
        $agent = User::factory()->create(['name' => 'Shared Channel Administrator', 'merchant_id' => null, 'is_super_admin' => false]);
        $shared = $this->makePaymentMethod('platform_owned_channel');
        $shared->forceFill(['merchant_id' => null, 'owner_id' => $agent->id])->save();
        $private = $this->makePaymentMethod('merchant_owned_channel');
        $this->makeOrder('PAYMENT-REPORT-SHARED', 'SHARED', [
            'status' => 'paid', 'paid_at' => now(), 'payment_method_id' => $shared->id, 'converted_amount' => '210.00',
        ]);
        $this->makeOrder('PAYMENT-REPORT-PRIVATE', 'PRIVATE', [
            'status' => 'paid', 'paid_at' => now(), 'payment_method_id' => $private->id, 'converted_amount' => '120.00',
        ]);
        app(OrderStatsAggregator::class)->aggregateDate(now());
        $this->actingAs($this->administrator());

        $dashboard = Livewire::test(AdminDashboard::class);
        Livewire::withoutLazyLoading();
        $dashboard->set('activeReport', 'payment_method')
            ->assertSeeInOrder([
                $shared->method_name, $agent->name, '$210.00',
                $private->method_name, $this->merchant->name, '$120.00',
            ]);
        $this->assertStringContainsString(
            __('admin.order_stats.filters.payment_method').' '.__('admin.payment_method.fields.merchant_or_owner').' '.__('admin.order_stats.metrics.paid'),
            preg_replace('/\s+/', ' ', strip_tags($dashboard->html())),
        );
    }

    public function test_report_row_opens_order_details_for_only_that_group(): void
    {
        $this->createMerchantAndApplication();
        $other = Merchant::create(['name' => 'Other dashboard merchant']);
        $otherApplication = Application::createWithCredentials([
            'merchant_id' => $other->id, 'name' => 'Other dashboard application', 'website' => 'https://other.example.com',
        ]);
        $this->makeOrder('GROUP-ORDER-MATCH', 'MATCH');
        $this->makeOrder('GROUP-ORDER-OTHER', 'OTHER', ['merchant_id' => $other->id, 'application_id' => $otherApplication->id]);
        app(OrderStatsAggregator::class)->aggregateDate(now());
        $this->actingAs($this->administrator());

        $page = Livewire::withoutLazyLoading()->test(AdminDashboard::class)
            ->call('selectPeriod', 'today')
            ->set('activeReport', 'merchant')
            ->call('mountAction', 'orderDetails', ['metric' => 'created', 'report' => 'merchant', 'id' => $this->merchant->id])
            ->assertActionMounted('orderDetails')
            ->assertSet('filters.period', 'today');

        $orders = $page->instance()->getMountedAction()->getModalContent()->getData()['orders'];
        $this->assertSame(['GROUP-ORDER-MATCH'], $orders->getCollection()->pluck('order_no')->all());
    }

    public function test_live_refresh_is_only_available_for_a_range_of_just_today(): void
    {
        $this->actingAs($this->administrator());
        $label = __('admin.dashboard.stats.refresh_today');

        Livewire::test(AdminDashboard::class)
            ->assertDontSee($label)
            ->call('selectPeriod', 'today')
            ->assertSee($label)
            ->call('selectPeriod', 'yesterday')
            ->assertDontSee($label)
            ->call('selectPeriod', 'last_7_days')
            ->assertDontSee($label)
            ->call('mountAction', 'refreshTodayStats')
            ->callAction('customDateRange', data: ['date_from' => '2026-11-02', 'date_to' => '2026-11-03'])
            ->assertDontSee($label)
            ->callAction('customDateRange', data: ['date_from' => '2026-11-03', 'date_to' => '2026-11-03'])
            ->assertSee($label);

        $this->assertDatabaseEmpty(OrderStatsRun::class);
    }

    public function test_live_refresh_cannot_be_triggered_without_order_view_permission(): void
    {
        $merchant = Merchant::create(['name' => 'Viewer merchant']);
        $this->actingAs(User::factory()->create(['merchant_id' => $merchant->id, 'is_super_admin' => false, 'status' => true]));
        Filament::setCurrentPanel('merchant');

        Livewire::test(AdminDashboard::class)
            ->assertOk()
            ->assertDontSee(__('admin.dashboard.stats.refresh_today'))
            ->call('mountAction', 'refreshTodayStats');

        $this->assertDatabaseEmpty(OrderStatsRun::class);
    }

    #[TestWith(['overview'])]
    #[TestWith(['application'])]
    public function test_live_refresh_updates_the_visible_report_without_changing_filters_or_history(string $report): void
    {
        $this->createMerchantAndApplication();
        $otherMerchant = Merchant::create(['name' => 'Other merchant']);
        $otherApplication = Application::createWithCredentials([
            'merchant_id' => $otherMerchant->id,
            'name' => 'Other app',
            'website' => 'https://other.example.com',
        ]);
        app(OrderStatsAggregator::class)->aggregateRecentDays(2);
        $this->makeOrder('DASH-TODAY', 'DASH-TODAY', [
            'status' => 'paid', 'paid_at' => now(), 'converted_amount' => '321.45',
        ]);
        $this->makeOrder('DASH-OTHER', 'DASH-OTHER', [
            'merchant_id' => $otherMerchant->id, 'application_id' => $otherApplication->id,
            'status' => 'paid', 'paid_at' => now(), 'converted_amount' => '987.65',
        ]);
        $this->makeOrder('DASH-YESTERDAY', 'DASH-YESTERDAY', [
            'status' => 'paid', 'paid_at' => now()->subDay(),
        ])->forceFill(['created_at' => now()->subDay()])->saveQuietly();

        $viewer = User::factory()->create(['merchant_id' => $this->merchant->id, 'is_super_admin' => false, 'status' => true]);
        $viewer->givePermissionTo(Permissions::ORDERS_VIEW);
        $this->actingAs($viewer);
        Filament::setCurrentPanel('merchant');

        $page = Livewire::withoutLazyLoading()->test(AdminDashboard::class)
            ->set('dimensionFilters.application_id', $this->application->id)
            ->set('activeReport', $report)
            ->assertDontSee('$321.45');

        Livewire::withoutLazyLoading();

        $page->callAction('refreshTodayStats')
            ->assertNotified(__('admin.dashboard.stats.refresh_today_success'))
            ->assertNoRedirect()
            ->assertSet('activeReport', $report)
            ->assertSet('filters.period', 'today')
            ->assertSet('filters.application_id', $this->application->id)
            ->assertSee('$321.45')
            ->assertDontSee('$987.65');

        $this->assertDatabaseHas(OrderStatsRun::class, ['stat_date' => '2026-11-03', 'rows_written' => 2]);
        $this->assertDatabaseHas(OrderStatsRun::class, ['stat_date' => '2026-11-02', 'rows_written' => 0]);
    }

    public function test_live_refresh_can_be_retried_after_a_concurrent_run(): void
    {
        $this->actingAs($this->administrator());
        $page = Livewire::test(AdminDashboard::class)->call('selectPeriod', 'today');
        $lock = Cache::lock(OrderStatsAggregator::DATE_LOCK_PREFIX.'2026-11-03', 120);
        $this->assertTrue($lock->get());

        try {
            $page->callAction('refreshTodayStats')->assertNotified(__('admin.order_stats.actions.refresh_busy'));
            $this->assertDatabaseEmpty(OrderStatsRun::class);
        } finally {
            $lock->release();
        }

        $page->callAction('refreshTodayStats')->assertNotified(__('admin.dashboard.stats.refresh_today_success'));
        $this->assertDatabaseHas(OrderStatsRun::class, ['stat_date' => '2026-11-03', 'rows_written' => 0]);
    }

    public function test_live_refresh_reports_failure_without_exposing_exception_details(): void
    {
        Exceptions::fake();
        $this->mock(OrderStatsAggregator::class)->shouldReceive('aggregateDate')->andThrow(new RuntimeException('Internal aggregation error'));
        $this->actingAs($this->administrator());

        Livewire::test(AdminDashboard::class)
            ->call('selectPeriod', 'today')
            ->callAction('refreshTodayStats')
            ->assertNotified(__('admin.order_stats.actions.refresh_failed'))
            ->assertDontSee('Internal aggregation error');

        Exceptions::assertReported(RuntimeException::class);
    }

    #[TestWith(['super_admin', true, true])]
    #[TestWith(['manager', false, true])]
    #[TestWith(['merchant', false, false])]
    public function test_dashboard_shows_the_scope_filters_for_each_role(string $role, bool $seesAgent, bool $seesMerchant): void
    {
        $merchant = $role === 'merchant' ? Merchant::create(['name' => 'Viewer merchant']) : null;
        $viewer = User::factory()->create(['merchant_id' => $merchant?->id, 'is_super_admin' => $role === 'super_admin', 'status' => true]);
        Filament::setCurrentPanel($merchant ? 'merchant' : 'admin');
        $this->actingAs($viewer);

        $page = Livewire::test(AdminDashboard::class)
            ->assertOk()
            ->assertFormFieldVisible('application_id', 'dimensionFiltersForm')
            ->assertFormFieldVisible('payment_method_id', 'dimensionFiltersForm');

        $seesAgent
            ? $page->assertFormFieldVisible('owner_id', 'dimensionFiltersForm')
            : $page->assertFormFieldHidden('owner_id', 'dimensionFiltersForm');
        $seesMerchant
            ? $page->assertFormFieldVisible('merchant_id', 'dimensionFiltersForm')
            : $page->assertFormFieldHidden('merchant_id', 'dimensionFiltersForm');
    }

    #[TestWith(['super_admin', 'unknown', true, true])]
    #[TestWith(['manager', 'owner', false, true])]
    #[TestWith(['merchant', 'merchant', false, false])]
    public function test_dashboard_restricts_report_tabs_by_role(string $role, string $forbiddenReport, bool $seesAgent, bool $seesMerchant): void
    {
        $merchant = $role === 'merchant' ? Merchant::create(['name' => 'Viewer merchant']) : null;
        $viewer = User::factory()->create(['merchant_id' => $merchant?->id, 'is_super_admin' => $role === 'super_admin', 'status' => true]);
        $viewer->givePermissionTo(Permissions::ORDERS_VIEW);
        Filament::setCurrentPanel($merchant ? 'merchant' : 'admin');
        $this->actingAs($viewer);

        $page = Livewire::test(AdminDashboard::class)
            ->assertSee(__('admin.dashboard.breakdowns.payment_method'))
            ->assertSee(__('admin.dashboard.breakdowns.application'));

        $seesAgent
            ? $page->assertSee(__('admin.dashboard.breakdowns.owner'))
            : $page->assertDontSee(__('admin.dashboard.breakdowns.owner'));
        $seesMerchant
            ? $page->assertSee(__('admin.dashboard.breakdowns.merchant'))
            : $page->assertDontSee(__('admin.dashboard.breakdowns.merchant'));

        $page->set('activeReport', $forbiddenReport)->assertForbidden();
    }

    public function test_switching_agent_limits_options_and_clears_previous_selections(): void
    {
        $firstAgent = User::factory()->create(['merchant_id' => null, 'is_super_admin' => false, 'status' => true]);
        $secondAgent = User::factory()->create(['merchant_id' => null, 'is_super_admin' => false, 'status' => true]);
        $firstMerchant = Merchant::create(['name' => 'First agent merchant', 'owner_id' => $firstAgent->id]);
        $secondMerchant = Merchant::create(['name' => 'Second agent merchant', 'owner_id' => $secondAgent->id]);
        $firstApp = Application::createWithCredentials(['name' => 'First agent application', 'merchant_id' => $firstMerchant->id, 'website' => 'https://first.example.com']);
        $this->actingAs($this->administrator());

        $page = Livewire::test(AdminDashboard::class)
            ->set('dimensionFilters.owner_id', $firstAgent->id)
            ->set('dimensionFilters.merchant_id', $firstMerchant->id)
            ->set('dimensionFilters.application_id', $firstApp->id)
            ->assertHasNoErrors()
            ->assertSet('filters.application_id', $firstApp->id)
            ->call('selectPeriod', 'yesterday')
            ->assertSet('filters.application_id', $firstApp->id);

        $page->set('dimensionFilters.owner_id', $secondAgent->id)
            ->assertHasNoErrors()
            ->assertSet('filters.period', 'yesterday')
            ->assertSet('filters.owner_id', $secondAgent->id)
            ->assertSet('dimensionFilters.merchant_id', null)
            ->assertSet('dimensionFilters.application_id', null);

        $merchantOptions = $page->instance()->dimensionFiltersForm->getFlatFields()['merchant_id']->getOptions();
        $this->assertSame([$secondMerchant->id => $secondMerchant->name], $merchantOptions);

        $page->call('clearDashboardDimension', 'owner_id')
            ->assertSet('filters.owner_id', null)
            ->assertSet('filters.period', 'yesterday')
            ->call('resetDashboardFilters')
            ->assertSet('filters.period', 'last_30_days');
    }

    public function test_filter_changes_refresh_the_current_dashboard_report_immediately(): void
    {
        $this->createMerchantAndApplication();
        $agent = User::factory()->create(['merchant_id' => null, 'is_super_admin' => false, 'status' => true]);
        $this->merchant->update(['owner_id' => $agent->id, 'name' => 'Dashboard target merchant']);
        $sameAgentMerchant = Merchant::create(['name' => 'Dashboard sibling merchant', 'owner_id' => $agent->id]);
        $outside = Merchant::create(['name' => 'Dashboard outside merchant']);
        $yesterday = now()->subDay();

        foreach ([
            [$this->merchant, $this->application, '123.45'],
            [$sameAgentMerchant, null, '201.23'],
            [$outside, null, '789.01'],
        ] as $index => [$merchant, $application, $amount]) {
            $application ??= Application::createWithCredentials([
                'merchant_id' => $merchant->id, 'name' => 'Dashboard app '.$index, 'website' => 'https://example'.$index.'.com',
            ]);
            $this->makeOrder('DASH-FILTER-'.$index, 'FILTER-'.$index, [
                'merchant_id' => $merchant->id, 'application_id' => $application->id,
                'status' => 'paid', 'paid_at' => $yesterday, 'converted_amount' => $amount,
            ])->forceFill(['created_at' => $yesterday])->saveQuietly();
        }
        app(OrderStatsAggregator::class)->aggregateDate($yesterday);
        $this->actingAs($this->administrator());

        $page = Livewire::withoutLazyLoading()->test(AdminDashboard::class)->assertSee('$1,113.69');
        Livewire::withoutLazyLoading();
        $page->set('dimensionFilters.owner_id', (string) $agent->id)
            ->assertSet('filters.owner_id', $agent->id)
            ->assertSee('$324.68')
            ->assertDontSee('$789.01');

        Livewire::withoutLazyLoading();
        $page->set('dimensionFilters.merchant_id', (string) $this->merchant->id)
            ->assertSet('activeReport', 'overview')
            ->assertSee('$123.45')
            ->assertDontSee('$201.23');

        Livewire::withoutLazyLoading();
        $page->set('activeReport', 'merchant')->assertSee('$123.45');
        Livewire::withoutLazyLoading();
        $page->call('clearDashboardDimension', 'owner_id')
            ->assertSet('activeReport', 'merchant')
            ->assertSee('$789.01');
    }

    public function test_a_merchant_cannot_apply_an_application_from_another_merchant(): void
    {
        $merchant = Merchant::create(['name' => 'Viewer merchant']);
        $otherMerchant = Merchant::create(['name' => 'Other merchant']);
        $otherApp = Application::createWithCredentials(['name' => 'Other application', 'merchant_id' => $otherMerchant->id, 'website' => 'https://other.example.com']);
        $this->actingAs(User::factory()->create(['merchant_id' => $merchant->id, 'is_super_admin' => false, 'status' => true]));
        Filament::setCurrentPanel('merchant');

        $page = Livewire::test(AdminDashboard::class)->set('dimensionFilters.application_id', $otherApp->id);

        $page->assertHasErrors(['dimensionFilters.application_id']);
        $this->assertNull($page->get('filters')['application_id'] ?? null);
    }

    public function test_sidebar_uses_distinct_order_labels_and_keeps_statistics_on_the_dashboard(): void
    {
        app()->setLocale('zh_CN');
        $this->actingAs($this->administrator());

        $items = collect(Filament::getNavigation())
            ->flatMap(fn (NavigationGroup $group): array => collect($group->getItems())->all())
            ->keyBy(fn (NavigationItem $item): ?string => $item->getUrl());

        $this->assertTrue($items->has(AdminDashboard::getUrl()));
        $this->assertFalse($items->has(AdminDashboard::getUrl().'#data-reports'));
        $this->assertFalse($items->has(OrderStats::getUrl()));
        $this->assertSame('订单列表', $items->get(OrderResource::getUrl())?->getLabel());
        $this->assertSame('拒付订单', $items->get(ChargebackOrderResource::getUrl())?->getLabel());
        $this->assertSame('退款订单', $items->get(RefundOrderResource::getUrl())?->getLabel());
    }

    public function test_custom_period_is_only_applied_after_confirming_the_modal(): void
    {
        $this->actingAs($this->administrator());

        $page = Livewire::test(AdminDashboard::class)
            ->call('selectPeriod', 'yesterday')
            ->mountAction('customDateRange')
            ->assertSet('filters.period', 'yesterday')
            ->setActionData(['date_from' => '2026-10-01', 'date_to' => '2026-10-31'])
            ->unmountAction()
            ->assertSet('filters.period', 'yesterday');

        $page->callAction('customDateRange', data: ['date_from' => '2026-10-01', 'date_to' => '2026-10-31'])
            ->assertHasNoActionErrors()
            ->assertSet('filters.period', 'custom')
            ->assertSet('filters.date_from', '2026-10-01')
            ->assertSet('filters.date_to', '2026-10-31');

        $page->call('selectPeriod', 'today')
            ->assertSet('filters.period', 'today')
            ->assertSet('filters.date_from', null)
            ->assertSet('filters.date_to', null);
    }

    #[TestWith(['2026-11-02', '2026-11-01'])]
    #[TestWith(['2026-11-01', '2026-11-04'])]
    #[TestWith(['2026-02-30', '2026-11-01'])]
    public function test_invalid_custom_dates_leave_the_selected_period_unchanged(string $from, string $to): void
    {
        $this->actingAs($this->administrator());

        Livewire::test(AdminDashboard::class)
            ->call('selectPeriod', 'yesterday')
            ->callAction('customDateRange', data: ['date_from' => $from, 'date_to' => $to])
            ->assertHasActionErrors()
            ->assertSet('filters.period', 'yesterday');
    }

    public function test_unknown_quick_periods_cannot_bypass_the_custom_date_modal(): void
    {
        $this->actingAs($this->administrator());

        Livewire::test(AdminDashboard::class)
            ->call('selectPeriod', 'custom')
            ->assertHasErrors(['period'])
            ->assertSet('filters.period', 'last_30_days');
    }

    public function test_raw_filter_state_cannot_be_changed_by_the_browser(): void
    {
        $this->actingAs($this->administrator());

        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::test(AdminDashboard::class)->set('filters.period', 'last_30_days');
    }

    public function test_customer_service_accounts_cannot_open_the_dashboard(): void
    {
        $user = User::factory()->create(['is_super_admin' => false, 'status' => true]);
        $user->givePermissionTo(Permissions::CUSTOMER_SERVICE_ORDERS_VIEW);
        $this->actingAs($user);

        Livewire::test(AdminDashboard::class)->assertForbidden();
    }

    public function test_disabled_accounts_cannot_open_the_dashboard(): void
    {
        $this->actingAs($this->administrator(false));

        Livewire::test(AdminDashboard::class)->assertForbidden();
    }

    private function administrator(bool $enabled = true): User
    {
        return User::factory()->create(['merchant_id' => null, 'is_super_admin' => true, 'status' => $enabled]);
    }
}
