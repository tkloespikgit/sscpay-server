<?php

namespace Tests\Feature;

use App\Events\OrderStatusChanged;
use App\Jobs\SendOrderNotificationJob;
use App\Models\CryptoAddress;
use App\Models\CryptoAssetBalance;
use App\Models\CryptoChainEvent;
use App\Models\CryptoCheckout;
use App\Models\CryptoLedgerEntry;
use App\Models\CryptoPaymentRequest;
use App\Models\CryptoWebhookReceipt;
use App\Models\Order;
use App\Models\OrderNotificationAttempt;
use App\Services\CryptoQuoteService;
use App\Services\CryptoSettlementService;
use App\Services\OrderPaymentStatusService;
use DomainException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesCryptoHistory;
use Tests\TestCase;

class CryptoSettlementTest extends TestCase
{
    use CreatesCryptoHistory;
    use RefreshDatabase;

    #[DataProvider('evmPayments')]
    public function test_missing_webhook_is_backfilled_verified_and_credited_once_with_order_and_notification(string $asset, bool $internal): void
    {
        [$monitor, $rpc] = $this->historyFixture($asset);
        if ($internal) {
            $rpc['blocks'][100]['transactions'] = [];
            $this->addHistoryTransfer($rpc, $monitor, 100, str_repeat('c', 64), $monitor->paymentRequest->due_units, true);
        }
        $monitor->update(['status' => 'cold', 'cancelled_at' => now()->subMinute()]);
        $order = $monitor->paymentRequest->order;
        $order->update(['notify_url' => 'https://shop.example.com/notify', 'settlement_mode' => 'immediate']);
        $fiat = $this->merchant->fresh()->only(['balance', 'frozen_balance', 'pending_settlement_balance', 'pending_withdrawal_balance']);
        Queue::fake();
        Event::fake([OrderStatusChanged::class]);
        $this->fakeHistoryRpc($rpc);
        $settlement = app(CryptoSettlementService::class);

        $this->artisan('crypto:scan-history', ['network' => 'ethereum-sepolia', '--merchant' => $monitor->merchant_id, '--request' => $monitor->crypto_payment_request_id])->assertSuccessful();
        $this->assertSame('waiting', $settlement->settle($monitor->merchant_id, $monitor->crypto_payment_request_id));
        $this->artisan('crypto:verify-receipts')->assertSuccessful();
        $this->artisan('crypto:settle-payments')->assertSuccessful();
        $this->assertSame('credited', $settlement->settle($monitor->merchant_id, $monitor->crypto_payment_request_id));

        $expectedNet = $asset === 'ETH' ? '40392000000000000' : '100980000';
        $this->assertSame($expectedNet, CryptoAssetBalance::query()->sole()->balance_units);
        $this->assertSame($expectedNet, CryptoLedgerEntry::query()->sole()->amount_units);
        $this->assertSame($monitor->paymentRequest->due_units, CryptoLedgerEntry::query()->sole()->gross_units);
        $this->assertSame('paid', $order->fresh()->status);
        $this->assertTrue($order->fresh()->paid_at->equalTo($monitor->paymentRequest->created_at));
        $this->assertSame(str_repeat('c', 64), $order->fresh()->transaction_id);
        $this->assertSame('credited', $monitor->paymentRequest->fresh()->status);
        $this->assertSame($fiat, $this->merchant->fresh()->only(array_keys($fiat)));
        $this->assertDatabaseCount('crypto_ledger_entries', 1);
        $this->assertDatabaseCount('order_settlements', 0);
        $this->assertDatabaseCount('order_accounting_tasks', 0);
        $this->assertDatabaseCount('merchant_balance_transactions', 0);
        $this->assertDatabaseCount('order_notification_attempts', 1);
        $this->assertSame('paid', OrderNotificationAttempt::query()->sole()->request_payload['status']);
        Queue::assertPushed(SendOrderNotificationJob::class, 1);
        if ($internal) {
            $this->assertSame('trace:0', CryptoChainEvent::query()->sole()->event_position);
        }
    }

