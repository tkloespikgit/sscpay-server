<?php

namespace Tests\Feature;

use App\Events\OrderStatusChanged;
use App\Jobs\NotifyAdConversionJob;
use App\Jobs\SendOrderNotificationJob;
use App\Models\Merchant;
use App\Models\MerchantBalanceTransaction;
use App\Models\Order;
use App\Models\OrderDisputeEvent;
use App\Models\OrderShipping;
use App\Models\User;
use App\Services\BalanceService;
use App\Services\OrderPaymentStatusService;
use App\Services\PaymentGateway\Exceptions\PaymentGatewayException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesTestOrders;
use Tests\TestCase;

class OrderPaymentStatusQueryTest extends TestCase
{
    use CreatesTestOrders;
    use RefreshDatabase;

    private const QUERY_URL = 'https://shop.example.com/wp-json/payment-plugin/v1/order-query';

    #[DataProvider('unpaidStatuses')]
    public function test_queried_paid_overrides_unpaid_status_and_credits_and_notifies_only_once(string $status): void
    {
        $this->freezeTime();
        $order = $this->queryableOrder($status);
        Event::fake([OrderStatusChanged::class]);
        Bus::fake([SendOrderNotificationJob::class, NotifyAdConversionJob::class]);
        $this->fakeQuery('paid');

        $service = app(OrderPaymentStatusService::class);
        $result = $service->queryAndApply($order);

        $this->assertSame([
            'queried_status' => 'paid',
            'mapped_status' => 'paid',
            'old_status' => $status,
            'new_status' => 'paid',
            'changed' => true,
        ], $result);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'paid']);
        $this->assertSame('2026-10-17T03:45:00+00:00', $order->refresh()->paid_at->utc()->toIso8601String());
        $this->assertSame('txn-queried-paid', $order->transaction_id);
        $this->assertSame(123, $order->wp_order_id);
        $this->assertSame('121.50', (string) $this->merchant->refresh()->balance);
        $this->assertDatabaseHas('merchant_balance_transactions', [
            'order_id' => $order->id,
            'type' => MerchantBalanceTransaction::TYPE_ORDER_PAID,
            'amount' => '96.50',
            'idempotency_key' => 'order_paid:'.$order->id,
        ]);
        $this->assertDatabaseHas('order_notification_attempts', [
            'order_id' => $order->id,
            'request_payload->status' => 'paid',
        ]);
        $this->assertDatabaseHas('ad_conversion_attempts', ['order_id' => $order->id, 'platform' => 'meta']);
        Event::assertDispatched(OrderStatusChanged::class, fn (OrderStatusChanged $event): bool => $event->order->id === $order->id
            && $event->oldStatus === $status && $event->newStatus === 'paid');

        $repeated = $service->queryAndApply($order);

        $this->assertSame([
            'queried_status' => 'paid',
            'mapped_status' => 'paid',
            'old_status' => 'paid',
            'new_status' => 'paid',
            'changed' => false,
        ], $repeated);
        $this->assertSame('121.50', (string) $this->merchant->refresh()->balance);
        $this->assertDatabaseCount('merchant_balance_transactions', 1);
        $this->assertDatabaseCount('order_notification_attempts', 1);
        $this->assertDatabaseCount('ad_conversion_attempts', 1);
        Bus::assertDispatchedTimes(SendOrderNotificationJob::class, 1);
        Bus::assertDispatchedTimes(NotifyAdConversionJob::class, 1);
        Event::assertDispatchedTimes(OrderStatusChanged::class, 1);
        Http::assertSentCount(2);
    }

    #[DataProvider('previouslyPaidStatuses')]
    public function test_queried_paid_preserves_reversal_facts_without_repeating_payment_side_effects(string $status): void
    {
        $this->freezeTime();
        $order = $this->queryableOrder($status, [
            'paid_at' => '2026-10-16 08:00:00',
            'refunded_amount' => '20.00',
        ]);
        app(BalanceService::class)->creditForPaidOrder($order);
        Event::fake([OrderStatusChanged::class]);
        Bus::fake([SendOrderNotificationJob::class, NotifyAdConversionJob::class]);
        $this->fakeQuery('paid');

        $expected = $status === 'chargeback' ? 'chargeback' : 'partially_refunded';
        $result = app(OrderPaymentStatusService::class)->queryAndApply($order);

        $this->assertSame([
            'queried_status' => 'paid',
            'mapped_status' => 'paid',
            'old_status' => $status,
            'new_status' => $expected,
            'changed' => $expected !== $status,
        ], $result);
        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'status' => $expected,
            'paid_at' => '2026-10-16 08:00:00',
            'refunded_amount' => '20.00',
        ]);
        $this->assertSame('121.50', (string) $this->merchant->refresh()->balance);
        $this->assertDatabaseCount('merchant_balance_transactions', 1);
        $this->assertDatabaseCount('order_notification_attempts', 0);
        $this->assertDatabaseCount('ad_conversion_attempts', 0);
        Bus::assertNotDispatched(SendOrderNotificationJob::class);
        Bus::assertNotDispatched(NotifyAdConversionJob::class);
        if ($expected !== $status) {
            Event::assertDispatched(OrderStatusChanged::class, fn (OrderStatusChanged $event): bool => $event->oldStatus === $status
                && $event->newStatus === $expected);
        } else {
            Event::assertNotDispatched(OrderStatusChanged::class);
        }
        Http::assertSentCount(1);
    }

    #[DataProvider('shipmentRecoveryStatuses')]
    public function test_queried_paid_restores_existing_shipment_without_repeating_payment_side_effects(string $status, ?string $settlementMode): void
    {
        $this->freezeTime();
        $order = $this->queryableOrder('disputing', [
            'paid_at' => '2026-10-16 08:00:00',
            'settlement_mode' => $settlementMode,
            'settlement_days' => 2,
            'reserve_percent' => '0',
            'reserve_days' => 0,
        ]);
        $this->recordShipping($order);
        app(BalanceService::class)->creditForPaidOrder($order);
        $order->update(['status' => $status]);
        Event::fake([OrderStatusChanged::class]);
        Bus::fake([SendOrderNotificationJob::class, NotifyAdConversionJob::class]);
        $this->fakeQuery('paid');

        $service = app(OrderPaymentStatusService::class);
        $result = $service->queryAndApply($order);

        $this->assertSame([
            'queried_status' => 'paid',
            'mapped_status' => 'paid',
            'old_status' => $status,
            'new_status' => 'shipped',
            'changed' => true,
        ], $result);
        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'status' => 'shipped',
            'paid_at' => '2026-10-16 08:00:00',
        ]);
        Event::assertDispatched(OrderStatusChanged::class, fn (OrderStatusChanged $event): bool => $event->order->id === $order->id
            && $event->oldStatus === $status && $event->newStatus === 'shipped');

        $repeated = $service->queryAndApply($order);

        $this->assertSame([
            'queried_status' => 'paid',
            'mapped_status' => 'paid',
            'old_status' => 'shipped',
            'new_status' => 'shipped',
            'changed' => false,
        ], $repeated);
        $this->assertSame('shipped', $order->refresh()->status);
        $this->assertSame('121.50', (string) $this->merchant->refresh()->balance);
        $this->assertDatabaseCount('merchant_balance_transactions', 1);
        $this->assertDatabaseHas('merchant_balance_transactions', [
            'order_id' => $order->id,
            'type' => MerchantBalanceTransaction::TYPE_ORDER_PAID,
            'amount' => '96.50',
            'idempotency_key' => 'order_paid:'.$order->id,
        ]);
        $this->assertDatabaseCount('order_notification_attempts', 0);
        $this->assertDatabaseCount('ad_conversion_attempts', 0);
        Bus::assertNotDispatched(SendOrderNotificationJob::class);
        Bus::assertNotDispatched(NotifyAdConversionJob::class);
        Event::assertDispatchedTimes(OrderStatusChanged::class, 1);
        Http::assertSentCount(2);
    }

    public function test_paid_webhook_restores_existing_shipment_after_a_dispute(): void
    {
        $this->freezeTime();
        $order = $this->queryableOrder('disputing', ['paid_at' => '2026-10-16 08:00:00']);
        $this->recordShipping($order);
        app(BalanceService::class)->creditForPaidOrder($order);
        Event::fake([OrderStatusChanged::class]);
        Bus::fake([SendOrderNotificationJob::class, NotifyAdConversionJob::class]);
        Http::preventStrayRequests();

        $service = app(OrderPaymentStatusService::class);
        $service->handle(['s_order_id' => $order->order_no, 'status' => 'paid', 'updated_at' => now()->toIso8601String()]);
        $service->handle(['s_order_id' => $order->order_no, 'status' => 'paid', 'updated_at' => now()->toIso8601String()]);

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'status' => 'shipped',
            'paid_at' => '2026-10-16 08:00:00',
        ]);
        $this->assertSame('121.50', (string) $this->merchant->refresh()->balance);
        $this->assertDatabaseCount('merchant_balance_transactions', 1);
        $this->assertDatabaseCount('order_notification_attempts', 0);
        $this->assertDatabaseCount('ad_conversion_attempts', 0);
        Bus::assertNotDispatched(SendOrderNotificationJob::class);
        Bus::assertNotDispatched(NotifyAdConversionJob::class);
        Event::assertDispatched(OrderStatusChanged::class, fn (OrderStatusChanged $event): bool => $event->order->id === $order->id
            && $event->oldStatus === 'disputing' && $event->newStatus === 'shipped');
        Event::assertDispatchedTimes(OrderStatusChanged::class, 1);
        Http::assertNothingSent();
    }

    public function test_queried_paid_does_not_restore_a_deleted_shipment(): void
    {
        $this->freezeTime();
        $order = $this->queryableOrder('disputing', ['paid_at' => now()->subDay()]);
        $this->recordShipping($order)->delete();
        Event::fake([OrderStatusChanged::class]);
        Bus::fake([SendOrderNotificationJob::class, NotifyAdConversionJob::class]);
        $this->fakeQuery('paid');

        $result = app(OrderPaymentStatusService::class)->queryAndApply($order);

        $this->assertSame('paid', $result['new_status']);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'paid']);
        Event::assertDispatched(OrderStatusChanged::class, fn (OrderStatusChanged $event): bool => $event->oldStatus === 'disputing'
            && $event->newStatus === 'paid');
    }

    #[DataProvider('settlementModes')]
    public function test_queried_paid_does_not_use_another_merchants_shipment(?string $settlementMode): void
    {
        $this->freezeTime();
        $order = $this->queryableOrder('disputing', [
            'paid_at' => now()->subDay(),
            'settlement_mode' => $settlementMode,
            'settlement_days' => 2,
            'reserve_percent' => '0',
            'reserve_days' => 0,
        ]);
        $otherMerchant = Merchant::create([
            'name' => 'Other Merchant',
            'contact_person' => 'Other Tester',
            'contact_phone' => '654321',
            'contact_email' => 'other-merchant@example.com',
        ]);
        $this->recordShipping($order, ['merchant_id' => $otherMerchant->id]);
        Event::fake([OrderStatusChanged::class]);
        Bus::fake([SendOrderNotificationJob::class, NotifyAdConversionJob::class]);
        $this->fakeQuery('paid');

        $service = app(OrderPaymentStatusService::class);
        $result = $service->queryAndApply($order);

        $this->assertSame('paid', $result['new_status']);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'paid']);
        Event::assertDispatched(OrderStatusChanged::class, fn (OrderStatusChanged $event): bool => $event->oldStatus === 'disputing'
            && $event->newStatus === 'paid');

        $repeated = $service->queryAndApply($order);

        $this->assertSame('paid', $repeated['new_status']);
        $this->assertFalse($repeated['changed']);
        $this->assertSame('paid', $order->refresh()->status);
        Event::assertDispatchedTimes(OrderStatusChanged::class, 1);
        Http::assertSentCount(2);
    }

    #[DataProvider('disputeShipmentStatuses')]
    public function test_queried_paid_preserves_the_processing_dispute_and_frozen_funds(bool $withShipping, string $expectedStatus): void
    {
        $this->freezeTime();
        $order = $this->queryableOrder('paid', ['paid_at' => now()->subDay()]);
        $operator = User::factory()->create(['merchant_id' => $this->merchant->id]);
        $dispute = app(BalanceService::class)->freezeForDisputeEvent($order, $operator, [
            'event_no' => 'CASE-QUERY-PAID',
            'reason' => 'Review remains open',
            'final_action' => OrderDisputeEvent::FINAL_ACTION_REFUND,
            'deadline_value' => 24,
            'deadline_unit' => OrderDisputeEvent::DEADLINE_UNIT_HOURS,
            'deadline_hours' => 24,
        ]);
        $order->refresh();

        if ($withShipping) {
            $this->recordShipping($order);
        }

        Event::fake([OrderStatusChanged::class]);
        Bus::fake([SendOrderNotificationJob::class, NotifyAdConversionJob::class]);
        $this->fakeQuery('paid');

        $service = app(OrderPaymentStatusService::class);
        $service->handle(['s_order_id' => $order->order_no, 'status' => 'paid']);

        $this->assertSame(Order::STATUS_DISPUTE_REVIEW, $order->refresh()->status);
        $this->assertDatabaseHas('order_dispute_events', [
            'id' => $dispute->id,
            'status' => OrderDisputeEvent::STATUS_PROCESSING,
            'closed_at' => null,
        ]);
        $this->assertSame('100.00', (string) $this->merchant->refresh()->frozen_balance);
        Event::assertNotDispatched(OrderStatusChanged::class);

        $result = $service->queryAndApply($order);

        $this->assertSame($expectedStatus, $result['new_status']);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => $expectedStatus]);
        $this->assertDatabaseHas('order_dispute_events', [
            'id' => $dispute->id,
            'status' => OrderDisputeEvent::STATUS_PROCESSING,
            'frozen_amount' => '100.00',
            'closed_at' => null,
        ]);
        $this->assertSame('100.00', (string) $this->merchant->refresh()->frozen_balance);
        $this->assertSame('25.00', (string) $this->merchant->balance);
        // 断言"没有发生资金变动"，而不是"流水表一条都没有"：
        // 冻结操作本身会落一条 dispute_freeze 审计流水（金额 0.00，
        // 记录 frozen_change，不影响余额总额）——那是新账务特性的正常行为。
        // 这里要排除的是入账/退款/拒付这类**真正动钱**的流水。
        $this->assertDatabaseMissing('merchant_balance_transactions', [
            'type' => MerchantBalanceTransaction::TYPE_ORDER_PAID,
        ]);
        $this->assertDatabaseMissing('merchant_balance_transactions', [
            'type' => MerchantBalanceTransaction::TYPE_REFUND,
        ]);
        $this->assertDatabaseMissing('merchant_balance_transactions', [
            'type' => MerchantBalanceTransaction::TYPE_CHARGEBACK,
        ]);
        $this->assertDatabaseHas('merchant_balance_transactions', [
            'merchant_id' => $this->merchant->id,
            'type' => MerchantBalanceTransaction::TYPE_DISPUTE_FREEZE,
            'amount' => '0.00',
        ]);
        Bus::assertNotDispatched(SendOrderNotificationJob::class);
        Bus::assertNotDispatched(NotifyAdConversionJob::class);
        Event::assertNotDispatched(OrderStatusChanged::class);
        Http::assertSentCount(1);
    }

    public function test_queried_paid_returns_the_current_database_status_for_a_stale_order(): void
    {
        $order = $this->queryableOrder('expired');
        Order::query()->whereKey($order->id)->update(['status' => 'paid']);
        Event::fake([OrderStatusChanged::class]);
        Bus::fake([SendOrderNotificationJob::class, NotifyAdConversionJob::class]);
        $this->fakeQuery('paid');

        $result = app(OrderPaymentStatusService::class)->queryAndApply($order);

        $this->assertSame('paid', $result['new_status']);
        $this->assertFalse($result['changed']);
        $this->assertSame('paid', $order->status);
        $this->assertSame('25.00', (string) $this->merchant->refresh()->balance);
        $this->assertDatabaseCount('merchant_balance_transactions', 0);
        Event::assertNotDispatched(OrderStatusChanged::class);
        Bus::assertNotDispatched(SendOrderNotificationJob::class);
        Bus::assertNotDispatched(NotifyAdConversionJob::class);
        Http::assertSentCount(1);
    }

    #[DataProvider('protectedQueryStatuses')]
    public function test_queried_non_paid_status_keeps_existing_guards(string $localStatus, string $queriedStatus): void
    {
        $order = $this->queryableOrder($localStatus);
        Event::fake([OrderStatusChanged::class]);
        Bus::fake([SendOrderNotificationJob::class, NotifyAdConversionJob::class]);
        $this->fakeQuery($queriedStatus);

        $result = app(OrderPaymentStatusService::class)->queryAndApply($order);

        $this->assertSame($localStatus, $result['new_status']);
        $this->assertFalse($result['changed']);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => $localStatus]);
        $this->assertSame('25.00', (string) $this->merchant->refresh()->balance);
        $this->assertDatabaseCount('merchant_balance_transactions', 0);
        $this->assertDatabaseCount('order_notification_attempts', 0);
        $this->assertDatabaseCount('ad_conversion_attempts', 0);
        Event::assertNotDispatched(OrderStatusChanged::class);
        Bus::assertNotDispatched(SendOrderNotificationJob::class);
        Bus::assertNotDispatched(NotifyAdConversionJob::class);
        Http::assertSentCount(1);
    }

    #[DataProvider('webhookProtectedStatuses')]
    public function test_paid_webhook_keeps_terminal_and_manual_review_guards(string $status): void
    {
        $order = $this->queryableOrder($status);
        Event::fake([OrderStatusChanged::class]);
        Bus::fake([SendOrderNotificationJob::class, NotifyAdConversionJob::class]);
        $this->fakeQuery('unknown');

        app(OrderPaymentStatusService::class)->handle(['s_order_id' => $order->order_no, 'status' => 'paid']);

        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => $status]);
        $this->assertSame('25.00', (string) $this->merchant->refresh()->balance);
        $this->assertDatabaseCount('merchant_balance_transactions', 0);
        $this->assertDatabaseCount('order_notification_attempts', 0);
        $this->assertDatabaseCount('ad_conversion_attempts', 0);
        Event::assertNotDispatched(OrderStatusChanged::class);
        Bus::assertNotDispatched(SendOrderNotificationJob::class);
        Bus::assertNotDispatched(NotifyAdConversionJob::class);
        Http::assertSentCount(in_array($status, ['failed', 'cancelled', 'expired'], true) ? 1 : 0);
    }

    #[DataProvider('unpaidTerminalStatuses')]
    public function test_unpaid_terminal_then_paid_webhooks_query_and_credit_only_once(string $terminalStatus): void
    {
        $this->freezeTime();
        $order = $this->queryableOrder('pending', ['gateway_order_no' => 'GW-RECOVERY', 'risk_reservation_status' => 'held']);
        Event::fake([OrderStatusChanged::class]);
        Bus::fake([SendOrderNotificationJob::class, NotifyAdConversionJob::class]);
        $this->fakeQuery('paid');
        $service = app(OrderPaymentStatusService::class);
        $service->handle(['s_order_id' => 'GW-RECOVERY', 'status' => $terminalStatus]);
        $failedAt = $order->refresh()->failed_at;
        $this->assertSame($terminalStatus === 'failed' ? 'held' : 'released', $order->risk_reservation_status);

        $service->handle(['s_order_id' => 'GW-RECOVERY', 'status' => 'paid', 'transaction_id' => 'webhook-txn']);
        $service->handle(['s_order_id' => 'GW-RECOVERY', 'status' => 'paid']);

        $this->assertSame('paid', $order->refresh()->status);
        $this->assertSame('consumed', $order->risk_reservation_status);
        $this->assertSame($failedAt?->toIso8601String(), $order->failed_at?->toIso8601String());
        $this->assertSame('txn-queried-paid', $order->transaction_id);
        $this->assertSame('121.50', (string) $this->merchant->refresh()->balance);
        $this->assertDatabaseCount('merchant_balance_transactions', 1);
        $this->assertDatabaseCount('order_notification_attempts', 1);
        $this->assertDatabaseCount('ad_conversion_attempts', 1);
        $this->assertDatabaseHas('order_gateway_status_events', [
            'order_id' => $order->id, 'source' => 'webhook', 'status' => 'paid', 'outcome' => 'protected',
        ]);
        $this->assertDatabaseHas('order_gateway_status_events', [
            'order_id' => $order->id, 'source' => 'query', 'status' => 'paid', 'outcome' => 'accepted',
        ]);
        Event::assertDispatched(OrderStatusChanged::class, fn (OrderStatusChanged $event): bool => $event->firstPayment
            && $event->oldStatus === $terminalStatus && $event->newStatus === 'paid');
        Http::assertSent(fn ($request): bool => $request['s_order_id'] === 'GW-RECOVERY');
        Http::assertSentCount(1);
        Bus::assertDispatchedTimes(SendOrderNotificationJob::class, 1);
        Bus::assertDispatchedTimes(NotifyAdConversionJob::class, 1);
    }

    public function test_rejected_webhook_uses_query_result_and_does_not_query_recursively(): void
    {
        $order = $this->queryableOrder('failed');
        Event::fake([OrderStatusChanged::class]);
        Bus::fake([SendOrderNotificationJob::class, NotifyAdConversionJob::class]);
        $this->fakeQuery('pending');

        app(OrderPaymentStatusService::class)->handle(['s_order_id' => $order->order_no, 'status' => 'paid']);

        $this->assertSame('failed', $order->refresh()->status);
        $this->assertNull($order->paid_at);
        $this->assertSame('25.00', (string) $this->merchant->refresh()->balance);
        $this->assertDatabaseCount('merchant_balance_transactions', 0);
        $this->assertDatabaseHas('order_gateway_status_events', [
            'order_id' => $order->id, 'source' => 'query', 'status' => 'pending', 'outcome' => 'protected',
        ]);
        Http::assertSentCount(1);
        Bus::assertNotDispatched(SendOrderNotificationJob::class);
        Bus::assertNotDispatched(NotifyAdConversionJob::class);
        Event::assertNotDispatched(OrderStatusChanged::class);
    }

    public function test_reconciliation_query_failure_is_propagated_for_webhook_retry(): void
    {
        $order = $this->queryableOrder('failed');
        Http::preventStrayRequests();
        Http::fake([self::QUERY_URL.'*' => Http::response(['code' => 500, 'message' => 'unavailable'], 503)]);

        try {
            app(OrderPaymentStatusService::class)->handle(['s_order_id' => $order->order_no, 'status' => 'paid']);
            $this->fail('Expected query failure to trigger webhook retry.');
        } catch (PaymentGatewayException $exception) {
            $this->assertSame(503, $exception->httpStatus);
        }

        $this->assertSame('failed', $order->refresh()->status);
        $this->assertNull($order->paid_at);
        $this->assertDatabaseCount('merchant_balance_transactions', 0);
        Http::assertSentCount(1);
    }

    /** @return array<string, array{string}> */
    public static function unpaidTerminalStatuses(): array
    {
        return [
            'failed' => ['failed'],
            'cancelled' => ['cancelled'],
            'expired' => ['expired'],
        ];
    }

    /** @return array<string, array{string}> */
    public static function unpaidStatuses(): array
    {
        return [
            'pending' => ['pending'],
            'failed' => ['failed'],
            'cancelled' => ['cancelled'],
            'expired' => ['expired'],
        ];
    }

    /** @return array<string, array{string}> */
    public static function previouslyPaidStatuses(): array
    {
        return [
            'shipped' => ['shipped'],
            'completed' => ['completed'],
            'partially_refunded' => ['partially_refunded'],
            'disputing' => ['disputing'],
            'dispute_review' => ['dispute_review'],
            'refunded' => ['refunded'],
            'chargeback' => ['chargeback'],
        ];
    }

    /** @return array<string, array{string, string|null}> */
    public static function shipmentRecoveryStatuses(): array
    {
        return [
            'legacy_dispute_cancelled' => ['disputing', null],
            'legacy_previously_reset_to_paid' => ['paid', null],
            'shipment_settlement_dispute_cancelled' => ['disputing', 'shipped'],
            'shipment_settlement_previously_reset_to_paid' => ['paid', 'shipped'],
        ];
    }

    /** @return array<string, array{bool, string}> */
    public static function disputeShipmentStatuses(): array
    {
        return [
            'unshipped' => [false, 'dispute_review'],
            'shipped' => [true, 'dispute_review'],
        ];
    }

    /** @return array<string, array{string|null}> */
    public static function settlementModes(): array
    {
        return [
            'legacy' => [null],
            'shipment_settlement' => ['shipped'],
        ];
    }

    /** @return array<string, array{string, string}> */
    public static function protectedQueryStatuses(): array
    {
        return [
            'expired_to_pending' => ['expired', 'pending'],
            'paid_to_expired' => ['paid', 'expired'],
            'review_to_failed' => ['dispute_review', 'failed'],
        ];
    }

    /** @return array<string, array{string}> */
    public static function webhookProtectedStatuses(): array
    {
        return [
            'failed' => ['failed'],
            'cancelled' => ['cancelled'],
            'expired' => ['expired'],
            'refunded' => ['refunded'],
            'chargeback' => ['chargeback'],
            'completed' => ['completed'],
        ];
    }

    /** @param array<string, mixed> $overrides */
    private function queryableOrder(string $status, array $overrides = []): Order
    {
        $this->createMerchantAndApplication();
        $this->merchant->update(['balance' => '25.00']);
        $this->application->update(['ad_platform_credentials' => [
            'meta' => ['pixel_id' => 'test-pixel', 'access_token' => 'test-token'],
        ]]);
        $method = $this->makePaymentMethod('stripe');

        return $this->makeOrder('SSC-QUERY', 'M-QUERY', array_merge([
            'status' => $status,
            'payment_method' => $method->method_code,
            'payment_method_id' => $method->id,
            'settlement_amount' => '96.50',
            'notify_url' => 'https://merchant.example/callback',
            'ad_params' => ['meta' => ['fbc' => 'test-click']],
        ], $overrides));
    }

    /** @param array<string, mixed> $overrides */
    private function recordShipping(Order $order, array $overrides = []): OrderShipping
    {
        return OrderShipping::create(array_merge([
            'order_id' => $order->id,
            'merchant_id' => $order->merchant_id,
            'logistics_company' => 'ups',
            'tracking_number' => 'dispute-recovery-tracking',
            'shipped_at' => now()->subDay(),
            'operator_id' => 0,
        ], $overrides));
    }

    private function fakeQuery(string $status): void
    {
        Http::preventStrayRequests();
        Http::fake([self::QUERY_URL.'*' => Http::response([
            'code' => 0,
            'data' => [
                'status' => $status,
                'paid_at' => '2026-10-17T03:45:00Z',
                'transaction_id' => 'txn-queried-paid',
                'wp_order_id' => 123,
            ],
        ])]);
    }
}
