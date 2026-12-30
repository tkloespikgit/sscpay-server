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
use Illuminate\Container\Container;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use PaymentGatewayAggregator\Core\OrderManager;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use Tests\Concerns\CreatesCombinedPayments;
use Tests\TestCase;

class WordPressV2ContractTest extends TestCase
{
    use CreatesCombinedPayments;
    use RefreshDatabase;

    public static function channels(): array
    {
        return ['PayPal' => ['paypal'], 'Credit card' => ['creditcard']];
    }

    #[DataProvider('channels')]
    public function test_an_old_unpaid_combined_order_is_cancelled_only_if_its_link_expired(string $channel): void
    {
        $gateway = $this->setupStorefront($channel);
        $state = 'SSCPay_'.ucfirst($channel).'_Order_State';

        foreach (['pending' => null, 'cancelled' => now()->subDay()] as $expected => $deadline) {
            $parent = $this->combinedParent(['created_at' => now()->subYear(), 'expires_at' => $deadline]);
            $storeOrder = new \WC_Order(42, $gateway->id, $parent->amount);
            $storeOrder->meta = ['_sscpay_merchant_order_no' => $parent->merchant_order_no, '_sscpay_order_no' => $parent->order_no];
            $storeOrder->save();

            $body = $this->signedCombinedRequest('/api/order/query', ['order_no' => $parent->order_no])->assertOk()->json('data');
            $result = $this->pluginCall(fn () => $state::apply($gateway, $storeOrder, $body, 'query'));

            $this->assertNotInstanceOf(\WP_Error::class, $result);
            $this->assertSame($expected, wc_get_order(42)->status);
            $this->assertSame(0, wc_get_order(42)->paidCalls);
        }
    }

    #[DataProvider('channels')]
    public function test_chain_verification_and_review_keep_the_store_order_unpaid(string $channel): void
    {
        $this->setupCombinedPayments();
        $order = $this->makeOrder('CRYPTO-42', 'WC-42', ['payment_type' => 'crypto']);
        require_once dirname(__DIR__).'/Support/WordPressRuntime.php';
        $GLOBALS['wordpress_orders'] = [];
        $GLOBALS['wpdb'] = new \WordPressTestDatabase;
        $prefix = 'SSCPay_'.ucfirst($channel);
        $gateway = (new ReflectionClass($prefix.'_Gateway'))->newInstanceWithoutConstructor();
        $gateway->id = 'sscpay_'.$channel;
        $storeOrder = new \WC_Order(42, $gateway->id, '100.00');
        $storeOrder->meta = ['_sscpay_merchant_order_no' => $order->merchant_order_no, '_sscpay_order_no' => $order->order_no];
        $storeOrder->save();
        $state = $prefix.'_Order_State';

        foreach (Order::CRYPTO_UNPAID_STATUSES as $status) {
            $order->update(['status' => $status]);
            $body = $this->signedCombinedRequest('/api/order/query', ['order_no' => $order->order_no])->assertOk()->json('data');
            $result = $this->pluginCall(fn () => $state::apply($gateway, wc_get_order(42), $body, 'query'));

            $this->assertNotInstanceOf(\WP_Error::class, $result);
            $this->assertTrue(wc_get_order(42)->has_status('pending'));
            $this->assertSame(0, wc_get_order(42)->paidCalls);
        }
    }