    public static function evmPayments(): array
    {
        return ['direct ETH' => ['ETH', false], 'internal ETH' => ['ETH', true], 'ERC20 USDT' => ['USDT', false]];
    }

    #[DataProvider('unsafeEvidence')]
    public function test_incomplete_or_changed_evidence_never_credits(string $case, string $outcome): void
    {
        [$monitor, $rpc] = $this->historyFixture();
        $this->fakeHistoryRpc($rpc);
        $this->completeDiscoveryAndVerification();
        $request = $monitor->paymentRequest->fresh();
        $event = CryptoChainEvent::query()->sole();
        switch ($case) {
            case 'incomplete address query': $request->update(['history_query_state' => ['stage' => 1], 'history_checked_at' => null]);
                break;
            case 'unconfirmed': $event->update(['confirmed_at' => null]);
                break;
            case 'verification retry':
                $event->update(['confirmed_at' => null]);
                CryptoWebhookReceipt::query()->sole()->update(['status' => 'confirming', 'last_error_code' => 'verification_failed', 'next_attempt_at' => now()->addMinutes(5)]);
                break;
            case 'unverified': $event->update(['verified_at' => null]);
                break;
            case 'orphan': $event->update(['orphaned_at' => now(), 'confirmed_at' => null]);
                break;
            case 'late': $event->update(['block_time' => $request->expires_at->addSecond()]);
                break;
            case 'before quote': $event->update(['block_time' => $request->created_at->subSecond()]);
                break;
            case 'pending receipt': CryptoWebhookReceipt::query()->sole()->update(['status' => 'pending']);
                break;
            case 'receipt review': CryptoWebhookReceipt::query()->sole()->update(['status' => 'review']);
                break;
            case 'cancelled order': $request->order->update(['status' => 'cancelled']);
                break;
            case 'overpaid':
                CryptoChainEvent::factory()->create(['merchant_id' => $request->merchant_id, 'crypto_payment_request_id' => $request->id,
                    'amount_units' => '1', 'block_height' => 101, 'verified_at' => now(), 'confirmed_at' => now()]);
                break;
        }

        $this->assertSame($outcome, app(CryptoSettlementService::class)->settle($request->merchant_id, $request->id));
        if (in_array($case, ['unconfirmed', 'verification retry', 'incomplete address query'], true)) {
            $this->assertTrue($request->fresh()->settlement_next_attempt_at->equalTo(now()->addMinute()));
        }

        $this->assertDatabaseCount('crypto_ledger_entries', 0);
        $this->assertDatabaseCount('crypto_asset_balances', 0);
        $this->assertDatabaseCount('order_notification_attempts', 0);
        $this->assertNull($request->order->fresh()->paid_at);
        if ($case === 'cancelled order') {
            $this->assertSame('cancelled', $request->order->fresh()->status);
        }
    }

    public static function unsafeEvidence(): array
    {
        $cases = [];
        foreach (['incomplete address query', 'unconfirmed', 'verification retry', 'unverified', 'orphan', 'pending receipt'] as $case) {
            $cases[$case] = [$case, 'waiting'];
        }
        foreach (['late', 'before quote', 'receipt review', 'cancelled order', 'overpaid'] as $case) {
            $cases[$case] = [$case, 'review'];
        }

        return $cases;
    }

