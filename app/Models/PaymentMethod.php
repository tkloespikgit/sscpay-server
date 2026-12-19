<?php

namespace App\Models;

use App\Models\Concerns\BelongsToMerchant;
use App\Models\Scopes\MerchantScope;
use App\Services\CryptoWalletAccessService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PaymentMethod extends Model
{
    use BelongsToMerchant;
    use HasFactory;
    use SoftDeletes;

    public function purchaseOrders(): HasMany
    {
        return $this->hasMany(PurchaseOrder::class);
    }

    /**
     * merchant_id 为 NULL 表示"系统级"支付方式（挂在管理员名下），可通过
     * assignedMerchants() 中间表分配给多个商户使用，见下方 booted()。
     */
    public function isSystemLevel(): bool
    {
        return is_null($this->merchant_id);
    }

    public function canBeManagedBy(User $user): bool
    {
        if ($user->is_super_admin) {
            return true;
        }

        if ($this->merchant_id !== null) {
            return in_array($this->merchant_id, $user->manageableMerchantIds() ?? [], true);
        }

        return $this->owner_id !== null && $this->owner_id === $user->id;
    }

    /**
     * 平台商户级管理员仅能维护自己名下的渠道；普通商户用户仍可使用已授权系统渠道。
     */
    protected static function booted(): void
    {
        static::addGlobalScope(MerchantScope::class, function (Builder $builder) {
            if (! auth()->check() || ! (auth()->user() instanceof User)) {
                return;
            }

            $viewer = auth()->user();
            $merchantIds = $viewer->manageableMerchantIds();

            if ($merchantIds === null) {
                return;
            }

            $builder->where(function (Builder $query) use ($merchantIds, $viewer) {
                $query->whereIn('payment_methods.merchant_id', $merchantIds)
                    ->orWhere(function (Builder $shared) use ($merchantIds, $viewer): void {
                        $shared->whereNull('payment_methods.merchant_id')
                            ->where(function (Builder $access) use ($merchantIds, $viewer): void {
                                $access->where('payment_methods.owner_id', $viewer->id);

                                if (! $viewer->isMerchantManager()) {
                                    $access->orWhereHas('assignedMerchants', fn (Builder $assigned) => $assigned->whereIn('merchants.id', $merchantIds));
                                }
                            });
                    });
            });
        });

        // 用 saving 而不是 creating：编辑页把一条商户自有的支付方式的商户清空、改成
        // 系统级时同样要回填 owner_id，否则商户级管理员保存后（merchant_id 为空、
        // 没分配、owner_id 也为空）三个可见条件全不满足，立刻看不到这条记录。
        // 反过来改成商户自有时 owner_id 清空：归属已经由 merchant_id 决定，
        // 残留的 owner_id 没有意义，还会让后续再改回系统级时归属错人。
        static::saving(function (self $model) {
            if (! $model->isSystemLevel()) {
                $model->owner_id = null;

                return;
            }

            if (empty($model->owner_id) && auth()->check() && auth()->user() instanceof User) {
                $model->owner_id = auth()->id();
            }
        });

        static::updating(function (self $model): void {
            if ($model->isDirty('payment_type')) {
                throw ValidationException::withMessages(['payment_type' => __('crypto.validation.type_immutable')]);
            }
            $ownerChanged = $model->isDirty(['owner_id', 'merchant_id']);
            $configChanged = $model->isDirty('config') && collect($model->config)->sortKeys()->all()
                !== collect($model->getOriginal('config'))->sortKeys()->all();
            if (($ownerChanged || $configChanged || $model->isDirty('config_map_id')) && $model->hasWalletBinding()) {
                $field = $ownerChanged ? 'owner_id' : 'config_map_id';
                throw ValidationException::withMessages([$field => __('wallet_import.immutable')]);
            }
            if ($model->isDirty('is_active') && $model->is_active && $model->getOriginal('is_active') === false) {
                $model->consecutive_failed_times = 0;
            }
        });

        static::softDeleted(function (self $model): void {
            app(CryptoWalletAccessService::class)->revokeFor($model);
        });
    }

    public function hasWalletBinding(bool $usePreloaded = false): bool
    {
        if (! $this->exists || $this->payment_type !== 'crypto') {
            return false;
        }
        if ($usePreloaded && array_key_exists('wallet_binding_id', $this->getAttributes())) {
            return $this->wallet_binding_id !== null;
        }

        return DB::table('crypto_wallet_bindings')->where('payment_method_id', $this->id)->exists();
    }

    /** 平台直管商户只能使用超级管理员或历史未归属的系统渠道。 */
    public function canAssignToMerchant(Merchant $merchant): bool
    {
        if (! $this->isSystemLevel()) {
            return false;
        }

        if ($merchant->owner_id !== null) {
            return $this->owner_id !== null && (int) $this->owner_id === (int) $merchant->owner_id;
        }

        return $this->owner_id === null || User::query()->whereKey($this->owner_id)->where('is_super_admin', true)->exists();
    }

    /**
     * 覆盖 BelongsToMerchant::scopeForMerchant()：API/队列等无登录用户场景下，
     * 除了该商户自有的支付方式，还要能匹配到分配给它的系统级支付方式，
     * 否则被分配的商户在下单时指定 method_code 会解析不到（见
     * OrderCreationService::resolveDesignatedPaymentMethod()）。
     */
    public function scopeForMerchant(Builder $query, int $merchantId): Builder
    {
        return $query->withoutGlobalScope(MerchantScope::class)
            ->where(function (Builder $q) use ($merchantId) {
                $q->where('payment_methods.merchant_id', $merchantId)
                    ->orWhere(fn (Builder $shared) => $shared->whereNull('payment_methods.merchant_id')
                        ->whereHas('assignedMerchants', fn (Builder $assigned) => $assigned->where('merchants.id', $merchantId)));
            });
    }

    /**
     * 商品匹配模式兜底列表；允许取值以系统配置 payment.product_match_modes（JSON 数组）为准。
     * DIRECT（直连）已从枚举移除：回跳地址与站点同域名时由下单流程自动走直连分支。
     */
    public const PRODUCT_MATCH_MODES_FALLBACK = ['MATCH', 'CREATE', 'VIRTUAL', 'COPY'];

    /**
     * 已实现的匹配模式：MATCH 存量商品凑单；CREATE 同价匹配 + 复制改价建站创建；
     * VIRTUAL 等同 MATCH；COPY 关键词替换商品名后按名称+同价匹配，找不到才复制改价创建。
     */
    public const MODE_MATCH = 'MATCH';

    public const MODE_CREATE = 'CREATE';

    public const MODE_VIRTUAL = 'VIRTUAL';

    public const MODE_COPY = 'COPY';

    public const DEFAULT_MAX_FAILED_TIMES = 5;

    public const MAX_FAILED_TIMES_CONFIG_KEY = 'payment.max_failed_times';

    public function merchantDisplayName(): string
    {
        return filled($this->display_name) ? $this->display_name : $this->method_name;
    }

    protected $attributes = ['payment_type' => 'fiat'];

    protected $fillable = [
        'payment_type',
        'merchant_id',
        'method_code',
        'method_name',
        'display_name',
        'remark',
        'is_active',
        'sort_order',
        'config_map_id',
        'config',
        'domain',
        'domain_client_id',
        'domain_client_sk',
        // order_account / order_password / config_account / config_password 已弃用：
        // 支付插件的所有接口统一改用上面的 WooCommerce REST API 密钥（Consumer Key / Secret）
        // 做 Basic Auth。数据库列暂时保留，但不再参与批量赋值与任何认证流程。
        'payment_config_id',
        'product_match_mode',
        'invoice_prefix',
        'virtual_product_prefix',
        'order_no_prefix',
        'order_no_format',
        'order_no_length',
        'sync_logistics',
        'allow_returned_source',
        'max_amount_per_transaction',
        'max_amount_per_day',
        'max_count_per_day',
        'max_amount_per_month',
        'max_failed_times',
        'refund_fee',
        'chargeback_fee',
        'fee_percent',
        'fee_fixed',
        'reserve_percent',
        'reserve_days',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'sync_logistics' => 'boolean',
            'allow_returned_source' => 'boolean',
            'config' => 'array',
            'max_amount_per_transaction' => 'decimal:2',
            'max_amount_per_day' => 'decimal:2',
            'max_count_per_day' => 'integer',
            'order_no_length' => 'integer',
            'max_amount_per_month' => 'decimal:2',
            'max_failed_times' => 'integer',
            'consecutive_failed_times' => 'integer',
            'refund_fee' => 'decimal:2',
            'chargeback_fee' => 'decimal:2',
            'fee_percent' => 'decimal:4',
            'fee_fixed' => 'decimal:2',
            'reserve_percent' => 'decimal:4',
            'reserve_days' => 'integer',
            // 仅保留历史凭证的解密兼容；发信已统一使用 Application 配置，旧字段不再批量赋值。
            'mail_credentials' => 'encrypted:array',
        ];
    }

    public function maxFailedTimes(): int
    {
        return $this->max_failed_times > 0
            ? $this->max_failed_times
            : static::defaultMaxFailedTimes();
    }

    public static function defaultMaxFailedTimes(): int
    {
        $value = filter_var(SystemConfig::get(static::MAX_FAILED_TIMES_CONFIG_KEY), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 4294967295],
        ]);

        return $value === false ? static::DEFAULT_MAX_FAILED_TIMES : $value;
    }

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    /**
     * 该支付方式的"利益相关商户"，用于任何针对这条通道本身的通知（自动禁用、
     * 商品同步结果等）。
     *
     * 商户级支付方式就是它自己的归属商户；系统级支付方式（merchant_id 为 NULL）
     * 没有归属商户，实际使用者是全部被分配商户，只通知其中一家是不够的——通道是
     * 共用的，出问题时所有人一起受影响。
     *
     * assignedMerchants 关联自带 merchants 的软删过滤，已删除的商户不会被通知。
     *
     * @return array<int>
     */
    public function notifiableMerchantIds(): array
    {
        $ids = array_merge(
            [$this->merchant_id],
            $this->assignedMerchants()->pluck('merchants.id')->all(),
        );

        return array_values(array_unique(array_filter(array_map(
            fn ($id) => $id === null ? null : (int) $id,
            $ids,
        ))));
    }

    /**
     * 系统级支付方式的归属管理员，默认是创建人，超级管理员可重新指派。
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /**
     * 系统级支付方式分配给哪些商户使用，见 database/migrations/..._create_merchant_payment_methods_table.php。
     */
    public function assignedMerchants(): BelongsToMany
    {
        return $this->belongsToMany(Merchant::class, 'merchant_payment_methods')
            ->using(MerchantPaymentMethod::class)
            ->withTimestamps();
    }

    public function merchantPaymentSettings(): HasMany
    {
        return $this->hasMany(MerchantPaymentSetting::class);
    }

    public static function maxFeePercent(?string $paymentType): string
    {
        return $paymentType === 'fiat' ? '100' : '99.9999';
    }

    /**
     * @return array{fee_percent: string, fee_fixed: string, refund_fee: string, chargeback_fee: string, reserve_percent: string, reserve_days: int}
     */
    public function financialSettingsForMerchant(int $merchantId): array
    {
        $override = $this->merchantPaymentSettings()->forMerchant($merchantId)->first();

        return $this->financialSettingsWithOverride($override);
    }

    /**
     * @return array{fee_percent: string, fee_fixed: string, refund_fee: string, chargeback_fee: string, reserve_percent: string, reserve_days: int, settlement_mode: string, settlement_days: int}
     */
    public function configurationForMerchant(Merchant $merchant): array
    {
        $override = $this->merchantPaymentSettings()->forMerchant($merchant->id)->first();

        return [
            ...$this->financialSettingsWithOverride($override),
            'settlement_mode' => $override?->settlement_mode ?? $merchant->settlement_mode ?? 'immediate',
            'settlement_days' => (int) ($override?->settlement_days ?? $merchant->settlement_days ?? 0),
        ];
    }

    /**
     * @return array{fee_percent: string, fee_fixed: string, refund_fee: string, chargeback_fee: string, reserve_percent: string, reserve_days: int}
     */
    private function financialSettingsWithOverride(?MerchantPaymentSetting $override): array
    {
        return [
            'fee_percent' => (string) ($override?->fee_percent ?? $this->fee_percent ?? '0.0000'),
            'fee_fixed' => (string) ($override?->fee_fixed ?? $this->fee_fixed ?? '0.00'),
            'refund_fee' => (string) ($override?->refund_fee ?? $this->refund_fee ?? '0.00'),
            'chargeback_fee' => (string) ($override?->chargeback_fee ?? $this->chargeback_fee ?? '0.00'),
            'reserve_percent' => (string) ($override?->reserve_percent ?? $this->reserve_percent ?? '0.0000'),
            'reserve_days' => (int) ($override?->reserve_days ?? $this->reserve_days ?? 0),
        ];
    }

    public function configMap(): BelongsTo
    {
        return $this->belongsTo(PaymentMethodConfigMap::class, 'config_map_id');
    }

    public function paymentGroups(): BelongsToMany
    {
        return $this->belongsToMany(PaymentGroup::class, 'payment_group_methods', 'method_id', 'group_id')
            ->withPivot('priority')
            ->withTimestamps();
    }

    /**
     * 通过本站点配置（domain + WooCommerce REST API 密钥）同步下来的商品快照。
     */
    public function siteProducts(): HasMany
    {
        return $this->hasMany(SiteProduct::class);
    }

    /**
     * 信息附表：库存地址、公司/法人资料、供货商资料，只有超级管理员能维护
     * （见 App\Filament\Support\PaymentMethodProfileAction）。
     */
    public function profile(): HasOne
    {
        return $this->hasOne(PaymentMethodProfile::class);
    }

    /**
     * 允许的商品匹配模式枚举，来自系统配置 payment.product_match_modes，
     * 配置缺失时回退到 PRODUCT_MATCH_MODES_FALLBACK。
     */
    public static function supportedProductMatchModes(): array
    {
        return SystemConfig::getArray('payment.product_match_modes', self::PRODUCT_MATCH_MODES_FALLBACK);
    }

    /**
     * 0 表示该阈值不限制。
     */
    public function isUnlimited(string $field): bool
    {
        return (float) $this->{$field} === 0.0;
    }

    /**
     * 单笔金额是否超过阈值（不涉及累计统计，累计部分由 PaymentService 结合
     * Redis 计数器 / DB 查询完成，因为那部分是"当前状态"而不是配置本身）。
     */
    public function exceedsPerTransactionLimit(float $amountUsd): bool
    {
        return ! $this->isUnlimited('max_amount_per_transaction')
            && $amountUsd > (float) $this->max_amount_per_transaction;
    }

    /**
     * 该支付方式扣完百分比+固定手续费后到账金额仍 >= 0 所需的最小订单金额（USD）。
     * fee_percent 存的是百分比数值（如 3.5 表示 3.5%），公式：fee_fixed / (1 - fee_percent/100)。
     * 法币费率为 100% 且固定费为零时，无手续费导致的最低金额；无可行金额时返回 null。
     */
    public function minTransactionAmount(?int $merchantId = null): ?string
    {
        $settings = $merchantId === null
            ? ['fee_percent' => (string) $this->fee_percent, 'fee_fixed' => (string) $this->fee_fixed]
            : $this->financialSettingsForMerchant($merchantId);

        if ($this->payment_type === 'fiat' && bccomp($settings['fee_percent'], '100', 4) === 0) {
            return bccomp($settings['fee_fixed'], '0', 2) === 0 ? '0.00' : null;
        }

        $remainingRatio = bcsub('1', bcdiv($settings['fee_percent'], '100', 8), 8);
        if (bccomp($remainingRatio, '0', 8) <= 0) {
            return null;
        }

        return bcdiv($settings['fee_fixed'], $remainingRatio, 2);
    }
}
