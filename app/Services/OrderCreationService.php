<?php

namespace App\Services;

use App\Events\DesignatedOrderCreated;
use App\Exceptions\AmountMismatchException;
use App\Exceptions\CallbackDomainNotAllowedException;
use App\Exceptions\CombinedPaymentException;
use App\Exceptions\MinimumAmountNotMetException;
use App\Exceptions\NoAvailablePaymentMethodException;
use App\Exceptions\OrderDetailsConflictException;
use App\Exceptions\OrderItemPreparationException;
use App\Exceptions\OrderItemsMismatchException;
use App\Exceptions\PaymentMethodDomainMismatchException;
use App\Exceptions\PaymentMethodNotAvailableException;
use App\Models\Application;
use App\Models\CheckoutLink;
use App\Models\CombinedOrder;
use App\Models\CombinedReceipt;
use App\Models\ExchangeRate;
use App\Models\Merchant;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PaymentGroup;
use App\Models\PaymentMethod;
use App\Services\PaymentGateway\Exceptions\PaymentGatewayException;
use App\Services\PaymentGateway\PaymentGatewayService;
use App\Support\CryptoCheckoutGuard;
use App\Support\CryptoNetworkPolicy;
use App\Support\OrderTelegramSummary;
use App\Support\PaymentLinkExpiry;
use App\Support\ShippingAddress;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * 下单核心逻辑，API 下单（对外接口）、商户后台手工建单、收款链接落地页下单
 * 共用同一套流程，只是 $source 不同（api / manual / checkout_link）。
 * 是否发送付款链接邮件由调用方在拿到返回的
 * Order 后自行判断；API 首次建单和远端补单成功时可发送，本方法只负责把
 * "是否发送"的意图落库。
 *
 * 执行顺序（对应文档 2.x 节的铁律）：
 *   1. 幂等检查（merchant_id + merchant_order_no）—— 币种、金额一致才返回已有订单，
 *      不一致则拒绝，不新建也不请求远端。
 *   2. 金额公式校验（2.1 节）。
 *   3. 商品明细小计校验（3.8 节：subtotal 必须等于所有明细 total_price 之和）。
 *   4. 普通下单的应用域名校验当前关闭；指定渠道仍校验三个回跳地址与渠道域名一致。
 *   5. 汇率 + 汇损快照计算（2.3 节），换算出 USD 金额。
 *   6. 默认按支付组做风控筛选，选择当前负载最低的渠道；
 *      商户传了 payment_method_key 时直接使用该渠道
 *      （跳过组内路由与限额风控），代价是强制校验三个回跳地址都落在该渠道绑定的
 *      电商网站域名上。
 *   7. 交易手续费快照 + 最小金额校验：按锁定的支付方式当前的 fee_percent/fee_fixed
 *      算出这笔订单的手续费与实际到账金额（settlement_amount）。百分比手续费和净额
 *      保留两位小数，千分位直接舍去；三者都写死在订单上，
 *      后续商户改支付方式费率不影响已下的订单。手续费之和超过订单 USD 金额（到账会
 *      变负）时直接拒单，不建订单记录。
 *   8. 事务内创建订单 + 商品明细。
 *   9. 调支付网关插件 /pay 远程创建支付订单，拿到收银台支付链接（pay_url）回填订单。
 *
 * 初选与汇率读取在事务外，真实建单在商户及渠道锁内按最新成交复查额度。
 * 支付组允许组合、总额未超过组上限且所有单笔限额不足时只保存父单；每次付款另建一个真实子单。
 * 第 9 步同样在事务外（HTTP 调用不占事务）：网关失败后立即返回失败，不切换渠道。
 * 本地订单保留，后续幂等请求沿用原渠道及远端引用补建，不切换其他渠道。
 */
class OrderCreationService
{
    public function __construct(
        private readonly PaymentService $paymentService,
        private readonly PaymentGatewayService $paymentGateway,
        private readonly OrderItemService $orderItemService,
        private readonly PaymentMethodFailureService $paymentMethodFailureService,
        private readonly CryptoCheckoutService $cryptoCheckout,
        private readonly CryptoPaymentConfigurationService $cryptoConfiguration,
        private readonly CombinedPaymentRouter $combinedRouter,
        private readonly PaymentCapacityService $capacity,
        private readonly OrderFinancialService $financial,
    ) {}

    /**
     * @param  array  $data  已经过 FormRequest / 手工建单表单校验和字段展平的数据，
     *                       形如：merchant_order_no, platform, currency, group_key,
     *                       payment_method_key（可选，API 指定支付渠道）, subtotal,
     *                       shipping_fee, discount, auto_discount_enabled（API 可选开关）, tax, amount, customer_* ,
     *                       shipping_* , notify_url, return_url, cancel_url,
     *                       items（数组，每项含 product_sku/product_id/product_url/product_name/unit_price/quantity 等）
     *
     * @throws AmountMismatchException
     * @throws OrderItemsMismatchException
     * @throws OrderDetailsConflictException
     * @throws CallbackDomainNotAllowedException
     * @throws PaymentMethodNotAvailableException 指定的 payment_method_key 不存在/不属于该商户/已停用
     * @throws PaymentMethodDomainMismatchException 指定渠道时回跳地址与该渠道绑定域名不一致
     * @throws PaymentGatewayException 远程创建支付订单失败（站点/凭证未配齐或插件返回业务错误）
     * @throws NoAvailablePaymentMethodException
     */
    public function createOrder(
        array $data,
        Merchant $merchant,
        Application $application,
        string $source,
    ): Order|CombinedOrder {
        // 同一笔订单（merchant_id + merchant_order_no）的并发请求（重复提交/webhook 重试/
        // 手抖重复点击）在此串行化，避免两边都落在"幂等检查未命中"或"CREATE 模式未命中
        // 站点同价商品"的窗口期里各自建单/建品，在 WordPress 站点上建出重复商品。
        // 锁粒度精确到单笔订单，不影响其他订单（含同商户的其他订单）的并发处理。
        $lockKey = "order-create:{$merchant->id}:{$data['merchant_order_no']}";

        $existingItemCount = Order::query()->forMerchant($merchant->id)
            ->where('merchant_order_no', $data['merchant_order_no'])
            ->withCount('items')->first(['id'])?->items_count ?? 0;
        $itemCount = max(count($data['items']), (int) $existingItemCount);
        $httpAttempts = max(1, (int) config('payment_gateway.retry_times', 2));
        $gatewaySeconds = $httpAttempts * max(1, (int) config('payment_gateway.timeout', 15))
            + (int) ceil(max(0, (int) config('payment_gateway.retry_sleep_ms', 300)) * $httpAttempts / 1000);
        $lockSeconds = max(
            (int) config('payment_gateway.creation_lock_seconds', 600),
            60 + $gatewaySeconds + OrderItemService::maximumRemotePreparationSeconds($itemCount),
        );

        return Cache::lock($lockKey, $lockSeconds)->block(10, fn () => $this->createOrderLocked(
            $data,
            $merchant,
            $application,
            $source,
        ));
    }

