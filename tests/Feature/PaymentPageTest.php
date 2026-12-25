<?php

namespace Tests\Feature;

use App\Models\SystemConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesTestOrders;
use Tests\TestCase;

class PaymentPageTest extends TestCase
{
    use CreatesTestOrders;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createMerchantAndApplication();
    }

    public function test_pending_payment_link_redirects_to_gateway(): void
    {
        $order = $this->makeOrder('SSC-PAGE', 'M-PAGE', [
            'status' => 'pending',
            'pay_url' => 'https://shop.example.com/pay/order-1',
        ]);

        $this->get(route('payment.show', $order->payment_link_token))
            ->assertRedirect('https://shop.example.com/pay/order-1');
    }

    public function test_payment_link_without_gateway_url_displays_order(): void
    {
        $order = $this->makeOrder('SSC-PAGE', 'M-PAGE', ['status' => 'pending']);

        $this->get(route('payment.show', $order->payment_link_token))
            ->assertOk()
            ->assertViewIs('payment.show')
            ->assertSee($order->order_no);
    }

    public function test_self_referencing_payment_link_displays_order_without_redirect_loop(): void
    {
        $order = $this->makeOrder('SSC-PAGE', 'M-PAGE', ['status' => 'pending']);
        $url = route('payment.show', $order->payment_link_token);
        $order->update(['pay_url' => $url]);

        $this->get($url)->assertOk()->assertViewIs('payment.show');
    }

    public function test_expired_payment_link_does_not_redirect_to_gateway(): void
    {
        $this->freezeTime();
        $order = $this->makeOrder('SSC-PAGE', 'M-PAGE', [
            'status' => 'pending',
            'pay_url' => 'https://shop.example.com/pay/order-1',
        ]);

        $order->forceFill(['created_at' => now()->subDays(8)])->save();

        $this->get(route('payment.show', $order->payment_link_token))
            ->assertOk()->assertViewIs('payment.expired');
    }

    public function test_zero_expiry_restores_an_old_payment_link_only_while_the_order_is_pending(): void
    {
        $this->travelTo(now()->startOfSecond());
        SystemConfig::set('payment_link.expire_days', '15');
        $order = $this->makeOrder('SSC-PAGE', 'M-PAGE', [
            'status' => 'pending',
            'pay_url' => 'https://shop.example.com/pay/order-1',
        ]);
        $url = route('payment.show', $order->payment_link_token);

        $this->travel(15)->days();
        $this->assertTrue($order->isPaymentLinkExpired());
        $this->get($url)->assertOk()->assertViewIs('payment.expired');

        SystemConfig::set('payment_link.expire_days', '0');
        $this->assertFalse($order->isPaymentLinkExpired());
        $this->get($url)->assertRedirect($order->pay_url);

        $order->update(['status' => 'cancelled']);
        $this->assertTrue($order->isPaymentLinkExpired());
        $this->get($url)->assertOk()->assertViewIs('payment.expired');
    }

    public function test_zero_expiry_does_not_restore_a_deleted_order_link(): void
    {
        SystemConfig::set('payment_link.expire_days', '0');
        $order = $this->makeOrder('SSC-PAGE', 'M-PAGE', ['status' => 'pending']);
        $order->delete();

        $this->assertTrue($order->isPaymentLinkExpired());
        $this->get(route('payment.show', $order->payment_link_token))->assertOk()->assertViewIs('payment.expired');
    }
}
