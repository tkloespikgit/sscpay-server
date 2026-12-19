<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\OrderResource\Pages\CreateManualOrder;
use App\Models\PaymentGroup;
use App\Models\User;
use App\Services\ManualOrderService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\CreatesTestOrders;
use Tests\TestCase;

class CreateManualOrderTest extends TestCase
{
    use CreatesTestOrders;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createMerchantAndApplication();
        $this->actingAs(User::factory()->create(['is_super_admin' => true]));
        Filament::setCurrentPanel('admin');
        PaymentGroup::create([
            'merchant_id' => $this->merchant->id, 'group_key' => 'default', 'group_name' => 'Default', 'is_active' => true,
        ]);
    }

    public function test_invalid_addresses_show_field_errors_before_order_creation(): void
    {
        $this->mock(ManualOrderService::class)->shouldNotReceive('createOrder');

        Livewire::test(EnabledCreateManualOrder::class)
            ->fillForm($this->formData('us', null, null))
            ->call('create')
            ->assertHasFormErrors(['shipping_state', 'shipping_zip'])
            ->fillForm(['shipping_state' => 'IL', 'shipping_zip' => '99504-093'])
            ->call('create')
            ->assertHasFormErrors(['shipping_zip'])
            ->assertSee(__('shipping_address.US.zip'));

        $this->assertDatabaseCount('orders', 0);
    }

    #[TestWith(['US', 'IL', '99504-0932', ['US', 'IL', '99504-0932']])]
    #[TestWith(['ca', 'on', 'm5v2t6', ['CA', 'ON', 'M5V 2T6']])]
    #[TestWith(['DE', null, '10178', ['DE', null, '10178']])]
    public function test_manual_order_passes_normalized_address_to_service(string $country, ?string $state, ?string $zip, array $expected): void
    {
        $this->mock(ManualOrderService::class)->shouldReceive('createOrder')->once()
            ->withArgs(fn (array $data): bool => [$data['shipping_country'], $data['shipping_state'], $data['shipping_zip']] === $expected)
            ->andReturn($this->makeOrder('MANUAL', 'M-MANUAL'));

        Livewire::test(EnabledCreateManualOrder::class)
            ->fillForm($this->formData($country, $state, $zip))
            ->call('create')
            ->assertHasNoFormErrors();
    }

    /** @return array<string, mixed> */
    private function formData(string $country, ?string $state, ?string $zip): array
    {
        return [
            'merchant_id' => $this->merchant->id, 'group_key' => 'default',
            'customer_first_name' => 'Jane', 'customer_last_name' => 'Doe',
            'customer_email' => 'jane@example.com', 'customer_phone' => '1234567890',
            'shipping_address_line1' => '1 Main Street', 'shipping_city' => 'Toronto',
            'shipping_country' => $country, 'shipping_state' => $state, 'shipping_zip' => $zip,
            'items' => [[
                'product_id' => '1', 'product_name' => 'Test item', 'product_url' => 'https://shop.example.com/item',
                'unit_price' => '100.00', 'quantity' => 1,
            ]],
            'currency' => 'USD', 'amount' => '100.00', 'tax' => '0.00', 'shipping_fee' => '0.00', 'discount' => '0.00',
        ];
    }
}

class EnabledCreateManualOrder extends CreateManualOrder
{
    protected static bool $featureEnabled = true;
}
