<?php

namespace Tests\Feature;

use App\Models\CryptoAddressAllocation;
use App\Models\CryptoPublicAccount;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\PaymentMethodConfigMap;
use App\Models\SystemConfig;
use App\Services\CryptoAddressAllocationService;
use App\Services\CryptoPaymentRequestService;
use App\Support\CryptoNetworkPolicy;
use App\Support\CryptoPublicKey;
use Database\Factories\CryptoPublicAccountFactory;
use Database\Seeders\CryptoPaymentTemplatesSeeder;
use DomainException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ApprovesWalletRollout;
use Tests\Concerns\CreatesTestOrders;
use Tests\TestCase;

class CryptoAddressAllocationTest extends TestCase
{
    use ApprovesWalletRollout;
    use CreatesTestOrders;
    use RefreshDatabase;

    #[DataProvider('mainnetTemplates')]
    public function test_each_mainnet_payment_template_allocates_its_first_address_locally(string $template, string $assetKey, array $addresses, ?string $contract = null): void
    {
        Http::preventStrayRequests();
        $config = [
            'extended_public_key' => CryptoPublicAccountFactory::EXAMPLE_XPUB,
            'recovery_address_0' => $addresses[0], 'recovery_address_1' => $addresses[1],
        ];
        if ($contract !== null) {
            $config['contract_address'] = $contract;
        }
        [$order, $method] = $this->arrangeOrder($template, $config);

        $this->assertFalse(CryptoNetworkPolicy::allowsCheckout($method));
        $this->enableMainnet($method);
        $allocation = app(CryptoAddressAllocationService::class)->allocate($order->merchant_id, $order->id, $method->id, 'mainnet-template-allocation');

        $this->assertSame($assetKey, $allocation->network.':'.$allocation->asset);
        $this->assertNotNull($allocation->recovery_checked_at);
        $this->assertSame(2, $allocation->derivation_index);
        $this->assertSame($addresses[2], $allocation->address);
        Http::assertNothingSent();
    }

    public function test_disabling_mainnet_or_invalidating_custody_stops_new_reservations_without_affecting_sweep_permissions(): void
    {
        [$order, $method] = $this->arrangeOrder('Ethereum', ['extended_public_key' => CryptoPublicAccountFactory::EXAMPLE_XPUB,
            'recovery_address_0' => CryptoPublicAccountFactory::ETH_ADDRESSES[0], 'recovery_address_1' => CryptoPublicAccountFactory::ETH_ADDRESSES[1]]);
        $this->enableMainnet($method);
        $this->assertFalse(CryptoNetworkPolicy::allowsSweep('ethereum-mainnet', 'ETH', false));
        SystemConfig::set('crypto.mainnet_merchant_checkout.eth', false);
        $this->assertFalse(CryptoNetworkPolicy::allowsCheckout($method));
        SystemConfig::set('crypto.mainnet_merchant_checkout.eth', true);
        foreach (['crypto.evm_min_confirmations.ethereum-mainnet' => '11', 'crypto.mainnet_checkout_enabled' => false,
            'crypto.mainnet_checkout.eth' => false] as $key => $value) {
            $previous = SystemConfig::get($key);
            SystemConfig::set($key, $value);
            $this->assertFalse(CryptoNetworkPolicy::allowsCheckout($method));
            SystemConfig::set($key, $previous);
            $this->assertTrue(CryptoNetworkPolicy::allowsCheckout($method));
        }
        DB::table('crypto_wallet_bindings')->where('payment_method_id', $method->id)->update(['ownership_scope' => 'user:1']);
        $this->assertFalse(CryptoNetworkPolicy::allowsCheckout($method));
        $this->expectException(DomainException::class);
        try {
            app(CryptoAddressAllocationService::class)->allocate($order->merchant_id, $order->id, $method->id, 'mainnet-foreign-ownership');
        } finally {
            $this->assertDatabaseCount('crypto_address_allocations', 0);
        }
    }

