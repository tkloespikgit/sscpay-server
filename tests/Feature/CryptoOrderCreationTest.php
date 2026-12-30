<?php

namespace Tests\Feature;

use App\Events\DesignatedOrderCreated;
use App\Events\OrderStatusChanged;
use App\Jobs\SendPaymentLinkJob;
use App\Models\CheckoutLink;
use App\Models\CryptoCheckout;
use App\Models\ExchangeRate;
use App\Models\Merchant;
use App\Models\Order;
use App\Models\PaymentGroup;
use App\Models\PaymentMethod;
use App\Models\PaymentMethodConfigMap;
use App\Models\SystemConfig;
use App\Models\TelegramBot;
use App\Models\User;
use App\Services\Checkout\CheckoutLinkOrderService;
use App\Services\CryptoAddressDerivationService;
use App\Services\CryptoCheckoutService;
use App\Services\CryptoPaymentRequestService;
use App\Services\CryptoWalletImportService;
use App\Services\ManualOrderService;
use App\Support\BitcoinXpubCheckout;
use App\Support\CryptoNetworkPolicy;
use App\Support\SignatureCanonicalizer;
use Database\Factories\CryptoPublicAccountFactory;
use Database\Seeders\CryptoPaymentTemplatesSeeder;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\ApprovesWalletRollout;
use Tests\Concerns\CreatesTestOrders;
use Tests\TestCase;

class CryptoOrderCreationTest extends TestCase
{
    use ApprovesWalletRollout;
    use CreatesTestOrders;
    use RefreshDatabase;

    public function test_signed_api_crypto_order_uses_raw_fiat_rate_local_payment_page_and_frozen_fee(): void
    {
        config(['app.wallet_base_url' => 'https://api.example.test']);
        $method = $this->arrangeChannel();
        ExchangeRate::create(['base_currency' => 'USD', 'target_currency' => 'AUD', 'rate' => '0.650000', 'fetched_at' => now()]);
        SystemConfig::set('exchange.surcharge_type', 'percent');
        SystemConfig::set('exchange.surcharge_percent', '-5');
        Http::preventStrayRequests();
        $response = $this->sendOrder(['currency' => 'AUD']);
        $response->assertOk()->assertJsonPath('data.payment_type', 'crypto')
            ->assertJsonPath('data.crypto_payment.state', 'checking')
            ->assertJsonPath('data.converted_amount', '65.00')->assertJsonPath('data.exchange_rate', '0.650000');
        $order = Order::query()->sole();
        $this->assertSame('http://localhost/payment/'.$order->payment_link_token, $order->pay_url);
        $this->assertSame('100.00', $order->amount);
        $this->assertSame('0.00', $order->settlement_amount);
        $this->assertSame('0.00', $order->surcharge_fee);
        $this->assertSame('0.0000', $order->reserve_percent);
        $this->assertNull($order->settlement_mode);
        $this->assertSame('1.0000', CryptoCheckout::query()->sole()->fee_snapshot['fee_percent']);
        $method->update(['fee_percent' => '9']);
        $this->sendOrder(['currency' => 'AUD'])->assertOk()->assertJsonPath('data.order_no', $order->order_no);
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('crypto_checkouts', 1);
        $this->assertDatabaseCount('crypto_payment_requests', 0);
        $this->assertDatabaseCount('order_matched_items', 0);
        Http::assertNothingSent();
    }

