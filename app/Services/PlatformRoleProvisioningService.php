<?php

namespace App\Services;

use App\Exceptions\BalanceOperationException;
use App\Filament\Support\FinanceSecurity;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * 平台级角色（roles.merchant_id = NULL）的配置。目前只有"商户级管理员"一个角色，
 * 全平台共享同一条 Role 记录（不像商户角色那样每个商户各建一份）——因为商户级管理员
 * 靠 users.merchant_id 为 NULL + merchants.owner_id 做范围限定，权限集本身对所有
 * 商户级管理员都是一样的，不需要按商户拆分。
 *
 * 触发时机见 PermissionSeeder::run()（部署时幂等跑一遍），以及 CreateUser/EditUser
 * 把某个账号勾选为"商户级管理员"时调 provisionMerchantManagerRole() 拿到具体的
 * Role 实例去 assignRole()/syncRoles()（不用角色名字符串，避免和商户自建的
 * 同名角色混淆——roles 表的唯一约束是 (merchant_id, name, guard_name)）。
 */
class PlatformRoleProvisioningService
{
    public const ROLE_MERCHANT_MANAGER = '商户级管理员';

    /** 在账号编辑事务中，完成角色同步后检查设备授权，避免重新启用账号时恢复历史设备。 */
    public function invalidateWalletAccessAfterEdit(User $account): void
    {
        if (! DB::getSchemaBuilder()->hasTable('crypto_wallet_devices')) {
            return;
        }

        $actor = User::query()->lockForUpdate()->findOrFail($account->id);
        if (! $actor->status || $account->wasChanged(['merchant_id', 'is_super_admin'])
            || ! $actor->can(Permissions::PAYMENT_METHODS_MANAGE) || ! $actor->can(Permissions::CRYPTO_WALLET_PAIR)) {
            app(CryptoWalletAccessService::class)->revokeActor($actor->id);
        } elseif ($actor->isPlatformStaff()) {
            app(CryptoWalletAccessService::class)->revokeUnauthorizedChannels($actor);
        }
    }

    /** @param array{permissions: list<string>, mfa_code: string} $data */
    public function syncWalletPermissions(User $actor, User $manager, #[SensitiveParameter] array $data): void
    {
        DB::transaction(function () use ($actor, $manager, $data): void {
            $operator = User::query()->lockForUpdate()->findOrFail($actor->id);
            $account = User::query()->lockForUpdate()->findOrFail($manager->id);
            if (! $operator->is_super_admin || ! $operator->status || ! $account->isMerchantManager()) {
                throw new AuthorizationException;
            }

            Validator::make($data, [
                'permissions' => ['present', 'array', 'list'],
                'permissions.*' => ['string', 'distinct:strict', Rule::in(Permissions::wallet())],
                'mfa_code' => ['required', 'string', 'digits:6'],
            ])->validate();
            try {
                FinanceSecurity::assertVerified($operator, $data['mfa_code']);
            } catch (BalanceOperationException $exception) {
                throw ValidationException::withMessages(['mfa_code' => $exception->getMessage()]);
            }

            $current = $account->permissions()->whereIn('name', Permissions::wallet())->pluck('name')->all();
            $removed = array_diff($current, $data['permissions']);
            foreach ($removed as $name) {
                $account->revokePermissionTo($name);
            }
            if ($added = array_diff($data['permissions'], $current)) {
                $account->givePermissionTo($added);
            }
            if (in_array(Permissions::CRYPTO_WALLET_PAIR, $removed, true)) {
                app(CryptoWalletAccessService::class)->revokeActor($account->id);
            } elseif (array_intersect($removed, [
                Permissions::CRYPTO_WALLET_SWEEP_CHECK, Permissions::CRYPTO_WALLET_EVM_SWEEP_CHECK, Permissions::CRYPTO_WALLET_TRON_SWEEP_CHECK,
            ])) {
                app(CryptoWalletAccessService::class)->revokeUnauthorizedChannels($account->refresh());
            }
        });
    }

    public function provisionMerchantManagerRole(): Role
    {
        return DB::transaction(function (): Role {
            $role = Role::query()->lockForUpdate()->firstOrCreate([
                'merchant_id' => null,
                'name' => self::ROLE_MERCHANT_MANAGER,
                'guard_name' => 'web',
            ]);

            $names = Permissions::platformMerchantManager();
            $permissions = Permission::query()->where('guard_name', 'web')->whereIn('name', $names)->get();

            foreach (array_diff($names, $permissions->pluck('name')->all()) as $name) {
                $permissions->push(Permission::query()->lockForUpdate()->firstOrCreate([
                    'name' => $name,
                    'guard_name' => 'web',
                ]));
            }

            $role->syncPermissions($permissions);
            DB::afterCommit(fn () => app(PermissionRegistrar::class)->forgetCachedPermissions());

            return $role;
        });
    }
}
