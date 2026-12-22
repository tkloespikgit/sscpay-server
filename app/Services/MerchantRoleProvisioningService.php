<?php

namespace App\Services;

use App\Models\Merchant;
use App\Models\SystemConfig;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * 新商户入驻时自动建好默认角色（商户管理员/订单管理员/物流管理员/
 * 网站应用管理员/财务管理员/支付通道管理员），商户自己不需要从零开始逐个
 * 勾选权限——可以直接用这几个默认角色，也可以在此基础上再自建/调整。
 *
 * 新商户由 MerchantObserver::created() 开通；超管在「角色权限分配」保存模板时
 * 自动同步存量商户。CLI `merchants:provision-roles` 同样读取已保存模板，
 * firstOrCreate + syncPermissions 保持角色 ID 和用户绑定，可幂等补建。
 */
class MerchantRoleProvisioningService
{
    public const MERCHANT_ADMIN_LABEL = '商户管理员';

    public const FINANCE_ADMIN_LABEL = '财务管理员';

    public const PAYMENT_CHANNEL_ADMIN_LABEL = '支付通道管理员';

    public const TEMPLATE_CONFIG_KEY = 'permissions.merchant_role_templates';

    /**
     * 从同一行配置读取并锁定模板，使新商户开通、CLI 补建与全量同步不会交错使用旧模板。
     */
    public function provisionDefaultRoles(Merchant $merchant): array
    {
        $this->ensureTemplateConfig();

        return DB::transaction(function () use ($merchant) {
            $config = $this->lockedTemplateConfig();

            return $this->provisionRoles($merchant, $this->definitionsFromConfig($config));
        });
    }

    /** 当前有效的默认角色模板；未配置的角色使用内置权限。 */
    public function definitions(): array
    {
        return $this->definitionsFromConfig(
            SystemConfig::query()->where('config_key', self::TEMPLATE_CONFIG_KEY)->first(),
        );
    }

