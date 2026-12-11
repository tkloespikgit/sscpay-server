<?php

namespace Tests\Feature;

use App\Models\CryptoAddressMonitor;
use App\Models\CryptoChainEvent;
use App\Models\CryptoWebhookReceipt;
use App\Models\Order;
use App\Services\CryptoHistoryScanService;
use App\Services\CryptoPaymentEvidenceService;
use App\Services\CryptoReceiptVerificationService;
use App\Services\CryptoSettlementService;
use App\Services\TatumWebhookService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\CreatesCryptoHistory;
use Tests\TestCase;

class CryptoReceiptPollingTest extends TestCase
{
    use CreatesCryptoHistory;
    use RefreshDatabase;

    public function test_queued_deliveries_for_one_transaction_share_one_chain_observation(): void
    {
        [$monitor, $rpc] = $this->historyFixture();
        $first = $this->receive($monitor, 'first signed body');
        $second = $this->receive($monitor, 'second signed body');
        $this->fakeHistoryRpc($rpc);

        $this->artisan('crypto:verify-receipts')->assertSuccessful();
        $this->artisan('crypto:verify-receipts')->assertSuccessful();

        $this->assertSame('verified', $first->fresh()->status);
        $this->assertSame('verified', $second->fresh()->status);
        $this->assertSame(1, $first->fresh()->verification_attempts);
        $this->assertSame(1, $second->fresh()->verification_attempts);
        $this->assertCount(1, Http::recorded(fn (Request $r): bool => $r['method'] === 'eth_getTransactionReceipt'));
        $this->assertDatabaseCount('crypto_webhook_receipts', 2);
        $this->assertDatabaseCount('crypto_chain_events', 1);
        $this->assertDatabaseCount('crypto_ledger_entries', 0);
    }

    public function test_pending_transactions_back_off_and_are_not_queried_before_the_next_attempt(): void
    {
        [$monitor, $rpc] = $this->historyFixture();
        $receipt = $this->receive($monitor);
        $rpc['receipts'] = [];
        $this->fakeHistoryRpc($rpc);
        $service = app(CryptoReceiptVerificationService::class);

        $this->assertTrue($service->process($monitor->merchant_id, $receipt->id));
        $this->assertSame('2026-11-11 12:01:00', $receipt->fresh()->next_attempt_at->toDateTimeString());
        $this->assertTrue($service->process($monitor->merchant_id, $receipt->id));
        $this->travel(60)->seconds();
        $this->assertTrue($service->process($monitor->merchant_id, $receipt->id));

        $this->assertSame('pending', $receipt->fresh()->status);
        $this->assertSame('2026-11-11 12:03:00', $receipt->fresh()->next_attempt_at->toDateTimeString());
        $this->assertCount(2, Http::recorded(fn (Request $r): bool => $r['method'] === 'eth_getTransactionReceipt'));
        $this->assertDatabaseCount('crypto_chain_events', 0);
    }

    public function test_exhausted_attempt_budget_stops_rpc_and_keeps_the_order_unpaid_for_review(): void
    {
        [$monitor] = $this->historyFixture();
        $receipt = $this->receive($monitor);
        $receipt->update(['verification_attempts' => 48]);
        Http::preventStrayRequests();

        $this->assertTrue(app(CryptoReceiptVerificationService::class)->process($monitor->merchant_id, $receipt->id));
        $this->artisan('crypto:verify-receipts')->assertSuccessful();

        $this->assertSame('review', $receipt->fresh()->status);
        $this->assertSame('verification_exhausted', $receipt->fresh()->last_error_code);
        $this->assertNull($receipt->fresh()->next_attempt_at);
        $this->assertSame('review', $monitor->paymentRequest->fresh()->status);
        $this->assertSame('review', app(CryptoSettlementService::class)->settle($monitor->merchant_id, $monitor->crypto_payment_request_id));
        $this->assertSame(Order::STATUS_CRYPTO_REVIEW, $monitor->paymentRequest->order->fresh()->status);
        $this->assertDatabaseCount('crypto_ledger_entries', 0);
        Http::assertNothingSent();
    }

