# 收款链接（Checkout Link）

商户在后台创建一条可反复使用的收银链接，挂在广告、邮件或社交媒体上。客户打开后填写联系方式与收货地址，系统当场建单，按「自动跳转到付款页面」配置自动进入支付网关或展示付款链接。该开关默认开启，已有链接保持自动跳转；关闭后客户点击付款地址或按钮继续付款。

---

## ⚠️ 先分清两个"付款链接"

系统里有两个名字相近、完全不同的东西：

| | `orders.payment_link_token` | **收款链接**（本文） |
|---|---|---|
| 归属 | 挂在**订单**上 | 独立对象，**先有链接后有订单** |
| 产生方式 | 下单成功后系统生成，邮件发给客户 | 商户在后台手动创建 |
| 复用 | 一次性，绑死一笔订单 | 可被任意多个客户反复打开 |
| 页面 | `/payment/{token}` | `/c/{slug}` |
| 代码 | `PaymentPageController`、`SendPaymentLinkJob` | `CheckoutLinkController`、`CheckoutLinkOrderService` |

代码里一律用 `checkout_link` 命名，不要写成 `payment_link`。

---

## 一、创建一条收款链接

在后台「支付设置 → 收款链接」创建或编辑链接。宽屏左侧是基本信息、收款金额和更多设置，右侧是支付组与支持的国家和地区。手机上各区块依次排列，顶部保留创建或保存按钮。

### 基本信息

| 字段 | 说明 |
|---|---|
| 所属商户 | 创建时选择。保存后不能改到其他商户 |
| 应用 | 决定订单归属哪个应用，以及用它的邮件/广告平台凭证 |
| 支付组 | 点击「添加支付组」，可按组名或标识搜索，勾选后点击「完成」。点选已添加的组可指定默认组。只配置默认组时不显示客户选择区。选择区有多个可用组时，客户必须点选一个。组内通道仍按权重与风控自动锁定 |
| 内部名称 | 供后台管理链接使用 |
| 客户看到的标题 | 显示在收款页顶部，如 `TV box - model 209343 checkout` |
| Logo | 显示在收款页顶部，也用作未设置 Logo 的支付组的备用图片 |
| 自有域名 | 可选。只列出已验证且证书生效的域名，留空则用平台默认域名 |
| 支持的国家和地区 | 勾选洲名可全选该洲，展开或搜索后可单独取消部分国家。各洲独立计数，取消整洲不影响其他洲。清空所有选择后，恢复支持全部 249 个国家和地区 |

展开「更多设置」可配置自有域名、Logo、客户提示、地址建议和自动跳转。

例如，勾选「欧洲」，再展开取消德国和法国，欧洲会显示 49 / 51，并列出已排除的两国。可按国家名称或两位代码搜索。搜索只过滤显示结果，点击洲名旁的「全选」仍会选中整个洲。保存后，客户只能填写所选范围内的收货地址。

在「支付组」的创建或编辑页，可点选 PayPal、Credit Card、BTC、LTC、ETH、USDT ERC20 或 USDT TRC20，也可选「自定义上传」（建议用 320 × 120 透明 PNG，最大 2 MB）。选择「不设置」时，收款页选择区优先显示链接 Logo，链接也没有 Logo 时显示组名。更换图片不会改变组内支付渠道。

> 应用和支付组都直属商户、彼此没有关联，不存在级联过滤。

### 金额与币种

- **币种是单值**，客户不能在页面上切换。一条链接只收一种币种。
- **金额模式**二选一：
  - `固定金额`：客户不能更改金额。未添加商品时由商户填写，添加商品后自动计算。
  - `客户输入`：并排填写金额下限和上限，客户在该区间内自行输入金额。此模式隐藏商品明细、运费、税费和折扣。

添加商品或设置非零运费、税费、折扣后，表单仅提供「固定金额」。需要改为「客户输入」时，先移除所有商品并将这三项费用归零，再切换模式和保存。

### 商品明细（可选）

创建和编辑时都可添加商品名称、图片、单价和数量。添加第一件商品后，固定金额变为只读。修改单价、数量、运费、税费或折扣，金额会实时更新。

**固定金额 = Σ(单价 × 数量) + 运费 + 税费 − 折扣**