    private function setupStorefront(string $channel): object
    {
        $this->setupCombinedPayments();
        $this->group->update(['is_combine_payment_enabled' => false]);
        $this->combinedMethod();
        URL::forceScheme('https');
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.15']);

        require_once dirname(__DIR__).'/Support/WordPressRuntime.php';
        $GLOBALS['wordpress_orders'] = $GLOBALS['wordpress_transients'] = $GLOBALS['wordpress_gateways'] = $GLOBALS['wordpress_notices'] = [];
        $GLOBALS['wpdb'] = new \WordPressTestDatabase;
        $prefix = 'SSCPay_'.ucfirst($channel);
        $gateway = (new ReflectionClass($prefix.'_Gateway'))->newInstanceWithoutConstructor();
        $gateway->id = 'sscpay_'.$channel;
        $gateway->settings = [
            'testmode' => 'no', 'live_base_url' => 'https://system.example.test',
            'live_app_id' => $this->application->app_id, 'live_api_key' => $this->application->api_key,
            'group_key' => $this->group->group_key,
        ];
        $storeOrder = new class(42, $gateway->id) extends \WC_Order
        {
            public string $country = 'US';

            public string $state = 'AK';

            public string $postcode = '99504';

            public function __call(string $method, array $args): mixed
            {
                return match ($method) {
                    'get_billing_first_name' => 'Jane',
                    'get_billing_last_name' => 'Doe',
                    'get_billing_email' => 'jane@example.com',
                    'get_billing_address_1' => '1 Main St',
                    'get_billing_city' => $this->country === 'US' ? 'Anchorage' : 'Ottawa',
                    'get_billing_country' => $this->country,
                    'get_billing_state' => $this->state,
                    'get_billing_postcode' => $this->postcode,
                    default => parent::__call($method, $args),
                };
            }
        };
        $storeOrder->set_customer_ip_address('203.0.113.42');
        $storeOrder->save();

        return $gateway;
    }

    /** @return array{array, TestResponse, array} */
    private function processStorefrontPayment(object $gateway, string $customerIp = '198.51.100.42'): array
    {
        $previousTransport = $GLOBALS['wordpress_http'] ?? null;
        $GLOBALS['wordpress_http'] = function (string $url, array $args) use ($customerIp, &$response, &$body): array {
            $body = json_decode($args['body'], true);
            $this->assertSame($customerIp, $body['customer_ip']);
            $container = Container::getInstance();
            Container::setInstance($this->app);
            try {
                $response = $this->postJson(parse_url($url, PHP_URL_PATH), $body, $args['headers']);

                return ['response' => ['code' => $response->getStatusCode()], 'body' => $response->getContent()];
            } finally {
                Container::setInstance($container);
            }
        };
        $server = $_SERVER;
        $_SERVER['REMOTE_ADDR'] = $customerIp;
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.43';
        try {
            $result = $this->pluginCall(fn () => $gateway->process_payment(42));

            return [$result, $response, $body];
        } finally {
            $_SERVER = $server;
            if ($previousTransport === null) {
                unset($GLOBALS['wordpress_http']);
            } else {
                $GLOBALS['wordpress_http'] = $previousTransport;
            }
        }
    }

    #[DataProvider('channels')]
    public function test_storefront_checkout_sends_the_browser_address_to_the_receiving_woo_order(string $channel): void
    {
        $gateway = $this->setupStorefront($channel);
        $customerIp = $channel === 'paypal' ? '198.51.100.42' : '2001:db8::42';
        require_once base_path('plugins/merchant/sscpay-gateway-aggregator/src/Core/OrderManager.php');
        Http::fake(['https://shop.example.com/wp-json/payment-plugin/v1/pay*' => function (Request $request) {
            $body = $request->data();
            $remoteOrderId = OrderManager::createOrder(array_replace($body, ['items' => []]));

            return Http::response(['code' => 0, 'data' => ['pay_url' => 'https://pay.example.com/session', 'wp_order_id' => $remoteOrderId]]);
        }]);

        [$result, $response] = $this->processStorefrontPayment($gateway, $customerIp);

        $response->assertOk();
        $this->assertSame('success', $result['result']);
        $order = Order::sole();
        $this->assertSame($customerIp, $order->checkout_customer_ip);
        $this->assertSame('192.0.2.15', $order->customer_ip);
        $this->assertSame($customerIp, wc_get_order($order->wp_order_id)->get_customer_ip_address());
    }