    public function test_verified_short_payment_stays_in_review_even_if_a_later_transfer_completes_the_amount(): void
    {
        [$monitor, $rpc] = $this->historyFixture();
        $rpc['blocks'][100]['transactions'] = [];
        $this->addHistoryTransfer($rpc, $monitor, 100, str_repeat('c', 64), '20400000000000000');
        $this->fakeHistoryRpc($rpc);
        Queue::fake();
        $this->completeDiscoveryAndVerification();
        $this->assertSame('review', app(CryptoSettlementService::class)->settle($monitor->merchant_id, $monitor->crypto_payment_request_id));
        $this->assertSame('underpayment', $monitor->paymentRequest->fresh()->review_reason);
        $this->assertSame(Order::STATUS_CRYPTO_REVIEW, $monitor->paymentRequest->order->fresh()->status);
        $this->assertDatabaseCount('crypto_ledger_entries', 0);
        $this->travel(61)->seconds();
        $rpc['head'] = 105;
        $rpc['finalized'] = 105;
        $this->addHistoryTransfer($rpc, $monitor, 103, str_repeat('e', 64), '20400000000000000');
        $this->completeDiscoveryAndVerification();

        $this->assertSame('review', app(CryptoSettlementService::class)->settle($monitor->merchant_id, $monitor->crypto_payment_request_id));
        $this->assertDatabaseCount('crypto_chain_events', 2);
        $this->assertDatabaseCount('crypto_ledger_entries', 0);
        $this->assertNull($monitor->paymentRequest->order->fresh()->paid_at);
    }

    public function test_amount_is_classified_after_both_transfers_found_in_one_scan_have_been_verified(): void
    {
        [$monitor, $rpc] = $this->historyFixture();
        $rpc['blocks'][100]['transactions'] = [];
        $this->addHistoryTransfer($rpc, $monitor, 100, str_repeat('c', 64), '20400000000000000');
        $this->addHistoryTransfer($rpc, $monitor, 101, str_repeat('e', 64), '20400000000000000');
        $rpc['head'] = $rpc['finalized'] = 103;
        $this->fakeHistoryRpc($rpc);
        Queue::fake();
        $request = $monitor->paymentRequest;
        $this->artisan('crypto:scan-history', ['network' => $request->network, '--merchant' => $request->merchant_id, '--request' => $request->id])->assertSuccessful();
        $this->artisan('crypto:verify-receipts', ['--limit' => 1])->assertSuccessful();
        $this->artisan('crypto:settle-payments')->assertSuccessful();
        $this->assertSame('pending', $request->order->fresh()->status);
        $this->assertDatabaseCount('crypto_ledger_entries', 0);

        $this->artisan('crypto:verify-receipts')->assertSuccessful();
        $this->artisan('crypto:settle-payments')->assertSuccessful();
        $this->assertSame('paid', $request->order->fresh()->status);
        $this->assertSame($request->due_units, CryptoLedgerEntry::query()->sole()->gross_units);
    }

    public function test_unconfirmed_payments_to_two_quotes_require_review_even_when_neither_is_fully_paid(): void
    {
        [$monitor] = $this->historyFixture();
        $first = $monitor->paymentRequest;
        $secondAddress = CryptoAddress::factory()->create([
            ...$first->only(['merchant_id', 'order_id', 'payment_method_id', 'network']),
            'address' => '0x'.str_repeat('e', 40),
        ]);
        $second = CryptoPaymentRequest::factory()->create([
            ...$first->only(['merchant_id', 'order_id', 'payment_method_id', 'network', 'asset', 'decimals', 'quote_snapshot', 'due_units', 'fee_units', 'net_units']),
            'crypto_address_id' => $secondAddress->id, 'replaces_request_id' => $first->id,
        ]);
        foreach ([$first, $second] as $request) {
            CryptoChainEvent::factory()->create(['merchant_id' => $request->merchant_id, 'crypto_payment_request_id' => $request->id,
                'block_height' => 100, 'amount_units' => '1', 'verified_at' => now(), 'confirmed_at' => null]);
        }

        $settlement = app(CryptoSettlementService::class);
        $this->assertSame('review', $settlement->settle($first->merchant_id, $first->id));
        $this->assertSame('review', $settlement->settle($second->merchant_id, $second->id));
        $this->assertSame('multiple_requests_received', $first->fresh()->review_reason);
        $this->assertSame('multiple_requests_received', $second->fresh()->review_reason);
        $this->assertSame(Order::STATUS_CRYPTO_REVIEW, $first->order->fresh()->status);
        $this->assertDatabaseCount('crypto_ledger_entries', 0);
    }

