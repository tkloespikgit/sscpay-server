<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\PaymentGroupResource\Pages\ListPaymentGroups;
use App\Filament\Resources\PaymentMethodResource\Pages\ListPaymentMethods;
use App\Models\Merchant;
use App\Models\PaymentGroup;
use App\Models\User;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\CreatesTestOrders;
use Tests\TestCase;

class PaymentConfigurationListFiltersTest extends TestCase
{
    use CreatesTestOrders;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');
        Filament::bootCurrentPanel();
        $this->createMerchantAndApplication();
    }

    public function test_payment_group_filters_combine_and_keep_merchant_options_scoped(): void
    {
        $agent = User::factory()->create(['merchant_id' => null, 'is_super_admin' => false, 'status' => true]);
        $agent->givePermissionTo(Permissions::PAYMENT_GROUPS_MANAGE);
        $this->merchant->update(['owner_id' => $agent->id]);
        $otherMerchant = Merchant::create(['name' => 'Outside merchant', 'status' => true]);
        $active = PaymentGroup::create([
            'merchant_id' => $this->merchant->id,
            'group_key' => 'combined_group',
            'group_name' => 'One group',
            'is_active' => true,
            'is_combine_payment_enabled' => true,
        ]);
        $disabled = $active->replicate()->fill([
            'group_key' => 'disabled_group',
            'is_active' => false,
            'is_combine_payment_enabled' => false,
        ]);
        $disabled->save();
        $outside = $active->replicate()->fill([
            'merchant_id' => $otherMerchant->id,
        ]);
        $outside->save();

        $admin = User::factory()->create(['is_super_admin' => true, 'status' => true]);
        Livewire::actingAs($admin)->test(ListPaymentGroups::class)
            ->assertTableFilterVisible('agent_id')
            ->assertSeeHtmlInOrder(['data-order-header-filter="agent_id"', 'data-order-header-filter="merchant_id"'])
            ->assertSeeHtml('data-order-header-filter="is_combine_payment_enabled"')
            ->call('applyOrderHeaderFilter', 'agent_id', (string) $agent->id)
            ->assertCanSeeTableRecords([$active, $disabled])
            ->assertCanNotSeeTableRecords([$outside])
            ->call('applyOrderHeaderFilter', 'is_combine_payment_enabled', '1')
            ->assertCanSeeTableRecords([$active])
            ->assertCanNotSeeTableRecords([$disabled, $outside])
            ->assertDontSeeHtml('sortTable(&#039;merchant.name&#039;)');

        $page = Livewire::actingAs($agent)->test(ListPaymentGroups::class)
            ->assertTableFilterHidden('agent_id')
            ->assertTableFilterVisible('merchant_id')
            ->assertDontSeeHtml('data-order-header-filter="agent_id"')
            ->assertCanSeeTableRecords([$active, $disabled])
            ->assertCanNotSeeTableRecords([$outside]);
        $this->assertSame(
            [$this->merchant->id => $this->merchant->name],
            $page->instance()->getTable()->getFilter('merchant_id')->getOptions(),
        );
        $page->call('applyOrderHeaderFilter', 'is_active', '0')
            ->assertSet('tableDeferredFilters.is_active.value', '0')
            ->assertCanSeeTableRecords([$disabled])
            ->assertCanNotSeeTableRecords([$active, $outside])
            ->searchTable('disabled_group')
            ->assertCanSeeTableRecords([$disabled])
            ->filterTable('merchant_id', [$otherMerchant->id])
            ->assertCanNotSeeTableRecords([$active, $disabled, $outside]);

        Livewire::actingAs($agent)->test(ListPaymentGroups::class)
            ->call('applyOrderHeaderFilter', 'merchant_id', (string) $otherMerchant->id)
            ->assertStatus(422);

        $merchantUser = User::factory()->create(['merchant_id' => $this->merchant->id, 'is_super_admin' => false, 'status' => true]);
        $merchantUser->givePermissionTo(Permissions::PAYMENT_GROUPS_MANAGE);
        Filament::setCurrentPanel('merchant');
        Livewire::actingAs($merchantUser)->test(ListPaymentGroups::class)
            ->assertTableFilterHidden('merchant_id')
            ->assertDontSeeHtml('data-order-header-filter="merchant_id"')
            ->assertCanSeeTableRecords([$active, $disabled])
            ->assertCanNotSeeTableRecords([$outside])
            ->call('applyOrderHeaderFilter', 'merchant_id', (string) $this->merchant->id)
            ->assertForbidden();
    }

    public function test_payment_method_filters_match_channel_kind_status_and_product_sync(): void
    {
        $agent = User::factory()->create(['merchant_id' => null, 'is_super_admin' => false, 'status' => true]);
        $agent->givePermissionTo(Permissions::PAYMENT_METHODS_MANAGE);
        $this->merchant->update(['owner_id' => $agent->id]);
        $synced = $this->makePaymentMethod('synced_code');
        $synced->siteProducts()->create([
            'merchant_id' => $this->merchant->id,
            'woo_product_id' => 1,
            'name' => 'Sample product',
        ]);
        $system = $synced->replicate()->fill([
            'merchant_id' => null,
            'method_code' => 'shared_code',
            'method_name' => 'Shared fiat channel',
            'is_active' => false,
        ]);
        $system->owner_id = $agent->id;
        $system->save();
        $crypto = $synced->replicate()->fill([
            'method_code' => 'crypto_code',
            'payment_type' => 'crypto',
        ]);
        $crypto->save();

        $page = Livewire::actingAs($agent)->test(ListPaymentMethods::class)
            ->assertSeeHtmlInOrder([
                'data-order-header-filter="merchant_id"',
                'data-order-header-filter="ownership"',
                'data-order-header-filter="product_sync"',
                'data-order-header-filter="is_active"',
            ])
            ->assertSeeHtml('data-dropdown-autofocus')
            ->assertDontSeeHtml('sortTable(&#039;merchant.name&#039;)')
            ->assertSet('activeTab', 'fiat')
            ->assertCanSeeTableRecords([$system, $synced])
            ->assertCanNotSeeTableRecords([$crypto])
            ->call('applyOrderHeaderFilter', 'merchant_id', (string) $this->merchant->id)
            ->assertCanSeeTableRecords([$synced])
            ->assertCanNotSeeTableRecords([$system, $crypto])
            ->call('applyOrderHeaderFilter', 'merchant_id', '')
            ->assertCanSeeTableRecords([$system])
            ->set('activeTab', 'crypto')
            ->assertSeeHtml('data-order-header-filter="wallet_asset"')
            ->assertDontSeeHtml('data-order-header-filter="product_sync"')
            ->assertCanSeeTableRecords([$crypto])
            ->assertCanNotSeeTableRecords([$system, $synced])
            ->set('activeTab', 'fiat')
            ->call('applyOrderHeaderFilter', 'product_sync', 'synced')
            ->assertCanSeeTableRecords([$synced])
            ->assertCanNotSeeTableRecords([$system, $crypto])
            ->filterTable('product_sync', 'not_synced')
            ->assertCanSeeTableRecords([$system])
            ->assertCanNotSeeTableRecords([$synced, $crypto]);

        $page->filterTable('product_sync', null)
            ->call('applyOrderHeaderFilter', 'ownership', 'system')
            ->call('applyOrderHeaderFilter', 'is_active', '0')
            ->searchTable('shared_code')
            ->assertCanSeeTableRecords([$system])
            ->assertCanNotSeeTableRecords([$synced, $crypto])
            ->filterTable('is_active', true)
            ->assertCanNotSeeTableRecords([$system]);
    }
}