金额最多保留两位小数，数量须为正整数。合计必须大于零，商品小计和合计均不能超出可收款范围。保存时服务端按明细重新计算，下单时 `OrderCreationService` 仍会核对金额。

移除最后一件商品后可手动填写固定金额。无商品时，下单会把整个固定金额作为商品小计，单列费用可能导致金额核对失败。此时请将费用计入固定金额，并把运费、税费、折扣都设为零。

### ⚠️ 商品明细和电商站点的关系

链接上配的商品**不一定**就是同步给电商站点的商品，取决于所选支付组里命中的支付方式的**商品匹配模式**：

| 匹配模式 | 链接上配的商品去了哪 |
|---|---|
| `MATCH` / `VIRTUAL` | 只用于**收款页展示**和本地 `order_items`。同步给站点的是 `OrderItemService` 从站点商品里随机凑出来的 `order_matched_items` |
| `CREATE` / `COPY` | 会拿去站点建同价商品 |

这是既有的下单逻辑，收款链接没有改变它。

---

## 二、客户端流程

电脑端左侧填写联系方式和收货地址，右侧核对金额、选择支付方式并继续付款。手机端的商品明细默认收起，点击顶部金额栏可展开。支付方式有图片时只显示 Logo，选中后显示绿色细边框和右上角的绿色对勾，也可通过键盘选择。

点击继续付款时，浏览器会先检查联系方式、收货地址和支付方式。客户自行输入金额时，还会检查金额是否为正、是否最多两位小数，以及是否落在设定范围内（含上下限）。不符合要求时，页面保留已填内容，标出错误并定位到需要修正的字段。提交后仍由服务端独立校验和建单。

```
客户打开 https://{域名}/c/{slug}
   ↓
看到 logo / 标题 / 商品小票 / 金额
   ↓
填 firstname、lastname、邮箱、手机号、收货地址 + 人机验证
   ↓
提交 → 服务端校验 → 建单（source='checkout_link'）
   ↓
auto_redirect 开启：302 跳转到支付网关收银台（orders.pay_url）
auto_redirect 关闭：302 跳转到 /c/{slug}/payment，展示 orders.pay_url 和付款按钮
```

- **手机号**用 libphonenumber 按国家规则校验，必须带 `+` 国家码，落库前归一化成 E.164。限制收货范围后，电话区号也限于所选地区中可用的选项。AQ、BV、TF、HM、PN、GS、UM 在电话组件中没有独立选项。若仅选择这些地区中的一个或多个，则可填写有效的国际号码，收货地址仍受所选范围限制。
- **邮箱**与支付插件的 WordPress `is_email()` 使用同一套格式：整段至少 6 个字符，域名必须有点，本地部分和域名只允许插件接受的字符。收款页点付款时先拦住；服务端在写入订单前再查一次。不查询域名能否收信。
- **收货地址**接了 Google Places 自动填充，国家取 `short_name`（ISO alpha-2）；`state` 按 PayPal `admin_area_1` 的国家规则转换，`city` 按 `admin_area_2` 的城镇语义回填，详见下方地址规则。
- **页面固定英文**，不跟随 `APP_LOCALE`（面向海外买家）。文案在 `lang/en/checkout.php`。

**收款链接本身不处理支付状态。** `pending → paid` 一律由 `/api/webhooks/payment-gateway/status` 异步驱动，入账、商户通知、Telegram、广告转化上报全部沿用既有链路，零改动。

---

## 三、下单是怎么走的

服务端直接调 `OrderCreationService`（和后台手工建单的 `ManualOrderService` 同一个路子），**不走 HTTP 调 `/api/order/create`**。

> 为什么：那个接口用 App-ID + HMAC 签名鉴权，`api_key` 一旦下发到浏览器就等于公开，任何人都能伪造下单。落地页是公开页面，建单只能在服务端完成。

几个字段的取值规则：

