<?php

namespace Tests\Feature;

use App\Exceptions\BalanceOperationException;
use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Jobs\QueryCryptoAddressCheck;
use App\Models\CryptoAddressCheck;
use App\Models\CryptoAddressMonitor;
use App\Models\CryptoAssetBalance;
use App\Models\CryptoChainEvent;
use App\Models\CryptoPaymentRequest;
use App\Models\CryptoPaymentResolution;
use App\Models\CryptoWebhookReceipt;
use App\Models\Order;
use App\Services\CryptoAddressCheckService;
use App\Services\CryptoBalanceService;
use App\Services\CryptoHistoryScanService;
use App\Services\CryptoPaymentEvidenceService;
use App\Services\CryptoReceiptVerificationService;
use App\Services\CryptoSettlementService;
use App\Services\TatumWebhookService;
use App\Support\Permissions;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\CreatesCryptoFinance;
use Tests\Concerns\CreatesCryptoHistory;
use Tests\TestCase;

class CryptoReceiptPollingTest extends TestCase
{
    use CreatesCryptoFinance;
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

    public function test_merchant_confirmation_queries_the_chain_and_credits_only_the_reviewed_short_payment(): void
    {
        [$monitor, $rpc] = $this->historyFixture();
        $rpc['blocks'][100]['transactions'] = [];
        $this->addHistoryTransfer($rpc, $monitor, 100, str_repeat('c', 64), '20000000000000000');
        $this->fakeHistoryRpc($rpc);
        Queue::fake();
        $receipt = $this->receive($monitor);
        app(CryptoReceiptVerificationService::class)->process($monitor->merchant_id, $receipt->id);
        app(CryptoSettlementService::class)->settle($monitor->merchant_id, $monitor->crypto_payment_request_id);
        $this->assertSame('underpayment', $monitor->paymentRequest->fresh()->review_reason);
        $order = $monitor->paymentRequest->order;
        $operator = $this->cryptoUser($monitor->merchant_id);
        $operator->syncPermissions([Permissions::ORDERS_VIEW, Permissions::CRYPTO_PAYMENTS_CONFIRM]);
        Filament::setCurrentPanel('merchant');
        $this->actingAs($operator);
        Filament::bootCurrentPanel();
        app()->setLocale('zh_CN');

        $page = Livewire::test(ViewOrder::class, ['record' => $order->id])
            ->mountAction(TestAction::make('reconcile')->schemaComponent('cryptoVoucher', 'infolist'))
            ->assertMountedActionModalSee(__('crypto.review.errors.checking'));
        $this->addHistoryTransfer($rpc, $monitor, 100, str_repeat('e', 64), '10000000000000000');
        Queue::pushed(QueryCryptoAddressCheck::class)->sole()->handle(app(CryptoAddressCheckService::class));
        $page->call('refreshCryptoReceipt')->assertMountedActionModalSee('少收 0.01080000 ETH');
        $this->assertDatabaseCount('crypto_ledger_entries', 0);

        $page->fillForm(['reason' => '接受两笔实收', 'acknowledge' => true, 'mfa_code' => $this->cryptoCode($operator)])
            ->callMountedAction()->assertNotified(__('crypto.finance.saved'));

        $this->assertSame('30000000000000000', $order->fresh()->cryptoIncome->gross_units);
        $this->assertSame('29700000000000000', $order->fresh()->cryptoIncome->amount_units);
        $this->assertDatabaseCount('crypto_ledger_entries', 1);
    }

