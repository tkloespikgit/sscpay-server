# 支付状态回调通知变更说明（致S系统开发）

本文档面向S系统开发者，说明支付网关聚合插件（sscpay-gateway-aggregator）新增
"支付争议/拒付"处理后，`payment_status` 回调通知的变化，以及新增的主动查询订单接口，
请据此评估S系统需要做的改动。

## 一、通知机制（本次未变更，仅供对齐）

- **触发方式**：插件收到网关（PayPal/Stripe/Airwallex/Antom）webhook、订单状态发生
  **真实迁移**（幂等重复事件不算）后，异步投递一条通知到下单时S系统传入的 `callback_url`。
- **请求方式**：`POST`，`Content-Type: application/json`，body为原始JSON字符串。
- **签名验证**：请求头 `X-PGA-Signature`，值为 `HMAC-SHA256(shared_secret, 原始JSON请求体字节)`
  的十六进制编码。共享密钥需提前和插件方约定一致（插件后台设置页配置）。S系统侧建议用
  **常量时间比较**（如PHP的`hash_equals()`）校验签名，不要用`==`直接比较。
- **重试策略**：S系统需返回HTTP 2xx表示已接收，非2xx或超时会按 `1分钟→5分钟→30分钟→2小时→6小时`
  的退避节奏重试，共5次；5次仍失败则不再自动重试，需要人工介入核对。
  **因此同一条业务事件，S系统侧可能收到多次相同payload的投递**（比如S系统第1次处理成功但
  网络原因导致插件没收到2xx、触发了重试），S系统的处理逻辑需要保证幂等（建议以
  `s_order_id + status + updated_at` 或自建的去重键判断是否已处理过）。

## 二、Payload字段（本次未变更）

```json
{
  "event": "payment_status",
  "s_order_id": "S系统订单号",
  "wp_order_id": 12345,
  "payment_method": "paypal_rest | paypal_js | stripe | airwallex | antom",
  "status": "见下方状态清单",
  "transaction_id": "三方交易ID，可能为null",
  "amount": "10.00",
  "currency": "USD",
  "paid_at": "2026-09-02 10:00:00 或 null（UTC时间）",
  "updated_at": "2026-09-02 10:00:00（UTC时间）"
}
```

## 三、订单状态清单（本次新增两项，见标 ⭐）

| status值 | 含义 | 是否终态 |
|---|---|---|
| `pending` | 待支付 | 否 |
| `paid` | 已支付 | 否（可能转 `disputing`/`refunded`） |
| `failed` | 支付失败 | 是 |
| `cancelled` | 已取消 | 是 |
| `expired` | 已过期 | 是（**不会**通知，见第五节） |
| `refunded` | 商家主动退款/网关退款 | 是 |
| ⭐ `disputing` | **争议中**：收到买家发起的争议/客诉（如PayPal Dispute、Stripe Chargeback Inquiry），结果未定 | 否 |
| ⭐ `confused` | **拒付**：争议最终判定商家败诉，或网关直接反转扣款（chargeback成立），资金已被强制扣回 | 是 |

### 状态流转（与本次通知相关的部分）

```
paid --[收到争议]--> disputing --[争议胜诉]--> paid
                          |
                          +---[争议败诉/资金被强制反转]--> confused（终态）
                          |
                          +---[争议过程中被退款了结]------> refunded（终态）

paid --[网关未走完整争议流程、直接反转扣款]--> confused（终态）
```

## 四、新增场景的payload示例

**收到争议（`disputing`）**——此时资金仍在商家账户，但强烈建议S系统收到后**暂停发货/暂停后续履约动作**，待结果明确：

```json
{
  "event": "payment_status",
  "s_order_id": "S20260901001",
  "wp_order_id": 12345,
  "payment_method": "paypal_rest",
  "status": "disputing",
  "transaction_id": "8XY123456A",
  "amount": "199.00",
  "currency": "USD",
  "paid_at": "2026-08-20 03:00:00",
  "updated_at": "2026-09-02 09:00:00"
}
```

**争议败诉/拒付（`confused`）**——资金已被扣回，等价于"被动退款"，建议S系统按退款/资损处理，
并触发对应的客服/财务工单（比如判断订单是否已发货，是否需要联系客户或走异常留证流程）：

