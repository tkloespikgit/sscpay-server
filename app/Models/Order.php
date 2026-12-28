<?php

namespace App\Models;

use App\Models\Concerns\BelongsToMerchant;
use App\Support\MailerCredentials;
use App\Support\PaymentLinkExpiry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;

class Order extends Model
{
    use BelongsToMerchant;
    use HasFactory;
    use SoftDeletes;

    /**
     * 金额公式允许的最大误差（超过即拒单，见 isAmountValid()）。
     */
    public const AMOUNT_TOLERANCE = 0.01;

    /**
     * 电商网站平台类型的兜底列表。正式枚举范围由系统配置 order.platforms
     * （JSON 数组，后台"系统配置"维护）动态决定，仅在配置缺失时退回这里。
     */
    public const PLATFORMS_FALLBACK = ['wordpress', 'shopyy', 'shopline', 'invoice', 'opencart', 'checkout_link'];

    /**
     * platform=invoice（手工发票类订单）强制不允许返回源站，
     * 见 OrderCreationService::createRemotePayment() 的 allow_returned_source 判定。
     */
    public const PLATFORM_INVOICE = 'invoice';

    public const SOURCE_COMBINED_RECEIPT = 'combined_receipt';

    /**
     * 人工发起的争议审核事件占用的订单状态（见 OrderDisputeService）。
     * 与网关 webhook 驱动的 'disputing' 是两套独立的机制——状态本身互不复用，
     * 网关事实独立保存；已支付查询不关闭审核，真实退款/拒付通过可靠待办
     * 在同一账务事务中处理审核冻结与反向扣款。
     * 但 'disputing' 允许作为开立争议审核事件的起点之一（商户需要在网关争议
     * 处理期间提交申诉材料），见 BalanceService::freezeForDisputeEvent()——
     * 这只是放宽了开立时校验的起始状态，两套状态机的定义和驱动方式仍然独立。
     * status 列本身没有枚举 cast（其余状态值仍按历史习惯用字面量字符串），
     * 这里单独定义常量只是因为这个值需要被好几处新代码引用，避免手滑打错。
     */
    public const STATUS_DISPUTE_REVIEW = 'dispute_review';

    public const STATUS_PENDING_SETTLEMENT = 'pending_settlement';

    public const STATUS_CRYPTO_VERIFYING = 'crypto_verifying';

    public const STATUS_CRYPTO_REVIEW = 'crypto_review';

    public const CRYPTO_UNPAID_STATUSES = [self::STATUS_CRYPTO_VERIFYING, self::STATUS_CRYPTO_REVIEW];

    /**
     * 尚未确认支付成功的订单状态。链上收款在核验或审核期间尚未入账。
     *
     * 其补集就是"曾经支付成功过"的状态族：paid / shipped / completed /
     * partially_refunded / disputing / dispute_review / refunded / chargeback。
     * 风控限额与均衡统计（PaymentService）按这个补集聚合——只数 status = 'paid'
     * 会严重低估：订单一录物流就被改成 shipped（OrderShippingObserver），
     * 退款/拒付/争议还会改成别的状态，这些钱明明已经过了通道，却从累计值里消失，
     * 日/月限额形同虚设，发货快的通道还会被均衡算法持续判为"欠载"而多拿进单。
     *
     * 故意写成"排除法"而不是"枚举成功状态"：以后新增状态时默认会被计入，
     * 方向是多算（限额更保守），而不是漏算——漏算正是当初那个缺陷的成因。
     *
     * 已退款/已拒付也计入：钱当天确实过了通道，通道风险已经产生。不计入的话，
     * 退款会变相把通道额度"还"回来，拒付更是风险信号而非放量理由。
     */
    public const NEVER_PAID_STATUSES = ['pending', 'failed', 'cancelled', 'expired', ...self::CRYPTO_UNPAID_STATUSES];

    protected $attributes = ['payment_type' => 'fiat'];