    public function test_last_failed_attempt_moves_all_queued_deliveries_to_review_without_extra_rpc(): void
    {
        [$monitor, $rpc] = $this->historyFixture();
        $receipt = $this->receive($monitor);
        $second = $this->receive($monitor, 'second signed body');
        $receipt->update(['verification_attempts' => 47]);
        $rpc['fail_method'] = 'eth_chainId';
        $this->fakeHistoryRpc($rpc);

        $this->artisan('crypto:verify-receipts')->assertFailed();

        $this->assertSame('review', $receipt->fresh()->status);
        $this->assertSame(48, $receipt->fresh()->verification_attempts);
        $this->assertSame('verification_exhausted', $second->fresh()->last_error_code);
        $this->assertSame('review', $second->fresh()->status);
        $this->assertDatabaseCount('crypto_chain_events', 0);
        Http::assertSentCount(1);
    }

    public function test_success_on_the_last_allowed_attempt_keeps_the_verified_result(): void
    {
        [$monitor, $rpc] = $this->historyFixture();
        $receipt = $this->receive($monitor);
        $receipt->update(['verification_attempts' => 47]);
        $this->fakeHistoryRpc($rpc);

        $this->assertTrue(app(CryptoReceiptVerificationService::class)->process($monitor->merchant_id, $receipt->id));

        $this->assertSame('verified', $receipt->fresh()->status);
        $this->assertSame(48, $receipt->fresh()->verification_attempts);
        $this->assertNull($receipt->fresh()->last_error_code);
        $this->assertNull($monitor->paymentRequest->fresh()->review_reason);
        $this->assertNotNull(CryptoChainEvent::query()->sole()->confirmed_at);
        $this->assertDatabaseCount('crypto_ledger_entries', 0);
    }

    public function test_unfinished_verification_stops_after_twenty_four_hours(): void
    {
        [$monitor] = $this->historyFixture();
        $receipt = $this->receive($monitor);
        $receipt->update(['verification_attempts' => 1]);
        $this->travel(24)->hours();
        Http::preventStrayRequests();

        $this->assertTrue(app(CryptoReceiptVerificationService::class)->process($monitor->merchant_id, $receipt->id));

        $this->assertSame('review', $receipt->fresh()->status);
        $this->assertSame('verification_exhausted', $receipt->fresh()->last_error_code);
        $this->assertNull($receipt->fresh()->next_attempt_at);
        Http::assertNothingSent();
    }

    public function test_backoff_never_schedules_an_attempt_beyond_the_review_deadline(): void
    {
        [$monitor, $rpc] = $this->historyFixture();
        $receipt = $this->receive($monitor);
        $receipt->update(['verification_attempts' => 7]);
        $rpc['receipts'] = [];
        $this->fakeHistoryRpc($rpc);
        $this->travel(1439)->minutes();
        $service = app(CryptoReceiptVerificationService::class);

        $this->assertTrue($service->process($monitor->merchant_id, $receipt->id));
        $this->assertSame('2026-11-12 12:00:00', $receipt->fresh()->next_attempt_at->toDateTimeString());
        $this->travel(60)->seconds();
        $this->assertTrue($service->process($monitor->merchant_id, $receipt->id));

        $this->assertSame('review', $receipt->fresh()->status);
        $this->assertCount(1, Http::recorded(fn (Request $r): bool => $r['method'] === 'eth_getTransactionReceipt'));
    }

    public function test_an_old_unprocessed_delivery_gets_one_observation_before_the_age_limit_is_applied(): void
    {
        [$monitor, $rpc] = $this->historyFixture();
        $receipt = $this->receive($monitor);
        $this->travel(25)->hours();
        $this->fakeHistoryRpc($rpc);

        $this->assertTrue(app(CryptoReceiptVerificationService::class)->process($monitor->merchant_id, $receipt->id));

        $this->assertSame('verified', $receipt->fresh()->status);
        $this->assertNotNull(CryptoChainEvent::query()->sole()->confirmed_at);
        $this->assertCount(1, Http::recorded(fn (Request $r): bool => $r['method'] === 'eth_getTransactionReceipt'));
    }

