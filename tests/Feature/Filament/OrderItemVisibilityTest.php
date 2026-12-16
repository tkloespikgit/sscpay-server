<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Filament\Resources\OrderResource\RelationManagers\OrderItemsRelationManager;
use App\Filament\Resources\OrderResource\RelationManagers\OrderMatchedItemsRelationManager;
use App\Models\Order;
use App\Models\User;
use App\Services\MerchantRoleProvisioningService;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\CreatesTestOrders;
use Tests\TestCase;

class OrderItemVisibilityTest extends TestCase
{
    use CreatesTestOrders;
    use RefreshDatabase;

    public function test_super_admin_can_view_both_item_tables(): void
    {
        $order = $this->orderWithItems();
        Filament::setCurrentPanel('admin');
        $this->actingAs(User::factory()->create(['is_super_admin' => true, 'status' => true]));

        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertOk()
            ->assertSee(__('admin.order_item.model_label_plural'))
            ->assertSee(__('admin.order_matched_item.model_label_plural'));

        $params = ['ownerRecord' => $order, 'pageClass' => ViewOrder::class];
        Livewire::test(OrderItemsRelationManager::class, $params)->assertOk()->assertSee('Merchant product');
        Livewire::test(OrderMatchedItemsRelationManager::class, $params)->assertOk()->assertSee('Matched product');
    }

    public function test_super_admin_sees_no_matched_items_tab_when_the_order_has_no_matches(): void
    {
        $this->createMerchantAndApplication();
        $order = $this->makeOrder('ITEMS-2', 'M-ITEMS-2');
        Filament::setCurrentPanel('admin');
        $this->actingAs(User::factory()->create(['is_super_admin' => true, 'status' => true]));

        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertOk()
            ->assertSee(__('admin.order_item.model_label_plural'))
            ->assertDontSee(__('admin.order_matched_item.model_label_plural'));
    }

    public function test_merchant_admin_can_view_the_order_without_access_to_items(): void
    {
        $order = $this->orderWithItems();
        $user = User::factory()->create(['merchant_id' => $this->merchant->id, 'is_super_admin' => false, 'status' => true]);
        $user->assignRole(app(MerchantRoleProvisioningService::class)->merchantAdminRole($this->merchant));
        Filament::setCurrentPanel('merchant');
        $this->actingAs($user);

        $this->assertItemsAreRestricted($order);
    }

    public function test_agent_can_view_the_order_of_a_managed_merchant_without_access_to_items(): void
    {
        $order = $this->orderWithItems();
        $agent = User::factory()->create(['merchant_id' => null, 'is_super_admin' => false, 'status' => true]);
        $agent->givePermissionTo(Permissions::ORDERS_VIEW);
        $this->merchant->update(['owner_id' => $agent->id]);
        Filament::setCurrentPanel('admin');
        $this->actingAs($agent);

        $this->assertItemsAreRestricted($order);
    }

    #[TestWith(['is_super_admin'])]
    #[TestWith(['status'])]
    public function test_open_item_tables_reject_updates_after_super_admin_access_is_lost(string $flag): void
    {
        $order = $this->orderWithItems();
        $user = User::factory()->create(['is_super_admin' => true, 'status' => true]);
        Filament::setCurrentPanel('admin');
        $this->actingAs($user);
        $params = ['ownerRecord' => $order, 'pageClass' => ViewOrder::class];
        $items = Livewire::test(OrderItemsRelationManager::class, $params)->assertOk();
        $matched = Livewire::test(OrderMatchedItemsRelationManager::class, $params)->assertOk();

        $user->update([$flag => false]);
        $this->actingAs($user->fresh());

        $items->call('$refresh')->assertForbidden();
        $matched->call('$refresh')->assertForbidden();
    }

    private function assertItemsAreRestricted(Order $order): void
    {
        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertOk()
            ->assertSee($order->order_no)
            ->assertSee(__('admin.order_event.title'))
            ->assertDontSee([
                __('admin.order_item.model_label_plural'),
                __('admin.order_matched_item.model_label_plural'),
                'Merchant product',
                'Matched product',
            ], stripInitialData: false);

        $params = ['ownerRecord' => $order, 'pageClass' => ViewOrder::class];
        Livewire::test(OrderItemsRelationManager::class, $params)->assertForbidden();
        Livewire::test(OrderMatchedItemsRelationManager::class, $params)->assertForbidden();
    }

    private function orderWithItems(): Order
    {
        $this->createMerchantAndApplication();
        $order = $this->makeOrder('ITEMS-1', 'M-ITEMS-1');
        $line = ['unit_price' => '100.00', 'quantity' => 1, 'total_price' => '100.00'];
        $order->items()->create(['product_name' => 'Merchant product', ...$line]);
        $order->matchedItems()->create(['product_name' => 'Matched product', ...$line]);

        return $order;
    }
}