    #[TestWith(['crypto_ethereum_usdt'])]
    #[TestWith(['crypto_tron_usdt'])]
    public function test_usd_orders_waive_usdt_markup_but_keep_market_prices_and_merchant_fees_on_requote(string $template): void
    {
        $method = $this->arrangeUsdtChannel($template);
        $this->sendOrder()->assertOk();
        $order = Order::query()->sole();
        $service = app(CryptoPaymentRequestService::class);

        $first = $service->prepareAllocated($order->merchant_id, $order->id, $method->id, 'usdt-first-quote', 100);

        $this->assertSame('0', $first->quote_snapshot['markup_percent']);
        $this->assertSame('0.99', $first->quote_snapshot['price_usd']);
        $this->assertSame('101010102', $first->due_units);
        $this->assertSame('1313132', $first->fee_units);
        $this->assertSame('99696970', $first->net_units);
        $this->sendOrder()->assertOk()
            ->assertJsonPath('data.crypto_payment.markup_percent', '0')
            ->assertJsonPath('data.crypto_payment.due_amount', '101.010102');

        $method->update(['fee_percent' => '9', 'fee_fixed' => '1']);
        SystemConfig::set('crypto.quote_markup_percent', '5');
        $this->travelTo($first->expires_at->addSecond());
        $first->update(['status' => 'expired', 'history_to_block' => 120, 'history_to_hash' => str_repeat('a', 64),
            'history_to_time' => now(), 'history_checked_at' => now()]);

        $next = $service->prepareAllocated($order->merchant_id, $order->id, $method->id, 'usdt-replacement-quote', 121, $first->id);

        $this->assertSame('0', $next->quote_snapshot['markup_percent']);
        $this->assertSame('1.0000', $next->quote_snapshot['fee_percent']);
        $this->assertSame('0.30', $next->quote_snapshot['fee_fixed_usd']);
        $this->assertSame('101010102', $next->due_units);
        $this->assertSame('1313132', $next->fee_units);
        $this->assertSame('5', SystemConfig::get('crypto.quote_markup_percent'));
        Http::assertSentCount(2);
    }

    public function test_non_usd_orders_keep_the_usdt_markup_after_conversion_to_usd(): void
    {
        $method = $this->arrangeUsdtChannel('crypto_ethereum_usdt');
        ExchangeRate::create(['base_currency' => 'USD', 'target_currency' => 'AUD', 'rate' => '0.650000', 'fetched_at' => now()]);
        $this->sendOrder(['currency' => 'AUD', 'payment_method_key' => $method->method_code])->assertOk();
        $order = Order::query()->sole();

        $request = app(CryptoPaymentRequestService::class)->prepareAllocated($order->merchant_id, $order->id, $method->id, 'usdt-aud-order-quote', 100);

        $this->assertSame('2', $request->quote_snapshot['markup_percent']);
        $this->assertSame('66969697', $request->due_units);
        Http::assertSentCount(1);
    }

    public function test_usd_usdt_waiver_still_rejects_invalid_markup_configuration(): void
    {
        $method = $this->arrangeUsdtChannel('crypto_ethereum_usdt');
        SystemConfig::set('crypto.quote_markup_percent', '101');
        $this->sendOrder()->assertOk();
        $order = Order::query()->sole();

        $this->expectException(ValidationException::class);
        try {
            app(CryptoPaymentRequestService::class)->prepareAllocated($order->merchant_id, $order->id, $method->id, 'usdt-invalid-markup', 100);
        } finally {
            $this->assertDatabaseCount('crypto_payment_requests', 0);
            Http::assertSentCount(1);
        }
    }

    public function test_designated_crypto_channel_uses_application_domain_and_preserves_authorization(): void
    {
        $method = $this->arrangeChannel();
        Http::preventStrayRequests();
        Event::fake([DesignatedOrderCreated::class]);
        $this->sendOrder(['payment_method_key' => $method->method_code, 'return_url' => 'https://foreign.example/return'])
            ->assertStatus(422)->assertJsonPath('error_code', 'PAYMENT_METHOD_DOMAIN_MISMATCH');
        $this->assertDatabaseCount('orders', 0);
        $this->sendOrder(['payment_method_key' => $method->method_code])->assertOk()->assertJsonPath('data.payment_type', 'crypto');
        $this->assertSame($method->method_code, Order::query()->sole()->designated_payment_method_key);
        Event::assertNotDispatched(DesignatedOrderCreated::class);
        Http::assertNothingSent();
    }

    public function test_queued_crypto_creation_reminder_is_skipped_but_first_payment_still_notifies(): void
    {
        Http::preventStrayRequests();
        Http::fake(['api.telegram.org/bottest-bot-token/sendMessage' => Http::response(['ok' => true])]);
        $method = $this->arrangeChannel();
        TelegramBot::create([
            'merchant_id' => $this->merchant->id, 'bot_token' => 'test-bot-token',
            'chat_id' => '111222333', 'is_enabled' => true,
        ]);
        $order = $this->makeOrder('SSC-CRYPTO', 'M-CRYPTO', [
            'payment_type' => 'crypto', 'payment_method_id' => $method->id,
            'payment_method' => $method->method_code, 'designated_payment_method_key' => $method->method_code,
            'status' => 'paid', 'paid_at' => now(),
        ]);

        event(new DesignatedOrderCreated($order));
        Http::assertNothingSent();

        event(new OrderStatusChanged($order, 'pending', 'paid', firstPayment: true));
        Http::assertSentCount(5);
    }