    public function test_expired_order_requires_review_only_after_payment_evidence_arrives(): void
    {
        [$monitor] = $this->historyFixture();
        $request = $monitor->paymentRequest;
        $request->order->update(['status' => 'expired']);

        $this->assertSame('waiting', app(CryptoSettlementService::class)->settle($request->merchant_id, $request->id));
        $this->assertSame('expired', $request->order->fresh()->status);
        $this->assertNull($request->fresh()->review_reason);

        CryptoChainEvent::factory()->create(['merchant_id' => $request->merchant_id, 'crypto_payment_request_id' => $request->id,
            'block_height' => 100, 'amount_units' => $request->due_units, 'verified_at' => now(), 'confirmed_at' => now()]);
        $this->assertSame('review', app(CryptoSettlementService::class)->settle($request->merchant_id, $request->id));
        $this->assertSame(Order::STATUS_CRYPTO_REVIEW, $request->order->fresh()->status);
        $this->assertDatabaseCount('crypto_ledger_entries', 0);
    }

    public function test_notification_record_failure_rolls_back_balance_ledger_request_and_order_then_can_retry(): void
    {
        [$monitor, $rpc] = $this->historyFixture();
        $monitor->paymentRequest->order->update(['notify_url' => 'https://shop.example.com/notify']);
        Queue::fake();
        Event::fake([OrderStatusChanged::class]);
        $this->fakeHistoryRpc($rpc);
        $this->completeDiscoveryAndVerification();
        $failNotification = true;
        Event::listen('eloquent.creating: '.OrderNotificationAttempt::class, function () use (&$failNotification): void {
            if ($failNotification) {
                throw new DomainException('Notification storage unavailable.');
            }
        });
        try {
            app(CryptoSettlementService::class)->settle($monitor->merchant_id, $monitor->crypto_payment_request_id);
            $this->fail('Failed atomic payment was committed.');
        } catch (DomainException) {
            $this->assertDatabaseCount('crypto_ledger_entries', 0);
            $this->assertDatabaseCount('crypto_asset_balances', 0);
            $this->assertNull($monitor->paymentRequest->fresh()->credited_at);
            $this->assertSame('pending', $monitor->paymentRequest->order->fresh()->status);
            Queue::assertNothingPushed();
        } finally {
            $failNotification = false;
        }

        $this->assertSame('credited', app(CryptoSettlementService::class)->settle($monitor->merchant_id, $monitor->crypto_payment_request_id));
        $this->assertDatabaseCount('crypto_ledger_entries', 1);
        $this->assertDatabaseCount('order_notification_attempts', 1);
    }

    public function test_post_credit_reorg_is_flagged_without_deleting_ledger_or_double_crediting(): void
    {
        [$monitor, $rpc] = $this->historyFixture();
        $this->fakeHistoryRpc($rpc);
        Queue::fake();
        $this->completeDiscoveryAndVerification();
        app(CryptoSettlementService::class)->settle($monitor->merchant_id, $monitor->crypto_payment_request_id);
        $rpc['blocks'][100]['hash'] = '0x'.str_repeat('f', 64);
        $rpc['blocks'][101]['hash'] = '0x'.str_repeat('e', 64);
        $rpc['blocks'][102]['hash'] = '0x'.str_repeat('d', 64);
        $this->travel(61)->seconds();

        $this->completeDiscoveryAndVerification();

        $this->assertSame('review', app(CryptoSettlementService::class)->settle($monitor->merchant_id, $monitor->crypto_payment_request_id));
        $this->assertSame('credited_chain_reorg', $monitor->paymentRequest->fresh()->review_reason);
        $this->assertDatabaseCount('crypto_ledger_entries', 1);
        $this->assertSame('40392000000000000', CryptoAssetBalance::query()->sole()->balance_units);
        $this->assertNotNull(CryptoChainEvent::query()->sole()->orphaned_at);
        $this->assertNotNull($monitor->paymentRequest->order->fresh()->paid_at);
    }

