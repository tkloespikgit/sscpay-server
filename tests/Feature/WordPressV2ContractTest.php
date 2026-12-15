<?php

namespace Tests\Feature;

use App\Models\Carrier;
use App\Models\CombinedOrder;
use App\Models\Order;
use App\Models\OrderNotificationAttempt;
use App\Models\OrderShipmentSync;
use App\Services\MerchantShipmentSyncService;
use App\Services\OrderNotificationService;
use App\Support\ShipmentSyncEndpoint;
use Illuminate\Container\Container;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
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

    #[DataProvider('channels')]
    public function test_storefront_checkout_sends_the_browser_address_to_the_receiving_woo_order(string $channel): void
    {
        $this->setupCombinedPayments();
        $this->group->update(['is_combine_payment_enabled' => false]);
        $this->combinedMethod();
        URL::forceScheme('https');
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.15']);

        require_once dirname(__DIR__).'/Support/WordPressRuntime.php';
        require_once base_path('plugins/merchant/sscpay-gateway-aggregator/src/Core/OrderManager.php');
        $GLOBALS['wordpress_orders'] = $GLOBALS['wordpress_transients'] = $GLOBALS['wordpress_gateways'] = [];
        $GLOBALS['wpdb'] = new \WordPressTestDatabase;
        $prefix = 'SSCPay_'.ucfirst($channel);
        $gateway = (new ReflectionClass($prefix.'_Gateway'))->newInstanceWithoutConstructor();
        $gateway->id = 'sscpay_'.$channel;
        $gateway->settings = [
            'testmode' => 'no', 'live_base_url' => 'https://system.example.test',
            'live_app_id' => $this->application->app_id, 'live_api_key' => $this->application->api_key,
            'group_key' => $this->group->group_key,
        ];
        $customerIp = $channel === 'paypal' ? '198.51.100.42' : '2001:db8::42';
        $storeOrder = new class(42, $gateway->id) extends \WC_Order
        {
            public function __call(string $method, array $args): mixed
            {
                return match ($method) {
                    'get_billing_first_name' => 'Jane',
                    'get_billing_last_name' => 'Doe',
                    'get_billing_email' => 'jane@example.com',
                    'get_billing_address_1' => '1 Main St',
                    'get_billing_city' => 'City',
                    'get_billing_country' => 'US',
                    default => parent::__call($method, $args),
                };
            }
        };
        $storeOrder->set_customer_ip_address('203.0.113.42');
        $storeOrder->save();
        $previousTransport = $GLOBALS['wordpress_http'] ?? null;
        $GLOBALS['wordpress_http'] = function (string $url, array $args) use ($customerIp): array {
            $body = json_decode($args['body'], true);
            $this->assertSame($customerIp, $body['customer_ip']);
            $container = Container::getInstance();
            Container::setInstance($this->app);
            try {
                $response = $this->postJson(parse_url($url, PHP_URL_PATH), $body, $args['headers']);
                $response->assertOk();

                return ['response' => ['code' => $response->getStatusCode()], 'body' => $response->getContent()];
            } finally {
                Container::setInstance($container);
            }
        };
        Http::fake(['https://shop.example.com/wp-json/payment-plugin/v1/pay*' => function (Request $request) {
            $body = $request->data();
            $remoteOrderId = OrderManager::createOrder(array_replace($body, ['items' => []]));

            return Http::response(['code' => 0, 'data' => ['pay_url' => 'https://pay.example.com/session', 'wp_order_id' => $remoteOrderId]]);
        }]);

        $server = $_SERVER;
        $_SERVER['REMOTE_ADDR'] = $customerIp;
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.43';
        try {
            $result = $this->pluginCall(fn () => $gateway->process_payment(42));
        } finally {
            $_SERVER = $server;
            if ($previousTransport === null) {
                unset($GLOBALS['wordpress_http']);
            } else {
                $GLOBALS['wordpress_http'] = $previousTransport;
            }
        }

        $this->assertSame('success', $result['result']);
        $order = Order::sole();
        $this->assertSame($customerIp, $order->checkout_customer_ip);
        $this->assertSame('192.0.2.15', $order->customer_ip);
        $this->assertSame($customerIp, wc_get_order($order->wp_order_id)->get_customer_ip_address());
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
        ];
    }

    #[DataProvider('paymentScenarios')]
    public function test_actual_server_create_notifications_query_and_shipping_match_the_shipped_plugin(string $channel, bool $manualTail = false, bool $pendingTail = false): void
    {
        $this->setupCombinedPayments();
        $this->combinedMethod(overrides: ['max_amount_per_day' => '4000.00']);
        $this->fakeCombinedGateway();
        $this->createCombined(['merchant_order_no' => 'OTHER-UNPAID', 'subtotal' => '800.00', 'amount' => '800.00'])
            ->assertOk()->assertJsonPath('data.status', 'pending');
        $created = $this->createCombined()->assertOk()->json('data');
        $parent = CombinedOrder::sole();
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