    /** @return array<string, array{0: string, 1: string, 2: list<string>, 3?: string}> */
    public static function mainnetTemplates(): array
    {
        return [
            'BTC' => ['Bitcoin', 'bitcoin-mainnet:BTC', [
                'bc1qneyzrl8xlug9nuxw64sp8qv02p8xuas325508c',
                'bc1qk5vxamev2fphlak6ds6p84n8udqhzw774qs8np',
                'bc1quk2cf8k3tc2g60m2gwhdxm5hefuh6afrk764zj',
            ]],
            'LTC' => ['Litecoin', 'litecoin-mainnet:LTC', [
                'LZesSPqjB3VZjcZYZm4Kr45Fk3HfgnmQvN',
                'LbjVqbJsNz8dkq3s1E8fmfW6wduYxNDgUA',
                'Lg9t7qaKCtaEuaLaBkM7tCFyhbP7GcKYPj',
            ]],
            'ETH' => ['Ethereum', 'ethereum-mainnet:ETH', CryptoPublicAccountFactory::ETH_ADDRESSES],
            'USDT ERC20' => ['USDT ERC20', 'ethereum-mainnet:USDT', CryptoPublicAccountFactory::ETH_ADDRESSES, '0xdAC17F958D2ee523a2206206994597C13D831ec7'],
            'USDT TRC20' => ['USDT TRC20', 'tron-mainnet:USDT', [
                'TKx5h9DWZs5uAtZMwzWPJza5SyXLgHHKk7',
                'TYvPfQCfirfsjQaMkorQCBDfpqGETkEruq',
                'TDLrpUrzByHafXweMh1hFjmqarLruC6EYn',
            ], 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t'],
        ];
    }

    public function test_same_source_across_channels_has_one_counter_and_allocations_are_idempotent(): void
    {
        [$order, $method] = $this->arrangeOrder();
        $secondMethod = $method->replicate(['method_code_uniq']);
        $secondMethod->method_code = 'eth-second';
        $secondMethod->save();
        $secondOrder = $this->makeOrder('second-order', 'second-order', ['payment_type' => 'crypto', 'payment_method_id' => $secondMethod->id]);
        Http::preventStrayRequests();
        $service = app(CryptoAddressAllocationService::class);

        $first = $service->allocate($this->merchant->id, $order->id, $method->id, 'first-allocation-key');
        $repeat = $service->allocate($this->merchant->id, $order->id, $method->id, 'first-allocation-key');
        $second = $service->allocate($this->merchant->id, $secondOrder->id, $secondMethod->id, 'second-allocation-key');

        $this->assertSame($first->id, $repeat->id);
        $this->assertSame(2, $first->derivation_index);
        $this->assertSame(3, $second->derivation_index);
        $this->assertSame(CryptoPublicAccountFactory::ETH_ADDRESSES[2], $first->address);
        $this->assertSame(CryptoPublicAccountFactory::ETH_ADDRESSES[3], $second->address);
        $this->assertDatabaseCount('crypto_public_accounts', 1);
        $this->assertDatabaseCount('crypto_address_allocations', 2);
        $this->assertSame(4, CryptoPublicAccount::query()->sole()->next_index);
        Http::assertNothingSent();
    }

    public function test_retry_finishes_an_existing_reservation_with_its_original_index_and_snapshot(): void
    {
        [$order, $method] = $this->arrangeOrder();
        Http::preventStrayRequests();
        $source = CryptoPublicAccount::factory()->create([
            'fingerprint' => CryptoPublicKey::fingerprint('ethereum', CryptoPublicAccountFactory::EXAMPLE_XPUB),
            'next_index' => 3,
        ]);
        $reserved = CryptoAddressAllocation::factory()->create([
            'merchant_id' => $order->merchant_id, 'order_id' => $order->id, 'payment_method_id' => $method->id,
            'crypto_public_account_id' => $source->id, 'public_config_snapshot' => $method->config,
        ]);
        $method->update(['config' => array_replace($method->config, ['recovery_address_0' => '0x'.str_repeat('f', 40)])]);

        $allocation = app(CryptoAddressAllocationService::class)->allocate($order->merchant_id, $order->id, $method->id, $reserved->allocation_key);

        $this->assertSame($reserved->id, $allocation->id);
        $this->assertSame(2, $allocation->derivation_index);
        $this->assertSame(CryptoPublicAccountFactory::ETH_ADDRESSES[2], $allocation->address);
        $this->assertSame(3, $source->fresh()->next_index);
        $this->assertDatabaseCount('crypto_address_allocations', 1);
        Http::assertNothingSent();
    }

    public function test_local_recovery_mismatch_never_produces_a_payable_or_bound_address(): void
    {
        [$order, $method] = $this->arrangeOrder();
        Http::preventStrayRequests();
        $method->update(['config' => array_replace($method->config, ['recovery_address_1' => '0x'.str_repeat('f', 40)])]);

        try {
            app(CryptoAddressAllocationService::class)->allocate($this->merchant->id, $order->id, $method->id, 'mismatch-allocation-key');
            $this->fail('Incompatible recovery was accepted.');
        } catch (DomainException $error) {
            $this->assertSame('Local public derivation does not match recovery_address_1.', $error->getMessage());
            $this->assertSame('reserved', CryptoAddressAllocation::query()->sole()->status);
            $this->assertNull(CryptoAddressAllocation::query()->sole()->address);
            $this->assertDatabaseCount('crypto_addresses', 0);
            $this->assertDatabaseCount('crypto_payment_requests', 0);
            Http::assertNothingSent();
        }
    }

    public function test_allocation_prepares_a_quoted_request_but_does_not_mark_monitor_ready(): void
    {
        $this->freezeTime();
        [$order, $method] = $this->arrangeOrder();
        Http::preventStrayRequests();
        $this->setCryptoSettings(['crypto.api_key' => 'price-key']);
        SystemConfig::set('crypto.quote_markup_percent', '2');
        SystemConfig::set('crypto.quote_ttl_seconds', '900');
        SystemConfig::set('crypto.max_market_price_age_seconds', '60');
        Http::fake(['https://api.tatum.io/v4/data/rate/symbol*' => Http::response([
            'value' => '2500', 'symbol' => 'ETH', 'basePair' => 'USD', 'timestamp' => now()->getTimestampMs(),
        ])]);

        $request = app(CryptoPaymentRequestService::class)->prepareAllocated($this->merchant->id, $order->id, $method->id, 'prepare-allocation-key', 100);
        $repeat = app(CryptoPaymentRequestService::class)->prepareAllocated($this->merchant->id, $order->id, $method->id, 'prepare-allocation-key', 101);
        $differentKey = app(CryptoPaymentRequestService::class)->prepareAllocated($this->merchant->id, $order->id, $method->id, 'another-allocation-key', 101);

        $this->assertSame($request->id, $repeat->id);
        $this->assertSame($request->id, $differentKey->id);
        $this->assertSame('preparing', $request->status);
        $this->assertSame('40800000000000000', $request->due_units);
        $this->assertSame(CryptoPublicAccountFactory::ETH_ADDRESSES[2], $request->cryptoAddress->address);
        $this->assertSame(100, $request->cryptoAddress->scan_from_block);
        $this->assertSame(CryptoAddressAllocation::query()->sole()->id, $request->cryptoAddress->crypto_address_allocation_id);
        $this->assertDatabaseCount('crypto_payment_requests', 1);
        $this->assertDatabaseCount('crypto_ledger_entries', 0);
        Http::assertSentCount(1);
    }

    public function test_cross_merchant_allocation_is_not_found_before_any_remote_call(): void
    {
        [$order, $method] = $this->arrangeOrder();
        Http::preventStrayRequests();
        $this->expectException(ModelNotFoundException::class);
        try {
            app(CryptoAddressAllocationService::class)->allocate($this->merchant->id + 1, $order->id, $method->id, 'foreign-allocation-key');
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_retry_of_a_tron_allocation_keeps_its_first_network_height_hash_and_milliseconds(): void
    {
        [$template, , $addresses, $contract] = self::mainnetTemplates()['USDT TRC20'];
        [$order, $method] = $this->arrangeOrder($template, ['extended_public_key' => CryptoPublicAccountFactory::EXAMPLE_XPUB,
            'recovery_address_0' => $addresses[0], 'recovery_address_1' => $addresses[1], 'contract_address' => $contract]);
        $service = app(CryptoAddressAllocationService::class);
        $this->enableMainnet($method);
        $key = 'tron-frozen-anchor';
        $hash = str_repeat('a', 64);
        try {
            $service->allocate($order->merchant_id, $order->id, $method->id, $key, 100, $hash, 1000123, 'tron-shasta');
            $this->fail('An anchor read on a different network was reserved.');
        } catch (DomainException $error) {
            $this->assertSame('Invalid address derivation anchor.', $error->getMessage());
            $this->assertDatabaseCount('crypto_address_allocations', 0);
        }
        $service->allocate($order->merchant_id, $order->id, $method->id, $key, 100, $hash, 1000123, 'tron-mainnet');

        $recovered = $service->allocate($order->merchant_id, $order->id, $method->id, $key, 101, str_repeat('b', 64), 1003123, 'tron-mainnet');

        $this->assertSame(100, $recovered->derivation_block_height);
        $this->assertSame($hash, $recovered->derivation_block_hash);
        $this->assertSame(1000123, $recovered->derivation_block_time_ms);
        $this->assertDatabaseCount('crypto_address_allocations', 1);
    }

    public function test_counter_cannot_be_rewound(): void
    {
        [$order, $method] = $this->arrangeOrder();
        Http::preventStrayRequests();
        app(CryptoAddressAllocationService::class)->allocate($this->merchant->id, $order->id, $method->id, 'counter-allocation-key');
        $this->expectException(\LogicException::class);

        CryptoPublicAccount::query()->sole()->update(['next_index' => 2]);
    }

    /** @return array{0: Order, 1: PaymentMethod} */
    private function arrangeOrder(string $template = 'Ethereum', ?array $config = null): array
    {
        $this->createMerchantAndApplication();
        $this->seed(CryptoPaymentTemplatesSeeder::class);
        $map = PaymentMethodConfigMap::query()->where('name', 'Crypto / '.$template)->sole();
        $method = PaymentMethod::create([
            'merchant_id' => $this->merchant->id, 'method_code' => 'crypto-allocation', 'method_name' => $template, 'payment_type' => 'crypto',
            'is_active' => true, 'config_map_id' => $map->id,
            'config' => array_replace(array_column($map->fields, 'default', 'key'), $config ?? CryptoConfigurationTest::publicConfig()),
            'fee_percent' => '1', 'fee_fixed' => '0',
        ]);
        $order = $this->makeOrder('allocation-order', 'allocation-order', ['payment_type' => 'crypto', 'payment_method_id' => $method->id]);

        return [$order, $method];
    }
}
