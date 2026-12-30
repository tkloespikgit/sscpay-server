<?php

namespace Tests\Feature;

use App\Models\Carrier;
use App\Models\CombinedOrder;
use App\Models\Order;
use App\Models\OrderNotificationAttempt;
use App\Models\OrderShipmentSync;
use App\Services\MerchantShipmentSyncService;
use App\Services\OrderNotificationService;
use App\Services\OrderPaymentStatusService;
use App\Support\ShipmentSyncEndpoint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Sscpay\OpenCart\Gateway;
use Sscpay\OpenCart\PaymentState;
use Tests\Concerns\CreatesCombinedPayments;
use Tests\Support\OpenCartRepository;
use Tests\Support\OpenCartRuntime;
use Tests\TestCase;

require_once dirname(__DIR__).'/Support/OpenCartRuntime.php';

class OpenCartV2ContractTest extends TestCase
{
    use CreatesCombinedPayments;
    use RefreshDatabase;

    public static function addresses(): array
    {
        return [
            '3 PayPal accepts an Illinois code with an Alaska ZIP' => [3, 'paypal', 'shipping_', 'US', 'IL', '99504-0932'],
            '3 credit card CA billing' => [3, 'creditcard', 'payment_', 'CA', 'ON', 'K1A 0B1'],
            '4 PayPal accepts a BC code with an Ontario postal code' => [4, 'paypal', 'shipping_', 'CA', 'BC', 'K1A 0B1'],
            '4 credit card US billing' => [4, 'creditcard', 'payment_', 'US', 'AK', '99504-0932'],
            '3 PayPal US short ZIP' => [3, 'paypal', 'shipping_', 'US', 'IL', '0'],
            '3 credit card CA numeric postcode' => [3, 'creditcard', 'payment_', 'CA', 'ON', '01234'],
            '4 PayPal CA hyphenated postcode' => [4, 'paypal', 'shipping_', 'CA', 'BC', 'k1A-0b1'],
            '4 credit card US nonstandard ZIP' => [4, 'creditcard', 'payment_', 'US', 'AK', '99504-93'],
            '3 PayPal CA shipping without postcode' => [3, 'paypal', 'shipping_', 'CA', 'ON', null],
            '3 credit card US billing without postcode' => [3, 'creditcard', 'payment_', 'US', 'AK', null],
            '4 PayPal US shipping without postcode' => [4, 'paypal', 'shipping_', 'US', 'IL', null],
            '4 credit card CA billing without postcode' => [4, 'creditcard', 'payment_', 'CA', 'BC', null],
        ];
    }

    #[DataProvider('addresses')]
    public function test_state_422_leaves_checkout_editable_and_accepts_the_same_postcode_after_correction(
        int $major, string $channel, string $prefix, string $country, string $state, ?string $postcode,
    ): void {
        $this->setupCombinedPayments();
        URL::forceScheme('https');
        $method = $this->combinedMethod();
        $this->fakeCombinedGateway();
        $registry = OpenCartRuntime::registry($channel, $major);
        $registry->get('config')->values['payment_sscpay'.$channel.'_app_id'] = $this->application->app_id;
        $registry->get('config')->values['payment_sscpay'.$channel.'_api_key'] = $this->application->api_key;
        $registry->get('request')->get['sscpay_action'] = 'confirm';
        $model = $registry->get('model_checkout_order');
        $model->order['shipping_address_1'] = '';
        $model->order[$prefix.'address_1'] = '1 Main St';
        $model->order[$prefix.'city'] = $country === 'US' ? 'Anchorage' : 'Ottawa';
        $model->order[$prefix.'iso_code_2'] = $country;
        $model->order[$prefix.'zone'] = ['AK' => 'Alaska', 'IL' => 'Illinois', 'ON' => 'Ontario', 'BC' => 'British Columbia'][$state];
        $model->order[$prefix.'zone_code'] = 'XX';
        $model->order[$prefix.'postcode'] = $postcode ?? '';
        $repository = new OpenCartRepository;
        $gateway = new Gateway($registry, $major, $channel, $repository, function (string $url, array $headers, string $json) use (&$response, &$address): array {
            $address = json_decode($json, true)['shipping_address'];
            $response = $this->forwardToApi($url, $headers, $json);

            return ['status' => $response->getStatusCode(), 'body' => $response->getContent()];
        });

        $gateway->index();

        $response->assertUnprocessable()->assertJsonValidationErrors('shipping_address.state')
            ->assertJsonMissingValidationErrors('shipping_address.zip');
        $this->assertContains('HTTP/1.1 422', $registry->get('response')->headers);
        $message = json_decode($registry->get('response')->output, true)['error'];
        $this->assertSame($country === 'US' ? 'Select a valid US state or territory.' : 'Select a valid Canadian province or territory.', $message);
        $this->assertSame([], $model->histories);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('combined_orders', 0);
        $this->assertSame(0, $method->refresh()->consecutive_failed_times);
        Http::assertNothingSent();
        $reference = $repository->find(0, 42)['merchant_order_no'];

        $model->order[$prefix.'zone_code'] = $state;
        $gateway->confirm();

        $response->assertOk();
        $this->assertSame($postcode !== null, array_key_exists('zip', $address));
        $order = Order::sole();
        $this->assertSame($reference, $order->merchant_order_no);
        $this->assertSame($state, $order->shipping_state);
        $this->assertSame($postcode, $order->shipping_zip);
        $this->assertCount(1, $model->histories);
    }

