<?php

namespace Tests\Feature;

use App\Models\CryptoPaymentRequest;
use App\Services\CryptoAddressAllocationService;
use App\Services\CryptoCheckoutService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CreatesCryptoCheckout;
use Tests\TestCase;

class BitcoinCheckoutRecoveryTest extends TestCase
{
    use CreatesCryptoCheckout;
    use RefreshDatabase;

    public function test_existing_bitcoin_allocation_without_an_anchor_gets_full_history_before_and_after_subscription(): void
    {
        $provider = [];
        $order = $this->openBitcoinCheckout($provider);
        $allocation = app(CryptoAddressAllocationService::class)->allocate($order->merchant_id, $order->id, $order->payment_method_id,
            hash('sha256', 'checkout:'.$order->id.':initial'));
        $this->assertSame('derived', $allocation->status);
        $this->assertNull($allocation->derivation_block_hash);
        $provider['head'] = 102;
        $checkout = app(CryptoCheckoutService::class);

        $checkout->process($order->merchant_id, $order->id);
        $checkout->process($order->merchant_id, $order->id);

        $ranges = Http::recorded(fn (Request $request): bool => str_contains($request->url(), '/transaction/history/utxos'))
            ->map(fn (array $pair): array => [(int) $pair[0]['blockFrom'], (int) $pair[0]['blockTo']])->values()->all();
        $this->assertSame([[0, 102], [0, 102]], $ranges);
        $this->getJson(route('payment.crypto.status', ['token' => $order->payment_link_token]))
            ->assertOk()->assertJsonPath('state', 'ready')->assertJsonPath('address', $allocation->address);
    }

    public function test_quote_retry_retains_the_first_derivation_height_and_finds_an_intervening_payment(): void
    {
        $provider = ['price_status' => 422];
        $order = $this->openBitcoinCheckout($provider);
        $checkout = app(CryptoCheckoutService::class);
        try {
            $checkout->process($order->merchant_id, $order->id);
            $this->fail('The failed quote should leave the derived address waiting for retry.');
        } catch (DomainException) {
            $this->assertDatabaseHas('crypto_address_allocations', ['order_id' => $order->id, 'status' => 'derived',
                'address' => $provider['address']]);
            $this->assertDatabaseMissing('crypto_payment_requests', ['order_id' => $order->id]);
        }

        $txid = str_repeat('e', 64);
        $provider['price_status'] = 200;
        $provider['head'] = 102;
        $provider['history'] = [['hash' => $txid, 'blockNumber' => 101, 'outputs' => [['address' => $provider['address']]]]];
        $this->travel(61)->seconds();
        $checkout->process($order->merchant_id, $order->id);
        $checkout->process($order->merchant_id, $order->id);

        $quote = CryptoPaymentRequest::query()->where('order_id', $order->id)->sole();
        $this->assertSame(100, $quote->cryptoAddress->scan_from_block);
        $this->assertDatabaseCount('crypto_address_allocations', 1);
        $this->assertSame($provider['address'], $quote->cryptoAddress->address);
        $this->assertSame(2, $quote->cryptoAddress->derivation_index);
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/transaction/history/utxos')
            && (int) $request['blockFrom'] === 100 && (int) $request['blockTo'] === 102);
        $this->assertDatabaseHas('crypto_webhook_receipts', ['crypto_payment_request_id' => $quote->id, 'transaction_hash' => $txid]);
        $this->getJson(route('payment.crypto.status', ['token' => $order->payment_link_token]))
            ->assertOk()->assertJsonPath('state', 'confirming')->assertJsonPath('address', null);
    }

    public function test_expiry_recovers_payment_from_derivation_height_after_first_subscription_fails(): void
    {
        $provider = ['paused' => true];
        $order = $this->openBitcoinCheckout($provider);
        $checkout = app(CryptoCheckoutService::class);
        $statusUrl = route('payment.crypto.status', ['token' => $order->payment_link_token]);
        $checkout->process($order->merchant_id, $order->id);
        $quote = CryptoPaymentRequest::query()->where('order_id', $order->id)->sole();
        $this->assertDatabaseHas('crypto_address_monitors', ['id' => $quote->current_monitor_id, 'status' => 'error']);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/transaction/history/utxos'));
        $this->getJson($statusUrl)->assertOk()->assertJsonPath('state', 'checking')->assertJsonPath('address', null);

        $sentBeforeRetry = Http::recorded()->count();
        $checkout->process($order->merchant_id, $order->id);
        Http::assertSentCount($sentBeforeRetry);

        $provider['head'] = 102;
        $txid = str_repeat('e', 64);
        $provider['history'] = [['hash' => $txid, 'blockNumber' => 101, 'outputs' => [['address' => $quote->cryptoAddress->address]]]];
        $this->travelTo($quote->expires_at->addSecond());
        $checkout->process($order->merchant_id, $order->id);

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/transaction/history/utxos')
            && (int) $request['blockFrom'] === $quote->cryptoAddress->scan_from_block && (int) $request['blockTo'] === 102);
        $this->assertDatabaseHas('crypto_webhook_receipts', ['crypto_payment_request_id' => $quote->id,
            'transaction_hash' => $txid, 'status' => 'pending', 'signature_mode' => 'address_history']);
        $this->getJson($statusUrl)->assertOk()->assertJsonPath('state', 'confirming')
            ->assertJsonPath('address', null)->assertJsonPath('can_requote', false);
    }
}
