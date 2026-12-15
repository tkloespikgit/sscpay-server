<?php

namespace Database\Seeders;

use App\Services\MerchantRoleProvisioningService;
use App\Services\PlatformRoleProvisioningService;
use App\Support\Permissions;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

class PermissionSeeder extends Seeder
{
    use WithoutModelEvents;

    public function run(): void
    {
        DB::transaction(function (): void {
            foreach (Permissions::all() as $permissionName) {
                $permission = Permission::query()->firstOrCreate([
                    'name' => $permissionName,
                    'guard_name' => 'web',
                ]);
                if ($permissionName === Permissions::COMBINED_ORDERS_CONFIRM && $permission->wasRecentlyCreated) {
                    app(MerchantRoleProvisioningService::class)->grantInitialCombinedConfirmation($permission);
                }
            }
        });

        // Seeder 禁用了模型事件，需要显式清除旧的权限目录缓存。
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        // 平台级"商户级管理员"角色也在这里种好，必须晚于上面的权限记录创建。
        app(PlatformRoleProvisioningService::class)->provisionMerchantManagerRole();
    }
}