    public function test_unopened_order_uses_no_provider_calls_during_link_previews_status_queries_or_scheduled_work(): void
    {
        $this->arrangeChannel();
        $this->withoutVite();
        Http::preventStrayRequests();
        $this->sendOrder()->assertOk();
        $order = Order::query()->sole();

        $this->call('HEAD', $order->pay_url)->assertOk();
        $this->get($order->pay_url)->assertOk();
        $this->getJson($order->pay_url.'/crypto')->assertOk()->assertJsonPath('request_id', null)->assertJsonPath('address', null);
        $this->postJson($order->pay_url.'/crypto', ['action' => 'open', 'request_id' => 1])->assertConflict();
        $this->travel(2)->hours();
        $this->artisan('crypto:prepare-checkouts')->assertSuccessful();
        app(CryptoCheckoutService::class)->process($order->merchant_id, $order->id);
        $this->artisan('crypto:maintain-subscriptions')->assertSuccessful();
        $this->artisan('crypto:check-addresses')->assertSuccessful();

        $this->assertNull(CryptoCheckout::query()->sole()->next_attempt_at);
        $this->assertDatabaseCount('crypto_address_allocations', 0);
        $this->assertDatabaseCount('crypto_payment_requests', 0);
        $this->assertDatabaseCount('crypto_address_monitors', 0);
        $this->assertDatabaseCount('crypto_address_checks', 0);
        Http::assertNothingSent();
    }

    public function test_disabled_crypto_checkout_cannot_be_selected_by_default_or_designated_route(): void
    {
        $method = $this->arrangeChannel();
        $this->setCryptoSettings(['crypto.checkout_enabled' => false]);
        Http::preventStrayRequests();
        $this->sendOrder()->assertStatus(409)->assertJsonPath('error_code', 'NO_AVAILABLE_PAYMENT_METHOD');
        $this->sendOrder(['payment_method_key' => $method->method_code])->assertStatus(422)->assertJsonPath('error_code', 'PAYMENT_METHOD_NOT_AVAILABLE');
        $this->assertDatabaseCount('orders', 0);
        Http::assertNothingSent();
    }

    public function test_approved_mainnet_accepts_an_order_then_stops_new_orders_without_losing_idempotency(): void
    {
        $method = $this->arrangeChannel();
        $method->update(['config' => array_replace($method->config, ['network' => 'ethereum-mainnet'])]);
        Http::preventStrayRequests();
        $this->enableMainnet($method);
        $this->sendOrder()->assertOk()->assertJsonPath('data.payment_type', 'crypto');
        $order = Order::query()->sole();
        SystemConfig::set('crypto.mainnet_checkout.eth', false);
        $this->sendOrder()->assertOk()->assertJsonPath('data.order_no', $order->order_no);
        $this->sendOrder(['merchant_order_no' => 'new-disabled'])->assertStatus(409);
        $this->assertDatabaseCount('orders', 1);
        Http::assertNothingSent();
    }

    public function test_production_rejects_testnet_and_unapproved_mainnet_before_order_creation(): void
    {
        $method = $this->arrangeChannel();
        Http::preventStrayRequests();
        config(['app.env' => 'production']);
        foreach (['ethereum-sepolia', 'ethereum-mainnet'] as $network) {
            $method->update(['config' => array_replace($method->config, ['network' => $network])]);
            $this->sendOrder()->assertStatus(409)->assertJsonPath('error_code', 'NO_AVAILABLE_PAYMENT_METHOD');
            $this->sendOrder(['payment_method_key' => $method->method_code])->assertStatus(422)->assertJsonPath('error_code', 'PAYMENT_METHOD_NOT_AVAILABLE');
        }
        $this->assertDatabaseCount('orders', 0);
        Http::assertNothingSent();
    }

