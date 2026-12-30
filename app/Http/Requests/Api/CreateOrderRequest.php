<?php

namespace App\Http\Requests\Api;

use App\Models\Order;
use App\Support\ShippingAddress;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;

/**
 * 对应 6.1 节的请求体结构。app_id / sign 已经由 ApiAuthentication 中间件
 * 验证过了，这里不重复校验其格式，只校验业务字段。
 *
 * 金额公式（amount = subtotal + shipping_fee - discount + tax）不在这里校验
 * ——那是 2.1 节的"铁律"，交给 Order::isAmountValid() 在 OrderCreationService
 * 里统一处理，理由是：那条校验失败需要走专门的 AMOUNT_MISMATCH 错误码，
 * 和普通的字段格式校验（这里用的是标准校验失败响应）不是一回事，
 * 混在一起会让 API 的错误响应格式不一致。
 *
 * 同理，指定支付渠道（payment_method_key）时的"回跳地址必须落在该渠道绑定的
 * 电商网站域名上"也不在这里校验——那需要先把支付方式查出来，属于业务规则，
 * 在 OrderCreationService 里做，走专门的 PAYMENT_METHOD_DOMAIN_MISMATCH 错误码。
 * 这里只保证"指定渠道时三个回跳地址必须传"这个纯格式约束。
 */
class CreateOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        // 鉴权已经在 ApiAuthentication 中间件里做完了（App-ID+签名），
        // 走到这里说明请求已经通过验证，直接放行。
        return true;
    }

    public function rules(): array
    {
        return [
            'merchant_order_no' => ['required', 'string', 'max:64'],
            // 电商网站平台类型枚举，合法值由系统配置 order.platforms（JSON 数组）
            // 动态维护，不在列表内直接拒单（走标准 422 校验错误）。
            'platform' => ['required', 'string', 'max:50', Rule::in(Order::supportedPlatforms())],
            'currency' => ['required', 'string', 'size:3'],
            'group_key' => ['required', 'string', 'max:50'],
            // 指定支付渠道（取值为 payment_methods.method_code，全局唯一）：
            // 传了就直接用这个渠道收款，跳过支付组内的加权分配与单笔/日/月限额风控；
            // 不传则维持原逻辑，由 PaymentService 按组路由。两种模式下 group_key 都必填。
            'payment_method_key' => ['nullable', 'string', 'max:50'],
            'subtotal' => ['required', 'numeric', 'min:0'],
            'shipping_fee' => ['required', 'numeric', 'min:0'],
            'discount' => ['required', 'numeric', 'min:0'],
            'auto_discount' => ['nullable', 'boolean'],
            'tax' => ['required', 'numeric', 'min:0'],
            'amount' => ['required', 'numeric', 'min:0'],

            'customer.first_name' => ['required', 'string', 'max:100'],
            'customer.last_name' => ['required', 'string', 'max:100'],
            'customer.email' => ['required', 'email', 'max:255'],
            'customer.phone' => ['nullable', 'string', 'max:30'],
            'customer_ip' => ['bail', 'nullable', 'string', 'max:45', 'ip'],

            'shipping_address.line1' => ['required', 'string', 'max:255'],
            'shipping_address.line2' => ['nullable', 'string', 'max:255'],
            'shipping_address.city' => ['required', 'string', 'max:100'],
            'shipping_address.state' => ['nullable', 'string', 'max:100'],
            'shipping_address.country' => ['required', 'string', 'size:2'],
            'shipping_address.zip' => ['nullable', 'string', 'max:20'],
            'shipping_address.postal_code' => ['nullable', 'string', 'max:20'],

            'items' => ['required', 'array', 'min:1'],
            'items.*.product_sku' => ['nullable', 'string', 'max:64'],
            // 商品唯一标识与商品页链接：下单必填，用于后续商品匹配/对账。
            'items.*.product_id' => ['required', 'string', 'max:64'],
            'items.*.product_url' => ['required', 'url', 'max:500'],
            'items.*.product_name' => ['required', 'string', 'max:255'],
            'items.*.product_description' => ['nullable', 'string'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],

            // 三个回跳地址无条件必填（无论是否指定 payment_method_key），域名一致性
            // 在 OrderCreationService 里校验：未指定渠道时比对 applications.website，
            // 指定渠道时比对 payment_methods.domain。缺任何一个都在此拦成 422 校验错误。
            'notify_url' => ['required', 'url', 'max:500'],
            'return_url' => ['required', 'url', 'max:500'],
            'cancel_url' => ['required', 'url', 'max:500'],

            // 是否给客户发送付款链接邮件：Y 发送，N（或不传）不发送。
            'send_mail' => ['nullable', 'string', Rule::in(['Y', 'N'])],

            // 广告追踪参数：通用透传，按广告平台分 key（如 meta/google/tiktok），
            // 系统不解析里面的具体字段，原样落库、原样转发给对应平台的转化 API
            // （见 OrderPaymentStatusService -> AdConversionService）。只要传了某个
            // 平台的参数、且该平台在后台配置了转化 API 凭证，就会触发转化通知，
            // 与支付方式是否允许返回源站无关。
            'ad_params' => ['nullable', 'array'],
        ];
    }

    public function validationData(): array
    {
        return array_replace(parent::validationData(), [
            'auto_discount' => $this->json('auto_discount'),
            'customer_ip' => $this->json('customer_ip'),
            'shipping_address' => $this->json('shipping_address'),
        ]);
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $address = $this->json('shipping_address');
                if (! is_array($address)) {
                    return;
                }

                foreach (ShippingAddress::errors($address, validatePostalCode: false) as $field => $message) {
                    $key = 'shipping_address.'.$field;
                    $validator->errors()->forget($key);
                    $validator->errors()->add($key, $message);
                }
            },
        ];
    }

    /**
     * 展平客户与收货信息，商城上报的客户 IP 和历史 API 连接信息独立保存。
     */
    public function toOrderCreationData(): array
    {
        $validated = $this->validated();
        $address = ShippingAddress::normalize($validated['shipping_address']);
        $autoDiscountEnabled = isset($validated['auto_discount']) ? (bool) $validated['auto_discount'] : null;
        unset($validated['auto_discount']);

        return array_merge($validated, [
            'auto_discount_enabled' => $autoDiscountEnabled,
            'customer_first_name' => $validated['customer']['first_name'],
            'customer_last_name' => $validated['customer']['last_name'],
            'customer_email' => $validated['customer']['email'],
            'customer_phone' => $validated['customer']['phone'] ?? null,
            'shipping_address_line1' => $validated['shipping_address']['line1'],
            'shipping_address_line2' => $validated['shipping_address']['line2'] ?? null,
            'shipping_city' => $validated['shipping_address']['city'],
            'shipping_state' => $address['state'] ?? null,
            'shipping_country' => $address['country'],
            'shipping_zip' => $address['zip'],
            'checkout_customer_ip' => $validated['customer_ip'] ?? null,
            'customer_ip' => $this->ip(),
            'user_agent' => $this->userAgent(),
            'accept_language' => $this->header('Accept-Language'),
        ]);
    }

    /**
     * 覆盖默认的校验失败响应，统一成本系统的 API 错误格式
     * （{code, msg}，与 ApiAuthentication 中间件的错误格式保持一致）。
     */
    protected function failedValidation(Validator $validator)
    {
        throw new HttpResponseException(
            response()->json([
                'code' => 422,
                'msg' => $validator->errors()->first('shipping_address.*') ?: 'Validation failed',
                'errors' => $validator->errors(),
            ], 422)
        );
    }
}