    public static function discountedOrders(): array
    {
        return [
            '3 PayPal V1' => [3, 'paypal', false],
            '3 credit card V2' => [3, 'creditcard', true],
            '4 PayPal V2' => [4, 'paypal', true],
            '4 credit card V1' => [4, 'creditcard', false],
        ];
    }

    #[DataProvider('discountedOrders')]
    public function test_store_keeps_original_total_and_accepts_a_discounted_payment_once(int $major, string $channel, bool $v2): void
    {
        $this->setupCombinedPayments();
        $this->group->update(['is_combine_payment_enabled' => $v2]);
        $this->application->update(['is_auto_discount_enabled' => true]);
        $this->combinedMethod();
        $this->fakeCombinedGateway();
        URL::forceScheme('https');
        $registry = OpenCartRuntime::registry($channel, $major);
        $registry->get('config')->values['payment_sscpay'.$channel.'_app_id'] = $this->application->app_id;
        $registry->get('config')->values['payment_sscpay'.$channel.'_api_key'] = $this->application->api_key;
        $repository = new OpenCartRepository;
        $gateway = new Gateway($registry, $major, $channel, $repository, function (string $url, array $headers, string $json): array {
            $response = $this->forwardToApi($url, $headers, $json)->assertOk();

            return ['status' => $response->getStatusCode(), 'body' => $response->getContent()];
        });
        Http::fake([$gateway->url('notify') => Http::response('', 200)]);

        $gateway->confirm();
        $order = Order::sole();
        $this->assertNotSame('0.00', $order->auto_discount);
        $this->assertSame($order->amount, $repository->find(0, 42)['state']['payable_amount']);
        $gateway->confirm();
        $this->assertSame($order->amount, $repository->find(0, 42)['state']['remaining_amount']);
        app(OrderPaymentStatusService::class)->handle([
            's_order_id' => $order->gatewayOrderReference(), 'status' => 'paid',
            'amount' => $order->amount, 'currency' => $order->currency,
            'paid_at' => now()->toIso8601String(), 'updated_at' => now()->toIso8601String(),
        ]);
        $attempt = OrderNotificationAttempt::sole();
        app(OrderNotificationService::class)->attempt($attempt);
        $attempt->refresh();
        $this->assertSame($v2, isset($attempt->request_payload['event_id']));
        $gateway->notification('notify', $attempt->request_payload, $attempt->request_headers);
        $gateway->notification('notify', $attempt->request_payload, $attempt->request_headers);

        $record = $gateway->query($repository->find(0, 42));
        $this->assertSame('100.00', $record['amount']);
        $this->assertSame($order->amount, $record['state']['paid_amount']);
        $this->assertSame('completed', $record['state']['order_status']);
        $this->assertSame('paid', $record['state']['stage']);
        $this->assertCount(1, array_filter($registry->get('model_checkout_order')->histories, fn (array $history): bool => $history['status'] === 2));
    }

