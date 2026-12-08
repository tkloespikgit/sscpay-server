<?php

namespace Tests\Feature;

use App\Models\CryptoAddress;
use App\Models\CryptoAddressAllocation;
use App\Models\CryptoCheckout;
use App\Models\CryptoPublicAccount;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesCryptoMonitor;
use Tests\TestCase;

class UnopenedCryptoCheckoutMigrationTest extends TestCase
{
    use CreatesCryptoMonitor;
    use RefreshDatabase;

    public function test_legacy_checkouts_without_an_address_wait_for_a_visit_and_keep_the_reserved_index(): void
    {
        $monitor = $this->createCryptoMonitor();
        $methodId = $monitor->paymentRequest->payment_method_id;
        $empty = $this->checkout('untouched', $methodId);
        $reserved = $this->checkout('reserved', $methodId);
        $source = CryptoPublicAccount::factory()->create(['next_index' => 3]);
        $allocation = CryptoAddressAllocation::factory()->create([
            ...$reserved->only(['merchant_id', 'order_id', 'payment_method_id']),
            'crypto_public_account_id' => $source->id, 'derivation_index' => 2,
        ]);
        $reservation = $allocation->fresh()->getAttributes();
        $reserved->update(['error_code' => 'preparation_retry']);
        $before = $reserved->fresh()->getAttributes();

        $migration = $this->migration();
        $migration->up();
        $migration->up();
        $migration->down();

        $this->assertSame('unopened', $empty->fresh()->status);
        $this->assertNull($empty->fresh()->next_attempt_at);
        $this->assertSame([...$before, 'status' => 'unopened', 'next_attempt_at' => null], $reserved->fresh()->getAttributes());
        $this->assertSame($reservation, $allocation->fresh()->getAttributes());
        $this->assertSame(3, $source->fresh()->next_index);
    }

    public function test_issued_addresses_and_checkouts_already_opened_by_a_customer_keep_their_preparation_state(): void
    {
        $monitor = $this->createCryptoMonitor();
        $request = $monitor->paymentRequest;
        $legacyWithHistory = CryptoCheckout::factory()->create([
            ...$request->only(['merchant_id', 'order_id', 'payment_method_id']),
            'status' => 'checking', 'action' => 'open', 'phase' => 'backfill',
        ]);
        $derived = $this->checkout('derived', $request->payment_method_id);
        $storedAddress = $this->checkout('stored-address', $request->payment_method_id);
        $bound = $this->checkout('bound', $request->payment_method_id);
        $opened = $this->checkout('opened', $request->payment_method_id);
        $opened->update(['phase' => 'allocate']);
        $source = CryptoPublicAccount::factory()->create();
        CryptoAddressAllocation::factory()->create([
            ...$derived->only(['merchant_id', 'order_id', 'payment_method_id']),
            'crypto_public_account_id' => $source->id, 'status' => 'derived', 'derivation_index' => 2,
        ]);
        CryptoAddressAllocation::factory()->create([
            ...$storedAddress->only(['merchant_id', 'order_id', 'payment_method_id']),
            'crypto_public_account_id' => $source->id, 'address' => '0x'.str_repeat('b', 40), 'derivation_index' => 3,
        ]);
        CryptoAddress::factory()->create([
            ...$bound->only(['merchant_id', 'order_id', 'payment_method_id']), 'address' => '0x'.str_repeat('c', 40),
        ]);
        $before = CryptoCheckout::query()->orderBy('id')->get()->toArray();

        $this->migration()->up();

        $this->assertNull($legacyWithHistory->current_request_id);
        $this->assertSame($before, CryptoCheckout::query()->orderBy('id')->get()->toArray());
        $this->assertSame($monitor->id, $request->fresh()->current_monitor_id);
    }

    private function checkout(string $reference, int $methodId): CryptoCheckout
    {
        $order = $this->makeOrder($reference, $reference, ['payment_type' => 'crypto', 'payment_method_id' => $methodId]);

        return CryptoCheckout::factory()->create([
            'merchant_id' => $order->merchant_id, 'order_id' => $order->id, 'payment_method_id' => $methodId,
            'status' => 'checking', 'action' => 'open', 'phase' => 'backfill',
        ]);
    }

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_08_101500_defer_unopened_crypto_checkouts_until_first_visit.php');
    }
}