    #[DataProvider('channels')]
    public function test_checkout_query_and_signed_notification_use_the_applications_discount(string $channel): void
    {
        $gateway = $this->setupStorefront($channel);
        $GLOBALS['wordpress_gateways'][$gateway->id] = $gateway;
        $this->application->update(['is_auto_discount_enabled' => true]);
        $this->fakeCombinedGateway();
        Http::fake([$gateway->get_notify_url() => Http::response('', 200)]);

        [$result, $response, $body] = $this->processStorefrontPayment($gateway);

        $this->assertArrayNotHasKey('auto_discount', $body);
        $this->assertSame('success', $result['result']);
        $order = Order::sole();
        $response->assertOk()->assertJsonPath('data.original_amount', '100.00')
            ->assertJsonPath('data.auto_discount_amount', $order->auto_discount)
            ->assertJsonPath('data.amount', $order->amount);
        $this->assertSame('pending', wc_get_order(42)->status);

        $prefix = 'SSCPay_'.ucfirst($channel);
        $state = $prefix.'_Order_State';
        $query = $this->signedCombinedRequest('/api/order/query', ['order_no' => $order->order_no])->assertOk()->json('data');
        $this->assertNotInstanceOf(\WP_Error::class, $this->pluginCall(fn () => $state::apply($gateway, wc_get_order(42), $query, 'query')));
        $this->assertSame(0, wc_get_order(42)->paidCalls);

        app(OrderPaymentStatusService::class)->handle([
            's_order_id' => $order->gatewayOrderReference(), 'status' => 'paid',
            'amount' => $order->amount, 'currency' => $order->currency,
            'paid_at' => now()->toIso8601String(), 'updated_at' => now()->toIso8601String(),
        ]);
        $attempt = OrderNotificationAttempt::sole();
        app(OrderNotificationService::class)->attempt($attempt);
        $headers = $attempt->refresh()->request_headers;
        $webhook = $prefix.'_Webhook';
        $this->assertTrue($this->pluginCall(fn () => $webhook::instance()->process_notification(
            $attempt->request_payload, $headers['App-ID'], $headers['Timestamp'], $headers['X-Nonce'],
        )));
        $this->assertSame(1, wc_get_order(42)->paidCalls);
        $this->assertSame('100.00', wc_get_order(42)->get_total());
    }

    #[DataProvider('channels')]
    public function test_checkout_omits_a_blank_postcode_and_starts_payment(string $channel): void
    {
        $gateway = $this->setupStorefront($channel);
        $this->fakeCombinedGateway();
        $storeOrder = wc_get_order(42);
        $storeOrder->postcode = '';
        $storeOrder->save();

        [$result, $response, $body] = $this->processStorefrontPayment($gateway);

        $this->assertArrayNotHasKey('zip', $body['shipping_address']);
        $response->assertOk();
        $this->assertSame('success', $result['result']);
        $this->assertSame('pending', wc_get_order(42)->status);
        $this->assertNull(Order::sole()->shipping_zip);
        Http::assertSent(fn (Request $request): bool => $request['shipping_address']['zip'] === null);
    }

    public static function storefrontAddresses(): array
    {
        $cases = [];
        foreach (self::channels() as $label => [$channel]) {
            $cases[$label.' US'] = [$channel, 'US', 'IL', '99504-0932', '美国州代码'];
            $cases[$label.' US nonstandard ZIP'] = [$channel, 'US', 'IL', '0', '美国州代码'];
            $cases[$label.' Canada'] = [$channel, 'CA', 'BC', 'K1A 0B1', '加拿大省或地区代码'];
            $cases[$label.' Canada nonstandard postcode'] = [$channel, 'CA', 'BC', 'local-123', '加拿大省或地区代码'];
        }

        return $cases;
    }

    #[DataProvider('storefrontAddresses')]
    public function test_checkout_reports_only_the_invalid_state_for_422_and_preserves_the_postcode_on_retry(
        string $channel, string $country, string $state, string $postcode, string $stateLabel,
    ): void {
        $gateway = $this->setupStorefront($channel);
        $this->fakeCombinedGateway();
        $storeOrder = wc_get_order(42);
        $storeOrder->country = $country;
        $storeOrder->state = 'ZZ';
        $storeOrder->postcode = $postcode;
        $storeOrder->save();

        [$result, $response] = $this->processStorefrontPayment($gateway);

        $response->assertUnprocessable()->assertOnlyJsonValidationErrors(['shipping_address.state']);
        $this->assertSame(['result' => 'failure'], $result);
        $notice = $GLOBALS['wordpress_notices']['error'][0];
        $this->assertStringContainsString($stateLabel, $notice);
        $this->assertStringNotContainsString('邮编', $notice);
        $this->assertStringNotContainsString('匹配', $notice);
        $this->assertStringNotContainsString('shipping_address', $notice);
        $this->assertDatabaseCount('orders', 0);
        Http::assertNothingSent();

        $storeOrder = wc_get_order(42);
        $number = $storeOrder->get_meta('_sscpay_merchant_order_no');
        $this->assertNotEmpty($number);
        $this->assertSame('', $storeOrder->get_meta('_sscpay_payment_url'));
        $storeOrder->state = $state;
        $storeOrder->save();
        [$result, $response, $body] = $this->processStorefrontPayment($gateway);

        $response->assertOk()->assertJsonPath('data.merchant_order_no', $number);
        $this->assertSame('success', $result['result']);
        $this->assertSame($postcode, $body['shipping_address']['zip']);
        $this->assertSame($postcode, Order::sole()->shipping_zip);
        Http::assertSent(fn (Request $request): bool => $request['shipping_address']['state'] === $state
            && $request['shipping_address']['zip'] === $postcode);
    }