```json
{
  "event": "payment_status",
  "s_order_id": "S20260901001",
  "wp_order_id": 12345,
  "payment_method": "paypal_rest",
  "status": "confused",
  "transaction_id": "8XY123456A",
  "amount": "199.00",
  "currency": "USD",
  "paid_at": "2026-08-20 03:00:00",
  "updated_at": "2026-09-03 02:00:00"
}
```

**争议胜诉**——直接收到 `status: "paid"` 的通知（与最初支付成功的通知格式完全一样，
S系统侧靠 `updated_at` 变化和当前订单已经是 `disputing` 这个事实来判断"这是一次争议胜诉后的回退"，
payload本身不会额外标注"这是胜诉"）。

## 五、S系统需要确认/修改的点

1. **状态枚举扩容**：订单状态字段/枚举类型需要能接收并存储 `disputing`、`confused` 这两个新值，
   不要因为"未知状态"而报错或丢弃这条通知。
2. **`disputing` 的业务动作**：建议至少做到——暂停发货/物流环节、在客服后台标红提醒人工跟进。
   具体动作由S系统业务决定，插件侧只负责通知"发生了什么"。
3. **`confused` 的业务动作**：建议等价于"该笔订单的钱没有了"，走你们现有的退款/资损处理流程
   （区别于商家主动发起的 `refunded`，`confused` 是网关强制扣回，可能需要额外的对账/黑名单/取证动作）。

