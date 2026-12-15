<?php

namespace Tests\Feature;

use App\Exceptions\BalanceOperationException;
use App\Exceptions\CombinedPaymentException;
use App\Models\CombinedOrder;
use App\Models\CombinedReceipt;
use App\Models\Merchant;
use App\Models\MerchantBalanceTransaction;
use App\Models\Order;
use App\Models\OrderNotificationAttempt;
use App\Models\User;
use App\Services\AdConversionService;
use App\Services\BalanceService;
use App\Services\CombinedReceiptReconciliationService;
use App\Services\CombinedReceiptService;
use App\Services\OrderCreationService;
use App\Services\OrderPaymentStatusService;
use App\Support\Permissions;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\CreatesCombinedPayments;
use Tests\TestCase;

class CombinedReceiptTest extends TestCase
{
    use CreatesCombinedPayments;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setupCombinedPayments();
    }

    public function test_a_failed_payment_can_be_replaced_once_without_reusing_the_original_channel(): void
    {
        $parent = $this->partial();
        $failed = $this->current($parent);
        $this->gateway($failed, 'failed');
        $this->mock(AdConversionService::class)->shouldReceive('dispatchInitial')->once()
            ->withArgs(fn (Order $order): bool => $order->order_no === $parent->order_no && $order->amount === '900.00');

        $receipt = $this->confirm($parent);

        $this->assertSame('paid', $parent->refresh()->status);
        $this->assertSame('900.00', $parent->paid_amount);
        $this->assertSame('0.00', $parent->remaining_converted_amount);
        $this->assertFalse($parent->isPayable());
        $this->assertNull($parent->current_order_id);
        $this->assertNull($parent->current_quote);
        $this->assertSame($failed->id, $receipt->original_order_id);
        $this->assertSame('failed', $failed->refresh()->status);
        $this->assertNull($failed->paid_at);
        $this->assertNull($receipt->proof_path);
        $this->assertNull($receipt->order->payment_method_id);
        $this->assertSame('100.00', $receipt->amount);
        $this->assertSame('0.00', $receipt->order->settlement_amount);
        $body = OrderNotificationAttempt::sole()->request_payload;
        $this->assertSame('paid', $body['status']);
        $this->assertSame(2, $body['version']);
        $this->assertSame($receipt->order->order_no, $body['paid_order_no']);
        $this->assertSame(['paid', 'failed', 'paid'], array_column($body['children'], 'payment_status'));
        $this->assertSame($parent->merchant_order_no.'-S003', $body['children'][2]['merchant_order_no']);
        $this->assertStringNotContainsString($receipt->reference, json_encode($body));
        $this->assertDatabaseCount('merchant_balance_transactions', 0);
        $this->assertDatabaseCount('order_accounting_tasks', 0);
        $this->expectException(BalanceOperationException::class);
        $this->confirm($parent);
    }

    #[TestWith(['pending'])]
    #[TestWith(['cancelled'])]
    public function test_late_success_after_confirmation_is_preserved_as_an_exception_without_second_income(string $status): void
    {
        $parent = $this->partial();
        $original = $this->current($parent);
        $this->gateway($original, $status, false);
        $receipt = $this->confirm($parent);

        foreach (['paid', 'paid', 'expired'] as $status) {
            app(OrderPaymentStatusService::class)->handle([
                's_order_id' => $original->order_no, 'status' => $status,
                'transaction_id' => 'LATE-123', 'amount' => '100.00', 'currency' => 'USD',
            ]);
        }

        $this->assertNotNull($receipt->refresh()->duplicate_paid_at);
        $this->assertDatabaseHas('order_gateway_status_events', ['order_id' => $original->id, 'outcome' => 'duplicate_receipt']);
        $this->assertNull($original->refresh()->paid_at);
        $this->assertSame('cancelled', $original->status);
        $this->assertNull($original->pay_url);
        $this->assertSame('paid', $parent->refresh()->status);
        $this->assertSame('900.00', $parent->paid_amount);
        $this->assertDatabaseCount('order_notification_attempts', 1);
        $this->assertDatabaseCount('merchant_balance_transactions', 0);
        $this->assertDatabaseCount('order_accounting_tasks', 0);
    }

    public function test_already_collected_tail_uses_real_gateway_payment_and_skips_manual_confirmation(): void
    {
        $parent = $this->partial();
        $current = $this->current($parent);
        $this->gateway($current, 'paid', false);

        try {
            $this->confirm($parent);
            $this->fail('Expected the original payment to win.');
        } catch (BalanceOperationException $error) {
            $this->assertSame(__('combined_receipt.original_paid'), $error->getMessage());
        }

        $this->assertSame('paid', $parent->refresh()->status);
        $this->assertNotNull($current->refresh()->paid_at);
        $this->assertDatabaseCount('combined_receipts', 0);
        $this->assertDatabaseCount('orders', 2);
        $this->assertDatabaseCount('order_notification_attempts', 1);
    }

    #[TestWith(['merchant'])]
    #[TestWith(['platform'])]
    #[TestWith(['order'])]
    public function test_all_sources_close_the_pending_child_locally_after_a_single_query(string $source): void
    {
        $parent = $this->partial();
        $current = $this->current($parent);
        $current->update(['gateway_order_no' => 'ATTEMPT-2', 'pay_url' => 'https://pay.example.com/old', 'risk_reservation_status' => 'held']);
        if ($source === 'order') {
            $this->makeOrder('LINKED', 'OTHER', ['status' => 'paid', 'paid_at' => now()]);
        }
        $this->gateway($current, 'pending', false);

        $receipt = $this->confirm($parent, $source, $source === 'order' ? 'LINKED' : 'WIRE-123');

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && parse_url($request->url(), PHP_URL_PATH) === '/wp-json/payment-plugin/v1/order-query'
            && $request['s_order_id'] === 'ATTEMPT-2');
        $this->assertSame('cancelled', $current->refresh()->status);
        $this->assertSame('pending', $current->gateway_status);
        $this->assertSame('ATTEMPT-2', $current->gatewayOrderReference());
        $this->assertNull($current->pay_url);
        $this->assertNull($current->paid_at);
        $this->assertSame('released', $current->risk_reservation_status);
        $this->assertSame($current->id, $receipt->original_order_id);
        $this->assertSame($source, $receipt->source);
        $this->assertNull($receipt->proof_path);
        $this->assertSame('paid', $parent->refresh()->status);
        $this->assertSame('900.00', $parent->paid_amount);
        $this->assertNull($parent->current_order_id);
        $this->assertSame(['paid', 'cancelled', 'paid'], array_column(OrderNotificationAttempt::sole()->request_payload['children'], 'payment_status'));
        $this->assertDatabaseCount('merchant_balance_transactions', 0);
        $this->get(route('payment.show', $current->payment_link_token))->assertViewIs('payment.expired');
        $this->postJson($parent->pay_url.'/pay')->assertStatus(409)->assertJsonPath('data.current_payment', null);
    }

    #[TestWith(['failed'])]
    #[TestWith(['expired'])]
    #[TestWith(['cancelled'])]
    public function test_terminal_unpaid_children_keep_their_status_without_a_plugin_close_flag(string $status): void
    {
        $parent = $this->partial();
        $current = $this->current($parent);
        $this->gateway($current, $status, null);
        $this->confirm($parent);

        $this->assertSame($status, $current->refresh()->status);
        $this->assertSame('paid', $parent->refresh()->status);
        $this->expectException(CombinedPaymentException::class);
        app(OrderCreationService::class)->resumePayment($current);
    }

    #[TestWith(['pending', ['paid_at' => '2026-12-01T00:00:00Z']])]
    #[TestWith(['failed', ['amount' => '101.00']])]
    #[TestWith(['expired', ['currency' => 'EUR']])]
    #[TestWith(['pending', ['s_order_id' => 'OTHER']])]
    #[TestWith(['pending', ['payment_method' => 'antom']])]
    #[TestWith(['pending', ['wp_order_id' => 456]])]
    #[TestWith(['pending', ['refunds_complete' => false]])]
    #[TestWith(['pending', ['refunds' => [['status' => 'succeeded']]]])]
    #[TestWith(['pending', ['updated_at' => '2025-12-01T00:00:00Z']])]
    #[TestWith(['processing', []])]
    public function test_unknown_or_conflicting_results_leave_the_pending_child_open(string $status, array $overrides): void
    {
        $parent = $this->partial();
        $current = $this->current($parent);
        $current->update(['wp_order_id' => 123, 'gateway_status_updated_at' => '2026-01-01 00:00:00']);
        $this->gateway($current, $status, false, $overrides);

        $this->expectException(BalanceOperationException::class);
        $this->expectExceptionMessage(__('combined_receipt.unresolved'));
        try {
            $this->confirm($parent);
        } finally {
            $this->assertSame('pending', $current->refresh()->status);
            $this->assertSame('partially_paid', $parent->refresh()->status);
            $this->assertDatabaseCount('combined_receipts', 0);
            $this->assertDatabaseCount('order_notification_attempts', 0);
        }
    }

    public function test_a_failed_query_leaves_the_original_payment_available(): void
    {
        $parent = $this->partial();
        $current = $this->current($parent);
        $current->update(['pay_url' => 'https://pay.example.com/old']);
        Http::fake(['*/order-query*' => Http::response([], 503)]);

        $this->expectException(BalanceOperationException::class);
        $this->expectExceptionMessage(__('combined_receipt.unresolved'));
        try {
            $this->confirm($parent);
        } finally {
            $this->assertSame('pending', $current->refresh()->status);
            $this->assertSame('https://pay.example.com/old', $current->pay_url);
            $this->assertSame($current->id, $parent->refresh()->current_order_id);
            $this->assertDatabaseCount('combined_receipts', 0);
            $this->assertDatabaseCount('order_notification_attempts', 0);
        }
    }

    public function test_failed_receipt_rolls_back_the_local_close_and_preserves_the_link_for_retry(): void
    {
        $parent = $this->partial();
        $current = $this->current($parent);
        $current->update(['pay_url' => 'https://pay.example.com/old', 'risk_reservation_status' => 'held']);
        $this->gateway($current, 'pending', null);
        try {
            $this->confirm($parent, 'order', 'NOT-FOUND');
            $this->fail('An invalid payment reference was accepted.');
        } catch (BalanceOperationException $error) {
            $this->assertSame(__('combined_receipt.invalid_order'), $error->getMessage());
        }
        $this->assertSame('pending', $current->refresh()->status);
        $this->assertSame('held', $current->risk_reservation_status);
        $this->assertSame('https://pay.example.com/old', $current->pay_url);
        $this->assertSame($current->id, $parent->refresh()->current_order_id);
        $this->assertDatabaseCount('combined_receipts', 0);
        $this->assertDatabaseCount('order_notification_attempts', 0);

        $this->confirm($parent);
        $this->assertSame('cancelled', $current->refresh()->status);
        $this->assertDatabaseCount('order_notification_attempts', 1);
    }

    public function test_payment_during_the_lookup_wins_over_a_stale_pending_response(): void
    {
        $parent = $this->partial();
        $current = $this->current($parent);
        Http::fake(['*/order-query*' => function () use ($current) {
            $details = ['s_order_id' => $current->gatewayOrderReference(), 'currency' => 'USD', 'amount' => '100.00'];
            app(OrderPaymentStatusService::class)->handle($details + ['status' => 'paid', 'transaction_id' => 'RACE']);

            return Http::response(['code' => 0, 'data' => $details + ['status' => 'pending']]);
        }]);
        $this->expectException(BalanceOperationException::class);
        try {
            $this->confirm($parent);
        } finally {
            $this->assertSame('paid', $parent->refresh()->status);
            $this->assertNotNull($current->refresh()->paid_at);
            $this->assertSame('RACE', $current->transaction_id);
            $this->assertDatabaseCount('combined_receipts', 0);
            $this->assertDatabaseCount('order_notification_attempts', 1);
        }
    }

    public function test_paid_separate_order_can_only_be_applied_to_one_parent_without_booking_it_again(): void
    {
        $parent = $this->partial();
        $linked = $this->makeOrder('LINKED', 'ONE', ['status' => 'paid', 'paid_at' => now(), 'settlement_amount' => '95.00']);
        app(BalanceService::class)->creditForPaidOrder($linked);

        $receipt = $this->confirm($parent, 'order', $linked->order_no);

        $this->assertSame($linked->id, $receipt->linked_order_id);
        $this->assertNull($linked->refresh()->combined_order_id);
        $this->assertSame('95.00', $this->merchant->refresh()->balance);
        $other = $this->partial();
        try {
            $this->confirm($other, 'order', $linked->order_no);
            $this->fail('Duplicate reference was accepted.');
        } catch (BalanceOperationException $error) {
            $this->assertSame(__('combined_receipt.reused'), $error->getMessage());
        }
        $this->assertSame('partially_paid', $other->refresh()->status);
        $this->assertSame(1, $other->children()->count());
        $this->assertDatabaseCount('order_notification_attempts', 1);
        $this->assertDatabaseCount('merchant_balance_transactions', 1);
        Http::assertNothingSent();
    }

    #[TestWith(['other_merchant'])]
    #[TestWith(['amount'])]
    #[TestWith(['currency'])]
    #[TestWith(['unpaid'])]
    #[TestWith(['refund'])]
    #[TestWith(['dispute'])]
    #[TestWith(['crypto'])]
    public function test_unrelated_or_ineligible_payments_cannot_be_linked(string $problem): void
    {
        $parent = $this->partial();
        $overrides = match ($problem) {
            'other_merchant' => ['merchant_id' => Merchant::create(['name' => 'Other'])->id],
            'amount' => ['amount' => '100.01'],
            'currency' => ['currency' => 'EUR'],
            'unpaid' => ['status' => 'pending', 'paid_at' => null],
            'refund' => ['refunded_amount' => '0.01'],
            'dispute' => ['status' => 'disputing'],
            'crypto' => ['payment_type' => 'crypto'],
        };
        $this->makeOrder('LINKED', 'ONE', $overrides + ['status' => 'paid', 'paid_at' => now()]);

        $this->expectException(BalanceOperationException::class);
        $this->expectExceptionMessage(__('combined_receipt.invalid_order'));
        $this->confirm($parent, 'order', 'LINKED');
    }

    public function test_platform_receipt_does_not_create_credit_before_reconciliation(): void
    {
        $parent = $this->partial();
        $receipt = $this->confirm($parent, 'platform');

        $this->assertSame('paid', $parent->refresh()->status);
        $this->assertNull($receipt->reconciled_at);
        $this->assertDatabaseCount('merchant_balance_transactions', 0);
        $this->expectException(BalanceOperationException::class);
        app(BalanceService::class)->creditForPaidOrder($receipt->order);
    }

    public function test_the_final_receipt_uses_both_remaining_amounts_even_with_rounding(): void
    {
        $parent = $this->partial();
        $parent->update([
            'currency' => 'EUR', 'exchange_rate' => '1.123456', 'converted_amount' => '1011.11',
            'paid_converted_amount' => '898.76', 'remaining_converted_amount' => '112.35',
        ]);
        $parent->children()->update(['currency' => 'EUR', 'converted_amount' => '898.76']);

        $receipt = $this->confirm($parent);

        $this->assertSame('EUR', $receipt->currency);
        $this->assertSame('100.00', $receipt->amount);
        $this->assertSame('112.35', $receipt->order->converted_amount);
        $this->assertSame('1.123456', $receipt->order->exchange_rate);
        $this->assertSame('1011.11', $parent->refresh()->paid_converted_amount);
        $this->assertSame('0.00', $parent->remaining_amount);
        $this->assertSame('0.00', $parent->remaining_converted_amount);
    }

    #[TestWith(['other_merchant', AuthorizationException::class])]
    #[TestWith(['unbound', BalanceOperationException::class])]
    #[TestWith(['forged_path', ValidationException::class])]
    public function test_server_validation_rejects_unsafe_submissions_before_querying_the_gateway(string $case, string $expected): void
    {
        $parent = $this->partial();
        $this->current($parent);
        $actor = User::factory()->create([
            'merchant_id' => $case === 'other_merchant' ? Merchant::create(['name' => 'Other'])->id : $parent->merchant_id,
            'is_super_admin' => false,
        ]);
        $actor->givePermissionTo([Permissions::COMBINED_ORDERS_VIEW, Permissions::COMBINED_ORDERS_CONFIRM]);
        $this->expectException($expected);
        if ($case === 'unbound') {
            $this->expectExceptionMessage(__('admin.finance.security.not_bound'));
        }
        try {
            app(CombinedReceiptService::class)->confirm($actor, $parent, [
                'version' => $parent->version, 'source' => 'merchant', 'reference' => 'WIRE-01',
                'reason' => 'Wire transfer', 'mfa_code' => '111111',
                'proof' => $case === 'forged_path' ? 'combined-receipts/other/payment.pdf' : null,
            ]);
        } finally {
            Http::assertNothingSent();
            $this->assertDatabaseCount('combined_receipts', 0);
            $this->assertSame('partially_paid', $parent->refresh()->status);
        }
    }

    public function test_another_merchants_claim_does_not_reserve_a_trusted_bank_transaction(): void
    {
        $first = $this->merchant;
        $otherReceipt = $this->confirm($this->partial(), 'platform', 'BANK-9');
        $this->setupCombinedPayments();
        $this->assertSame('pending', app(CombinedReceiptReconciliationService::class)->importRow([
            (string) $this->merchant->id, 'BANK-9', 'USD', '100.00', '98.75',
        ]));

        $matched = $this->confirm($this->partial(), 'platform', 'BANK-9');

        $this->assertNotNull($matched->reconciled_at);
        $this->assertNull($otherReceipt->refresh()->reconciled_at);
        $this->assertSame('0.00', $first->refresh()->balance);
        $this->assertSame('98.75', $this->merchant->refresh()->balance);
        $this->assertSame(1, MerchantBalanceTransaction::where('type', 'order_paid')->count());
        $this->assertDatabaseHas('merchant_balance_transactions', ['order_id' => $matched->order_id, 'type' => 'order_settlement', 'amount' => '0.00']);
    }

    public function test_a_known_statement_mismatch_rolls_back_the_receipt_and_notification(): void
    {
        $parent = $this->partial();
        app(CombinedReceiptReconciliationService::class)->importRow([
            (string) $this->merchant->id, 'BANK-7', 'USD', '99.99', '90.00',
        ]);

        try {
            $this->confirm($parent, 'platform', 'BANK-7');
            $this->fail('Incorrect statement amount accepted.');
        } catch (BalanceOperationException $error) {
            $this->assertSame(__('combined_receipt.conflict'), $error->getMessage());
        }
        $this->assertDatabaseCount('combined_receipts', 0);
        $this->assertDatabaseCount('order_notification_attempts', 0);
        $this->assertSame('partially_paid', $parent->refresh()->status);
        $this->assertSame(1, $parent->children()->count());
    }

    public function test_changing_the_collection_type_does_not_allow_the_same_reference_to_be_used_twice(): void
    {
        $this->confirm($this->partial(), 'merchant', 'REFERENCE');

        $this->expectException(BalanceOperationException::class);
        $this->expectExceptionMessage(__('combined_receipt.reused'));
        $this->confirm($this->partial(), 'platform', ' REFERENCE ');
    }

    public function test_a_later_refund_on_the_linked_order_reopens_review_without_debiting_the_receipt(): void
    {
        $parent = $this->partial();
        $linked = $this->makeOrder('LINKED', 'ONE', ['status' => 'paid', 'paid_at' => now(), 'settlement_amount' => '95.00']);
        $balances = app(BalanceService::class);
        $balances->creditForPaidOrder($linked);
        $receipt = $this->confirm($parent, 'order', $linked->order_no);

        $balances->refund($linked, '10.00', null, 'Customer refund');

        $this->assertSame('review', $parent->refresh()->status);
        $this->assertSame('900.00', $parent->paid_amount);
        $this->assertSame('0.00', $receipt->order->refunded_amount);
        $this->assertDatabaseMissing('merchant_balance_transactions', ['order_id' => $receipt->order_id]);
    }

    public function test_unverified_refund_on_a_linked_payment_pauses_fulfilment_without_a_debit(): void
    {
        $parent = $this->partial();
        $linked = $this->makeOrder('LINKED', 'ONE', ['status' => 'paid', 'paid_at' => now()]);
        $this->confirm($parent, 'order', $linked->order_no);

        app(OrderPaymentStatusService::class)->handle(['s_order_id' => $linked->order_no, 'status' => 'refunded']);

        $this->assertSame('review', $parent->refresh()->status);
        $this->assertDatabaseCount('merchant_balance_transactions', 0);
    }

    public function test_a_refunded_child_blocks_confirmation_even_if_the_parent_screen_is_stale(): void
    {
        $parent = $this->partial();
        $parent->children()->update(['refunded_amount' => '0.10']);

        $this->expectException(BalanceOperationException::class);
        $this->expectExceptionMessage(__('combined_receipt.review'));
        $this->confirm($parent);
    }

    private function confirm(CombinedOrder $parent, string $source = 'merchant', string $reference = 'PAY-EXTERNAL-123'): CombinedReceipt
    {
        $auth = app(AppAuthentication::class);
        $user = User::factory()->create(['merchant_id' => $this->merchant->id, 'is_super_admin' => false]);
        $user->givePermissionTo([Permissions::COMBINED_ORDERS_VIEW, Permissions::COMBINED_ORDERS_CONFIRM]);
        $user->saveAppAuthenticationSecret($auth->generateSecret());

        return app(CombinedReceiptService::class)->confirm($user, $parent, [
            'source' => $source, 'reference' => $reference, 'reason' => 'Verified payment',
            'version' => $parent->version, 'mfa_code' => $auth->getCurrentCode($user, $user->getAppAuthenticationSecret()),
        ]);
    }

    private function partial(): CombinedOrder
    {
        $parent = $this->combinedParent([
            'original_amount' => '900.00', 'amount' => '900.00', 'converted_amount' => '900.00',
            'paid_amount' => '800.00', 'paid_converted_amount' => '800.00', 'remaining_amount' => '100.00',
            'remaining_converted_amount' => '100.00', 'status' => 'partially_paid', 'version' => 1,
            'next_sequence' => 2, 'notify_url' => 'https://shop.example.com/notify',
        ]);
        $this->makeOrder('FIRST-'.$parent->id, $parent->merchant_order_no.'-S001', [
            'amount' => '800.00', 'converted_amount' => '800.00', 'paid_at' => now(), 'status' => 'paid',
            'combined_order_id' => $parent->id, 'combined_sequence' => 1,
        ]);

        return $parent;
    }

    private function current(CombinedOrder $parent): Order
    {
        $child = $this->makeOrder('LAST', $parent->merchant_order_no.'-S002', [
            'combined_order_id' => $parent->id, 'combined_sequence' => 2, 'status' => 'pending',
            'notify_url' => $parent->notify_url, 'webhook_version' => 2,
            'payment_method_id' => $this->combinedMethod()->id, 'settlement_amount' => '95.00',
        ]);
        $parent->update(['current_order_id' => $child->id, 'next_sequence' => 3]);

        return $child;
    }

    private function gateway(Order $order, string $status, ?bool $safe = true, array $overrides = []): void
    {
        Http::fake(['*/order-query*' => Http::response(['code' => 0, 'data' => $overrides + [
            's_order_id' => $order->gatewayOrderReference(), 'status' => $status, 'amount' => '100.00',
            'currency' => 'USD', ...($safe === null ? [] : ['receipt_check_safe' => $safe]),
        ]])]);
    }
}