    public function test_on_time_transfer_can_finish_confirming_after_quote_expires(): void
    {
        [$monitor, $rpc] = $this->historyFixture();
        $request = $monitor->paymentRequest;
        $blockTime = $request->created_at->toImmutable()->addMinutes(5);
        $this->travelTo($blockTime);
        $rpc['head'] = 100;
        $rpc['finalized'] = 99;
        $rpc['blocks'][100]['timestamp'] = '0x'.dechex($blockTime->getTimestamp());
        $this->fakeHistoryRpc($rpc);
        Queue::fake();
        $this->completeDiscoveryAndVerification();

        $this->travelTo($request->expires_at->addSecond());
        $this->artisan('crypto:verify-receipts')->assertSuccessful();
        $this->artisan('crypto:settle-payments')->assertSuccessful();
        $event = CryptoChainEvent::query()->sole();
        $this->assertSame($request->due_units, $event->amount_units);
        $this->assertNull($event->confirmed_at);
        $this->assertSame('confirming', $request->fresh()->status);
        $this->assertSame(Order::STATUS_CRYPTO_VERIFYING, $request->order->fresh()->status);
        $this->assertNull($request->fresh()->settlement_next_attempt_at);
        $this->assertDatabaseCount('crypto_ledger_entries', 0);

        $this->travelTo($blockTime->addHours(4));
        $rpc['head'] = 102;
        $rpc['finalized'] = 100;
        $rpc['blocks'][101]['timestamp'] = '0x'.dechex(now()->subSeconds(12)->getTimestamp());
        $rpc['blocks'][102]['timestamp'] = '0x'.dechex(now()->getTimestamp());
        $this->artisan('crypto:settle-payments')->expectsOutput('Processed 0 payment request(s); 0 failed.')->assertSuccessful();
        $this->artisan('crypto:verify-receipts')->assertSuccessful();
        $this->assertTrue($request->fresh()->settlement_next_attempt_at->equalTo(now()));
        $this->artisan('crypto:settle-payments')->assertSuccessful();
        $this->artisan('crypto:settle-payments')->assertSuccessful();

        $this->assertTrue($event->fresh()->confirmed_at->equalTo(now()));
        $this->assertSame('credited', $request->fresh()->status);
        $this->assertTrue($request->order->fresh()->paid_at->equalTo($blockTime));
        $this->assertDatabaseCount('crypto_ledger_entries', 1);
    }

    public function test_cross_merchant_and_gateway_paths_cannot_bypass_crypto_accounting(): void
    {
        [$monitor] = $this->historyFixture();
        Http::preventStrayRequests();
        $order = $monitor->paymentRequest->order;
        app(OrderPaymentStatusService::class)->handle(['s_order_id' => $order->order_no, 'status' => 'paid']);
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertDatabaseCount('order_gateway_status_events', 0);
        try {
            app(OrderPaymentStatusService::class)->queryAndApply($order);
            $this->fail('Crypto order queried a fiat gateway.');
        } catch (DomainException) {
            Http::assertNothingSent();
        }
        $this->expectException(ModelNotFoundException::class);
        app(CryptoSettlementService::class)->settle($monitor->merchant_id + 1, $monitor->crypto_payment_request_id);
    }

    public function test_fiat_pending_order_poll_does_not_claim_or_query_blockchain_payments(): void
    {
        [$monitor] = $this->historyFixture();
        $this->travel(91)->minutes();
        Http::preventStrayRequests();

        $this->artisan('orders:sync-pending-status')
            ->expectsOutput('待支付订单状态查询结果：{"orders_checked":0,"orders_changed":0,"orders_failed":0}')
            ->assertSuccessful();

        $this->assertSame(0, $monitor->paymentRequest->order->fresh()->pending_status_query_count);
        Http::assertNothingSent();
    }

