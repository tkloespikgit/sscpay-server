<?php

namespace Tests\Feature;

use App\Models\CryptoAddressMonitor;
use App\Models\CryptoChainEvent;
use App\Models\CryptoCheckout;
use App\Models\CryptoLedgerEntry;
use App\Models\CryptoPaymentRequest;
use App\Models\CryptoWebhookReceipt;
use App\Models\Order;
use App\Models\OrderNotificationAttempt;
use App\Models\PaymentGroup;
use App\Models\PaymentMethod;
use App\Models\SystemConfig;
use App\Services\CryptoAddressMonitorService;
use App\Services\CryptoCheckoutService;
use App\Services\CryptoHistoryScanService;
use App\Services\CryptoQuoteService;
use App\Services\CryptoSettlementService;
use App\Services\OrderCreationService;
use Carbon\CarbonImmutable;
use Database\Factories\CryptoPublicAccountFactory;
use DomainException;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use Tests\Concerns\CreatesCryptoCheckout;
use Tests\TestCase;

class CryptoCheckoutTest extends TestCase
{
    use CreatesCryptoCheckout;
    use RefreshDatabase;

    public function test_disabling_new_checkouts_keeps_existing_payment_pages_backfill_verification_and_settlement_running(): void
    {
        [$checkout, $monitor, $rpc] = $this->checkoutFixture(withPayment: true);
        SystemConfig::set('crypto.checkout_enabled', false);
        $fiatBefore = $this->merchant->fresh()->only(['balance', 'frozen_balance', 'pending_settlement_balance']);
        $order = $monitor->paymentRequest->order;
        $this->fakeCheckoutProvider($rpc);
        $this->get('/payment/'.$order->payment_link_token)->assertOk();
        $this->artisan('crypto:prepare-checkouts')->assertSuccessful();
        $this->assertDatabaseCount('crypto_webhook_receipts', 1);
        $this->artisan('crypto:verify-receipts')->assertSuccessful();
        $this->artisan('crypto:settle-payments')->assertSuccessful();
        $this->artisan('crypto:settle-payments')->assertSuccessful();
        $this->getJson($this->endpoint($order))->assertJsonPath('state', 'paid');
        $this->assertDatabaseCount('crypto_ledger_entries', 1);
        $this->assertSame($fiatBefore, $this->merchant->fresh()->only(array_keys($fiatBefore)));
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/v4/subscription'));
    }

    public function test_preparation_requires_pre_subscription_and_post_subscription_history_before_showing_address(): void
    {
        [$checkout, $monitor, $rpc] = $this->checkoutFixture();
        $this->fakeCheckoutProvider($rpc);
        $order = $monitor->paymentRequest->order;
        $this->get('/payment/'.$order->payment_link_token)->assertOk()->assertSee(__('crypto.checkout.title'))
            ->assertDontSee($monitor->address->address)->assertHeader('Referrer-Policy', 'no-referrer');
        Http::assertNothingSent();
        $service = app(CryptoCheckoutService::class);
        $service->process($order->merchant_id, $order->id);
        $this->assertSame('handoff', $checkout->fresh()->phase);
        $this->getJson($this->endpoint($order))->assertOk()->assertJsonPath('state', 'checking')->assertJsonPath('address', null);
        $service->process($order->merchant_id, $order->id);
        $this->getJson($this->endpoint($order))->assertOk()->assertJsonPath('state', 'ready')
            ->assertJsonPath('due_amount', '0.04080000')->assertJsonPath('address', $monitor->address->address)
            ->assertJsonPath('received_amount', '0.00000000')->assertJsonMissingPath('quote_snapshot');
        $this->assertDatabaseCount('crypto_address_monitors', 1);
        $this->assertDatabaseCount('crypto_ledger_entries', 0);
        $this->assertTrue(Http::recorded(fn ($request) => $request->method() === 'POST' && str_contains($request->url(), '/subscription'))->count() === 1);
    }

    public function test_checkout_prepares_under_three_requests_per_second_without_duplicate_addresses_or_subscriptions(): void
    {
        [$original, , $rpc] = $this->checkoutFixture();
        $order = $this->makeOrder('rate-limited-checkout', 'rate-limited-checkout', [
            'payment_type' => 'crypto', 'payment_method_id' => $original->payment_method_id, 'status' => 'pending',
        ]);
        $service = app(CryptoCheckoutService::class);
        $service->initialize($order);
        $this->travel(2)->minutes();
        $openedAt = now()->toImmutable();
        $this->postJson($this->endpoint($order), ['action' => 'open', 'request_id' => null])->assertAccepted();
        $checkout = CryptoCheckout::query()->where('order_id', $order->id)->sole();
        Sleep::fake(syncWithCarbon: true);
        $buckets = [];
        $limited = 0;
        $limitedCreations = 0;
        Http::globalRequestMiddleware(function (RequestInterface $request) use (&$buckets, &$limited, &$limitedCreations): RequestInterface {
            $bucket = hash('sha256', $request->getHeaderLine('x-api-key')).':'.now()->getTimestamp();
            $buckets[$bucket] = ($buckets[$bucket] ?? 0) + 1;
            if ($buckets[$bucket] > 3) {
                $limited++;
                if ($request->getMethod() === 'POST' && $request->getUri()->getPath() === '/v4/subscription') {
                    $limitedCreations++;
                }

                throw new RequestException(new Response(new PsrResponse(429, ['Retry-After' => '1', 'Content-Type' => 'application/json'], '{}')));
            }

            return $request;
        });
        $this->fakeCheckoutProvider($rpc);

        for ($attempt = 0; $attempt < 6 && $checkout->fresh()->status !== 'ready'; $attempt++) {
            $next = $checkout->fresh()->next_attempt_at;
            if ($next?->isFuture()) {
                $this->travelTo($next);
            }
            $service->process($order->merchant_id, $order->id);
        }

        $this->assertGreaterThan(0, $limited);
        $this->assertSame('ready', $checkout->fresh()->status);
        $this->getJson($this->endpoint($order))->assertOk()->assertJsonPath('state', 'ready')->assertJsonPath('address', CryptoPublicAccountFactory::ETH_ADDRESSES[2]);
        $this->assertDatabaseCount('crypto_address_allocations', 1);
        $request = CryptoPaymentRequest::query()->where('order_id', $order->id)->sole();
        $this->assertTrue($request->expires_at->gte($openedAt->addMinutes(15)));
        $this->assertSame(1, CryptoAddressMonitor::query()->where('crypto_payment_request_id', $request->id)->count());
        $this->assertCount(1, $rpc['alerts']);
        Http::assertSent(fn ($request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/v4/subscription?type=testnet'));
        Sleep::assertSleptTimes($limited - $limitedCreations);
        $this->assertDatabaseCount('crypto_ledger_entries', 0);
    }

    public function test_new_bitcoin_address_is_shown_after_one_handoff_scan_from_derivation_height(): void
    {
        $provider = [];
        $order = $this->openBitcoinCheckout($provider);
        $service = app(CryptoCheckoutService::class);
        $historyPath = '/v4/data/blockchains/transaction/history/utxos';

        $service->process($order->merchant_id, $order->id);
        $this->getJson($this->endpoint($order))->assertOk()->assertJsonPath('state', 'checking')->assertJsonPath('address', null);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), $historyPath));