| 字段 | 取值 |
|---|---|
| `source` | `checkout_link` |
| `platform` | `invoice`（`source` 和 `checkout_link_id` 用于识别收款链接订单） |
| `checkout_link_id` | 产生该订单的链接 ID，用于回答"哪条链接转化好" |
| `merchant_order_no` | 每次提交生成新的随机值 `CL{id}-{时间}-{随机}` |
| `return_url` / `cancel_url` | 系统生成，指向 `/c/{slug}/success`、`/c/{slug}/cancelled`，域名跟随链接绑定的商户域名 |
| `items` | 没配商品时合成一条兜底明细（名称取链接标题，单价 = 金额） |

`OrderCreationService` 第 4 步的**回跳域名一致性校验对 `checkout_link` 来源豁免**——三个回跳地址是系统生成的、指向落地页自己的域名，拿去比对 `applications.website` 必然不一致。该校验防的是"商户把回跳地址指到任意第三方站点"，而收款链接的地址商户改不了，风险本身不存在。

---

## 四、防刷

落地页是整个系统里唯一「无鉴权 + 可写库 + 会真的去调支付网关」的入口，压了四层：

| 层 | 挡什么 | 配置 |
|---|---|---|
| Cloudflare Turnstile | 自动化脚本 | `TURNSTILE_SITE_KEY` / `TURNSTILE_SECRET_KEY` |
| 蜜罐字段 | 填满所有输入框的爬虫 | 无需配置 |
| 最短填表耗时 | 秒填秒交的脚本 | `CHECKOUT_MIN_FORM_SECONDS`（默认 3 秒） |
| IP / 邮箱 / 链接频率限制 | 人肉刷单、撞库试探 | `CHECKOUT_THROTTLE_*`，见 `config/checkout.php` |

任何一层单独都能被绕过，叠起来才有意义。

> ⚠️ **Turnstile 未配置密钥时校验直接放行**（方便本地开发）。生产环境忘配不会报错，但等于没开验证——上线前务必确认。

频率计数在**下单成功后**才累加，填错格式被打回的正常客户不消耗配额。

---

## 五、自定义域名

商户绑自己的域名需要走 Cloudflare for SaaS，详见 **[checkout-link-cloudflare-saas.md](./checkout-link-cloudflare-saas.md)**。

两条对商户的硬要求：
1. 用子域名（`checkout.example.com`），不能用根域名——根域名加不了 CNAME。
2. CNAME 记录必须是「仅 DNS」（灰云），开了代理证书签不下来。

没绑域名的商户，链接会跑在平台默认域名（`APP_URL`）上，功能完全可用。

收款链接还可以单独填写商户自己的 Google Maps 浏览器 Key。填写后收款页使用 Google Places 地址建议，客户仍可手填；点付款前由浏览器里的 Google 地理编码核对地址，结果须落到街道且国家与所选国家一致，否则停在当前页。不填写时使用国家、省州、城市联动选择。联动地区数据由本站向 CountriesNow 查询并缓存一天，服务不可用或地区缺失时客户仍可手动填写省州和城市。浏览器 Key 会公开在页面源码中，商户应在 Google Cloud 按实际收款页域名限制 HTTP referrer。同一项目需启用 Maps JavaScript API、Places API 和 Geocoding API，并在这把 Key 的 API 限制里包含这三项。Geocoding API 供付款前的街道核对使用；只启用前两项时地址建议仍可用，付款会被拦住。服务端不调用 Google。直接提交的请求也会校验必填项、可识别的省州以及美加邮编的格式。

Google 地址检索限定于国家下拉框当前选中的国家，切换国家后同步更新检索范围并清空旧省州、城市、邮编；尚未选择时使用第一个可选国家。这样配置超过 5 个国家时也不会突破 Google 旧版组件的限制。选中结果还会核对国家白名单与当前检索国家。Google 请求固定使用英文，以减少地区名称语言差异；缺少城镇、省州或邮编的结果会清空对应旧值。

### 地址字段与 PayPal REST