    public function test_disabled_settlement_and_invalid_batch_size_do_not_change_funds(): void
    {
        $this->historyFixture();
        $this->setCryptoSettings(['crypto.settlement_enabled' => false]);
        Http::preventStrayRequests();
        $this->artisan('crypto:settle-payments')->assertSuccessful();
        $this->setCryptoSettings(['crypto.settlement_enabled' => true]);
        $this->artisan('crypto:settle-payments', ['--limit' => 501])->assertExitCode(2);
        $this->assertDatabaseCount('crypto_ledger_entries', 0);
        Http::assertNothingSent();
    }

    #[DataProvider('otherAssets')]
    public function test_confirmed_non_evm_payments_credit_their_own_network_asset_ledger(string $network, string $asset, string $address, string $price, string $net): void
    {
        $quote = app(CryptoQuoteService::class)->calculate($network.':'.$asset, '100', 'USD', '1', $price, '2', '1', '0');
        $monitor = $this->createCryptoMonitor(['network' => $network, 'asset' => $asset, 'decimals' => $quote['decimals'],
            'quote_snapshot' => $quote, 'due_units' => $quote['due_units'], 'fee_units' => $quote['fee_units'], 'net_units' => $quote['net_units']],
            ['network' => $network, 'address' => $address]);
        $request = $monitor->paymentRequest;
        $request->update(['history_to_block' => 100, 'history_to_hash' => str_repeat('b', 64), 'history_to_time' => now(), 'history_checked_at' => now()]);
        CryptoChainEvent::factory()->create(['merchant_id' => $request->merchant_id, 'crypto_payment_request_id' => $request->id,
            'network' => $network, 'asset' => $asset, 'amount_units' => $request->due_units, 'block_height' => 100,
            'block_time' => now(), 'verified_at' => now(), 'confirmed_at' => now()]);
        $this->setCryptoSettings(['crypto.verification_enabled' => true, 'crypto.settlement_enabled' => true,
            'crypto.history_max_head_age_seconds' => '300']);
        Queue::fake();
        Http::preventStrayRequests();

        $this->assertSame('credited', app(CryptoSettlementService::class)->settle($request->merchant_id, $request->id));

        $balance = CryptoAssetBalance::query()->sole();
        $this->assertSame($network, $balance->network);
        $this->assertSame($asset, $balance->asset);
        $this->assertSame($net, $balance->balance_units);
        $this->assertSame('paid', $request->order->fresh()->status);
        $this->assertDatabaseCount('merchant_balance_transactions', 0);
        Http::assertNothingSent();
    }

    public static function otherAssets(): array
    {
        return [
            ['bitcoin-testnet', 'BTC', 'mw5McnxAx9Qqf4uLjWrvV14WwzmfgiQ9PX', '50000', '201960'],
            ['litecoin-testnet', 'LTC', 'mw5McnxAx9Qqf4uLjWrvV14WwzmfgiQ9PX', '100', '100980000'],
            ['tron-shasta', 'USDT', 'TNPeeaaFB7K9cmo4uQpcU32zGK8G1NYqeL', '1', '100980000'],
        ];
    }

