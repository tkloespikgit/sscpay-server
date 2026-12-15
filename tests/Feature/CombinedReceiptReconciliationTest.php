<?php

namespace Tests\Feature;

use App\Models\CombinedReceipt;
use App\Models\CombinedReceiptStatement;
use App\Models\Merchant;
use App\Models\MerchantBalanceTransaction;
use App\Models\Order;
use App\Models\OrderSettlement;
use App\Models\User;
use App\Services\CombinedReceiptReconciliationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesCombinedPayments;
use Tests\TestCase;

class CombinedReceiptReconciliationTest extends TestCase
{
    use CreatesCombinedPayments;
    use RefreshDatabase;

    private const COMMAND = 'combined-orders:import-receipts';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setupCombinedPayments();
        Storage::fake('receipt-statements');
    }

    public function test_statement_matches_an_existing_receipt_once_and_credits_the_trusted_usd_net(): void
    {
        $this->merchant->update([
            'settlement_mode' => 'immediate', 'settlement_days' => 2,
            'default_reserve_percent' => '10.00', 'default_reserve_days' => 5,
        ]);
        $receipt = $this->receipt();
        $id = $this->merchant->id;
        $file = $this->csv("{$id}, BANK-42 ,EUR,100.00,109.87\n{$id},BANK-43,USD,10,10");

        $this->artisan(self::COMMAND, ['file' => $file])->expectsOutputToContain('入账 1 笔，待匹配 1 笔')->assertSuccessful();
        $this->artisan(self::COMMAND, ['file' => $file])->expectsOutputToContain('已入账跳过 1 笔')->assertSuccessful();

        $this->assertDatabaseCount('combined_receipt_statements', 2);
        $this->assertNotNull($receipt->refresh()->reconciled_at);
        $this->assertSame('109.87', $receipt->order->settlement_amount);
        $this->assertSame('pending_settlement', $receipt->order->status);
        $this->assertSame('109.87', $this->merchant->refresh()->balance);
        $this->assertSame('109.87', $this->merchant->pending_settlement_balance);
        $this->assertSame('order_paid:'.$receipt->order_id, MerchantBalanceTransaction::sole()->idempotency_key);
        $settlement = OrderSettlement::sole();
        $this->assertSame(2, $settlement->cycle_days);
        $this->assertSame('10.0000', $settlement->reserve_percent);
        $this->assertSame(5, $settlement->reserve_days);
    }

    public function test_a_previously_imported_payment_waits_for_confirmation_and_uses_shipping_terms(): void
    {
        $this->merchant->update(['settlement_mode' => 'shipped', 'settlement_days' => 3]);
        $file = $this->csv("{$this->merchant->id},BANK-42,EUR,100,108.99");
        $this->artisan(self::COMMAND, ['file' => $file])->assertSuccessful();
        $this->assertDatabaseCount('merchant_balance_transactions', 0);
        $receipt = $this->receipt();
        $service = app(CombinedReceiptReconciliationService::class);

        $this->assertTrue($service->reconcile($receipt));
        $this->assertFalse($service->reconcile($receipt));

        $this->assertSame($receipt->id, CombinedReceiptStatement::sole()->combined_receipt_id);
        $this->assertSame('108.99', MerchantBalanceTransaction::sole()->amount);
        $this->assertSame('waiting_shipment', OrderSettlement::sole()->status);
    }

    public function test_untrusted_or_mismatched_rows_cannot_change_balances_and_can_be_corrected(): void
    {
        $receipt = $this->receipt();
        $id = $this->merchant->id;
        $file = $this->csv(implode("\n", [
            "{$id},BANK-42,EUR,100.001,110", "{$id},BANK-42,EUR,1e2,110", "{$id},BANK-42,EUR,100,-1",
            "{$id},BANK-42,EUR,99.99,90", "{$id},BANK-42,USD,100,90", "{$id},BANK-42,EUR,100,120.01",
            "{$id},BANK-42,EUR,100,100,extra", "{$id},,EUR,100,100",
        ]));

        $this->artisan(self::COMMAND, ['file' => $file])->expectsOutputToContain('失败 8 笔')->assertFailed();

        $this->assertDatabaseCount('combined_receipt_statements', 0);
        $this->assertDatabaseCount('merchant_balance_transactions', 0);
        $this->assertNull($receipt->refresh()->reconciled_at);
        $this->artisan(self::COMMAND, ['file' => $this->csv("{$id},BANK-42,EUR,100,110")])->assertSuccessful();
        $this->artisan(self::COMMAND, ['file' => $this->csv("{$id},BANK-42,EUR,100,114")])->assertFailed();
        $this->assertSame('110.00', CombinedReceiptStatement::sole()->net_usd);
        $this->assertSame('110.00', $this->merchant->refresh()->balance);
    }

    public function test_another_merchant_cannot_reuse_the_same_bank_payment(): void
    {
        $other = Merchant::create(['name' => 'Other']);
        $this->artisan(self::COMMAND, ['file' => $this->csv("{$other->id},BANK-42,EUR,100,110")])->assertSuccessful();
        $receipt = $this->receipt();

        $this->assertFalse(app(CombinedReceiptReconciliationService::class)->reconcile($receipt));
        $this->artisan(self::COMMAND, ['file' => $this->csv("{$this->merchant->id},BANK-42,EUR,100,110")])->assertFailed();

        $this->assertNull(CombinedReceiptStatement::sole()->combined_receipt_id);
        $this->assertNull($receipt->refresh()->reconciled_at);
        $this->assertDatabaseCount('merchant_balance_transactions', 0);
    }

    public function test_merchant_receipts_are_not_reconciled_against_platform_statements(): void
    {
        $receipt = $this->receipt(['source' => 'merchant']);
        $this->artisan(self::COMMAND, ['file' => $this->csv("{$this->merchant->id},BANK-42,EUR,100,110")])->assertSuccessful();

        $this->assertFalse(app(CombinedReceiptReconciliationService::class)->reconcile($receipt));
        $this->assertDatabaseCount('merchant_balance_transactions', 0);
        $this->assertNull(CombinedReceiptStatement::sole()->combined_receipt_id);
    }

    public function test_a_duplicate_payment_alert_blocks_automatic_credit(): void
    {
        $receipt = $this->receipt(['duplicate_paid_at' => now()]);
        $this->artisan(self::COMMAND, ['file' => $this->csv("{$this->merchant->id},BANK-42,EUR,100,110")])->assertFailed();

        $this->assertNull($receipt->refresh()->reconciled_at);
        $this->assertDatabaseCount('merchant_balance_transactions', 0);
    }

    private function csv(string $rows): string
    {
        $disk = Storage::disk('receipt-statements');
        $disk->put('statement.csv', "\xEF\xBB\xBFmerchant_id,reference,currency,amount,net_usd\n".$rows."\n");

        return $disk->path('statement.csv');
    }

    private function receipt(array $attributes = []): CombinedReceipt
    {
        $parent = $this->combinedParent([
            'status' => 'paid', 'currency' => 'EUR', 'exchange_rate' => '1.200000',
            'paid_at' => now(), 'paid_amount' => '4000.00', 'converted_amount' => '4800.00',
            'paid_converted_amount' => '4800.00', 'remaining_amount' => '0.00', 'remaining_converted_amount' => '0.00',
        ]);
        $order = $this->makeOrder('TAIL-1', 'COMBINE-S2', [
            'combined_order_id' => $parent->id, 'combined_sequence' => 2, 'source' => Order::SOURCE_COMBINED_RECEIPT,
            'currency' => 'EUR', 'converted_amount' => '120.00', 'settlement_amount' => '0.00',
            'status' => 'paid', 'paid_at' => now(),
        ]);

        return CombinedReceipt::create(array_merge([
            'merchant_id' => $this->merchant->id, 'combined_order_id' => $parent->id, 'order_id' => $order->id,
            'operator_id' => User::factory()->create(['merchant_id' => $this->merchant->id])->id,
            'source' => 'platform', 'reference' => 'BANK-42', 'currency' => 'EUR',
            'amount' => '100.00', 'converted_amount' => '120.00', 'reason' => '已核对转账流水',
        ], $attributes));
    }
}