        $provider['head'] = 102;
        $service->process($order->merchant_id, $order->id);

        $this->getJson($this->endpoint($order))->assertOk()->assertJsonPath('state', 'ready')->assertJsonPath('address', $provider['address']);
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), $historyPath) && $request['address'] === $provider['address']
            && (int) $request['blockFrom'] === 100 && (int) $request['blockTo'] === 102);
        $paths = Http::recorded()->map(fn (array $exchange): string => $exchange[0]->method().' '.parse_url($exchange[0]->url(), PHP_URL_PATH));
        $this->assertSame([
            'PUT /v4/subscription', 'POST /v4/subscription',
            'GET /v4/subscription/alert-1', 'GET '.$historyPath, 'GET /v4/subscription/alert-1',
        ], $paths->filter(fn (string $path): bool => str_contains($path, '/subscription') || str_contains($path, $historyPath))->values()->all());
        $this->assertCount(8, $paths->filter(fn (string $path): bool => $path === 'POST /'));
        $this->assertContains('GET /v4/data/rate/symbol', $paths);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url().$request->body().json_encode($request->headers()), CryptoPublicAccountFactory::EXAMPLE_TPUB));
        Http::assertSentCount(14);
    }

    public function test_new_bitcoin_address_receives_a_payment_at_derivation_height_before_the_alert_is_live(): void
    {
        $provider = [];
        $order = $this->openBitcoinCheckout($provider);
        $txid = str_repeat('e', 64);
        $provider['history'] = [['hash' => $txid, 'blockNumber' => 100, 'outputs' => [['address' => $provider['address']]]]];
        $service = app(CryptoCheckoutService::class);

        $service->process($order->merchant_id, $order->id);
        $payment = CryptoPaymentRequest::query()->where('order_id', $order->id)->sole();
        $this->assertDatabaseHas('crypto_address_monitors', ['id' => $payment->current_monitor_id, 'status' => 'active']);
        $this->assertDatabaseCount('crypto_webhook_receipts', 0);

        $provider['head'] = 102;
        $service->process($order->merchant_id, $order->id);

        $this->getJson($this->endpoint($order))->assertOk()->assertJsonPath('state', 'confirming')
            ->assertJsonPath('can_requote', false)->assertJsonPath('address', null);
        $this->assertDatabaseHas('crypto_webhook_receipts', ['crypto_payment_request_id' => $payment->id,
            'transaction_hash' => $txid, 'signature_mode' => 'address_history', 'status' => 'pending']);
        $this->assertDatabaseCount('crypto_ledger_entries', 0);
    }

    public function test_bitcoin_handoff_restarts_a_scan_opened_in_the_same_second_before_activation(): void
    {
        $provider = [];
        $order = $this->openBitcoinCheckout($provider);
        $provider['on_subscribe'] = function () use ($order, &$provider): void {
            $payment = CryptoPaymentRequest::query()->where('order_id', $order->id)->sole();
            $payment->update(['history_query_state' => [
                'id' => '5f46987f-1617-4788-9f9a-85665048cab0', 'from' => 100, 'to' => 100, 'to_hash' => $provider['hashes'][100],
                'to_time' => now()->getTimestamp(), 'stage' => 0, 'cursor' => 50, 'started_at' => now()->toIso8601String(),
            ]]);
        };
        $service = app(CryptoCheckoutService::class);
        $service->process($order->merchant_id, $order->id);
        $provider['head'] = 102;

        $service->process($order->merchant_id, $order->id);

        $queries = Http::recorded(fn (Request $request): bool => str_contains($request->url(), '/transaction/history/utxos'));
        $this->assertCount(1, $queries);
        $query = $queries->first()[0];
        $this->assertSame([100, 102, 0], [(int) $query['blockFrom'], (int) $query['blockTo'], (int) $query['offset']]);
        $this->getJson($this->endpoint($order))->assertOk()->assertJsonPath('state', 'ready')->assertJsonPath('address', $provider['address']);
    }

    public function test_verified_early_bitcoin_webhook_waits_for_handoff_after_maintenance_recovers_the_alert(): void
    {
        Queue::fake();
        $provider = ['paused' => true];
        $order = $this->openBitcoinCheckout($provider);
        $service = app(CryptoCheckoutService::class);
        $settlement = app(CryptoSettlementService::class);
        $service->process($order->merchant_id, $order->id);
        $payment = CryptoPaymentRequest::query()->where('order_id', $order->id)->sole();
        $monitor = CryptoAddressMonitor::query()->findOrFail($payment->current_monitor_id);
        $this->assertSame('error', $monitor->status);

        $this->travelTo($monitor->next_attempt_at);
        $provider['paused'] = false;
        $this->assertTrue(app(CryptoAddressMonitorService::class)->synchronize($order->merchant_id, $monitor->id));
        $this->assertTrue(app(CryptoHistoryScanService::class)->scan($payment->network, $order->merchant_id, $payment->id));
        $txid = str_repeat('e', 64);
        $provider['head'] = 102;
        $provider['history'] = [['hash' => $txid, 'blockNumber' => 100, 'outputs' => [['address' => $provider['address']]]]];
        $binding = ['merchant_id' => $order->merchant_id, 'crypto_payment_request_id' => $payment->id, 'transaction_hash' => $txid];
        CryptoWebhookReceipt::factory()->create([...$binding, 'crypto_address_monitor_id' => $monitor->id, 'status' => 'verified']);
        CryptoChainEvent::factory()->create([...$binding, 'network' => $payment->network, 'asset' => 'BTC', 'event_position' => 'vout:0',
            'amount_units' => $payment->due_units, 'block_height' => 100, 'block_hash' => $provider['hashes'][100],
            'block_time' => now(), 'verified_at' => now(), 'confirmed_at' => now()]);

        $this->assertSame('waiting', $settlement->settle($order->merchant_id, $payment->id));
        $this->assertDatabaseCount('crypto_ledger_entries', 0);
        $service->process($order->merchant_id, $order->id);
        $this->assertDatabaseHas('crypto_checkouts', ['order_id' => $order->id, 'phase' => 'handoff', 'ready_at' => null]);
        $service->process($order->merchant_id, $order->id);

        $this->assertSame(102, $payment->fresh()->history_to_block);
        $this->getJson($this->endpoint($order))->assertJsonPath('state', 'confirming')->assertJsonPath('address', null);
        $this->assertSame('waiting', $settlement->settle($order->merchant_id, $payment->id));
        $observation = CryptoWebhookReceipt::query()->where('crypto_payment_request_id', $payment->id)->where('signature_mode', 'address_history')->sole();
        $this->assertSame('pending', $observation->status);
        $observation->update(['status' => 'verified', 'processed_at' => now()]);
        $this->assertSame('credited', $settlement->settle($order->merchant_id, $payment->id));
        $this->assertSame('credited', $settlement->settle($order->merchant_id, $payment->id));
        $this->assertDatabaseCount('crypto_ledger_entries', 1);
        $this->getJson($this->endpoint($order))->assertJsonPath('state', 'paid')->assertJsonPath('address', null);
    }

    public function test_locally_active_subscription_missing_remotely_cannot_start_checkout_handoff(): void
    {
        [$checkout, $monitor, $rpc] = $this->checkoutFixture();
        $monitor->update(['status' => 'active', 'subscription_id' => 'missing-alert', 'activated_at' => now(), 'expires_at' => now()->addMinutes(15)]);
        $this->fakeCheckoutProvider($rpc);

        app(CryptoCheckoutService::class)->process($checkout->merchant_id, $checkout->order_id);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET' && parse_url($request->url(), PHP_URL_PATH) === '/v4/subscription/missing-alert');
        $this->assertSame('cold', $monitor->fresh()->status);
        $this->assertNull($checkout->fresh()->handoff_at);
        $this->getJson($this->endpoint($monitor->paymentRequest->order))->assertOk()->assertJsonPath('address', null);
    }

    public function test_bitcoin_checkout_retries_its_legacy_subscription_without_repeating_history_until_handoff(): void
    {
        $genesis = str_repeat('a', 64);
        $hash = str_repeat('b', 64);
        $quote = app(CryptoQuoteService::class)->calculate('bitcoin-testnet:BTC', '100', 'USD', '1', '90000', '0', '1', '0');
        $quote['payment_config_snapshot'] = ['network' => 'bitcoin-testnet', 'asset' => 'BTC'];
        $quote['verification_policy'] = ['version' => 'utxo-canonical-v1', 'minimum_confirmations' => '3', 'genesis_hash' => $genesis];
        $monitor = $this->createCryptoMonitor(['network' => 'bitcoin-testnet', 'asset' => 'BTC', 'decimals' => 8,
            'quote_snapshot' => $quote, 'due_units' => $quote['due_units'], 'fee_units' => $quote['fee_units'], 'net_units' => $quote['net_units']],
            ['network' => 'bitcoin-testnet', 'address' => 'mipcBbFg9gMiCh81Kj8tqqdgoZub1ZJRfn']);
        $this->setCryptoSettings(['app.url' => 'http://localhost', 'crypto.checkout_enabled' => true,
            'crypto.verification_enabled' => true, 'crypto.settlement_enabled' => true, 'crypto.history_max_head_age_seconds' => '3600']);
        $order = $monitor->paymentRequest->order;
        $checkout = CryptoCheckout::factory()->create(['merchant_id' => $order->merchant_id, 'order_id' => $order->id,
            'payment_method_id' => $order->payment_method_id, 'current_request_id' => $monitor->crypto_payment_request_id,
            'requested_at' => now()->subMinute()]);
        $monitor->update(['status' => 'error', 'subscription_id' => 'alert-1', 'last_error_code' => 'remote_identity_mismatch']);
        $alert = $this->alertData($monitor);
        $alert['chain'] = 'bitcoin-testnet';
        $alert['attr']['chain'] = 'BTC';
        $alert['paused'] = true;
        $blockTime = now()->getTimestamp() + 7019;
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use ($genesis, $hash, $blockTime, &$alert) {
            if ($request->url() === 'https://bitcoin-testnet.gateway.tatum.io/') {
                $result = $this->bitcoinRpcResult($request, $genesis, $hash, $blockTime);

                return Http::response(['id' => 1, 'result' => $result, 'error' => null]);
            }
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/v4/data/blockchains/transaction/history/utxos') {
                return Http::response([]);
            }
            if ($path === '/v4/subscription' && $request->method() === 'PUT') {
                return Http::response('', 204);
            }
            if ($path === '/v4/subscription/alert-1' && $request->method() === 'GET') {
                return Http::response($alert);
            }
            $this->fail('Unexpected Bitcoin checkout provider request.');
        });
        $service = app(CryptoCheckoutService::class);
        $historyPages = fn (): int => Http::recorded(fn (Request $request): bool => str_contains($request->url(), '/transaction/history/utxos'))->count();

        $service->process($order->merchant_id, $order->id);
        $this->assertSame(1, $historyPages());
        $this->travel(30)->seconds();
        $service->process($order->merchant_id, $order->id);
        $this->assertSame(2, $monitor->fresh()->attempts);
        $this->assertSame(2, $checkout->fresh()->preparation_failures);
        $this->assertSame(1, $historyPages());

        $requestsBeforeRetry = Http::recorded()->count();
        $this->travel(31)->seconds();
        $service->process($order->merchant_id, $order->id);
        Http::assertSentCount($requestsBeforeRetry);
        $this->assertSame(2, $checkout->fresh()->preparation_failures);
        $this->getJson($this->endpoint($order))->assertOk()->assertJsonPath('address', null);

        $alert['paused'] = false;
        $this->travel(29)->seconds();
        $service->process($order->merchant_id, $order->id);
        $this->assertSame(1, $historyPages());
        $this->getJson($this->endpoint($order))->assertOk()->assertJsonPath('address', null);
        $service->process($order->merchant_id, $order->id);

        $this->assertSame(2, $historyPages());
        $this->assertSame('ready', $checkout->fresh()->status);
        $this->getJson($this->endpoint($order))->assertOk()->assertJsonPath('state', 'ready')
            ->assertJsonPath('request_id', $monitor->crypto_payment_request_id)->assertJsonPath('address', $monitor->address->address);
        $this->assertSame('alert-1', $monitor->fresh()->subscription_id);
        $this->assertDatabaseCount('crypto_addresses', 1);
        $this->assertDatabaseCount('crypto_payment_requests', 1);
        $this->assertDatabaseCount('crypto_address_monitors', 1);
        $this->assertDatabaseCount('crypto_ledger_entries', 0);
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST' && str_contains($request->url(), '/v4/subscription'));
    }

    public function test_reopen_restores_cold_address_without_changing_valid_quote_and_refresh_does_not_extend_ttl(): void
    {
        [$checkout, $monitor, $rpc] = $this->checkoutFixture();
        $monitor->update(['status' => 'cold', 'subscription_id' => 'old-alert', 'cancelled_at' => now()->subMinute()]);
        $checkout->update(['status' => 'ready']);
        $oldQuote = $monitor->paymentRequest->quote_snapshot;
        $order = $monitor->paymentRequest->order;
        $this->fakeCheckoutProvider($rpc);
        $this->postJson($this->endpoint($order), ['action' => 'open', 'request_id' => $monitor->crypto_payment_request_id])->assertStatus(202);
        app(CryptoCheckoutService::class)->process($order->merchant_id, $order->id);
        app(CryptoCheckoutService::class)->process($order->merchant_id, $order->id);
        $active = CryptoAddressMonitor::query()->where('generation', 2)->sole();
        $expires = $active->expires_at->toIso8601String();
        $this->assertSame($monitor->crypto_address_id, $active->crypto_address_id);
        $this->assertSame($oldQuote, $monitor->paymentRequest->fresh()->quote_snapshot);
        $this->postJson($this->endpoint($order), ['action' => 'open', 'request_id' => $monitor->crypto_payment_request_id])->assertStatus(202);
        $this->assertDatabaseCount('crypto_address_monitors', 2);
        $this->assertSame($expires, $active->fresh()->expires_at->toIso8601String());
        $this->getJson($this->endpoint($order))->assertJsonPath('state', 'ready');
    }

    public function test_open_keeps_a_live_quote_instead_of_returning_it_to_preparation(): void
    {
        [$checkout, $monitor] = $this->checkoutFixture();
        $handoff = now()->subMinutes(2);
        $monitor->update(['status' => 'active', 'activated_at' => $handoff, 'expires_at' => now()->addMinutes(15)]);
        $monitor->paymentRequest->update([
            'status' => 'ready', 'history_to_block' => 100, 'history_to_hash' => str_repeat('b', 64),
            'history_to_time' => now(), 'history_checked_at' => now(),
        ]);
        $checkout->update([
            'status' => 'ready', 'phase' => 'handoff', 'ready_at' => $handoff, 'handoff_at' => $handoff,
            'requested_at' => now()->subMinute(),
        ]);

        $this->postJson($this->endpoint($monitor->paymentRequest->order), [
            'action' => 'open', 'request_id' => $monitor->crypto_payment_request_id,
        ])->assertStatus(202);

        $fresh = $checkout->fresh();
        $this->assertSame('ready', $fresh->status);
        $this->assertSame('handoff', $fresh->phase);
        $this->assertTrue($fresh->handoff_at->equalTo($handoff));
        $this->assertTrue($fresh->ready_at->equalTo($handoff));
        $this->getJson($this->endpoint($monitor->paymentRequest->order))->assertOk()
            ->assertJsonPath('state', 'ready')
            ->assertJsonPath('address', $monitor->address->address);
    }

    public function test_open_refreshes_stale_history_without_replacing_the_live_quote_or_subscription(): void
    {
        $this->freezeSecond();
        [$checkout, $monitor, $rpc] = $this->checkoutFixture();
        $this->fakeCheckoutProvider($rpc);
        $request = $monitor->paymentRequest;
        $endpoint = $this->endpoint($request->order);
        $open = ['action' => 'open', 'request_id' => $request->id];
        $this->artisan('crypto:prepare-checkouts')->assertSuccessful();
        $this->artisan('crypto:prepare-checkouts')->assertSuccessful();
        $this->getJson($endpoint)->assertJsonPath('state', 'ready');
        $originalSubscription = $monitor->fresh()->only(['subscription_id', 'activated_at', 'expires_at']);

        $this->travel(61)->seconds();
        $this->getJson($endpoint)->assertJsonPath('state', 'checking')->assertJsonPath('address', null);
        $this->assertNull($checkout->fresh()->next_attempt_at);
        $this->postJson($endpoint, $open)->assertAccepted()->assertJsonPath('address', null);
        $this->assertSame('checking', $checkout->fresh()->status);

        $rpc['fail_address_history'] = true;
        $this->artisan('crypto:prepare-checkouts')->assertFailed();
        $nextAttempt = $checkout->fresh()->next_attempt_at;
        $this->postJson($endpoint, $open)->assertAccepted()->assertJsonPath('address', null);
        $this->assertSame($nextAttempt->toIso8601String(), $checkout->fresh()->next_attempt_at->toIso8601String());

        unset($rpc['fail_address_history']);
        $this->travelTo($nextAttempt);
        $this->artisan('crypto:prepare-checkouts')->assertSuccessful();
        $this->getJson($endpoint)->assertJsonPath('state', 'ready')
            ->assertJsonPath('request_id', $request->id)->assertJsonPath('address', $monitor->address->address)
            ->assertJsonPath('expires_at', $request->expires_at->toIso8601String());
        $freshRequest = $request->fresh();
        $freshMonitor = $monitor->fresh();
        $this->assertSame($request->quote_snapshot, $freshRequest->quote_snapshot);
        $this->assertSame($monitor->id, $freshRequest->current_monitor_id);
        $this->assertSame($originalSubscription['subscription_id'], $freshMonitor->subscription_id);
        $this->assertTrue($freshMonitor->activated_at->equalTo($originalSubscription['activated_at']));
        $this->assertTrue($freshMonitor->expires_at->equalTo($originalSubscription['expires_at']));
        $this->assertDatabaseCount('crypto_payment_requests', 1);
        $this->assertDatabaseCount('crypto_addresses', 1);
        $this->assertDatabaseCount('crypto_address_monitors', 1);
        $this->assertDatabaseCount('crypto_ledger_entries', 0);
        $this->assertCount(1, $rpc['alerts']);
    }

    public function test_reopen_backfills_payment_before_restoring_subscription_and_credits_only_once(): void
    {
        [$checkout, $monitor, $rpc] = $this->checkoutFixture(withPayment: true);
        $monitor->update(['status' => 'cold', 'cancelled_at' => now()->subMinute()]);
        $order = $monitor->paymentRequest->order;
        $this->fakeCheckoutProvider($rpc);
        app(CryptoCheckoutService::class)->process($order->merchant_id, $order->id);
        $this->assertDatabaseCount('crypto_webhook_receipts', 1);
        $this->getJson($this->endpoint($order))->assertJsonPath('state', 'confirming')->assertJsonPath('address', null);
        $this->artisan('crypto:verify-receipts')->assertSuccessful();
        $this->artisan('crypto:settle-payments')->assertSuccessful();
        $this->artisan('crypto:settle-payments')->assertSuccessful();
        $this->get('/payment/'.$order->payment_link_token)->assertOk();
        $this->getJson($this->endpoint($order))->assertJsonPath('state', 'paid')->assertJsonPath('address', null);
        $this->assertNull($order->fresh()->risk_reservation_status);
        $this->assertDatabaseCount('crypto_ledger_entries', 1);
        $this->assertDatabaseCount('crypto_address_monitors', 1);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/v4/subscription'));
    }

    #[DataProvider('notificationVersions')]
    public function test_crypto_backfill_credits_once_and_uses_the_order_notification_version_after_group_changes(int $webhookVersion): void
    {
        [$checkout, $monitor, $rpc] = $this->checkoutFixture(withPayment: true);
        $order = $monitor->paymentRequest->order;
        $group = PaymentGroup::create([
            'merchant_id' => $order->merchant_id, 'group_key' => 'crypto-test', 'group_name' => 'Crypto test',
            'is_active' => true, 'is_combine_payment_enabled' => $webhookVersion === 2, 'max_combined_amount' => '10000.00',
        ]);
        $group->paymentMethods()->attach($order->payment_method_id);
        $order->update(['notify_url' => 'https://shop.example.com/notify', 'risk_reservation_status' => 'held',
            'payment_group_id' => $group->id, 'webhook_version' => $webhookVersion]);
        $group->update(['is_combine_payment_enabled' => $webhookVersion === 1]);
        $monitor->update(['status' => 'cold', 'cancelled_at' => now()->subMinute()]);
        $fiatBalances = $this->merchant->fresh()->only(['balance', 'frozen_balance', 'pending_settlement_balance']);
        Queue::fake();
        $this->fakeCheckoutProvider($rpc);

        app(CryptoCheckoutService::class)->process($order->merchant_id, $order->id);
        $this->artisan('crypto:verify-receipts')->assertSuccessful();
        $this->artisan('crypto:settle-payments')->assertSuccessful();
        $this->artisan('crypto:settle-payments')->assertSuccessful();

        $this->getJson($this->endpoint($order))->assertOk()->assertJsonPath('state', 'paid');
        $this->assertSame('consumed', $order->fresh()->risk_reservation_status);
        $this->assertDatabaseCount('crypto_ledger_entries', 1);
        $this->assertDatabaseCount('combined_orders', 0);
        $this->assertDatabaseCount('order_settlements', 0);
        $this->assertDatabaseCount('merchant_balance_transactions', 0);
        $this->assertSame($fiatBalances, $this->merchant->fresh()->only(array_keys($fiatBalances)));
        $notification = OrderNotificationAttempt::sole();
        $this->assertSame('paid', $notification->request_payload['status']);
        if ($webhookVersion === 2) {
            $this->assertSame('single', $notification->request_payload['order_type']);
            $this->assertSame([], $notification->request_payload['children']);
            $this->assertNotEmpty($notification->event_id);
        } else {
            $this->assertArrayNotHasKey('order_type', $notification->request_payload);
            $this->assertArrayNotHasKey('children', $notification->request_payload);
            $this->assertNull($notification->event_id);
        }
        $this->assertNull($notification->combined_order_id);
    }

    public static function notificationVersions(): array
    {
        return ['V1' => [1], 'V2' => [2]];
    }

    public function test_zero_expiry_reopens_an_old_crypto_link_without_extending_the_quote(): void
    {
        [, $monitor, $rpc] = $this->checkoutFixture(requestOverrides: [
            'created_at' => CarbonImmutable::parse('2026-11-11 11:44:00'),
            'expires_at' => CarbonImmutable::parse('2026-11-11 11:59:00'),
        ]);
        $order = $monitor->paymentRequest->order;
        $order->forceFill(['created_at' => now()->subYear()])->save();
        $this->fakeCheckoutProvider($rpc);
        $endpoint = $this->endpoint($order);
        $service = app(CryptoCheckoutService::class);

        SystemConfig::set('payment_link.expire_days', '15');
        $this->getJson($endpoint)->assertNotFound();

        SystemConfig::set('payment_link.expire_days', '0');
        $this->get('/payment/'.$order->payment_link_token)->assertOk()->assertViewIs('payment.crypto');
        $this->getJson(str_replace('localhost', 'wrong.example', $endpoint))->assertNotFound();
        $this->postJson($endpoint, ['action' => 'open', 'request_id' => $monitor->crypto_payment_request_id])->assertAccepted();
        $service->process($order->merchant_id, $order->id);

        $this->getJson($endpoint)->assertOk()->assertJsonPath('state', 'expired')
            ->assertJsonPath('can_requote', true)->assertJsonPath('address', null);
        $this->assertDatabaseCount('crypto_payment_requests', 1);

        $this->postJson($endpoint, ['action' => 'requote', 'request_id' => $monitor->crypto_payment_request_id])->assertAccepted();
        $service->process($order->merchant_id, $order->id);
        $next = CryptoPaymentRequest::query()->where('replaces_request_id', $monitor->crypto_payment_request_id)->sole();
        $this->assertSame(900, $next->expires_at->getTimestamp() - $next->created_at->getTimestamp());
    }

    public function test_zero_expiry_returns_404_for_a_deleted_crypto_order(): void
    {
        [, $monitor] = $this->checkoutFixture();
        SystemConfig::set('payment_link.expire_days', '0');
        $order = $monitor->paymentRequest->order;
        $order->delete();

        $this->getJson($this->endpoint($order))->assertNotFound();
    }

    public function test_expired_quote_requires_explicit_action_and_uses_new_address_with_frozen_service_fee(): void
    {
        [$checkout, $monitor, $rpc] = $this->checkoutFixture(requestOverrides: ['expires_at' => CarbonImmutable::parse('2026-11-11 11:59:00')]);
        $order = $monitor->paymentRequest->order;
        $this->fakeCheckoutProvider($rpc);
        app(CryptoCheckoutService::class)->process($order->merchant_id, $order->id);
        $this->getJson($this->endpoint($order))->assertJsonPath('state', 'expired')->assertJsonPath('can_requote', true);
        $this->assertDatabaseCount('crypto_payment_requests', 1);
        PaymentMethod::query()->findOrFail($checkout->payment_method_id)->update(['fee_percent' => '10']);
        $rpc['price'] = '2000';
        $this->postJson($this->endpoint($order), ['action' => 'requote', 'request_id' => $monitor->crypto_payment_request_id])->assertStatus(202);
        app(CryptoCheckoutService::class)->process($order->merchant_id, $order->id);
        app(CryptoCheckoutService::class)->process($order->merchant_id, $order->id);
        app(CryptoCheckoutService::class)->process($order->merchant_id, $order->id);
        $next = CryptoPaymentRequest::query()->latest('id')->first();
        $this->assertSame($monitor->crypto_payment_request_id, $next->replaces_request_id);
        $this->assertSame('1', $next->quote_snapshot['fee_percent']);
        $this->assertSame('51000000000000000', $next->due_units);
        $this->assertNotSame($monitor->crypto_address_id, $next->crypto_address_id);
        $this->assertDatabaseCount('crypto_addresses', 2);
        $this->getJson($this->endpoint($order))->assertJsonPath('state', 'ready')->assertJsonPath('request_id', $next->id);
        $this->postJson($this->endpoint($order), ['action' => 'requote', 'request_id' => $monitor->crypto_payment_request_id])->assertStatus(409);
        $this->assertDatabaseCount('crypto_payment_requests', 2);
    }

    public function test_payment_during_subscription_handoff_hides_address_and_blocks_requote(): void
    {
        [$checkout, $monitor, $rpc] = $this->checkoutFixture();
        $order = $monitor->paymentRequest->order;
        $rpc['after_subscribe'] = function () use (&$rpc, $monitor): void {
            $rpc['head'] = 103;
            $this->addHistoryTransfer($rpc, $monitor, 103, str_repeat('e', 64), $monitor->paymentRequest->due_units);
        };
        $this->fakeCheckoutProvider($rpc);
        app(CryptoCheckoutService::class)->process($order->merchant_id, $order->id);
        app(CryptoCheckoutService::class)->process($order->merchant_id, $order->id);
        $this->getJson($this->endpoint($order))->assertJsonPath('state', 'confirming')->assertJsonPath('address', null);
        $this->assertDatabaseCount('crypto_payment_requests', 1);
        $this->assertDatabaseCount('crypto_webhook_receipts', 1);
    }

    public function test_expiry_during_subscription_retry_discovers_a_payment_made_while_the_alert_was_unavailable(): void
    {
        [$checkout, $monitor, $rpc] = $this->checkoutFixture(requestOverrides: ['expires_at' => CarbonImmutable::parse('2026-11-11 12:00:45')]);
        $order = $monitor->paymentRequest->order;
        $monitor->update(['subscription_id' => 'alert-1']);
        $rpc['alerts']['alert-1'] = [...$this->alertData($monitor), 'paused' => true];
        $this->fakeCheckoutProvider($rpc);

        $this->artisan('crypto:prepare-checkouts')->assertSuccessful();
        $this->assertSame('error', $monitor->fresh()->status);
        $this->assertDatabaseCount('crypto_webhook_receipts', 0);
        $rpc['head'] = $rpc['finalized'] = 105;
        $this->addHistoryTransfer($rpc, $monitor, 103, str_repeat('e', 64), $monitor->paymentRequest->due_units);
        $this->travel(46)->seconds();
        $this->artisan('crypto:prepare-checkouts')->assertSuccessful();

        $this->getJson($this->endpoint($order))->assertOk()->assertJsonPath('state', 'confirming')
            ->assertJsonPath('can_requote', false)->assertJsonPath('address', null);
        $this->assertNull($checkout->fresh()->next_attempt_at);
        $this->artisan('crypto:verify-receipts')->assertSuccessful();
        $this->artisan('crypto:settle-payments')->assertSuccessful();
        $this->assertNotNull($order->fresh()->paid_at);
        $this->assertDatabaseCount('crypto_ledger_entries', 1);
    }

    public function test_failed_history_never_shows_address_and_worker_retries_without_duplicate_requests(): void
    {
        [$checkout, $monitor, $rpc] = $this->checkoutFixture();
        $order = $monitor->paymentRequest->order;
        $order->update(['merchant_order_no' => 'shop-history-retry']);
        $checkout->update(['preparation_failures' => 2]);
        $rpc['fail_method'] = 'eth_getLogs';
        $this->fakeCheckoutProvider($rpc);
        Log::spy();

        $this->artisan('crypto:prepare-checkouts')->expectsOutput('Provider HTTP status: 503.')->assertFailed();

        Log::shouldHaveReceived('error')->with('Crypto checkout preparation failed for order.', Mockery::capture($context))->once();
        $this->assertSame($checkout->id, $context['checkout_id']);
        $this->assertSame($order->id, $context['order_id']);
        $this->assertSame($order->order_no, $context['order_no']);
        $this->assertSame('shop-history-retry', $context['merchant_order_no']);
        $this->assertSame($order->merchant_id, $context['merchant_id']);
        $this->assertStringContainsString('CryptoHistoryScanService::scan', $context['step']);
        $this->assertSame('Tatum address history request failed.', $context['cause']);
        $this->assertSame(503, $context['provider_http_status']);
        $this->assertSame(3, $context['preparation_failures']);
        $this->assertFalse($context['retry_exhausted']);
        $this->assertSame('preparation_retry', $checkout->fresh()->error_code);
        $this->getJson($this->endpoint($order))->assertJsonPath('address', null)->assertDontSee('credential');
        unset($rpc['fail_method']);
        $this->travel(61)->seconds();
        $this->artisan('crypto:prepare-checkouts')->assertSuccessful();
        $this->artisan('crypto:prepare-checkouts')->assertSuccessful();
        $this->assertSame('ready', $checkout->fresh()->status);
        $this->assertSame(3, $checkout->fresh()->preparation_failures);
        $this->assertDatabaseCount('crypto_payment_requests', 1);
    }

    public function test_three_failed_retries_stop_preparation_even_if_the_order_is_reopened_or_requoted(): void
    {
        [$checkout, $monitor] = $this->checkoutFixture();
        $order = $monitor->paymentRequest->order;
        $endpoint = $this->endpoint($order);
        Http::fake(fn () => Http::response([], 403));

        for ($failures = 1; $failures <= 3; $failures++) {
            $this->artisan('crypto:prepare-checkouts')->assertFailed();
            $checkout->refresh();
            $this->assertSame($failures, $checkout->preparation_failures);
            $this->assertSame('checking', $checkout->status);
            $this->assertTrue($checkout->next_attempt_at->isFuture());

            $this->artisan('crypto:prepare-checkouts')->assertSuccessful();
            Http::assertSentCount($failures);
            $this->travelTo($checkout->next_attempt_at);
        }

        $this->artisan('crypto:prepare-checkouts')->assertFailed();
        $checkout->refresh();
        $this->assertSame(4, $checkout->preparation_failures);
        $this->assertSame('failed', $checkout->status);
        $this->assertSame('preparation_exhausted', $checkout->error_code);
        $this->assertNull($checkout->next_attempt_at);

        $this->travelTo($monitor->paymentRequest->expires_at->addMinute());
        foreach (['open', 'requote'] as $action) {
            $this->postJson($endpoint, ['action' => $action, 'request_id' => $checkout->current_request_id])
                ->assertAccepted()->assertJsonPath('state', 'failed')->assertJsonPath('can_requote', false);
        }
        $this->getJson($endpoint)->assertOk()->assertJsonPath('state', 'failed')->assertJsonPath('address', null);
        $this->artisan('crypto:prepare-checkouts')->assertSuccessful();
        Http::assertSentCount(4);
        $this->assertNull($checkout->fresh()->next_attempt_at);
        $this->assertDatabaseCount('crypto_payment_requests', 1);
    }

    public function test_subscription_lookup_outage_after_handoff_retries_the_lookup_before_refreshing_history(): void
    {
        [, $monitor, $rpc] = $this->checkoutFixture();
        $this->fakeCheckoutProvider($rpc);
        Sleep::fake();
        $this->artisan('crypto:prepare-checkouts')->assertSuccessful();
        $lookupPath = '/v4/subscription/'.$monitor->fresh()->subscription_id;
        $healthyProvider = $rpc['provider_handler'];
        $rpc['provider_handler'] = fn (Request $request) => parse_url($request->url(), PHP_URL_PATH) === $lookupPath
            ? Http::response([], 503) : $healthyProvider($request);
        $historyPages = fn (): int => Http::recorded(fn (Request $request): bool => str_contains($request->url(), '/v4/data/transaction/history'))->count();
        Log::spy();

        $this->artisan('crypto:prepare-checkouts')->assertFailed();
        Log::shouldHaveReceived('error')->with('Crypto checkout preparation failed for order.', Mockery::capture($context))->once();
        $this->assertSame('handoff', $context['phase_at_start']);
        $this->assertStringContainsString('CryptoAddressMonitorService::checkActive', $context['step']);
        $this->assertSame('Tatum subscription lookup failed.', $context['cause']);
        $this->assertSame(503, $context['provider_http_status']);
        $this->assertSame(2, $historyPages());
        $this->travel(70)->seconds();
        $this->artisan('crypto:prepare-checkouts')->assertFailed();
        $this->assertSame(2, $historyPages());
        $this->getJson($this->endpoint($monitor->paymentRequest->order))->assertOk()->assertJsonPath('address', null);

        $rpc['provider_handler'] = $healthyProvider;
        $this->travelTo($monitor->fresh()->next_attempt_at);
        $this->artisan('crypto:prepare-checkouts')->assertSuccessful();
        $this->artisan('crypto:prepare-checkouts')->assertSuccessful();
        $this->assertSame(3, $historyPages());
        $this->getJson($this->endpoint($monitor->paymentRequest->order))->assertOk()->assertJsonPath('state', 'ready');
    }

    public function test_waiting_for_the_subscription_lock_does_not_spend_the_last_retry(): void
    {
        [$checkout, $monitor, $rpc] = $this->checkoutFixture();
        $checkout->update(['phase' => 'subscribing', 'preparation_failures' => 3]);
        $this->fakeCheckoutProvider($rpc);
        Sleep::fake(syncWithCarbon: true);
        $lock = Cache::lock('crypto-subscription:'.$monitor->id, 120);
        $this->assertTrue($lock->get());

        $this->artisan('crypto:prepare-checkouts')->assertSuccessful();

        $checkout->refresh();
        $this->assertSame('checking', $checkout->status);
        $this->assertSame(3, $checkout->preparation_failures);
        $this->assertTrue($checkout->next_attempt_at->isFuture());
        Http::assertNothingSent();
        $lock->release();
        $this->travelTo($checkout->next_attempt_at);
        $this->artisan('crypto:prepare-checkouts')->assertSuccessful();
        $this->assertSame('handoff', $checkout->fresh()->phase);
    }

    public function test_a_rejected_subscription_on_the_last_retry_stops_the_checkout(): void
    {
        [$checkout, $monitor, $rpc] = $this->checkoutFixture();
        $checkout->update(['preparation_failures' => 3]);
        $monitor->update(['subscription_id' => 'alert-1']);
        $rpc['alerts']['alert-1'] = [...$this->alertData($monitor), 'paused' => true];
        $this->fakeCheckoutProvider($rpc);
        Log::spy();

        $this->artisan('crypto:maintain-subscriptions --limit=1')
            ->expectsOutput('Processed 0 monitor(s); 0 failed or require safety checks.')->assertSuccessful();
        $this->assertTrue(app(CryptoAddressMonitorService::class)->synchronize($monitor->merchant_id, $monitor->id));
        Http::assertNothingSent();
        $this->artisan('crypto:prepare-checkouts')->assertFailed();

        $checkout->refresh();
        $this->assertSame('failed', $checkout->status);
        $this->assertNull($checkout->next_attempt_at);
        Log::shouldHaveReceived('error')->with('Crypto checkout preparation failed for order.', Mockery::capture($context))->once();
        $this->assertSame(4, $context['preparation_failures']);
        $this->assertTrue($context['retry_exhausted']);
        $this->assertStringContainsString('remote_identity_mismatch', $context['cause']);
    }

    public function test_untrusted_preparation_exception_text_is_excluded_from_the_order_error_log(): void
    {
        [$checkout] = $this->checkoutFixture();
        Http::fake(fn () => throw new DomainException('Read failed at https://example.test/private?key=secret-marker'));
        Log::spy();

        $this->artisan('crypto:prepare-checkouts')->assertFailed();

        Log::shouldHaveReceived('error')->with('Crypto checkout preparation failed for order.', Mockery::capture($context))->once();
        $this->assertSame($checkout->order_id, $context['order_id']);
        $this->assertStringContainsString('CryptoHistoryScanService::scan', $context['step']);
        $this->assertSame(DomainException::class, $context['exception']);
        $logged = json_encode($context, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('secret-marker', $logged);
        $this->assertStringNotContainsString('example.test', $logged);
    }

    public function test_public_boundary_rejects_wrong_host_invalid_action_stale_tab_and_disabled_channel(): void
    {
        [$checkout, $monitor, $rpc] = $this->checkoutFixture();
        Http::preventStrayRequests();
        $order = $monitor->paymentRequest->order;
        $this->getJson(str_replace('localhost', 'wrong.example', $this->endpoint($order)))->assertNotFound();
        $this->postJson($this->endpoint($order), ['action' => 'sign', 'request_id' => -1])->assertUnprocessable();
        $this->postJson($this->endpoint($order), ['action' => 'open', 'request_id' => $monitor->crypto_payment_request_id + 1])->assertStatus(409);
        PaymentMethod::query()->findOrFail($checkout->payment_method_id)->update(['is_active' => false]);
        $this->postJson($this->endpoint($order), ['action' => 'open', 'request_id' => $monitor->crypto_payment_request_id])->assertStatus(409);
        $this->getJson($this->endpoint($order))->assertJsonPath('state', 'unavailable')->assertJsonPath('address', null);
        Http::assertNothingSent();
    }

    public function test_same_order_lock_suppresses_concurrent_reopen_and_worker(): void
    {
        [$checkout, $monitor, $rpc] = $this->checkoutFixture();
        Http::preventStrayRequests();
        $lock = Cache::lock('crypto-checkout:'.$checkout->order_id, 600);
        $this->assertTrue($lock->get());
        try {
            app(CryptoCheckoutService::class)->process($checkout->merchant_id, $checkout->order_id);
            $this->postJson($this->endpoint($monitor->paymentRequest->order), ['action' => 'open', 'request_id' => $monitor->crypto_payment_request_id])->assertStatus(202);
            Http::assertNothingSent();
            $this->assertDatabaseCount('crypto_address_monitors', 1);
        } finally {
            $lock->release();
        }
    }

    private function endpoint(Order $order): string
    {
        return 'http://localhost/payment/'.$order->payment_link_token.'/crypto';
    }

    private function bitcoinRpcResult(Request $request, string $genesis, string $hash, int $blockTime): array|string
    {
        return match ($request['method']) {
            'getblockhash' => $request['params'][0] === 0 ? $genesis : $hash,
            'getblockchaininfo' => ['chain' => 'test', 'blocks' => 100, 'bestblockhash' => $hash, 'initialblockdownload' => false],
            'getblock' => ['height' => 100, 'hash' => $hash, 'previousblockhash' => str_repeat('c', 64), 'time' => $blockTime],
            default => throw new DomainException('Unexpected Bitcoin fixture RPC.'),
        };
    }

    public function test_new_unified_order_derives_once_and_recovers_after_subscription_failure(): void
    {
        [$checkout, $monitor, $rpc] = $this->checkoutFixture();
        $group = PaymentGroup::create(['merchant_id' => $this->merchant->id, 'group_key' => 'new-crypto', 'group_name' => 'Crypto', 'is_active' => true]);
        $group->paymentMethods()->attach($checkout->payment_method_id, ['priority' => 100]);
        $original = $monitor->paymentRequest->order;
        $data = $original->only(['currency', 'subtotal', 'shipping_fee', 'discount', 'tax', 'amount',
            'customer_first_name', 'customer_last_name', 'customer_email', 'customer_phone', 'shipping_address_line1', 'shipping_city', 'shipping_country', 'shipping_zip']);
        $data += ['shipping_state' => 'NY', 'merchant_order_no' => 'new-quote', 'group_key' => $group->group_key,
            'items' => [['product_id' => '1', 'product_url' => 'https://shop.example/product', 'product_name' => 'Test', 'unit_price' => '100', 'quantity' => 1]]];
        Http::preventStrayRequests();
        $order = app(OrderCreationService::class)->createOrder($data, $this->merchant, $this->application, 'manual');
        $this->get($order->pay_url)->assertOk();
        $this->getJson($this->endpoint($order))->assertOk()->assertJsonPath('request_id', null);
        $this->postJson($this->endpoint($order), ['action' => 'open', 'request_id' => null])->assertAccepted();
        $this->postJson($this->endpoint($order), ['action' => 'open', 'request_id' => null])->assertAccepted();
        Http::assertNothingSent();
        $this->fakeCheckoutProvider($rpc);
        app(CryptoCheckoutService::class)->process($order->merchant_id, $order->id);
        $new = CryptoCheckout::query()->where('order_id', $order->id)->sole();
        $request = CryptoPaymentRequest::query()->findOrFail($new->current_request_id);
        $this->assertSame(CryptoPublicAccountFactory::ETH_ADDRESSES[2], $request->cryptoAddress->address);
        $this->assertSame('handoff', $new->phase);
        $active = CryptoAddressMonitor::query()->findOrFail($request->current_monitor_id);
        $rpc['alerts'][$active->subscription_id]['paused'] = true;
        app(CryptoCheckoutService::class)->process($order->merchant_id, $order->id);
        $this->getJson($this->endpoint($order))->assertJsonPath('state', 'checking')->assertJsonPath('address', null);
        $historyPages = fn (): int => Http::recorded(fn (Request $request): bool => str_contains($request->url(), '/v4/data/transaction/history'))->count();
        $pagesBeforeRetry = $historyPages();
        $this->travel(70)->seconds();
        app(CryptoCheckoutService::class)->process($order->merchant_id, $order->id);
        $this->assertSame($pagesBeforeRetry, $historyPages());
        $rpc['alerts'][$active->subscription_id]['paused'] = false;
        $this->travel(61)->seconds();
        app(CryptoCheckoutService::class)->process($order->merchant_id, $order->id);
        app(CryptoCheckoutService::class)->process($order->merchant_id, $order->id);
        $this->getJson($this->endpoint($order))->assertJsonPath('state', 'ready');
        $this->assertSame(1, CryptoPaymentRequest::query()->where('order_id', $order->id)->count());
        $this->assertDatabaseCount('crypto_address_allocations', 1);
        $this->assertSame(1, Http::recorded(fn ($request) => $request->method() === 'POST' && str_contains($request->url(), '/subscription'))->count());
        $this->travel(5)->seconds();
        $rpc['head'] = $rpc['finalized'] = 105;
        $this->addHistoryTransfer($rpc, $active, 103, str_repeat('f', 64), $request->due_units);
        $request->update(['history_next_attempt_at' => now()]);
        for ($i = 0; $i < 3; $i++) {
            app(CryptoHistoryScanService::class)->scan($request->network, $request->merchant_id, $request->id);
            if ($request->fresh()->history_query_state === null) {
                break;
            }
        }
        $this->artisan('crypto:verify-receipts')->assertSuccessful();
        $this->artisan('crypto:settle-payments')->assertSuccessful();
        $this->assertNotNull($order->fresh()->paid_at);
        $this->assertSame('40392000000000000', CryptoLedgerEntry::query()->where('order_id', $order->id)->sole()->amount_units);
        $this->assertDatabaseCount('merchant_balance_transactions', 0);
    }

    public function test_old_address_payment_during_requote_prevents_publication_of_new_address(): void
    {
        [$checkout, $monitor, $rpc] = $this->checkoutFixture(requestOverrides: ['expires_at' => CarbonImmutable::parse('2026-11-11 11:59:00')]);
        $order = $monitor->paymentRequest->order;
        $this->fakeCheckoutProvider($rpc);
        app(CryptoCheckoutService::class)->process($order->merchant_id, $order->id);
        $this->postJson($this->endpoint($order), ['action' => 'requote', 'request_id' => $monitor->crypto_payment_request_id])->assertStatus(202);
        app(CryptoCheckoutService::class)->process($order->merchant_id, $order->id);
        $rpc['after_subscribe'] = function (CryptoAddressMonitor $newMonitor) use (&$rpc, $monitor): void {
            $rpc['head'] = $rpc['finalized'] = 105;
            $this->addHistoryTransfer($rpc, $monitor, 103, str_repeat('e', 64), $monitor->paymentRequest->due_units);
            $this->addHistoryTransfer($rpc, $newMonitor, 103, str_repeat('f', 64), $newMonitor->paymentRequest->due_units);
        };
        app(CryptoCheckoutService::class)->process($order->merchant_id, $order->id);
        app(CryptoCheckoutService::class)->process($order->merchant_id, $order->id);
        $this->getJson($this->endpoint($order))->assertJsonPath('state', 'confirming')->assertJsonPath('address', null);
        $this->assertSame($monitor->crypto_payment_request_id, CryptoWebhookReceipt::query()->where('transaction_hash', str_repeat('e', 64))->sole()->crypto_payment_request_id);
        $this->artisan('crypto:verify-receipts')->assertSuccessful();
        $this->artisan('crypto:settle-payments')->assertSuccessful();
        $this->getJson($this->endpoint($order))->assertJsonPath('state', 'review')->assertJsonPath('address', null);
        $this->assertDatabaseCount('crypto_ledger_entries', 0);
        $this->assertDatabaseCount('crypto_payment_requests', 2);
        $this->assertSame('multiple_requests_received', CryptoPaymentRequest::query()->latest('id')->first()->review_reason);
    }

    public function test_public_reopen_requires_csrf_and_read_polling_has_separate_rate_budget(): void
    {
        [$checkout, $monitor, $rpc] = $this->checkoutFixture();
        Http::preventStrayRequests();
        $order = $monitor->paymentRequest->order;
        for ($i = 0; $i < 15; $i++) {
            $this->getJson($this->endpoint($order))->assertOk();
        }
        for ($i = 0; $i < 6; $i++) {
            $this->postJson($this->endpoint($order), ['action' => 'open', 'request_id' => $monitor->crypto_payment_request_id])->assertStatus(202);
        }
        $this->postJson($this->endpoint($order), ['action' => 'open', 'request_id' => $monitor->crypto_payment_request_id])->assertStatus(429);
        $this->getJson($this->endpoint($order))->assertOk();
        $this->app->instance('env', 'production');
        $this->postJson($this->endpoint($order), ['action' => 'open', 'request_id' => $monitor->crypto_payment_request_id])->assertStatus(419);
        Http::assertNothingSent();
    }

    public function test_remote_subscription_disappearing_during_handoff_is_rebuilt_after_another_backfill(): void
    {
        [$checkout, $monitor, $rpc] = $this->checkoutFixture();
        $order = $monitor->paymentRequest->order;
        $this->fakeCheckoutProvider($rpc);
        app(CryptoCheckoutService::class)->process($order->merchant_id, $order->id);
        $rpc['alerts'] = [];
        app(CryptoCheckoutService::class)->process($order->merchant_id, $order->id);
        $this->assertSame('cold', $monitor->fresh()->status);
        $this->getJson($this->endpoint($order))->assertJsonPath('address', null);
        $this->travel(31)->seconds();
        app(CryptoCheckoutService::class)->process($order->merchant_id, $order->id);
        app(CryptoCheckoutService::class)->process($order->merchant_id, $order->id);
        $this->getJson($this->endpoint($order))->assertJsonPath('state', 'ready');
        $this->assertDatabaseCount('crypto_address_monitors', 2);
        $this->assertDatabaseCount('crypto_payment_requests', 1);
    }

    public function test_worker_cannot_process_another_merchants_order_and_paid_or_cancelled_links_never_reopen(): void
    {
        [$checkout, $monitor, $rpc] = $this->checkoutFixture();
        Http::preventStrayRequests();
        $order = $monitor->paymentRequest->order;
        try {
            app(CryptoCheckoutService::class)->process($order->merchant_id + 1, $order->id);
            $this->fail('Foreign merchant reached checkout preparation.');
        } catch (DomainException) {
            $this->assertNull($checkout->fresh()->error_code);
            $this->assertSame(0, $checkout->fresh()->preparation_failures);
        }
        $order->update(['status' => 'cancelled']);
        $this->getJson($this->endpoint($order))->assertJsonPath('state', 'unavailable');
        $this->postJson($this->endpoint($order), ['action' => 'open', 'request_id' => $monitor->crypto_payment_request_id])->assertStatus(409);
        $this->assertDatabaseCount('crypto_payment_requests', 1);
        Http::assertNothingSent();
    }
}