    public function test_platform_recheck_of_an_old_late_payment_requires_a_fresh_observation_before_manual_acceptance(): void
    {
        [$monitor, $rpc] = $this->historyFixture();
        $this->travel(16)->minutes();
        $rpc['blocks'][100]['timestamp'] = '0x'.dechex(now()->timestamp);
        $this->fakeHistoryRpc($rpc);
        $receipt = $this->receive($monitor);
        $this->assertTrue(app(CryptoReceiptVerificationService::class)->process($monitor->merchant_id, $receipt->id));
        $this->assertSame('manual_review_required', $receipt->fresh()->last_error_code);
        $this->travel(25)->hours();
        $rpc['blocks'][102]['timestamp'] = '0x'.dechex(now()->timestamp);
        $order = $monitor->paymentRequest->order;
        $reviewer = $this->cryptoUser(null);
        $reviewer->givePermissionTo(Permissions::CRYPTO_PAYMENTS_RECONCILE);
        $this->merchant->update(['owner_id' => $reviewer->id]);
        $balances = app(CryptoBalanceService::class);
        Queue::fake();

        $balances->recheckOrder($monitor->merchant_id, $order->id, $reviewer, 'Recheck late payment', $this->cryptoCode($reviewer));
        Queue::assertPushed(QueryCryptoAddressCheck::class, 1);
        $check = CryptoAddressCheck::query()->where('kind', 'recheck')->sole();
        $this->assertTrue(app(CryptoAddressCheckService::class)->process($monitor->merchant_id, $check->id));

        $this->assertSame('completed', $check->fresh()->status);
        $this->assertCount(2, Http::recorded(fn (Request $r): bool => ($r->data()['method'] ?? null) === 'eth_getTransactionReceipt'));
        $this->assertSame('manual_review_required', $receipt->fresh()->last_error_code);
        $this->assertSame(Order::STATUS_CRYPTO_REVIEW, $order->fresh()->status);
        $this->assertDatabaseCount('crypto_ledger_entries', 0);

        $operator = $this->cryptoUser($monitor->merchant_id);
        $operator->givePermissionTo([Permissions::ORDERS_VIEW, Permissions::CRYPTO_PAYMENTS_CONFIRM]);
        $evidence = app(CryptoPaymentEvidenceService::class)->capture($order);
        $balances->reconcileOrder($monitor->merchant_id, $order->id, $operator, (string) Str::uuid(),
            $evidence['hash'], 'Accept confirmed payment', $this->cryptoCode($operator), confirmOnly: true);
        $this->assertNotNull($order->fresh()->paid_at);
        $this->assertDatabaseCount('crypto_ledger_entries', 1);
    }

    public function test_late_transfer_keeps_polling_until_confirmed_without_settling_the_reviewed_order(): void
    {
        [$monitor, $rpc] = $this->historyFixture();
        $this->travel(16)->minutes();
        $rpc['blocks'][100]['timestamp'] = $rpc['blocks'][102]['timestamp'] = '0x'.dechex(now()->timestamp);
        $rpc['finalized'] = 99;
        $this->fakeHistoryRpc($rpc);
        $receipt = $this->receive($monitor);

        $this->artisan('crypto:verify-receipts')->assertSuccessful();
        $this->assertSame('confirming', $receipt->refresh()->status);
        $this->assertNotNull($receipt->next_attempt_at);
        $this->assertNull(CryptoChainEvent::query()->sole()->confirmed_at);
        $this->assertSame('late_or_mismatched_transfer', $monitor->paymentRequest->fresh()->review_reason);
        $this->assertSame(Order::STATUS_CRYPTO_REVIEW, $monitor->paymentRequest->order->fresh()->status);

        $this->travelTo($receipt->next_attempt_at);
        $rpc['finalized'] = 102;
        $this->artisan('crypto:verify-receipts')->assertSuccessful();
        $this->assertNotNull(CryptoChainEvent::query()->sole()->confirmed_at);
        $this->assertSame('manual_review_required', $receipt->refresh()->last_error_code);
        $this->assertNull($receipt->next_attempt_at);
        $this->assertSame('review', app(CryptoSettlementService::class)->settle($monitor->merchant_id, $monitor->crypto_payment_request_id));
        $this->assertSame(Order::STATUS_CRYPTO_REVIEW, $monitor->paymentRequest->order->fresh()->status);
        $this->assertDatabaseCount('crypto_ledger_entries', 0);
    }