    public function test_funded_on_time_transfer_waits_beyond_both_limits_and_finality_wakes_it_before_fallback(): void
    {
        [$monitor, $rpc] = $this->historyFixture();
        $receipt = $this->receive($monitor);
        $duplicate = $this->receive($monitor, 'another signed delivery');
        $receipt->update(['verification_attempts' => 47]);
        $rpc['head'] = 101;
        $rpc['finalized'] = 99;
        $this->fakeHistoryRpc($rpc);
        Queue::fake();

        $this->artisan('crypto:verify-receipts')->assertSuccessful();
        $this->assertSame(48, $receipt->fresh()->verification_attempts);
        $this->assertSame(102, $duplicate->fresh()->confirmation_target_height);
        $this->assertSame(2, $receipt->fresh()->observed_confirmations);
        $this->travel(25)->hours();
        $this->artisan('crypto:verify-receipts')->assertSuccessful();
        $this->assertTrue($receipt->fresh()->next_attempt_at->equalTo(now()->addHours(6)));
        $this->assertSame('confirming', $receipt->fresh()->status);
        $this->assertNull($monitor->paymentRequest->fresh()->review_reason);

        $rpc['head'] = 102;
        $this->travel(1)->minutes();
        $this->artisan('crypto:verify-receipts')->assertSuccessful();
        $this->assertNull(CryptoChainEvent::query()->sole()->confirmed_at);
        $this->assertCount(2, Http::recorded(fn (Request $r): bool => $r['method'] === 'eth_getTransactionReceipt'));
        $this->assertCount(3, Http::recorded(fn (Request $r): bool => $r['method'] === 'eth_getBlockByNumber' && $r['params'][0] === 'latest'));

        $rpc['finalized'] = 100;
        $this->travel(1)->minutes();
        $this->artisan('crypto:verify-receipts')->assertSuccessful();
        $this->assertSame('verified', $duplicate->fresh()->status);
        $this->assertSame(3, $receipt->fresh()->observed_confirmations);
        $this->assertTrue(CryptoChainEvent::query()->sole()->confirmed_at->equalTo(now()));
        $this->artisan('crypto:settle-payments')->assertSuccessful();
        $this->artisan('crypto:settle-payments')->assertSuccessful();
        $this->assertDatabaseCount('crypto_ledger_entries', 1);
    }

    public function test_unrelated_pending_hash_cannot_inherit_a_funded_transactions_confirmation_extension(): void
    {
        [$monitor, $rpc] = $this->historyFixture();
        $receipt = $this->receive($monitor);
        $rpc['finalized'] = 99;
        $this->fakeHistoryRpc($rpc);
        $this->artisan('crypto:verify-receipts')->assertSuccessful();
        $other = app(TatumWebhookService::class)->receive($monitor, [
            'subscriptionType' => 'ADDRESS_EVENT', 'txId' => str_repeat('e', 64), 'address' => $monitor->address->address,
        ], 'unconfirmed other transaction', 'raw');
        $this->artisan('crypto:verify-receipts')->assertSuccessful();
        $this->travel(25)->hours();

        $this->artisan('crypto:verify-receipts')->assertSuccessful();
        $this->assertSame('verification_exhausted', $other->fresh()->last_error_code);
        $this->assertSame(Order::STATUS_CRYPTO_REVIEW, $monitor->paymentRequest->order->fresh()->status);
        $this->assertDatabaseCount('crypto_ledger_entries', 0);
    }

    public function test_aged_unprocessed_receipt_has_priority_over_a_newly_reached_confirmation_target(): void
    {
        [$monitor, $rpc] = $this->historyFixture();
        $funded = $this->receive($monitor);
        $funded->update(['verification_attempts' => 5]);
        $rpc['finalized'] = 99;
        $this->fakeHistoryRpc($rpc);
        $this->artisan('crypto:verify-receipts')->assertSuccessful();
        $waiting = app(TatumWebhookService::class)->receive($monitor, [
            'subscriptionType' => 'ADDRESS_EVENT', 'txId' => str_repeat('e', 64), 'address' => $monitor->address->address,
        ], 'awaiting its first observation', 'raw');
        $rpc['finalized'] = 100;
        $this->travel(3)->minutes();

        $this->artisan('crypto:verify-receipts --limit=1')->assertSuccessful();
        $this->assertSame(1, $waiting->fresh()->verification_attempts);
        $this->assertSame('confirming', $funded->fresh()->status);
        $this->artisan('crypto:verify-receipts --limit=1')->assertSuccessful();
        $this->assertSame('verified', $funded->fresh()->status);
    }