    protected $fillable = [
        'payment_type',
        'merchant_id',
        'application_id',
        'payment_group_id',
        'checkout_link_id',
        'combined_order_id',
        'combined_sequence',
        'risk_reservation_status',
        'risk_reserved_at',
        'order_no',
        'gateway_order_no',
        'invoice_number',
        'subject',
        'merchant_order_no',
        'source',
        'platform',
        'payment_link_token',
        'payment_link_sent_at',
        'send_mail',
        'payment_link_mail_failed_reason',
        'currency',
        'subtotal',
        'shipping_fee',
        'discount',
        'matched_discount',
        'original_amount',
        'auto_discount',
        'logistics_tracking_enabled',
        'tax',
        'amount',
        'converted_currency',
        'converted_amount',
        'subtotal_converted',
        'shipping_fee_converted',
        'discount_converted',
        'tax_converted',
        'exchange_rate',
        'original_exchange_rate',
        'surcharge_percent',
        'surcharge_type',
        'surcharge_amount',
        'surcharge_fee',
        'fee_percent_amount',
        'fee_fixed_amount',
        'settlement_amount',
        'settlement_mode',
        'settlement_days',
        'reserve_percent',
        'reserve_days',
        'refund_fee_snapshot',
        'chargeback_fee_snapshot',
        'customer_first_name',
        'customer_last_name',
        'customer_email',
        'customer_phone',
        'shipping_address_line1',
        'shipping_address_line2',
        'shipping_city',
        'shipping_state',
        'shipping_country',
        'shipping_zip',
        'payment_method',
        'payment_method_id',
        'designated_payment_method_key',
        'refunded_amount',
        'customer_ip',
        'checkout_customer_ip',
        'user_agent',
        'accept_language',
        'notify_url',
        'webhook_version',
        'return_url',
        'cancel_url',
        'pay_url',
        'wp_order_id',
        'transaction_id',
        'status',
        'normal_status',
        'gateway_status',
        'gateway_status_updated_at',
        'gateway_status_version',
        'paid_at',
        'failed_at',
        'pending_status_query_count',
        'pending_status_last_queried_at',
        'remark',
        'ad_params',
    ];

    protected $hidden = ['checkout_customer_ip'];

    protected function casts(): array
    {
        return [
            'paid_at' => 'datetime',
            'combined_sequence' => 'integer', 'combined_order_id' => 'integer',
            'risk_reserved_at' => 'datetime',
            'gateway_status_updated_at' => 'datetime',
            'gateway_status_version' => 'integer',
            'failed_at' => 'datetime',
            'pending_status_query_count' => 'integer',
            'pending_status_last_queried_at' => 'datetime',
            'payment_link_sent_at' => 'datetime',
            'send_mail' => 'boolean',
            'webhook_version' => 'integer',
            'wp_order_id' => 'integer',
            'subtotal' => 'decimal:2',
            'shipping_fee' => 'decimal:2',
            'discount' => 'decimal:2',
            'matched_discount' => 'decimal:2',
            'original_amount' => 'decimal:2',
            'auto_discount' => 'decimal:2',
            'logistics_tracking_enabled' => 'boolean',
            'tax' => 'decimal:2',
            'amount' => 'decimal:2',
            'refunded_amount' => 'decimal:2',
            'converted_amount' => 'decimal:2',
            'subtotal_converted' => 'decimal:2',
            'shipping_fee_converted' => 'decimal:2',
            'discount_converted' => 'decimal:2',
            'tax_converted' => 'decimal:2',
            'exchange_rate' => 'decimal:6',
            'original_exchange_rate' => 'decimal:6',
            'surcharge_percent' => 'decimal:4',
            'surcharge_amount' => 'decimal:6',
            'surcharge_fee' => 'decimal:2',
            'fee_percent_amount' => 'decimal:2',
            'fee_fixed_amount' => 'decimal:2',
            'settlement_amount' => 'decimal:2',
            'settlement_days' => 'integer',
            'reserve_percent' => 'decimal:4',
            'reserve_days' => 'integer',
            'refund_fee_snapshot' => 'decimal:2',
            'chargeback_fee_snapshot' => 'decimal:2',
            'ad_params' => 'array',
        ];
    }

