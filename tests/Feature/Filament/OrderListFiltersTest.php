<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\ChargebackOrders\Pages\ManageChargebackOrders;
use App\Filament\Resources\CombinedOrders\Pages\ManageCombinedOrders;
use App\Filament\Resources\OrderDisputeEventResource\Pages\ListOrderDisputeEvents;
use App\Filament\Resources\OrderResource\Pages\ListOrders;
use App\Filament\Resources\RefundOrders\Pages\ManageRefundOrders;
use App\Models\Application;
use App\Models\Merchant;
use App\Models\Order;
use App\Models\User;
use App\Services\BalanceService;
use App\Services\LogisticsImportService;
use App\Support\Permissions;
use DOMDocument;
use DOMXPath;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use OverflowException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\CreatesTestOrders;
use Tests\Concerns\ReadsSpreadsheets;
use Tests\TestCase;

/**
 * 订单列表筛选栏的回归测试：系统订单号、商户订单号与三方交易号支持包含匹配，
 * 订单状态与支付方式支持多选。这几条都是纯 Filament 声明式配置，
 * 写错了页面不会报错、只会静默筛错数据，所以用组件测试兜住。
 */
class OrderListFiltersTest extends TestCase
{
    use CreatesTestOrders;
    use ReadsSpreadsheets;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createMerchantAndApplication();

        $admin = User::create([
            'name' => 'Root',
            'email' => 'root@example.com',
            'password' => bcrypt('secret'),
            'is_super_admin' => true,
        ]);

