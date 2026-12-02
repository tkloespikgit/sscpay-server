<?php

namespace Tests\Feature;

use App\Exceptions\NoAvailablePaymentMethodException;
use App\Models\PaymentGroup;
use App\Models\PaymentMethod;
use App\Services\PaymentService;
use App\Services\TelegramNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CreatesTestOrders;
use Tests\TestCase;

class PaymentRoutingTest extends TestCase
{
    use CreatesTestOrders;
    use RefreshDatabase;

    public function test_the_channel_with_the_lowest_paid_amount_per_unit_of_weight_is_selected(): void
    {
        $this->freezeTime();
        $group = $this->createGroup();
        $first = $this->attachMethod($group, 'first', 100);
        $second = $this->attachMethod($group, 'second', 200);
        $third = $this->attachMethod($group, 'third', 100);
        $fourth = $this->attachMethod($group, 'fourth', 100);
        foreach ([[$first, '100.00'], [$second, '100.00'], [$third, '200.00'], [$fourth, '300.00']] as [$method, $amount]) {
            $this->makeOrder('PAID-'.$method->id, 'merchant-'.$method->id, [
                'payment_method_id' => $method->id,
                'payment_method' => $method->method_code,
                'converted_amount' => $amount,
                'status' => 'paid',
                'paid_at' => now(),
            ]);
        }
        $service = $this->routingService();

        $this->assertSame($second->id, $service->resolvePaymentMethod($group, 10)->id);
        $this->assertSame($second->id, $service->resolvePaymentMethod($group, 10)->id);

        $this->makeOrder('ANOTHER-PAYMENT', 'another-payment', [
            'payment_method_id' => $second->id,
            'payment_method' => $second->method_code,
            'converted_amount' => '200.00',
            'status' => 'paid',
            'paid_at' => now(),
        ]);

        $this->assertSame($first->id, $service->resolvePaymentMethod($group, 10)->id);
    }

    public function test_equal_load_prefers_higher_weight_then_lower_id_even_with_a_pending_order(): void
    {
        $this->freezeTime();
        $group = $this->createGroup();
        $this->attachMethod($group, 'first', 100);
        $second = $this->attachMethod($group, 'second', 200);
        $this->attachMethod($group, 'third', 200);
        $second->update(['max_count_per_day' => 1]);
        $this->makeOrder('PENDING-SECOND', 'pending-second', [
            'payment_method_id' => $second->id,
            'payment_method' => $second->method_code,
            'status' => 'pending',
            'risk_reservation_status' => 'held',
        ]);
        $service = $this->routingService();

        $this->assertSame($second->id, $service->resolvePaymentMethod($group, 10)->id);
    }

    public function test_risk_control_and_enabled_state_are_checked_before_selecting_the_first_channel(): void
    {
        $group = $this->createGroup();
        $blocked = $this->attachMethod($group, 'blocked', 1000);
        $blocked->update(['max_amount_per_transaction' => '9.00']);
        $inactive = $this->attachMethod($group, 'inactive', 1000);
        $inactive->update(['is_active' => false]);
        $first = $this->attachMethod($group, 'first');
        $this->attachMethod($group, 'second');
        $this->attachMethod($group, 'third');
        $service = $this->routingService();

        $selected = $service->resolvePaymentMethod($group, 10);

        $this->assertSame($first->id, $selected->id);
    }

    public function test_excluded_channels_are_skipped_in_rank_order(): void
    {
        $group = $this->createGroup();
        $first = $this->attachMethod($group, 'first');
        $second = $this->attachMethod($group, 'second');
        $third = $this->attachMethod($group, 'third');
        $this->attachMethod($group, 'fourth');
        $service = $this->routingService();

        $selected = $service->resolvePaymentMethod($group, 10, [$first->id, $second->id]);

        $this->assertSame($third->id, $selected->id);
    }

