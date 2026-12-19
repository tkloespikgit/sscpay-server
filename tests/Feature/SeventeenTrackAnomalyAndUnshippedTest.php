<?php

namespace Tests\Feature;

use App\Console\Commands\ReflagLogisticsTrackingAnomaliesCommand;
use App\Models\Carrier;
use App\Models\MerchantLogisticsTrackingSetting;
use App\Models\PaymentGroup;
use App\Models\SystemConfig;
use App\Models\TelegramBot;
use App\Services\LogisticsTracking\LogisticsTrackingSyncService;
use App\Services\OrderCreationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CreatesTestOrders;
use Tests\TestCase;

class SeventeenTrackAnomalyAndUnshippedTest extends TestCase
{
    use CreatesTestOrders;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createMerchantAndApplication();
        Carrier::create([
            'carrier_name' => 'UPS',
            'carrier_code' => 'ups',
            'status' => Carrier::STATUS_ENABLED,
        ]);
    }

    private function enablePlatformAndMerchantTracking(): void
    {
        SystemConfig::set('logistics_tracking.available_drivers', ['seventeen_track'], 'logistics');

        MerchantLogisticsTrackingSetting::query()->create([
            'merchant_id' => $this->merchant->id,
            'driver' => 'seventeen_track',
            'base_url' => 'https://api.17track.test/track/v2.4',
            'api_token' => 'merchant-api-token',
            'webhook_secret' => 'merchant-webhook-secret',
            'webhook_token' => 'wh-token-anomaly-test-aaaaaaaa',
        ]);
    }

    public function test_reflag_marks_fifteen_day_undelivered_and_five_day_stale_shipments(): void
    {
        // 无商户凭证：快照开启时仍可本地标异常，但不会边沿 poll。
        SystemConfig::set('logistics_tracking.available_drivers', ['seventeen_track'], 'logistics');

        $noDelivery = $this->makeOrder('SSC-15', 'M-15', [
            'status' => 'shipped',
            'logistics_tracking_enabled' => true,
        ]);
        $noDelivery->shipping()->create([
            'merchant_id' => $this->merchant->id,
            'logistics_company' => 'ups',
            'tracking_number' => '1Z-15',
            'shipped_at' => now()->subHours(LogisticsTrackingSyncService::NO_DELIVERY_HOURS + 1),
            'operator_id' => 0,
            'tracking_status' => 'InTransit',
            'tracking_last_event_at' => now()->subDay(),
        ]);

        $stale = $this->makeOrder('SSC-5', 'M-5', [
            'status' => 'shipped',
            'logistics_tracking_enabled' => true,
        ]);
        $stale->shipping()->create([
            'merchant_id' => $this->merchant->id,
            'logistics_company' => 'ups',
            'tracking_number' => '1Z-5',
            'shipped_at' => now()->subDays(7),
            'operator_id' => 0,
            'tracking_status' => 'InTransit',
            'tracking_last_event_at' => now()->subHours(LogisticsTrackingSyncService::STALE_EVENT_HOURS + 1),
        ]);

        $disabledSnapshot = $this->makeOrder('SSC-OFF', 'M-OFF', [
            'status' => 'shipped',
            'logistics_tracking_enabled' => false,
        ]);
        $disabledSnapshot->shipping()->create([
            'merchant_id' => $this->merchant->id,
            'logistics_company' => 'ups',
            'tracking_number' => '1Z-OFF',
            'shipped_at' => now()->subHours(LogisticsTrackingSyncService::NO_DELIVERY_HOURS + 1),
            'operator_id' => 0,
            'tracking_status' => 'InTransit',
            'tracking_last_event_at' => now()->subDay(),
        ]);

        $this->artisan('logistics-tracking:reflag-anomalies')->assertSuccessful();

        $this->assertTrue($noDelivery->fresh()->shipping->logistics_anomaly);
        $this->assertSame(LogisticsTrackingSyncService::ANOMALY_NO_DELIVERY, $noDelivery->fresh()->shipping->logistics_anomaly_reason);
        $this->assertTrue($stale->fresh()->shipping->logistics_anomaly);
        $this->assertSame(LogisticsTrackingSyncService::ANOMALY_STALE, $stale->fresh()->shipping->logistics_anomaly_reason);
        $this->assertFalse($disabledSnapshot->fresh()->shipping->logistics_anomaly);
        $this->assertNull($noDelivery->fresh()->shipping->tracking_last_polled_at);
        $this->assertNull($stale->fresh()->shipping->tracking_last_polled_at);
    }

    public function test_reflag_polls_once_on_anomaly_false_to_true_edge_when_gates_pass(): void
    {
        $this->enablePlatformAndMerchantTracking();

        Http::fake([
            'api.17track.test/*' => Http::response([
                'code' => 0,
                'data' => [
                    'accepted' => [[
                        'number' => '1Z-EDGE',
                        'carrier' => 100001,
                        'track_info' => [
                            'latest_status' => ['status' => 'InTransit', 'sub_status' => 'InTransit_Other'],
                            'latest_event' => [
                                'time_utc' => now()->subDays(6)->toIso8601String(),
                                'description' => 'Still in transit',
                            ],
                        ],
                    ]],
                    'rejected' => [],
                ],
            ]),
        ]);

        $order = $this->makeOrder('SSC-EDGE', 'M-EDGE', [
            'status' => 'shipped',
            'logistics_tracking_enabled' => true,
        ]);
        $order->shipping()->create([
            'merchant_id' => $this->merchant->id,
            'logistics_company' => 'ups',
            'tracking_number' => '1Z-EDGE',
            'shipped_at' => now()->subHours(LogisticsTrackingSyncService::NO_DELIVERY_HOURS + 1),
            'operator_id' => 0,
            'tracking_provider' => 'seventeen_track',
            'tracking_registered_at' => now()->subDays(16),
            'tracking_status' => 'InTransit',
            'tracking_last_event_at' => now()->subDay(),
            'logistics_anomaly' => false,
        ]);

        $this->artisan('logistics-tracking:reflag-anomalies')->assertSuccessful();

        $shipping = $order->fresh()->shipping;
        $this->assertTrue($shipping->logistics_anomaly);
        $this->assertNotNull($shipping->tracking_last_polled_at);
        $this->assertSame('Still in transit', $shipping->tracking_last_event_desc);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/gettrackinfo'));
    }

    public function test_poll_track_info_applies_snapshot_when_gates_pass(): void
    {
        $this->enablePlatformAndMerchantTracking();

        Http::fake([
            'api.17track.test/*' => Http::response([
                'code' => 0,
                'data' => [
                    'accepted' => [[
                        'number' => '1Z-POLL',
                        'carrier' => 100001,
                        'track_info' => [
                            'latest_status' => ['status' => 'InTransit', 'sub_status' => 'InTransit_Other'],
                            'latest_event' => [
                                'time_utc' => '2026-10-20T08:00:00Z',
                                'description' => 'Polled event',
                            ],
                        ],
                    ]],
                    'rejected' => [],
                ],
            ]),
        ]);

        $order = $this->makeOrder('SSC-POLL', 'M-POLL', [
            'status' => 'shipped',
            'logistics_tracking_enabled' => true,
        ]);
        $shipping = $order->shipping()->create([
            'merchant_id' => $this->merchant->id,
            'logistics_company' => 'ups',
            'tracking_number' => '1Z-POLL',
            'shipped_at' => now()->subDay(),
            'operator_id' => 0,
            'tracking_provider' => 'seventeen_track',
            'tracking_registered_at' => now()->subDay(),
        ]);

        $ok = app(LogisticsTrackingSyncService::class)->pollTrackInfo($shipping);

        $this->assertTrue($ok);
        $shipping->refresh();
        $this->assertSame('InTransit', $shipping->tracking_status);
        $this->assertSame('Polled event', $shipping->tracking_last_event_desc);
        $this->assertNotNull($shipping->tracking_last_polled_at);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/gettrackinfo'));
    }

    public function test_poll_track_info_skips_when_order_snapshot_disabled(): void
    {
        $this->enablePlatformAndMerchantTracking();
        Http::fake();

        $order = $this->makeOrder('SSC-POLL-OFF', 'M-POLL-OFF', [
            'status' => 'shipped',
            'logistics_tracking_enabled' => false,
        ]);
        $shipping = $order->shipping()->create([
            'merchant_id' => $this->merchant->id,
            'logistics_company' => 'ups',
            'tracking_number' => '1Z-POLL-OFF',
            'shipped_at' => now(),
            'operator_id' => 0,
        ]);

        $this->assertFalse(app(LogisticsTrackingSyncService::class)->pollTrackInfo($shipping));
        Http::assertNothingSent();
    }

    public function test_reflag_does_not_poll_when_already_anomaly(): void
    {
        $this->enablePlatformAndMerchantTracking();
        Http::fake();

        $order = $this->makeOrder('SSC-ALREADY', 'M-ALREADY', [
            'status' => 'shipped',
            'logistics_tracking_enabled' => true,
        ]);
        $order->shipping()->create([
            'merchant_id' => $this->merchant->id,
            'logistics_company' => 'ups',
            'tracking_number' => '1Z-ALREADY',
            'shipped_at' => now()->subHours(LogisticsTrackingSyncService::NO_DELIVERY_HOURS + 1),
            'operator_id' => 0,
            'tracking_status' => 'InTransit',
            'tracking_last_event_at' => now()->subDay(),
            'logistics_anomaly' => true,
            'logistics_anomaly_reason' => LogisticsTrackingSyncService::ANOMALY_NO_DELIVERY,
            'logistics_anomaly_at' => now()->subDay(),
        ]);

        $this->artisan('logistics-tracking:reflag-anomalies')->assertSuccessful();

        $this->assertTrue($order->fresh()->shipping->logistics_anomaly);
        $this->assertNull($order->fresh()->shipping->tracking_last_polled_at);
        Http::assertNothingSent();
    }

    public function test_reflag_cursor_advances_across_limited_batches(): void
    {
        SystemConfig::set('logistics_tracking.available_drivers', ['seventeen_track'], 'logistics');
        Cache::forget(ReflagLogisticsTrackingAnomaliesCommand::CURSOR_CACHE_KEY);

        $first = $this->makeOrder('SSC-C1', 'M-C1', [
            'status' => 'shipped',
            'logistics_tracking_enabled' => true,
        ]);
        $firstShipping = $first->shipping()->create([
            'merchant_id' => $this->merchant->id,
            'logistics_company' => 'ups',
            'tracking_number' => '1Z-C1',
            'shipped_at' => now()->subHours(LogisticsTrackingSyncService::NO_DELIVERY_HOURS + 1),
            'operator_id' => 0,
            'tracking_status' => 'InTransit',
            'tracking_last_event_at' => now()->subDay(),
        ]);

        $second = $this->makeOrder('SSC-C2', 'M-C2', [
            'status' => 'shipped',
            'logistics_tracking_enabled' => true,
        ]);
        $secondShipping = $second->shipping()->create([
            'merchant_id' => $this->merchant->id,
            'logistics_company' => 'ups',
            'tracking_number' => '1Z-C2',
            'shipped_at' => now()->subHours(LogisticsTrackingSyncService::NO_DELIVERY_HOURS + 1),
            'operator_id' => 0,
            'tracking_status' => 'InTransit',
            'tracking_last_event_at' => now()->subDay(),
        ]);

        $this->assertTrue($firstShipping->id < $secondShipping->id);

        $this->artisan('logistics-tracking:reflag-anomalies', ['--limit' => 1])->assertSuccessful();
        $this->assertTrue($first->fresh()->shipping->logistics_anomaly);
        $this->assertFalse($second->fresh()->shipping->logistics_anomaly);
        $this->assertSame($firstShipping->id, (int) Cache::get(ReflagLogisticsTrackingAnomaliesCommand::CURSOR_CACHE_KEY));

        $this->artisan('logistics-tracking:reflag-anomalies', ['--limit' => 1])->assertSuccessful();
        $this->assertTrue($second->fresh()->shipping->logistics_anomaly);
        $this->assertSame(0, (int) Cache::get(ReflagLogisticsTrackingAnomaliesCommand::CURSOR_CACHE_KEY, 0));
    }

    public function test_unshipped_overdue_command_sends_merchant_telegram_digest(): void
    {
        $this->app->setLocale('zh_CN');
        $this->travelTo('2026-11-04 12:00:00');
        config()->set('app.timezone', 'Asia/Shanghai');
        Http::preventStrayRequests();
        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]]),
        ]);

        TelegramBot::create([
            'merchant_id' => $this->merchant->id,
            'bot_token' => '123:ABC',
            'chat_id' => '-1001',
            'is_enabled' => true,
        ]);

        $this->makeOrder('SSC-OVER', 'M-OVER', [
            'status' => 'paid',
            'paid_at' => '2026-10-20 12:30:00',
            'transaction_id' => 'TX-OVER',
            'payment_method_id' => $this->makePaymentMethod('overdue-stripe')->id,
            'currency' => 'EUR',
            'amount' => '42.50',
        ]);
        $this->makeOrder('SSC-FRESH', 'M-FRESH', [
            'status' => 'paid',
            'paid_at' => now()->subHours(10),
        ]);

        $this->artisan('orders:notify-unshipped-overdue')->assertSuccessful();

        Http::assertSent(fn ($request) => str_contains($request->url(), 'api.telegram.org')
            && str_contains((string) $request['text'], 'SSC-OVER')
            && str_contains((string) $request['text'], 'M-OVER')
            && str_contains((string) $request['text'], 'TX-OVER')
            && str_contains((string) $request['text'], 'OVERDUE-STRIPE')
            && str_contains((string) $request['text'], '2026-10-20 12:30:00 CST')
            && str_contains((string) $request['text'], 'EUR 42.50')
            && ! str_contains((string) $request['text'], 'SSC-FRESH'));
    }

    public function test_unshipped_digest_splits_long_messages_and_includes_every_order_beyond_twenty(): void
    {
        $this->app->setLocale('zh_CN');
        $this->freezeTime();
        TelegramBot::create([
            'merchant_id' => $this->merchant->id,
            'bot_token' => '123:ABC',
            'chat_id' => '-1001',
            'is_enabled' => true,
        ]);
        Http::preventStrayRequests();
        Http::fake(['api.telegram.org/bot123:ABC/sendMessage' => Http::response(['ok' => true])]);
        for ($index = 1; $index <= 25; $index++) {
            $this->makeOrder('SSC-BULK-'.$index, 'M-BULK-'.$index, [
                'status' => 'paid',
                'paid_at' => now()->subDays(12),
                'transaction_id' => str_repeat('T', 60).'TX-BULK-'.$index,
            ]);
        }

        $this->artisan('orders:notify-unshipped-overdue')->assertSuccessful();

        $requests = Http::recorded(fn ($request): bool => str_contains($request->url(), 'api.telegram.org/'));
        $this->assertGreaterThan(1, $requests->count());
        $messages = $requests->map(fn ($record): string => $record[0]['text']);
        foreach ($messages as $message) {
            $this->assertLessThanOrEqual(4000, mb_strlen($message));
        }
        $text = $messages->implode("\n");
        for ($index = 1; $index <= 25; $index++) {
            $this->assertStringContainsString('TX-BULK-'.$index."\n", $text);
        }
    }

    public function test_order_creation_snapshots_application_logistics_tracking_flag(): void
    {
        $this->makePaymentMethod('snap')->update(['fee_percent' => '0.00']);
        PaymentGroup::create([
            'merchant_id' => $this->merchant->id,
            'group_key' => 'default',
            'group_name' => 'Default',
            'is_active' => true,
        ]);
        Http::fake(['*' => Http::response(['code' => 0, 'data' => ['pay_url' => 'https://pay.example/test', 'wp_order_id' => 1]])]);

        $payload = [
            'merchant_order_no' => 'SNAP-ON',
            'currency' => 'USD',
            'group_key' => 'default',
            'payment_method_key' => 'snap',
            'subtotal' => '100.00',
            'discount' => '0.00',
            'shipping_fee' => '0.00',
            'tax' => '0.00',
            'amount' => '100.00',
            'customer_first_name' => 'John',
            'customer_last_name' => 'Doe',
            'customer_email' => 'john@example.com',
            'customer_phone' => null,
            'shipping_address_line1' => '123 Main St',
            'shipping_city' => 'City',
            'shipping_country' => 'US',
            'shipping_state' => 'MA',
            'shipping_zip' => '02108',
            'notify_url' => 'https://shop.example.com/notify',
            'return_url' => 'https://shop.example.com/return',
            'cancel_url' => 'https://shop.example.com/cancel',
            'items' => [[
                'product_id' => '1',
                'product_url' => 'https://shop.example.com/product/1',
                'product_name' => 'Product',
                'unit_price' => '100.00',
                'quantity' => 1,
            ]],
        ];

        $this->application->update(['is_logistics_tracking_enabled' => true]);
        $enabled = app(OrderCreationService::class)->createOrder($payload, $this->merchant, $this->application, 'api');
        $this->assertTrue($enabled->logistics_tracking_enabled);

        $this->application->update(['is_logistics_tracking_enabled' => false]);
        $payload['merchant_order_no'] = 'SNAP-OFF';
        $disabled = app(OrderCreationService::class)->createOrder($payload, $this->merchant, $this->application, 'api');
        $this->assertFalse($disabled->logistics_tracking_enabled);
        $this->assertTrue($enabled->fresh()->logistics_tracking_enabled);
    }
}
