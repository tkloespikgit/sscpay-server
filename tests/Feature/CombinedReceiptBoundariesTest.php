<?php

namespace Tests\Feature;

use App\Filament\Resources\CustomerServiceOrderResource\Pages\ListCustomerServiceOrders;
use App\Filament\Resources\OrderResource;
use App\Filament\Resources\OrderResource\Pages\ListOrders;
use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Jobs\SyncMerchantShipmentJob;
use App\Jobs\SyncOrderTrackingJob;
use App\Models\CombinedReceipt;
use App\Models\MerchantBalanceTransaction;
use App\Models\Order;
use App\Models\OrderDailyStat;
use App\Models\OrderShipmentSync;
use App\Models\User;
use App\Services\DashboardService;
use App\Services\OrderEventSyncService;
use App\Services\OrderShippingService;
use App\Services\OrderStatsAggregator;
use App\Services\OrderSurchargeRecalculationService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\CreatesCombinedPayments;
use Tests\TestCase;

class CombinedReceiptBoundariesTest extends TestCase
{
    use CreatesCombinedPayments;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setupCombinedPayments();
    }

    public function test_receipt_can_ship_and_notify_the_merchant_without_sending_tracking_to_a_gateway(): void
    {
        $this->application->update(['is_shipment_sync_enabled' => true, 'shipment_sync_url' => 'https://shop.example.com/shipping']);
        $order = $this->receipt();

        $shipping = app(OrderShippingService::class)->record($order, OrderShippingService::API_OPERATOR_ID, [
            'logistics_company' => 'ups', 'tracking_number' => '1Z-123',
        ]);

        $this->assertSame('shipped', $order->refresh()->status);
        $this->assertSame('1Z-123', $order->shipping->tracking_number);
        $sync = OrderShipmentSync::sole();
        $this->assertSame($order->combinedOrder->merchant_order_no, $sync->payload['merchant_order_no']);
        $this->assertSame($order->merchant_order_no, $sync->payload['child_merchant_order_no']);
        Queue::assertPushed(SyncMerchantShipmentJob::class);
        Queue::assertNotPushed(SyncOrderTrackingJob::class);
        app()->call([new SyncOrderTrackingJob($shipping->id), 'handle']);
        $this->assertNull($shipping->refresh()->sync_message);
        Http::assertNothingSent();
    }

    public function test_receipt_remains_visible_without_gateway_or_after_sale_actions(): void
    {
        $order = $this->receipt();
        $this->actingAs(User::factory()->create(['is_super_admin' => true]));
        Filament::setCurrentPanel('admin');

        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertSee(__('combined.receipt.sources.order'))
            ->assertActionHidden('queryOrderStatus')
            ->assertActionHidden('syncOrderEvents')
            ->assertActionHidden('refund')
            ->assertActionDoesNotExist(TestAction::make('resolveGatewayRefund')->schemaComponent('outstandingGatewayRefunds', 'infolist'))
            ->assertActionHidden('chargeback')
            ->assertActionHidden('openDisputeEvent');

        Livewire::test(ListCustomerServiceOrders::class)
            ->set('tableDeferredFilters.order_no.order_no', $order->order_no)
            ->call('searchOrders')
            ->assertCanSeeTableRecords([$order])
            ->assertActionHidden(TestAction::make('queryOrderStatus')->table($order));
    }

    public function test_gateway_refunds_cannot_be_attached_to_a_manual_receipt(): void
    {
        $order = $this->receipt();

        try {
            $this->receiveRefund($order, '10.00');
            $this->fail('Expected the gateway to reject a manual receipt.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('s_order_id', $e->errors());
        }

        $this->assertDatabaseCount('gateway_refunds', 0);
        $this->assertDatabaseCount('merchant_balance_transactions', 0);
    }

    public function test_refund_on_superseded_attempt_is_retained_for_review_without_payment_retries(): void
    {
        $order = $this->receipt('merchant');
        $method = $this->combinedMethod();
        $failed = $this->makeOrder('ORIGINAL', $order->combinedOrder->merchant_order_no.'-S001', [
            'combined_order_id' => $order->combined_order_id, 'combined_sequence' => 1,
            'payment_method' => $method->method_code, 'payment_method_id' => $method->id, 'status' => 'failed',
        ]);
        CombinedReceipt::create([
            'merchant_id' => $order->merchant_id, 'combined_order_id' => $order->combined_order_id,
            'order_id' => $order->id, 'original_order_id' => $failed->id, 'operator_id' => User::factory()->create()->id,
            'source' => 'merchant', 'reference' => 'transfer-100', 'currency' => $order->currency,
            'amount' => $order->amount, 'converted_amount' => $order->converted_amount, 'reason' => 'Paid separately',
        ]);

        $refund = $this->receiveRefund($failed, '100.00');

        $this->assertSame('review', $refund->status);
        $this->assertSame('superseded_by_receipt', $refund->last_error);
        $this->assertNull($refund->next_attempt_at);
        $this->assertDatabaseCount('merchant_balance_transactions', 0);
    }

    public function test_only_the_real_payment_is_included_in_payment_totals_and_gateway_event_sync(): void
    {
        $this->freezeTime();
        $this->actingAs(User::factory()->create(['is_super_admin' => true]));
        Filament::setCurrentPanel('admin');
        $payment = $this->makeOrder('REAL', 'REAL-M', ['status' => 'paid', 'paid_at' => now()]);
        $receipt = $this->receipt();

        app(OrderStatsAggregator::class)->aggregateDate(now());

        $stats = OrderDailyStat::sole();
        $this->assertSame(1, $stats->created_orders);
        $this->assertSame(1, $stats->paid_orders);
        $this->assertSame('100.00', $stats->paid_amount);
        $details = app(DashboardService::class)->orderDetails([], 'paid', null, 1);
        $this->assertSame([$payment->id], $details->pluck('id')->all());
        $list = Livewire::test(ListOrders::class)->assertCanSeeTableRecords([$receipt, $payment])
            ->assertActionHidden(TestAction::make('queryOrderStatus')->table($receipt));
        $rows = OrderResource::currencyStats($list->instance());
        $this->assertSame(1, (int) $rows->sum('paid_orders_count'));
        $this->assertSame(1, app(OrderEventSyncService::class)->sync()['orders_checked']);
        Http::assertNothingSent();
    }

    public function test_recalculation_preserves_the_parent_rate_and_statement_amount(): void
    {
        $order = $this->receipt('platform');
        $order->update([
            'currency' => 'EUR', 'converted_currency' => 'USD',
            'original_exchange_rate' => '1.10', 'fee_percent_amount' => '0.00',
            'fee_fixed_amount' => '2.00', 'settlement_amount' => '98.00',
        ]);
        MerchantBalanceTransaction::create([
            'merchant_id' => $order->merchant_id, 'order_id' => $order->id,
            'type' => MerchantBalanceTransaction::TYPE_ORDER_PAID,
            'amount' => '98.00', 'balance_before' => '0.00', 'balance_after' => '98.00',
            'idempotency_key' => 'order_paid:'.$order->id,
        ]);
        $path = sys_get_temp_dir().'/receipt-'.Str::uuid().'.json';
        try {
            $report = app(OrderSurchargeRecalculationService::class)->run($order->merchant_id, true, null, null, true, $path);
            $this->assertSame(1, $report['summary']['skipped']);
            $this->assertSame('100.00', $order->refresh()->converted_amount);
            $this->assertSame('98.00', $order->settlement_amount);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    private function receipt(string $source = 'order'): Order
    {
        $parent = $this->combinedParent([
            'status' => 'paid', 'paid_at' => now(), 'paid_amount' => '4000.00', 'paid_converted_amount' => '4000.00',
            'remaining_amount' => '0.00', 'remaining_converted_amount' => '0.00',
        ]);

        return $this->makeOrder('TAIL', $parent->merchant_order_no.'-S002', [
            'source' => Order::SOURCE_COMBINED_RECEIPT, 'combined_order_id' => $parent->id,
            'combined_sequence' => 2, 'payment_method' => 'manual_'.$source, 'settlement_amount' => '0.00',
            'status' => 'paid', 'paid_at' => now(),
        ]);
    }
}