    public function test_receiving_woo_order_does_not_record_the_api_peer_when_older_systems_omit_the_address(): void
    {
        require_once dirname(__DIR__).'/Support/WordPressRuntime.php';
        require_once base_path('plugins/merchant/sscpay-gateway-aggregator/src/Core/OrderManager.php');
        $GLOBALS['wordpress_orders'] = [];

        $remoteOrderId = OrderManager::createOrder([
            's_order_id' => 'LEGACY-001', 'amount' => '100.00', 'currency' => 'USD', 'payment_method' => 'stripe',
            'customer' => ['name' => 'Jane Doe', 'email' => 'jane@example.com'],
            'billing_address' => [], 'shipping_address' => [], 'items' => [],
        ]);

        $this->assertSame('', wc_get_order($remoteOrderId)->get_customer_ip_address());
    }

    public static function paymentScenarios(): array
    {
        return self::channels() + [
            'PayPal with manual receipt' => ['paypal', true],
            'Credit card with manual receipt' => ['creditcard', true],
            'PayPal with cancelled tail' => ['paypal', true, true],
            'Credit card with cancelled tail' => ['creditcard', true, true],
            'PayPal with automatic discount' => ['paypal', false, false, true],
            'Credit card with automatic discount' => ['creditcard', false, false, true],
        ];
    }

