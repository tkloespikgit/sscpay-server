<?php

namespace Tests\Feature;

use App\Models\GatewayWebhookReceipt;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\PaymentMethodConfigMap;
use App\Models\PaymentPayerSnapshot;
use App\Services\GatewayPayerReceiptService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\Concerns\CreatesTestOrders;
use Tests\TestCase;
use UnexpectedValueException;

class GatewayPayerReceiptTest extends TestCase
{
    use CreatesTestOrders, RefreshDatabase;

    private PaymentMethod $site;

    private GatewayPayerReceiptService $ingest;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createMerchantAndApplication();
        $this->site = $this->makePaymentMethod('stripe-card');
        $this->site->update(['config' => ['mode' => 'live']]);
        $this->ingest = app(GatewayPayerReceiptService::class);
    }

    public function test_actual_wordpress_claim_packets_bind_only_the_confirmed_webhooks_and_lookups(): void
    {
        $channels = [
            ['STRIPE', 'stripe', 'sandbox', 'pi_win'],
            ['paypal_js', 'paypal_js', 'sandbox', 'CAPTURE1'],
            ['paypal_rest', 'paypal_rest', 'sandbox', 'CAPTURE1'],
            ['S-1', 'paypal_rest', 'live', 'CAPTURE-A'],
        ];
        foreach ($channels as [$reference, $tag, $mode, $transactionId]) {
            $method = $this->makePaymentMethod('test-'.$tag.'-'.$mode);
            $map = PaymentMethodConfigMap::firstOrCreate(['payment_config_tag' => $tag], ['name' => $tag, 'fields' => []]);
            $method->update(['config_map_id' => $map->id, 'config' => ['mode' => $mode]]);
            $this->makeOrder('order-'.$reference, 'merchant-'.$reference, [
                'gateway_order_no' => $reference, 'transaction_id' => $transactionId, 'payment_method' => $method->method_code,
                'payment_method_id' => $method->id, 'status' => 'paid', 'paid_at' => now(),
                'pay_url' => $method->domain.'/payment/'.$reference,
            ]);
        }

        foreach (['payment-evidence.php', 'payment-evidence-lookups.php'] as $script) {
            $fixture = base_path('plugins/merchant/sscpay-gateway-aggregator/tests/'.$script);
            $output = (new Process([PHP_BINARY, $fixture, '--export-deliveries']))->mustRun()->getOutput();
            foreach (json_decode($output, true, flags: JSON_THROW_ON_ERROR) as $wire) {
                $this->ingest->receive($this->site, $wire);
                $row = GatewayWebhookReceipt::where('delivery_id', $wire['delivery_id'])->sole();
                $this->assertSame(base64_decode($wire['raw_body_base64'], true), $row->body_encrypted);
                $this->assertSame($wire['body_sha256'], bin2hex($row->body_sha256));
                if ($wire['payment_confirmed']) {
                    $order = Order::findOrFail($row->order_id);
                    $this->assertSame($wire['s_order_id'], $order->gatewayOrderReference());
                    $this->assertSame($wire['transaction_id'], $order->transaction_id);
                } else {
                    $this->assertNull($row->merchant_id);
                }
            }
        }

        $this->assertSame(2, GatewayWebhookReceipt::where('source_type', 'webhook')->where('extraction_status', 'no_fields')->count());
        $this->assertSame(3, GatewayWebhookReceipt::where('source_type', 'webhook')->where('extraction_status', 'archived')->count());
        $this->assertSame(4, GatewayWebhookReceipt::where('source_type', 'api_lookup')->where('extraction_status', 'extracted')->count());
        $this->assertSame('example@merchant.test', PaymentPayerSnapshot::where('gateway_reference', 'STRIPE')->whereNotNull('checkout_email')->sole()->checkout_email);
        $this->assertSame('ch_win', PaymentPayerSnapshot::where('gateway_reference', 'STRIPE')->whereNotNull('provider_charge_id')->sole()->provider_charge_id);
        foreach (['paypal_js', 'paypal_rest'] as $reference) {
            $this->assertSame('PAYER', PaymentPayerSnapshot::where('gateway_reference', $reference)->sole()->payer_account_id);
        }
    }

    public function test_unknown_orders_do_not_starve_a_later_ready_order_in_small_retry_batches(): void
    {
        $this->freezeTime();
        foreach (['missing-1', 'missing-2', 'GW1'] as $reference) {
            $this->ingest->receive($this->site, array_replace($this->charge(), ['s_order_id' => $reference]));
        }
        $this->order();
        $this->travel(61)->minutes();
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame(1, $this->ingest->retryPending(1));
        }

        $this->assertSame('GW1', PaymentPayerSnapshot::sole()->gateway_reference);
        $this->assertSame(2, GatewayWebhookReceipt::where('extraction_status', 'pending')->count());
        $this->assertSame(0, $this->ingest->retryPending(1));
    }

    public function test_preserves_each_provider_delivery_byte_for_byte_and_ignores_transport_replays(): void
    {
        $this->order();
        $body = "{ \"id\": \"evt_1\", \"type\": \"checkout.session.completed\", \"livemode\": true,\n".
            '"data":{"object":{"object":"checkout.session","id":"cs_1","payment_status":"paid","livemode":true,'.
            '"payment_intent":"pi_1","customer_details":{"email":"checkout@example.test"},"shipping_details":{"address":{"country":"CN"}}}}}';
        $message = $this->envelope($body, ['source' => 'webhook', 'verification' => 'verified', 'lookup_component' => null,
            'event_id' => 'evt_1', 'event_type' => 'checkout.session.completed',
            'headers' => ['Stripe-Signature' => 'test-signature', 'Authorization' => 'omit-me'],
            'request_path' => '/hook?token=omit-me']);
        $this->ingest->receive($this->site, $message);
        $this->ingest->receive($this->site, $message);
        $this->ingest->receive($this->site, array_replace($message, ['delivery_id' => (string) Str::uuid()]));

        $this->assertDatabaseCount('gateway_webhook_receipts', 2);
        $this->assertDatabaseCount('payment_payer_snapshots', 2);
        $receipt = GatewayWebhookReceipt::firstOrFail();
        $this->assertSame($body, $receipt->body_encrypted);
        $this->assertStringNotContainsString('checkout@example.test', $receipt->getRawOriginal('body_encrypted'));
        $this->assertSame(hash('sha256', $body, true), $receipt->body_sha256);
        $this->assertSame(['stripe-signature' => 'test-signature'], $receipt->headers_encrypted);
        $this->assertSame('/hook', $receipt->request_path);
        $snapshot = $receipt->snapshot()->sole();
        $this->assertSame('checkout@example.test', $snapshot->checkout_email);
        $this->assertNull($snapshot->payer_email);
        $this->assertSame(['country' => 'CN'], $snapshot->shipping_address);
        $this->assertSame('data.object.customer_details.email', $snapshot->field_sources['checkout_email']);
        $this->assertArrayNotHasKey('checkout_email', $snapshot->toArray());
        $this->assertArrayNotHasKey('body_encrypted', $receipt->toArray());
    }

    public function test_checkout_and_charge_keep_separate_source_snapshots_with_both_email_roles(): void
    {
        $this->order();
        $session = $this->envelope(json_encode([
            'id' => 'cs_1', 'object' => 'checkout.session', 'payment_intent' => ['id' => 'pi_1'],
            'livemode' => true, 'payment_status' => 'paid', 'customer_details' => [
                'email' => 'checkout@example.test', 'address' => ['postal_code' => 'ABC'],
            ], 'collected_information' => ['shipping_details' => ['address' => ['city' => 'Berlin']]],
        ], JSON_THROW_ON_ERROR), ['lookup_component' => 'stripe_session']);
        $this->ingest->receive($this->site, $session);
        $this->ingest->receive($this->site, $this->charge());

        $snapshots = PaymentPayerSnapshot::orderBy('id')->get();
        $this->assertCount(2, $snapshots);
        $this->assertSame('checkout@example.test', $snapshots[0]->checkout_email);
        $this->assertSame('collected_information.shipping_details.address', $snapshots[0]->field_sources['shipping_address']);
        $this->assertNull($snapshots[0]->billing_email);
        $this->assertSame('billing@example.test', $snapshots[1]->billing_email);
        $this->assertNull($snapshots[1]->checkout_email);
    }

    public function test_authenticated_charge_is_retained_if_status_notification_is_delayed_and_extracted_on_retry(): void
    {
        $order = $this->order(['status' => 'pending', 'paid_at' => null, 'transaction_id' => null]);
        $source = $this->charge();
        $this->ingest->receive($this->site, $source);
        $receipt = GatewayWebhookReceipt::sole();
        $this->assertSame('pending', $receipt->extraction_status);
        $this->assertDatabaseCount('payment_payer_snapshots', 0);
        $order->update(['status' => 'paid', 'paid_at' => now(), 'transaction_id' => 'pi_1']);
        $this->travel(6)->minutes();

        $this->assertSame(1, $this->ingest->retryPending());

        $snapshot = $receipt->snapshot()->sole();
        $this->assertSame($order->merchant_id, $snapshot->merchant_id);
        $this->assertSame('cus_1', $snapshot->provider_customer_id);
        $this->assertSame('ch_1', $snapshot->provider_charge_id);
        $this->assertSame('card-test-fingerprint', $snapshot->card_fingerprint);
        $this->assertSame('billing@example.test', $snapshot->billing_email);
        $this->assertSame('billing_details.email', $snapshot->field_sources['billing_email']);
        $this->assertSame(['country' => 'US'], $snapshot->billing_address);
        $this->assertNull($snapshot->payer_account_id);
        $this->assertNull($snapshot->checkout_email);
        $this->assertNull($snapshot->shipping_address);
        $this->assertStringNotContainsString('billing@example.test', $snapshot->getRawOriginal('billing_email'));
        $this->assertDatabaseCount('merchant_balance_transactions', 0);
    }

    public function test_snapshot_write_interruption_does_not_lose_receipt_and_retries_without_duplicating_it(): void
    {
        $this->order();
        $failOnce = true;
        PaymentPayerSnapshot::creating(static function () use (&$failOnce): void {
            if ($failOnce) {
                $failOnce = false;
                throw new RuntimeException('Transient snapshot write failure');
            }
        });

        $this->ingest->receive($this->site, $this->charge());

        $this->assertSame('pending', GatewayWebhookReceipt::sole()->extraction_status);
        $this->assertDatabaseCount('payment_payer_snapshots', 0);
        $this->travel(6)->minutes();
        $this->assertSame(1, $this->ingest->retryPending());
        $this->assertSame('extracted', GatewayWebhookReceipt::sole()->extraction_status);
        $this->assertDatabaseCount('payment_payer_snapshots', 1);
        $this->assertDatabaseCount('merchant_balance_transactions', 0);
    }

    public function test_verified_paypal_lookup_selects_matching_capture_and_wallet_owner_instead_of_payee(): void
    {
        $paypal = PaymentMethodConfigMap::create(['name' => 'PayPal', 'payment_config_tag' => 'paypal_js', 'fields' => []]);
        $this->site->update(['config_map_id' => $paypal->id]);
        $this->order(['transaction_id' => 'CAP-1']);
        $body = json_encode([
            'id' => 'ORDER-1', 'status' => 'COMPLETED',
            'payment_source' => ['paypal' => ['account_id' => 'PAYER-1', 'email_address' => 'payer@example.test',
                'name' => ['given_name' => 'A', 'surname' => 'Buyer'], 'phone_type' => 'MOBILE', 'phone_number' => ['national_number' => '0012'],
                'address' => ['country_code' => 'GB']]],
            'purchase_units' => [
                ['payments' => ['captures' => [['id' => 'OTHER', 'status' => 'COMPLETED']]], 'shipping' => ['address' => ['country_code' => 'US']]],
                ['payments' => ['captures' => [['id' => 'CAP-1', 'status' => 'COMPLETED']]], 'payee' => ['email_address' => 'seller@example.test'],
                    'shipping' => ['address' => ['country_code' => 'GB', 'address_line_1' => 'Shipping Street']]],
            ],
        ], JSON_THROW_ON_ERROR);
        $this->ingest->receive($this->site, $this->envelope($body, [
            'provider' => 'paypal', 'payment_method' => 'paypal_js', 'provider_order_id' => 'ORDER-1',
            'transaction_id' => 'CAP-1', 'lookup_component' => 'paypal_order',
        ]));

        $snapshot = PaymentPayerSnapshot::sole();
        $this->assertSame('PAYER-1', $snapshot->payer_account_id);
        $this->assertSame('payer@example.test', $snapshot->payer_email);
        $this->assertSame('A Buyer', $snapshot->payer_name);
        $this->assertSame('0012', $snapshot->payer_phone);
        $this->assertSame('MOBILE', $snapshot->payer_phone_type);
        $this->assertSame(['country_code' => 'GB'], $snapshot->payer_address);
        $this->assertSame('Shipping Street', $snapshot->shipping_address['address_line_1']);
        $this->assertSame('purchase_units.1.shipping.address', $snapshot->field_sources['shipping_address']);
        $this->assertNull($snapshot->billing_address);
    }

    public function test_paypal_card_lookup_only_populates_explicit_cardholder_billing_fields(): void
    {
        $paypal = PaymentMethodConfigMap::create(['name' => 'PayPal', 'payment_config_tag' => 'paypal_rest', 'fields' => []]);
        $this->site->update(['config_map_id' => $paypal->id]);
        $this->order(['transaction_id' => 'CAP-1']);
        $data = ['id' => 'ORDER-1', 'payment_source' => ['card' => [
            'name' => 'Card Holder', 'billing_address' => ['postal_code' => '12345'],
        ]], 'purchase_units' => [['payments' => ['captures' => [['id' => 'CAP-1', 'status' => 'COMPLETED']]]]]];
        $meta = ['provider' => 'paypal', 'payment_method' => 'paypal_rest', 'provider_order_id' => 'ORDER-1',
            'transaction_id' => 'CAP-1', 'lookup_component' => 'paypal_order'];
        $this->ingest->receive($this->site, $this->envelope(json_encode($data, JSON_THROW_ON_ERROR), $meta));

        $data['links'] = [['rel' => 'self', 'href' => 'https://api-m.sandbox.paypal.com/v2/checkout/orders/ORDER-1']];
        $this->ingest->receive($this->site, $this->envelope(json_encode($data, JSON_THROW_ON_ERROR), $meta));

        $snapshot = PaymentPayerSnapshot::sole();
        $this->assertSame('Card Holder', $snapshot->billing_name);
        $this->assertSame(['postal_code' => '12345'], $snapshot->billing_address);
        $this->assertSame('payment_source.card.billing_address', $snapshot->field_sources['billing_address']);
        $this->assertNull($snapshot->payer_account_id);
        $this->assertNull($snapshot->payer_address);
        $this->assertSame(1, GatewayWebhookReceipt::where('extraction_status', 'mismatch')->count());
    }

    public function test_late_delivery_uses_the_original_paid_site_and_frozen_mode_even_when_channel_moves(): void
    {
        $this->freezeTime();
        $order = $this->order();
        $collector = $this->makePaymentMethod('old-site');
        $this->travel(1)->minutes();
        $this->site->update(['domain' => 'https://new.example.com', 'config' => ['mode' => 'sandbox']]);

        $this->ingest->receive($this->site, $this->charge());
        $this->ingest->receive($collector, array_replace($this->charge(), ['provider_order_id' => 'cs_test_wrong']));
        $this->ingest->receive($collector, $this->charge());
        $this->ingest->receive($collector, array_replace($this->charge(['livemode' => false]), ['livemode' => false]));
        $this->ingest->receive($collector, array_replace($this->charge(), ['provider_order_id' => 'cs_other']));

        $snapshot = PaymentPayerSnapshot::sole();
        $this->assertSame($order->id, $snapshot->order_id);
        $this->assertTrue($snapshot->livemode);
        $this->assertSame(4, GatewayWebhookReceipt::where('extraction_status', 'mismatch')->count());
    }

    public function test_cross_site_or_unverified_data_and_other_attempts_cannot_populate_the_paid_order(): void
    {
        $this->order();
        $otherSite = $this->makePaymentMethod('other-site');
        $otherSite->update(['domain' => 'https://other.example.test']);
        $this->ingest->receive($otherSite, $this->charge());

        foreach ([
            ['verification' => 'invalid'], ['transaction_id' => 'pi_other'], ['livemode' => false],
            ['payment_method' => 'paypal_rest'], ['source' => 'webhook'], ['payment_confirmed' => false],
            ['provider_account_key' => 'config:pm_0_stripe'],
        ] as $overrides) {
            $this->ingest->receive($this->site, array_replace($this->charge(), $overrides));
        }
        $wrongObject = $this->charge(['payment_intent' => 'pi_other']);
        $this->ingest->receive($this->site, $wrongObject);

        $this->assertDatabaseCount('gateway_webhook_receipts', 9);
        $this->assertDatabaseCount('payment_payer_snapshots', 0);
        $this->assertNull(GatewayWebhookReceipt::where('source_site', $otherSite->domain)->sole()->merchant_id);
    }

    public function test_unverified_bytes_survive_and_conflicting_uuid_never_replaces_original(): void
    {
        $message = $this->envelope("\xff\0\r\n", [
            'source' => 'webhook', 'verification' => 'invalid', 'payment_confirmed' => false, 's_order_id' => null,
        ]);
        $this->ingest->receive($this->site, $message);
        try {
            $this->ingest->receive($this->site, array_replace($message, [
                'raw_body_base64' => base64_encode('different'), 'body_sha256' => hash('sha256', 'different'),
            ]));
            $this->fail('Conflicting receipt should not be acknowledged.');
        } catch (UnexpectedValueException $e) {
            $this->assertStringContainsString('Conflicting', $e->getMessage());
        }

        $receipt = GatewayWebhookReceipt::sole();
        $this->assertSame("\xff\0\r\n", $receipt->body_encrypted);
        $this->assertNull($receipt->merchant_id);
        $this->assertSame('archived', $receipt->extraction_status);
    }

    private function order(array $overrides = []): Order
    {
        return $this->makeOrder('ORDER1', 'SHOP1', $overrides + [
            'payment_method_id' => $this->site->id, 'payment_method' => $this->site->method_code,
            'gateway_order_no' => 'GW1', 'status' => 'paid', 'paid_at' => now(), 'transaction_id' => 'pi_1',
            'pay_url' => 'https://shop.example.com/payment/GW1?token=unused',
        ]);
    }

    private function charge(array $overrides = []): array
    {
        return $this->envelope(json_encode($overrides + [
            'id' => 'ch_1', 'object' => 'charge', 'customer' => 'cus_1', 'livemode' => true, 'paid' => true,
            'status' => 'succeeded', 'captured' => true, 'payment_intent' => 'pi_1', 'billing_details' => ['email' => 'billing@example.test',
                'address' => ['country' => 'US']], 'payment_method_details' => ['card' => ['fingerprint' => 'card-test-fingerprint']],
        ], JSON_THROW_ON_ERROR));
    }

    private function envelope(string $body, array $overrides = []): array
    {
        return $overrides + [
            'delivery_id' => (string) Str::uuid(), 'source' => 'query', 'provider' => 'stripe',
            'verification' => 'authenticated', 'provider_account_key' => null, 'livemode' => true, 'payment_confirmed' => true,
            's_order_id' => 'GW1', 'payment_method' => 'stripe', 'transaction_id' => 'pi_1', 'provider_order_id' => 'cs_1',
            'lookup_component' => 'stripe_charge', 'event_id' => null, 'event_type' => null, 'headers' => [],
            'captured_at' => '2026-11-30T10:00:00.123Z', 'occurred_at' => null,
            'raw_body_base64' => base64_encode($body), 'body_sha256' => hash('sha256', $body),
        ];
    }
}