    public function cryptoAddressChecks(): HasMany
    {
        return $this->hasMany(CryptoAddressCheck::class);
    }

    public function latestCryptoAddressCheck(): HasOne
    {
        return $this->hasOne(CryptoAddressCheck::class)->latestOfMany('updated_at');
    }

    public function cryptoRequests(): HasMany
    {
        return $this->hasMany(CryptoPaymentRequest::class);
    }

    public function cryptoChainEvents(): HasManyThrough
    {
        return $this->hasManyThrough(CryptoChainEvent::class, CryptoPaymentRequest::class, 'order_id', 'crypto_payment_request_id');
    }

    public function cryptoIncome(): HasOne
    {
        return $this->hasOne(CryptoLedgerEntry::class);
    }

    public function cryptoResolutions(): HasMany
    {
        return $this->hasMany(CryptoPaymentResolution::class);
    }

    public function latestCryptoResolution(): HasOne
    {
        return $this->hasOne(CryptoPaymentResolution::class)->ofMany(['id' => 'max'], fn ($query) => $query->whereIn('action', ['accept', 'adjust']));
    }

    public function latestCryptoRequest(): HasOne
    {
        return $this->hasOne(CryptoPaymentRequest::class)->latestOfMany();
    }

    public function settlement(): HasOne
    {
        return $this->hasOne(OrderSettlement::class);
    }

    public function fundFreezes(): HasMany
    {
        return $this->hasMany(MerchantFundFreeze::class);
    }

    public function gatewayRefunds(): HasMany
    {
        return $this->hasMany(GatewayRefund::class);
    }

    public function accountingTasks(): HasMany
    {
        return $this->hasMany(OrderAccountingTask::class);
    }

    protected static function booted(): void
    {
        static::updating(function (self $order): void {
            if ($order->isDirty('payment_type')) {
                throw new \LogicException('An existing order cannot change its payment type.');
            }
        });

        // 兜底：如果调用方绕开了 createWithGeneratedIdentifiers() 直接 Order::create()，
        // 仍然保证 order_no / payment_link_token 不为空（两者在迁移里都是必填字段）。
        static::creating(function (self $order) {
            if (empty($order->order_no)) {
                $order->order_no = static::generateOrderNo();
            }

            if (empty($order->payment_link_token)) {
                $order->payment_link_token = static::generatePaymentLinkToken();
            }
        });
    }

    // ------------------------------------------------------------------
    // 关联关系
    // ------------------------------------------------------------------

