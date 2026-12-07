<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\PaymentMethodResource;
use App\Filament\Resources\PaymentMethodResource\Pages\EditPaymentMethod;
use App\Filament\Resources\PaymentMethodResource\Pages\ListPaymentMethods;
use App\Models\Merchant;
use App\Models\MerchantPaymentMethod;
use App\Models\PaymentGroup;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Services\PaymentMethodOwnershipService;
use App\Support\Permissions;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\CreatesTestOrders;
use Tests\TestCase;

class PaymentMethodOwnershipTest extends TestCase
{
    use CreatesTestOrders;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');
    }

    #[TestWith([true], 'super administrator')]
    #[TestWith([false], 'system administrator')]
    public function test_platform_staff_see_the_administrator_name_for_system_payment_methods_and_the_merchant_name_for_merchant_methods(bool $isSuperAdmin): void
    {
        $viewer = User::factory()->create(['merchant_id' => null, 'is_super_admin' => $isSuperAdmin, 'status' => true]);
        $owner = $isSuperAdmin ? User::factory()->create(['name' => 'Channel Administrator', 'merchant_id' => null, 'is_super_admin' => false, 'status' => true]) : $viewer;
        $systemMethod = $this->systemPaymentMethod($owner);
        $viewer->givePermissionTo(Permissions::PAYMENT_METHODS_MANAGE);
        $this->merchant->update(['owner_id' => $viewer->id]);
        MerchantPaymentMethod::withoutEvents(fn () => $systemMethod->assignedMerchants()->attach($this->merchant));
        $merchantMethod = $this->makePaymentMethod('merchant-owned-list');
        $unownedMethod = $this->makePaymentMethod('unowned-system-list');
        $unownedMethod->merchant_id = null;
        $unownedMethod->save();
        MerchantPaymentMethod::withoutEvents(fn () => $unownedMethod->assignedMerchants()->attach($this->merchant));

        $page = Livewire::actingAs($viewer)
            ->test(ListPaymentMethods::class)
            ->assertOk()
            ->assertCanSeeTableRecords([$systemMethod, $merchantMethod])
            ->assertTableColumnStateSet('merchant.name', $owner->name, $systemMethod)
            ->assertTableColumnStateSet('merchant.name', $this->merchant->name, $merchantMethod);

        if ($isSuperAdmin) {
            $page->assertCanSeeTableRecords([$unownedMethod]);
        } else {
            $page->assertCanNotSeeTableRecords([$unownedMethod]);
        }

        $listedSystemMethod = $page->instance()->getFilteredTableQuery()->findOrFail($systemMethod->id);
        $this->assertTrue($listedSystemMethod->relationLoaded('owner'));
    }

    public function test_super_admin_transfers_a_channel_without_saving_the_form_or_changing_compatible_assignments(): void
    {
        Http::preventStrayRequests();
        $admin = User::factory()->create(['is_super_admin' => true, 'status' => true]);
        $newOwner = User::factory()->create(['merchant_id' => null, 'is_super_admin' => true, 'status' => true]);
        $paymentMethod = $this->systemPaymentMethod($admin);
        $previousMerchant = Merchant::create(['name' => 'Previous owner merchant', 'owner_id' => $admin->id, 'status' => true]);
        $nextMerchant = Merchant::create(['name' => 'New owner merchant', 'owner_id' => $newOwner->id, 'status' => true]);
        $this->merchant->update(['default_fee_percent' => '2.5']);
        $paymentMethod->assignedMerchants()->attach($this->merchant);
        $this->merchant->update(['default_fee_percent' => '4']);
        $group = PaymentGroup::create([
            'merchant_id' => $this->merchant->id,
            'group_key' => 'ownership-group',
            'group_name' => 'Ownership group',
            'is_active' => true,
        ]);
        $group->paymentMethods()->attach($paymentMethod, ['priority' => 8]);
        $originalConfiguration = Arr::except($paymentMethod->getAttributes(), ['owner_id', 'updated_at']);

        Livewire::actingAs($admin)
            ->test(EditPaymentMethod::class, ['record' => $paymentMethod->id])
            ->assertSeeHtml("setMerchantAuthorization({$previousMerchant->id}, true)")
            ->assertDontSeeHtml("setMerchantAuthorization({$nextMerchant->id}, true)")
            ->fillForm(['method_name' => 'Unsaved configuration'])
            ->callAction($this->changeOwnerAction(), ['owner_id' => $newOwner->id])
            ->assertHasNoActionErrors()
            ->assertNotified(__('admin.payment_method.actions.change_owner_success'))
            ->assertSee($newOwner->name)
            ->assertDontSeeHtml("setMerchantAuthorization({$previousMerchant->id}, true)")
            ->assertSeeHtml("setMerchantAuthorization({$nextMerchant->id}, true)")
            ->assertSet('data.method_name', 'Unsaved configuration');

        $paymentMethod->refresh();
        $this->assertSame($newOwner->id, $paymentMethod->owner_id);
        $this->assertSame($originalConfiguration, Arr::except($paymentMethod->getAttributes(), ['owner_id', 'updated_at']));
        $this->assertSame([$this->merchant->id], $paymentMethod->assignedMerchants()->pluck('merchants.id')->all());
        $this->assertDatabaseHas('payment_group_methods', ['group_id' => $group->id, 'method_id' => $paymentMethod->id, 'priority' => 8]);
        $this->assertDatabaseHas('merchant_payment_settings', ['merchant_id' => $this->merchant->id, 'payment_method_id' => $paymentMethod->id, 'fee_percent' => '2.5']);
        $this->assertTrue(PaymentMethod::forMerchant($this->merchant->id)->whereKey($paymentMethod)->exists());
        Http::assertNothingSent();
    }

    public function test_transfer_moves_channel_visibility_and_management_to_the_new_administrator(): void
    {
        $admin = User::factory()->create(['is_super_admin' => true, 'status' => true]);
        $previousOwner = User::factory()->create(['merchant_id' => null, 'is_super_admin' => false, 'status' => true]);
        $newOwner = User::factory()->create(['merchant_id' => null, 'is_super_admin' => false, 'status' => true]);
        $paymentMethod = $this->systemPaymentMethod($previousOwner);
        $previousOwner->givePermissionTo(Permissions::PAYMENT_METHODS_MANAGE);
        $newOwner->givePermissionTo(Permissions::PAYMENT_METHODS_MANAGE);

        $paymentMethod = app(PaymentMethodOwnershipService::class)->changeOwner($paymentMethod, $admin, $newOwner->id);

        $this->actingAs($previousOwner);
        $this->assertFalse(PaymentMethod::query()->whereKey($paymentMethod)->exists());
        $this->assertFalse(PaymentMethodResource::canEdit($paymentMethod));
        $this->actingAs($newOwner);
        $this->assertTrue(PaymentMethod::query()->whereKey($paymentMethod)->exists());
        $this->assertTrue(PaymentMethodResource::canEdit($paymentMethod));
    }

    public function test_system_administrator_cannot_mount_or_execute_the_transfer_action(): void
    {
        $owner = User::factory()->create(['merchant_id' => null, 'is_super_admin' => false, 'status' => true]);
        $paymentMethod = $this->systemPaymentMethod($owner);
        $owner->givePermissionTo(Permissions::PAYMENT_METHODS_MANAGE);

        Livewire::actingAs($owner)
            ->test(EditPaymentMethod::class, ['record' => $paymentMethod->id])
            ->assertOk()
            ->assertDontSee(__('admin.payment_method.actions.change_owner'))
            ->mountAction($this->changeOwnerAction())
            ->assertActionNotMounted()
            ->call('callMountedAction');

        $this->assertSame($owner->id, $paymentMethod->fresh()->owner_id);
    }

    public function test_super_admin_cannot_mount_the_transfer_action_for_a_merchant_owned_payment_method(): void
    {
        $this->createMerchantAndApplication();
        $paymentMethod = $this->makePaymentMethod('merchant-owned');
        $admin = User::factory()->create(['is_super_admin' => true, 'status' => true]);

        Livewire::actingAs($admin)
            ->test(EditPaymentMethod::class, ['record' => $paymentMethod->id])
            ->assertDontSee(__('admin.payment_method.actions.change_owner'))
            ->mountAction($this->changeOwnerAction())
            ->assertActionNotMounted();

        $this->assertNull($paymentMethod->fresh()->owner_id);
    }

    public function test_transfer_action_requires_an_owner(): void
    {
        $admin = User::factory()->create(['is_super_admin' => true, 'status' => true]);
        $paymentMethod = $this->systemPaymentMethod($admin);

        Livewire::actingAs($admin)
            ->test(EditPaymentMethod::class, ['record' => $paymentMethod->id])
            ->callAction($this->changeOwnerAction(), ['owner_id' => null])
            ->assertHasActionErrors(['owner_id' => 'required']);

        $this->assertSame($admin->id, $paymentMethod->fresh()->owner_id);
    }

    public function test_transfer_action_rejects_a_merchant_user_as_the_new_owner(): void
    {
        $admin = User::factory()->create(['is_super_admin' => true, 'status' => true]);
        $paymentMethod = $this->systemPaymentMethod($admin);
        $merchantUser = User::factory()->create(['merchant_id' => $this->merchant->id, 'status' => true]);

        Livewire::actingAs($admin)
            ->test(EditPaymentMethod::class, ['record' => $paymentMethod->id])
            ->callAction($this->changeOwnerAction(), ['owner_id' => $merchantUser->id])
            ->assertHasActionErrors(['owner_id']);

        $this->assertSame($admin->id, $paymentMethod->fresh()->owner_id);
    }

    /**
     * @param  array<string, bool>  $changes
     */
    #[TestWith([['is_super_admin' => false]], 'super administrator revoked')]
    #[TestWith([['status' => false]], 'account disabled')]
    public function test_revoking_operator_access_after_opening_the_dialog_prevents_transfer(array $changes): void
    {
        $admin = User::factory()->create(['is_super_admin' => true, 'status' => true]);
        $paymentMethod = $this->systemPaymentMethod($admin);
        $admin->givePermissionTo(Permissions::PAYMENT_METHODS_MANAGE);
        $newOwner = User::factory()->create(['merchant_id' => null, 'is_super_admin' => false, 'status' => true]);
        $page = Livewire::actingAs($admin)
            ->test(EditPaymentMethod::class, ['record' => $paymentMethod->id])
            ->mountAction($this->changeOwnerAction())
            ->assertActionMounted($this->changeOwnerAction())
            ->setActionData(['owner_id' => $newOwner->id]);

        User::query()->whereKey($admin)->update($changes);
        $this->actingAs($admin->fresh());
        $page->call('callMountedAction');

        $this->assertSame($admin->id, $paymentMethod->fresh()->owner_id);
    }

    #[TestWith(['merchant'], 'merchant account')]
    #[TestWith(['disabled'], 'disabled platform account')]
    #[TestWith(['deleted'], 'deleted platform account')]
    #[TestWith(['missing'], 'nonexistent account')]
    public function test_service_rejects_an_ineligible_target_owner(string $kind): void
    {
        $admin = User::factory()->create(['is_super_admin' => true, 'status' => true]);
        $paymentMethod = $this->systemPaymentMethod($admin);
        $target = User::factory()->create([
            'merchant_id' => $kind === 'merchant' ? $this->merchant->id : null,
            'is_super_admin' => false,
            'status' => $kind !== 'disabled',
        ]);
        if ($kind === 'deleted') {
            $target->delete();
        }
        $ownerId = $kind === 'missing' ? $target->id + 1000 : $target->id;

        try {
            app(PaymentMethodOwnershipService::class)->changeOwner($paymentMethod, $admin, $ownerId);
            $this->fail('An ineligible owner must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('owner_id', $exception->errors());
        }

        $this->assertSame($admin->id, $paymentMethod->fresh()->owner_id);
    }

    /**
     * @param  array<string, bool>  $changes
     */
    #[TestWith([['is_super_admin' => false], false], 'non-super administrator')]
    #[TestWith([['status' => false], false], 'disabled super administrator')]
    #[TestWith([[], true], 'deleted super administrator')]
    public function test_service_rechecks_operator_privileges_instead_of_trusting_a_stale_user(array $changes, bool $deleted): void
    {
        $admin = User::factory()->create(['is_super_admin' => true, 'status' => true]);
        $paymentMethod = $this->systemPaymentMethod($admin);
        $newOwner = User::factory()->create(['merchant_id' => null, 'is_super_admin' => false, 'status' => true]);
        if ($deleted) {
            User::query()->whereKey($admin)->delete();
        } else {
            User::query()->whereKey($admin)->update($changes);
        }

        try {
            app(PaymentMethodOwnershipService::class)->changeOwner($paymentMethod, $admin, $newOwner->id);
            $this->fail('A stale privileged operator must not transfer ownership.');
        } catch (AuthorizationException) {
            $this->assertSame($admin->id, $paymentMethod->fresh()->owner_id);
        }
    }

    public function test_service_rejects_a_payment_method_that_became_merchant_owned_after_loading(): void
    {
        $admin = User::factory()->create(['is_super_admin' => true, 'status' => true]);
        $paymentMethod = $this->systemPaymentMethod($admin);
        PaymentMethod::query()->whereKey($paymentMethod)->update(['merchant_id' => $this->merchant->id, 'owner_id' => null]);

        try {
            app(PaymentMethodOwnershipService::class)->changeOwner($paymentMethod, $admin, $admin->id);
            $this->fail('A merchant-owned payment method must not transfer ownership.');
        } catch (AuthorizationException) {
            $this->assertDatabaseHas('payment_methods', [
                'id' => $paymentMethod->id,
                'merchant_id' => $this->merchant->id,
                'owner_id' => null,
            ]);
        }
    }

    private function changeOwnerAction(): TestAction
    {
        return TestAction::make('changeOwner')->schemaComponent('administrator_name');
    }

    private function systemPaymentMethod(User $owner): PaymentMethod
    {
        $this->createMerchantAndApplication();
        $paymentMethod = $this->makePaymentMethod('system-method');
        $paymentMethod->merchant_id = null;
        $paymentMethod->owner_id = $owner->id;
        $paymentMethod->save();

        return $paymentMethod->refresh();
    }
}