    public function test_scoped_bitcoin_xpub_takes_group_and_designated_orders_and_reuses_the_legacy_address_without_a_wallet(): void
    {
        $this->freezeTime();
        Http::preventStrayRequests();
        $method = $this->arrangeBitcoinXpub();
        $scope = BitcoinXpubCheckout::scope($this->merchant->id, $method->id);
        $this->assertNotNull($scope);
        $this->grantBitcoinScope($scope);
        Http::fake(['https://api.tatum.io/v4/data/rate/symbol*' => Http::response([
            'value' => '100000', 'symbol' => 'BTC', 'basePair' => 'USD', 'timestamp' => now()->getTimestampMs(),
        ])]);

        $this->sendOrder()->assertOk()->assertJsonPath('data.payment_type', 'crypto');
        $order = Order::query()->sole();
        $this->assertSame($method->id, $order->payment_method_id);
        Http::assertNothingSent();
        $service = app(CryptoPaymentRequestService::class);
        $request = $service->prepareAllocated($this->merchant->id, $order->id, $method->id, 'bitcoin-xpub-request', 100);
        $repeat = $service->prepareAllocated($this->merchant->id, $order->id, $method->id, 'bitcoin-xpub-request', 101);

        $this->assertSame($request->id, $repeat->id);
        $this->assertSame('1MvvrdGV8ELBemeR1cMpcBCDVP1q7DA9WB', $request->cryptoAddress->address);
        $this->assertSame('6', $request->quote_snapshot['verification_policy']['minimum_confirmations']);
        $this->assertDatabaseCount('crypto_address_allocations', 1);
        $this->sendOrder(['merchant_order_no' => 'bitcoin-designated', 'payment_method_key' => $method->method_code])->assertOk();
        $second = Order::query()->where('merchant_order_no', 'bitcoin-designated')->sole();
        $next = $service->prepareAllocated($this->merchant->id, $second->id, $method->id, 'bitcoin-next-request', 102);
        $this->assertSame(3, $next->cryptoAddress->derivation_index);
        $this->assertNotSame($request->cryptoAddress->address, $next->cryptoAddress->address);
        $this->assertSame($scope, BitcoinXpubCheckout::scope($this->merchant->id, $method->id));
        $this->assertDatabaseCount('crypto_checkouts', 2);
        $this->assertDatabaseCount('crypto_wallet_bindings', 0);
        $this->assertFalse(CryptoNetworkPolicy::allowsSweep('bitcoin-mainnet', 'BTC', false));
        $this->assertFalse(CryptoNetworkPolicy::allowsSweep('bitcoin-mainnet', 'BTC', true));
        Http::assertSentCount(1);
    }

    public function test_bitcoin_xpub_returns_409_without_a_scope_or_when_mainnet_controls_fail(): void
    {
        Http::preventStrayRequests();
        $method = $this->arrangeBitcoinXpub();
        $this->sendOrder()->assertConflict()->assertJsonPath('error_code', 'NO_AVAILABLE_PAYMENT_METHOD');
        $this->grantBitcoinScope(BitcoinXpubCheckout::scope($this->merchant->id, $method->id));

        foreach (['crypto.mainnet_checkout_enabled' => false, 'crypto.mainnet_checkout.btc' => false,
            'crypto.utxo_min_confirmations.bitcoin-mainnet' => '5', 'crypto.webhook_base_url' => 'http://hook.example.test'] as $key => $value) {
            $previous = SystemConfig::get($key);
            SystemConfig::set($key, $value);
            $this->sendOrder()->assertConflict()->assertJsonPath('error_code', 'NO_AVAILABLE_PAYMENT_METHOD');
            $this->sendOrder(['payment_method_key' => $method->method_code])->assertUnprocessable()->assertJsonPath('error_code', 'PAYMENT_METHOD_NOT_AVAILABLE');
            SystemConfig::set($key, $previous);
        }
        config(['wallet-release.channel' => 'dev']);
        $this->sendOrder()->assertConflict();
        config(['wallet-release.channel' => 'main']);
        $this->assertDatabaseCount('orders', 0);
        $this->sendOrder()->assertOk();
        Http::assertNothingSent();
    }

    public function test_shared_bitcoin_xpub_returns_409_for_another_merchants_scope_or_a_revoked_assignment(): void
    {
        Http::preventStrayRequests();
        $method = $this->arrangeBitcoinXpub();
        $owner = User::factory()->create(['is_super_admin' => true, 'status' => true, 'merchant_id' => null]);
        $other = Merchant::create(['name' => 'Other Merchant']);
        $method->forceFill(['merchant_id' => null, 'owner_id' => $owner->id])->save();
        $method->assignedMerchants()->attach([$this->merchant->id, $other->id]);
        $foreign = BitcoinXpubCheckout::scope($other->id, $method->id);
        $this->assertNotNull($foreign);
        $this->grantBitcoinScope($foreign);

        $this->sendOrder()->assertConflict()->assertJsonPath('error_code', 'NO_AVAILABLE_PAYMENT_METHOD');
        $this->grantBitcoinScope(BitcoinXpubCheckout::scope($this->merchant->id, $method->id));
        $this->sendOrder()->assertOk();
        $method->assignedMerchants()->detach($this->merchant->id);
        $this->sendOrder(['merchant_order_no' => 'bitcoin-revoked'])->assertConflict();
        $this->assertDatabaseCount('orders', 1);
        Http::assertNothingSent();
    }