    public static function gateways(): array
    {
        return OpenCartGatewayTest::gateways() + [
            '3 PayPal with automatic discount' => [3, 'paypal', false, false, false, true],
            '4 credit card with automatic discount' => [4, 'creditcard', false, false, false, true],
            '3 PayPal with manual receipt' => [3, 'paypal', false, true],
            '3 credit card with manual receipt' => [3, 'creditcard', false, true],
            '4 PayPal with manual receipt' => [4, 'paypal', false, true],
            '4 credit card with manual receipt' => [4, 'creditcard', false, true],
            '3 PayPal with cancelled tail' => [3, 'paypal', false, true, true],
            '3 credit card with cancelled tail' => [3, 'creditcard', false, true, true],
            '4 PayPal with cancelled tail' => [4, 'paypal', false, true, true],
            '4 credit card with cancelled tail' => [4, 'creditcard', false, true, true],
        ];
    }

    public function test_an_old_unpaid_combined_order_is_cancelled_only_if_its_link_expired(): void
    {
        $this->setupCombinedPayments();

        foreach (['pending' => null, 'cancelled' => now()->subDay()] as $expected => $deadline) {
            $parent = $this->combinedParent(['platform' => 'opencart', 'created_at' => now()->subYear(), 'expires_at' => $deadline]);
            $record = [
                'merchant_order_no' => $parent->merchant_order_no, 'remote_order_no' => $parent->order_no,
                'currency' => $parent->currency, 'amount' => $parent->amount, 'state' => [],
            ];

            $body = $this->signedCombinedRequest('/api/order/query', ['order_no' => $parent->order_no])->assertOk()->json('data');
            $state = PaymentState::apply($record, $body, 'query');

            $this->assertSame($expected, $state['stage']);
            $this->assertFalse($state['paid_once']);
        }
    }

    public function test_chain_verification_and_review_keep_the_shared_store_payment_state_pending(): void
    {
        $this->setupCombinedPayments();
        $order = $this->makeOrder('CRYPTO-42', 'OC-42', ['payment_type' => 'crypto']);
        $record = [
            'merchant_order_no' => $order->merchant_order_no, 'remote_order_no' => $order->order_no,
            'currency' => $order->currency, 'amount' => $order->amount, 'state' => [],
        ];

        foreach (Order::CRYPTO_UNPAID_STATUSES as $status) {
            $order->update(['status' => $status]);
            $body = $this->signedCombinedRequest('/api/order/query', ['order_no' => $order->order_no])->assertOk()->json('data');
            $record['state'] = PaymentState::apply($record, $body, 'query');

            $this->assertSame('pending', $record['state']['stage']);
            $this->assertFalse($record['state']['paid_once']);
            $this->assertSame('0.00', $record['state']['paid_amount']);
        }
    }