    public function test_a_single_remaining_channel_is_selected(): void
    {
        $group = $this->createGroup();
        $first = $this->attachMethod($group, 'first');
        $second = $this->attachMethod($group, 'second');
        $service = $this->routingService();

        $remaining = $service->resolvePaymentMethod($group, 10, [$first->id]);

        $this->assertSame($second->id, $remaining->id);
    }

    public function test_exhausted_failover_candidates_do_not_send_a_risk_control_alert(): void
    {
        $group = $this->createGroup();
        $method = $this->attachMethod($group, 'tried');
        $service = $this->routingService();

        $this->expectException(NoAvailablePaymentMethodException::class);

        $service->resolvePaymentMethod($group, 10, [$method->id]);
    }

    public function test_initial_routing_without_candidates_still_sends_an_alert(): void
    {
        $group = $this->createGroup();
        $this->mock(TelegramNotificationService::class)
            ->shouldReceive('send')->once()
            ->with($group->merchant_id, \Mockery::type('string'))
            ->andReturn(true);

        $this->expectException(NoAvailablePaymentMethodException::class);

        app(PaymentService::class)->resolvePaymentMethod($group, 10);
    }

    public function test_routing_load_snapshot_ranks_active_methods_by_load_ratio(): void
    {
        $this->freezeTime();
        $group = $this->createGroup();
        $first = $this->attachMethod($group, 'first', 100);
        $second = $this->attachMethod($group, 'second', 200);
        $inactive = $this->attachMethod($group, 'inactive', 1000);
        $inactive->update(['is_active' => false]);
        $this->makeOrder('PAID-FIRST', 'merchant-first', [
            'payment_method_id' => $first->id,
            'payment_method' => $first->method_code,
            'converted_amount' => '100.00',
            'status' => 'paid',
            'paid_at' => now(),
        ]);
        $this->makeOrder('PAID-SECOND', 'merchant-second', [
            'payment_method_id' => $second->id,
            'payment_method' => $second->method_code,
            'converted_amount' => '100.00',
            'status' => 'paid',
            'paid_at' => now(),
        ]);
        $this->makeOrder('PENDING-FIRST', 'pending-first', [
            'payment_method_id' => $first->id,
            'payment_method' => $first->method_code,
            'converted_amount' => '500.00',
            'status' => 'pending',
        ]);

        $snapshot = $this->routingService()->routingLoadSnapshot($group);

        $this->assertSame(100.0, $snapshot[$first->id]['amount']);
        $this->assertSame(1, $snapshot[$first->id]['count']);
        $this->assertSame(1.0, $snapshot[$first->id]['load_ratio']);
        $this->assertSame(2, $snapshot[$first->id]['rank']);
        $this->assertFalse($snapshot[$first->id]['is_first']);

        $this->assertSame(100.0, $snapshot[$second->id]['amount']);
        $this->assertSame(0.5, $snapshot[$second->id]['load_ratio']);
        $this->assertSame(1, $snapshot[$second->id]['rank']);
        $this->assertTrue($snapshot[$second->id]['is_first']);

        $this->assertNull($snapshot[$inactive->id]['rank']);
        $this->assertFalse($snapshot[$inactive->id]['is_first']);
    }

    private function createGroup(): PaymentGroup
    {
        Http::preventStrayRequests();
        $this->createMerchantAndApplication();

        return PaymentGroup::create([
            'merchant_id' => $this->merchant->id,
            'group_key' => 'routing',
            'group_name' => 'Routing',
            'is_active' => true,
        ]);
    }

    private function attachMethod(PaymentGroup $group, string $code, int $weight = 100): PaymentMethod
    {
        $method = $this->makePaymentMethod($code);
        $group->paymentMethods()->attach($method->id, ['priority' => $weight]);

        return $method;
    }

    private function routingService(): PaymentService
    {
        $this->mock(TelegramNotificationService::class)->shouldNotReceive('send');

        return app(PaymentService::class);
    }
}