- `state` 对应 PayPal `admin_area_1`，按[官方省州表](https://developer.paypal.com/reference/state-codes)转换，不统一采用 Google `short_name`：例如 California → `CA`、Ontario → `ON`、Tokyo → `TOKYO-TO`、Maharashtra → `Maharashtra`、Quintana Roo → `Q ROO`。意大利使用 Google `administrative_area_level_2` 的省（如 Roma → `RM`），而非一级行政区 Lazio；英国取二级行政区的 county 名称。其他国家默认保留一级行政区全称。
- `city` 对应 PayPal `admin_area_2` 的城市、镇、村语义，不等于 Google `administrative_area_level_2`。取 `locality` 或 `postal_town`，英国优先 `postal_town`；不把 `sublocality` 社区或 county 当作城市。缺少城镇时需客户补充。
- [CheckoutAddress](../app/Support/CheckoutAddress.php) 与 Google 前端共用 [省州映射数据](../resources/data/paypal-address-states.json)。数据按 2026-10-13 查阅的 PayPal 官方表整理，涵盖 AR、BR、CA、CN、IN、ID、IT、JP、MX、TH、US；澳大利亚另按[澳邮州代码](https://developers.auspost.com.au/content/apis/shipping-and-tracking/partials/request-address-intl.html)处理。官方表未覆盖的国家保留客户输入，不声称有完整地区白名单。
- 已有映射表的国家必须填写可识别的省州。收款页接受可识别的省州全名，FormRequest 将名称转换为 PayPal 值并校验，`CheckoutLinkOrderService` 再检查一次省州。无法匹配时，客户需要修改省州后重新提交。
- 美国、加拿大地址须填写邮编。[地址校验](../app/Support/ShippingAddress.php)在建单前分别检查省州代码和邮编格式，不核对两者是否匹配。美国可填 5 位邮编或 ZIP+4，连写的 9 位数字会转为 `90001-1234` 这样的格式。加拿大可填 `M5V2T6` 或 `M5V 2T6`，系统会转成大写并在中间保留一个空格。其他国家的邮编仍可留空。格式校验无法保证实际可投递。
- 未配置 Google Key 时，下拉选项仍来自 CountriesNow，并非 PayPal 省州表：可识别的名称会在提交时转换，但行政层级或名称不一致的选项仍可能被拒绝（例如意大利 region 并非所需 province），需改用手动输入有效省份。城市列表也来自该第三方，当前仅有必填、类型和长度校验，不代表经过 PayPal 地址真实性验证。
- 本仓库向 WordPress 插件仍发送原有 `state`、`city` 字段，账单与收货地址相同；PayPal 请求由远端插件构造。服务端做字段整理和格式校验。配了 Google Maps 浏览器 Key 时，收款页另在浏览器里核对地址能否被 Google 定位到街道；这不保证地址通过 PayPal 交易风控。新增/变更省州应核对官方表，更新数据并执行地址测试，不在请求过程中依赖外部地区 API。

---

## 六、访问控制

收款页没有任何登录态，靠三道门：

1. **slug 不可猜测**：24 位随机串（和 `orders.payment_link_token` 同思路）。
2. **链接必须启用**：停用后立即 404。
3. **Host 白名单**：请求的 `Host` 必须是该链接绑定的域名或平台默认域名。防止 A 商户的域名被用来打开 B 商户的链接页面（钓鱼）。

三种失败一律返回 404 而不是更具体的提示——对未鉴权的访问者，"链接不存在"和"链接已停用"不应该被区分出来，否则可以用来探测哪些 slug 真实存在。

---

## 七、相关文件

| 层 | 文件 |
|---|---|
| 模型 | `app/Models/CheckoutLink.php`、`CheckoutLinkItem.php`、`MerchantDomain.php` |
| 建单 | `app/Services/Checkout/CheckoutLinkOrderService.php` |
| 域名/证书 | `app/Services/Checkout/MerchantDomainService.php`、`CloudflareSaasService.php` |
| 人机验证 | `app/Services/Checkout/TurnstileService.php` |
| 落地页 | `app/Http/Controllers/CheckoutLinkController.php`、`resources/views/checkout/` |
| 表单校验 | `app/Http/Requests/CreateCheckoutOrderRequest.php`、`app/Rules/InternationalPhone.php` |
| 后台 | `app/Filament/Resources/CheckoutLinkResource.php`、`MerchantDomainResource.php` |
| 路由 | `routes/checkout.php` |
| 配置 | `config/checkout.php`、`config/services.php` |
| 测试 | `tests/Feature/CheckoutLinkTest.php`、`tests/Feature/Filament/CheckoutLinkFormTest.php` |
