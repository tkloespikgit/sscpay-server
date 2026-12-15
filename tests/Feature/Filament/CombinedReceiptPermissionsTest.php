<?php

namespace Tests\Feature\Filament;

use App\Models\Merchant;
use App\Services\MerchantRoleProvisioningService;
use App\Support\Permissions;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CombinedReceiptPermissionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_the_merchant_finance_role_receives_the_new_permission_by_default(): void
    {
        $this->seed(PermissionSeeder::class);
        $merchant = Merchant::create(['name' => 'New merchant']);

        $roles = Role::query()->permission(Permissions::COMBINED_ORDERS_CONFIRM)->get();

        $this->assertCount(1, $roles);
        $this->assertSame($merchant->id, $roles->sole()->merchant_id);
        $this->assertSame('财务管理员', $roles->sole()->name);
        $this->assertTrue($roles->sole()->hasPermissionTo(Permissions::COMBINED_ORDERS_VIEW));
    }

    public function test_deployment_adds_only_the_new_grant_to_existing_finance_roles_and_templates_once(): void
    {
        $this->seed(PermissionSeeder::class);
        $service = app(MerchantRoleProvisioningService::class);
        $templates = collect($service->definitions())->map(fn (array $role): array => $role['permissions'])->all();
        $templates['finance_admin'] = [Permissions::COMBINED_ORDERS_VIEW, Permissions::FINANCE_VIEW];
        $service->saveAndSync($templates);
        $merchant = Merchant::create(['name' => 'Existing merchant']);
        $finance = $this->financeRole($merchant);
        $finance->givePermissionTo(Permissions::ORDERS_VIEW);
        $restricted = $this->financeRole(Merchant::create(['name' => 'Restricted merchant']));
        $restricted->revokePermissionTo(Permissions::COMBINED_ORDERS_VIEW);
        $confirm = Permissions::COMBINED_ORDERS_CONFIRM;
        Permission::query()->where('name', $confirm)->where('guard_name', 'web')->delete();

        $this->seed(PermissionSeeder::class);

        $this->assertEqualsCanonicalizing([...$templates['finance_admin'], Permissions::ORDERS_VIEW, $confirm],
            $finance->fresh()->permissions->pluck('name')->all());
        $this->assertFalse($restricted->fresh()->hasPermissionTo($confirm));
        $this->assertTrue($this->financeRole(Merchant::create(['name' => 'Later merchant']))->hasPermissionTo($confirm));

        $finance->fresh()->revokePermissionTo($confirm);
        $this->seed(PermissionSeeder::class);
        $this->assertFalse($finance->fresh()->hasPermissionTo($confirm));
        $service->saveAndSync($templates);
        $this->seed(PermissionSeeder::class);
        $this->assertSame($templates['finance_admin'], $service->definitions()['finance_admin']['permissions']);
    }

    private function financeRole(Merchant $merchant): Role
    {
        return Role::query()->where('merchant_id', $merchant->id)
            ->where('guard_name', 'web')->where('name', '财务管理员')->sole();
    }
}