    public function test_existing_merchant_wallet_takes_group_and_designated_orders_without_sweep_approval(): void
    {
        Http::preventStrayRequests();
        $method = $this->arrangeBitcoinXpub();
        $this->enableMainnet($method);

        $this->sendOrder()->assertOk()->assertJsonPath('data.payment_type', 'crypto');
        $this->sendOrder(['merchant_order_no' => 'wallet-designated', 'payment_method_key' => $method->method_code])
            ->assertOk()->assertJsonPath('data.payment_type', 'crypto');

        $this->assertSame([$method->id, $method->id], Order::query()->pluck('payment_method_id')->all());
        $this->assertDatabaseCount('crypto_checkouts', 2);
        $this->assertDatabaseCount('crypto_wallet_bindings', 1);
        $this->assertFalse(CryptoNetworkPolicy::allowsSweep('bitcoin-mainnet', 'BTC', false));
        $this->assertFalse(CryptoNetworkPolicy::allowsSweep('bitcoin-mainnet', 'BTC', true));
        Http::assertNothingSent();
    }

    public function test_managed_wallet_takes_orders_for_two_assigned_merchants_without_deployment_changes(): void
    {
        Http::preventStrayRequests();
        $method = $this->arrangeManagedWallet();
        $first = $this->merchant;
        $method->assignedMerchants()->attach($first);
        $this->sendOrder()->assertOk()->assertJsonPath('data.payment_type', 'crypto');

        $this->createMerchantAndApplication();
        $this->addToCryptoGroup($method);
        $designated = ['payment_method_key' => $method->method_code];
        $this->sendOrder($designated)->assertUnprocessable()->assertJsonPath('error_code', 'PAYMENT_METHOD_NOT_AVAILABLE');
        $method->assignedMerchants()->attach($this->merchant);
        $this->sendOrder($designated)->assertOk()->assertJsonPath('data.payment_type', 'crypto');

        $method->assignedMerchants()->detach($this->merchant);
        $this->sendOrder(['merchant_order_no' => 'revoked'])->assertConflict()->assertJsonPath('error_code', 'NO_AVAILABLE_PAYMENT_METHOD');
        $this->assertTrue(CryptoNetworkPolicy::allowsCheckout($method, $first->id));
        $first->update(['status' => false]);
        $this->assertFalse(CryptoNetworkPolicy::allowsCheckout($method, $first->id));
        $this->assertSame([$first->id, $this->merchant->id], Order::query()->where('payment_method_id', $method->id)
            ->orderBy('id')->pluck('merchant_id')->all());
        $this->assertDatabaseCount('crypto_checkouts', 2);
        Http::assertNothingSent();
    }

    public function test_managed_wallet_returns_409_when_checkout_controls_or_binding_fail(): void
    {
        Http::preventStrayRequests();
        $method = $this->arrangeManagedWallet();
        $method->assignedMerchants()->attach($this->merchant);
        SystemConfig::set('crypto.mainnet_merchant_checkout.btc', false);
        $this->assertTrue(CryptoNetworkPolicy::allowsCheckout($method, $this->merchant->id));

        foreach (['crypto.checkout_enabled' => false, 'crypto.mainnet_checkout_enabled' => false,
            'crypto.mainnet_checkout.btc' => false, 'crypto.utxo_min_confirmations.bitcoin-mainnet' => '5',
            'crypto.webhook_base_url' => 'http://hook.example.test'] as $key => $value) {
            $previous = SystemConfig::get($key);
            SystemConfig::set($key, $value);
            $this->sendOrder()->assertConflict()->assertJsonPath('error_code', 'NO_AVAILABLE_PAYMENT_METHOD');
            SystemConfig::set($key, $previous);
        }
        config(['wallet-release.channel' => 'dev']);
        $this->sendOrder()->assertConflict();
        config(['wallet-release.channel' => 'main']);
        $method->update(['is_active' => false]);
        $this->sendOrder()->assertConflict();
        $method->update(['is_active' => true]);
        $this->sendOrder()->assertOk();

        DB::table('crypto_wallet_bindings')->where('payment_method_id', $method->id)
            ->update(['source_fingerprint' => hash('sha256', 'mismatched source')]);
        $this->sendOrder(['merchant_order_no' => 'changed-source'])->assertConflict();
        $this->assertDatabaseCount('orders', 1);
        Http::assertNothingSent();
    }

