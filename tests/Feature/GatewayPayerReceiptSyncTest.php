<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesTestOrders;
use Tests\TestCase;

class GatewayPayerReceiptSyncTest extends TestCase
{
    use CreatesTestOrders;
    use RefreshDatabase;

    public function test_sync_acknowledges_committed_deliveries_and_safely_retries_a_lost_ack(): void
    {
        $this->createMerchantAndApplication();
        $method = $this->makePaymentMethod('receipt_sync');
        config(['payment_gateway.webhook_secret' => 'test-archive-key']);
        $delivery = (string) Str::uuid();
        $body = "{\n \"id\": \"evt_test\", \"type\": \"payment_intent.created\"\n}";
        $receipt = [
            'delivery_id' => $delivery, 'source' => 'webhook', 'provider' => 'stripe',
            'captured_at' => '2026-11-30T00:00:00Z', 'verification' => 'unverified', 'payment_confirmed' => false,
            's_order_id' => null, 'transaction_id' => null, 'event_id' => 'evt_test', 'event_type' => 'payment_intent.created',
            'raw_body_base64' => base64_encode($body), 'body_sha256' => hash('sha256', $body), 'lookup_component' => null,
            'provider_account_key' => null, 'livemode' => null, 'provider_order_id' => null, 'payment_method' => null,
            'headers' => [], 'request_method' => 'POST', 'request_path' => '/wp-json/payment-plugin/v1/webhook/stripe',
            'api_version' => null, 'occurred_at' => null,
        ];
        $acknowledgments = 0;
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use ($method, $receipt, $delivery, &$acknowledgments) {
            $action = basename(parse_url($request->url(), PHP_URL_PATH));
            parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);
            $this->assertSame($method->domain_client_id, $query['consumer_key']);
            $this->assertSame($method->domain_client_sk, $query['consumer_secret']);
            $timestamp = $request->header('X-PGA-Archive-Time')[0];
            $signed = implode("\n", ['pga-archive-v1', $action, $timestamp, hash('sha256', $request->body()), hash('sha256', $query['consumer_key'])]);
            $this->assertSame(hash_hmac('sha256', $signed, 'test-archive-key'), $request->header('X-PGA-Archive-Signature')[0]);
            if ($action === 'claim') {
                return Http::response(['code' => 0, 'data' => ['deliveries' => [$receipt]]]);
            }
            $this->assertSame('ack', $action);
            $this->assertSame([$delivery], $request->data()['delivery_ids']);
            $this->assertDatabaseHas('gateway_webhook_receipts', ['delivery_id' => $delivery]);

            return ++$acknowledgments === 1
                ? Http::response([], 503)
                : Http::response(['code' => 0, 'data' => ['acknowledged' => 1]]);
        });

        // With a single configured channel, the failed ack is recovered on the next pass.
        $this->artisan('gateway:sync-payer-receipts')->assertFailed();
        $this->makePaymentMethod('same_site');
        $this->artisan('gateway:sync-payer-receipts')->assertSuccessful();
        Http::assertSentCount(4);
        $this->assertDatabaseCount('gateway_webhook_receipts', 1);
        $this->assertDatabaseCount('payment_payer_snapshots', 0);
    }

    public function test_only_committed_items_in_a_mixed_batch_are_acknowledged_and_an_older_site_is_skipped(): void
    {
        $this->createMerchantAndApplication();
        $this->makePaymentMethod('new_site');
        $this->makePaymentMethod('old_site')->update(['domain' => 'https://old-site.example.com']);
        config(['payment_gateway.webhook_secret' => 'test-archive-key']);
        $validId = (string) Str::uuid();
        $body = '{"id":"unmatched"}';
        Http::preventStrayRequests();
        Http::fake([
            'shop.example.com/*/claim*' => Http::response(['code' => 0, 'data' => ['deliveries' => [
                ['delivery_id' => (string) Str::uuid()],
                ['delivery_id' => $validId, 'source' => 'webhook', 'provider' => 'paypal',
                    'captured_at' => '2026-11-30T00:00:00Z', 'verification' => 'unverified',
                    'raw_body_base64' => base64_encode($body), 'body_sha256' => hash('sha256', $body)],
            ]]]),
            'shop.example.com/*/ack*' => Http::response(['code' => 0, 'data' => ['acknowledged' => 1]]),
            'old-site.example.com/*' => Http::response(['code' => 'rest_no_route'], 404),
        ]);

        $this->artisan('gateway:sync-payer-receipts')->assertFailed();
        $this->assertDatabaseCount('gateway_webhook_receipts', 1);
        $this->assertDatabaseHas('gateway_webhook_receipts', ['delivery_id' => $validId]);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/payment-evidence/ack')
            && $request->data()['delivery_ids'] === [$validId]);
        Http::assertSentCount(3);
    }
}
