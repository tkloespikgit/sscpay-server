<?php

namespace Tests\Feature;

use App\Filament\Resources\ApplicationResource\Pages\EditApplication;
use App\Filament\Resources\CombinedOrders\CombinedOrderResource;
use App\Filament\Resources\CombinedOrders\Pages\ManageCombinedOrders;
use App\Filament\Resources\CombinedOrders\Pages\ViewCombinedOrder;
use App\Filament\Resources\OrderResource;
use App\Filament\Resources\OrderResource\Pages\ListOrders;
use App\Filament\Resources\PaymentGroupResource\Pages\CreatePaymentGroup;
use App\Filament\Resources\PaymentGroupResource\Pages\EditPaymentGroup;
use App\Livewire\PlatformMonitorBell;
use App\Models\Merchant;
use App\Models\Order;
use App\Models\PaymentGroup;
use App\Models\User;
use App\Services\PaymentGroupMethodService;
use App\Support\Permissions;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Livewire\Sidebar;
use Filament\Schemas\Components\Section;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesCombinedPayments;
use Tests\TestCase;

class CombinedPaymentAdminTest extends TestCase
{
    use CreatesCombinedPayments;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setupCombinedPayments();
        Filament::setCurrentPanel('merchant');
    }

    public function test_parent_list_is_read_only_and_isolated_by_merchant(): void
    {
        $own = $this->combinedParent(['expires_at' => null, 'order_snapshot' => ['checkout_customer_ip' => '198.51.100.51']]);
        $pendingChild = $this->makeOrder('COMBINED-CHILD-NEXT', 'COMBINED-CHILD-S002', [
            'combined_order_id' => $own->id, 'combined_sequence' => 2, 'status' => 'pending',
        ]);
        $child = $this->makeOrder('COMBINED-CHILD', 'COMBINED-CHILD-S001', [
            'combined_order_id' => $own->id, 'combined_sequence' => 1, 'status' => 'paid', 'paid_at' => '2026-11-16 10:25:00',
            'amount' => '42.35', 'currency' => 'USD',
        ]);
        $other = $this->combinedParent(['merchant_id' => Merchant::create(['name' => 'Other'])->id]);
        $user = User::factory()->create(['merchant_id' => $this->merchant->id, 'status' => true]);
        $user->givePermissionTo(Permissions::COMBINED_ORDERS_VIEW);
        $url = CombinedOrderResource::getUrl('view', ['record' => $own]);
        Livewire::actingAs($user)->test(ManageCombinedOrders::class)
            ->assertCanSeeTableRecords([$own])->assertCanNotSeeTableRecords([$other])
            ->assertActionHasUrl(TestAction::make('view')->table($own), $url);
        $page = Livewire::test(ViewCombinedOrder::class, ['record' => $own->getRouteKey()])
            ->assertOk()
            ->assertSeeHtml('fi-in-table-repeatable')
            ->assertSee(__('combined.admin.never_expires'))
            ->assertSeeInOrder([$child->merchant_order_no, $pendingChild->merchant_order_no])
            ->assertSee(__('combined.part', ['number' => 1]))
            ->assertSee('42.35')
            ->assertSee(__('admin.order.statuses.paid'))
            ->assertSee(__('admin.order.fields.paid_at'));
        $details = $page->instance()->getSchema('infolist');
        $sections = collect($details->getFlatComponents(withActions: false))->whereInstanceOf(Section::class);
        $this->assertSame([__('combined.admin.title'), __('combined.history')], $sections->map->getHeading()->values()->all());
        foreach ($sections as $section) {
            $this->assertTrue($section->isCollapsible());
        }

        $html = $details->toHtml();
        $this->assertStringContainsString($child->merchant_order_no, $html);
        $this->assertStringNotContainsString('text-decoration-thickness: 1px', $html);
        $this->assertStringContainsString('198.51.100.51', $html);
        $this->assertStringNotContainsString(OrderResource::getUrl('view', ['record' => $child]), $html);
        $this->get($url)->assertOk();
        $this->get(CombinedOrderResource::getUrl('view', ['record' => $other]))->assertNotFound();
        $this->assertFalse(OrderResource::canView($child));
        $this->assertFalse(CombinedOrderResource::canView($other));
        $this->assertFalse(CombinedOrderResource::canEdit($own));
        $this->assertFalse(CombinedOrderResource::canDelete($own));
        $this->assertFalse(CombinedOrderResource::canCreate());

        $unrelated = $this->makeOrder('COMBINED-UNRELATED', 'COMBINED-UNRELATED');
        $allChildrenUrl = OrderResource::getUrl('index', [
            'filters' => ['combined_payment' => ['combined_order_id' => $own->id]],
        ]);
        $oneChildUrl = OrderResource::getUrl('index', [
            'filters' => ['combined_payment' => ['combined_order_id' => $own->id, 'child_order_no' => $child->order_no]],
        ]);

        $user->givePermissionTo(Permissions::ORDERS_VIEW);
        $underlinedOrderNumber = fn (string $number): string => '<span style="text-decoration: underline; text-decoration-thickness: 1px; text-underline-offset: 0.2em;">'.e($number).'</span>';

        $this->actingAs($user->fresh())->get(CombinedOrderResource::getUrl('index'))
            ->assertOk()
            ->assertSeeHtml($underlinedOrderNumber($own->merchant_order_no))
            ->assertSee($allChildrenUrl);
        $this->get($url)
            ->assertOk()
            ->assertSeeHtml($underlinedOrderNumber($own->merchant_order_no))
            ->assertSeeHtml($underlinedOrderNumber($child->merchant_order_no))
            ->assertSee($allChildrenUrl)
            ->assertSee($oneChildUrl);
        $this->get($allChildrenUrl)->assertOk()
            ->assertSee($child->merchant_order_no)
            ->assertSee($pendingChild->merchant_order_no)
            ->assertDontSee($unrelated->merchant_order_no);
        $this->get($oneChildUrl)->assertOk()
            ->assertSee($child->merchant_order_no)
            ->assertDontSee($pendingChild->merchant_order_no)
            ->assertDontSee($unrelated->merchant_order_no);
        $this->get(OrderResource::getUrl('index'))->assertOk()
            ->assertDontSee(__('combined.admin.order_no'))
            ->assertDontSee(__('combined.admin.child_order_no'));

        Livewire::test(ListOrders::class)
            ->filterTable('combined_payment', ['combined_order_id' => $own->id, 'child_order_no' => $child->order_no])
            ->assertCanSeeTableRecords([$child])
            ->assertCanNotSeeTableRecords([$pendingChild, $unrelated])
            ->call('resetTableFiltersForm')
            ->assertCanSeeTableRecords([$child, $pendingChild, $unrelated]);
    }

    public function test_combined_order_menu_counts_only_visible_partially_paid_parents(): void
    {
        $partial = $this->combinedParent(['status' => 'partially_paid']);
        $this->combinedParent(['status' => 'partially_paid', 'merchant_id' => Merchant::create(['name' => 'Other'])->id]);
        $this->combinedParent(['status' => 'partially_paid'])->delete();
        $needsCheck = $this->combinedParent(['status' => 'review']);
        $user = User::factory()->create(['merchant_id' => $this->merchant->id, 'status' => true]);
        $this->actingAs($user);
        $this->assertNull(CombinedOrderResource::getNavigationBadge());

        $user->givePermissionTo(Permissions::COMBINED_ORDERS_VIEW);
        $item = CombinedOrderResource::getNavigationItems()[0];
        $this->assertSame('1', $item->getBadge());
        $this->assertSame(trans_choice('combined.admin.partially_paid_badge', 1), $item->getBadgeTooltip());
        $this->assertSame(CombinedOrderResource::getUrl(), $item->getUrl());
        $url = $item->getExtraAttributeBag()->get('data-order-status-url');
        $this->assertSame(CombinedOrderResource::getUrl('index', ['filters' => ['status' => ['values' => ['partially_paid']]]]), $url);
        Livewire::test(Sidebar::class)->assertSeeHtml('data-order-status-url="'.$url.'"');

        parse_str(parse_url($url, PHP_URL_QUERY), $params);
        Livewire::withQueryParams($params)->test(ManageCombinedOrders::class)
            ->assertSet('tableFilters.status.values', ['partially_paid'])
            ->assertCanSeeTableRecords([$partial])->assertCanNotSeeTableRecords([$needsCheck])
            ->call('resetTableFiltersForm')->assertCanSeeTableRecords([$partial, $needsCheck]);

        $partial->update(['status' => 'paid']);
        $empty = CombinedOrderResource::getNavigationItems()[0];
        $this->assertNull($empty->getBadge());
        $this->assertNull($empty->getExtraAttributeBag()->get('data-order-status-url'));
    }

    public function test_bell_marks_pending_orders_without_increasing_the_unread_count(): void
    {
        Filament::setCurrentPanel('admin');
        $admin = User::factory()->create(['is_super_admin' => true, 'status' => true]);
        $combined = $this->combinedParent(['status' => 'partially_paid']);
        $order = $this->makeOrder('CRYPTO-BELL', 'CRYPTO-BELL-1', ['status' => Order::STATUS_CRYPTO_REVIEW]);

        $bell = Livewire::actingAs($admin)->test(PlatformMonitorBell::class)
            ->assertSeeHtml('data-pending="true"')
            ->assertDontSeeHtml('fi-icon-btn-badge-ctn')
            ->assertSeeHtml('filters%5Bstatus%5D%5Bvalues%5D%5B0%5D=partially_paid')
            ->assertSeeHtml('filters%5Bstatus%5D%5Bvalues%5D%5B0%5D=crypto_review');

        $combined->update(['status' => 'paid']);
        $bell->call('refreshAlerts')->assertSeeHtml('data-pending="true"');
        $order->update(['status' => 'paid']);
        $bell->call('refreshAlerts')->assertSeeHtml('data-pending="false"');
    }

    public function test_querying_a_combined_payment_refreshes_the_parent_menu_count(): void
    {
        $method = $this->combinedMethod();
        $parent = $this->combinedParent();
        $child = $this->makeOrder('COMBINED-QUERY', 'COMBINED-QUERY-S001', [
            'combined_order_id' => $parent->id, 'combined_sequence' => 1,
            'payment_method_id' => $method->id, 'payment_method' => $method->method_code,
            'settlement_amount' => '100.00',
        ]);
        $parent->update(['current_order_id' => $child->id]);
        Http::fake(['*/wp-json/payment-plugin/v1/order-query*' => Http::response([
            'code' => 0, 'data' => ['status' => 'paid', 'transaction_id' => 'txn_combined_query', 'amount' => '100.00', 'currency' => 'USD'],
        ])]);
        $user = User::factory()->create(['merchant_id' => $this->merchant->id, 'status' => true]);
        $user->givePermissionTo([Permissions::ORDERS_VIEW, Permissions::COMBINED_ORDERS_VIEW]);
        $this->actingAs($user);

        Livewire::test(ListOrders::class)->callAction(TestAction::make('queryOrderStatus')->table($child))
            ->assertDispatched('refresh-sidebar');

        $this->assertSame('1', CombinedOrderResource::getNavigationItems()[0]->getBadge());
    }

    public function test_parent_list_requires_its_own_view_permission(): void
    {
        $order = $this->combinedParent();
        $user = User::factory()->create(['merchant_id' => $this->merchant->id]);
        $user->givePermissionTo(Permissions::ORDERS_VIEW);
        Livewire::actingAs($user)->test(ManageCombinedOrders::class)->assertForbidden();
        $this->get(CombinedOrderResource::getUrl('view', ['record' => $order]))->assertForbidden();

        $user->givePermissionTo(Permissions::COMBINED_ORDERS_VIEW);
        $this->actingAs($user->fresh())->get(CombinedOrderResource::getUrl('view', ['record' => $order]))
            ->assertOk()
            ->assertSee(__('combined.admin.no_payment_records'));
    }

    public function test_parent_list_rejects_guests_and_disabled_accounts_but_allows_super_admins(): void
    {
        Livewire::test(ManageCombinedOrders::class)->assertForbidden();
        $user = User::factory()->create(['merchant_id' => $this->merchant->id, 'status' => false]);
        $user->givePermissionTo(Permissions::COMBINED_ORDERS_VIEW);
        Livewire::actingAs($user)->test(ManageCombinedOrders::class)->assertForbidden();

        Filament::setCurrentPanel('admin');
        $admin = User::factory()->create(['merchant_id' => null, 'is_super_admin' => true, 'status' => true]);
        Livewire::actingAs($admin)->test(ManageCombinedOrders::class)->assertOk();
    }

    public function test_application_form_has_no_combined_switch_or_webhook_version_setting(): void
    {
        $user = User::factory()->create(['merchant_id' => $this->merchant->id, 'status' => true]);
        $user->givePermissionTo(Permissions::APPLICATIONS_MANAGE);
        Livewire::actingAs($user)->test(EditApplication::class, ['record' => $this->application->id])
            ->assertFormFieldDoesNotExist('is_combine_payment_enabled')
            ->assertFormFieldDoesNotExist('webhook_version')
            ->fillForm(['name' => 'Updated application'])
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame('Updated application', $this->application->fresh()->name);
        $this->assertArrayNotHasKey('webhook_version', $this->application->fresh()->getAttributes());
    }

    #[DataProvider('combinedAdministrators')]
    public function test_payment_group_form_saves_combined_settings_without_changing_the_application(bool $isSuperAdmin): void
    {
        $this->group->update(['is_combine_payment_enabled' => false, 'max_combined_amount' => null]);
        $user = $this->combinedAdministrator($isSuperAdmin);

        Livewire::actingAs($user)->test(EditPaymentGroup::class, ['record' => $this->group->id])
            ->assertFormFieldEnabled('is_combine_payment_enabled')
            ->fillForm(['is_combine_payment_enabled' => true, 'max_combined_amount' => '5000.25'])
            ->call('save')->assertHasNoFormErrors();

        $this->assertTrue($this->group->fresh()->is_combine_payment_enabled);
        $this->assertSame('5000.25', $this->group->fresh()->max_combined_amount);
        $this->assertArrayNotHasKey('webhook_version', $this->application->fresh()->getAttributes());
    }

    #[DataProvider('combinedAdministrators')]
    public function test_new_payment_group_persists_the_combined_switch_and_maximum(bool $isSuperAdmin): void
    {
        $user = $this->combinedAdministrator($isSuperAdmin);

        Livewire::actingAs($user)->test(CreatePaymentGroup::class)->fillForm([
            'merchant_id' => $this->merchant->id,
            'group_name' => 'Combined limit', 'group_key' => 'combined-limit',
            'is_combine_payment_enabled' => true, 'max_combined_amount' => '8000.00',
        ])->assertFormFieldEnabled('is_combine_payment_enabled')
            ->call('create')->assertHasNoFormErrors();

        $group = PaymentGroup::query()->where('group_key', 'combined-limit')->sole();
        $this->assertTrue($group->is_combine_payment_enabled);
        $this->assertSame('8000.00', $group->max_combined_amount);
        $this->assertSame($this->merchant->id, $group->merchant_id);
    }

    #[DataProvider('invalidMaximums')]
    public function test_enabled_combined_payments_require_a_valid_maximum(?string $maximum, string $rule): void
    {
        $this->group->update(['is_combine_payment_enabled' => false]);
        $user = $this->combinedAdministrator(true);

        Livewire::actingAs($user)->test(EditPaymentGroup::class, ['record' => $this->group->id])
            ->fillForm(['is_combine_payment_enabled' => true, 'max_combined_amount' => $maximum])
            ->call('save')->assertHasFormErrors(['max_combined_amount' => $rule]);

        $this->assertFalse($this->group->fresh()->is_combine_payment_enabled);
    }

    /** @return array<string, array{?string, string}> */
    public static function invalidMaximums(): array
    {
        return [
            'missing' => [null, 'required'], 'zero' => ['0', 'min'], 'negative' => ['-1', 'min'],
            'fraction precision' => ['4000.001', 'decimal'], 'non numeric' => ['invalid', 'numeric'],
            'storage overflow' => ['10000000000000', 'max'],
        ];
    }

    #[DataProvider('enabledSwitchValues')]
    public function test_group_creation_service_requires_a_maximum_for_all_enabled_switch_representations(bool|int|string $enabled): void
    {
        $user = $this->combinedAdministrator(true);

        try {
            app(PaymentGroupMethodService::class)->createGroup($user, [
                'merchant_id' => $this->merchant->id, 'group_key' => 'missing-limit',
                'group_name' => 'Missing maximum', 'is_combine_payment_enabled' => $enabled,
            ], []);
            $this->fail('Enabling combined payments without a maximum must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('max_combined_amount', $exception->errors());
        }

        $this->assertDatabaseMissing('payment_groups', ['group_key' => 'missing-limit']);
    }

    /** @return array<string, array{bool|int|string}> */
    public static function enabledSwitchValues(): array
    {
        return ['boolean' => [true], 'integer' => [1], 'string' => ['1']];
    }

    public function test_merchant_cannot_enable_combined_payments_by_forging_the_disabled_create_field(): void
    {
        $user = User::factory()->create(['merchant_id' => $this->merchant->id, 'status' => true]);
        $user->givePermissionTo(Permissions::PAYMENT_GROUPS_MANAGE);

        Livewire::actingAs($user)->test(CreatePaymentGroup::class)
            ->assertFormFieldDisabled('is_combine_payment_enabled')
            ->fillForm(['group_name' => 'Forbidden combined group', 'group_key' => 'forbidden-combined'])
            ->set('data.is_combine_payment_enabled', true)
            ->set('data.max_combined_amount', '5000.00')
            ->call('create')->assertForbidden();

        $this->assertDatabaseMissing('payment_groups', ['group_key' => 'forbidden-combined']);
    }

    public function test_merchant_cannot_enable_combined_payments_by_forging_the_disabled_edit_field(): void
    {
        $this->group->update(['is_combine_payment_enabled' => false, 'max_combined_amount' => null]);
        $user = User::factory()->create(['merchant_id' => $this->merchant->id, 'status' => true]);
        $user->givePermissionTo(Permissions::PAYMENT_GROUPS_MANAGE);

        Livewire::actingAs($user)->test(EditPaymentGroup::class, ['record' => $this->group->id])
            ->assertFormFieldDisabled('is_combine_payment_enabled')
            ->fillForm(['group_name' => 'Forbidden group update'])
            ->set('data.is_combine_payment_enabled', true)
            ->set('data.max_combined_amount', '5000.00')
            ->call('save')->assertForbidden();

        $this->assertFalse($this->group->fresh()->is_combine_payment_enabled);
        $this->assertNull($this->group->fresh()->max_combined_amount);
        $this->assertSame('Combined payments', $this->group->fresh()->group_name);
    }

    #[DataProvider('enabledSwitchValues')]
    public function test_group_creation_service_rejects_merchant_enablement(bool|int|string $enabled): void
    {
        $user = User::factory()->create(['merchant_id' => $this->merchant->id, 'status' => true]);
        $user->givePermissionTo(Permissions::PAYMENT_GROUPS_MANAGE);

        try {
            app(PaymentGroupMethodService::class)->createGroup($user, [
                'merchant_id' => $this->merchant->id, 'group_key' => 'forbidden-service-combined',
                'group_name' => 'Forbidden combined group', 'is_combine_payment_enabled' => $enabled,
                'max_combined_amount' => '5000.00',
            ], []);
            $this->fail('Merchant accounts must not enable combined payments.');
        } catch (AuthorizationException $exception) {
            $this->assertSame(__('combined.enable_restricted'), $exception->getMessage());
        }

        $this->assertDatabaseMissing('payment_groups', ['group_key' => 'forbidden-service-combined']);
    }

    public function test_merchant_can_preserve_or_disable_existing_combined_payments_but_cannot_reenable_them(): void
    {
        $user = User::factory()->create(['merchant_id' => $this->merchant->id, 'status' => true]);
        $user->givePermissionTo(Permissions::PAYMENT_GROUPS_MANAGE);
        $page = Livewire::actingAs($user)->test(EditPaymentGroup::class, ['record' => $this->group->id])
            ->fillForm(['group_name' => 'Updated combined group'])
            ->call('save')->assertHasNoFormErrors();
        $this->assertTrue($this->group->fresh()->is_combine_payment_enabled);
        $this->assertSame('10000.00', $this->group->fresh()->max_combined_amount);

        $page->fillForm(['is_combine_payment_enabled' => false])
            ->call('save')->assertHasNoFormErrors();
        $this->assertFalse($this->group->fresh()->is_combine_payment_enabled);

        $page->assertFormFieldDisabled('is_combine_payment_enabled')
            ->set('data.is_combine_payment_enabled', true)
            ->call('save')->assertForbidden();
        $this->assertFalse($this->group->fresh()->is_combine_payment_enabled);
    }

    public function test_previous_owner_cannot_enable_combined_payments_after_the_merchant_is_transferred(): void
    {
        $this->group->update(['is_combine_payment_enabled' => false]);
        $owner = $this->combinedAdministrator(false);
        $page = Livewire::actingAs($owner)->test(EditPaymentGroup::class, ['record' => $this->group->id])
            ->fillForm(['is_combine_payment_enabled' => true]);
        $this->merchant->update(['owner_id' => null]);

        $page->call('save')->assertForbidden();

        $this->assertFalse($this->group->fresh()->is_combine_payment_enabled);
    }

    public function test_merchant_cannot_restore_combined_payments_from_a_form_opened_before_it_was_disabled(): void
    {
        $user = User::factory()->create(['merchant_id' => $this->merchant->id, 'status' => true]);
        $user->givePermissionTo(Permissions::PAYMENT_GROUPS_MANAGE);
        $page = Livewire::actingAs($user)->test(EditPaymentGroup::class, ['record' => $this->group->id])
            ->fillForm(['group_name' => 'Stale form update']);
        $this->group->update(['is_combine_payment_enabled' => false]);

        $page->call('save')->assertForbidden();

        $this->assertFalse($this->group->fresh()->is_combine_payment_enabled);
        $this->assertSame('Combined payments', $this->group->fresh()->group_name);
    }

    #[DataProvider('combinedEnablementActors')]
    public function test_combined_enablement_requires_an_active_super_admin_or_the_current_direct_manager(string $kind, bool $allowed): void
    {
        $actor = $kind === 'guest' ? null : User::factory()->create([
            'merchant_id' => in_array($kind, ['merchant', 'merchant_as_owner'], true) ? $this->merchant->id : null,
            'is_super_admin' => in_array($kind, ['super', 'disabled_super'], true),
            'status' => ! in_array($kind, ['disabled_super', 'disabled_owner'], true),
        ]);
        if ($actor !== null && $kind !== 'owner_without_permission') {
            $actor->givePermissionTo(Permissions::PAYMENT_GROUPS_MANAGE);
        }
        if (in_array($kind, ['owner', 'disabled_owner', 'owner_without_permission', 'merchant_as_owner'], true)) {
            $this->merchant->update(['owner_id' => $actor->id]);
        }

        $this->assertSame($allowed, PaymentGroupMethodService::canEnableCombinedPayments($actor, $this->merchant->fresh()));
    }

    /** @return array<string, array{string, bool}> */
    public static function combinedEnablementActors(): array
    {
        return [
            'super administrator' => ['super', true],
            'direct manager' => ['owner', true],
            'unrelated manager' => ['other_manager', false],
            'merchant operator with group permission' => ['merchant', false],
            'merchant account cannot gain the platform role from ownership' => ['merchant_as_owner', false],
            'disabled super administrator' => ['disabled_super', false],
            'disabled direct manager' => ['disabled_owner', false],
            'direct manager without group permission' => ['owner_without_permission', false],
            'guest' => ['guest', false],
        ];
    }

    /** @return array<string, array{bool}> */
    public static function combinedAdministrators(): array
    {
        return ['super administrator' => [true], 'direct merchant administrator' => [false]];
    }

    private function combinedAdministrator(bool $isSuperAdmin): User
    {
        Filament::setCurrentPanel('admin');
        $user = User::factory()->create(['merchant_id' => null, 'is_super_admin' => $isSuperAdmin, 'status' => true]);
        $user->givePermissionTo(Permissions::PAYMENT_GROUPS_MANAGE);
        if (! $isSuperAdmin) {
            $this->merchant->update(['owner_id' => $user->id]);
        }

        return $user;
    }
}