    #[DataProvider('paymentScenarios')]
    public function test_actual_server_create_notifications_query_and_shipping_match_the_shipped_plugin(
        string $channel, bool $manualTail = false, bool $pendingTail = false, bool $autoDiscount = false,
    ): void {
        $this->setupCombinedPayments();
        $this->combinedMethod(overrides: ['max_amount_per_day' => '4000.00']);
        $this->fakeCombinedGateway();
        $this->createCombined(['merchant_order_no' => 'OTHER-UNPAID', 'subtotal' => '800.00', 'amount' => '800.00'])
            ->assertOk()->assertJsonPath('data.status', 'pending');
        $created = $this->createCombined($autoDiscount ? ['auto_discount' => true] : [])->assertOk()->json('data');
        $parent = CombinedOrder::sole();
        if ($autoDiscount) {
            $this->assertSame('4000.00', $created['original_amount']);
            $this->assertSame($parent->auto_discount, $created['auto_discount_amount']);
        }
        require_once dirname(__DIR__).'/Support/WordPressRuntime.php';
        $GLOBALS['wordpress_orders'] = $GLOBALS['wordpress_transients'] = $GLOBALS['wordpress_gateways'] = [];
        $GLOBALS['wpdb'] = new \WordPressTestDatabase;
        $prefix = 'SSCPay_'.ucfirst($channel);
        $gateway = (new ReflectionClass($prefix.'_Gateway'))->newInstanceWithoutConstructor();
        $gateway->id = 'sscpay_'.$channel;
        $gateway->settings = ['live_app_id' => $this->application->app_id, 'live_api_key' => $this->application->api_key, 'order_prefix' => 'WC'];
        $GLOBALS['wordpress_gateways'][$gateway->id] = $gateway;
        $storeOrder = new \WC_Order(42, 'sscpay_'.$channel, '4000.00');
        $storeOrder->meta = ['_sscpay_merchant_order_no' => $parent->merchant_order_no, '_sscpay_order_no' => $parent->order_no];
        $storeOrder->save();
        $state = $prefix.'_Order_State';
        $this->pluginCall(fn () => $state::apply($gateway, $storeOrder, $created, 'create'));
        $this->assertSame(0, wc_get_order(42)->get_meta('_sscpay_payment_progress')['version']);
        $firstEvent = null;
        while ($parent->refresh()->status !== 'paid') {
            $this->payNextCombinedPart($parent, $manualTail, $pendingTail);
            $attempt = OrderNotificationAttempt::latest('id')->firstOrFail();
            app(OrderNotificationService::class)->attempt($attempt);
            $attempt->refresh();
            $firstEvent ??= $attempt;
            $webhook = $prefix.'_Webhook';
            $headers = $attempt->request_headers;
            $result = $this->pluginCall(fn () => $webhook::instance()->process_notification(
                $attempt->request_payload, $headers['App-ID'], $headers['Timestamp'], $headers['X-Nonce'],
            ));
            $this->assertNotInstanceOf(\WP_Error::class, $result);
            $this->assertSame($parent->fresh()->status === 'paid', wc_get_order(42)->is_paid());
        }
        if ($manualTail) {
            $this->assertSame($parent->receipt->order->order_no, $attempt->request_payload['paid_order_no']);
        }
        $this->assertSame(1, wc_get_order(42)->paidCalls);
        $query = $this->signedCombinedRequest('/api/order/query', ['order_no' => $parent->order_no, 'merchant_order_no' => $parent->merchant_order_no])->assertOk()->json('data');
        $this->pluginCall(fn () => $state::apply($gateway, wc_get_order(42), $query, 'query'));
        $this->assertSame(1, wc_get_order(42)->paidCalls);
        $this->pluginCall(fn () => $state::apply($gateway, wc_get_order(42), $firstEvent->request_payload, 'query'));
        $this->assertSame($parent->version, wc_get_order(42)->get_meta('_sscpay_payment_progress')['version']);
        $payloads = $state::shipping_payloads(wc_get_order(42), ['logistics_company' => 'DHL', 'tracking_number' => 'REAL-TRACKING', 'shipped_at' => now()->toIso8601String()]);
        $this->assertSame($pendingTail ? 1 : 0, $parent->children()->where('status', 'cancelled')->count());
        $this->assertSame($parent->children()->whereNotNull('paid_at')->pluck('merchant_order_no')->all(), array_column($payloads, 'merchant_order_no'));
        $endpoint = 'https://shop.example.com/wc-api/sscpay_'.$channel.'_shipment/';
        $this->application->update(['is_shipment_sync_enabled' => true, 'shipment_sync_url' => $endpoint]);
        Carrier::create(['carrier_code' => 'DHL', 'carrier_name' => 'DHL', 'status' => Carrier::STATUS_ENABLED]);
        $this->mock(ShipmentSyncEndpoint::class)->shouldReceive('options')->with($endpoint)->andReturn([]);
        $webhook = $prefix.'_Webhook';
        Http::fake([$endpoint => function (Request $request) use ($webhook) {
            $result = $this->pluginCall(fn () => $webhook::instance()->process_shipment(
                $request->data(), $request->header('App-ID')[0], $request->header('Timestamp')[0], $request->header('X-Nonce')[0],
            ));
            $this->assertNotInstanceOf(\WP_Error::class, $result);

            return Http::response(['code' => 0, 'msg' => 'success']);
        }]);
        foreach ($payloads as $payload) {
            $this->signedCombinedRequest('/api/order/ship', $payload)->assertOk();
            $sync = OrderShipmentSync::latest('id')->firstOrFail();
            app(MerchantShipmentSyncService::class)->attempt($sync->id, $this->merchant->id);
            $this->assertSame('success', $sync->fresh()->status);
        }
        $this->assertCount(1, wc_get_order(42)->get_meta('_sscpay_shipments'));
        $this->assertSame(1, wc_get_order(42)->paidCalls);
    }

    private function pluginCall(callable $callback): mixed
    {
        $previous = Container::getInstance();
        $container = new Container;
        $container->instance('translator', new class
        {
            public function get(string $message, mixed $domain = [], ?string $locale = null): string
            {
                return $message;
            }
        });
        Container::setInstance($container);
        try {
            return $callback();
        } finally {
            Container::setInstance($previous);
        }
    }
}