    public function test_merchant_wallet_returns_409_for_an_insecure_site_inactive_template_or_conflicting_source(): void
    {
        Http::preventStrayRequests();
        $method = $this->arrangeBitcoinXpub();
        $this->enableMainnet($method);

        config(['app.url' => 'http://pay.example.test']);
        $this->sendOrder()->assertConflict()->assertJsonPath('error_code', 'NO_AVAILABLE_PAYMENT_METHOD');
        config(['app.url' => 'https://pay.example.test']);
        $method->configMap->update(['is_active' => false]);
        $this->sendOrder()->assertConflict()->assertJsonPath('error_code', 'NO_AVAILABLE_PAYMENT_METHOD');
        $method->configMap->update(['is_active' => true]);
        $this->assertTrue(CryptoNetworkPolicy::allowsCheckout($method));

        $duplicate = $method->replicate();
        $duplicate->method_code = 'legacy-duplicate';
        $duplicate->is_active = false;
        $duplicate->save();
        $this->sendOrder()->assertConflict()->assertJsonPath('error_code', 'NO_AVAILABLE_PAYMENT_METHOD');
        $this->assertDatabaseCount('orders', 0);
        Http::assertNothingSent();
    }

    public function test_mismatched_bitcoin_binding_returns_409_even_with_a_previous_xpub_scope(): void
    {
        Http::preventStrayRequests();
        $method = $this->arrangeBitcoinXpub();
        $scope = BitcoinXpubCheckout::scope($this->merchant->id, $method->id);
        $this->assertNotNull($scope);
        $this->enableMainnet($method);
        $this->grantBitcoinScope($scope);
        DB::table('crypto_wallet_bindings')->where('payment_method_id', $method->id)
            ->update(['ownership_scope' => 'user:1']);

        $this->assertNull(BitcoinXpubCheckout::scope($this->merchant->id, $method->id));
        $this->sendOrder()->assertConflict()->assertJsonPath('error_code', 'NO_AVAILABLE_PAYMENT_METHOD');
        $this->sendOrder(['payment_method_key' => $method->method_code])->assertUnprocessable()
            ->assertJsonPath('error_code', 'PAYMENT_METHOD_NOT_AVAILABLE');
        $this->assertDatabaseCount('orders', 0);
        Http::assertNothingSent();
    }

    public function test_assigned_platform_channel_can_collect_for_merchant_and_revoked_assignment_cannot(): void
    {
        $method = $this->arrangeChannel();
        $method->update(['merchant_id' => null]);
        Http::preventStrayRequests();
        $this->sendOrder()->assertStatus(409);
        $method->assignedMerchants()->attach($this->merchant->id);
        $this->sendOrder()->assertOk();
        $this->assertSame($this->merchant->id, CryptoCheckout::query()->sole()->merchant_id);
        Http::assertNothingSent();
    }

    public function test_manual_order_uses_same_crypto_checkout_and_sends_local_payment_link(): void
    {
        $this->arrangeChannel();
        Http::preventStrayRequests();
        Queue::fake([SendPaymentLinkJob::class]);
        $data = $this->body();
        unset($data['customer'], $data['shipping_address']);
        $data += ['customer_first_name' => 'John', 'customer_last_name' => 'Doe', 'customer_email' => 'john@example.com',
            'customer_phone' => null, 'shipping_address_line1' => '123 Main', 'shipping_city' => 'City', 'shipping_country' => 'US', 'shipping_state' => 'MA', 'shipping_zip' => '02108'];
        $order = app(ManualOrderService::class)->createOrder($data, $this->merchant, $this->application, 1);
        $this->assertSame('crypto', $order->payment_type);
        $this->assertSame('manual', $order->source);
        $this->assertDatabaseCount('crypto_checkouts', 1);
        Queue::assertPushed(SendPaymentLinkJob::class, fn ($job) => $job->orderId === $order->id);
        Http::assertNothingSent();
    }