> **本系统的实现（2026-11-25 工作区更新）**
>
> 本地 `completed` 只表示结算完成，仍接收后续 `disputing` / `refunded` / `confused`。
> 网关状态与本地结算/履约主状态分开保存，见 [D-29](../../docs/decisions.md#d-29-订单主状态由结算与售后事实统一推导)。
>
> - 回调验签后，保存标准化接收审计和有效结果的可靠记账待办，再尝试扣款；`confused` 映射为本地 `chargeback`。
> - 单独收到 `payment_status.status=refunded` 只记录待核对事项。部分和全额退款的扣款依据是已确认的逐笔明细，见下文「逐笔退款通知」。
> - 同一退款在回调、补查和队列重投时复用同一渠道退款号。手续费按成功退款单收取，本金累计以原订单实际净入账为限。
> - 基础设施失败由可靠待办重试；已部分退款又收到拒付等业务冲突转人工核对并告警，不能重复扣本金。活动人工审核不会永久吞掉已确认退款/拒付；冻结释放与反向扣款协调处理。
> - 旧单新收到的反向结果也保存待办，但不重做历史收入、不补建结算周期。历史被忽略的回调仍需单独核对，不在本次迁移自动补账。
> - `paid` 是否为争议恢复还需核对 `updated_at`；迟到的初始支付重试不能视为胜诉。缺少时间或同一时间冲突时保留审计并核对最新网关状态；查询不抹掉已记账售后或活动审核。
4. **幂等处理**：如上，同一事件可能因为重试收到多次相同payload，S系统处理逻辑需要能重复接收同一条
   通知而不产生副作用重复（比如不要重复扣库存回滚、不要重复发客服工单）。
5. **`paid` 状态的二义性**：收到 `status: "paid"` 时，如果S系统记录里这笔订单**当前正处于
   `disputing`**，说明这是"争议胜诉后回退"，不是首次支付成功，请不要重复走首次支付成功的业务流程
   （比如不要重复触发发货）。

## 六、已知限制（本次未覆盖，暂不需要S系统改动，仅告知）

- **`expired`（订单过期）不会触发本通知**：这条状态迁移发生在插件内部的惰性检查（买家访问支付页时
  才检测），走的是完全不同的代码路径，没有接入通知队列。如果S系统依赖订单是否过期来做业务判断，
  目前只能靠自己记录的支付超时时间（下单时的 `expires_at`）自行判断，不要等插件通知。
- **Stripe的争议事件**（`charge.dispute.*`）已按官方文档字段实现，可信度较高。
- **Airwallex、Antom的争议事件名称和字段**是插件方按同厂商其它webhook的命名习惯推断实现的，
  **尚未用两家的真实沙箱通知样例核实过**，存在收不到通知或解析失败的风险。这两个网关的
  `disputing`/`confused` 通知何时能稳定触发，取决于插件方后续核实结果，会另行同步，
  S系统目前按"这两个网关也可能收到这两个新状态"来做兼容即可，不必因为暂时收不到而认为有问题。

## 七、新增：主动查询订单最新状态接口

除了被动等待 `payment_status` 回调，现在也可以**主动查询**某笔订单当前的最新状态——用来对账、
补偿"回调5次重试都失败了"的极端情况，或者查询本身不会触发通知的 `expired` 状态（见第六节）。

网关 `1.19.0` 增加的 `data.receipt_check_safe` 表示本次查询能否确认原会话已经终止且未收款，具体判定见[付款站查单说明](../../plugins/merchant/sscpay-gateway-aggregator/docs/s-system-payment-status-notify.md)。平台确认组合尾款时核实原订单的付款状态、订单号、金额和币种，仅关闭本地待付款子单，不依赖此字段，也不请求关闭付款站会话。客户已经保存的付款站链接可能仍然有效。

- **Endpoint**：`POST {插件站点}/wp-json/payment-plugin/v1/order-query`
- **鉴权**：和 `/v1/pay`、`/v1/sync-tracking` 一样，二选一：
  1. WooCommerce REST API Key（`consumer_key`/`consumer_secret`，S系统大概率已经在用这套）；
  2. WordPress应用密码 + Basic Auth。
  不需要 `X-PGA-Signature`（那个签名只用于插件→S系统方向的回调，这里是S系统→插件方向，走标准REST鉴权）。
- **请求体**：

  ```json
  { "s_order_id": "S20260901001" }
  ```

- **成功响应**（`code: 0`）：

  ```json
  {
    "code": 0,
    "message": "查询成功",
    "data": {
      "s_order_id": "S20260901001",
      "wp_order_id": 12345,
      "payment_method": "paypal_rest",
      "status": "disputing",
      "transaction_id": "8XY123456A",
      "currency": "USD",
      "amount": "199.0000",
      "pay_url": "https://site/payment/S20260901001?token=...",
      "tracking": {
        "tracking_number": null,
        "shipping_company": null,
        "tracking_url": null,
        "ship_date": null
      },
      "expires_at": "2026-08-20T03:30:00Z",
      "paid_at": "2026-08-20T03:00:00Z",
      "created_at": "2026-08-20T02:55:00Z",
      "updated_at": "2026-09-03T09:00:00Z"
    }
  }
  ```

  `status` 字段的取值就是第三节那张状态清单，包括新增的 `disputing`/`confused`；`paid_at`/
  `ship_date` 未发生时为 `null`。

- **错误响应**：
  - 订单不存在：`{ "code": 10001, "message": "订单不存在" }`
  - 参数缺失/格式不对（如 `s_order_id` 带了非法字符）：`code: 10005`

- **和回调通知的关系**：字段含义与 `payment_status` 通知一致（同一份`status`枚举），可以把这个接口
  当作"回调通知的补充查询手段"，不是替代——正常情况下还是应该以回调为主，这个接口用于兜底核对，
  不建议做成高频轮询（比如每秒查一次），会给插件站点数据库增加不必要的压力。

## 八、新增：查询订单日志接口

用来排查一笔订单在插件侧完整的支付链路记录（下单、发起支付、Webhook回调、争议事件、重试等），
本次新增的争议/拒付ERROR日志（见第五节）也是通过这个接口查看的。

- **Endpoint**：`POST {插件站点}/wp-json/payment-plugin/v1/order-logs`
- **鉴权**：同第七节——WooCommerce REST API Key 或 WordPress应用密码，二选一，不需要签名头。
- **请求体**：

  ```json
  { "s_order_id": "S20260901001" }
  ```

- **成功响应**（`code: 0`）：查不到日志不算错误（可能是订单号写错，也可能是订单刚创建还没产生日志），
  统一返回空列表 + `total: 0`：

  ```json
  {
    "code": 0,
    "message": "查询完成",
    "data": {
      "s_order_id": "S20260901001",
      "total": 2,
      "logs": [
        {
          "id": 981,
          "level": "ERROR",
          "message": "支付争议已解决：商家败诉，资金将被拒付扣回；网关：paypal_rest；S系统订单号：S20260901001；争议单号：PP-D-123；三方交易ID：8XY123456A；涉及金额：USD 199；原因：MERCHANDISE_OR_SERVICE_NOT_RECEIVED",
          "payment_method": "paypal_rest",
          "wp_order_id": 12345,
          "request_data": null,
          "response_data": null,
          "callback_data": { "...": "webhook事件解析后的原始结构，字段见第四节示例" },
          "ip": "203.0.113.10",
          "user_agent": "PayPal/...",
          "created_at": "2026-09-03 02:00:00"
        }
      ]
    }
  }
  ```

  - `level`：`INFO` / `WARNING` / `ERROR` 三档，本次新增的争议/拒付类日志固定是 `ERROR`
    （详见第五节，是有意做成醒目级别，方便S系统或人工在日志列表里一眼筛出来）。
  - `message`：人工可读的中文描述，插件侧已经拼装好，不需要S系统再解析拼接。
  - `request_data`/`response_data`/`callback_data`：落库前已经过敏感信息脱敏，能解析成JSON的
    返回嵌套对象，解析不了的历史脏数据原样返回字符串；没有对应数据时为 `null`。
  - `created_at`：`Y-m-d H:i:s` 格式的**UTC时间**（注意这里和 `/order-query`、回调通知不同，
    **不是** `Y-m-d\TH:i:s\Z` 这种ISO8601格式，是插件后台LogViewer同款的朴素格式，S系统解析时
    按UTC时区处理即可）。
  - 单次最多返回500条，按 `created_at` 倒序（最新的在前）。

- **错误响应**：只有参数缺失/格式不对会报错（`code: 10005`），订单号查无此单也返回成功、
  空列表，不返回 `10001`——这点和 `/order-query` 不一样，调用时注意区分。

- **和第五节争议日志的配合**：收到 `disputing`/`confused` 回调通知后，如果S系统想看到更完整的
  上下文（比如争议原因、涉及的三方交易ID、原始webhook payload），可以用这个接口按 `s_order_id`
  查一遍，`callback_data` 字段里就是插件解析出的完整事件详情。

## 逐笔退款通知

付款侧网关插件从 1.16.0 起向原 `callback_url` 发送 `payment_refund`，沿用请求原文的 `X-PGA-Signature` 验签。一次请求只对应一个成功退款单，包括部分退款。

```json
{
  "event": "payment_refund",
  "status": "succeeded",
  "s_order_id": "SSC-1001",
  "payment_method": "stripe",
  "livemode": true,
  "refund_id": "re_example",
  "payment_reference": "pi_example",
  "amount": "20.00",
  "currency": "USD",
  "refunded_at": "2026-11-25T08:00:00Z"
}
```

`refund_id` 是支付渠道退款单号，`payment_reference` 对应原成功收款的 `transaction_id`。`amount` 是该笔退款的原币金额，以十进制字符串传输。手续费由本系统根据订单费率快照计算。退款号和支付引用区分大小写。系统校验网关订单引用、锁定渠道、环境、币种及收款交易号，留存逐笔凭证；同号不同金额或跨订单的冲突单独记录。

持久接收成功回执为 `{"code":0,"received":true,"refund_id":"re_example"}`。签名错误返回 401，协议字段错误或订单无法定位返回 422。只有带相同退款号的成功回执才能结束该笔投递。账务待处理或需人工核实时，平台继续从保存的凭证处理。

认证查单 `POST /order-query` 支持 `include_refunds: true`。返回的 `data.refunds` 使用相同格式，每条依据同一退款号处理。`refunds_complete` 表示是否已取得完整清单；为 false 时仅处理已经确认的明细。仅有支付总额、累计退款额或订单级退款状态时，等待逐笔明细或财务核实。

渠道在已确认成功后又报告同一退款失败时，付款站保留变更供财务核对。平台已入账的本金及手续费需按复核结果处理。已支付的历史订单若从未收到过退款提示，可从订单详情发起认证查单获取渠道明细。

## 付款用户资料归档

付款站插件 `1.18.0` 起接收 PayPal 和 Stripe 的 webhook 时，直接读取 HTTP 请求正文的原始字节。每次渠道投递有独立 UUID，连同渠道事件号、接收时间、请求路径、内容类型和渠道签名头加密暂存。重复事件也可据此还原各次投递。原支付成功通知仍向订单的 `callback_url` 发送，付款资料通过独立接口归档。

### 首次成功后的资料来源

付款站以首次确认成功的支付尝试排队。付款结果页的主动查单和 webhook 先后确认时，同一笔付款只建一个补查任务。任务依据交易中保存的渠道配置、会话、币种、金额和成功交易号核对渠道响应。只对归档启用后首次付款成功的订单补查。

| 来源 | 如何定位 | 付款人字段 |
|---|---|---|
| PayPal JS / REST | 网关 `1.18.1` 起用成功尝试的 PayPal Order ID 调用 Orders v2 `GET /v2/checkout/orders/{id}`，从默认响应核对成功 Capture ID、金额和币种，并归档该次响应原文 | 从 `payment_source.paypal` 取 `account_id`、`email_address`、姓名、账户地址、电话号码和类型，兼容 `payer` 下的旧字段。收货地址取对应购买单元的 `shipping.address`。若明确返回卡付款资料，则从 `payment_source.card.name` 和 `payment_source.card.billing_address` 取持卡人姓名和账单地址 |
| Stripe Checkout Session | 查询原 `cs_…`，校验 `payment_status=paid`、实收交易对应的 PaymentIntent、环境、金额和币种 | `customer` 是该 Stripe 账户下的客户编号。结账邮箱、姓名、电话、地址取 `customer_details`。收货地址取 `collected_information.shipping_details.address`，兼容旧版本 `shipping_details.address` |
| Stripe Charge | 用原 PaymentIntent 的 `latest_charge` 查 Charge，核实 `payment_intent`、成功状态、已捕获金额、币种和环境 | 从 `billing_details` 取本次扣款的账单邮箱、姓名、电话和地址。有值时保存 `payment_method_details.card.fingerprint` |

字段定义见 [PayPal 订单详情](https://developer.paypal.com/api/orders/v2/orders-get)、[Stripe Checkout Session](https://docs.stripe.com/api/checkout/sessions/object) 和 [Stripe Charge](https://docs.stripe.com/api/charges/object)。

两张平台表的分工见[数据库说明](../../docs/database.md#付款网关原文与付款人快照)。`gateway_webhook_receipts` 保存 webhook 原文和成功核对的 API 响应原文，以来源类型区分。`payment_payer_snapshots` 记录所属商户、订单、原交易、付款时间、实际观察时间和每个值的来源路径。支付事件和补查响应可各自提供快照；缺失字段留空。付款账户地址、账单地址、收货地址，以及钱包邮箱、结账邮箱、账单邮箱均分别保存。

在平台或商户后台打开「订单列表 → 订单详情 → 付款人资料」，可以按来源查看渠道实际返回的账户、邮箱和地址。点击已关联 webhook 的「查看原文」会打开该次投递的原始正文。只有能查看该订单的支付方式归属方和系统超级管理员可见此区域，具体归属规则见 [D-83](../../docs/decisions.md#d-83-订单付款人资料按渠道归属授权)。

### 领取、确认和重试

平台的 `gateway:sync-payer-receipts` 每分钟访问已配置的 HTTPS 付款站。付款站的 `POST /wp-json/payment-plugin/v1/payment-evidence/claim` 接受 `{"limit":10}`，返回 `data.deliveries`。每条记录携带 `delivery_id`、`raw_body_base64`、`body_sha256` 和来源信息。平台核对摘要、持久化后，通过同路径下的 `ack` 提交 `{"delivery_ids":[…]}`。只有确认过的记录才清除付款站暂存正文。领取租约为五分钟，确认丢失时，同一 UUID 可安全重投。

两次请求均使用付款站现有 WooCommerce 读写 query 凭据，密钥所属用户须有 `pga_manage_gateway_config` 权限。`X-PGA-Archive-Time` 为 Unix 秒数，允许五分钟时差。`X-PGA-Archive-Signature` 为 HMAC-SHA256 十六进制值，密钥使用原出站签名密钥，签名串由 `pga-archive-v1`、动作名、时间戳、原始请求正文 SHA-256、consumer key 的 SHA-256 依次用换行拼接。

首次收款后，插件登记独立的 WP-Cron 单次事件，有到期积压时分批续跑。实际执行时间取决于付款站的 WP-Cron 驱动频率。已有的五分钟定时任务恢复漏排和失败任务，补查失败按退避时间重试，最长间隔六小时。平台先收到资料、后收到成功通知时，先保存原文，再重试关联。未验签、交易引用冲突或无法确认归属的收件保留验证结果，仅已核实的成功交易可写入付款人快照。平台同步异常时检查付款站 HTTPS、双方系统时间、Woo 密钥权限、回调签名密钥及两端定时任务。

公网入口只对携带渠道签名头的疑似通知分配暂存空间。已通过渠道验签的投递可完整入库。未验证投递分为两个独立的 60 秒窗口，普通正文最多约 120 件，大于 1 MiB 的正文最多约 2 件。窗口满时，对原本可返回成功但尚未归档的请求返回 HTTP 503，提示渠道稍后重投。首次付款、成功通知及账务以原流程的幂等结果为准。