    #[DataProvider('gateways')]
    public function test_the_shipped_client_creates_and_retries_an_actual_api_order_then_consumes_notifications_query_and_shipping(int $major, string $channel, bool $legacy = false, bool $manualTail = false, bool $pendingTail = false, bool $autoDiscount = false): void
    {
        $this->setupCombinedPayments();
        URL::forceScheme('https');
        $this->combinedMethod(overrides: ['max_amount_per_day' => '4000.00']);
        $this->fakeCombinedGateway();
        $this->createCombined(['merchant_order_no' => 'OTHER-UNPAID', 'subtotal' => '800.00', 'amount' => '800.00'])
            ->assertOk()->assertJsonPath('data.status', 'pending');
        $this->application->update(['is_auto_discount_enabled' => $autoDiscount]);
        $registry = OpenCartRuntime::registry($channel, $major);
        $customerIp = $major === 3 ? '198.51.100.25' : '2001:db8::25';
        $registry->get('request')->server += ['REMOTE_ADDR' => $customerIp, 'HTTP_X_FORWARDED_FOR' => '203.0.113.25'];
        if ($legacy) {
            $registry->get('session')->data['payment_method'] = 'sscpay'.$channel;
        }
        $prefix = 'payment_sscpay'.$channel.'_';
        $registry->get('config')->values[$prefix.'app_id'] = $this->application->app_id;
        $registry->get('config')->values[$prefix.'api_key'] = $this->application->api_key;
        $registry->get('model_checkout_order')->order['total'] = '4000.0000';
        $registry->get('db')->price = '4000.0000';
        $repository = new OpenCartRepository;
        $transport = function (string $url, array $headers, string $json): array {
            $response = $this->forwardToApi($url, $headers, $json)->assertOk();

            return ['status' => $response->getStatusCode(), 'body' => $response->getContent()];
        };
        $gateway = new Gateway($registry, $major, $channel, $repository, $transport);
        Http::fake([$gateway->url('notify') => Http::response('', 200)]);
        $gateway->confirm();
        $parent = CombinedOrder::sole();
        $this->assertSame($autoDiscount, $parent->auto_discount !== '0.00');
        $this->assertSame($customerIp, $parent->order_snapshot['checkout_customer_ip']);
        $this->assertSame('OC'.$major.'-0-42', $parent->merchant_order_no);
        $this->assertSame('opencart', $parent->platform);
        $gateway->confirm();
        $this->assertSame(1, CombinedOrder::count());
        while ($parent->refresh()->status !== 'paid') {
            $child = $this->payNextCombinedPart($parent, $manualTail, $pendingTail);
            if (! $child->isCombinedReceipt()) {
                $this->assertSame($customerIp, $child->checkout_customer_ip);
                Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/payment-plugin/v1/pay')
                    && $request['s_order_id'] === $child->gatewayOrderReference() && $request['customer_ip'] === $customerIp);
            }
            $attempt = OrderNotificationAttempt::latest('id')->firstOrFail();
            app(OrderNotificationService::class)->attempt($attempt);
            $attempt->refresh();
            $gateway->notification('notify', $attempt->request_payload, $attempt->request_headers);
            $gateway->notification('notify', $attempt->request_payload, $attempt->request_headers);
            $this->assertSame($parent->fresh()->status === 'paid', $repository->find(0, 42)['state']['paid_once']);
        }
        if ($manualTail) {
            $this->assertSame($parent->receipt->order->order_no, $attempt->request_payload['paid_order_no']);
        }
        $record = $gateway->query($repository->find(0, 42));
        $this->assertSame($parent->amount, $record['state']['paid_amount']);
        $this->assertSame('paid', $record['state']['stage']);
        $paidHistories = array_filter($registry->get('model_checkout_order')->histories, fn ($history) => $history['status'] === 2);
        $this->assertCount(1, $paidHistories);
        $payloads = PaymentState::shippingPayloads($record, ['logistics_company' => 'DHL', 'tracking_number' => 'REAL-TRACK', 'shipped_at' => now()->toIso8601String()]);
        $this->assertSame($pendingTail ? 1 : 0, $parent->children()->where('status', 'cancelled')->count());
        $this->assertSame($parent->children()->whereNotNull('paid_at')->pluck('merchant_order_no')->all(), array_column($payloads, 'merchant_order_no'));
        $endpoint = $gateway->url('shipment');
        $this->application->update(['is_shipment_sync_enabled' => true, 'shipment_sync_url' => $endpoint]);
        Carrier::create(['carrier_code' => 'DHL', 'carrier_name' => 'DHL', 'status' => Carrier::STATUS_ENABLED]);
        $this->mock(ShipmentSyncEndpoint::class)->shouldReceive('options')->with($endpoint)->andReturn([]);
        Http::fake([$endpoint => function (Request $request) use ($gateway) {
            $headers = [];
            foreach (['App-ID', 'Timestamp', 'X-Nonce'] as $header) {
                $headers[$header] = $request->header($header)[0];
            }
            $gateway->notification('shipment', $request->data(), $headers);

            return Http::response(['code' => 0, 'msg' => 'success']);
        }]);
        foreach ($payloads as $payload) {
            $gateway->client($gateway->settings())->request('ship', $payload);
            $sync = OrderShipmentSync::latest('id')->firstOrFail();
            app(MerchantShipmentSyncService::class)->attempt($sync->id, $this->merchant->id);
            $this->assertSame('success', $sync->fresh()->status);
        }
        $this->assertCount(1, $repository->find(0, 42)['state']['shipments']);
        $this->assertSame(2, $registry->get('model_checkout_order')->order['order_status_id']);
    }

    private function forwardToApi(string $url, array $headers, string $json): TestResponse
    {
        $parsedHeaders = [];
        foreach ($headers as $header) {
            [$key, $value] = explode(': ', $header, 2);
            $parsedHeaders[$key] = $value;
        }

        return $this->withHeaders($parsedHeaders)->postJson(parse_url($url, PHP_URL_PATH), json_decode($json, true));
    }
}
