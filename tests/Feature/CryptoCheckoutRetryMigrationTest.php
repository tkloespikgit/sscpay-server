<?php

namespace Tests\Feature;

use App\Models\CryptoCheckout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesCryptoMonitor;
use Tests\TestCase;

class CryptoCheckoutRetryMigrationTest extends TestCase
{
    use CreatesCryptoMonitor;
    use RefreshDatabase;

    public function test_legacy_preparation_errors_consume_one_attempt_and_ordinary_waiting_keeps_its_full_budget(): void
    {
        $monitor = $this->createCryptoMonitor();
        $request = $monitor->paymentRequest;
        $monitor->update(['attempts' => 8]);
        $failed = CryptoCheckout::factory()->create([
            ...$request->only(['merchant_id', 'order_id', 'payment_method_id']),
            'current_request_id' => $request->id, 'error_code' => 'preparation_retry',
        ]);
        $order = $this->makeOrder('waiting', 'waiting', ['payment_type' => 'crypto', 'payment_method_id' => $request->payment_method_id]);
        $waiting = CryptoCheckout::factory()->create([
            'merchant_id' => $order->merchant_id, 'order_id' => $order->id, 'payment_method_id' => $order->payment_method_id,
        ]);
        $migration = require database_path('migrations/2026_12_09_165930_add_preparation_failures_to_crypto_checkouts_table.php');

        $migration->up();

        $this->assertSame(1, $failed->fresh()->preparation_failures);
        $this->assertSame('checking', $failed->fresh()->status);
        $this->assertSame(0, $waiting->fresh()->preparation_failures);
        $failed->update(['preparation_failures' => 3]);
        $migration->up();
        $this->assertSame(3, $failed->fresh()->preparation_failures);
    }
}
