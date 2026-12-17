<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\AdminResource\Pages\ListAdmins;
use App\Filament\Resources\MerchantResource\Pages\ListMerchants;
use App\Filament\Resources\PaymentMethodConfigMapResource\Pages\ListPaymentMethodConfigMaps;
use App\Models\Merchant;
use App\Models\PaymentMethodConfigMap;
use App\Models\User;
use App\Support\Permissions;
use Database\Seeders\PermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class PlatformConfigurationHeaderFiltersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');
        Filament::bootCurrentPanel();
        $this->seed(PermissionSeeder::class);
    }

    public function test_admin_and_merchant_header_filters_use_their_existing_access_rules(): void
    {
        $superAdmin = User::factory()->create(['merchant_id' => null, 'is_super_admin' => true, 'status' => true]);
        $agent = User::factory()->create(['merchant_id' => null, 'is_super_admin' => false, 'status' => true]);
        $agent->givePermissionTo(Permissions::MERCHANTS_MANAGE);
        $direct = Merchant::create(['name' => 'Platform shop', 'status' => true]);
        $owned = Merchant::create(['name' => 'Agent shop', 'owner_id' => $agent->id, 'status' => false]);

        Livewire::actingAs($superAdmin)->test(ListAdmins::class)
            ->assertSeeHtmlInOrder(['data-order-header-filter="is_super_admin"', 'data-order-header-filter="status"'])
            ->call('applyOrderHeaderFilter', 'is_super_admin', '0')
            ->assertCanSeeTableRecords([$agent])
            ->assertCanNotSeeTableRecords([$superAdmin]);

        Livewire::actingAs($superAdmin)->test(ListMerchants::class)
            ->assertSeeHtml('fi-ta-filters-above-content-ctn')
            ->call('applyOrderHeaderFilter', 'owner_id', 'platform')
            ->assertCanSeeTableRecords([$direct])
            ->assertCanNotSeeTableRecords([$owned])
            ->call('applyOrderHeaderFilter', 'owner_id', (string) $agent->id)
            ->call('applyOrderHeaderFilter', 'status', '0')
            ->assertCanSeeTableRecords([$owned])
            ->assertCanNotSeeTableRecords([$direct]);

        Livewire::actingAs($agent)->test(ListMerchants::class)
            ->assertDontSeeHtml('data-order-header-filter="owner_id"')
            ->assertCanSeeTableRecords([$owned])
            ->assertCanNotSeeTableRecords([$direct])
            ->call('applyOrderHeaderFilter', 'owner_id', 'platform')
            ->assertForbidden();
    }

    public function test_payment_type_templates_can_filter_by_type_and_enabled_state(): void
    {
        $superAdmin = User::factory()->create(['is_super_admin' => true, 'status' => true]);
        $fiat = PaymentMethodConfigMap::create([
            'name' => 'Fiat template', 'payment_config_tag' => 'test_fiat', 'is_active' => true, 'fields' => [],
        ]);
        $crypto = PaymentMethodConfigMap::create([
            'name' => 'Crypto template', 'payment_config_tag' => 'test_crypto', 'payment_type' => 'crypto', 'is_active' => false, 'fields' => [],
        ]);

        Livewire::actingAs($superAdmin)->test(ListPaymentMethodConfigMaps::class)
            ->assertSeeHtmlInOrder(['data-order-header-filter="payment_type"', 'data-order-header-filter="is_active"'])
            ->assertSeeHtml('data-dropdown-autofocus')
            ->call('applyOrderHeaderFilter', 'payment_type', 'crypto')
            ->assertCanSeeTableRecords([$crypto])
            ->assertCanNotSeeTableRecords([$fiat])
            ->call('applyOrderHeaderFilter', 'is_active', '1')
            ->assertCanNotSeeTableRecords([$crypto]);
    }
}