    /** 当前一笔在调用方的父单事务中创建，远端调用由事务外的 resumePayment() 完成。 */
    public function createCombinedChild(CombinedOrder $parent, PaymentMethod $method, array $quote): Order
    {
        $amount = (string) $quote['amount'];
        $number = $this->childNumber($parent);
        $data = array_merge($parent->order_snapshot, [
            'merchant_order_no' => $number, 'amount' => $amount, 'subtotal' => $amount,
            'shipping_fee' => '0.00', 'discount' => '0.00', 'tax' => '0.00', 'send_mail' => false,
            'payment_method_key' => null, 'notify_url' => $parent->notify_url,
            'return_url' => $parent->pay_url, 'cancel_url' => $parent->pay_url,
            'items' => [[
                'product_id' => $parent->order_no.'-'.$parent->next_sequence,
                'product_url' => $parent->pay_url,
                'product_name' => 'Payment '.$parent->next_sequence.' / '.$parent->merchant_order_no,
                'unit_price' => $amount, 'quantity' => 1,
            ]],
        ]);
        $result = $this->createOrderLocked($data, $parent->merchant, $parent->application, $parent->source, $parent, $method);

        return $result;
    }

    private function childNumber(CombinedOrder $parent): string
    {
        return $parent->merchant_order_no.'-S'.str_pad((string) $parent->next_sequence, 3, '0', STR_PAD_LEFT);
    }

    /** 调用方已锁定父单及同一父单的实付子单。人工收款保留身份和汇率，不继承网关或记账资料。 */
    public function createReceiptChild(CombinedOrder $parent, Order $paidChild, string $source): Order
    {
        $number = $this->childNumber($parent);
        $this->assertOrderNumberAvailable($parent->merchant_id, $number, $parent);

        return Order::createWithGeneratedIdentifiers([
            ...$paidChild->only([
                'customer_first_name', 'customer_last_name', 'customer_email', 'customer_phone',
                'shipping_address_line1', 'shipping_address_line2', 'shipping_city', 'shipping_state',
                'shipping_country', 'shipping_zip', 'original_exchange_rate', 'surcharge_percent',
                'surcharge_type', 'surcharge_amount', 'logistics_tracking_enabled', 'ad_params',
            ]),
            ...$parent->only([
                'merchant_id', 'application_id', 'payment_group_id', 'checkout_link_id', 'platform',
                'currency', 'converted_currency', 'exchange_rate', 'notify_url', 'webhook_version',
            ]),
            'combined_order_id' => $parent->id, 'combined_sequence' => $parent->next_sequence,
            'merchant_order_no' => $number, 'source' => Order::SOURCE_COMBINED_RECEIPT,
            'payment_method' => 'manual_'.$source, 'send_mail' => false,
            'original_amount' => $parent->remaining_amount, 'amount' => $parent->remaining_amount,
            'subtotal' => $parent->remaining_amount, 'shipping_fee' => '0.00', 'discount' => '0.00', 'tax' => '0.00',
            'converted_amount' => $parent->remaining_converted_amount, 'subtotal_converted' => $parent->remaining_converted_amount,
            'shipping_fee_converted' => '0.00', 'discount_converted' => '0.00', 'tax_converted' => '0.00',
            'surcharge_fee' => '0.00', 'settlement_amount' => '0.00', 'settlement_mode' => null,
            'status' => 'paid', 'normal_status' => 'paid', 'paid_at' => now(),
        ]);
    }

    public function resumePayment(Order $order): Order
    {
        $lockSeconds = max(600, (int) config('payment_gateway.creation_lock_seconds', 600),
            120 + OrderItemService::maximumRemotePreparationSeconds($order->items()->count()));
        Cache::lock("order-create:{$order->merchant_id}:{$order->merchant_order_no}", $lockSeconds)
            ->block(10, function () use ($order): void {
                $order->refresh();
                if ($order->combined_order_id) {
                    $method = PaymentMethod::query()->forMerchant($order->merchant_id)->find($order->payment_method_id);
                    if (! $method || ! $this->combinedRouter->supportsProductMode($method)) {
                        throw new CombinedPaymentException('COMBINE_PAYMENT_UNAVAILABLE');
                    }
                }
                $this->retryPayment($order, $order->merchant);
            });

        return $order->refresh();
    }

