<?php

namespace App\Models;

use App\Models\Concerns\BelongsToMerchant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class PaymentGroup extends Model
{
    use BelongsToMerchant;
    use HasFactory;
    use SoftDeletes;

    /** @var array<string, string> 系统 Logo 的 public 相对路径与无障碍名称 */
    public const LOGO_PRESETS = [
        'images/payment-groups/paypal.png' => 'PayPal',
        'images/payment-groups/creditcard.png' => 'Credit Card',
        'images/payment-groups/btc.png' => 'BTC · Bitcoin',
        'images/payment-groups/ltc.png' => 'LTC · Litecoin',
        'images/payment-groups/eth.png' => 'ETH · Ethereum',
        'images/payment-groups/usdt-erc20.png' => 'USDT · ERC20',
        'images/payment-groups/usdt-trc20.png' => 'USDT · TRC20',
    ];

    protected $fillable = [
        'merchant_id',
        'group_key',
        'group_name',
        'logo_path',
        'description',
        'timezone',
        'is_active',
        'is_combine_payment_enabled',
        'max_combined_amount',
    ];

    protected static function booted(): void
    {
        static::updating(function (self $group): void {
            if ($group->isDirty('merchant_id')) {
                throw ValidationException::withMessages([
                    'merchant_id' => __('admin.payment_group.validation.merchant_immutable'),
                ]);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'is_combine_payment_enabled' => 'boolean',
            'max_combined_amount' => 'decimal:2',
        ];
    }

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    /**
     * 生效时区：组上未配置时回退系统时区。
     *
     * 注意：日/月限额风控与分流均衡的"当天/当月"窗口**不再**用这个时区，统一改成了
     * 系统默认时区——限额是按支付方式跨商户汇总的，窗口跟着各自支付组时区走会让
     * 同一条通道出现多个互不对齐的"当天"（详见 PaymentService::dayRange() 注释）。
     */
    public function effectiveTimezone(): string
    {
        return $this->timezone ?: (string) config('app.timezone', 'UTC');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /**
     * 组内支付方式及路由权重，包含启用和停用记录。
     * 实际下单由 PaymentService 选择通过风控且负载排序第一的渠道。
     */
    public function paymentMethods(): BelongsToMany
    {
        return $this->belongsToMany(PaymentMethod::class, 'payment_group_methods', 'group_id', 'method_id')
            ->withPivot('priority')
            ->withTimestamps()
            ->orderByPivot('priority');
    }

    public function activePaymentMethods(): BelongsToMany
    {
        return $this->paymentMethods()->where('payment_methods.is_active', true);
    }

    /**
     * 落地页上展示的组 Logo 公开地址。
     *
     * 系统图随项目发布，商户上传图沿用收款链接的公开媒体盘。
     *
     * 返回 null 时落地页会回退展示链接自身的 Logo，见落地页视图的降级逻辑。
     */
    public function logoUrl(): ?string
    {
        if (blank($this->logo_path)) {
            return null;
        }

        if (isset(self::LOGO_PRESETS[$this->logo_path])) {
            return asset($this->logo_path);
        }

        return Storage::disk(config('checkout.media_disk', 'public'))->url($this->logo_path);
    }
}
