<?php

namespace Tests\Feature;

use App\Exceptions\BalanceOperationException;
use App\Models\CryptoAddress;
use App\Models\CryptoAddressAllocation;
use App\Models\CryptoAddressCheck;
use App\Models\CryptoChainEvent;
use App\Models\CryptoLedgerEntry;
use App\Models\CryptoPaymentRequest;
use App\Models\CryptoPaymentResolution;
use App\Models\CryptoPublicAccount;
use App\Models\CryptoWebhookReceipt;
use App\Models\Merchant;
use App\Models\Order;
use App\Models\User;
use App\Services\CryptoBalanceService;
use App\Services\CryptoPaymentEvidenceService;
use App\Services\CryptoQuoteService;
use App\Services\CryptoSettlementService;
use App\Services\CryptoWalletAddressService;
use App\Services\OrderPaymentStatusService;
use App\Services\OrderShippingService;
use App\Support\Permissions;
use Database\Factories\CryptoPublicAccountFactory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\CreatesCryptoFinance;
use Tests\TestCase;

class CryptoPaymentReconciliationTest extends TestCase
{
    use CreatesCryptoFinance;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareCryptoReview();
        Queue::fake();
    }

    public static function paymentCases(): array
    {
        return [
            'late' => ['40800000000000000', true, '408000000000000', '40392000000000000'],
            'short' => ['20000000000000000', false, '200000000000000', '19800000000000000'],
            'excess' => ['50000000000000000', false, '500000000000000', '49500000000000000'],
            'one wei' => ['1', false, '1', '0'],
        ];
    }

    #[DataProvider('paymentCases')]
    public function test_manual_acceptance_uses_confirmed_actual_amounts_and_frozen_fee(string $gross, bool $late, string $fee, string $net): void
    {
        $request = $this->newReviewPayment($gross, $late);
        $request->update(['settlement_next_attempt_at' => now()]);
        $this->artisan('crypto:settle-payments')->assertSuccessful();
        $this->assertSame(Order::STATUS_CRYPTO_REVIEW, $request->order->fresh()->status);
        $before = $this->assetBalance->balance_units;
        $resolution = $this->reconcileCrypto($request);
        $this->assertSame('accept', $resolution->action);
        $this->assertSame($fee, $resolution->fee_after_units);
        $this->assertSame($net, $resolution->net_after_units);
        $this->assertSame(bcadd($before, $net, 0), $this->assetBalance->refresh()->balance_units);
        $this->assertNotNull($request->order->fresh()->paid_at);
        $this->assertSame('credited', $request->fresh()->status);
        $this->assertSame('100.00', $request->order->fresh()->converted_amount);
        $this->assertSame('0.00', $request->order->fresh()->settlement_amount);
        $this->assertSame('0.00', $this->merchant->fresh()->balance);
        $this->assertSame('credited', app(CryptoSettlementService::class)->settle($request->merchant_id, $request->id));
        $this->assertSame(2, CryptoLedgerEntry::query()->count());
        Http::assertNothingSent();
    }

    public function test_reorg_reverses_original_income_without_erasing_payment_or_voucher_and_can_be_restored(): void
    {
        $this->creditedRequest->order->update(['status' => 'completed', 'normal_status' => 'completed']);
        $paid = $this->creditedRequest->order->paid_at;
        $this->chainEvent->update(['orphaned_at' => now(), 'confirmed_at' => null]);
        $reversal = $this->reconcileCrypto();
        $this->assertSame('0', $reversal->net_after_units);
        $this->assertSame('0', $this->assetBalance->refresh()->balance_units);
        $this->assertSame($this->creditedRequest->net_units, $this->income->fresh()->amount_units);
        $this->assertTrue($paid->equalTo($this->creditedRequest->order->fresh()->paid_at));
        $this->assertSame('completed', $this->creditedRequest->order->fresh()->status);
        $this->assertTrue(Order::query()->whereKey($this->creditedRequest->order_id)->paidEver()->exists());
        $this->chainEvent->update(['orphaned_at' => null, 'confirmed_at' => now(), 'block_hash' => str_repeat('d', 64)]);
        $this->assertSame('review', app(CryptoSettlementService::class)->settle($this->merchant->id, $this->creditedRequest->id));
        $this->reconcileCrypto();
        $this->assertSame($this->income->amount_units, $this->assetBalance->refresh()->balance_units);
        $this->assertSame('completed', $this->creditedRequest->order->fresh()->status);
        $this->assertSame(1, CryptoLedgerEntry::query()->count());
        $this->assertSame(2, CryptoPaymentResolution::query()->count());
    }

    public function test_post_withdrawal_reorg_records_debt_and_future_income_offsets_it(): void
    {
        $withdrawal = $this->requestCrypto(['amount' => '0.03', 'fee_limit' => '0']);
        $this->processCrypto($withdrawal, 'approve');
        $this->processCrypto($withdrawal, 'complete', changes: ['fee' => '0']);
        $this->chainEvent->update(['orphaned_at' => now(), 'confirmed_at' => null]);
        $this->reconcileCrypto();
        $this->assertSame('0', $this->assetBalance->refresh()->balance_units);
        $this->assertSame('30000000000000000', $this->assetBalance->debt_units);
        $this->assertSame('0', $this->assetBalance->availableUnits());
        try {
            $this->requestCrypto(['amount' => '0.0001']);
            $this->fail('Debt must block withdrawal.');
        } catch (BalanceOperationException $e) {
            $this->assertSame(__('crypto.review.errors.debt'), $e->getMessage());
        }
        $incoming = $this->newReviewPayment('50000000000000000');
        $this->reconcileCrypto($incoming);
        $this->assertSame('0', $this->assetBalance->refresh()->debt_units);
        $this->assertSame('19500000000000000', $this->assetBalance->balance_units);
        $this->assertSame('30000000000000000', $incoming->order->fresh()->cryptoIncome->debt_before_units);
        Http::assertNothingSent();
    }

    public function test_reorg_preserves_active_holds_and_cancel_offsets_debt_with_released_funds(): void
    {
        $withdrawal = $this->requestCrypto();
        $this->chainEvent->update(['orphaned_at' => now(), 'confirmed_at' => null]);
        $this->reconcileCrypto();
        $this->assertSame('12000000000000000', $this->assetBalance->refresh()->balance_units);
        $this->assertSame('12000000000000000', $this->assetBalance->reserved_units);
        $this->assertSame('12000000000000000', $this->assetBalance->debt_units);
        $this->processCrypto($withdrawal, 'cancel');
        $this->assertSame('0', $this->assetBalance->refresh()->balance_units);
        $this->assertSame('0', $this->assetBalance->reserved_units);
        $this->assertSame('0', $this->assetBalance->debt_units);
        $event = $withdrawal->events()->where('action', 'cancel')->sole();
        $this->assertSame('12000000000000000', $event->debt_before_units);
        $this->assertSame('0', $event->debt_after_units);
    }

    public function test_idempotent_retry_and_repeated_evidence_cannot_double_credit(): void
    {
        $request = $this->newReviewPayment('50000000000000000');
        $key = (string) Str::uuid();
        $first = $this->reconcileCrypto($request, $key);
        $this->assertSame($first->id, $this->reconcileCrypto($request, $key)->id);
        $this->assertSame(1, CryptoLedgerEntry::query()->where('order_id', $request->order_id)->count());
        $this->assertSame($first->balance_after_units, $this->assetBalance->fresh()->balance_units);
        $this->expectException(BalanceOperationException::class);
        $this->expectExceptionMessage(__('crypto.review.errors.unchanged'));
        $this->reconcileCrypto($request);
    }

    public function test_changed_evidence_rejects_stale_modal_and_freezes_resolved_withdrawals(): void
    {
        $request = $this->newReviewPayment('50000000000000000');
        $resolution = $this->reconcileCrypto($request);
        CryptoChainEvent::factory()->create(['merchant_id' => $this->merchant->id, 'crypto_payment_request_id' => $request->id,
            'amount_units' => '100', 'block_height' => 155, 'confirmed_at' => now(), 'verified_at' => now()]);
        try {
            $this->requestCrypto();
            $this->fail('New evidence must freeze withdrawals before the settlement worker runs.');
        } catch (BalanceOperationException $e) {
            $this->assertSame(__('crypto.finance.errors.review'), $e->getMessage());
        }
        $code = $this->cryptoCode($this->reviewer);
        $this->refreshCryptoHistory();
        $this->expectException(BalanceOperationException::class);
        $this->expectExceptionMessage(__('crypto.review.errors.changed'));
        app(CryptoBalanceService::class)->reconcileOrder($request->merchant_id, $request->order_id, $this->reviewer,
            (string) Str::uuid(), $resolution->evidence_hash, 'Stale form', $code);
    }

    public static function unsafeEvidence(): array
    {
        return [
            ['stale', 'history'], ['unconfirmed', 'confirming'], ['unverified', 'verifying'],
            ['beyond_cursor', 'history'], ['before_creation', 'evidence'], ['missing_head', 'history'],
        ];
    }

    #[DataProvider('unsafeEvidence')]
    public function test_unsafe_evidence_never_changes_balance(string $kind, string $error): void
    {
        $request = $this->newReviewPayment('50000000000000000');
        $code = $this->cryptoCode($this->reviewer);
        $this->refreshCryptoHistory();
        match ($kind) {
            'stale' => $request->update(['history_checked_at' => now()->subMinutes(5)]),
            'missing_head' => $request->update(['history_to_hash' => null]),
            'unconfirmed' => $request->chainEvents()->first()->update(['confirmed_at' => null]),
            'unverified' => $request->chainEvents()->first()->update(['verified_at' => null]),
            'beyond_cursor' => $request->chainEvents()->first()->update(['block_height' => 201]),
            'before_creation' => $request->chainEvents()->first()->update(['block_time' => now()->subDay()]),
        };
        $hash = app(CryptoPaymentEvidenceService::class)->capture($request->order)['hash'];
        try {
            app(CryptoBalanceService::class)->reconcileOrder($request->merchant_id, $request->order_id, $this->reviewer,
                (string) Str::uuid(), $hash, 'Unsafe proof', $code);
            $this->fail('Unsafe evidence accepted');
        } catch (BalanceOperationException $e) {
            $this->assertSame(__('crypto.review.errors.'.$error), $e->getMessage());
        }
        $this->assertSame(0, CryptoPaymentResolution::query()->count());
        $this->assertSame($this->income->amount_units, $this->assetBalance->fresh()->balance_units);
    }

    #[TestWith(['pending', false])]
    #[TestWith(['running', false])]
    #[TestWith(['running', true])]
    #[TestWith(['error', true])]
    #[TestWith(['superseded', true])]
    #[TestWith(['other_order', true])]
    public function test_first_credit_rejects_an_incomplete_or_mismatched_address_check_even_with_healthy_evidence(
        string $scenario, bool $submitCheckId,
    ): void {
        $request = $this->newReviewPayment('20000000000000000');
        $check = match ($scenario) {
            'other_order' => $this->manualAddressCheck($this->creditedRequest, 'completed'),
            'superseded' => $this->manualAddressCheck($request, 'completed'),
            default => $this->manualAddressCheck($request, $scenario),
        };
        if ($scenario === 'superseded') {
            $this->manualAddressCheck($request, 'completed');
        }
        $hash = app(CryptoPaymentEvidenceService::class)->capture($request->order, requireHealthy: true)['hash'];

        try {
            app(CryptoBalanceService::class)->reconcileOrder($request->merchant_id, $request->order_id, $this->reviewer,
                (string) Str::uuid(), $hash, 'Accept short payment', $this->cryptoCode($this->reviewer),
                addressCheckId: $submitCheckId ? $check->id : null);
            $this->fail('An incomplete or mismatched address check must prevent first credit.');
        } catch (BalanceOperationException $e) {
            $this->assertSame(__('crypto.review.errors.check_changed'), $e->getMessage());
        }

        $this->assertNull($request->order->fresh()->paid_at);
        $this->assertDatabaseMissing('crypto_payment_resolutions', ['order_id' => $request->order_id]);
        $this->assertDatabaseMissing('crypto_ledger_entries', ['order_id' => $request->order_id]);
        $this->assertSame($this->income->amount_units, $this->assetBalance->fresh()->balance_units);
    }

    public function test_merchant_can_accept_a_short_payment_after_the_latest_check_and_retry_during_a_new_query(): void
    {
        $request = $this->newReviewPayment('20000000000000000');
        $request->order->update(['status' => Order::STATUS_CRYPTO_REVIEW]);
        $this->requester->syncPermissions([Permissions::ORDERS_VIEW, Permissions::CRYPTO_PAYMENTS_CONFIRM]);
        $check = $this->manualAddressCheck($request, 'completed');
        $this->manualAddressCheck($this->creditedRequest, 'running');
        CryptoAddressCheck::factory()->create(['merchant_id' => $request->merchant_id, 'order_id' => $request->order_id]);
        $hash = app(CryptoPaymentEvidenceService::class)->capture($request->order)['hash'];
        $key = (string) Str::uuid();
        $confirm = fn (): CryptoPaymentResolution => app(CryptoBalanceService::class)->reconcileOrder(
            $request->merchant_id, $request->order_id, $this->requester, $key, $hash, 'Accept short payment',
            $this->cryptoCode($this->requester), confirmOnly: true, addressCheckId: $check->id,
        );

        $payment = $confirm();
        $this->manualAddressCheck($request, 'pending');
        $retry = $confirm();

        $this->assertSame($payment->id, $retry->id);
        $this->assertSame('19800000000000000', $payment->net_after_units);
        $this->assertSame(1, CryptoLedgerEntry::query()->where('order_id', $request->order_id)->count());
    }

    public function test_an_active_manual_query_does_not_block_correction_of_a_prior_credit(): void
    {
        $this->manualAddressCheck($this->creditedRequest, 'running');
        $this->chainEvent->update(['orphaned_at' => now(), 'confirmed_at' => null]);

        $resolution = $this->reconcileCrypto();

        $this->assertSame('adjust', $resolution->action);
        $this->assertSame('0', $this->assetBalance->fresh()->balance_units);
        $this->assertDatabaseCount('crypto_ledger_entries', 1);
    }

    private function manualAddressCheck(CryptoPaymentRequest $request, string $status): CryptoAddressCheck
    {
        return CryptoAddressCheck::factory()->create([
            'merchant_id' => $request->merchant_id, 'order_id' => $request->order_id, 'requested_by' => $this->reviewer->id,
            'kind' => 'manual', 'check_key' => (string) Str::uuid(), 'status' => $status, 'cancelled_at' => null,
            'completed_at' => $status === 'completed' ? now() : null,
        ]);
    }

    public function test_merchant_cannot_reconcile_even_with_direct_permission(): void
    {
        $this->requester->givePermissionTo([Permissions::ORDERS_VIEW, Permissions::CRYPTO_PAYMENTS_CONFIRM, Permissions::CRYPTO_PAYMENTS_RECONCILE]);
        $this->expectException(AuthorizationException::class);
        app(CryptoBalanceService::class)->reconcileOrder($this->merchant->id, $this->creditedRequest->order_id,
            $this->requester, (string) Str::uuid(), str_repeat('a', 64), 'Unauthorized', $this->cryptoCode($this->requester));
    }

    #[TestWith([true, [Permissions::ORDERS_VIEW, Permissions::CRYPTO_FINANCE_VIEW, Permissions::CRYPTO_PAYMENTS_RECONCILE]])]
    #[TestWith([true, [Permissions::CRYPTO_PAYMENTS_CONFIRM]])]
    #[TestWith([false, [Permissions::ORDERS_VIEW, Permissions::CRYPTO_PAYMENTS_CONFIRM]])]
    public function test_merchant_first_confirmation_requires_order_access_and_the_new_permission_for_its_own_merchant(
        bool $ownMerchant, array $permissions,
    ): void {
        $request = $this->newReviewPayment('20000000000000000');
        $request->order->update(['status' => Order::STATUS_CRYPTO_REVIEW]);
        $operator = $ownMerchant ? $this->requester : $this->cryptoUser(Merchant::create(['name' => 'Other', 'status' => true])->id);
        $operator->syncPermissions($permissions);

        $this->expectException(AuthorizationException::class);
        $this->reconcileCrypto($request, operator: $operator, confirmOnly: true);
    }

    public function test_merchant_receipt_confirmation_requires_a_valid_totp(): void
    {
        $request = $this->newReviewPayment('20000000000000000');
        $request->order->update(['status' => Order::STATUS_CRYPTO_REVIEW]);
        $this->requester->syncPermissions([Permissions::ORDERS_VIEW, Permissions::CRYPTO_PAYMENTS_CONFIRM]);
        $hash = app(CryptoPaymentEvidenceService::class)->capture($request->order)['hash'];
        $this->expectException(BalanceOperationException::class);
        $this->expectExceptionMessage(__('admin.finance.security.invalid_code'));

        app(CryptoBalanceService::class)->reconcileOrder($request->merchant_id, $request->order_id, $this->requester,
            (string) Str::uuid(), $hash, 'Confirm this payment', 'invalid', confirmOnly: true);
    }

    #[TestWith(['pending'])]
    #[TestWith(['expired'])]
    public function test_a_quote_in_review_does_not_allow_a_merchant_to_confirm_an_order_outside_review(string $status): void
    {
        $request = $this->newReviewPayment('20000000000000000');
        $request->order->update(['status' => $status]);
        $this->requester->syncPermissions([Permissions::ORDERS_VIEW, Permissions::CRYPTO_PAYMENTS_CONFIRM]);
        $this->expectException(BalanceOperationException::class);
        $this->expectExceptionMessage(__('crypto.review.errors.state'));

        $this->reconcileCrypto($request, operator: $this->requester, confirmOnly: true);
    }

    public function test_matching_merchant_retry_returns_the_first_receipt_and_a_stale_confirmation_cannot_adjust_it(): void
    {
        $request = $this->newReviewPayment('20000000000000000');
        $request->order->update(['status' => Order::STATUS_CRYPTO_REVIEW]);
        $this->requester->syncPermissions([Permissions::ORDERS_VIEW, Permissions::CRYPTO_PAYMENTS_CONFIRM]);
        $key = (string) Str::uuid();

        $first = $this->reconcileCrypto($request, $key, $this->requester, confirmOnly: true);
        $retry = $this->reconcileCrypto($request, $key, $this->requester, confirmOnly: true);
        $this->assertSame($first->id, $retry->id);

        $request->update(['status' => 'review', 'review_reason' => 'credited_evidence_changed']);
        try {
            $this->reconcileCrypto($request, operator: $this->requester, confirmOnly: true);
            $this->fail('Expected first confirmation to reject an existing credit.');
        } catch (BalanceOperationException $e) {
            $this->assertSame(__('crypto.review.errors.state'), $e->getMessage());
        }

        $this->assertSame(1, CryptoPaymentResolution::query()->where('order_id', $request->order_id)->count());
        $this->assertSame(1, CryptoLedgerEntry::query()->where('order_id', $request->order_id)->count());
        $this->assertSame($first->balance_after_units, $this->assetBalance->fresh()->balance_units);
    }

    public function test_merchant_receipt_permission_does_not_allow_platform_rechecks(): void
    {
        $this->requester->givePermissionTo([Permissions::ORDERS_VIEW, Permissions::CRYPTO_PAYMENTS_CONFIRM, Permissions::CRYPTO_PAYMENTS_RECONCILE]);
        $this->expectException(AuthorizationException::class);
        app(CryptoBalanceService::class)->recheckOrder($this->merchant->id, $this->creditedRequest->order_id, $this->requester,
            'Recheck the evidence', $this->cryptoCode($this->requester));
    }

    public function test_confirmed_transfer_without_a_review_cannot_be_manually_accepted(): void
    {
        $request = $this->newReviewPayment($this->creditedRequest->due_units);
        $request->update(['status' => 'confirming', 'review_reason' => null]);

        try {
            $this->reconcileCrypto($request);
            $this->fail('Expected manual acceptance to require a review.');
        } catch (BalanceOperationException $e) {
            $this->assertSame(__('crypto.review.errors.state'), $e->getMessage());
        }

        $this->assertNull($request->order->fresh()->paid_at);
        $this->assertDatabaseMissing('crypto_ledger_entries', ['order_id' => $request->order_id]);
        $this->assertDatabaseMissing('crypto_payment_resolutions', ['order_id' => $request->order_id]);
    }

    public function test_current_ownership_and_permission_are_rechecked(): void
    {
        $this->merchant->update(['owner_id' => User::factory()->create()->id]);
        $this->expectException(AuthorizationException::class);
        $this->reconcileCrypto();
    }

    public function test_recheck_is_audited_without_financial_changes_and_does_not_replace_last_resolution(): void
    {
        $first = $this->reconcileCrypto();
        app(CryptoBalanceService::class)->recheckOrder($this->merchant->id, $this->creditedRequest->order_id,
            $this->reviewer, 'Verify again', $this->cryptoCode($this->reviewer));
        $this->assertSame($first->id, $this->creditedRequest->order->fresh()->latestCryptoResolution->id);
        $this->assertSame('review', $this->creditedRequest->fresh()->status);
        $this->assertNull($this->creditedRequest->fresh()->history_checked_at);
        $this->assertSame($this->income->amount_units, $this->assetBalance->fresh()->balance_units);
        $this->assertSame('recheck', CryptoPaymentResolution::query()->latest('id')->first()->action);
        $next = $this->reconcileCrypto();
        $this->assertSame($next->net_before_units, $next->net_after_units);
        $this->assertSame('credited', $this->creditedRequest->fresh()->status);
    }

    #[TestWith(['immediate', Order::STATUS_PENDING_SETTLEMENT, Order::STATUS_PENDING_SETTLEMENT])]
    #[TestWith(['shipped', 'paid', 'shipped'])]
    public function test_expired_order_accepts_late_payment_and_follows_the_merchants_settlement_mode(
        string $mode, string $afterPayment, string $afterShipping
    ): void {
        $this->merchant->update(['settlement_mode' => $mode]);
        $request = $this->newReviewPayment('40800000000000000', true);
        $order = $request->order;
        $order->update(['status' => 'expired']);

        $this->reconcileCrypto($request);
        $this->assertNotNull($order->refresh()->paid_at);
        $this->assertSame($afterPayment, $order->status);

        app(OrderShippingService::class)->record($order, $this->reviewer->id, [
            'tracking_number' => 'CRYPTO-TRACKING', 'logistics_company' => 'UPS', 'shipped_at' => now(),
        ]);

        $this->assertSame($afterShipping, $order->refresh()->status);
        $this->assertDatabaseMissing('order_settlements', ['order_id' => $order->id]);
        $this->assertDatabaseMissing('merchant_balance_transactions', ['order_id' => $order->id]);
        $this->assertSame('0.00', $this->merchant->fresh()->balance);
    }

    public function test_all_quote_addresses_are_reconciled_together_with_one_income_voucher(): void
    {
        $first = $this->newReviewPayment('20000000000000000', true);
        $address = CryptoAddress::factory()->create([
            'merchant_id' => $this->merchant->id, 'order_id' => $first->order_id,
            'payment_method_id' => $first->payment_method_id, 'address' => '0x'.str_repeat('d', 40), 'scan_from_block' => 100,
        ]);
        $second = CryptoPaymentRequest::factory()->create([
            ...$first->only(['merchant_id', 'order_id', 'payment_method_id', 'network', 'asset', 'decimals', 'quote_snapshot', 'due_units', 'fee_units', 'net_units']),
            'crypto_address_id' => $address->id, 'replaces_request_id' => $first->id,
        ]);
        CryptoChainEvent::factory()->create(['merchant_id' => $this->merchant->id, 'crypto_payment_request_id' => $second->id,
            'amount_units' => '30000000000000000', 'block_height' => 160, 'verified_at' => now(), 'confirmed_at' => now()]);
        $resolution = $this->reconcileCrypto($first);
        $this->assertSame('50000000000000000', $resolution->gross_after_units);
        $this->assertSame('49500000000000000', $resolution->net_after_units);
        $this->assertSame(1, CryptoLedgerEntry::query()->where('order_id', $first->order_id)->count());
        $this->assertSame('resolved', $second->fresh()->status);
        $this->assertSame('credited', app(CryptoSettlementService::class)->settle($second->merchant_id, $second->id));
    }

    public function test_wallet_uses_the_adjusted_proof_even_when_current_gross_returns_to_the_original_income(): void
    {
        $request = $this->walletQuote('80');
        $extra = CryptoChainEvent::factory()->create([
            'merchant_id' => $request->merchant_id, 'crypto_payment_request_id' => $request->id,
            'amount_units' => '20', 'event_position' => 'native:0', 'block_height' => 151,
            'verified_at' => now(), 'confirmed_at' => now(),
        ]);
        $this->assertSame('100', $this->reconcileCrypto($request)->gross_after_units);
        $extra->update(['orphaned_at' => now(), 'confirmed_at' => null]);
        $this->assertSame('80', $this->reconcileCrypto($request)->gross_after_units);
        $adjusted = $this->walletItem($request);
        $this->assertTrue($adjusted['credited']);
        $this->assertFalse($adjusted['review']);
        $this->assertSame(['80'], array_column($adjusted['evidence'], 'units'));

        $extra->update(['orphaned_at' => null, 'confirmed_at' => now()]);
        $changed = $this->walletItem($request);
        $this->assertTrue($changed['review']);
        $this->assertSame([], $changed['evidence']);
        $this->assertSame('100', $request->order->cryptoIncome->gross_units);
        $this->assertNull($request->fresh()->review_reason);
    }

    public function test_wallet_splits_an_accepted_order_by_quote_and_checks_the_whole_snapshot_on_single_address_reads(): void
    {
        $first = $this->walletQuote('20');
        $second = $this->walletQuote('30', $first);
        $this->assertSame('50', $this->reconcileCrypto($first)->gross_after_units);
        $this->assertSame('resolved', $second->fresh()->status);
        foreach ([$first, $second] as $request) {
            $item = $this->walletItem($request);
            $event = $request->chainEvents()->sole();
            $this->assertTrue($item['credited']);
            $this->assertFalse($item['review']);
            $this->assertSame([['tx_hash' => $event->transaction_hash, 'position' => 'native:0', 'units' => $event->amount_units]], $item['evidence']);
        }

        $first->chainEvents()->sole()->update(['block_hash' => str_repeat('f', 64)]);
        $changed = $this->walletItem($second);
        $this->assertTrue($changed['review']);
        $this->assertSame([], $changed['evidence']);
    }

    public function test_wallet_does_not_present_an_approved_internal_trace_as_native_income(): void
    {
        $request = $this->walletQuote('50', position: 'trace:0');
        $this->reconcileCrypto($request);
        $item = $this->walletItem($request);

        $this->assertTrue($item['review']);
        $this->assertSame([], $item['evidence']);
    }

    public function test_wallet_distinguishes_the_reviewed_receipt_from_new_unresolved_hints(): void
    {
        $request = $this->walletQuote('50');
        $receipt = ['merchant_id' => $request->merchant_id, 'crypto_payment_request_id' => $request->id,
            'signature_mode' => 'address_history'];
        CryptoWebhookReceipt::factory()->create([
            ...$receipt, 'transaction_hash' => $request->chainEvents()->sole()->transaction_hash,
            'status' => 'review', 'last_error_code' => 'manual_review_required',
            'processed_at' => now(), 'last_checked_at' => now(), 'verification_attempts' => 1,
        ]);
        $this->reconcileCrypto($request);
        $this->assertFalse($this->walletItem($request)['review']);

        $new = CryptoWebhookReceipt::factory()->create($receipt);
        $this->assertTrue($this->walletItem($request)['review']);
        $new->update(['status' => 'ignored', 'processed_at' => now(), 'last_checked_at' => now(), 'verification_attempts' => 1]);
        $this->assertFalse($this->walletItem($request)['review']);
    }

    private function walletQuote(string $amount, ?CryptoPaymentRequest $previous = null, string $position = 'native:0'): CryptoPaymentRequest
    {
        $order = $previous?->order ?? $this->makeOrder((string) Str::ulid(), (string) Str::uuid(), [
            'payment_type' => 'crypto', 'payment_method_id' => $this->creditedRequest->payment_method_id,
            'settlement_amount' => '0', 'converted_amount' => '100',
        ]);
        $account = $previous ? CryptoPublicAccount::query()->sole() : CryptoPublicAccount::factory()->create();
        $index = $previous ? 3 : 2;
        $owner = ['merchant_id' => $order->merchant_id, 'order_id' => $order->id, 'payment_method_id' => $order->payment_method_id];
        $location = ['address' => CryptoPublicAccountFactory::ETH_ADDRESSES[$index], 'derivation_index' => $index];
        $allocation = CryptoAddressAllocation::factory()->create([
            ...$owner, ...$location, 'crypto_public_account_id' => $account->id, 'status' => 'derived', 'recovery_checked_at' => now(),
        ]);
        $address = CryptoAddress::factory()->create([
            ...$owner, ...$location, 'crypto_address_allocation_id' => $allocation->id,
            'source_fingerprint' => $account->fingerprint, 'scan_from_block' => 100,
        ]);
        $request = CryptoPaymentRequest::factory()->create([
            ...$owner, ...$this->creditedRequest->only(['network', 'asset', 'decimals', 'due_units', 'fee_units', 'net_units']),
            'crypto_address_id' => $address->id, 'replaces_request_id' => $previous?->id,
            'quote_snapshot' => [...$this->creditedRequest->quote_snapshot, 'payment_config_snapshot' => $allocation->public_config_snapshot],
            'status' => 'review', 'review_reason' => 'underpayment',
        ]);
        CryptoChainEvent::factory()->create([
            'merchant_id' => $request->merchant_id, 'crypto_payment_request_id' => $request->id,
            'amount_units' => $amount, 'event_position' => $position, 'block_height' => 150,
            'verified_at' => now(), 'confirmed_at' => now(),
        ]);

        return $request;
    }

    /** @return array<string, mixed> */
    private function walletItem(CryptoPaymentRequest $request): array
    {
        $scope = [
            'binding' => [
                'merchant_id' => (string) $request->merchant_id, 'method_id' => (string) $request->payment_method_id,
                'network' => $request->network, 'asset' => $request->asset, 'ref' => hash('sha256', 'wallet'),
                'source_fingerprint' => $request->cryptoAddress->source_fingerprint,
            ],
            'config' => collect($request->quote_snapshot['payment_config_snapshot'])->sortKeys()->all(),
        ];
        $service = app(CryptoWalletAddressService::class);
        $rows = $service->addresses($scope)->where('a.id', $request->crypto_address_id)->get();

        return $service->items($scope, $rows)[$request->crypto_address_id];
    }

    public function test_bad_totp_and_revoked_permission_cannot_reconcile(): void
    {
        $request = $this->newReviewPayment('50000000000000000');
        try {
            app(CryptoBalanceService::class)->reconcileOrder($this->merchant->id, $request->order_id, $this->reviewer,
                (string) Str::uuid(), str_repeat('a', 64), 'Bad code', 'invalid');
            $this->fail('TOTP required');
        } catch (BalanceOperationException) {
            $this->assertSame(0, CryptoPaymentResolution::query()->count());
        }
        User::findOrFail($this->reviewer->id)->revokePermissionTo(Permissions::CRYPTO_PAYMENTS_RECONCILE);
        $this->expectException(AuthorizationException::class);
        $this->reconcileCrypto($request);
    }

    public function test_unclassified_review_receipt_cannot_be_manually_accepted(): void
    {
        $request = $this->creditedRequest;
        CryptoWebhookReceipt::factory()->create([
            'merchant_id' => $request->merchant_id, 'crypto_payment_request_id' => $request->id,
            'crypto_address_monitor_id' => $request->current_monitor_id, 'status' => 'review', 'last_error_code' => 'wrong_network',
        ]);
        $this->expectException(BalanceOperationException::class);
        $this->expectExceptionMessage(__('crypto.review.errors.evidence'));
        $this->reconcileCrypto();
    }

    public function test_fixed_fee_is_once_per_cumulative_payment_and_zero_on_full_reversal(): void
    {
        $quote = app(CryptoQuoteService::class)->calculate('ethereum-sepolia:ETH', '100', 'USD', '1', '2500', '2', '1', '2');
        $this->assertSame('1300000000000000', app(CryptoQuoteService::class)->feeForGross('50000000000000000', $quote));
        $this->assertSame('1500000000000000', app(CryptoQuoteService::class)->feeForGross('70000000000000000', $quote));
        $this->assertSame('0', app(CryptoQuoteService::class)->feeForGross('0', $quote));
    }

    public function test_automatic_income_offsets_existing_debt_with_an_audit_snapshot(): void
    {
        $this->assetBalance->update(['balance_units' => '0', 'debt_units' => '10000000000000000']);
        $request = $this->newReviewPayment('40800000000000000');
        $request->update(['status' => 'confirmed', 'review_reason' => null]);
        $entry = app(CryptoBalanceService::class)->creditConfirmedRequest($request->merchant_id, $request->id);
        $this->assertSame('40392000000000000', $entry->amount_units);
        $this->assertSame('30392000000000000', $entry->balance_after_units);
        $this->assertSame('10000000000000000', $entry->debt_before_units);
        $this->assertSame('0', $entry->debt_after_units);
    }

    public function test_duplicate_verified_receipts_do_not_invalidate_an_accepted_economic_snapshot(): void
    {
        $request = $this->creditedRequest;
        $data = ['merchant_id' => $request->merchant_id, 'crypto_payment_request_id' => $request->id,
            'crypto_address_monitor_id' => $request->current_monitor_id, 'status' => 'verified',
            'transaction_hash' => $this->chainEvent->transaction_hash];
        CryptoWebhookReceipt::factory()->create($data);
        $resolution = $this->reconcileCrypto();
        CryptoWebhookReceipt::factory()->create($data);
        $hash = app(CryptoPaymentEvidenceService::class)->capture($request->order)['hash'];
        $this->assertSame($resolution->evidence_hash, $hash);
        $this->assertSame('credited', app(CryptoSettlementService::class)->settle($request->merchant_id, $request->id));
    }

    #[TestWith(['original_changed'])]
    #[TestWith(['missing_proof'])]
    #[TestWith(['matching_event'])]
    public function test_resolution_compatibility_is_limited_to_proven_unrelated_new_receipts(string $case): void
    {
        $request = $this->creditedRequest;
        $data = ['merchant_id' => $request->merchant_id, 'crypto_payment_request_id' => $request->id,
            'crypto_address_monitor_id' => $request->current_monitor_id, 'status' => 'ignored',
            'processed_at' => now(), 'last_checked_at' => now(), 'verification_attempts' => 1];
        $original = CryptoWebhookReceipt::factory()->create($data);
        $this->reconcileCrypto();
        if ($case === 'original_changed') {
            $original->update(['status' => 'pending', 'processed_at' => null]);
        } elseif ($case === 'missing_proof') {
            $data['last_checked_at'] = null;
        } else {
            $data['transaction_hash'] = $this->chainEvent->transaction_hash;
        }
        CryptoWebhookReceipt::factory()->create($data);

        $this->assertSame('review', app(CryptoSettlementService::class)->settle($request->merchant_id, $request->id));
        $this->assertSame('resolved_evidence_changed', $request->fresh()->review_reason);
        $this->assertDatabaseCount('crypto_payment_resolutions', 1);
    }

    public function test_ignored_top_up_after_manual_acceptance_preserves_the_form_hash_and_cannot_justify_an_adjustment(): void
    {
        $request = $this->newReviewPayment('50000000000000000');
        $resolution = $this->reconcileCrypto($request);
        CryptoWebhookReceipt::factory()->create([
            'merchant_id' => $request->merchant_id, 'crypto_payment_request_id' => $request->id,
            'signature_mode' => 'address_history', 'status' => 'ignored', 'processed_at' => now(),
            'last_checked_at' => now(), 'verification_attempts' => 1,
        ]);
        $this->assertSame('credited', app(CryptoSettlementService::class)->settle($request->merchant_id, $request->id));
        $this->assertSame('pending', $this->requestCrypto()->status);
        try {
            $code = $this->cryptoCode($this->reviewer);
            $this->refreshCryptoHistory();
            app(CryptoBalanceService::class)->reconcileOrder($request->merchant_id, $request->order_id, $this->reviewer,
                (string) Str::uuid(), $resolution->evidence_hash, 'Stale form', $code);
            $this->fail('An earlier confirmation form cannot authorize a later capture.');
        } catch (BalanceOperationException $e) {
            $this->assertSame(__('crypto.review.errors.changed'), $e->getMessage());
        }
        $this->expectException(BalanceOperationException::class);
        $this->expectExceptionMessage(__('crypto.review.errors.unchanged'));
        $this->reconcileCrypto($request);
    }

    public function test_audit_records_cannot_be_edited(): void
    {
        $resolution = $this->reconcileCrypto();
        $this->expectException(\LogicException::class);
        $resolution->update(['reason' => 'Erase history']);
    }

    public function test_failed_order_transition_rolls_back_manual_income_and_resolution(): void
    {
        $request = $this->newReviewPayment('50000000000000000');
        $this->mock(OrderPaymentStatusService::class)->shouldReceive('confirmCryptoPayment')->once()->andThrow(new \RuntimeException('Injected transition failure'));
        try {
            $this->reconcileCrypto($request);
            $this->fail('Expected transition failure');
        } catch (\RuntimeException $e) {
            $this->assertSame('Injected transition failure', $e->getMessage());
        }
        $this->assertSame(0, CryptoPaymentResolution::query()->count());
        $this->assertSame(1, CryptoLedgerEntry::query()->count());
        $this->assertSame($this->income->amount_units, $this->assetBalance->fresh()->balance_units);
        $this->assertNull($request->order->fresh()->paid_at);
    }
}
