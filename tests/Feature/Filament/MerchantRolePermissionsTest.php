<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\MerchantRolePermissions;
use App\Filament\Resources\AdminResource\Pages\CreateAdmin;
use App\Filament\Resources\SystemConfigResource;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Models\Merchant;
use App\Models\SystemConfig;
use App\Models\User;
use App\Services\MerchantRoleProvisioningService;
use App\Services\PlatformRoleProvisioningService;
use App\Support\Permissions;
use Database\Seeders\PermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class MerchantRolePermissionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        Filament::setCurrentPanel('admin');
        $this->actingAs(User::factory()->create(['is_super_admin' => true, 'merchant_id' => null, 'status' => true]));
    }

    public function test_creating_a_platform_merchant_manager_restores_missing_web_permissions_for_the_shared_role(): void
    {
        $platformRole = Role::query()->whereNull('merchant_id')
            ->where('name', PlatformRoleProvisioningService::ROLE_MERCHANT_MANAGER)
            ->where('guard_name', 'web')->sole();
        $existingManager = User::factory()->create(['merchant_id' => null, 'is_super_admin' => false]);
        $existingManager->assignRole($platformRole);
        Permission::create(['name' => Permissions::CRYPTO_FINANCE_VIEW, 'guard_name' => 'observer']);
        Permission::query()->where('name', Permissions::CRYPTO_FINANCE_VIEW)->where('guard_name', 'web')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->assertFalse($existingManager->can(Permissions::CRYPTO_FINANCE_VIEW));

        Livewire::test(CreateAdmin::class)
            ->fillForm(['name' => 'Merchant Manager', 'account' => 'merchant-manager', 'password' => 'manager-password'])
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertRedirect();

        $manager = User::where('email', User::emailForAccount('merchant-manager'))->sole();
        $this->assertTrue($manager->isMerchantManager());
        $this->assertSame([$platformRole->id], $manager->roles->modelKeys());
        $this->assertEqualsCanonicalizing(Permissions::platformMerchantManager(), $manager->getAllPermissions()->pluck('name')->all());
        $this->assertTrue($manager->can(Permissions::CRYPTO_FINANCE_VIEW));
        $this->assertFalse($manager->can(Permissions::SYSTEM_CONFIGS_MANAGE));
        $this->assertTrue($existingManager->fresh()->can(Permissions::CRYPTO_FINANCE_VIEW));
        $this->assertDatabaseHas('permissions', ['name' => Permissions::CRYPTO_FINANCE_VIEW, 'guard_name' => 'observer']);
    }

    #[TestWith(['admin panel'])]
    #[TestWith(['artisan'])]
    public function test_creating_a_merchant_manager_rolls_back_the_account_if_role_provisioning_fails(string $entryPoint): void
    {
        $failure = new RuntimeException('Role provisioning failed.');
        $this->mock(PlatformRoleProvisioningService::class)
            ->shouldReceive('provisionMerchantManagerRole')->once()->andThrow($failure);
        $account = 'manager-to-retry';
        $this->expectExceptionObject($failure);

        try {
            if ($entryPoint === 'artisan') {
                $this->artisan('make:merchant-manager', [
                    '--name' => 'Merchant Manager',
                    '--account' => $account,
                    '--password' => 'manager-password',
                ])->run();
            } else {
                Livewire::test(CreateAdmin::class)
                    ->fillForm(['name' => 'Merchant Manager', 'account' => $account, 'password' => 'manager-password'])
                    ->call('create');
            }
        } finally {
            $this->assertDatabaseMissing('users', ['email' => User::emailForAccount($account)]);
        }
    }

    public function test_save_syncs_existing_and_future_merchants_and_preserves_user_assignments(): void
    {
        $first = $this->merchant('First');
        $second = $this->merchant('Second');
        $second->update(['status' => false]); // 停用商户也必须同步。
        $firstRole = $this->role($first, '订单管理员');
        $firstRole->syncPermissions([Permissions::ORDERS_VIEW, Permissions::ORDERS_SHIP]);
        $user = User::factory()->create(['merchant_id' => $first->id]);
        $user->assignRole($firstRole);
        $user->givePermissionTo(Permissions::TELEGRAM_MANAGE);

        $custom = Role::create(['name' => 'Custom support', 'merchant_id' => $first->id, 'guard_name' => 'web']);
        $custom->givePermissionTo(Permissions::FINANCE_VIEW);
        $user->assignRole($custom);
        $platformRole = app(PlatformRoleProvisioningService::class)->provisionMerchantManagerRole();
        $platformPermissions = $platformRole->permissions->pluck('name')->sort()->values()->all();
        $this->role($second, '物流管理员')->delete(); // 同步同时补齐缺失的默认角色。

        // 先加载旧权限，验证保存后读取能获得新的权限集。
        $this->assertFalse($user->can(Permissions::CHECKOUT_LINKS_MANAGE));
        $this->assertTrue($user->can(Permissions::ORDERS_SHIP));
        $data = $this->templateData();
        $data['order_admin'] = [Permissions::ORDERS_VIEW, Permissions::CHECKOUT_LINKS_MANAGE, Permissions::MERCHANT_DOMAINS_MANAGE];
        $data['logistics_admin'] = [];

        Livewire::test(MerchantRolePermissions::class)
            ->assertOk()
            ->fillForm($data)
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified();

        foreach ([$first, $second, $this->merchant('Created after save')] as $merchant) {
            $this->assertEqualsCanonicalizing($data['order_admin'], $this->role($merchant, '订单管理员')->permissions->pluck('name')->all());
            $this->assertCount(0, $this->role($merchant, '物流管理员')->permissions);
        }

        $freshUser = $user->fresh();
        $this->assertTrue($freshUser->can(Permissions::CHECKOUT_LINKS_MANAGE));
        $this->assertTrue($freshUser->can(Permissions::MERCHANT_DOMAINS_MANAGE));
        $this->assertFalse($freshUser->can(Permissions::ORDERS_SHIP));
        $this->assertTrue($freshUser->can(Permissions::TELEGRAM_MANAGE));
        $this->assertTrue($freshUser->can(Permissions::FINANCE_VIEW));
        $this->assertEqualsCanonicalizing([$firstRole->id, $custom->id], $freshUser->roles->modelKeys());
        $this->assertSame($platformPermissions, $platformRole->fresh()->permissions->pluck('name')->sort()->values()->all());

        // 重新进入页面仍是保存值；重复同步不会重复建角色。
        // 数量取自内置角色定义本身（商户管理员/订单管理员/物流管理员/
        // 网站应用管理员/财务管理员/支付通道管理员/客服订单查看），
        // 写死数字的话以后再加角色这里就会假失败。
        Livewire::test(MerchantRolePermissions::class)->assertFormSet($data)->call('save')->assertHasNoFormErrors();
        $this->assertSame(
            count(app(MerchantRoleProvisioningService::class)->definitions()),
            Role::where('merchant_id', $second->id)->count()
        );
    }

    public function test_template_sync_removes_only_revoked_grants_and_skips_unchanged_grants_on_repeat_save(): void
    {
        $merchants = [$this->merchant('First'), $this->merchant('Second')];
        $service = app(MerchantRoleProvisioningService::class);
        $templates = $this->templateData();
        $templates['order_admin'] = [Permissions::ORDERS_VIEW, Permissions::ORDERS_SHIP];
        $service->saveAndSync($templates);
        $grantCount = DB::table('role_has_permissions')->count();

        $pivotWrites = [];
        DB::listen(static function (QueryExecuted $query) use (&$pivotWrites): void {
            if (preg_match('/^\s*(insert|update|delete|replace)\b.*\brole_has_permissions\b/is', $query->sql, $matches)) {
                $pivotWrites[] = strtolower($matches[1]);
            }
        });

        $templates['order_admin'] = [Permissions::ORDERS_VIEW];
        $service->saveAndSync($templates);

        $this->assertSame(['delete'], array_values(array_unique($pivotWrites)));
        $this->assertSame($grantCount - count($merchants), DB::table('role_has_permissions')->count());
        foreach ($merchants as $merchant) {
            $this->assertSame([Permissions::ORDERS_VIEW], $this->role($merchant, '订单管理员')->permissions->pluck('name')->all());
        }

        $pivotWrites = [];
        $service->saveAndSync($templates);
        $this->assertSame([], $pivotWrites);
    }

    public function test_read_only_permissions_can_be_assigned_without_management_and_registered_on_save(): void
    {
        $merchant = $this->merchant('Read-only merchant');
        $permissions = [
            Permissions::COMBINED_ORDERS_VIEW,
            Permissions::CHECKOUT_LINKS_VIEW,
            Permissions::MERCHANT_DOMAINS_VIEW,
            Permissions::REPLACE_KEYWORDS_VIEW,
        ];
        Permission::query()->whereIn('name', $permissions)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $data = $this->templateData();
        $data['order_admin'] = $permissions;

        foreach (['zh_CN', 'en'] as $locale) {
            app()->setLocale($locale);
            $page = Livewire::test(MerchantRolePermissions::class)->assertOk();
            foreach ($permissions as $permission) {
                $label = __('admin.role_permissions.permissions.'.str_replace('.', '_', $permission));
                $this->assertNotSame('admin.role_permissions.permissions.'.str_replace('.', '_', $permission), $label);
                $page->assertSee($label);
            }
        }
        $page->fillForm($data)->call('save')->assertHasNoFormErrors()->assertNotified();

        foreach ([$merchant, $this->merchant('After read-only template')] as $record) {
            $user = User::factory()->create(['merchant_id' => $record->id]);
            $user->assignRole($this->role($record, '订单管理员'));
            foreach ($permissions as $permission) {
                $this->assertTrue($user->can($permission));
            }
            foreach ([Permissions::CHECKOUT_LINKS_MANAGE, Permissions::MERCHANT_DOMAINS_MANAGE, Permissions::REPLACE_KEYWORDS_MANAGE, Permissions::ORDERS_VIEW] as $permission) {
                $this->assertFalse($user->can($permission));
            }
        }
    }

    #[TestWith([Permissions::CRYPTO_WALLET_IMPORT, 'Import public wallet configuration', '导入钱包公开配置'])]
    #[TestWith([Permissions::CRYPTO_WALLET_PAIR, 'Pair read-only wallet devices', '配对只读钱包设备'])]
    #[TestWith([Permissions::CRYPTO_WALLET_EXPORT, 'Export wallet address lists', '导出钱包地址清单'])]
    #[TestWith([Permissions::CRYPTO_WALLET_SWEEP_CHECK, 'Check BTC and LTC manual sweep evidence', '核对 BTC 和 LTC 手动归集凭证'])]
    #[TestWith([Permissions::CRYPTO_WALLET_EVM_SWEEP_CHECK, 'Check ETH and ERC20 manual sweep evidence', '核对 ETH 和 ERC20 手动归集凭证'])]
    #[TestWith([Permissions::CRYPTO_WALLET_TRON_SWEEP_CHECK, 'Check USDT-TRC20 manual sweep evidence', '核对 USDT-TRC20 手动归集凭证'])]
    public function test_wallet_permissions_require_an_explicit_role_grant_and_reseeding_preserves_revocation(string $permission, string $english, string $chinese): void
    {
        $merchant = $this->merchant('Existing merchant');
        $operator = User::factory()->create(['merchant_id' => $merchant->id, 'is_super_admin' => false, 'status' => true]);
        $operator->assignRole($this->role($merchant, MerchantRoleProvisioningService::PAYMENT_CHANNEL_ADMIN_LABEL));
        $this->assertDatabaseHas('permissions', ['name' => $permission, 'guard_name' => 'web']);
        $this->assertTrue(auth()->user()->can($permission));
        $this->assertTrue($operator->can(Permissions::PAYMENT_METHODS_MANAGE));
        $this->assertFalse($operator->can($permission));
        $this->assertFalse(Role::query()->whereHas('permissions', fn ($query) => $query->where('name', $permission))->exists());

        $original = $this->templateData();
        $selected = $original;
        $selected['payment_channel_admin'][] = $permission;
        app()->setLocale('en');
        Livewire::test(MerchantRolePermissions::class)->assertSee($english);
        app()->setLocale('zh_CN');
        $page = Livewire::test(MerchantRolePermissions::class)->assertSee($chinese);
        $page->fillForm($selected)->call('save')->assertHasNoFormErrors()->assertNotified();
        $this->seed(PermissionSeeder::class);

        $future = $this->merchant('Future merchant');
        $this->assertTrue($operator->fresh()->can($permission));
        $this->assertTrue($this->role($future, MerchantRoleProvisioningService::PAYMENT_CHANNEL_ADMIN_LABEL)->hasPermissionTo($permission));
        $this->assertFalse($this->role($future, MerchantRoleProvisioningService::MERCHANT_ADMIN_LABEL)->hasPermissionTo($permission));
        $this->assertFalse(app(PlatformRoleProvisioningService::class)->provisionMerchantManagerRole()->hasPermissionTo($permission));

        $page->fillForm($original)->call('save')->assertHasNoFormErrors()->assertNotified();
        $this->seed(PermissionSeeder::class);
        $this->assertFalse($operator->fresh()->can($permission));
        $this->assertTrue($operator->fresh()->can(Permissions::PAYMENT_METHODS_MANAGE));
        $this->assertFalse($this->role($future, MerchantRoleProvisioningService::PAYMENT_CHANNEL_ADMIN_LABEL)->hasPermissionTo($permission));
    }

    public function test_merchant_payment_confirmation_requires_an_explicit_role_template_grant(): void
    {
        $confirm = Permissions::CRYPTO_PAYMENTS_CONFIRM;
        $merchant = $this->merchant('Existing merchant');
        $this->assertDatabaseHas('permissions', ['name' => $confirm, 'guard_name' => 'web']);
        foreach ($this->templateData() as $permissions) {
            $this->assertNotContains($confirm, $permissions);
        }

        $legacyTemplates = $this->templateData();
        $legacyTemplates['merchant_admin'] = array_values(array_diff(Permissions::merchantScoped(), [$confirm]));
        app(MerchantRoleProvisioningService::class)->saveAndSync($legacyTemplates);
        $this->seed(PermissionSeeder::class);
        $this->assertFalse($this->role($merchant, MerchantRoleProvisioningService::MERCHANT_ADMIN_LABEL)->hasPermissionTo($confirm));

        app()->setLocale('zh_CN');
        $page = Livewire::test(MerchantRolePermissions::class)->assertSee('确认收款')->assertFormSet($legacyTemplates);
        $selected = $legacyTemplates;
        $selected['order_admin'][] = $confirm;
        $page->fillForm($selected)->call('save')->assertHasNoFormErrors()->assertNotified();

        foreach ([$merchant, $this->merchant('Future merchant')] as $record) {
            $role = $this->role($record, '订单管理员');
            $this->assertTrue($role->hasPermissionTo($confirm));
            $this->assertFalse($role->hasPermissionTo(Permissions::CRYPTO_PAYMENTS_RECONCILE));
            $this->assertFalse($this->role($record, MerchantRoleProvisioningService::MERCHANT_ADMIN_LABEL)->hasPermissionTo($confirm));
        }
    }

    public function test_only_enabled_super_admins_in_the_platform_panel_can_access_and_save(): void
    {
        $merchant = $this->merchant('Merchant');
        $manager = User::factory()->create(['merchant_id' => null, 'is_super_admin' => false, 'status' => true]);
        $manager->assignRole(app(PlatformRoleProvisioningService::class)->provisionMerchantManagerRole());
        $merchantAdmin = User::factory()->create(['merchant_id' => $merchant->id, 'status' => true]);
        $merchantAdmin->assignRole($this->role($merchant, '商户管理员'));
        $disabledSuper = User::factory()->create(['is_super_admin' => true, 'status' => false]);

        foreach ([$manager, $merchantAdmin, $disabledSuper] as $user) {
            $this->actingAs($user);
            $this->assertFalse(MerchantRolePermissions::shouldRegisterNavigation());
            Livewire::test(MerchantRolePermissions::class)->assertForbidden();
        }

        $super = User::factory()->create(['is_super_admin' => true, 'status' => true]);
        $this->actingAs($super);
        Filament::setCurrentPanel('merchant');
        Livewire::test(MerchantRolePermissions::class)->assertForbidden();

        Filament::setCurrentPanel('admin');
        $page = Livewire::test(MerchantRolePermissions::class)->assertOk();
        $super->update(['is_super_admin' => false]);
        $this->actingAs($super->fresh());
        $page->call('save')->assertForbidden();
    }

    public function test_platform_permissions_unknown_roles_and_incomplete_templates_are_rejected_without_writes(): void
    {
        $merchant = $this->merchant('Merchant');
        $initial = $this->role($merchant, '订单管理员')->permissions->pluck('name')->all();
        $data = $this->templateData();
        $invalidPermission = $data;
        $invalidPermission['order_admin'][] = Permissions::SYSTEM_CONFIGS_MANAGE;
        $invalidRole = $data + ['super_admin' => [Permissions::MERCHANTS_MANAGE]];
        $incomplete = $data;
        unset($incomplete['finance_admin']);

        foreach ([$invalidPermission, $invalidRole, $incomplete] as $invalid) {
            try {
                app(MerchantRoleProvisioningService::class)->saveAndSync($invalid);
                $this->fail('Invalid role templates must be rejected.');
            } catch (ValidationException) {
                $this->assertEqualsCanonicalizing($initial, $this->role($merchant, '订单管理员')->permissions->pluck('name')->all());
                $this->assertSame($data, $this->templateData());
            }
        }
    }

    public function test_sync_failure_rolls_back_both_templates_and_permissions(): void
    {
        $merchant = $this->merchant('Merchant');
        $original = $this->templateData();
        $next = $original;
        $next['order_admin'] = [];
        $this->role($merchant, '物流管理员')->delete();
        Role::creating(function (Role $role) {
            if ($role->name === '物流管理员') {
                throw new RuntimeException('Simulated sync failure');
            }
        });

        try {
            app(MerchantRoleProvisioningService::class)->saveAndSync($next);
            $this->fail('Sync should fail.');
        } catch (RuntimeException $e) {
            $this->assertSame('Simulated sync failure', $e->getMessage());
        } finally {
            Role::flushEventListeners();
            Role::clearBootedModels();
        }

        $this->assertSame($original, $this->templateData());
        $this->assertEqualsCanonicalizing($original['order_admin'], $this->role($merchant, '订单管理员')->permissions->pluck('name')->all());
    }

    public function test_templates_cannot_be_edited_through_the_generic_system_config_resource(): void
    {
        app(MerchantRoleProvisioningService::class)->saveAndSync($this->templateData());
        $config = SystemConfig::where('config_key', MerchantRoleProvisioningService::TEMPLATE_CONFIG_KEY)->firstOrFail();

        $this->assertFalse(SystemConfigResource::getEloquentQuery()->whereKey($config->id)->exists());
    }

    public function test_user_management_button_is_only_available_to_super_admins(): void
    {
        Livewire::test(ListUsers::class)->assertActionVisible('rolePermissions');

        $manager = User::factory()->create(['merchant_id' => null, 'is_super_admin' => false, 'status' => true]);
        $manager->assignRole(app(PlatformRoleProvisioningService::class)->provisionMerchantManagerRole());
        $this->actingAs($manager);

        Livewire::test(ListUsers::class)->assertActionHidden('rolePermissions');
    }

    public function test_rollout_grants_both_permissions_to_existing_order_admins_but_respects_saved_revocations(): void
    {
        $merchant = $this->merchant('Merchant');
        $role = $this->role($merchant, '订单管理员');
        $role->syncPermissions([Permissions::ORDERS_VIEW, Permissions::TELEGRAM_MANAGE]);

        $this->artisan('permissions:rollout-checkout-links')->assertSuccessful();
        $this->assertTrue($role->fresh()->hasPermissionTo(Permissions::CHECKOUT_LINKS_MANAGE));
        $this->assertTrue($role->fresh()->hasPermissionTo(Permissions::MERCHANT_DOMAINS_MANAGE));
        $this->assertTrue($role->fresh()->hasPermissionTo(Permissions::TELEGRAM_MANAGE));

        $data = $this->templateData();
        $data['order_admin'] = [Permissions::ORDERS_VIEW];
        app(MerchantRoleProvisioningService::class)->saveAndSync($data);
        $this->artisan('permissions:rollout-checkout-links')->assertSuccessful();
        $this->assertFalse($role->fresh()->hasPermissionTo(Permissions::CHECKOUT_LINKS_MANAGE));
        $this->assertFalse($role->fresh()->hasPermissionTo(Permissions::MERCHANT_DOMAINS_MANAGE));
    }

    private function templateData(): array
    {
        return collect(app(MerchantRoleProvisioningService::class)->definitions())
            ->mapWithKeys(fn (array $definition, string $key) => [$key => $definition['permissions']])->all();
    }

    private function merchant(string $name): Merchant
    {
        return Merchant::create([
            'name' => $name,
            'contact_person' => 'Tester',
            'contact_phone' => '123456',
            'contact_email' => 'merchant@example.com',
        ]);
    }

    private function role(Merchant $merchant, string $label): Role
    {
        return Role::where('merchant_id', $merchant->id)->where('name', $label)->where('guard_name', 'web')->firstOrFail();
    }
}