    public function test_failure_of_the_shared_head_allows_due_receipts_to_run_and_is_cached_briefly(): void
    {
        [$monitor, $rpc] = $this->historyFixture();
        $funded = $this->receive($monitor);
        $funded->update(['verification_attempts' => 5]);
        $rpc['finalized'] = 99;
        $this->fakeHistoryRpc($rpc);
        $this->artisan('crypto:verify-receipts')->assertSuccessful();
        $new = app(TatumWebhookService::class)->receive($monitor, [
            'subscriptionType' => 'ADDRESS_EVENT', 'txId' => str_repeat('e', 64), 'address' => $monitor->address->address,
        ], 'new transaction', 'raw');
        $rpc['fail_method'] = 'eth_getBlockByNumber';
        $this->artisan('crypto:verify-receipts')->assertFailed();
        $this->assertSame(1, $new->fresh()->verification_attempts);

        unset($rpc['fail_method']);
        $rpc['finalized'] = 100;
        $this->travel(1)->minutes();
        $this->artisan('crypto:verify-receipts')->assertSuccessful();
        $this->assertSame('confirming', $funded->fresh()->status);
        $this->travel(1)->minutes();
        $this->artisan('crypto:verify-receipts')->assertSuccessful();
        $this->assertSame('verified', $funded->fresh()->status);
    }