    public function test_exhausted_bitcoin_preparation_waits_for_history_covering_quote_expiry_before_credit(): void
    {
        $quote = app(CryptoQuoteService::class)->calculate('bitcoin-testnet:BTC', '100', 'USD', '1', '50000', '2', '1', '0');
        $request = $this->createCryptoMonitor([
            'network' => 'bitcoin-testnet', 'asset' => 'BTC', 'decimals' => $quote['decimals'],
            'due_units' => $quote['due_units'], 'fee_units' => $quote['fee_units'], 'net_units' => $quote['net_units'],
            'quote_snapshot' => [...$quote, 'derivation_block_hash' => str_repeat('b', 64)],
        ], ['network' => 'bitcoin-testnet', 'address' => 'mw5McnxAx9Qqf4uLjWrvV14WwzmfgiQ9PX'])->paymentRequest;
        CryptoCheckout::factory()->create([
            'order_id' => $request->order_id, 'merchant_id' => $request->merchant_id, 'payment_method_id' => $request->payment_method_id,
            'current_request_id' => $request->id, 'phase' => 'subscribing', 'status' => 'failed',
            'error_code' => 'preparation_exhausted', 'next_attempt_at' => null,
        ]);
        CryptoChainEvent::factory()->create([
            'merchant_id' => $request->merchant_id, 'crypto_payment_request_id' => $request->id,
            'network' => $request->network, 'asset' => $request->asset, 'amount_units' => $request->due_units,
            'block_height' => 100, 'block_time' => now(), 'verified_at' => now(), 'confirmed_at' => now(),
        ]);
        $this->setCryptoSettings(['crypto.verification_enabled' => true, 'crypto.settlement_enabled' => true]);
        Queue::fake();
        $settlement = app(CryptoSettlementService::class);
        $request->update(['history_checked_at' => now()]);
        $this->travelTo($request->expires_at->addSecond());

        $this->assertSame('waiting', $settlement->settle($request->merchant_id, $request->id));
        $this->assertDatabaseCount('crypto_ledger_entries', 0);
        $this->assertNull($request->order->fresh()->paid_at);

        $request->update(['history_checked_at' => now()]);
        $this->assertSame('credited', $settlement->settle($request->merchant_id, $request->id));
        $this->assertDatabaseCount('crypto_ledger_entries', 1);
    }

    public function test_committed_payment_recovers_pending_notification_without_new_credit_or_new_attempt(): void
    {
        [$monitor, $rpc] = $this->historyFixture();
        $monitor->paymentRequest->order->update(['notify_url' => 'https://shop.example.com/notify']);
        Queue::fake();
        $this->fakeHistoryRpc($rpc);
        $this->completeDiscoveryAndVerification();
        $service = app(CryptoSettlementService::class);
        $service->settle($monitor->merchant_id, $monitor->crypto_payment_request_id);
        $attempt = OrderNotificationAttempt::query()->sole();
        $this->travel(301)->seconds();

        $this->artisan('crypto:settle-payments')->assertSuccessful();
        $service->settle($monitor->merchant_id, $monitor->crypto_payment_request_id);

        Queue::assertPushed(SendOrderNotificationJob::class, 2);
        $this->assertDatabaseCount('order_notification_attempts', 1);
        $this->assertDatabaseCount('crypto_ledger_entries', 1);
        $this->assertTrue($attempt->fresh()->scheduled_at->equalTo(now()));
    }

    private function completeDiscoveryAndVerification(): void
    {
        $request = CryptoPaymentRequest::query()->sole();
        $this->artisan('crypto:scan-history', ['network' => $request->network, '--merchant' => $request->merchant_id, '--request' => $request->id])->assertSuccessful();
        $this->artisan('crypto:verify-receipts')->assertSuccessful();
    }

    public function test_verified_payment_does_not_require_a_continuously_refreshed_address_scan(): void
    {
        [$monitor, $rpc] = $this->historyFixture();
        Queue::fake();
        $this->fakeHistoryRpc($rpc);
        $this->completeDiscoveryAndVerification();
        $monitor->paymentRequest->update(['history_checked_at' => null, 'history_to_block' => null, 'history_to_hash' => null, 'history_to_time' => null]);
        $this->artisan('crypto:settle-payments')->assertSuccessful();
        $this->assertNotNull($monitor->paymentRequest->order->fresh()->paid_at);
        $this->assertDatabaseCount('crypto_ledger_entries', 1);
        $this->assertNull($monitor->paymentRequest->fresh()->settlement_next_attempt_at);
    }
}