    private function createCombinedParent(array $data, Merchant $merchant, Application $application, PaymentGroup $group,
        string $source, array $rate, string $originalAmount, string $autoDiscount): CombinedOrder
    {
        $converted = bcmul((string) $data['amount'], (string) $rate['actual_rate'], 2);
        $snapshot = array_intersect_key($data, array_flip(array_merge((new Order)->getFillable(), ['items', 'group_key'])));
        $snapshot['logistics_tracking_enabled'] = (bool) $application->is_logistics_tracking_enabled;
        $parent = new CombinedOrder([
            'merchant_id' => $merchant->id, 'application_id' => $application->id, 'payment_group_id' => $group->id,
            'checkout_link_id' => $data['checkout_link_id'] ?? null, 'source' => $source, 'platform' => $data['platform'] ?? null,
            'order_no' => 'CMB'.strtoupper((string) Str::ulid()), 'merchant_order_no' => $data['merchant_order_no'],
            'currency' => $data['currency'], 'converted_currency' => 'USD', 'original_amount' => $originalAmount,
            'auto_discount' => $autoDiscount, 'amount' => $data['amount'], 'converted_amount' => $converted,
            'paid_amount' => '0.00', 'paid_converted_amount' => '0.00',
            'remaining_amount' => $data['amount'], 'remaining_converted_amount' => $converted,
            'exchange_rate' => $rate['actual_rate'], 'exchange_snapshot' => $rate, 'order_snapshot' => $snapshot,
            'status' => 'pending', 'version' => 0, 'next_sequence' => 1, 'webhook_version' => 2,
            'payment_link_token' => Order::generatePaymentLinkToken(), 'checkout_host' => parse_url(url('/'), PHP_URL_HOST),
            'checkout_origin' => rtrim(url('/'), '/'),
            'notify_url' => $data['notify_url'] ?? null, 'return_url' => $data['return_url'] ?? null,
            'cancel_url' => $data['cancel_url'] ?? null,
            'send_mail' => in_array($data['send_mail'] ?? null, ['Y', true], true),
            'expires_at' => PaymentLinkExpiry::expiresAt(now()),
        ]);

        return DB::transaction(function () use ($parent, $merchant): CombinedOrder {
            Merchant::query()->withoutGlobalScopes()->whereKey($merchant->id)->lockForUpdate()->firstOrFail();
            $group = PaymentGroup::query()->forMerchant($merchant->id)->where('is_active', true)
                ->lockForUpdate()->find($parent->payment_group_id);
            if (! $group || ! $group->is_combine_payment_enabled || $group->max_combined_amount === null
                || bccomp($group->max_combined_amount, '0', 2) <= 0) {
                throw new CombinedPaymentException('COMBINE_PAYMENT_UNAVAILABLE');
            }
            if (bccomp($parent->converted_amount, $group->max_combined_amount, 2) > 0) {
                throw new CombinedPaymentException('COMBINE_AMOUNT_LIMIT_EXCEEDED', 422);
            }
            $this->combinedRouter->quote($parent);
            $this->assertOrderNumberAvailable($merchant->id, $parent->merchant_order_no);
            if (Order::query()->forMerchant($merchant->id)->where('merchant_order_no', $parent->merchant_order_no)->exists()) {
                throw new OrderDetailsConflictException;
            }
            $prefix = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $parent->merchant_order_no).'-S%';
            $numbers = Order::query()->forMerchant($merchant->id)
                ->whereRaw("merchant_order_no LIKE ? ESCAPE '!'", [$prefix])->pluck('merchant_order_no');
            foreach ($numbers as $number) {
                if (preg_match('/^'.preg_quote($parent->merchant_order_no, '/').'-S[0-9]+$/u', $number)) {
                    throw new CombinedPaymentException('CHILD_NUMBER_CONFLICT');
                }
            }
            $parent->save();

            return $parent;
        }, 3);
    }

    private function assertOrderNumberAvailable(int $merchantId, string $number, ?CombinedOrder $parent = null): void
    {
        if (preg_match('/^(.+)-S[0-9]+$/u', $number, $matches)) {
            $owner = CombinedOrder::query()->forMerchant($merchantId)->where('merchant_order_no', $matches[1])->first();
            if ($owner && (! $parent || $owner->id !== $parent->id)) {
                throw new CombinedPaymentException('CHILD_NUMBER_CONFLICT');
            }
        }
    }

    private function createOrderLocked(
        array $data,
        Merchant $merchant,
        Application $application,
        string $source,
        ?CombinedOrder $parent = null,
        ?PaymentMethod $forcedMethod = null,
    ): Order|CombinedOrder {
        // 1. 幂等检查
        if ($parent === null) {
            $combined = CombinedOrder::query()->forMerchant($merchant->id)
                ->where('merchant_order_no', $data['merchant_order_no'])->first();
            if ($combined) {
                if ($combined->currency !== $data['currency']
                    || bccomp($combined->original_amount, (string) $data['amount'], 2) !== 0) {
                    throw new OrderDetailsConflictException;
                }

                return $combined;
            }
            $this->assertOrderNumberAvailable($merchant->id, (string) $data['merchant_order_no']);
        }
        $existing = Order::query()
            ->forMerchant($merchant->id)
            ->where('merchant_order_no', $data['merchant_order_no'])
            ->first();

        if ($existing) {
            if ($existing->currency !== $data['currency']
                || ! BigDecimal::of((string) ($existing->original_amount ?? $existing->amount))->isEqualTo((string) $data['amount'])) {
                throw new OrderDetailsConflictException;
            }

            if (blank($existing->pay_url)) {
                $this->retryPayment($existing, $merchant);
            }

            return $existing;
        }

        $data = array_replace($data, ShippingAddress::validatedOrderFields($data, $source, saved: $parent !== null));

        // 2. 金额公式铁律
        if (! Order::isAmountValid($data['subtotal'], $data['shipping_fee'], $data['discount'], $data['tax'],
            $data['amount'])) {
            $expected = bcadd(bcsub(bcadd((string) $data['subtotal'], (string) $data['shipping_fee'], 2),
                (string) $data['discount'], 2), (string) $data['tax'], 2);

            throw new AmountMismatchException($expected, (string) $data['amount']);
        }

        // 3. 商品明细小计校验
        $itemsSum = OrderItem::sumTotalPrice($data['items']);
        if (bccomp($itemsSum, (string) $data['subtotal'], 2) !== 0) {
            throw new OrderItemsMismatchException((string) $data['subtotal'], $itemsSum);
        }

        // 原始金额用于幂等校验；自动折扣仅在首次建单时生成，先于汇率和费用快照。
        $originalAmount = (string) $data['amount'];
        $autoDiscount = '0.00';
        $autoDiscountEnabled = $source === 'api' && isset($data['auto_discount_enabled'])
            ? $data['auto_discount_enabled'] : $application->is_auto_discount_enabled;
        if ($parent === null && $autoDiscountEnabled && bccomp($originalAmount, '0.01', 2) > 0) {
            $maxCents = bccomp($originalAmount, '200.00', 2) <= 0 ? 10 : 50;
            if (bccomp($originalAmount, '0.51', 2) < 0) {
                $maxCents = min($maxCents, (int) bcmul($originalAmount, '100', 0) - 1);
            }
            $autoDiscount = bcdiv((string) random_int(1, $maxCents), '100', 2);
            $data['discount'] = bcadd((string) $data['discount'], $autoDiscount, 2);
            $data['amount'] = bcsub($originalAmount, $autoDiscount, 2);
        }

        // 4. 回跳域名校验（notify_url / return_url / cancel_url），比对基准「二选一」：
        //    - 指定了 payment_method_key：跳过本步，三个回跳链接改由第 6 步
        //      resolveDesignatedPaymentMethod() 直接与该渠道绑定的 payment_methods.domain 比对，
        //      不再叠加应用域名校验（商户点名渠道时，回跳域名只以渠道 domain 为准）；
        //    - 未指定 payment_method_key：与本次下单所属应用绑定的 applications.website 比对
        //      （商户维度的 allowed_domains 白名单已废弃）。
        //    归一化规则统一走 normalizeHost()/isSameHost()（忽略大小写、www. 前缀、端口，
        //    兼容裸域名与带路径写法）。三个回跳地址均必填（CreateOrderRequest 已强制），
        //    与 resolveDesignatedPaymentMethod() 对称：空值同样视为不匹配而拒单；
        //    应用未绑定 website 时 $boundDomain 为空串，任一回跳地址都会判为不一致而拒单。
        //
        //    收款链接（source='checkout_link'）跳过这一步：notify_url 固定为空，
        //    return_url 和 cancel_url 由 CheckoutLinkOrderService 用链接绑定的商户域名
        //    （或平台默认域名）现场生成，指向本系统自己的路由。拿它们去比对 applications.website
        //    必然不一致——落地页本来就跑在商户自有域名上，而不是应用绑定的电商站点域名。
        //    这一步防的是"商户把回跳地址指到任意第三方站点"，而收款链接的地址由
        //    系统生成、商户改不了，风险本身不存在。
        //    关闭域名验证
        if (! filled($data['payment_method_key'] ?? null) && $source !== CheckoutLink::ORDER_SOURCE && false) {
            $boundDomain = (string) $application->website;
            foreach (['notify_url', 'return_url', 'cancel_url'] as $field) {
                if (! $this->isSameHost($data[$field] ?? null, $boundDomain)) {
                    throw new CallbackDomainNotAllowedException($field, (string) ($data[$field] ?? ''), $boundDomain);
                }
            }
        }

        // 5. 汇率 + 汇损快照。
        $rate = $parent?->exchange_snapshot ?? ExchangeRate::getRateWithSurcharge($data['currency'], 'USD');

        $convertedAmount = $parent ? $this->combinedRouter->convertedAmount($parent, (string) $data['amount'])
            : bcmul((string) $data['amount'], (string) $rate['actual_rate'], 2);
        $subtotalConverted = bcmul((string) $data['subtotal'], (string) $rate['actual_rate'], 2);
        $shippingFeeConverted = bcmul((string) $data['shipping_fee'], (string) $rate['actual_rate'], 2);
        $discountConverted = bcmul((string) $data['discount'], (string) $rate['actual_rate'], 2);
        $taxConverted = bcmul((string) $data['tax'], (string) $rate['actual_rate'], 2);
        $surchargeFee = bcmul((string) $data['amount'], (string) $rate['surcharge_amount'], 2);
        $storedExchangeRate = (string) $rate['actual_rate'];
        $storedSurchargePercent = $rate['surcharge_percent'];
        $storedSurchargeType = $rate['surcharge_type'];
        $storedSurchargeAmount = $rate['surcharge_amount'];
        $itemConvertRate = (string) $rate['actual_rate'];

        // 6. 锁定唯一支付方式。group_key 两种模式下都必填：即便商户点名了渠道，
        // 也仍然校验支付组存在且启用，并把组 ID 记在订单上（对账/统计口径不变）。
        $group = PaymentGroup::query()
            ->forMerchant($merchant->id)
            ->where('group_key', $data['group_key'])
            ->where('is_active', true)
            ->firstOrFail(); // 找不到组本身就是配置错误，直接抛 404 类异常由上层处理

        // 传了 payment_method_key 就直接用该渠道（不走组内路由、不查限额风控）；
        // 没传则在风控通过的渠道中按负载排序，选择第一名。
        // 7. 按渠道和商户费率保存财务快照；普通路由跳过手续费超过金额的候选。
        if ($parent === null && ! filled($data['payment_method_key'] ?? null)
            && $group->is_combine_payment_enabled && $this->combinedRouter->required(
                $group, $convertedAmount, bcmul((string) $data['amount'], (string) $rate['original_rate'], 2),
            )) {
            return $this->createCombinedParent($data, $merchant, $application, $group, $source, $rate, $originalAmount, $autoDiscount);
        }
        if ($forcedMethod !== null) {
            $paymentMethod = $forcedMethod;
            $financialSnapshot = $this->financialSnapshot($paymentMethod, $merchant, $convertedAmount);
        } elseif (filled($data['payment_method_key'] ?? null)) {
            $paymentMethod = $this->resolveDesignatedPaymentMethod($merchant, (string) $data['payment_method_key'], $data, applicationDomain: $application->website);
            $financialSnapshot = $this->financialSnapshot($paymentMethod, $merchant,
                $paymentMethod->payment_type === 'crypto' ? bcmul((string) $data['amount'], (string) $rate['original_rate'], 2) : $convertedAmount);
        } else {
            [$paymentMethod, $financialSnapshot] = $this->resolveGroupPaymentMethod($group, $merchant, $convertedAmount, [
                'merchant_order_no' => (string) $data['merchant_order_no'],
                'currency' => (string) $data['currency'],
                'amount' => (string) $data['amount'],
                'crypto_amount_usd' => bcmul((string) $data['amount'], (string) $rate['original_rate'], 2),
            ]);
        }

        if ($paymentMethod->payment_type === 'crypto') {
            $storedExchangeRate = $itemConvertRate = (string) $rate['original_rate'];
            $storedSurchargePercent = $storedSurchargeAmount = '0';
            $surchargeFee = '0.00';
            $convertedAmount = bcmul((string) $data['amount'], $itemConvertRate, 2);
            $subtotalConverted = bcmul((string) $data['subtotal'], $itemConvertRate, 2);
            $shippingFeeConverted = bcmul((string) $data['shipping_fee'], $itemConvertRate, 2);
            $discountConverted = bcmul((string) $data['discount'], $itemConvertRate, 2);
            $taxConverted = bcmul((string) $data['tax'], $itemConvertRate, 2);
        }

        // 是否要发送付款链接邮件：API 下单传 send_mail=Y 时为真；ManualOrderService
        // 手工建单固定传布尔 true（保持"手工建单必发"的既有行为）。落库而不是只在
        // 调用方内存里判断——后台订单详情页的"立即重发"按钮要按这个字段决定是否展示。
        $sendMail = in_array($data['send_mail'] ?? null, ['Y', true], true);

        // 8. 事务内创建订单 + 商品明细。
        $order = DB::transaction(function () use (
            $data,
            $merchant,
            $application,
            $source,
            $group,
            $paymentMethod,
            $rate,
            $convertedAmount,
            $subtotalConverted,
            $shippingFeeConverted,
            $discountConverted,
            $taxConverted,
            $surchargeFee,
            $sendMail,
            $financialSnapshot,
            $originalAmount,
            $autoDiscount,
            $storedExchangeRate,
            $storedSurchargePercent,
            $storedSurchargeType,
            $storedSurchargeAmount,
            $itemConvertRate,
            $parent,
        ) {
            Merchant::query()->withoutGlobalScopes()->whereKey($merchant->id)->lockForUpdate()->firstOrFail();
            $this->assertOrderNumberAvailable($merchant->id, (string) $data['merchant_order_no'], $parent);
            $lockedMethod = PaymentMethod::query()->forMerchant($merchant->id)->where('is_active', true)
                ->lockForUpdate()->find($paymentMethod->id);
            if ($parent !== null && $lockedMethod && ! $this->combinedRouter->supportsProductMode($lockedMethod)) {
                throw new CombinedPaymentException('COMBINE_PAYMENT_UNAVAILABLE');
            }
            if (! $lockedMethod || (! filled($data['payment_method_key'] ?? null)
                && ! $this->capacity->permits($lockedMethod, $convertedAmount))) {
                throw new NoAvailablePaymentMethodException($group->group_key);
            }
            $order = Order::createWithGeneratedIdentifiers([
                'merchant_id' => $merchant->id,
                'payment_type' => $paymentMethod->payment_type,
                'application_id' => $application->id,
                'payment_group_id' => $group->id,
                // 收款链接下单时由 CheckoutLinkOrderService 传入，其余来源为 null
                'checkout_link_id' => $data['checkout_link_id'] ?? null,
                'combined_order_id' => $parent?->id,
                'combined_sequence' => $parent?->next_sequence,
                'merchant_order_no' => $data['merchant_order_no'],
                'source' => $source,
                // 电商网站平台类型（API 下单必传；手工建单可选，没传就是 null）
                'platform' => $data['platform'] ?? null,
                'currency' => $data['currency'],
                'subtotal' => $data['subtotal'],
                'shipping_fee' => $data['shipping_fee'],
                'discount' => $data['discount'],
                'tax' => $data['tax'],
                'amount' => $data['amount'],
                'original_amount' => $originalAmount,
                'auto_discount' => $autoDiscount,
                'logistics_tracking_enabled' => $parent ? (bool) ($parent->order_snapshot['logistics_tracking_enabled'] ?? false) : (bool) $application->is_logistics_tracking_enabled,
                'converted_currency' => 'USD',
                'converted_amount' => $convertedAmount,
                'subtotal_converted' => $subtotalConverted,
                'shipping_fee_converted' => $shippingFeeConverted,
                'discount_converted' => $discountConverted,
                'tax_converted' => $taxConverted,
                'exchange_rate' => $storedExchangeRate,
                'original_exchange_rate' => $rate['original_rate'],
                'surcharge_percent' => $storedSurchargePercent,
                'surcharge_type' => $storedSurchargeType,
                'surcharge_amount' => $storedSurchargeAmount,
                'surcharge_fee' => $surchargeFee,
                ...$financialSnapshot,
                'customer_first_name' => $data['customer_first_name'],
                'customer_last_name' => $data['customer_last_name'],
                'customer_email' => $data['customer_email'],
                'customer_phone' => $data['customer_phone'],
                'shipping_address_line1' => $data['shipping_address_line1'],
                'shipping_address_line2' => $data['shipping_address_line2'] ?? null,
                'shipping_city' => $data['shipping_city'],
                'shipping_state' => $data['shipping_state'] ?? null,
                'shipping_country' => $data['shipping_country'],
                'shipping_zip' => $data['shipping_zip'],
                'payment_method' => $paymentMethod->method_code,
                'payment_method_id' => $paymentMethod->id,
                'designated_payment_method_key' => filled($data['payment_method_key'] ?? null) ? $data['payment_method_key'] : null,
                'customer_ip' => $data['customer_ip'] ?? null,
                'checkout_customer_ip' => $data['checkout_customer_ip'] ?? null,
                'user_agent' => $data['user_agent'] ?? null,
                'accept_language' => isset($data['accept_language'])
                    ? mb_substr((string) $data['accept_language'], 0, 255)
                    : null,
                'notify_url' => $data['notify_url'] ?? null,
                'webhook_version' => $parent?->webhook_version ?? ($group->is_combine_payment_enabled ? 2 : 1),
                'return_url' => $data['return_url'] ?? null,
                'cancel_url' => $data['cancel_url'] ?? null,
                'status' => 'pending',
                'remark' => $data['remark'] ?? null,
                'send_mail' => $sendMail,
                'ad_params' => $data['ad_params'] ?? null,
            ], 3, $paymentMethod);

            foreach ($data['items'] as $item) {
                $order->items()->create([
                    'product_sku' => $item['product_sku'] ?? null,
                    'product_id' => $item['product_id'],
                    'product_url' => $item['product_url'],
                    'product_name' => $item['product_name'],
                    'product_description' => $item['product_description'] ?? null,
                    'unit_price' => $item['unit_price'],
                    'quantity' => $item['quantity'],
                    'total_price' => bcmul((string) $item['unit_price'], (string) $item['quantity'], 2),
                    'converted_unit_price' => bcmul((string) $item['unit_price'], $itemConvertRate, 2),
                ]);
            }

            if ($order->payment_type === 'crypto') {
                $this->cryptoCheckout->initialize($order);
            }

            return $order;
        });

        // 建单提醒以本地订单保存成功为准，远端创建支付链接失败不影响提醒。
        if (DesignatedOrderCreated::shouldNotify($order)) {
            event(new DesignatedOrderCreated($order));
        }

        // 9. 调支付网关插件 /pay 远程创建支付订单，获取收银台支付链接。
        if ($parent === null) {
            $this->createPayment($order, $paymentMethod);
        }

        return $order;
    }

    /**
     * @return array{fee_percent_amount: string, fee_fixed_amount: string, settlement_amount: string, reserve_percent: string, reserve_days: int, refund_fee_snapshot: string, chargeback_fee_snapshot: string, settlement_mode: ?string, settlement_days: int}
     */
    private function financialSnapshot(PaymentMethod $method, Merchant $merchant, string $amountUsd): array
    {
        $snapshot = $this->financial->snapshot($method, $merchant, $amountUsd);

        if ($method->payment_type === 'crypto') {
            try {
                if (! CryptoCheckoutGuard::enabled() || ! CryptoNetworkPolicy::allowsCheckout($method, $merchant->id) || ! $method->configMap?->is_active) {
                    throw new \DomainException('Crypto checkout is disabled.');
                }
                $this->cryptoConfiguration->validate($method->only(['payment_type', 'config_map_id', 'config']), $method);
            } catch (\DomainException|ValidationException) {
                throw new PaymentMethodNotAvailableException($method->method_code);
            }

            return ['fee_percent_amount' => '0.00', 'fee_fixed_amount' => '0.00', 'settlement_amount' => '0.00',
                'reserve_percent' => '0', 'reserve_days' => 0, 'refund_fee_snapshot' => '0.00', 'chargeback_fee_snapshot' => '0.00',
                'settlement_mode' => null, 'settlement_days' => 0];
        }

        return $snapshot;
    }

    /**
     * @param  array<string, string>  $orderDetails
     * @return array{0: PaymentMethod, 1: array<string, int|string>}
     */
    private function resolveGroupPaymentMethod(PaymentGroup $group, Merchant $merchant, string $amountUsd, array $orderDetails): array
    {
        $amountError = null;
        $excludedMethodIds = [];

        while (true) {
            try {
                $method = $this->paymentService->resolvePaymentMethod($group, $amountUsd, $excludedMethodIds, $orderDetails);
            } catch (NoAvailablePaymentMethodException $error) {
                throw $amountError ?? $error;
            }

            try {
                return [$method, $this->financialSnapshot($method, $merchant,
                    $method->payment_type === 'crypto' ? ($orderDetails['crypto_amount_usd'] ?? $amountUsd) : $amountUsd)];
            } catch (MinimumAmountNotMetException $error) {
                $amountError = $error;
                $excludedMethodIds[] = (int) $method->id;
            }
        }
    }

    /** 后续提交重新校验原渠道，补建始终沿用原渠道及远端引用。 */
    private function retryPayment(Order $order, Merchant $merchant): void
    {
        $this->assertPaymentNotReplaced($order);
        if (filled($order->pay_url) || $order->paid_at !== null || ! in_array($order->status, ['pending', 'failed'], true)) {
            return;
        }

        $originalReference = $order->gatewayOrderReference();

        // 旧单和付款站可能都已保存原地址。同号重试不会采用这次请求里的新地址。
        ShippingAddress::validatedOrderFields(
            $order->only(['shipping_country', 'shipping_state', 'shipping_zip']),
            $order->source,
            saved: true,
        );

        if (filled($order->designated_payment_method_key)) {
            $method = $this->resolveDesignatedPaymentMethod(
                $merchant,
                $order->designated_payment_method_key,
                $order->only(['notify_url', 'return_url', 'cancel_url']),
                $order->payment_method_id,
                $order->application?->website,
            );
        } else {
            $group = PaymentGroup::query()->forMerchant($merchant->id)->withTrashed()->find($order->payment_group_id);

            if (! $group || ! $group->is_active || $group->trashed()) {
                throw new NoAvailablePaymentMethodException($group?->group_key ?? (string) $order->payment_group_id);
            }

            $previousMethodId = $order->payment_method_id ?? $order->paymentMethodConfig()?->id;

            if ($previousMethodId === null) {
                throw new NoAvailablePaymentMethodException($group->group_key);
            }

            $otherMethodIds = $group->paymentMethods()
                ->where('payment_methods.id', '!=', $previousMethodId)
                ->pluck('payment_methods.id')->map(fn ($id): int => (int) $id)->all();
            $method = $this->paymentService->resolvePaymentMethod(
                $group,
                (string) $order->converted_amount,
                $otherMethodIds,
                OrderTelegramSummary::details($order),
            );

            if ($method->id !== (int) $previousMethodId) {
                throw new NoAvailablePaymentMethodException($group->group_key);
            }
        }

        if ($order->payment_method_id === null && ! $this->restorePaymentMethodAssociation($order, $method)) {
            if (filled($order->pay_url) || $order->paid_at !== null
                || ! in_array($order->status, Order::NEVER_PAID_STATUSES, true)) {
                return;
            }

            throw new PaymentGatewayException('建单失败，请重试');
        }

        $order->refresh();

        if (filled($order->pay_url) || $order->paid_at !== null || ! in_array($order->status, ['pending', 'failed'], true)) {
            return;
        }

        if ($order->gatewayOrderReference() !== $originalReference || $order->payment_method_id !== $method->id) {
            throw new PaymentGatewayException('建单失败，请重试');
        }

        $this->createPayment($order, $method);
    }

    /** 仅补齐历史订单缺少的原渠道关联，不改变编号、财务快照或匹配商品。 */
    private function restorePaymentMethodAssociation(Order $order, PaymentMethod $method): bool
    {
        $oldReference = $order->gatewayOrderReference();
        $restored = DB::transaction(function () use ($order, $method, $oldReference): bool {
            $locked = Order::query()->forMerchant($order->merchant_id)->lockForUpdate()->findOrFail($order->id);

            if ($locked->gatewayOrderReference() !== $oldReference || $locked->payment_method_id !== null
                || $locked->paid_at !== null || filled($locked->pay_url)
                || ! in_array($locked->status, ['pending', 'failed'], true)) {
                return false;
            }

            $locked->update([
                'payment_method_id' => $method->id,
                'payment_method' => $method->method_code,
            ]);

            return true;
        }, 3);

        $order->refresh();

        return $restored;
    }

    /** 网关建单失败后立即停止，不在同一请求内切换渠道。 */
    private function createPayment(Order $order, ?PaymentMethod $method): void
    {
        if ($order->payment_type === 'crypto' && $method?->payment_type === 'crypto') {
            return;
        }
        if ($order->payment_type !== 'fiat' || ($method && $method->payment_type !== 'fiat')) {
            throw new PaymentMethodNotAvailableException((string) ($method?->method_code ?? $order->payment_method));
        }

        if (filled($order->pay_url) || $order->paid_at !== null || ! in_array($order->status, ['pending', 'failed'], true)) {
            return;
        }

        $reference = $order->gatewayOrderReference();

        try {
            $this->createRemotePayment($order, $method);
        } catch (PaymentGatewayException|OrderItemPreparationException $error) {
            $order->refresh();

            if (filled($order->pay_url) || $order->paid_at !== null
                || ! in_array($order->status, Order::NEVER_PAID_STATUSES, true)) {
                return;
            }

            if ($method !== null) {
                $this->paymentMethodFailureService->recordFailure($order, $method, $reference);
            }

            throw new PaymentGatewayException('建单失败，请重试', previous: $error);
        }

        if ($method !== null) {
            $this->paymentMethodFailureService->recordSuccess($order, $method, $reference);
        }
    }

    /**
     * API 下单显式指定支付渠道（payment_method_key 取 payment_methods.method_code，全局唯一）。
     *
     * 与支付组路由（PaymentService::resolvePaymentMethod）的区别：
     *   1. 跳过组内负载排序和单笔/当日金额/当日笔数/当月金额这些风控阈值——
     *      商户点名用哪个渠道就用哪个；
     *   2. 作为跳过风控的对价，强制要求 notify_url / return_url / cancel_url 三个地址
     *      都存在，且域名都与该渠道绑定的电商网站域名（payment_methods.domain）一致，
     *      任一缺失或不匹配都直接拒单，避免"指定渠道"被当成任意站点收款的口子。
     *      （此时第 4 步的"回跳域名 = 应用绑定域名 applications.website"校验会跳过，
     *       回跳域名只以本渠道的 payment_methods.domain 为准，二者是"二选一"而非叠加。）
     *
     * 渠道必须属于当前商户且处于启用状态；不要求它一定挂在 group_key 对应的支付组里
     * （group_key 只用于校验归属并记录到订单上）。
     *
     * @param  array  $data  下单数据，这里只取 notify_url / return_url / cancel_url
     *
     * @throws PaymentMethodNotAvailableException
     * @throws PaymentMethodDomainMismatchException
     */
    private function resolveDesignatedPaymentMethod(Merchant $merchant, string $methodKey, array $data, ?int $methodId = null, ?string $applicationDomain = null): PaymentMethod
    {
        // method_code 虽然已是全局唯一、单独就能定位记录，这里依然必须叠加商户过滤：
        // 这是一道授权边界，不能让 A 商户传别家的 payment_method_key 就用上别家的渠道收款。
        // 走 forMerchant 而不是全局 Scope：一来 API 上下文没有登录用户（见 BelongsToMerchant
        // 注释），二来它会连"分配给本商户的系统级支付方式"一并算进可用范围。
        $method = PaymentMethod::query()
            ->forMerchant($merchant->id)
            ->when(
                $methodId !== null,
                fn (Builder $query): Builder => $query->whereKey($methodId),
                fn (Builder $query): Builder => $query->where('method_code', $methodKey),
            )
            ->where('is_active', true)
            ->first();

        if (! $method || ($method->payment_type === 'crypto' && (! CryptoCheckoutGuard::enabled() || ! CryptoNetworkPolicy::allowsCheckout($method, $merchant->id)))) {
            throw new PaymentMethodNotAvailableException($methodKey);
        }

        $boundDomain = $method->payment_type === 'crypto' ? $applicationDomain : $method->domain;
        foreach (['notify_url', 'return_url', 'cancel_url'] as $field) {
            $url = (string) ($data[$field] ?? '');

            if (! $this->isSameHost($url, $boundDomain)) {
                throw new PaymentMethodDomainMismatchException($field, $url, $methodKey, (string) $boundDomain);
            }
        }

        return $method;
    }

    /**
     * 调支付网关插件 POST /pay 在站点侧远程创建支付订单，把返回的收银台地址（pay_url）
     * 与 WordPress 订单 ID 回填到本地订单。用站点的 WooCommerce REST API 密钥（Consumer Key / Secret）做 Basic Auth。
     *
     * 远程创建前按支付方式的商品匹配模式准备一份明细（存 order_matched_items，
     * 与商户下单时传的真实明细分开存放），把明细同步给 WordPress：
     *   - 同站点直连：回跳地址与支付方式站点同域名时，商户商品本来就在该站点上，
     *     任何匹配模式都不走，直接用下单明细发起支付；
     *   - MATCH / VIRTUAL：按订单商品金额从站点商品变体贪心凑单（matchItems）；
     *   - CREATE：逐条按订单明细找同价商品，找不到就复制一份改价并在站点上
     *     同步创建同价商品（createItems，/pay 需要真实的商品 ID / 链接）；
     *   - COPY：先用商户关键词替换表洗一遍商品名，逐条按订单明细找同名同价商品，
     *     找不到就复制一份改名改价并在站点上同步创建（copyItems，同样需要同步完成）。
     * MATCH / VIRTUAL 的超额计入订单 subtotal 和 discount，应付金额保持不变。
     *
     * 插件对同一 s_order_id（传系统订单号）幂等，失败重试安全。
     *
     * @throws PaymentGatewayException 站点地址/WooCommerce REST API 密钥未配齐，或插件返回业务错误。
     */
    private function createRemotePayment(Order $order, ?PaymentMethod $paymentMethod): void
    {
        if (! $paymentMethod) {
            throw new PaymentGatewayException('订单锁定的支付方式已不存在，无法远程创建支付订单', -1);
        }
        if ($order->combined_order_id && ! $this->combinedRouter->supportsProductMode($paymentMethod)) {
            throw new CombinedPaymentException('COMBINE_PAYMENT_UNAVAILABLE');
        }

        $paymentMethod->loadMissing('configMap');
        $tag = $paymentMethod->configMap?->payment_config_tag;

        if (blank($tag)) {
            throw new PaymentGatewayException("支付方式 {$paymentMethod->method_code} 未关联配置模板（或未填写支付类型标签），无法远程创建支付订单",
                -1);
        }

        if (blank($paymentMethod->domain) || blank($paymentMethod->domain_client_id) || blank($paymentMethod->domain_client_sk)) {
            throw new PaymentGatewayException("支付方式 {$paymentMethod->method_code} 未配齐站点域名/WooCommerce REST API 密钥，无法远程创建支付订单",
                -1);
        }

        // 同站点直连：下单回跳地址与支付方式配置的 WordPress 站点同域名时，
        // 商户商品本来就在这个站点上，任何匹配模式都不走，
        // 直接把下单明细复制为匹配明细发起支付。
        $mode = (string) ($paymentMethod->product_match_mode ?: PaymentMethod::MODE_MATCH);

        $reusableCreated = in_array($mode, [PaymentMethod::MODE_CREATE, PaymentMethod::MODE_COPY], true)
            ? $order->matchedItems()->where('auto_created', true)->get()
            : null;

        // 原始明细不随匹配修改，还原目标小计及匹配前折扣（含自动折扣），避免重试累计。
        $originalSubtotal = $order->items()->get()->reduce(
            fn (string $sum, OrderItem $item) => bcadd($sum, (string) $item->total_price, 2), '0.00'
        );
        $previousOverflow = bcsub((string) $order->subtotal, $originalSubtotal, 2);
        $originalDiscount = bcsub((string) $order->discount, $previousOverflow, 2);

        $matched = match (true) {
            ! $order->combined_order_id && $this->isSameSite($order, $paymentMethod) => $this->directItems($order),
            $mode === PaymentMethod::MODE_MATCH,
            $mode === PaymentMethod::MODE_VIRTUAL => $this->orderItemService->matchItems($paymentMethod, $originalSubtotal,
                (string) $order->exchange_rate),
            $mode === PaymentMethod::MODE_CREATE => $this->orderItemService->createItems($paymentMethod, $order, $reusableCreated),
            $mode === PaymentMethod::MODE_COPY => $this->orderItemService->copyItems($paymentMethod, $order, $reusableCreated),
            default => throw new PaymentGatewayException("支付方式 {$paymentMethod->method_code} 的商品匹配模式 {$mode} 尚未实现，无法远程创建支付订单",
                -1),
        };

        $discount = bcadd($originalDiscount, $matched['overflow'], 2);

        // 发票号与订单主题随支付方式配置生成，落库后随 payload 一并同步给 WordPress。
        $invoiceNumber = $this->buildInvoiceNumber($order, $paymentMethod);
        $subject = $this->buildSubject($order, $paymentMethod);
        $allowReturnedSource = $this->resolveAllowReturnedSource($order, $paymentMethod);

        $order->update([
            'subtotal' => $matched['subtotal'],
            'discount' => $discount,
            'subtotal_converted' => bcmul($matched['subtotal'], (string) $order->exchange_rate, 2),
            'discount_converted' => bcmul($discount, (string) $order->exchange_rate, 2),
            // 折扣已并入 discount，旧的独立折扣字段归零，避免网关重复抵扣。
            'matched_discount' => '0.00',
            'invoice_number' => $invoiceNumber,
            'subject' => $subject,
        ]);

        // 先清掉旧的匹配明细，保证幂等补单重试时不会残留上一次的匹配结果。
        $order->matchedItems()->delete();

        foreach ($matched['items'] as $matchedItem) {
            $order->matchedItems()->create([
                'product_sku' => $matchedItem['product_sku'],
                'product_id' => $matchedItem['product_id'],
                'product_url' => $matchedItem['product_url'],
                'product_name' => $matchedItem['product_name'],
                'product_description' => $matchedItem['product_description'],
                'unit_price' => $matchedItem['unit_price'],
                'quantity' => $matchedItem['quantity'],
                'total_price' => $matchedItem['total_price'],
                'converted_unit_price' => $matchedItem['converted_unit_price'],
                // CREATE 模式扩展字段（匹配/直连分支不携带，落默认值）。
                'source_variation_id' => $matchedItem['source_variation_id'] ?? null,
                'auto_created' => $matchedItem['auto_created'] ?? false,
            ]);
        }

        $payload = [
            's_order_id' => $order->gatewayOrderReference(),
            // 按客户原始币种收款（订单上的原币种金额）
            'amount' => (float) $order->amount,
            'subtotal' => (float) $order->subtotal,
            'currency' => $order->currency,
            'payment_method' => $tag,
            // 发票号与订单主题（invoice 前缀 / 虚拟商品前缀拼接系统订单号）
            'invoice_number' => $order->invoice_number,
            'subject' => $order->subject,
            // 支付方式的商品匹配模式作为交易类型透传给商城系统
            'trans_type' => $mode,
            // 是否允许支付完成后返回源站，Y/N；platform=invoice 强制 N，优先级高于支付方式配置。
            'allow_returned_source' => $allowReturnedSource,
            'callback_url' => url('/api/webhooks/payment-gateway/status'),
            // TODO: 支付状态回调路由（PaymentGatewayWebhookController）待实现
            'return_url' => $order->return_url ?: url('/payment/'.$order->payment_link_token),
            'cancel_url' => $order->cancel_url ?: url('/payment/'.$order->payment_link_token),
            'customer' => [
                'name' => trim($order->customer_first_name.' '.$order->customer_last_name),
                'email' => $order->customer_email,
                'phone' => $order->customer_phone,
            ],
            // 本系统只采集收货地址，账单地址与收货地址同值。
            'billing_address' => $address = ShippingAddress::normalize([
                'country' => $order->shipping_country,
                'state' => $order->shipping_state,
                'city' => $order->shipping_city,
                'address' => trim($order->shipping_address_line1.' '.$order->shipping_address_line2),
                'zip' => $order->shipping_zip,
            ]),
            'shipping_address' => $address,
            // 商品明细用匹配/创建/直连结果（而非商户下单时传的明细）同步给 WordPress。
            'items' => collect($matched['items'])->map(fn (array $matchedItem) => [
                'sku' => $matchedItem['product_sku'],
                'product_id' => $matchedItem['product_id'],
                'product_url' => $matchedItem['product_url'],
                'name' => $matchedItem['product_name'],
                'quantity' => (int) $matchedItem['quantity'],
                'price' => (float) $matchedItem['unit_price'],
            ])->all(),
            'shipping_fee' => (float) $order->shipping_fee,
            'tax_fee' => (float) $order->tax,
            // 总折扣：商户折扣、应用自动折扣和匹配商品溢出（订单原币种）
            'discount_fee' => (float) $order->discount,
        ];

        if ($order->checkout_customer_ip !== null) {
            $payload['customer_ip'] = $order->checkout_customer_ip;
        }

        // 优先引用已注册的网关配置（见「同步支付配置」按钮）；尚未同步过时退化为内联明文配置。
        if (filled($paymentMethod->payment_config_id)) {
            $payload['gateway_config_id'] = (int) $paymentMethod->payment_config_id;
        } else {
            $payload['gateway_config'] = [$tag => (array) $paymentMethod->config];
        }

        $result = $this->paymentGateway
            ->withConnection(
                rtrim((string) $paymentMethod->domain, '/').'/wp-json/payment-plugin/v1',
                (string) $paymentMethod->domain_client_id,
                (string) $paymentMethod->domain_client_sk,
            )
            ->createPayment($payload, $order);

        DB::transaction(function () use ($order, $paymentMethod, $payload, $result): void {
            $locked = Order::query()->forMerchant($order->merchant_id)->lockForUpdate()->findOrFail($order->id);

            if ($locked->gatewayOrderReference() !== $payload['s_order_id'] || $locked->payment_method_id !== $paymentMethod->id) {
                throw new PaymentGatewayException('订单已切换到其他支付尝试，忽略旧网关响应');
            }

            $this->assertPaymentNotReplaced($locked);
            $order->update([
                'pay_url' => $result['pay_url'],
                'wp_order_id' => $result['wp_order_id'] ?? $locked->wp_order_id,
            ]);
        }, 3);
        $order->refresh();
    }

    /** 被人工尾款替代的子单不能补建或回填旧的付款链接。 */
    private function assertPaymentNotReplaced(Order $order): void
    {
        if ($order->combined_order_id && CombinedReceipt::forMerchant($order->merchant_id)
            ->where('combined_order_id', $order->combined_order_id)->where('original_order_id', $order->id)->exists()) {
            throw new CombinedPaymentException('COMBINE_NOT_PAYABLE');
        }
    }

    /**
     * 发票号：支付方式 invoice 前缀 _ 系统订单号；前缀为空时只用系统订单号，
     * 去掉所有空白字符后统一转大写（WordPress 侧对发票号格式有要求）。
     */
    private function buildInvoiceNumber(Order $order, PaymentMethod $paymentMethod): string
    {
        $prefix = (string) preg_replace('/\s+/u', '', (string) $paymentMethod->invoice_prefix);
        $raw = $prefix === '' ? (string) $order->order_no : $prefix.'_'.$order->order_no;

        return mb_strtoupper((string) preg_replace('/\s+/u', '', $raw));
    }

    /**
     * 订单主题：支付方式虚拟商品前缀拼接系统订单号。
     */
    private function buildSubject(Order $order, PaymentMethod $paymentMethod): string
    {
        return trim((string) $paymentMethod->virtual_product_prefix).' '.$order->order_no;
    }

    /**
     * 是否允许支付完成后返回源站（商城系统字段 allow_returned_source，Y/N）。
     * platform=invoice 的订单强制不允许返回源站，优先级高于支付方式的 allow_returned_source 配置。
     */
    private function resolveAllowReturnedSource(Order $order, PaymentMethod $paymentMethod): string
    {
        if ($order->combined_order_id) {
            return 'Y';
        }

        if ($order->platform === Order::PLATFORM_INVOICE || $order->platform == Order::PLATFORM_INVOICE) {
            return 'N';
        }

        return $paymentMethod->allow_returned_source ? 'Y' : 'N';
    }

    /**
     * 同站点直连的匹配明细：商户商品本来就在支付方式的 WordPress 站点上，
     * 直接把下单明细原样复制为匹配明细，不做任何匹配/创建。
     * 结构与 matchItems() 返回一致。
     */
    private function directItems(Order $order): array
    {
        $items = $order->items()->get()->map(fn (OrderItem $item) => [
            'product_sku' => $item->product_sku,
            'product_id' => $item->product_id,
            'product_url' => $item->product_url,
            'product_name' => $item->product_name,
            'product_description' => $item->product_description,
            'unit_price' => (string) $item->unit_price,
            'quantity' => (int) $item->quantity,
            'total_price' => (string) $item->total_price,
            'converted_unit_price' => number_format((float) $item->converted_unit_price, 2, '.', ''),
            'source_variation_id' => null,
            'auto_created' => false,
        ])->all();

        return ['items' => $items, 'subtotal' => array_reduce($items, fn (string $sum, array $item) => bcadd($sum, $item['total_price'], 2), '0.00'), 'overflow' => '0'];
    }

    /**
     * 订单回跳地址与支付方式的 WordPress 站点是否同一域名。
     * 比较规则见 normalizeHost()；任一地址缺失或域名解析不出来则视为不同站点。
     */
    private function isSameSite(Order $order, PaymentMethod $paymentMethod): bool
    {
        if (blank($order->return_url) || blank($paymentMethod->domain)) {
            return false;
        }

        return $this->isSameHost($order->return_url, $paymentMethod->domain);
    }

    /**
     * 两个地址（完整 URL 或域名）是否指向同一站点。解析不出主机名一律视为不同站点。
     */
    private function isSameHost(?string $url, ?string $domain): bool
    {
        $urlHost = $this->normalizeHost($url);
        $siteHost = $this->normalizeHost($domain);

        return $urlHost !== '' && $urlHost === $siteHost;
    }

    /**
     * 提取并归一化主机名：转小写、去掉 www. 前缀与端口号。
     * 兼容只填裸域名（example.com）或带路径（https://example.com/shop）的写法——
     * 没有 scheme 时 parse_url 会把整串当成 path 取不到 host，这里手动剥一次。
     */
    private function normalizeHost(?string $value): string
    {
        $value = trim((string) $value);

        if ($value === '') {
            return '';
        }

        $host = parse_url($value, PHP_URL_HOST);

        if (blank($host)) {
            $host = explode('/', str_replace(['https://', 'http://'], '', strtolower($value)))[0];
        }

        $host = strtolower(trim(explode(':', (string) $host)[0]));

        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }
}