    public function test_a_delivery_arriving_during_an_observation_is_not_silently_completed_by_it(): void
    {
        [$monitor] = $this->historyFixture();
        $receipt = $this->receive($monitor);
        $later = null;
        Http::preventStrayRequests();
        Http::fake(['https://ethereum-sepolia.gateway.tatum.io/' => function (Request $request) use ($monitor, &$later) {
            if ($request['method'] === 'eth_chainId') {
                $later = $this->receive($monitor, 'delivery during RPC');

                return Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => '0xaa36a7']);
            }
            $this->assertSame('eth_getTransactionReceipt', $request['method']);

            return Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => null]);
        }]);

        $this->assertTrue(app(CryptoReceiptVerificationService::class)->process($monitor->merchant_id, $receipt->id));

        $this->assertSame(1, $receipt->fresh()->verification_attempts);
        $this->assertSame(0, $later->fresh()->verification_attempts);
        $this->assertSame('pending', $later->fresh()->status);
        $this->assertNull($later->fresh()->last_checked_at);
        Http::assertSentCount(2);
    }

    public function test_fresh_address_query_recovers_exhausted_evidence_for_human_reconciliation(): void
    {
        [$monitor, $rpc] = $this->historyFixture();
        $receipt = $this->receive($monitor);
        $receipt->update(['verification_attempts' => 48]);
        $service = app(CryptoReceiptVerificationService::class);
        $this->assertTrue($service->process($monitor->merchant_id, $receipt->id));
        $this->fakeHistoryRpc($rpc);
        $history = app(CryptoHistoryScanService::class);
        $this->assertTrue($history->scan($monitor->network, $monitor->merchant_id, $monitor->crypto_payment_request_id));
        $this->assertTrue($history->scan($monitor->network, $monitor->merchant_id, $monitor->crypto_payment_request_id));
        $fresh = CryptoWebhookReceipt::query()->where('signature_mode', 'address_history')->sole();

        $this->assertTrue($service->process($monitor->merchant_id, $fresh->id));

        $this->assertSame('verified', $fresh->fresh()->status);
        $this->assertSame('verified', $receipt->fresh()->status);
        $this->assertSame(hash('sha256', 'first signed body'), $receipt->fresh()->payload_hash);
        $this->assertTrue(app(CryptoPaymentEvidenceService::class)->capture($monitor->paymentRequest->order)['healthy']);
        $this->assertSame('review', app(CryptoSettlementService::class)->settle($monitor->merchant_id, $monitor->crypto_payment_request_id));
        $this->assertDatabaseCount('crypto_ledger_entries', 0);
    }

    public function test_later_callback_observes_the_chain_again_and_retains_reorg_detection(): void
    {
        [$monitor, $rpc] = $this->historyFixture();
        $receipt = $this->receive($monitor);
        $this->fakeHistoryRpc($rpc);
        $service = app(CryptoReceiptVerificationService::class);
        $this->assertTrue($service->process($monitor->merchant_id, $receipt->id));
        $later = $this->receive($monitor, 'later signed block update');
        $rpc['blocks'][100]['hash'] = '0x'.str_repeat('f', 64);

        $this->assertTrue($service->process($monitor->merchant_id, $later->id));

        $this->assertCount(2, Http::recorded(fn (Request $r): bool => $r['method'] === 'eth_getTransactionReceipt'));
        $this->assertSame('pending', $later->fresh()->status);
        $this->assertNotNull(CryptoChainEvent::query()->sole()->orphaned_at);
        $this->assertNull(CryptoChainEvent::query()->sole()->confirmed_at);
        $this->assertDatabaseCount('crypto_ledger_entries', 0);
    }

    public function test_missing_transaction_index_is_retried_but_a_replaced_inclusion_block_requires_review(): void
    {
        [$monitor, $rpc] = $this->historyFixture();
        $receipt = $this->receive($monitor);
        $rpc['finalized'] = 99;
        $this->fakeHistoryRpc($rpc);
        $this->artisan('crypto:verify-receipts')->assertSuccessful();
        $event = CryptoChainEvent::query()->sole();
        unset($rpc['receipts']['0x'.$receipt->transaction_hash]);
        $this->receive($monitor, 'another notification during indexing delay');
        $this->artisan('crypto:verify-receipts')->assertFailed();
        $this->assertNull($event->fresh()->orphaned_at);
        $this->assertNull($monitor->paymentRequest->fresh()->review_reason);

        $rpc['blocks'][100]['hash'] = $this->historyHash(500);
        $this->receive($monitor, 'notification after a fork');
        $this->artisan('crypto:verify-receipts')->assertSuccessful();
        $this->assertNotNull($event->fresh()->orphaned_at);
        $this->assertSame('canonical_block_changed', $monitor->paymentRequest->fresh()->review_reason);
        $this->assertSame(Order::STATUS_CRYPTO_REVIEW, $monitor->paymentRequest->order->fresh()->status);
        $this->assertDatabaseCount('crypto_ledger_entries', 0);
    }

    public function test_reinclusion_already_at_full_depth_cannot_silently_replace_a_credited_block(): void
    {
        [$monitor, $rpc] = $this->historyFixture();
        $receipt = $this->receive($monitor);
        $this->fakeHistoryRpc($rpc);
        Queue::fake();
        $this->artisan('crypto:verify-receipts')->assertSuccessful();
        $this->artisan('crypto:settle-payments')->assertSuccessful();
        $order = $monitor->paymentRequest->order;
        $paidAt = $order->paid_at;
        $this->travel(1)->minutes();
        $rpc['head'] = $rpc['finalized'] = 105;
        $rpc['blocks'][100]['transactions'] = [];
        $this->addHistoryTransfer($rpc, $monitor, 103, $receipt->transaction_hash, $monitor->paymentRequest->due_units);
        $this->receive($monitor, 're-included and already finalized');

        $this->artisan('crypto:verify-receipts')->assertSuccessful();
        $this->assertSame('credited_chain_reorg', $monitor->paymentRequest->fresh()->review_reason);
        $this->assertSame('paid', $order->fresh()->status);
        $this->assertTrue($order->fresh()->paid_at->equalTo($paidAt));
        $this->assertTrue(CryptoChainEvent::query()->sole()->confirmed_at->equalTo(now()));
        $this->assertDatabaseCount('crypto_ledger_entries', 1);
    }

    public function test_distinct_callbacks_cannot_reset_failure_budget_for_a_long_waiting_transfer(): void
    {
        [$monitor, $rpc] = $this->historyFixture();
        $original = $this->receive($monitor);
        $rpc['finalized'] = 99;
        $this->fakeHistoryRpc($rpc);
        $this->artisan('crypto:verify-receipts')->assertSuccessful();
        $this->travel(25)->hours();
        $rpc['fail_method'] = 'eth_chainId';

        foreach ([1, 2, 3] as $attempt) {
            $this->receive($monitor, 'retry notification '.$attempt);
            $this->artisan('crypto:verify-receipts')->assertFailed();
            $this->assertSame($attempt, $original->fresh()->confirmation_failures);
        }
        $this->assertSame('verification_exhausted', $original->fresh()->last_error_code);
        $this->assertSame(Order::STATUS_CRYPTO_REVIEW, $monitor->paymentRequest->order->fresh()->status);
        $this->assertDatabaseCount('crypto_ledger_entries', 0);
    }

    private function receive(CryptoAddressMonitor $monitor, string $raw = 'first signed body'): CryptoWebhookReceipt
    {
        return app(TatumWebhookService::class)->receive($monitor, [
            'subscriptionType' => 'ADDRESS_EVENT', 'txId' => str_repeat('c', 64), 'address' => $monitor->address->address,
        ], $raw, 'raw');
    }
}