    public function test_late_top_up_after_credit_keeps_polling_until_final_without_another_credit(): void
    {
        [$monitor, $rpc] = $this->historyFixture('USDT');
        $this->fakeHistoryRpc($rpc);
        $request = $this->creditFromWebhook($monitor);
        $this->travel(16)->minutes();
        $hash = str_repeat('f', 64);
        $this->addHistoryTransfer($rpc, $monitor, 103, $hash, '1');
        $rpc['blocks'][103]['timestamp'] = '0x'.dechex(now()->timestamp);
        $rpc['head'] = 103;
        $receipt = app(TatumWebhookService::class)->receive($monitor, [
            'subscriptionType' => 'ADDRESS_EVENT', 'txId' => $hash, 'to' => $monitor->address->address,
        ], 'late top up', 'raw');

        $this->artisan('crypto:verify-receipts')->assertSuccessful();
        $this->assertSame('confirming', $receipt->refresh()->status);
        $this->assertNotNull($receipt->next_attempt_at);
        $this->assertDatabaseHas('crypto_chain_events', ['transaction_hash' => $hash, 'confirmed_at' => null]);
        $this->travelTo($receipt->next_attempt_at);
        $rpc['blocks'][105]['timestamp'] = '0x'.dechex(now()->timestamp);
        $rpc['head'] = $rpc['finalized'] = 105;
        $this->artisan('crypto:verify-receipts')->assertSuccessful();
        $this->assertNotNull(CryptoChainEvent::query()->where('transaction_hash', $hash)->sole()->confirmed_at);
        $this->assertSame('manual_review_required', $receipt->refresh()->last_error_code);
        $this->assertNull($receipt->next_attempt_at);
        $this->assertSame('review', app(CryptoSettlementService::class)->settle($request->merchant_id, $request->id));
        $this->assertSame('late_or_mismatched_transfer', $request->refresh()->review_reason);
        $this->assertSame('paid', $request->order->status);
        $this->assertSame($request->net_units, $this->assetBalance->fresh()->balance_units);
        $this->assertDatabaseCount('crypto_ledger_entries', 1);
    }

