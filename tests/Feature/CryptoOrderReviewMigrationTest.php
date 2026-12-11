<?php

namespace Tests\Feature;

use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\CreatesCryptoMonitor;
use Tests\TestCase;

class CryptoOrderReviewMigrationTest extends TestCase
{
    use CreatesCryptoMonitor;
    use RefreshDatabase;

    #[TestWith(['pending', 'review', 'verification_exhausted', Order::STATUS_CRYPTO_REVIEW, false])]
    #[TestWith(['expired', 'review', 'expired_underpayment', Order::STATUS_CRYPTO_REVIEW, false])]
    #[TestWith(['expired', 'expired', null, 'expired', false])]
    #[TestWith(['pending', 'partial', null, 'pending', true])]
    #[TestWith(['pending', 'confirming', null, 'pending', true])]
    #[TestWith(['paid', 'review', 'credited_chain_reorg', 'paid', false])]
    #[TestWith(['pending', 'ready', null, 'pending', false])]
    public function test_upgrade_preserves_ledger_and_review_history(
        string $orderStatus, string $requestStatus, ?string $reason, string $expectedStatus, bool $shouldSettle,
    ): void {
        $request = $this->createCryptoMonitor()->paymentRequest;
        $order = $request->order;
        $order->update(['status' => $orderStatus, 'paid_at' => $orderStatus === 'paid' ? now() : null]);
        $request->update(['status' => $requestStatus, 'review_reason' => $reason, 'settlement_next_attempt_at' => null]);
        $migration = require database_path('migrations/2026_12_11_113458_backfill_crypto_order_review_states.php');

        $migration->up();
        $migration->up();

        $this->assertSame($expectedStatus, $order->fresh()->status);
        $this->assertSame($reason, $request->fresh()->review_reason);
        $this->assertSame($shouldSettle, $request->fresh()->settlement_next_attempt_at !== null);
        $this->assertDatabaseCount('crypto_ledger_entries', 0);
        $this->assertDatabaseCount('order_notification_attempts', 0);

        if ($expectedStatus === Order::STATUS_CRYPTO_REVIEW) {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('Resolve active crypto verification and review orders');
        }
        $migration->down();
        $this->assertSame($expectedStatus, $order->fresh()->status);
        $this->assertSame($reason, $request->fresh()->review_reason);
    }
}