    public function combinedOrder(): BelongsTo
    {
        return $this->belongsTo(CombinedOrder::class);
    }

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }

    public function paymentGroup(): BelongsTo
    {
        return $this->belongsTo(PaymentGroup::class);
    }

    /**
     * 产生该订单的收款链接（source='checkout_link' 时非空）。
     */
    public function checkoutLink(): BelongsTo
    {
        return $this->belongsTo(CheckoutLink::class);
    }

    /**
     * 下单时锁定的支付方式。withTrashed()：支付方式可能后来被软删除/停用，
     * 历史订单仍应展示当时锁定的 method_name，不能因为关联被软删除就丢显示。
     */
    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class)->withTrashed();
    }

    /**
     * 是否存在与当前应付不同的折扣前原币种金额。
     * 用于列表在应付旁用删除线展示 original_amount（无自动折扣或历史 NULL 时不展示）。
     */
    public function hasDistinctOriginalAmount(): bool
    {
        if ($this->original_amount === null || $this->original_amount === '') {
            return false;
        }

        return bccomp((string) $this->original_amount, (string) $this->amount, 2) !== 0;
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /**
     * 自动匹配的商品明细：下单未传 items 时，系统从支付方式站点商品中
     * 匹配出来的明细，与商户真实下单明细（items）分开存放。
     */
    public function matchedItems(): HasMany
    {
        return $this->hasMany(OrderMatchedItem::class);
    }

    /**
     * 本订单产生的余额流水（入账 / 退款本金与手续费 / 拒付本金与手续费）。
     * 用于判断某笔资金动作是否已经真的扣过钱，见 scopePendingReversalSettlement()。
     */
    public function balanceTransactions(): HasMany
    {
        return $this->hasMany(MerchantBalanceTransaction::class);
    }

    /**
     * hasOne 而不是 hasMany：迁移里 order_shippings.order_id 有唯一约束
     * （同一时间只允许一条有效物流记录，重复提交按业务规则走 update）。
     */
    public function shipping(): HasOne
    {
        return $this->hasOne(OrderShipping::class);
    }

    public function shipmentSyncs(): HasMany
    {
        return $this->hasMany(OrderShipmentSync::class);
    }

    public function latestShipmentSync(): HasOne
    {
        return $this->hasOne(OrderShipmentSync::class)->latestOfMany();
    }

    /**
     * order_events 通过 order_no（而不是 id）关联，且不加数据库外键约束，
     * 因为这张表镜像的是外部系统数据，写入时机可能早于/独立于本地订单的生命周期。
     */
    public function events(): HasMany
    {
        return $this->hasMany(OrderEvent::class, 'order_no', 'order_no');
    }

    public function notificationAttempts(): HasMany
    {
        return $this->hasMany(OrderNotificationAttempt::class);
    }

    public function gatewayStatusEvents(): HasMany
    {
        return $this->hasMany(OrderGatewayStatusEvent::class);
    }

    public function adConversionAttempts(): HasMany
    {
        return $this->hasMany(AdConversionAttempt::class);
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(OrderRefund::class);
    }

    public function disputeEvents(): HasMany
    {
        return $this->hasMany(OrderDisputeEvent::class);
    }

    /**
     * 当前处理中的争议审核事件（至多一条，由 order_dispute_events 的
     * 生成列唯一约束在数据库层保证），可安全 with() 预加载。
     */
    public function activeDisputeEvent(): HasOne
    {
        return $this->hasOne(OrderDisputeEvent::class)->where('status', OrderDisputeEvent::STATUS_PROCESSING);
    }

    /**
     * 已锁定的支付方式配置，用于取退款/拒付手续费、回调处理等。
     *
     * 优先按 payment_method_id 精确取（paymentMethod() 关联已带 withTrashed，
     * 支付方式软删后历史订单照样能取到配置）；老订单没有 payment_method_id 时
     * 再按 method_code 反查——method_code 是全局唯一的（不分商户/系统级），
     * 单独就能定位到唯一一条记录，不需要也不应该再叠加商户条件：系统级支付方式
     * merchant_id 为 NULL，叠加商户条件会查不到，导致手续费按 0 算、回调/邮件
     * 拿不到配置。
     */
    public function paymentMethodConfig(): ?PaymentMethod
    {
        if ($this->isCombinedReceipt()) {
            return null;
        }

        if ($this->payment_method_id && $this->paymentMethod) {
            return $this->paymentMethod;
        }

        if (empty($this->payment_method)) {
            return null;
        }

        return PaymentMethod::query()
            ->withoutGlobalScopes()
            ->withTrashed()
            ->where('method_code', $this->payment_method)
            ->first();
    }

    /** 当前网关尝试的幂等标识；未切换渠道的订单兼容原系统订单号。 */
    public function gatewayOrderReference(): string
    {
        return (string) ($this->gateway_order_no ?: $this->order_no);
    }

    /**
     * 付款链接邮件的发件人、驱动和凭证统一来自订单所属商户的 Application。
     * 应用缺少发件人或完整凭证时返回 null，由 SendPaymentLinkJob 记录发送失败；
     * 不使用支付方式的历史发信配置，也不回退平台账号。
     *
     * @return array{sender_email: string, sender_name: ?string, mail_driver: string, mail_credentials: array<string, mixed>}|null
     */
    public function resolveMailSender(): ?array
    {
        $application = $this->application;

        if (! $application
            || (int) $application->merchant_id !== (int) $this->merchant_id
            || blank($application->sender_email)
            || ! MailerCredentials::overridesFor($application->mail_driver, $application->mail_credentials)) {
            return null;
        }

        return [
            'sender_email' => $application->sender_email,
            'sender_name' => $application->sender_name,
            'mail_driver' => $application->mail_driver,
            'mail_credentials' => $application->mail_credentials,
        ];
    }

    /**
     * 付款链接邮件正文只读取所属 Application；未配置时由调用方使用系统默认模板。
     */
    public function resolveMailTemplate(): ?string
    {
        return $this->application?->payment_link_mail_template ?: null;
    }

    /**
     * 剩余可退金额（订单原币种）= amount - 已累计退款。
     */
    public function refundableAmount(): string
    {
        return bcsub((string) $this->amount, (string) $this->refunded_amount, 2);
    }

    public function isFullyRefunded(): bool
    {
        return bccomp((string) $this->amount, '0', 2) > 0 && bccomp($this->refundableAmount(), '0', 2) === 0;
    }

    // ------------------------------------------------------------------
    // 查询作用域
    // ------------------------------------------------------------------

    /**
     * 已付款但尚未发货的订单（发货状态自动机的核心查询：物流批量导入 /
     * 手动发货入口都要基于这个作用域去匹配可发货订单）。
     */
    public function scopePaidUnshipped(Builder $query): Builder
    {
        return $query->whereIn('status', ['paid', self::STATUS_PENDING_SETTLEMENT, 'shipped', 'completed', 'partially_refunded', 'disputing'])
            ->doesntHave('shipping');
    }

    /**
     * 曾经支付成功过的订单 —— NEVER_PAID_STATUSES 的补集，也就是
     * paid / shipped / completed / refunded / partially_refunded /
     * chargeback / disputing / dispute_review。
     *
     * 凡是"这笔钱有没有收到过"的统计都必须走这个作用域，不要写
     * where('status', 'paid')：那样订单一发货就从统计里消失，业务跑得越顺
     * 成交额掉得越快（仪表盘原先就是这个缺陷）。已退款/已拒付同样计入——
     * 口径是"支付环节成功过"，和风控累计额（PaymentService）一致。
     */
    public function scopePaidEver(Builder $query): Builder
    {
        return $query->whereNotIn('status', self::NEVER_PAID_STATUSES);
    }

    public function isCombinedReceipt(): bool
    {
        return $this->source === self::SOURCE_COMBINED_RECEIPT;
    }

    public function scopeWithoutCombinedReceipts(Builder $query): Builder
    {
        return $query->where(fn (Builder $orders) => $orders->whereNull('orders.source')
            ->orWhere('orders.source', '!=', self::SOURCE_COMBINED_RECEIPT));
    }

    /** 普通单或所属组合父单已付清，才进入结算候选。 */
    public function scopeWithCompletedCombinedPayment(Builder $query): Builder
    {
        return $query->where(fn (Builder $orders) => $orders->whereNull('orders.combined_order_id')
            ->orWhereHas('combinedOrder', fn (Builder $parents) => $parents->withoutGlobalScopes()
                ->whereNull('combined_orders.deleted_at')->where('status', 'paid')
                ->whereColumn('combined_orders.merchant_id', 'orders.merchant_id')));
    }

    /** 网关已确认反转但本金未记账的订单不得释放资金。 */
    public function scopeWithoutUnresolvedGatewayReversal(Builder $query): Builder
    {
        return $query->whereDoesntHave('gatewayRefunds', fn (Builder $receipts) => $receipts->withoutGlobalScopes()->unsettled())
            ->where(function (Builder $query): void {
                $query->whereNull('gateway_status')
                    ->orWhereNotIn('gateway_status', ['refunded', 'chargeback'])
                    ->orWhere(fn (Builder $refund) => $refund->where('gateway_status', 'refunded')
                        ->where(fn (Builder $accounted) => $accounted->whereColumn('refunded_amount', '>=', 'amount')
                            ->orWhereHas('balanceTransactions', fn (Builder $ledger) => $ledger->withoutGlobalScopes()->where('type', 'chargeback'))))
                    ->orWhere(fn (Builder $chargeback) => $chargeback->where('gateway_status', 'chargeback')
                        ->whereHas('balanceTransactions', fn (Builder $ledger) => $ledger->withoutGlobalScopes()->where('type', 'chargeback')));
            })->where(function (Builder $query): void {
                $query->whereNotIn('status', ['refunded', 'chargeback'])
                    ->orWhere(fn (Builder $refund) => $refund->where('status', 'refunded')
                        ->where(fn (Builder $accounted) => $accounted->whereColumn('refunded_amount', '>=', 'amount')
                            ->orWhereHas('balanceTransactions', fn (Builder $ledger) => $ledger->withoutGlobalScopes()->where('type', 'chargeback'))))
                    ->orWhere(fn (Builder $chargeback) => $chargeback->where('status', 'chargeback')
                        ->whereHas('balanceTransactions', fn (Builder $ledger) => $ledger->withoutGlobalScopes()->where('type', 'chargeback')));
            });
    }

    /** 与 BalanceService 的出款检查一致，按同商户未结清的记账任务或网关退款凭证判断。 */
    public function scopeBlockingWithdrawals(Builder $query): Builder
    {
        return $query->where(fn (Builder $orders) => $orders
            ->whereHas('accountingTasks', fn (Builder $tasks) => $tasks
                ->whereColumn('order_accounting_tasks.merchant_id', 'orders.merchant_id')
                ->unsettledReversals())
            ->orWhereHas('gatewayRefunds', fn (Builder $refunds) => $refunds
                ->whereColumn('gateway_refunds.merchant_id', 'orders.merchant_id')
                ->unsettled()));
    }

    /** 财务核对还包含仅标记退款或拒付、没有出款拦截记录的历史订单。 */
    public function scopePendingReversalSettlement(Builder $query): Builder
    {
        return $query->where(function (Builder $q): void {
            $q->where(fn (Builder $refunded) => $refunded
                ->where('status', 'refunded')
                ->whereColumn('refunded_amount', '<', 'amount')
                ->whereDoesntHave('balanceTransactions', fn (Builder $ledger) => $ledger->withoutGlobalScopes()
                    ->where('type', MerchantBalanceTransaction::TYPE_CHARGEBACK)))
                ->orWhere(fn (Builder $orders) => $orders->blockingWithdrawals())
                ->orWhere(fn (Builder $chargeback) => $chargeback
                    ->where('status', 'chargeback')
                    ->whereDoesntHave('balanceTransactions', fn (Builder $t) => $t
                        ->withoutGlobalScopes()
                        ->where('type', MerchantBalanceTransaction::TYPE_CHARGEBACK)));
        });
    }

    /** 链上付款页还需展示核验中和已付款结果，单独判断访问期限。 */
    public function scopeWithinPaymentLinkLifetime(Builder $query): Builder
    {
        $cutoff = PaymentLinkExpiry::createdAfter();

        return $cutoff === null ? $query : $query->where('created_at', '>', $cutoff);
    }

    public function scopeValidPaymentLink(Builder $query): Builder
    {
        return $query->where('status', 'pending')->withinPaymentLinkLifetime();
    }

    // ------------------------------------------------------------------
    // 业务方法
    // ------------------------------------------------------------------

    /**
     * 当前允许的电商网站平台类型枚举（下单校验、后台表单选项共用）。
     */
    public static function supportedPlatforms(): array
    {
        return SystemConfig::getArray('order.platforms', self::PLATFORMS_FALLBACK);
    }

    /**
     * 金额公式铁律校验：amount = subtotal + shipping_fee - discount + tax，
     * 误差超过 AMOUNT_TOLERANCE 视为不合法。使用 bcmath 避免浮点误差。
     */
    public static function isAmountValid(
        string|float $subtotal,
        string|float $shippingFee,
        string|float $discount,
        string|float $tax,
        string|float $amount
    ): bool {
        $expected = bcadd((string) $subtotal, (string) $shippingFee, 4);
        $expected = bcsub($expected, (string) $discount, 4);
        $expected = bcadd($expected, (string) $tax, 4);

        $diff = abs((float) bcsub($expected, (string) $amount, 4));

        return $diff <= self::AMOUNT_TOLERANCE;
    }

    /**
     * 系统订单号：默认 ORD + yyyymmdd + 随机段；若传入的支付方式配置了
     * order_no_format（numeric/alnum），改用其自定义前缀 + 随机段，
     * 二者拼接后的总长度即 order_no_length（15-30，由 Filament 表单校验）。
     * 唯一性最终由数据库唯一索引（order_no_uniq 生成列）兜底，配合
     * createWithGeneratedIdentifiers() 的冲突重试使用。
     *
     * 注意：默认格式不是真正的 Snowflake ID，只是格式上向其对齐（有序前缀 + 随机段）。
     * 如果未来需要严格递增、可反解时间戳的 ID，建议换成
     * godruoyi/php-snowflake 之类的专业实现。
     */
    public static function generateOrderNo(?PaymentMethod $paymentMethod = null): string
    {
        if ($paymentMethod && filled($paymentMethod->order_no_format) && $paymentMethod->order_no_length) {
            $prefix = (string) ($paymentMethod->order_no_prefix ?? '');
            // 总长度需含前缀；表单已保证前缀（≤10）+ 最短总长度（15）不会让随机段为负,
            // 这里的 max(1, ...) 只是防御性兜底，避免绕过表单直接写库时随机段变成 0。
            $randomLength = max(1, (int) $paymentMethod->order_no_length - strlen($prefix));

            return $prefix.($paymentMethod->order_no_format === 'alnum'
                ? static::randomAlnumOrderSegment($randomLength)
                : static::randomDigitsOrderSegment($randomLength));
        }

        return 'ORD'.now()->format('Ymd').now()->format('His').random_int(1000, 9999);
    }

    /**
     * 纯数字随机段，逐位生成，不含前导零之外的其他限制。
     */
    protected static function randomDigitsOrderSegment(int $length): string
    {
        $segment = '';
        for ($i = 0; $i < $length; $i++) {
            $segment .= random_int(0, 9);
        }

        return $segment;
    }

    /**
     * 大写字母+数字混合随机段：每位从 A-Z0-9 中独立随机取，
     * 不强制同时出现字母和数字。
     */
    protected static function randomAlnumOrderSegment(int $length): string
    {
        $pool = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        $segment = '';
        for ($i = 0; $i < $length; $i++) {
            $segment .= $pool[random_int(0, 35)];
        }

        return $segment;
    }

    /**
     * 付款链接令牌：不暴露订单号，纯随机字符串。
     */
    public static function generatePaymentLinkToken(): string
    {
        return 'PL_'.Str::random(24).'_'.now()->format('YmdHis');
    }

    /**
     * 推荐的创建入口：自动生成 order_no / payment_link_token，
     * 若命中唯一索引冲突（极小概率的同毫秒碰撞）自动重新生成并重试。
     */
    public static function createWithGeneratedIdentifiers(
        array $attributes,
        int $maxAttempts = 3,
        ?PaymentMethod $paymentMethod = null
    ): self {
        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                return static::create(array_merge($attributes, [
                    'order_no' => static::generateOrderNo($paymentMethod),
                    'payment_link_token' => static::generatePaymentLinkToken(),
                ]));
            } catch (QueryException $e) {
                $isDuplicateKey = ((string) $e->getCode()) === '23000';

                if (! $isDuplicateKey || $attempt === $maxAttempts) {
                    throw $e;
                }
            }
        }

        // 理论上不可达，仅为满足静态分析对返回类型的要求。
        throw new \RuntimeException('Failed to create order after '.$maxAttempts.' attempts.');
    }

    public function isWithinPaymentLinkLifetime(): bool
    {
        $cutoff = PaymentLinkExpiry::createdAfter();

        return $cutoff === null || $this->created_at->gt($cutoff);
    }

    public function isPaymentLinkExpired(): bool
    {
        return $this->trashed() || $this->status !== 'pending' || ! $this->isWithinPaymentLinkLifetime();
    }
}