    private function arrangeManagedWallet(): PaymentMethod
    {
        $this->prepareCryptoApplication();
        $this->seed(CryptoPaymentTemplatesSeeder::class);
        $this->configureBitcoinMainnet();
        $owner = User::factory()->create(['is_super_admin' => true, 'status' => true, 'merchant_id' => null]);
        $auth = app(AppAuthentication::class);
        $owner->saveAppAuthenticationSecret($auth->generateSecret());
        $imports = app(CryptoWalletImportService::class);
        $preview = $imports->preview($owner, file_get_contents(base_path('wallet/test/fixtures/mainnet.json')));
        $result = $imports->import($owner, $preview, [
            'merchant_id' => 'system', 'prefix' => 'Platform', 'selected' => ['crypto_bitcoin_btc'],
            'mfa_code' => $auth->getCurrentCode($owner, $owner->getAppAuthenticationSecret()),
        ]);
        $method = PaymentMethod::query()->findOrFail($result[0]['payment_method_id']);
        $method->update(['is_active' => true]);
        $this->addToCryptoGroup($method);

        return $method;
    }

    private function arrangeBitcoinXpub(): PaymentMethod
    {
        $method = $this->arrangeChannel();
        $this->seed(CryptoPaymentTemplatesSeeder::class);
        $map = PaymentMethodConfigMap::query()->where('payment_config_tag', 'crypto_bitcoin_btc')->sole();
        $xpub = CryptoPublicAccountFactory::EXAMPLE_XPUB;
        $derivation = app(CryptoAddressDerivationService::class);
        $method->update([
            'method_code' => 'btc', 'method_name' => 'BTC', 'config_map_id' => $map->id,
            'config' => array_replace(array_column($map->fields, 'default', 'key'), [
                'extended_public_key' => $xpub,
                'recovery_address_0' => $derivation->deriveAddress('bitcoin-mainnet', $xpub, 0, '1'),
                'recovery_address_1' => $derivation->deriveAddress('bitcoin-mainnet', $xpub, 1, '1'),
            ]),
        ]);
        $this->configureBitcoinMainnet();

        return $method;
    }

    private function configureBitcoinMainnet(): void
    {
        $this->setCryptoSettings([
            'app.url' => 'https://pay.example.test', 'app.env' => 'production',
            'wallet-release.channel' => 'main', 'wallet-release.branch' => 'main',
            'crypto.mainnet_checkout_enabled' => true, 'crypto.mainnet_checkout.btc' => true,
            'crypto.utxo_min_confirmations.bitcoin-mainnet' => '6',
            'crypto.genesis_hashes.bitcoin-mainnet' => CryptoNetworkPolicy::GENESIS['bitcoin-mainnet'],
            'crypto.webhook_base_url' => 'https://hook.example.test', 'crypto.history_max_head_age_seconds' => '3600',
            'crypto.api_key' => 'local-test-only', 'crypto.mainnet_hmac_secret' => 'fake-mainnet-local-testing-only',
        ]);
    }

    private function prepareCryptoApplication(): void
    {
        $this->createMerchantAndApplication();
        $this->setCryptoSettings(['app.url' => 'http://localhost', 'crypto.checkout_enabled' => true, 'crypto.subscriptions_enabled' => true,
            'crypto.history_enabled' => true, 'crypto.verification_enabled' => true, 'crypto.settlement_enabled' => true]);
    }

    private function arrangeChannel(): PaymentMethod
    {
        $this->prepareCryptoApplication();
        $map = PaymentMethodConfigMap::create(['name' => 'Crypto', 'payment_type' => 'crypto', 'fields' => [], 'is_active' => true]);
        $method = PaymentMethod::create(['merchant_id' => $this->merchant->id, 'method_code' => 'eth', 'method_name' => 'ETH',
            'payment_type' => 'crypto', 'is_active' => true, 'config_map_id' => $map->id, 'config' => CryptoConfigurationTest::publicConfig(),
            'fee_percent' => '1', 'fee_fixed' => '0']);
        $this->addToCryptoGroup($method);

        return $method;
    }