    /** 仅在首次登记权限的事务内调用，保留存量角色和模板的其他授权及之后的手动撤销。 */
    public function grantInitialCombinedConfirmation(Permission $permission): void
    {
        $this->ensureTemplateConfig();
        $config = $this->lockedTemplateConfig();
        $templates = json_decode($config->config_value ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        if (isset($templates['finance_admin'])
            && in_array(Permissions::COMBINED_ORDERS_VIEW, $templates['finance_admin'], true)
            && ! in_array($permission->name, $templates['finance_admin'], true)) {
            $templates['finance_admin'][] = $permission->name;
            $config->update(['config_value' => json_encode($templates, JSON_THROW_ON_ERROR)]);
        }

        Role::query()->whereNotNull('merchant_id')->where('guard_name', 'web')
            ->where('name', self::FINANCE_ADMIN_LABEL)
            ->whereHas('permissions', fn (Builder $query): Builder => $query->where('name', Permissions::COMBINED_ORDERS_VIEW))
            ->select('id')->chunkById(200, function (Collection $roles) use ($permission): void {
                DB::table(config('permission.table_names.role_has_permissions'))->insert(
                    $roles->map(fn (Role $role): array => ['role_id' => $role->id, 'permission_id' => $permission->id])->all(),
                );
            });
    }

    /**
     * 保存完整模板并在同一事务内同步所有未删除商户（包括停用商户）。
     * 仅更新默认角色的权限，不改角色 ID、用户绑定、自建角色或用户直授权限。
     * 返回同步的商户数。后台调用方必须先校验超级管理员身份。
     */
    public function saveAndSync(array $permissionsByRole): int
    {
        $keys = array_keys($this->builtInDefinitions());
        $rules = ['data' => ['required', 'array:'.implode(',', $keys)]];

        foreach ($keys as $key) {
            $rules["data.{$key}"] = ['present', 'array', 'list'];
            $rules["data.{$key}.*"] = ['string', 'distinct', Rule::in(Permissions::merchantScoped())];
        }

        Validator::make(['data' => $permissionsByRole], $rules)->validate();

        $this->ensureTemplateConfig();

        try {
            return DB::transaction(function () use ($permissionsByRole) {
                $config = $this->lockedTemplateConfig();

                // 新权限在存量环境可能尚未运行 Seeder，保存时一并幂等补齐。
                $permissionIds = Permission::query()->where('guard_name', 'web')
                    ->whereIn('name', Permissions::merchantScoped())->pluck('id', 'name')->all();
                foreach (array_diff(Permissions::merchantScoped(), array_keys($permissionIds)) as $name) {
                    $permissionIds[$name] = Permission::query()->firstOrCreate(['guard_name' => 'web', 'name' => $name])->getKey();
                }

                $config->update(['config_value' => json_encode($permissionsByRole, JSON_THROW_ON_ERROR)]);
                $desiredByLabel = [];
                foreach ($this->definitionsFromConfig($config) as $definition) {
                    $desiredByLabel[$definition['label']] = array_map(fn (string $name): int => $permissionIds[$name], $definition['permissions']);
                }
                $count = 0;

                Merchant::query()->select('id')->chunkById(100, function ($merchants) use ($desiredByLabel, $permissionIds, &$count) {
                    $this->syncMerchantBatch($merchants->modelKeys(), $desiredByLabel, $permissionIds);
                    $count += $merchants->count();
                });

                return $count;
            });
        } finally {
            // 提交后再清一次，防止同步过程中其他请求缓存了旧权限；回滚也不能留下脏缓存。
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }

    /**
     * 模板配置行已加锁。按商户批次核对实际授权，也能修复模板未变但角色缺失或权限偏离的情况。
     *
     * @param  list<int>  $merchantIds
     * @param  array<string, list<int>>  $desiredByLabel
     * @param  array<string, int>  $permissionIds
     */
    private function syncMerchantBatch(array $merchantIds, array $desiredByLabel, array $permissionIds): void
    {
        $roles = Role::query()->whereIntegerInRaw('merchant_id', $merchantIds)->where('guard_name', 'web')
            ->whereIn('name', array_keys($desiredByLabel))->get(['id', 'merchant_id', 'name']);
        $pivotTable = config('permission.table_names.role_has_permissions');
        $currentByRole = DB::table($pivotTable)->whereIntegerInRaw('role_id', $roles->modelKeys())
            ->get(['role_id', 'permission_id'])->groupBy('role_id');
        $rolesByLabel = $roles->groupBy('name');
        $additions = [];
        $removals = [];

        foreach ($desiredByLabel as $label => $desired) {
            $roleIds = $rolesByLabel->get($label, collect())->pluck('id', 'merchant_id')->all();
            foreach (array_diff($merchantIds, array_keys($roleIds)) as $merchantId) {
                $roleIds[$merchantId] = Role::query()->firstOrCreate([
                    'merchant_id' => $merchantId, 'name' => $label, 'guard_name' => 'web',
                ])->getKey();
            }

            foreach ($roleIds as $roleId) {
                $current = $currentByRole->get($roleId, collect())->pluck('permission_id')->all();
                foreach (array_diff($desired, $current) as $permissionId) {
                    $additions[] = ['role_id' => $roleId, 'permission_id' => $permissionId];
                }
                foreach (array_diff($current, $desired) as $permissionId) {
                    $removals[$permissionId][] = $roleId;
                }
            }
        }

        foreach ($removals as $permissionId => $roleIds) {
            DB::table($pivotTable)->where('permission_id', $permissionId)->whereIntegerInRaw('role_id', $roleIds)->delete();
        }
        foreach (array_chunk($additions, 400) as $rows) {
            DB::table($pivotTable)->insert($rows);
        }

        $affected = [];
        foreach ([Permissions::PAYMENT_METHODS_MANAGE, Permissions::CRYPTO_WALLET_PAIR, Permissions::CRYPTO_WALLET_SWEEP_CHECK,
            Permissions::CRYPTO_WALLET_EVM_SWEEP_CHECK, Permissions::CRYPTO_WALLET_TRON_SWEEP_CHECK] as $name) {
            $affected = array_merge($affected, $removals[$permissionIds[$name]] ?? []);
        }
        $this->recheckWalletAccess($merchantIds, $affected);
    }

    /**
     * @param  list<int>  $merchantIds
     * @param  list<int>  $roleIds
     */
    private function recheckWalletAccess(array $merchantIds, array $roleIds): void
    {
        if ($roleIds === [] || ! DB::getSchemaBuilder()->hasTable('crypto_wallet_devices')) {
            return;
        }

        // 角色同步直接修改中间表，需绕开旧权限缓存，保留其他角色和直授仍有效的设备。
        $required = [Permissions::CRYPTO_WALLET_PAIR, Permissions::PAYMENT_METHODS_MANAGE];
        User::query()->whereIntegerInRaw('merchant_id', $merchantIds)
            ->whereHas('roles', fn (Builder $query) => $query->whereKey($roleIds))
            ->whereIn('id', DB::table('crypto_wallet_devices')->select('actor_id')->whereNull('revoked_at'))
            ->with(['roles.permissions', 'permissions'])->lockForUpdate()
            ->chunkById(100, function (Collection $users) use ($required): void {
                foreach ($users as $user) {
                    $permissions = $user->getAllPermissions()->pluck('name')->all();
                    if (array_diff($required, $permissions)) {
                        app(CryptoWalletAccessService::class)->revokeActor($user->id);
                    } else {
                        app(CryptoWalletAccessService::class)->revokeUnauthorizedChannels($user, $permissions);
                    }
                }
            });
    }

    private function ensureTemplateConfig(): void
    {
        SystemConfig::query()->firstOrCreate(
            ['config_key' => self::TEMPLATE_CONFIG_KEY],
            [
                'config_value' => '{}',
                'value_type' => SystemConfig::TYPE_JSON,
                'group' => 'permissions',
                'description' => '商户默认角色权限模板（由角色权限分配页面保存并同步）',
            ],
        );
    }

    private function lockedTemplateConfig(): SystemConfig
    {
        return SystemConfig::query()->where('config_key', self::TEMPLATE_CONFIG_KEY)->lockForUpdate()->firstOrFail();
    }

    private function definitionsFromConfig(?SystemConfig $config): array
    {
        // 刻意直接读数据库，不使用 SystemConfig 的小时缓存，避免保存/回滚期间读到旧模板。
        $overrides = json_decode($config?->config_value ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        $definitions = $this->builtInDefinitions();

        foreach ($definitions as $key => &$definition) {
            if (array_key_exists($key, $overrides)) {
                $definition['permissions'] = array_values(array_intersect($overrides[$key], Permissions::merchantScoped()));
            }
        }

        return $definitions;
    }

    private function builtInDefinitions(): array
    {
        return [
            'merchant_admin' => [
                'label' => self::MERCHANT_ADMIN_LABEL,
                'permissions' => array_values(array_diff(Permissions::merchantScoped(), [
                    ...Permissions::wallet(),
                    Permissions::CRYPTO_PAYMENTS_CONFIRM,
                    Permissions::COMBINED_ORDERS_CONFIRM,
                ])),
            ],
            'order_admin' => [
                'label' => '订单管理员',
                'permissions' => [
                    Permissions::ORDERS_VIEW,
                    Permissions::COMBINED_ORDERS_VIEW,
                    Permissions::ORDERS_CREATE_MANUAL,
                    Permissions::ORDERS_SHIP,
                    Permissions::LOGISTICS_IMPORTS_MANAGE,
                    Permissions::ORDER_EVENTS_VIEW,
                    Permissions::ORDER_DISPUTES_VIEW,
                    Permissions::ORDER_DISPUTES_REPLY,
                    Permissions::CHECKOUT_LINKS_MANAGE,
                    Permissions::MERCHANT_DOMAINS_MANAGE,
                ],
            ],
            'logistics_admin' => [
                'label' => '物流管理员',
                'permissions' => [
                    Permissions::ORDERS_VIEW,
                    Permissions::COMBINED_ORDERS_VIEW,
                    Permissions::ORDERS_SHIP,
                    Permissions::LOGISTICS_IMPORTS_MANAGE,
                ],
            ],
            'application_admin' => [
                'label' => '网站应用管理员',
                'permissions' => [Permissions::APPLICATIONS_MANAGE],
            ],
            'finance_admin' => [
                'label' => self::FINANCE_ADMIN_LABEL,
                'permissions' => [
                    Permissions::FINANCE_VIEW,
                    Permissions::CRYPTO_FINANCE_VIEW,
                    Permissions::CRYPTO_WITHDRAWALS_REQUEST,
                    Permissions::WITHDRAWALS_REQUEST,
                    Permissions::WITHDRAWALS_REVIEW,
                    Permissions::BALANCE_ADJUST,
                    Permissions::ORDERS_VIEW,
                    Permissions::COMBINED_ORDERS_VIEW,
                    Permissions::COMBINED_ORDERS_CONFIRM,
                    Permissions::ORDERS_REFUND,
                    Permissions::ORDERS_CHARGEBACK,
                    Permissions::ORDER_DISPUTES_VIEW,
                    Permissions::ORDER_DISPUTES_OPEN,
                    Permissions::ORDER_DISPUTES_CLOSE,
                ],
            ],
            'payment_channel_admin' => [
                'label' => self::PAYMENT_CHANNEL_ADMIN_LABEL,
                'permissions' => [Permissions::PAYMENT_METHODS_MANAGE, Permissions::PAYMENT_GROUPS_MANAGE],
            ],
            // 客服角色：只给"客服订单查询"这一个权限。
            // 刻意不含 ORDERS_VIEW —— 否则会连带放行完整订单列表和订单详情页
            // （那里能看到结算金额、商户名、物流等客服不需要也不该看到的信息）。
            'customer_service' => [
                'label' => '客服订单查看',
                'permissions' => [Permissions::CUSTOMER_SERVICE_ORDERS_VIEW],
            ],
        ];
    }

    /**
     * @return array<string, Role> 角色标识 => Role 实例，方便调用方
     *                             （比如商户注册流程）直接把首个管理员用户
     *                             assignRole() 到"商户管理员"上。
     */
    private function provisionRoles(Merchant $merchant, array $definitions): array
    {
        $roles = [];
        $refreshed = [];

        foreach ($definitions as $key => $definition) {
            $role = Role::query()->firstOrCreate([
                'merchant_id' => $merchant->id,
                'name' => $definition['label'],
                'guard_name' => 'web',
            ]);

            $role->syncPermissions($definition['permissions']);
            if (! $role->wasRecentlyCreated) {
                $refreshed[] = $role->id;
            }

            $roles[$key] = $role;
        }

        $this->recheckWalletAccess([$merchant->id], $refreshed);

        return $roles;
    }

    /**
     * 查出某商户的"商户管理员"角色。要求 provisionDefaultRoles() 已经跑过
     * （MerchantObserver::created() 在商户建好时同步触发），否则返回 null。
     */
    public function merchantAdminRole(Merchant $merchant): ?Role
    {
        return Role::query()->where([
            'merchant_id' => $merchant->id,
            'name' => self::MERCHANT_ADMIN_LABEL,
            'guard_name' => 'web',
        ])->first();
    }
}