        $this->actingAs($admin);
        Filament::setCurrentPanel('admin');
    }

    #[TestWith(['order_no', ' C-100 ', 'SSC-1001'])]
    #[TestWith(['merchant_order_no', ' -200 ', 'M-2001'])]
    #[TestWith(['transaction_id', ' X-300 ', 'TX-3001'])]
    public function test_order_identifier_filters_match_partial_and_full_values(string $field, string $partial, string $full): void
    {
        $target = $this->makeOrder('SSC-1001', 'M-2001', ['transaction_id' => 'TX-3001']);
        $similar = $this->makeOrder('SSC-100', 'M-200', ['transaction_id' => 'TX-300']);
        $unrelated = $this->makeOrder('SSC-OTHER', 'M-OTHER', ['transaction_id' => 'TX-OTHER']);

        Livewire::test(ListOrders::class)
            ->filterTable($field, [$field => $partial])
            ->assertCanSeeTableRecords([$target, $similar])
            ->assertCanNotSeeTableRecords([$unrelated])
            ->filterTable($field, [$field => $full])
            ->assertCanSeeTableRecords([$target])
            ->assertCanNotSeeTableRecords([$similar, $unrelated])
            ->filterTable($field, [$field => 'NO-MATCH'])
            ->assertCountTableRecords(0);
    }

    #[TestWith(['order_no'])]
    #[TestWith(['merchant_order_no'])]
    #[TestWith(['transaction_id'])]
    public function test_order_identifier_filters_accept_zero_and_ignore_blank_values(string $field): void
    {
        $target = $this->makeOrder('SSC-0', 'M-0', ['transaction_id' => 'TX-0']);
        $other = $this->makeOrder('SSC-OTHER', 'M-OTHER', ['transaction_id' => 'TX-OTHER']);

        Livewire::test(ListOrders::class)
            ->filterTable($field, [$field => '0'])
            ->assertCanSeeTableRecords([$target])
            ->assertCanNotSeeTableRecords([$other])
            ->filterTable($field, [$field => '   '])
            ->assertCanSeeTableRecords([$target, $other])
            ->filterTable($field, [$field => ''])
            ->assertCanSeeTableRecords([$target, $other]);
    }

    public function test_amount_filter_matches_original_currency_amount_exactly(): void
    {
        $usd = $this->makeOrder('SSC-USD', 'M-USD', ['amount' => '100.00']);
        $eur = $this->makeOrder('SSC-EUR', 'M-EUR', ['currency' => 'EUR', 'amount' => '100.00', 'converted_amount' => '110.00']);
        $convertedMatch = $this->makeOrder('SSC-CONVERTED', 'M-CONVERTED', ['amount' => '90.00', 'converted_amount' => '100.00']);
        $beforeDiscountMatch = $this->makeOrder('SSC-DISCOUNT', 'M-DISCOUNT', ['original_amount' => '100.00', 'amount' => '99.00']);
        $differentCents = $this->makeOrder('SSC-CENTS', 'M-CENTS', ['amount' => '100.01']);
        $similar = $this->makeOrder('SSC-SIMILAR', 'M-SIMILAR', ['amount' => '1000.00']);

        Livewire::test(ListOrders::class)
            ->filterTable('amount', ['amount' => ' 100.00 '])
            ->assertCanSeeTableRecords([$usd, $eur])
            ->assertCanNotSeeTableRecords([$convertedMatch, $beforeDiscountMatch, $differentCents, $similar]);
    }

    public function test_amount_filter_handles_zero_invalid_input_and_clearing(): void
    {
        $zero = $this->makeOrder('SSC-ZERO', 'M-ZERO', ['amount' => '0.00']);
        $other = $this->makeOrder('SSC-OTHER', 'M-OTHER');

        Livewire::test(ListOrders::class)
            ->filterTable('amount', ['amount' => '0'])
            ->assertCanSeeTableRecords([$zero])
            ->assertCanNotSeeTableRecords([$other])
            ->filterTable('amount', ['amount' => 'invalid'])
            ->assertCanNotSeeTableRecords([$zero, $other])
            ->filterTable('amount', ['amount' => ''])
            ->assertCanSeeTableRecords([$zero, $other]);
    }

    public function test_created_time_filters_start_empty_and_can_be_applied_and_cleared(): void
    {
        $this->travelTo(now()->setDate(2026, 10, 16)->setTime(12, 34, 56));
        $before = $this->makeOrder('SSC-BEFORE', 'M-BEFORE');
        $before->forceFill(['created_at' => '2026-10-15 23:59:59'])->save();
        $start = $this->makeOrder('SSC-START', 'M-START');
        $start->forceFill(['created_at' => '2026-10-16 00:00:00'])->save();
        $end = $this->makeOrder('SSC-END', 'M-END');
        $end->forceFill(['created_at' => '2026-10-16 23:59:59'])->save();
        $after = $this->makeOrder('SSC-AFTER', 'M-AFTER');
        $after->forceFill(['created_at' => '2026-10-17 00:00:00'])->save();

        $page = Livewire::test(ListOrders::class)
            ->assertSet('tableFilters.created_from.created_from', null)
            ->assertSet('tableFilters.created_to.created_to', null)
            ->assertCanSeeTableRecords([$before, $start, $end, $after]);

        $table = $page->instance()->getTable();
        $fromPicker = $table->getFilter('created_from')->getSchemaComponents()[0];
        $toPicker = $table->getFilter('created_to')->getSchemaComponents()[0];

        $page
            ->filterTable('created_from', ['created_from' => $fromPicker->getDefaultFocusedDate()])
            ->filterTable('created_to', ['created_to' => $toPicker->getDefaultFocusedDate()])
            ->assertCanSeeTableRecords([$start, $end])
            ->assertCanNotSeeTableRecords([$before, $after])
            ->removeTableFilter('created_from')
            ->assertCanSeeTableRecords([$before, $start, $end])
            ->assertCanNotSeeTableRecords([$after])
            ->removeTableFilter('created_to')
            ->assertCanSeeTableRecords([$before, $start, $end, $after]);
    }

    public function test_created_time_filters_preserve_hours_minutes_and_seconds_inclusively(): void
    {
        $this->travelTo(now()->setDate(2026, 10, 16)->setTime(12, 34, 56));
        $before = $this->makeOrder('SSC-BEFORE', 'M-BEFORE');
        $before->forceFill(['created_at' => '2026-09-30 12:34:55'])->save();
        $start = $this->makeOrder('SSC-START', 'M-START');
        $start->forceFill(['created_at' => '2026-09-30 12:34:56'])->save();
        $end = $this->makeOrder('SSC-END', 'M-END');
        $end->forceFill(['created_at' => '2026-10-01 13:45:57'])->save();
        $after = $this->makeOrder('SSC-AFTER', 'M-AFTER');
        $after->forceFill(['created_at' => '2026-10-01 13:45:58'])->save();

        Livewire::test(ListOrders::class)
            ->filterTable('created_from', ['created_from' => '2026-09-30 12:34:56'])
            ->filterTable('created_to', ['created_to' => '2026-10-01 13:45:57'])
            ->assertCanSeeTableRecords([$start, $end])
            ->assertCanNotSeeTableRecords([$before, $after]);
    }

    public function test_status_filter_accepts_multiple_values(): void
    {
        $paid = $this->makeOrder('SSC-1', 'M-1', ['status' => 'paid']);
        $refunded = $this->makeOrder('SSC-2', 'M-2', ['status' => 'refunded']);
        $pending = $this->makeOrder('SSC-3', 'M-3', ['status' => 'pending']);

        Livewire::test(ListOrders::class)
            ->filterTable('status', ['paid', 'refunded'])
            ->assertCanSeeTableRecords([$paid, $refunded])
            ->assertCanNotSeeTableRecords([$pending]);
    }

    public function test_reversal_filter_only_shows_accounting_tasks_that_block_payouts(): void
    {
        $refund = $this->makeOrder('REFUND', 'M-REFUND', ['status' => 'paid', 'refunded_amount' => '20.00']);
        $chargeback = $this->makeOrder('DISPUTED', 'M-DISPUTED', ['status' => 'chargeback']);
        $settled = $this->makeOrder('SETTLED', 'M-SETTLED', ['status' => 'refunded', 'refunded_amount' => '100.00']);
        $legacy = $this->makeOrder('LEGACY', 'M-LEGACY', ['status' => 'refunded']);
        $income = $this->makeOrder('INCOME', 'M-INCOME', ['status' => 'paid']);
        $refund->accountingTasks()->create(['merchant_id' => $refund->merchant_id, 'type' => 'refund', 'status' => 'manual_review']);
        $chargeback->accountingTasks()->create(['merchant_id' => $chargeback->merchant_id, 'type' => 'chargeback']);
        $settled->accountingTasks()->create(['merchant_id' => $settled->merchant_id, 'type' => 'refund']);
        $income->accountingTasks()->create(['merchant_id' => $income->merchant_id, 'type' => 'paid']);

        $page = Livewire::test(ListOrders::class)
            ->assertTableFilterVisible('pending_reversal_settlement')
            ->assertCanSeeTableRecords([$legacy, $income])
            ->filterTable('pending_reversal_settlement', 'pending')
            ->assertCanSeeTableRecords([$refund, $chargeback])
            ->assertCanNotSeeTableRecords([$legacy, $settled, $income]);

        app(BalanceService::class)->chargeback($chargeback, auth()->user());

        $page->call('$refresh')
            ->assertCanSeeTableRecords([$refund])
            ->assertCanNotSeeTableRecords([$chargeback])
            ->removeTableFilter('pending_reversal_settlement')
            ->assertCanSeeTableRecords([$legacy, $settled, $income, $chargeback]);
    }

    public function test_reversal_filter_respects_merchant_scope_for_unbooked_gateway_refunds(): void
    {
        $method = $this->makePaymentMethod('receipt');
        $channel = ['payment_method_id' => $method->id, 'payment_method' => $method->method_code];
        $paid = $channel + ['status' => 'paid', 'paid_at' => now(), 'transaction_id' => 'txn_1', 'settlement_amount' => '95.00'];
        $pending = $this->makeOrder('WAITING', 'M-WAITING', $channel);
        $review = $this->makeOrder('REVIEW', 'M-REVIEW', $paid);
        $booked = $this->makeOrder('BOOKED', 'M-BOOKED', $paid);
        $outside = $this->makeOrder('OTHER', 'M-OTHER', ['merchant_id' => Merchant::create(['name' => 'Other'])->id]);
        app(BalanceService::class)->creditForPaidOrder($booked);
        $this->assertSame('pending', $this->receiveRefund($pending, '10.00', 're_pending')->status);
        $this->assertSame('review', $this->receiveRefund($review, '15.00', 're_review')->status);
        $this->receiveRefund($review, '20.00', 're_review_again');
        $this->assertSame('booked', $this->receiveRefund($booked, '25.00', 're_booked')->status);
        $booked->accountingTasks()->create(['merchant_id' => $booked->merchant_id, 'type' => 'refund', 'status' => 'completed']);
        $this->receiveRefund($outside, '30.00', 're_other');

        Livewire::test(ListOrders::class)
            ->filterTable('pending_reversal_settlement', 'pending')
            ->assertCountTableRecords(3)
            ->assertCanSeeTableRecords([$pending, $review, $outside])
            ->assertCanNotSeeTableRecords([$booked])
            ->filterTable('merchant_id', [$this->merchant->id])
            ->assertCanSeeTableRecords([$pending, $review])
            ->assertCanNotSeeTableRecords([$outside]);

        $reader = User::factory()->create(['merchant_id' => $this->merchant->id]);
        $reader->givePermissionTo(Permissions::ORDERS_VIEW);
        $this->actingAs($reader);
        Filament::setCurrentPanel('merchant');

        Livewire::test(ListOrders::class)
            ->filterTable('pending_reversal_settlement', 'pending')
            ->assertCanSeeTableRecords([$pending, $review])
            ->assertCanNotSeeTableRecords([$booked, $outside]);
    }

    public function test_payment_method_filter_accepts_multiple_values(): void
    {
        $alipay = $this->makePaymentMethod('alipay');
        $stripe = $this->makePaymentMethod('stripe');
        $paypal = $this->makePaymentMethod('paypal');

        $a = $this->makeOrder('SSC-1', 'M-1', ['payment_method' => $alipay->method_code, 'payment_method_id' => $alipay->id]);
        $b = $this->makeOrder('SSC-2', 'M-2', ['payment_method' => $stripe->method_code, 'payment_method_id' => $stripe->id]);
        $c = $this->makeOrder('SSC-3', 'M-3', ['payment_method' => $paypal->method_code, 'payment_method_id' => $paypal->id]);

        Livewire::test(ListOrders::class)
            ->filterTable('payment_method', ['alipay', 'stripe'])
            ->assertCanSeeTableRecords([$a, $b])
            ->assertCanNotSeeTableRecords([$c]);
    }

    public function test_deleted_payment_method_remains_available_in_filter(): void
    {
        $method = $this->makePaymentMethod('archived');
        $target = $this->makeOrder('SSC-ARCHIVED', 'M-ARCHIVED', ['payment_method' => $method->method_code, 'payment_method_id' => $method->id]);
        $other = $this->makeOrder('SSC-OTHER', 'M-OTHER');
        $method->delete();

        $page = Livewire::test(ListOrders::class);
        $options = $page->instance()->getTable()->getFilter('payment_method')->getOptions();
        $this->assertSame('ARCHIVED', $options[$this->merchant->name]['archived']);

        $page->filterTable('payment_method', ['archived'])
            ->assertCanSeeTableRecords([$target])
            ->assertCanNotSeeTableRecords([$other]);
    }

    public function test_export_without_merchant_filter_downloads_current_results(): void
    {
        $this->freezeTime();
        $this->makeOrder('SSC-EXPORT', 'M-EXPORT');

        Livewire::test(ListOrders::class)
            ->callAction('exportLogisticsTemplate')
            ->assertFileDownloaded('logistics_template_'.now()->format('Ymd_His').'.xlsx');
    }

    public function test_export_reports_when_the_template_exceeds_single_sheet_capacity(): void
    {
        $this->mock(LogisticsImportService::class)
            ->shouldReceive('generateTemplate')
            ->once()
            ->andThrow(new OverflowException);

        Livewire::test(ListOrders::class)
            ->callAction('exportLogisticsTemplate')
            ->assertNotified(__('admin.order.actions.export_too_many_rows'))
            ->assertNoFileDownloaded();
    }

    #[TestWith(['merchant', false])]
    #[TestWith(['manager', false])]
    #[TestWith(['super_admin', false])]
    #[TestWith(['manager', true])]
    public function test_downloaded_payment_method_column_follows_the_account_type_and_uses_the_name(string $accountType, bool $archived): void
    {
        $this->freezeTime();
        $actor = User::factory()->create([
            'merchant_id' => $accountType === 'merchant' ? $this->merchant->id : null,
            'is_super_admin' => $accountType === 'super_admin', 'status' => true,
        ]);
        $actor->givePermissionTo([Permissions::ORDERS_VIEW, Permissions::LOGISTICS_IMPORTS_MANAGE]);
        $this->merchant->update(['owner_id' => $actor->id]);
        $method = $this->makePaymentMethod('Internal_Channel_2026');
        $method->update(['method_name' => 'Private channel name', 'display_name' => 'Merchant display label']);
        $this->makeOrder('SSC-ROLE-EXPORT', 'M-ROLE-EXPORT', [
            'payment_method_id' => $method->id, 'payment_method' => $method->method_code,
            'amount' => '100.50', 'converted_amount' => '109.25',
        ]);
        if ($archived) {
            $method->delete();
        }
        $this->actingAs($actor);
        Filament::setCurrentPanel($accountType === 'merchant' ? 'merchant' : 'admin');

        $page = Livewire::test(ListOrders::class)->callAction('exportLogisticsTemplate')
            ->assertFileDownloaded('logistics_template_'.now()->format('Ymd_His').'.xlsx');

        $contents = base64_decode($page->effects['download']['content'], true);
        $this->assertIsString($contents);
        $rows = $this->spreadsheetRows($contents);
        $this->assertNotContains(null, $rows[0]);
        $data = array_combine($rows[0], $rows[2]);
        $this->assertSame('SSC-ROLE-EXPORT', $data['order_no']);
        $this->assertSame(100.5, $data['amount']);
        $this->assertSame(109.25, $data['converted_amount']);
        $this->assertNotContains('Internal_Channel_2026', $rows[2]);
        $this->assertNotContains('Merchant display label', $rows[2]);

        if ($accountType === 'merchant') {
            $this->assertNotContains('payment_method_name', $rows[0]);
            $this->assertNotContains('Private channel name', $rows[2]);
        } else {
            $this->assertSame('Private channel name', $data['payment_method_name']);
        }
    }

    public function test_export_without_an_explicit_actor_omits_payment_method_even_in_an_admin_session(): void
    {
        $method = $this->makePaymentMethod('private_route');
        $method->update(['method_name' => 'Private channel name']);
        $this->makeOrder('SSC-PRIVATE', 'M-PRIVATE', ['payment_method_id' => $method->id, 'payment_method' => $method->method_code]);

        $rows = $this->spreadsheetRows(app(LogisticsImportService::class)->generateTemplate(null, Order::query()));

        $this->assertNotContains('payment_method_name', $rows[0]);
        $this->assertNotContains('Private channel name', $rows[2]);
        $this->assertNotContains('private_route', $rows[2]);
    }

    #[TestWith(['merchant'])]
    #[TestWith(['disabled'])]
    #[TestWith(['permission_revoked'])]
    public function test_export_rechecks_current_account_access_before_including_payment_method(string $change): void
    {
        $actor = User::factory()->create(['merchant_id' => null, 'is_super_admin' => false, 'status' => true]);
        $actor->givePermissionTo(Permissions::LOGISTICS_IMPORTS_MANAGE);
        $this->makeOrder('SSC-CURRENT-ROLE', 'M-CURRENT-ROLE');
        match ($change) {
            'merchant' => User::query()->whereKey($actor)->update(['merchant_id' => $this->merchant->id]),
            'disabled' => User::query()->whereKey($actor)->update(['status' => false]),
            'permission_revoked' => $actor->revokePermissionTo(Permissions::LOGISTICS_IMPORTS_MANAGE),
        };

        $rows = $this->spreadsheetRows(app(LogisticsImportService::class)->generateTemplate(null, Order::query(), $actor));

        $this->assertNotContains('payment_method_name', $rows[0]);
    }

    public function test_platform_export_does_not_replace_a_missing_payment_method_name_with_the_identifier(): void
    {
        $this->makeOrder('SSC-LEGACY-EXPORT', 'M-LEGACY-EXPORT', ['payment_method' => 'Missing_Channel_2026']);

        $rows = $this->spreadsheetRows(app(LogisticsImportService::class)->generateTemplate(null, Order::query(), auth()->user()));

        $this->assertContains('payment_method_name', $rows[0]);
        $data = array_combine($rows[0], $rows[2]);
        $this->assertEmpty($data['payment_method_name']);
        $this->assertNotContains('Missing_Channel_2026', $rows[2]);
    }

    public function test_export_preserves_filters_and_merchant_permissions(): void
    {
        $otherMerchant = Merchant::create(['name' => 'Other Merchant', 'contact_person' => 'Other', 'contact_phone' => '123456', 'contact_email' => 'other@example.com']);
        $this->makeOrder('SSC-OWN', 'M-OWN', ['status' => 'paid']);
        $this->makeOrder('SSC-PENDING', 'M-PENDING', ['status' => 'pending']);
        $this->makeOrder('SSC-OTHER', 'M-OTHER', ['merchant_id' => $otherMerchant->id, 'status' => 'paid']);

        $service = app(LogisticsImportService::class);
        $page = Livewire::test(ListOrders::class)->filterTable('status', ['paid']);
        $rows = $this->spreadsheetRows($service->generateTemplate(null, $page->instance()->getFilteredTableQuery()));
        $this->assertSame(['SSC-OWN', 'SSC-OTHER'], array_column(array_slice($rows, 2), 4));

        $merchantUser = User::create([
            'name' => 'Merchant User', 'email' => 'export@example.com',
            'password' => bcrypt('secret'), 'merchant_id' => $this->merchant->id,
        ]);
        $this->actingAs($merchantUser);
        $rows = $this->spreadsheetRows($service->generateTemplate(null, Order::query()->where('status', 'paid')));
        $this->assertSame(['SSC-OWN'], array_column(array_slice($rows, 2), 4));

        // 显式传入其他商户也不能绕过登录用户的租户范围。
        $rows = $this->spreadsheetRows($service->generateTemplate($otherMerchant->id, Order::query()));
        $this->assertSame([], array_slice($rows, 2));

        $manager = User::create([
            'name' => 'Manager', 'email' => 'manager-export@example.com',
            'password' => bcrypt('secret'),
        ]);
        $this->merchant->update(['owner_id' => $manager->id]);
        $this->actingAs($manager);
        $rows = $this->spreadsheetRows($service->generateTemplate(null, Order::query()->where('status', 'paid')));
        $this->assertSame(['SSC-OWN'], array_column(array_slice($rows, 2), 4));
    }

    /**
     * 全局搜索框要能同时命中 应用名称 / app_id / 订单号 / 商户订单号 / 三方交易号。
     * 关联列（application.name）的 searchable() 字段名写法很容易写错——写成带表名的
     * 'applications.app_id' 会被 Filament 当成 JSON 路径，MySQL 上直接报
     * Unknown column 'applications'（sqlite 不报错，所以这里连搜出来的行也一起断言）。
     */
    public function test_global_search_matches_application_name_and_app_id(): void
    {
        // 名称用单个词：Filament 的全局搜索会按空格拆词再 AND，多词名称容易
        // 被其他列（比如商户名"Test Merchant"里的 Test）顺带命中，断言就不准了。
        $alpha = $this->makeApplication('Alphaco');
        $beta = $this->makeApplication('Betaco');

        $target = $this->makeOrder('SSC-1', 'M-1', ['application_id' => $alpha->id]);
        $other = $this->makeOrder('SSC-2', 'M-2', ['application_id' => $beta->id]);

        foreach ([$alpha->name, $alpha->app_id] as $term) {
            Livewire::test(ListOrders::class)
                ->searchTable($term)
                ->assertCanSeeTableRecords([$target])
                ->assertCanNotSeeTableRecords([$other]);
        }
    }

    private function makeApplication(string $name): Application
    {
        return Application::createWithCredentials([
            'merchant_id' => $this->merchant->id,
            'name' => $name,
            'website' => 'https://'.strtolower($name).'.example.com',
        ]);
    }

    public function test_global_search_matches_order_numbers(): void
    {
        $target = $this->makeOrder('SSC-1', 'M-1', ['transaction_id' => 'TXN-9']);
        $other = $this->makeOrder('SSC-2', 'M-2');

        foreach (['SSC-1', 'M-1', 'TXN-9'] as $term) {
            Livewire::test(ListOrders::class)
                ->searchTable($term)
                ->assertCanSeeTableRecords([$target])
                ->assertCanNotSeeTableRecords([$other]);
        }
    }

    public function test_application_column_shows_name_without_app_id(): void
    {
        $order = $this->makeOrder('SSC-1', 'M-1');

        // 只断言列本身的呈现值：app_id 仍会出现在“应用”筛选下拉的选项里
        // （平台侧用来区分不同商户的同名应用），那是筛选项不是列。
        Livewire::test(ListOrders::class)
            ->assertTableColumnFormattedStateSet('application.name', $this->application->name, $order);
    }

    public function test_order_list_shows_net_settlement_after_exchange_surcharge_and_payment_fees(): void
    {
        $this->app->setLocale('en');
        $order = $this->makeOrder('SSC-SETTLED', 'M-SETTLED', [
            'currency' => 'EUR',
            'original_exchange_rate' => '1.100000',
            'exchange_rate' => '1.078000',
            'surcharge_percent' => '-2.0000',
            'surcharge_amount' => '-0.022000',
            'surcharge_fee' => '-2.20',
            'converted_amount' => '107.80',
            'fee_percent_amount' => '3.30',
            'fee_fixed_amount' => '0.30',
            'settlement_amount' => '104.20',
        ]);

        Livewire::test(ListOrders::class)
            ->assertSuccessful()
            ->assertSee('Net Credit')
            ->assertCanRenderTableColumn('settlement_amount')
            ->assertTableColumnFormattedStateSet('settlement_amount', '104.20 USD', $order)
            ->assertTableColumnDoesNotExist('converted_amount');
    }

    public function test_secondary_columns_can_be_restored_to_the_compact_order_list(): void
    {
        $order = $this->makeOrder('SSC-DEFAULT-COLUMNS', 'M-DEFAULT-COLUMNS', [
            'transaction_id' => 'TX-OPTIONAL', 'customer_email' => 'optional@example.test',
        ]);

        Livewire::test(ListOrders::class)
            ->assertCanSeeTableRecords([$order])
            ->assertSeeHtmlInOrder([
                'data-copy-value="SSC-DEFAULT-COLUMNS"',
                'data-copy-value="M-DEFAULT-COLUMNS"',
                'data-copy-value="TX-OPTIONAL"',
            ])
            ->assertSeeHtml('copy($el.dataset.copyValue)')
            ->assertCanNotRenderTableColumn('transaction_id')
            ->assertCanRenderTableColumn('customer_email')
            ->assertSee('optional@example.test')
            ->searchTable('TX-OPTIONAL')
            ->assertCanSeeTableRecords([$order])
            ->toggleAllTableColumns()
            ->assertCanRenderTableColumn('transaction_id');
    }

    public function test_order_numbers_over_32_characters_show_both_ends_and_copy_the_full_values(): void
    {
        $this->app->setLocale('zh_CN');
        $systemNumber = str_repeat('12345678', 4);
        $merchantNumber = '商户编号甲乙丙丁戊己'.str_repeat('中', 11).'尾号0123456789';
        $hash = '0x12345678'.str_repeat('a', 44).'fedcba987654';
        $order = $this->makeOrder($systemNumber, $merchantNumber, ['transaction_id' => $hash]);

        $html = Livewire::test(ListOrders::class)->assertCanSeeTableRecords([$order])->html();
        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8" ?>'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        $references = [];
        foreach ($xpath->query('//button[@data-copy-value]') as $button) {
            $references[$button->getAttribute('data-copy-value')] = $xpath->evaluate('normalize-space(.)', $button);
        }

        $this->assertSame([
            $systemNumber => '系统 '.$systemNumber,
            $merchantNumber => '商户 商户编号甲乙丙丁戊己…尾号0123456789',
            $hash => '渠道 0x12345678…fedcba987654',
        ], $references);
    }

    public function test_order_number_cell_omits_empty_third_party_transaction_id(): void
    {
        $order = $this->makeOrder('SSC-WITHOUT-TRANSACTION', 'M-WITHOUT-TRANSACTION', ['transaction_id' => null]);

        Livewire::test(ListOrders::class)
            ->assertCanSeeTableRecords([$order])
            ->assertSeeHtmlInOrder(['SSC-WITHOUT-TRANSACTION', 'M-WITHOUT-TRANSACTION'])
            ->assertDontSeeHtml('title="'.e(__('admin.order.columns.transaction_id')).'"');
    }

    public function test_order_summary_is_collapsed_by_default_and_uses_the_current_search_when_opened(): void
    {
        $this->makeOrder('SSC-SUMMARY-USD', 'M-SUMMARY-USD', ['amount' => '10.00', 'currency' => 'USD']);
        $this->makeOrder('SSC-SUMMARY-EUR', 'M-SUMMARY-EUR', ['amount' => '23.00', 'currency' => 'EUR']);
        Filament::bootCurrentPanel();

        $page = Livewire::test(ListOrders::class);
        $filtersId = 'table-filters-'.$page->instance()->getId();

        $page->assertSet('showOrderSummary', false)
            ->assertSeeHtmlInOrder([
                'class="fi-ta-header-toolbar"',
                e(__('admin.order.stats.heading')),
                'aria-controls="order-list-summary"',
                'aria-controls="'.$filtersId.'"',
                e(__('admin.order.actions.display_columns')),
                'id="'.$filtersId.'"',
                e(__('filament-tables::table.filters.actions.reset.label')),
                'id="order-list-summary"',
            ])
            ->assertSeeHtml('x-on:click="areFiltersOpen = !areFiltersOpen"')
            ->assertSeeHtml('x-show="areFiltersOpen"')
            ->assertDontSeeHtml('fi-ta-filters-modal')
            ->assertDontSee(__('admin.order.stats.summary_scope'))
            ->searchTable('SSC-SUMMARY-EUR')
            ->call('toggleOrderSummary')
            ->assertSee(__('admin.order.stats.summary_scope'))
            ->assertSeeHtml('<div class="fi-ta-order-currency-stats')
            ->assertDontSeeHtml('&lt;div class=&quot;fi-ta-order-currency-stats')
            ->assertSee('23.00 EUR')
            ->assertDontSee('10.00 USD')
            ->searchTable('SSC-SUMMARY-USD')
            ->assertSee('10.00 USD')
            ->assertDontSee('23.00 EUR')
            ->call('toggleOrderSummary')
            ->assertDontSee(__('admin.order.stats.summary_scope'));
    }

    public function test_merchant_can_sort_orders_by_original_amount_net_settlement_and_creation_time(): void
    {
        $higherNet = $this->makeOrder('SSC-HIGH-NET', 'M-HIGH-NET', [
            'amount' => '120.00', 'converted_amount' => '100.00', 'settlement_amount' => '96.70',
        ]);
        $lowerNet = $this->makeOrder('SSC-LOW-NET', 'M-LOW-NET', [
            'amount' => '80.00', 'converted_amount' => '110.00', 'settlement_amount' => '90.00',
        ]);
        $crypto = $this->makeOrder('SSC-CRYPTO-NET', 'M-CRYPTO-NET', [
            'amount' => '200.00', 'payment_type' => 'crypto', 'settlement_amount' => '0.00',
        ]);
        $higherNet->forceFill(['created_at' => now()->subDays(2)])->save();
        $lowerNet->forceFill(['created_at' => now()->subDay()])->save();
        $merchantUser = User::factory()->create(['merchant_id' => $this->merchant->id]);
        $merchantUser->givePermissionTo(Permissions::ORDERS_VIEW);
        $this->actingAs($merchantUser);
        Filament::setCurrentPanel('merchant');

        Livewire::test(ListOrders::class)
            ->assertSuccessful()
            ->assertCanRenderTableColumn('settlement_amount')
            ->sortTable('settlement_amount')
            ->assertCanSeeTableRecords([$lowerNet, $higherNet, $crypto], inOrder: true)
            ->sortTable('settlement_amount', 'desc')
            ->assertCanSeeTableRecords([$higherNet, $lowerNet, $crypto], inOrder: true)
            ->sortTable('amount', 'asc')
            ->assertCanSeeTableRecords([$lowerNet, $higherNet, $crypto], inOrder: true)
            ->sortTable('amount', 'desc')
            ->assertCanSeeTableRecords([$crypto, $higherNet, $lowerNet], inOrder: true)
            ->sortTable('created_at', 'asc')
            ->assertCanSeeTableRecords([$higherNet, $lowerNet, $crypto], inOrder: true)
            ->sortTable('created_at', 'desc')
            ->assertCanSeeTableRecords([$crypto, $lowerNet, $higherNet], inOrder: true);
    }

    public function test_missing_settlement_snapshot_is_not_shown_as_zero_or_converted_amount(): void
    {
        $this->app->setLocale('en');
        $missing = $this->makeOrder('SSC-MISSING-NET', 'M-MISSING-NET', [
            'converted_amount' => '107.80', 'settlement_amount' => null,
        ]);
        $zero = $this->makeOrder('SSC-ZERO-NET', 'M-ZERO-NET', ['settlement_amount' => '0.00']);

        $page = Livewire::test(ListOrders::class)
            ->assertSuccessful()
            ->assertTableColumnStateSet('settlement_amount', null, $missing)
            ->assertTableColumnFormattedStateSet('settlement_amount', '0.00 USD', $zero);

        $this->assertSame(__('admin.order.placeholders.none'), $page->instance()->getTable()->getColumn('settlement_amount')->getPlaceholder());
    }

    #[TestWith([ManageCombinedOrders::class])]
    #[TestWith([ListOrderDisputeEvents::class])]
    #[TestWith([ListOrders::class])]
    #[TestWith([ManageRefundOrders::class])]
    #[TestWith([ManageChargebackOrders::class])]
    public function test_super_admin_sees_agent_before_merchant_across_order_lists(string $pageClass): void
    {
        $this->actingAs(auth()->user()->refresh());
        Filament::bootCurrentPanel();
        $page = Livewire::test($pageClass)->assertOk()->assertTableColumnVisible('merchant.owner.name');
        $this->assertSame(['merchant.owner.name', 'merchant.name'], array_slice(array_keys($page->instance()->getTable()->getColumns()), 0, 2));

        $filtersId = 'table-filters-'.$page->instance()->getId();
        $page->assertSeeHtmlInOrder([
            'class="fi-ta-header-toolbar"',
            'aria-controls="'.$filtersId.'"',
            e(__('admin.order.actions.display_columns')),
            'id="'.$filtersId.'"',
            e(__('filament-tables::table.filters.actions.reset.label')),
        ])
            ->assertSeeHtml('x-on:click="areFiltersOpen = !areFiltersOpen"')
            ->assertSeeHtml('x-show="areFiltersOpen"')
            ->assertDontSeeHtml('fi-ta-filters-modal')
            ->assertDontSeeHtml('fi-ta-filters-dropdown');

        $headerFilters = match ($pageClass) {
            ManageCombinedOrders::class => ['agent_id', 'merchant_id', 'application_id', 'status'],
            ListOrderDisputeEvents::class => ['agent_id', 'merchant_id', 'status', 'payment_method'],
            default => ['agent_id', 'merchant_id', 'application_id', 'status', 'payment_method'],
        };

        foreach ($headerFilters as $filterName) {
            $page->assertSeeHtml('data-order-header-filter="'.$filterName.'"');
            $this->assertTrue($page->instance()->getTable()->getFilter($filterName)->isMultiple());
        }

        $optionalColumn = match ($pageClass) {
            ManageCombinedOrders::class, ListOrders::class => 'application.name',
            ListOrderDisputeEvents::class => 'due_at',
            default => 'transaction_id',
        };

        $this->assertFalse($page->instance()->isTableColumnToggledHidden($optionalColumn));
        $page->toggleAllTableColumns(false);
        $this->assertTrue($page->instance()->isTableColumnToggledHidden($optionalColumn));
        $page->call('resetTableColumnManager');
        $this->assertFalse($page->instance()->isTableColumnToggledHidden($optionalColumn));

        $manager = User::factory()->create(['merchant_id' => null, 'is_super_admin' => false, 'status' => true]);
        $this->merchant->update(['owner_id' => $manager->id]);
        $manager->givePermissionTo([Permissions::ORDERS_VIEW, Permissions::COMBINED_ORDERS_VIEW, Permissions::ORDER_DISPUTES_VIEW]);
        $this->actingAs($manager);

        $managerPage = Livewire::test($pageClass)->assertTableColumnHidden('merchant.owner.name');

        if ($pageClass === ListOrderDisputeEvents::class) {
            $managerPage->assertTableColumnHidden('merchant.name');
        } else {
            $managerPage->assertTableColumnVisible('merchant.name');
        }

        $managerPage->call('applyOrderHeaderFilter', 'agent_id', 'platform')->assertForbidden();
    }

    public function test_order_header_filter_toggles_multiple_options_and_preserves_other_filter_drafts(): void
    {
        $paid = $this->makeOrder('HEADER-PAID', 'M-HEADER-PAID', ['status' => 'paid']);
        $pending = $this->makeOrder('HEADER-PENDING', 'M-HEADER-PENDING', ['status' => 'pending']);
        $failed = $this->makeOrder('HEADER-FAILED', 'M-HEADER-FAILED', ['status' => 'failed']);
        Filament::bootCurrentPanel();

        Livewire::test(ListOrders::class)
            ->assertSeeHtml('data-order-header-filter="status"')
            ->assertSeeHtml('wire:click="applyOrderHeaderFilter(&#039;status&#039;, &#039;paid&#039;)"')
            ->assertCanSeeTableRecords([$paid, $pending, $failed])
            ->set('tableDeferredFilters.order_no.order_no', 'draft')
            ->call('applyOrderHeaderFilter', 'status', 'paid')
            ->assertSet('tableFilters.status.values', ['paid'])
            ->assertSet('tableDeferredFilters.order_no.order_no', 'draft')
            ->assertCanSeeTableRecords([$paid])
            ->assertCanNotSeeTableRecords([$pending, $failed])
            ->call('applyOrderHeaderFilter', 'status', 'pending')
            ->assertSet('tableFilters.status.values', ['paid', 'pending'])
            ->assertSet('tableDeferredFilters.status.values', ['paid', 'pending'])
            ->assertCanSeeTableRecords([$paid, $pending])
            ->assertCanNotSeeTableRecords([$failed])
            ->call('applyOrderHeaderFilter', 'status', 'paid')
            ->assertSet('tableFilters.status.values', ['pending'])
            ->assertCanSeeTableRecords([$pending])
            ->assertCanNotSeeTableRecords([$paid, $failed])
            ->call('applyOrderHeaderFilter', 'status', '')
            ->assertSet('tableFilters.status.values', [])
            ->assertSet('tableDeferredFilters.order_no.order_no', 'draft')
            ->assertCanSeeTableRecords([$paid, $pending, $failed])
            ->call('applyOrderHeaderFilter', 'status', 'unknown')
            ->assertStatus(422);
    }

    public function test_agent_and_merchant_filters_are_last_and_limited_to_platform_staff(): void
    {
        $agent = User::factory()->create(['name' => 'Agent One', 'merchant_id' => null, 'is_super_admin' => false]);
        $otherAgent = User::factory()->create(['name' => 'Agent Two', 'merchant_id' => null, 'is_super_admin' => false]);
        $agentMerchant = Merchant::create([
            'name' => 'Agent Shop', 'owner_id' => $agent->id,
            'contact_person' => 'Agent', 'contact_phone' => '123456', 'contact_email' => 'agent@example.com',
        ]);
        $otherMerchant = Merchant::create([
            'name' => 'Other Shop', 'owner_id' => $otherAgent->id,
            'contact_person' => 'Other', 'contact_phone' => '123456', 'contact_email' => 'other-agent@example.com',
        ]);
        $platformOrder = $this->makeOrder('SSC-PLATFORM', 'M-PLATFORM');
        $agentOrder = $this->makeOrder('SSC-AGENT', 'M-AGENT', ['merchant_id' => $agentMerchant->id]);
        $otherOrder = $this->makeOrder('SSC-OTHER-AGENT', 'M-OTHER-AGENT', ['merchant_id' => $otherMerchant->id]);

        $page = Livewire::test(ListOrders::class)
            ->assertTableFilterVisible('agent_id')
            ->assertTableFilterVisible('merchant_id')
            ->assertCanRenderTableColumn('merchant.owner.name')
            ->assertTableColumnStateSet('merchant.owner.name', 'Agent One', $agentOrder)
            ->assertTableColumnStateSet('merchant.owner.name', null, $platformOrder)
            ->assertSee(__('admin.merchant.placeholders.owner_platform'));
        $this->assertSame(['merchant.owner.name', 'merchant.name'], array_slice(array_keys($page->instance()->getTable()->getColumns()), 0, 2));
        $names = array_map(
            fn ($filter) => $filter->getName(),
            array_values($page->instance()->getTable()->getFilters()),
        );
        $this->assertSame(['agent_id', 'merchant_id'], array_slice($names, -2));
        $this->assertSame('Agent One', $page->instance()->getTable()->getFilter('agent_id')->getOptions()[$agent->id]);
        $this->assertSame(
            __('admin.merchant.placeholders.owner_platform'),
            $page->instance()->getTable()->getFilter('agent_id')->getOptions()['platform'],
        );

        $page->filterTable('agent_id', [$agent->id])
            ->assertCanSeeTableRecords([$agentOrder])
            ->assertCanNotSeeTableRecords([$platformOrder, $otherOrder])
            ->call('applyOrderHeaderFilter', 'agent_id', 'platform')
            ->assertCanSeeTableRecords([$platformOrder, $agentOrder])
            ->assertCanNotSeeTableRecords([$otherOrder])
            ->call('applyOrderHeaderFilter', 'agent_id', (string) $agent->id)
            ->assertCanSeeTableRecords([$platformOrder])
            ->assertCanNotSeeTableRecords([$agentOrder, $otherOrder])
            ->removeTableFilter('agent_id')
            ->filterTable('merchant_id', [$otherMerchant->id])
            ->assertCanSeeTableRecords([$otherOrder])
            ->assertCanNotSeeTableRecords([$platformOrder, $agentOrder]);

        $agent->givePermissionTo(Permissions::ORDERS_VIEW);
        $this->actingAs($agent);
        Filament::setCurrentPanel('admin');
        $managerPage = Livewire::test(ListOrders::class)->assertTableFilterVisible('agent_id')->assertTableColumnHidden('merchant.owner.name');
        $this->assertSame(
            [$agent->id => 'Agent One'],
            $managerPage->instance()->getTable()->getFilter('agent_id')->getOptions(),
        );
        $this->assertSame(
            [$agentMerchant->id => 'Agent Shop'],
            $managerPage->instance()->getTable()->getFilter('merchant_id')->getOptions(),
        );
        $managerPage->filterTable('agent_id', [$otherAgent->id])->assertCanNotSeeTableRecords([$agentOrder, $otherOrder, $platformOrder]);

        $merchantUser = User::factory()->create(['merchant_id' => $this->merchant->id]);
        $merchantUser->givePermissionTo(Permissions::ORDERS_VIEW);
        $this->actingAs($merchantUser);
        Filament::setCurrentPanel('merchant');

        Livewire::test(ListOrders::class)
            ->assertTableFilterHidden('agent_id')
            ->assertTableFilterHidden('merchant_id')
            ->assertTableColumnHidden('merchant.owner.name');
    }
}