    private function arrangeUsdtChannel(string $template): PaymentMethod
    {
        $this->freezeTime();
        $method = $this->arrangeChannel();
        $package = json_decode(file_get_contents(base_path('wallet/test/fixtures/testnet.json')), true, flags: JSON_THROW_ON_ERROR);
        $config = collect($package['entries'])->sole('template_tag', $template)['config'];
        $this->setCryptoSettings([
            'crypto.test_tokens.'.$config['network'] => $config['contract_address'],
            'crypto.quote_markup_percent' => '2', 'crypto.quote_ttl_seconds' => '60',
            'crypto.history_max_head_age_seconds' => '3600', 'crypto.api_key' => 'price-key',
        ]);
        $method->update(['config' => $config, 'fee_fixed' => '0.30']);
        Http::preventStrayRequests();
        Http::fake(['https://api.tatum.io/v4/data/rate/symbol*' => fn () => Http::response([
            'value' => '0.99', 'symbol' => 'USDT', 'basePair' => 'USD', 'timestamp' => now()->getTimestampMs(),
        ])]);

        return $method;
    }

    private function addToCryptoGroup(PaymentMethod $method): void
    {
        $group = PaymentGroup::create(['merchant_id' => $this->merchant->id, 'group_key' => 'crypto', 'group_name' => 'Crypto', 'is_active' => true]);
        $group->paymentMethods()->attach($method->id, ['priority' => 100]);
    }

    public function test_checkout_link_creates_local_crypto_payment_using_server_side_price(): void
    {
        $method = $this->arrangeChannel();
        $group = PaymentGroup::query()->sole();
        $link = CheckoutLink::create([
            'merchant_id' => $this->merchant->id, 'application_id' => $this->application->id, 'payment_group_id' => $group->id,
            'title' => 'Crypto checkout', 'currency' => 'USD', 'amount_mode' => 'fixed', 'fixed_amount' => '100.00',
            'shipping_fee' => '0.00', 'tax' => '0.00', 'discount' => '0.00', 'is_active' => true,
        ]);
        Http::preventStrayRequests();
        $order = app(CheckoutLinkOrderService::class)->createOrder($link, [
            'first_name' => 'John', 'last_name' => 'Doe', 'email' => 'john@example.com', 'phone' => '+49 151 1234 5678',
            'address_line1' => 'Alexanderplatz 1', 'city' => 'Berlin', 'state' => 'Berlin', 'country' => 'DE', 'zip' => '10178', 'amount' => '1.00',
        ]);
        $this->assertSame('100.00', $order->amount);
        $this->assertSame('crypto', $order->payment_type);
        $this->assertSame($method->id, $order->payment_method_id);
        $this->assertSame('checkout_link', $order->source);
        $this->assertSame('http://localhost/payment/'.$order->payment_link_token, $order->pay_url);
        $this->assertDatabaseCount('crypto_checkouts', 1);
        $this->assertSame(1, $link->fresh()->orders_count);
        Http::assertNothingSent();
    }

    private function body(array $overrides = []): array
    {
        return array_replace([
            'merchant_order_no' => 'CRYPTO-001', 'platform' => 'wordpress', 'currency' => 'USD', 'group_key' => 'crypto',
            'subtotal' => '100.00', 'shipping_fee' => '0.00', 'discount' => '0.00', 'tax' => '0.00', 'amount' => '100.00',
            'customer' => ['first_name' => 'John', 'last_name' => 'Doe', 'email' => 'john@example.com'],
            'shipping_address' => ['line1' => '123 Main St', 'city' => 'Boston', 'country' => 'US', 'state' => 'MA', 'zip' => '02108'],
            'items' => [['product_id' => '1', 'product_url' => 'https://shop.example.com/product/1', 'product_name' => 'Product', 'unit_price' => '100.00', 'quantity' => 1]],
            'notify_url' => 'https://shop.example.com/notify', 'return_url' => 'https://shop.example.com/return', 'cancel_url' => 'https://shop.example.com/cancel',
        ], $overrides);
    }

    private function sendOrder(array $overrides = []): TestResponse
    {
        $body = $this->body($overrides);
        $timestamp = (string) now()->timestamp;
        $nonce = (string) Str::uuid();
        $signed = $body + ['sign' => SignatureCanonicalizer::sign($this->application->app_id, $timestamp, $nonce, $body, $this->application->api_key)];

        return $this->withHeaders(['App-ID' => $this->application->app_id, 'Timestamp' => $timestamp, 'X-Nonce' => $nonce])->postJson('/api/order/create', $signed);
    }
}
