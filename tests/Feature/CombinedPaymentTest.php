<?php

namespace Tests\Feature;

use App\Jobs\SendPaymentLinkJob;
use App\Mail\PaymentLinkMail;
use App\Models\Application;
use App\Models\Carrier;
use App\Models\CombinedOrder;
use App\Models\ExchangeRate;
use App\Models\Merchant;
use App\Models\Order;
use App\Models\OrderNotificationAttempt;
use App\Models\PaymentGroup;
use App\Models\PaymentMethod;
use App\Models\SystemConfig;
use App\Services\AdConversionService;
use App\Services\BalanceService;
use App\Services\CombinedOrderService;
use App\Services\OrderNotificationService;
use App\Services\OrderPaymentStatusService;
use App\Services\PaymentCapacityService;
use App\Support\SignatureCanonicalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesCombinedPayments;
use Tests\TestCase;

class CombinedPaymentTest extends TestCase
{
    use CreatesCombinedPayments;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setupCombinedPayments();
    }

    public function test_create_is_idempotent_and_does_not_precreate_children_or_remote_orders(): void
    {
        $this->combinedMethod();
        $response = $this->createCombined()->assertOk()->assertJsonPath('data.order_type', 'combine')
            ->assertJsonPath('data.amount', '4000.00')->assertJsonPath('data.remaining_amount', '4000.00')
            ->assertJsonPath('data.children', [])->assertJsonPath('data.payment_method', null);
        $parent = CombinedOrder::sole();
        $this->createCombined()->assertOk()->assertJsonPath('data.order_no', $parent->order_no);
        $this->createCombined(['amount' => '4001.00', 'subtotal' => '4001.00'])->assertStatus(409);
        $this->assertDatabaseCount('combined_orders', 1);
        $this->assertDatabaseCount('orders', 0);
        $this->assertNull($parent->current_quote);
        $this->assertStringContainsString('/combine-payment/', $response->json('data.pay_url'));
        $this->assertSame(2, $parent->webhook_version);
        Http::assertNothingSent();
    }

    #[DataProvider('groupWebhookVersions')]
    public function test_single_order_webhook_version_follows_its_group_at_creation_and_survives_switch_changes(bool $enabled, int $version): void
    {
        $this->group->update(['is_combine_payment_enabled' => $enabled]);
        $this->combinedMethod();
        $this->fakeCombinedGateway();
        $data = ['amount' => '100.00', 'subtotal' => '100.00'];
        $this->createCombined($data)->assertOk()->assertJsonPath('data.order_type', 'single');
        $order = Order::sole();
        $this->assertSame($version, $order->webhook_version);
        $this->group->update(['is_combine_payment_enabled' => ! $enabled]);

        $this->createCombined($data)->assertOk()->assertJsonPath('data.order_no', $order->order_no);
        $this->paid($order);

        $attempt = OrderNotificationAttempt::sole();
        $payload = $attempt->request_payload;
        $this->assertSame($version, $order->fresh()->webhook_version);
        $this->assertSame('paid', $payload['status']);
        $this->assertSame($enabled ? 'single' : null, $payload['order_type'] ?? null);
        $this->assertSame($enabled ? '100.00' : null, $payload['paid_amount'] ?? null);
        $this->assertSame($enabled ? [] : null, $payload['children'] ?? null);
        $this->assertSame($enabled, isset($payload['event_id']));

        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['https://shop.example.com/notify' => Http::sequence()->push('', 503)->push('', 200)]);
        $notifications = app(OrderNotificationService::class);
        $notifications->attempt($attempt);
        $this->travel(31)->seconds();
        $retry = $notifications->dispatchRetry($attempt->fresh());
        $this->assertNotNull($retry);
        $notifications->attempt($retry);

        $this->assertSame('success', $retry->fresh()->status);
        Http::assertSentCount(2);
        foreach (Http::recorded() as [$request]) {
            $sent = $request->data();
            unset($sent['sign']);
            $this->assertSame($payload, $sent);
            $this->assertSame(SignatureCanonicalizer::sign(
                $this->application->app_id, $request->header('Timestamp')[0],
                $request->header('X-Nonce')[0], $request->data(), $this->application->api_key,
            ), $request['sign']);
        }
    }

    /** @return array<string, array{bool, int}> */
    public static function groupWebhookVersions(): array
    {
        return ['combined enabled' => [true, 2], 'combined disabled' => [false, 1]];
    }

    public function test_disabled_payment_group_keeps_the_existing_single_order_path(): void
    {
        $this->combinedMethod();
        $this->group->update(['is_combine_payment_enabled' => false]);
        $this->createCombined()->assertStatus(409)->assertJsonPath('error_code', 'NO_AVAILABLE_PAYMENT_METHOD');
        $this->assertDatabaseCount('combined_orders', 0);
        $this->fakeCombinedGateway();
        $this->createCombined(['amount' => '100.00', 'subtotal' => '100.00'])->assertOk()->assertJsonPath('data.order_type', 'single');
    }

    public function test_single_fiat_order_with_a_full_percentage_fee_credits_zero_after_payment(): void
    {
        $method = $this->combinedMethod(overrides: ['fee_percent' => '100.0000', 'fee_fixed' => '0.00']);
        $this->fakeCombinedGateway();

        $this->createCombined(['amount' => '12.34', 'subtotal' => '12.34'])->assertOk()
            ->assertJsonPath('data.order_type', 'single');
        $order = Order::sole();
        $this->paid($order);

        $this->assertSame('0.00', $method->minTransactionAmount($this->merchant->id));
        $this->assertSame('12.34', $order->amount);
        $this->assertSame('12.34', $order->fee_percent_amount);
        $this->assertSame('0.00', $order->settlement_amount);
        $this->assertNotNull($order->refresh()->paid_at);
        $this->assertDatabaseHas('merchant_balance_transactions', [
            'order_id' => $order->id, 'type' => 'order_paid', 'amount' => '0.00',
        ]);
        $this->assertSame('0.00', $this->merchant->refresh()->balance);
    }

    public function test_single_fiat_order_returns_422_if_a_fixed_fee_would_make_the_net_negative(): void
    {
        $method = $this->combinedMethod(overrides: ['fee_percent' => '100.0000', 'fee_fixed' => '0.01']);

        $this->createCombined(['amount' => '12.34', 'subtotal' => '12.34'])->assertUnprocessable()
            ->assertJsonPath('error_code', 'MINIMUM_AMOUNT_NOT_MET');

        $this->assertNull($method->minTransactionAmount($this->merchant->id));
        $this->assertDatabaseCount('orders', 0);
        Http::assertNothingSent();
    }

    #[DataProvider('allowedCombinedAmounts')]
    public function test_combined_order_total_can_be_below_or_equal_to_the_group_maximum(string $amount): void
    {
        $this->combinedMethod();
        $this->group->update(['max_combined_amount' => '4000.00']);

        $this->createCombined(['amount' => $amount, 'subtotal' => $amount])->assertOk()
            ->assertJsonPath('data.order_type', 'combine')->assertJsonPath('data.converted_amount', $amount);

        $this->assertDatabaseCount('combined_orders', 1);
        $this->assertDatabaseCount('orders', 0);
        Http::assertNothingSent();
    }

    /** @return array<string, array{string}> */
    public static function allowedCombinedAmounts(): array
    {
        return ['one cent below' => ['3999.99'], 'equal' => ['4000.00']];
    }

    public function test_combined_total_above_the_group_maximum_is_rejected_before_saving_or_contacting_the_gateway(): void
    {
        $this->combinedMethod();
        $this->group->update(['max_combined_amount' => '4000.00']);

        $this->createCombined(['amount' => '4000.01', 'subtotal' => '4000.01'])->assertStatus(422)
            ->assertJsonPath('error_code', 'COMBINE_AMOUNT_LIMIT_EXCEEDED');

        $this->assertDatabaseCount('combined_orders', 0);
        $this->assertDatabaseCount('orders', 0);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_combined_group_maximum_uses_the_converted_usd_total(): void
    {
        ExchangeRate::updateBatchRates(['EUR' => '2.000000']);
        $this->combinedMethod();
        $this->group->update(['max_combined_amount' => '4000.00']);

        $this->createCombined(['currency' => 'EUR', 'amount' => '2000.01', 'subtotal' => '2000.01'])
            ->assertStatus(422)->assertJsonPath('error_code', 'COMBINE_AMOUNT_LIMIT_EXCEEDED');

        $this->assertDatabaseCount('combined_orders', 0);
        Http::assertNothingSent();
    }

    #[DataProvider('unusableCombinedMaximums')]
    public function test_enabling_a_group_without_a_positive_maximum_does_not_allow_unlimited_combined_orders(?string $maximum): void
    {
        $this->combinedMethod();
        $this->group->update(['max_combined_amount' => $maximum]);

        $this->createCombined()->assertStatus(409)->assertJsonPath('error_code', 'COMBINE_PAYMENT_UNAVAILABLE');

        $this->assertDatabaseCount('combined_orders', 0);
        Http::assertNothingSent();
    }

    /** @return array<string, array{?string}> */
    public static function unusableCombinedMaximums(): array
    {
        return ['unset' => [null], 'zero' => ['0.00'], 'negative' => ['-1.00']];
    }

    public function test_combined_settings_are_selected_by_payment_group_within_the_same_application(): void
    {
        $method = $this->combinedMethod();
        $other = PaymentGroup::create([
            'merchant_id' => $this->merchant->id, 'group_key' => 'single-only',
            'group_name' => 'Single payments', 'is_active' => true,
        ]);
        $other->paymentMethods()->attach($method->id, ['priority' => 100]);

        $this->createCombined(['group_key' => $other->group_key])->assertStatus(409)
            ->assertJsonPath('error_code', 'NO_AVAILABLE_PAYMENT_METHOD');
        $this->createCombined()->assertOk()->assertJsonPath('data.order_type', 'combine');

        $this->assertSame($this->group->id, CombinedOrder::sole()->payment_group_id);
        Http::assertNothingSent();
    }

    public function test_the_combined_maximum_does_not_restrict_a_single_payment(): void
    {
        $this->combinedMethod();
        $this->group->update(['max_combined_amount' => '50.00']);
        $this->fakeCombinedGateway();

        $this->createCombined(['amount' => '100.00', 'subtotal' => '100.00'])->assertOk()
            ->assertJsonPath('data.order_type', 'single');

        $this->assertDatabaseCount('combined_orders', 0);
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_cashier_stays_english_with_a_chinese_language_query_and_saved_preference(): void
    {
        $this->withoutVite();
        $parent = $this->combinedParent();
        app()->setLocale('zh_CN');

        $this->withSession(['combined_locale' => 'zh_CN'])->get($parent->pay_url.'?lang=zh_CN')
            ->assertOk()->assertSee('<html lang="en">', false)
            ->assertSee('Combined payment')->assertSee('Complete your payment in a few steps')
            ->assertDontSee('中文')->assertDontSee('?lang=')->assertDontSee('aria-label="Language"', false)
            ->assertDontSee('组合付款');
        Http::assertNothingSent();
    }

    public function test_paid_cashier_confirms_completion_without_exposing_a_merchant_return_link(): void
    {
        $this->withoutVite();
        $parent = $this->combinedParent([
            'status' => 'paid', 'paid_at' => now(),
            'paid_amount' => '4000.00', 'paid_converted_amount' => '4000.00',
            'remaining_amount' => '0.00', 'remaining_converted_amount' => '0.00',
            'return_url' => 'https://merchant.example.com/order/combined-finished',
        ]);

        $this->get($parent->pay_url)->assertOk()
            ->assertSee('Your order has been paid in full.')
            ->assertDontSee('data-return', false)->assertDontSee('Return to merchant')
            ->assertDontSee($parent->return_url, false)
            ->assertViewHas('state', fn (array $state): bool => $state['status'] === 'paid'
                && ! $state['payable'] && ! array_key_exists('return_url', $state));
        $this->getJson($parent->pay_url.'/status')->assertOk()
            ->assertJsonPath('data.status', 'paid')->assertJsonPath('data.payable', false)
            ->assertJsonMissingPath('data.return_url');
        $this->assertSame('https://merchant.example.com/order/combined-finished', $parent->fresh()->return_url);
        Http::assertNothingSent();
    }

    public function test_cashier_hides_merchant_details_and_shows_the_public_order_reference(): void
    {
        $this->withoutVite();
        $parent = $this->combinedParent();

        $this->get($parent->pay_url)->assertOk()
            ->assertSeeText($parent->order_no)
            ->assertSeeText('Payment progress')
            ->assertDontSee($this->merchant->name)
            ->assertDontSeeText($parent->merchant_order_no)
            ->assertDontSeeText('Merchant order');
        Http::assertNothingSent();
    }

    #[DataProvider('cashierErrorMessages')]
    public function test_cashier_quote_and_pay_errors_are_english(string $endpoint, string $code, string $message): void
    {
        $parent = $this->combinedParent();
        app()->setLocale('zh_CN');

        $this->withSession(['combined_locale' => 'zh_CN'])->postJson($parent->pay_url.'/'.$endpoint.'?lang=zh_CN')
            ->assertStatus(409)->assertJsonPath('error_code', $code)->assertJsonPath('msg', $message);
        Http::assertNothingSent();
    }

    public static function cashierErrorMessages(): array
    {
        return [
            'quote' => ['quote', 'COMBINE_PAYMENT_UNAVAILABLE', 'No payment method is available right now. Your payments are saved; please try again later.'],
            'pay' => ['pay', 'QUOTE_EXPIRED', 'This payment offer has expired. Check the updated amount before paying.'],
        ];
    }

    public function test_cashier_get_and_quote_are_safe_and_do_not_create_remote_payments(): void
    {
        $this->withoutVite();
        $this->combinedMethod();
        $this->createCombined()->assertOk();
        $parent = CombinedOrder::sole();
        $this->get($parent->pay_url)->assertOk()->assertDontSee($this->application->api_key);
        $quote = $this->postJson($parent->pay_url.'/quote')->assertOk()->json('data.quote');
        $this->assertGreaterThanOrEqual(560, (float) $quote['amount']);
        $this->assertLessThanOrEqual(720, (float) $quote['amount']);
        $this->postJson($parent->pay_url.'/quote')->assertOk()->assertJsonPath('data.quote.id', $quote['id']);
        $this->getJson($parent->pay_url.'/status')->assertOk()->assertJsonPath('data.children', []);
        $this->assertDatabaseCount('orders', 0);
        Http::assertNothingSent();
        $this->get(str_replace('localhost', 'foreign.example.com', $parent->pay_url))->assertNotFound();
    }

    public function test_sequential_payments_notify_each_step_and_only_finish_original_order_when_fully_paid(): void
    {
        $firstMethod = $this->combinedMethod(overrides: ['fee_percent' => '100.0000', 'fee_fixed' => '0.00']);
        $this->fakeCombinedGateway();
        $this->createCombined()->assertOk();
        $parent = CombinedOrder::sole();
        $payments = app(CombinedOrderService::class);
        $quote = $payments->quote($parent);
        $first = $payments->pay($parent, $quote['id']);
        $again = $payments->pay($parent, $quote['id']);
        $this->assertSame($first->id, $again->id);
        $this->assertSame('0.00', $first->settlement_amount);
        $this->assertSame('COMBINE-001-S001', $first->merchant_order_no);
        $this->assertDatabaseCount('orders', 1);
        Http::assertSentCount(1);
        $this->paid($first);
        $parent->refresh();
        $this->assertSame('partially_paid', $parent->status);
        $this->assertSame($first->amount, $parent->paid_amount);
        $this->assertNull($parent->paid_at);
        $initial = OrderNotificationAttempt::sole();
        $this->assertSame('pending', $initial->request_payload['status']);
        $this->assertSame('partially_paid', $initial->request_payload['order_status']);
        $this->assertSame($parent->order_no, $initial->request_payload['order_no']);
        $this->assertSame($first->order_no, $initial->request_payload['paid_order_no']);
        $this->assertCount(1, $initial->request_payload['children']);
        $this->paid($first);
        $this->assertSame(1, $parent->fresh()->version);
        $this->assertDatabaseCount('order_notification_attempts', 1);

        $firstMethod->update(['is_active' => false]);
        $secondMethod = $this->combinedMethod('alternative');
        $this->group->update(['is_combine_payment_enabled' => false, 'max_combined_amount' => '1.00']);
        $this->createCombined()->assertOk()->assertJsonPath('data.order_no', $parent->order_no);
        $index = 1;
        while ($parent->refresh()->remaining_amount !== '0.00') {
            $this->assertLessThan(10, $index);
            $quote = $payments->quote($parent);
            $child = $payments->pay($parent, $quote['id']);
            $this->assertSame($secondMethod->id, $child->payment_method_id);
            $this->assertSame(2, $child->webhook_version);
            $this->assertSame(sprintf('COMBINE-001-S%03d', ++$index), $child->merchant_order_no);
            $this->paid($child);
            $firstMethod->update(['is_active' => true]);
        }
        $this->assertSame('paid', $parent->status);
        $this->assertSame('4000.00', $parent->paid_amount);
        $this->assertSame('4000.00', $parent->paid_converted_amount);
        $this->assertSame('0.00', $parent->remaining_converted_amount);
        $this->assertNotNull($parent->paid_at);
        $this->assertSame($index, $parent->version);
        $this->assertDatabaseCount('order_notification_attempts', $index);
        $last = OrderNotificationAttempt::latest('id')->first();
        $this->assertSame('paid', $last->request_payload['status']);
        $this->assertCount($index, $last->request_payload['children']);
        $this->assertSame('pending', $initial->fresh()->request_payload['status']);
        $this->signedCombinedRequest('/api/order/query', ['merchant_order_no' => $parent->merchant_order_no])
            ->assertOk()->assertJsonPath('data.status', 'paid')->assertJsonPath('data.paid_amount', '4000.00');
        $this->signedCombinedRequest('/api/order/query', ['merchant_order_no' => $first->merchant_order_no])
            ->assertOk()->assertJsonPath('data.parent_order_no', $parent->order_no);
    }

    public function test_webhook_signs_all_nested_fields_and_retry_preserves_event_snapshot(): void
    {
        $this->combinedMethod();
        $this->fakeCombinedGateway();
        $this->createCombined()->assertOk();
        $parent = CombinedOrder::sole();
        $payments = app(CombinedOrderService::class);
        $child = $payments->pay($parent, $payments->quote($parent)['id']);
        $this->paid($child);
        $attempt = OrderNotificationAttempt::sole();
        $snapshot = $attempt->request_payload;
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['https://shop.example.com/notify' => Http::response('retry', 503)]);
        app(OrderNotificationService::class)->attempt($attempt);
        $attempt->refresh();
        $this->assertSame('failed', $attempt->status);
        $headers = $attempt->request_headers;
        $this->assertSame(
            SignatureCanonicalizer::sign($headers['App-ID'], $headers['Timestamp'], $headers['X-Nonce'], $attempt->request_payload, $this->application->api_key),
            $attempt->request_payload['sign'],
        );
        $tampered = $attempt->request_payload;
        $tampered['children'][0]['amount'] = '0.01';
        $this->assertNotSame($attempt->request_payload['sign'], SignatureCanonicalizer::sign(
            $headers['App-ID'], $headers['Timestamp'], $headers['X-Nonce'], $tampered, $this->application->api_key,
        ));
        $this->travelTo($attempt->next_retry_at->addSecond());
        $next = $attempt->createNextAttempt();
        $this->assertSame($snapshot['event_id'], $next->event_id);
        $this->assertSame($snapshot['version'], $next->request_payload['version']);
        $this->assertSame($snapshot['paid_amount'], $next->request_payload['paid_amount']);
    }

    public function test_amount_mismatch_stops_combination_without_recording_a_successful_payment(): void
    {
        $this->combinedMethod();
        $this->fakeCombinedGateway();
        $this->createCombined()->assertOk();
        $parent = CombinedOrder::sole();
        $payments = app(CombinedOrderService::class);
        $child = $payments->pay($parent, $payments->quote($parent)['id']);
        $this->paid($child, ['amount' => bcadd($child->amount, '1.00', 2)]);
        $this->assertNull($child->fresh()->paid_at);
        $this->assertSame('review', $parent->fresh()->status);
        $this->assertSame('0.00', $parent->fresh()->paid_amount);
        $this->assertDatabaseCount('order_notification_attempts', 0);
        $this->assertDatabaseHas('order_gateway_status_events', ['order_id' => $child->id, 'outcome' => 'amount_mismatch']);
        $this->postJson($parent->pay_url.'/quote')->assertStatus(409);
    }

    public function test_shipping_requires_a_real_child_and_full_parent_payment(): void
    {
        $this->combinedMethod();
        $this->fakeCombinedGateway();
        $this->createCombined(['amount' => '900.00', 'subtotal' => '900.00'])->assertOk();
        $parent = CombinedOrder::sole();
        Carrier::create(['carrier_name' => 'UPS', 'carrier_code' => 'ups', 'status' => Carrier::STATUS_ENABLED]);
        $shipping = ['logistics_company' => 'ups', 'tracking_number' => '1Z-COMBINE', 'shipped_at' => now()->toIso8601String()];
        $this->signedCombinedRequest('/api/order/ship', $shipping + ['merchant_order_no' => $parent->merchant_order_no])
            ->assertStatus(422)->assertJsonPath('error_code', 'CHILD_ORDER_REQUIRED');
        $payments = app(CombinedOrderService::class);
        $first = $payments->pay($parent, $payments->quote($parent)['id']);
        $this->paid($first);
        $this->signedCombinedRequest('/api/order/ship', $shipping + ['merchant_order_no' => $first->merchant_order_no])
            ->assertStatus(409)->assertJsonPath('error_code', 'COMBINE_ORDER_NOT_PAID');
        $final = $payments->pay($parent->refresh(), $payments->quote($parent)['id']);
        $this->paid($final);
        $this->signedCombinedRequest('/api/order/ship', $shipping + ['merchant_order_no' => $first->merchant_order_no])
            ->assertOk()->assertJsonPath('data.order_type', 'combine')->assertJsonPath('data.parent_order_no', $parent->order_no);
        $this->assertDatabaseHas('order_shippings', ['order_id' => $first->id, 'tracking_number' => '1Z-COMBINE']);
        $this->signedCombinedRequest('/api/order/query', ['order_no' => $parent->order_no])
            ->assertOk()->assertJsonPath('data.shipping_status', 'partially_shipped')
            ->assertJsonPath('data.children.0.logistics.tracking_number', '1Z-COMBINE');
    }

    public function test_query_cannot_cross_merchants_or_ignore_a_conflicting_second_identifier(): void
    {
        $this->combinedMethod();
        $this->createCombined()->assertOk();
        $parent = CombinedOrder::sole();
        $other = Application::createWithCredentials([
            'merchant_id' => Merchant::create(['name' => 'Other'])->id, 'name' => 'Other app', 'website' => 'https://other.example.com',
        ]);
        $this->signedCombinedRequest('/api/order/query', ['order_no' => $parent->order_no], $other)->assertNotFound();
        $this->signedCombinedRequest('/api/order/query', [
            'order_no' => $parent->order_no, 'merchant_order_no' => 'OTHER',
        ])->assertNotFound();
    }

    public function test_a_stale_quote_cannot_start_a_payment_after_channel_is_disabled(): void
    {
        $method = $this->combinedMethod();
        $this->createCombined()->assertOk();
        $parent = CombinedOrder::sole();
        $quote = app(CombinedOrderService::class)->quote($parent);
        $method->update(['is_active' => false]);
        $this->postJson($parent->pay_url.'/pay', ['quote_id' => $quote['id']])
            ->assertStatus(409)->assertJsonPath('error_code', 'QUOTE_EXPIRED');
        $this->assertDatabaseCount('orders', 0);
        Http::assertNothingSent();
    }

    public function test_unknown_remote_result_keeps_the_same_child_channel_and_reference_on_retry(): void
    {
        $method = $this->combinedMethod();
        $this->fakeCombinedGateway();
        $this->createCombined()->assertOk();
        $parent = CombinedOrder::sole();
        $quote = app(CombinedOrderService::class)->quote($parent);
        $sent = [];
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['https://shop.example.com/wp-json/payment-plugin/v1/pay*' => function (Request $request) use (&$sent) {
            $sent[] = $request->data();

            return count($sent) === 1
                ? Http::response(['code' => 10011, 'message' => 'Temporarily unavailable'], 500)
                : Http::response(['code' => 0, 'data' => ['pay_url' => 'https://pay.example.com/retried']]);
        }]);
        $this->postJson($parent->pay_url.'/pay', ['quote_id' => $quote['id']])->assertStatus(502);
        $child = Order::sole();
        $this->combinedMethod('other');
        $this->postJson($parent->pay_url.'/pay', [])->assertOk()->assertJsonPath('pay_url', 'https://pay.example.com/retried');
        $this->assertDatabaseCount('orders', 1);
        $this->assertSame($method->id, $child->fresh()->payment_method_id);
        $this->assertSame($sent[0]['s_order_id'], $sent[1]['s_order_id']);
    }

    #[DataProvider('excludedPendingProductModes')]
    public function test_pending_children_cannot_continue_with_an_excluded_product_mode(string $mode, ?string $payUrl): void
    {
        $method = $this->combinedMethod('original', '800.00', ['product_match_mode' => $mode]);
        $parent = $this->combinedParent();
        $child = $this->makeOrder('PENDING-CHILD', $parent->merchant_order_no.'-S001', [
            'combined_order_id' => $parent->id, 'combined_sequence' => 1,
            'payment_group_id' => $this->group->id, 'payment_method_id' => $method->id,
            'payment_method' => $method->method_code, 'status' => 'pending',
            'risk_reservation_status' => 'held', 'pay_url' => $payUrl,
        ]);
        $parent->update(['current_order_id' => $child->id, 'next_sequence' => 2]);
        $this->combinedMethod('other');

        $this->postJson($parent->pay_url.'/pay', [])->assertStatus(409)
            ->assertJsonPath('error_code', 'COMBINE_PAYMENT_UNAVAILABLE');

        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('order_matched_items', 0);
        $this->assertSame($child->id, $parent->refresh()->current_order_id);
        $this->assertSame('0.00', $parent->paid_amount);
        $this->assertSame('held', $child->refresh()->risk_reservation_status);
        $this->assertSame($method->id, $child->payment_method_id);
        Http::assertNothingSent();
    }

    /** @return array<string, array{string, string|null}> */
    public static function excludedPendingProductModes(): array
    {
        return [
            'create without remote link' => [PaymentMethod::MODE_CREATE, null],
            'copy without remote link' => [PaymentMethod::MODE_COPY, null],
            'create with remote link' => [PaymentMethod::MODE_CREATE, 'https://pay.example.com/existing'],
            'copy with remote link' => [PaymentMethod::MODE_COPY, 'https://pay.example.com/existing'],
        ];
    }

    public function test_parent_reserves_its_child_number_namespace(): void
    {
        $this->combinedMethod();
        $this->createCombined()->assertOk();
        $this->createCombined([
            'merchant_order_no' => 'COMBINE-001-S001', 'amount' => '100.00', 'subtotal' => '100.00',
        ])->assertStatus(409)->assertJsonPath('error_code', 'CHILD_NUMBER_CONFLICT');
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_zero_expiry_preserves_a_partially_paid_parent_but_not_its_quote(): void
    {
        $this->freezeTime();
        SystemConfig::set('payment_link.expire_days', '0');
        $this->combinedMethod();
        $this->fakeCombinedGateway();
        $this->createCombined()->assertOk()->assertJsonPath('data.order_status', 'pending');
        $parent = CombinedOrder::sole();
        $this->assertNull($parent->expires_at);

        $this->payNextCombinedPart($parent, false);
        $this->assertSame('partially_paid', OrderNotificationAttempt::sole()->request_payload['order_status']);
        $this->postJson($parent->pay_url.'/quote')->assertOk()->assertJsonStructure(['data' => ['quote' => ['id']]]);

        SystemConfig::set('payment_link.expire_days', '7');
        $this->travel(1)->year();
        $this->artisan('combined-orders:expire')->assertSuccessful();
        $this->assertSame('partially_paid', $parent->fresh()->status);
        $this->getJson($parent->pay_url.'/status')->assertOk()->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.order_status', 'partially_paid')->assertJsonPath('data.payable', true)
            ->assertJsonPath('data.quote', null);
    }

    public function test_expiry_preserves_unresolved_payment_and_late_confirmation_without_reopening_checkout(): void
    {
        $this->freezeTime();
        $method = $this->combinedMethod(overrides: ['max_count_per_day' => 1]);
        $this->fakeCombinedGateway();
        $this->createCombined()->assertOk();
        $parent = CombinedOrder::sole();
        $payments = app(CombinedOrderService::class);
        $child = $payments->pay($parent, $payments->quote($parent)['id']);
        SystemConfig::set('payment_link.expire_days', '0');
        $this->travelTo($parent->expires_at->addSecond());
        $this->artisan('combined-orders:expire')->assertSuccessful();
        $this->assertSame('expired', $parent->fresh()->status);
        $this->assertSame(1, app(PaymentCapacityService::class)->remaining($method)['count']);
        $this->postJson($parent->pay_url.'/pay', [])->assertStatus(409);
        $this->paid($child);
        $this->assertSame('expired', $parent->fresh()->status);
        $this->assertSame($child->amount, $parent->fresh()->paid_amount);
        $this->assertSame(0, app(PaymentCapacityService::class)->remaining($method)['count']);
        $this->assertNull($child->fresh()->risk_reservation_status);
        $this->assertSame('expired', OrderNotificationAttempt::sole()->request_payload['status']);
    }

    public function test_payment_email_points_to_parent_and_does_not_create_a_fake_order(): void
    {
        Mail::fake();
        $this->application->update([
            'sender_email' => 'billing@example.com', 'mail_driver' => 'postmark',
            'mail_credentials' => ['token' => 'test-token'], 'is_order_email_enabled' => true,
        ]);
        $this->combinedMethod();
        SystemConfig::set('payment_link.expire_days', '0');
        $this->createCombined(['send_mail' => 'Y'])->assertOk();
        $parent = CombinedOrder::sole();
        SystemConfig::set('payment_link.expire_days', '7');
        Queue::assertPushed(SendPaymentLinkJob::class,
            fn ($job): bool => $job->orderId === $parent->id && $job->orderType === 'combine');
        (new SendPaymentLinkJob($parent->id, 'combine'))->handle();
        Mail::assertSent(PaymentLinkMail::class, function ($mail) use ($parent): bool {
            $this->assertSame($parent->pay_url, $mail->order->pay_url);
            $this->assertSame('4000.00', $mail->order->amount);
            $this->assertNull($mail->content()->with['expireDate']);

            return true;
        });
        $this->assertNotNull($parent->fresh()->payment_link_sent_at);
        $this->assertDatabaseCount('orders', 0);
        Http::assertNothingSent();
    }

    public function test_partial_funds_remain_unsettled_and_ad_conversion_fires_only_for_full_original_amount(): void
    {
        $this->merchant->update(['settlement_mode' => 'immediate', 'settlement_days' => 0]);
        $this->combinedMethod('card', '800.00', ['settlement_mode' => 'immediate', 'settlement_days' => 0]);
        $this->fakeCombinedGateway();
        $this->mock(AdConversionService::class)->shouldReceive('dispatchInitial')->once()
            ->withArgs(fn (Order $order): bool => str_starts_with($order->order_no, 'CMB') && $order->amount === '900.00');
        $this->createCombined(['amount' => '900.00', 'subtotal' => '900.00'])->assertOk();
        $parent = CombinedOrder::sole();
        $payments = app(CombinedOrderService::class);
        $first = $payments->pay($parent, $payments->quote($parent)['id']);
        $this->paid($first);
        $settlement = $first->settlement()->firstOrFail();
        $this->assertFalse(app(BalanceService::class)->settleOrder($settlement));
        $last = $payments->pay($parent->refresh(), $payments->quote($parent)['id']);
        $this->paid($last);
        $this->assertTrue(app(BalanceService::class)->settleOrder($settlement));
        $this->assertFalse(app(BalanceService::class)->settleOrder($settlement));
    }

    public function test_a_maximum_length_merchant_reference_can_generate_and_query_a_child(): void
    {
        $this->combinedMethod();
        $this->fakeCombinedGateway();
        $number = str_repeat('A', 64);
        $this->createCombined(['merchant_order_no' => $number])->assertOk();
        $parent = CombinedOrder::sole();
        $payments = app(CombinedOrderService::class);
        $child = $payments->pay($parent, $payments->quote($parent)['id']);
        $this->assertSame($number.'-S001', $child->merchant_order_no);
        $this->signedCombinedRequest('/api/order/query', ['merchant_order_no' => $child->merchant_order_no])
            ->assertOk()->assertJsonPath('data.parent_merchant_order_no', $number);
    }

    public function test_manual_refund_pauses_the_parent_without_decreasing_gross_payment_progress(): void
    {
        $this->combinedMethod();
        $this->fakeCombinedGateway();
        $this->createCombined()->assertOk();
        $parent = CombinedOrder::sole();
        $payments = app(CombinedOrderService::class);
        $child = $payments->pay($parent, $payments->quote($parent)['id']);
        $this->paid($child);
        app(BalanceService::class)->refund($child->fresh(), '1.00', null, 'Test refund');
        $this->assertSame('review', $parent->fresh()->status);
        $this->assertSame($child->amount, $parent->fresh()->paid_amount);
        $this->assertDatabaseCount('order_notification_attempts', 1);
        $this->postJson($parent->pay_url.'/quote')->assertStatus(409);
    }

    public function test_unfinished_combined_settlements_do_not_starve_other_due_orders(): void
    {
        $this->freezeTime();
        $method = $this->combinedMethod('card', '800.00', ['settlement_mode' => 'immediate', 'settlement_days' => 1]);
        $this->fakeCombinedGateway();
        $this->createCombined()->assertOk();
        $parent = CombinedOrder::sole();
        $payments = app(CombinedOrderService::class);
        $child = $payments->pay($parent, $payments->quote($parent)['id']);
        $this->paid($child);
        $single = $this->makeOrder('ORD-SINGLE', 'ORD-SINGLE', [
            'payment_method_id' => $method->id, 'status' => 'pending',
            'settlement_mode' => 'immediate', 'settlement_days' => 1, 'settlement_amount' => '100.00',
        ]);
        $this->paid($single);
        $this->travel(2)->days();
        $this->artisan('orders:settle-due', ['--limit' => 1])->assertSuccessful();
        $this->assertSame('pending', $child->settlement()->first()->status);
        $this->assertSame('settled', $single->settlement()->first()->status);
    }

    private function paid(Order $order, array $overrides = []): void
    {
        app(OrderPaymentStatusService::class)->handle(array_replace([
            's_order_id' => $order->gatewayOrderReference(), 'status' => 'paid',
            'amount' => $order->amount, 'currency' => $order->currency,
            'paid_at' => now()->toIso8601String(), 'updated_at' => now()->toIso8601String(),
        ], $overrides));
    }
}