    public function test_unconfirmed_late_transfer_does_not_clear_an_exhausted_receipt(): void
    {
        [$monitor, $rpc] = $this->historyFixture();
        $this->travel(16)->minutes();
        $rpc['blocks'][100]['timestamp'] = $rpc['blocks'][102]['timestamp'] = '0x'.dechex(now()->timestamp);
        $rpc['finalized'] = 99;
        $this->fakeHistoryRpc($rpc);
        $original = $this->receive($monitor);
        $original->update(['verification_attempts' => 48]);
        $history = app(CryptoHistoryScanService::class);
        $history->scan($monitor->network, $monitor->merchant_id, $monitor->crypto_payment_request_id);
        $history->scan($monitor->network, $monitor->merchant_id, $monitor->crypto_payment_request_id);
        $fresh = CryptoWebhookReceipt::query()->where('signature_mode', 'address_history')->sole();
        $service = app(CryptoReceiptVerificationService::class);

        $service->process($monitor->merchant_id, $original->id);
        $this->assertSame('pending', $fresh->fresh()->status);
        $service->process($monitor->merchant_id, $fresh->id);

        $this->assertSame('verification_exhausted', $original->fresh()->last_error_code);
        $this->assertSame('manual_review_required', $fresh->fresh()->last_error_code);
        $this->assertNull(CryptoChainEvent::query()->sole()->confirmed_at);
        $this->assertFalse(app(CryptoPaymentEvidenceService::class)->capture($monitor->paymentRequest->order)['healthy']);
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

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_pending_gas_top_up_temporarily_blocks_withdrawal_until_the_node_excludes_usdt_income(bool $reconciled): void
    {
        [$monitor, $rpc] = $this->historyFixture('USDT');
        $this->fakeHistoryRpc($rpc);
        $request = $this->creditFromWebhook($monitor);
        $resolution = $reconciled ? $this->adjustCredit($request)->refresh() : null;
        $hash = str_repeat('e', 64);
        $receipt = app(TatumWebhookService::class)->receive($monitor, [
            'subscriptionType' => 'ADDRESS_EVENT', 'txId' => $hash, 'to' => $monitor->address->address,
        ], 'gas top up', 'raw');
        $settlement = app(CryptoSettlementService::class);
        $this->artisan('crypto:verify-receipts')->assertSuccessful();
        $this->assertSame('pending', $receipt->fresh()->status);
        $this->assertNull($receipt->fresh()->last_error_code);
        $this->assertNotNull($receipt->fresh()->next_attempt_at);
        $this->assertSame('waiting', $settlement->settle($request->merchant_id, $request->id));
        $this->assertNull($request->fresh()->review_reason);
        try {
            $this->requestCrypto(user: $this->cryptoUser($request->merchant_id));
            $this->fail('Withdrawal succeeded while the receipt was unresolved.');
        } catch (BalanceOperationException $e) {
            $this->assertSame(__('crypto.finance.errors.review'), $e->getMessage());
        }

        $this->addHistoryTransfer($rpc, $monitor, 101, $hash, '1');
        $rpc['blocks'][101]['transactions'][0]['value'] = '0x123';
        $rpc['receipts']['0x'.$hash]['logs'] = [];
        $this->travel(1)->minutes();
        $this->artisan('crypto:verify-receipts')->assertSuccessful();
        $this->assertSame('ignored', $receipt->fresh()->status);
        $this->assertSame('credited', $settlement->settle($request->merchant_id, $request->id));
        $this->assertNull($request->fresh()->review_reason);
        $this->assertSame('pending', $this->requestCrypto(user: $this->cryptoUser($request->merchant_id))->status);
        $this->assertSame($request->net_units, $this->assetBalance->fresh()->balance_units);
        $this->assertDatabaseCount('crypto_chain_events', 1);
        $this->assertDatabaseCount('crypto_ledger_entries', 1);
        if ($resolution !== null) {
            $this->assertNotSame($resolution->evidence_hash, app(CryptoPaymentEvidenceService::class)->capture($request->order)['hash']);
            $this->assertSame($resolution->evidence_snapshot, $resolution->fresh()->evidence_snapshot);
            $this->assertSame($resolution->evidence_hash, $resolution->fresh()->evidence_hash);
        }
    }

    public function test_unknown_new_hash_after_credit_still_escalates_when_retries_are_exhausted(): void
    {
        [$monitor, $rpc] = $this->historyFixture();
        $this->fakeHistoryRpc($rpc);
        $this->creditFromWebhook($monitor);
        $receipt = app(TatumWebhookService::class)->receive($monitor, [
            'subscriptionType' => 'ADDRESS_EVENT', 'txId' => str_repeat('d', 64), 'from' => $monitor->address->address,
        ], 'unconfirmed outgoing hint', 'raw');
        $receipt->update(['verification_attempts' => 47]);

        $this->artisan('crypto:verify-receipts')->assertSuccessful();

        $this->assertSame('verification_exhausted', $receipt->fresh()->last_error_code);
        $this->assertSame('verification_exhausted', $monitor->paymentRequest->fresh()->review_reason);
        $this->assertDatabaseCount('crypto_ledger_entries', 1);
    }

    public function test_loss_of_the_credited_transaction_and_its_block_still_prevents_withdrawal(): void
    {
        [$monitor, $rpc] = $this->historyFixture();
        $this->fakeHistoryRpc($rpc);
        $this->creditFromWebhook($monitor);
        $rpc['receipts'] = [];
        $rpc['blocks'][100]['hash'] = $this->historyHash(500);
        $this->receive($monitor, 'notification after a fork');

        $this->artisan('crypto:verify-receipts')->assertSuccessful();

        $this->assertNotNull(CryptoChainEvent::query()->sole()->orphaned_at);
        $this->assertSame('credited_chain_reorg', $monitor->paymentRequest->fresh()->review_reason);
        $missing = $this->receive($monitor, 'same credited transaction remains absent after the fork');
        $this->artisan('crypto:verify-receipts')->assertSuccessful();
        $this->assertSame('review', $missing->fresh()->status);
        $this->assertSame('credited_transaction_unavailable', $missing->fresh()->last_error_code);
        $this->assertDatabaseCount('crypto_ledger_entries', 1);
        $this->expectException(BalanceOperationException::class);
        $this->expectExceptionMessage(__('crypto.finance.errors.review'));
        $this->requestCrypto(user: $this->cryptoUser($monitor->merchant_id));
    }

    public function test_outgoing_hint_with_an_additional_usdt_log_cannot_hide_behind_an_unresolved_callback(): void
    {
        [$monitor, $rpc] = $this->historyFixture('USDT');
        $this->fakeHistoryRpc($rpc);
        $request = $this->creditFromWebhook($monitor);
        $this->adjustCredit($request);
        $webhooks = app(TatumWebhookService::class);
        $pending = $webhooks->receive($monitor, [
            'subscriptionType' => 'ADDRESS_EVENT', 'txId' => str_repeat('e', 64), 'to' => $monitor->address->address,
        ], 'unknown transaction', 'raw');
        $hash = str_repeat('f', 64);
        $this->addHistoryTransfer($rpc, $monitor, 100, $hash, '1');
        $receipt = $webhooks->receive($monitor, [
            'subscriptionType' => 'ADDRESS_EVENT', 'txId' => $hash, 'from' => $monitor->address->address,
        ], 'outgoing hint with incoming transfer', 'raw');

        $this->artisan('crypto:verify-receipts')->assertSuccessful();

        $this->assertSame('pending', $pending->fresh()->status);
        $this->assertSame('verified', $receipt->fresh()->status);
        $this->assertDatabaseHas('crypto_chain_events', ['transaction_hash' => $hash, 'amount_units' => '1']);
        $this->assertSame('review', app(CryptoSettlementService::class)->settle($request->merchant_id, $request->id));
        $this->assertSame('resolved_evidence_changed', $request->fresh()->review_reason);
        $this->assertDatabaseCount('crypto_ledger_entries', 1);
        $this->assertSame($request->net_units, $this->assetBalance->fresh()->balance_units);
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

    private function creditFromWebhook(CryptoAddressMonitor $monitor): CryptoPaymentRequest
    {
        Queue::fake();
        $this->receive($monitor);
        $this->artisan('crypto:verify-receipts')->assertSuccessful();
        $this->artisan('crypto:settle-payments')->assertSuccessful();
        $this->assetBalance = CryptoAssetBalance::query()->sole();

        return $monitor->paymentRequest->fresh();
    }

    private function adjustCredit(CryptoPaymentRequest $request): CryptoPaymentResolution
    {
        $this->reviewer = $this->cryptoUser(null);
        $this->reviewer->givePermissionTo(Permissions::CRYPTO_PAYMENTS_RECONCILE);
        $this->merchant->update(['owner_id' => $this->reviewer->id]);

        return $this->reconcileCrypto($request);
    }

    private function receive(CryptoAddressMonitor $monitor, string $raw = 'first signed body'): CryptoWebhookReceipt
    {
        return app(TatumWebhookService::class)->receive($monitor, [
            'subscriptionType' => 'ADDRESS_EVENT', 'txId' => str_repeat('c', 64), 'address' => $monitor->address->address,
        ], $raw, 'raw');
    }
}
