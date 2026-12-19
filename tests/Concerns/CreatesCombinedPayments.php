<?php

namespace Tests\Concerns;

use App\Models\Application;
use App\Models\CombinedOrder;
use App\Models\Order;
use App\Models\PaymentGroup;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Services\CombinedOrderService;
use App\Services\CombinedReceiptService;
use App\Services\OrderItemService;
use App\Services\OrderPaymentStatusService;
use App\Support\Permissions;
use App\Support\SignatureCanonicalizer;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Random\Engine\Mt19937;
use Random\Randomizer;

trait CreatesCombinedPayments
{
    use CreatesTestOrders;

    protected PaymentGroup $group;

    protected function setupCombinedPayments(): void
    {
        $this->createMerchantAndApplication();
        $this->group = PaymentGroup::create([
            'merchant_id' => $this->merchant->id, 'group_key' => 'combine',
            'group_name' => 'Combined payments', 'is_active' => true,
            'is_combine_payment_enabled' => true, 'max_combined_amount' => '10000.00',
        ]);
        config(['payment_gateway.retry_times' => 1]);
        $this->app->instance(Randomizer::class, new Randomizer(new Mt19937(0)));
        Queue::fake();
        Http::preventStrayRequests();
    }

    protected function combinedMethod(string $code = 'card', string $limit = '800.00', array $overrides = []): PaymentMethod
    {
        $method = $this->makePaymentMethod($code);
        $method->update(array_merge([
            'max_amount_per_transaction' => $limit, 'payment_config_id' => 11,
        ], $overrides));
        $this->group->paymentMethods()->attach($method->id, ['priority' => 100]);

        return $method;
    }

    protected function combinedParent(array $overrides = []): CombinedOrder
    {
        return CombinedOrder::factory()->forApplicationGroup($this->application, $this->group)->create($overrides);
    }

    protected function createCombined(array $overrides = []): TestResponse
    {
        return $this->signedCombinedRequest('/api/order/create', $this->combinedCreationBody($overrides));
    }

    protected function payNextCombinedPart(CombinedOrder $parent, bool $manualTail, bool $pendingTail = false): Order
    {
        $payments = app(CombinedOrderService::class);
        $quote = $payments->quote($parent);
        if ($manualTail && bccomp($quote['amount'], $parent->remaining_amount, 2) === 0) {
            if ($pendingTail) {
                $attempt = $payments->pay($parent, $quote['id']);
                $parent->refresh();
                Http::fake(['*/order-query*' => Http::response(['code' => 0, 'data' => [
                    's_order_id' => $attempt->gatewayOrderReference(), 'status' => 'pending',
                    'amount' => $attempt->amount, 'currency' => $attempt->currency,
                ]])]);
            }
            $auth = app(AppAuthentication::class);
            $user = User::factory()->create(['merchant_id' => $parent->merchant_id, 'is_super_admin' => false]);
            $user->givePermissionTo([Permissions::COMBINED_ORDERS_VIEW, Permissions::COMBINED_ORDERS_CONFIRM]);
            $user->saveAppAuthenticationSecret($auth->generateSecret());

            return app(CombinedReceiptService::class)->confirm($user, $parent, [
                'source' => 'merchant', 'reference' => 'EXTERNAL-42', 'reason' => 'Paid separately',
                'version' => $parent->version, 'mfa_code' => $auth->getCurrentCode($user, $user->getAppAuthenticationSecret()),
            ])->order;
        }

        $child = $payments->pay($parent, $quote['id']);
        app(OrderPaymentStatusService::class)->handle([
            's_order_id' => $child->gatewayOrderReference(), 'status' => 'paid',
            'amount' => $child->amount, 'currency' => $child->currency,
            'paid_at' => now()->toIso8601String(), 'updated_at' => now()->toIso8601String(),
        ]);

        return $child;
    }

    protected function combinedCreationBody(array $overrides = []): array
    {
        return array_replace([
            'merchant_order_no' => 'COMBINE-001', 'platform' => 'wordpress',
            'currency' => 'USD', 'group_key' => 'combine', 'subtotal' => '4000.00',
            'shipping_fee' => '0.00', 'discount' => '0.00', 'tax' => '0.00', 'amount' => '4000.00',
            'customer' => ['first_name' => 'John', 'last_name' => 'Doe', 'email' => 'john@example.com'],
            'shipping_address' => ['line1' => '123 Main St', 'city' => 'Boston', 'country' => 'US', 'state' => 'MA', 'zip' => '02108'],
            'items' => [[
                'product_id' => 'SOURCE-001', 'product_url' => 'https://shop.example.com/product/1',
                'product_name' => 'Original Product', 'unit_price' => $overrides['subtotal'] ?? '4000.00', 'quantity' => 1,
            ]],
            'notify_url' => 'https://shop.example.com/notify', 'return_url' => 'https://shop.example.com/return',
            'cancel_url' => 'https://shop.example.com/cancel',
        ], $overrides);
    }

    protected function signedCombinedRequest(string $path, array $body, ?Application $application = null): TestResponse
    {
        $application ??= $this->application;
        $timestamp = (string) now()->timestamp;
        $nonce = (string) Str::uuid();
        $body['sign'] = SignatureCanonicalizer::sign($application->app_id, $timestamp, $nonce, $body, $application->api_key);

        return $this->withHeaders([
            'App-ID' => $application->app_id, 'Timestamp' => $timestamp, 'X-Nonce' => $nonce,
        ])->postJson($path, $body);
    }

    protected function fakeCombinedGateway(): void
    {
        $this->mock(OrderItemService::class)->shouldReceive('matchItems')->andReturnUsing(
            fn (PaymentMethod $method, string $amount, string $rate): array => [
                'items' => [[
                    'product_sku' => 'REMOTE-001', 'product_id' => '123',
                    'product_url' => 'https://shop.example.com/product/123', 'product_name' => 'Remote product',
                    'product_description' => '', 'unit_price' => $amount, 'quantity' => 1,
                    'total_price' => $amount, 'converted_unit_price' => bcmul($amount, $rate, 2),
                ]],
                'subtotal' => $amount, 'overflow' => '0.00',
            ],
        );
        Http::fake([
            'https://shop.example.com/wp-json/payment-plugin/v1/pay*' => Http::response([
                'code' => 0, 'data' => ['pay_url' => 'https://pay.example.com/session', 'wp_order_id' => 123],
            ]),
            'https://shop.example.com/notify' => Http::response('', 200),
        ]);
    }
}
