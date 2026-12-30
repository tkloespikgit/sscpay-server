# 关键技术决策及原因

核对日期：2026-09-28。以下是从现有代码及其注释整理出的决策记录，编号是本次文档编号，不代表原始实施时间。状态“已实现”只表示仓库中存在对应实现，不等于已在生产验证。已知文档差异与基线变化单独标注。

## D-01 分入口处理多租户授权

**状态：已实现。** 登录后台按 `User::manageableMerchantIds()` 应用全局 scope；无后台身份的 API/队列/CLI 显式限定商户；观察者按独立 guard 和渠道分配授权。

**原因与影响：** API 的身份来自 Application，不来自 session；系统级渠道又可能分配给多个商户，简单的 `merchant_id = 当前用户商户` 不能表达实际权限。渠道使用复用 `PaymentMethod::forMerchant()`，观察者查询不能继承 `User` 假设。

**依据：** [MerchantScope](../app/Models/Scopes/MerchantScope.php)、[PaymentMethod](../app/Models/PaymentMethod.php)、[观察者订单 Resource](../app/Filament/Observer/Resources/OrderResource.php)。

## D-02 三个下单入口共用一个业务服务

**状态：已实现。** API、手工建单、公开收款页调用 `OrderCreationService`，各适配层负责身份、表单和数据转换。

**原因与影响：** 金额校验、汇率、渠道路由、手续费快照和幂等规则必须一致。公开页面从服务端建单，避免把应用签名密钥下发浏览器；邮件派发交给调用方，Service 保存发信意图。

**依据：** [OrderCreationService](../app/Services/OrderCreationService.php)、[ManualOrderService](../app/Services/ManualOrderService.php)、[CheckoutLinkOrderService](../app/Services/Checkout/CheckoutLinkOrderService.php)。

## D-03 本地订单先提交，远端失败可补单

**状态：已实现；失败及重试处理现遵循 [D-24](#d-24-网关建单失败立即返回与原渠道重试)，替代 [D-20](#d-20-前三候选随机路由与同请求网关故障切换) 的渠道切换。** 商户订单号级缓存锁串行化重复请求；本地订单与商品在事务内写入，HTTP 建品/建支付单在事务外执行。重复请求金额/币种相符且缺少 `pay_url`、尚未收款、状态为 `pending/failed` 时，重新校验原渠道后沿用已有 `s_order_id` 补建，不重选渠道。

**原因与影响：** 外部 HTTP 不应长期占有数据库事务。远端失败保留本地订单、原始金额、汇率、渠道、远端引用和财务快照，返回失败后由调用方重试。插件侧同一 `s_order_id` 幂等是恢复链路的依赖；缓存锁租期是有限的，不能据此保证任意长的远端调用绝无并发。

**依据：** [OrderCreationService](../app/Services/OrderCreationService.php)、[OrderCreateRetryMailTest](../tests/Feature/OrderCreateRetryMailTest.php)。

## D-04 下单时锁定渠道，额度按渠道全局统计

**已实现。** 2026-10-28 的 [D-20](#d-20-前三候选随机路由与同请求网关故障切换) 曾调整普通首次选路，2026-11-30 的 [D-84](#d-84-普通支付组按最低成交负载选取渠道) 恢复最低负载优先。普通路由继续先筛风控，再按“当日已成交额 / 组内权重”升序排列；平局按权重降序、ID 升序。限额统计按 `payment_method_id` 跨商户、系统时区和 `paid_at` 计算，历史空时间回退 `created_at`。

**原因与影响：** 分摊渠道负载，且共享渠道不能因商户不同的时区和范围重复获得额度。已发货/退款/拒付仍属于曾经支付成功，不能让这些状态释放成交额度。指定渠道是显式例外：跳过路由/限额，但不跳过商户可用范围、启用状态、有效支付组与渠道域名检查。

**依据：** [PaymentService](../app/Services/PaymentService.php)、[Order::paidEver()](../app/Models/Order.php)、[PaymentRiskPaidAtTest](../tests/Feature/PaymentRiskPaidAtTest.php)。

## D-05 下单域名策略

**状态：已实现（提交 `2186c3e`）。** `OrderCreationService::createOrderLocked()` 的普通下单应用域名检查被整段注释，旁注为“手动修改，不再验证域名的权限，放开客户对接”。文档整理开始时它是用户的未提交修改，最终核对时已进入 HEAD；这不是本次文档任务修改或提交的代码，也不应被理解为取消全部域名检查。

| 路径 | 当前行为 |
|---|---|
| 未指定渠道的 API/手工下单 | 不再在该段代码核对三个 URL 是否匹配 `applications.website`；入口自身的字段校验仍需看 FormRequest/表单 |
| 指定 `payment_method_key` | `resolveDesignatedPaymentMethod()` 仍要求三个 URL 与 `payment_methods.domain` 同域 |
| `checkout_link` | URL 由服务端生成，`notify_url=null`；公开页仍按链接允许的 Host 校验访问 |

**原因与影响：** 代码旁注给出的目的为放宽客户对接。旧 README/API 文档仍有应用域名限制叙述；后续任务先看 `git diff` 和实际实现，不能仅依据旧说明恢复限制。对外接口文档中的域名策略描述仍需同步；再次调整行为时更新此条。

**依据：** [OrderCreationService](../app/Services/OrderCreationService.php)、[CheckoutLinkOrderService](../app/Services/Checkout/CheckoutLinkOrderService.php)。

## D-06 账务集中处理，金额与费率使用快照

**状态：已实现。** `BalanceService` 是余额与冻结额的统一写入口，先锁商户再处理业务记录；总余额变化写台账，自动资金动作有唯一幂等键。下单保存汇率、汇损与交易手续费，支付入账使用净额 `settlement_amount`。

**原因与影响：** 避免并发丢账、重复入账和配置变更追溯改变历史金额。成交额指标使用 `converted_amount`，退款使用原币种金额按订单快照比例折算，两者不能当作净入账直接互换。人工动作还需权限与 TOTP 验证。

**依据：** [BalanceService](../app/Services/BalanceService.php)、[FinanceSecurity](../app/Filament/Support/FinanceSecurity.php)、[OrderCreationService](../app/Services/OrderCreationService.php)。

## D-07 网关退款和拒付自动记账，保留人工补录

**状态：拒付部分沿用，退款扣款依据由 [D-78](#d-78-逐笔退款按实际入账封顶) 替代。原决策如下。** `refunded` 自动按本地剩余可退金额退款，`confused` 映射 `chargeback` 并自动尝试扣款；金额依据本地账面，不直接信任 webhook 的订单金额为退款额。

**原因与影响：** 旧路径会留下“状态已退款但余额未扣”的记录，且人工按钮可能被终态限制挡住。现通过状态守卫与流水幂等保护自动扣款；业务性失败告警并支持补录。资金事务放在状态事务之后，维持商户→订单锁顺序，不能随意嵌套反向加锁。

**依据：** [OrderPaymentStatusService](../app/Services/OrderPaymentStatusService.php)、[GatewayRefundChargebackTest](../tests/Feature/GatewayRefundChargebackTest.php)。

## D-08 网关争议与人工审核分开

**状态：已实现；原主动查询例外由 D-18 补充，2026-11-06 的状态恢复与最终反向结果处理由 [D-29](#d-29-订单主状态由结算与售后事实统一推导) 替代。** 网关 `disputing` 与人工 `dispute_review` 仍是两套机制；审核期间的普通支付状态不能抹掉活动审核，最终网关退款/拒付则保存并可靠记账，与审核冻结协调处理。关闭审核按独立事实恢复主状态，不再固定回 `paid`。审核拟定的 `final_action` 本身仍不触发退款/拒付。

**原因与影响：** 人工收集材料及截止期限不能被异步网关消息打断。单订单同时最多一个处理中事件，由行锁与生成列唯一约束共同保护。

**依据：** [OrderDisputeService](../app/Services/OrderDisputeService.php)、[BalanceService](../app/Services/BalanceService.php)、[争议迁移](../database/migrations/2026_09_03_000007_create_order_dispute_events_table.php)。

## D-09 软删除的唯一性由生成列表达

**状态：已实现。** 有效记录映射业务键，软删除记录映射 NULL 后参与唯一索引；人工审核以 `processing` 状态构造唯一条件。渠道代码经后续迁移改为有效记录全局唯一。

**原因与影响：** 允许软删后重用业务键，同时让数据库兜底并发冲突；直接把 `deleted_at` 放进复合唯一索引不能达到同样效果。迁移包含 MySQL 专有语法，需使用目标数据库验证。

**依据：** [订单迁移](../database/migrations/2026_07_05_000010_create_orders_table.php)、[渠道代码唯一性迁移](../database/migrations/2026_09_21_000002_make_method_code_globally_unique_in_payment_methods_table.php)。

## D-10 统计按事件时间归日，整日重建汇总

**状态：已实现。** 付款、失败、退款、拒付分别按各自事件时间统计；每日事务内删旧桶再插入，独立执行记录区分零交易与未统计。滚动重算近期日期补偿延迟回调与漏跑。

**原因与影响：** 下单日期不能代表后续退款日期；仅 upsert 无法清除源记录消失后的旧汇总。统计使用系统时区和 USD 成交口径，不随展示时区或净手续费变化。超出滚动范围的历史修正需要指定日期重算。

**依据：** [OrderStatsAggregator](../app/Services/OrderStatsAggregator.php)、[AggregateOrderStats](../app/Console/Commands/AggregateOrderStats.php)、[统计测试](../tests/Feature/OrderStatsAggregatorTest.php)。

## D-11 外部通知用尝试记录控制重试

**状态：已实现。** 商户回调和广告转化的 Job 本身 `tries=1`；失败记录 `next_retry_at`，调度扫描后创建后续尝试。付款邮件等其他任务另有 Job 级重试。

**原因与影响：** 避免队列重试与业务重试叠加，保留每次请求与响应的审计信息。新增失败处理应沿用尝试表机制，不同时添加多套自动重试。

**依据：** [OrderNotificationService](../app/Services/OrderNotificationService.php)、[AdConversionService](../app/Services/AdConversionService.php)、[routes/console.php](../routes/console.php)。

## D-12 三种签名/认证各自保留协议

**状态：已实现。** 商户入站与通知共用 `SignatureCanonicalizer`（元信息加递归规范化 JSON 的 HMAC）；插件 webhook 用独立 secret 对原始 body 验签；出站插件客户端当前通过 `consumer_key`/`consumer_secret` query 参数认证。

**原因与影响：** 商户签名需保留列表顺序，不能把空字符串在验签前改成 null；插件不接受标准 Basic Auth，query 方式避开部分代理丢失 Authorization 头的问题。旧注释里的 Basic Auth/明文 Authorization 不是当前客户端实现。

当前客户端还调用 `withoutVerifying()`，这是现存行为记录，不是新增集成必须照用的约定。该设置及 URL 凭证涉及的传输/日志处理应在网关集成任务中专门核对。

**依据：** [SignatureCanonicalizer](../app/Support/SignatureCanonicalizer.php)、[ApiAuthentication](../app/Http/Middleware/ApiAuthentication.php)、[PaymentGatewayService::client()](../app/Services/PaymentGateway/PaymentGatewayService.php)。

## D-13 可复用收款链接与订单付款链接分开

**状态：已实现。** `/c/{slug}` 配置商品/金额并创建多笔订单；`/payment/{token}` 服务已有订单。公开收款页按 slug+Host 定位、服务端构造下单数据、每次提交生成新商户订单号，回跳结果页不更新支付状态。

**原因与影响：** 不同客户不能因重复访问同一链接复用别人的订单；金额、商户身份和回跳地址由服务端控制，支付结果由已验证网关状态驱动。Cloudflare 证书异步签发，域名是否就绪由模型状态和定时同步配合处理。

**依据：** [routes/checkout.php](../routes/checkout.php)、[CheckoutLinkOrderService](../app/Services/Checkout/CheckoutLinkOrderService.php)、[CheckoutLinkController](../app/Http/Controllers/CheckoutLinkController.php)、[CheckoutLinkTest](../tests/Feature/CheckoutLinkTest.php)。

## D-10 自动匹配尾件保留原价，超额计入订单折扣

- 状态：采用（2026-09-30，按用户要求）。
- 原因：商品行展示真实价格，折扣集中体现在订单上。
- 实现：`OrderItemService::matchItems()` 返回原价明细和超额；`OrderCreationService` 同步增加小计与折扣并保留应付金额，重试还原原始目标后重新计算。
- 影响：不再追加商品名称折扣文案，移除尾件改价回溯；旧配置 `order_match.min_price_ratio` 不再参与匹配。随机件数上限、容量限制仍有效。按订单币种单价匹配，避免先以 USD 凑满再逐行换汇导致短缺。

## D-14 应用自动折扣保存原始金额与减免快照

**状态：当前工作区已实现，未提交（2026-09-30）。** 应用开关默认关闭。自动折扣在统一建单入口验证原始请求后、计算汇率与费用前应用，计入 `discount` 并减少 `amount`；与匹配商品溢出折扣叠加。

**原因与影响：** 实际付款金额改变后，不能继续用它与重试请求金额直接比较。新增 `original_amount` 用于幂等、`auto_discount` 用于审计；历史单原始金额为空时沿用 `amount`。折扣仅首次生成，应用开关变化不影响旧订单；查询、通知、手续费、结算按实际折后金额处理。

**依据：** [OrderCreationService](../app/Services/OrderCreationService.php)、[迁移](../database/migrations/2026_09_30_000001_add_application_auto_discount.php)、[ApplicationAutoDiscountTest](../tests/Feature/ApplicationAutoDiscountTest.php)。规则及小额边界见 [数据库说明](database.md)。

## D-15 支付网关 webhook 不限定 API 域名

**状态：当前工作区已实现，未提交（2026-10-13，按用户要求）。** `API_DOMAIN` 仅限制商户下单、查询、发货接口；`/api/webhooks/payment-gateway/status` 在域名组外注册，保留 `X-PGA-Signature` 对原始请求体的 HMAC 校验。

**原因与影响：** `OrderCreationService` 通过当前请求的 URL 构造 `callback_url`，收款链接建单时可能使用客户自定义域名。webhook 若限定 API 域名，插件回调会在路由匹配阶段返回 404，无法落地订单结果。允许其他域名到达验签入口，商户 API 的域名限制和鉴权保持原有行为；部署变更需更新路由缓存。

**依据：** [routes/api.php](../routes/api.php)、[OrderCreationService](../app/Services/OrderCreationService.php)、[PaymentGatewayWebhookController](../app/Http/Controllers/PaymentGatewayWebhookController.php)、[PaymentGatewayWebhookRoutingTest](../tests/Feature/PaymentGatewayWebhookRoutingTest.php)。

## D-16 漏配汇损使用专用命令纠正订单，不重放资金入账

**状态：当前工作区已实现，未提交（2026-10-14）。** 用户要求按商户用最新汇损补算历史订单并自行调整余额。命令 `orders:recalculate-surcharge` 保留各单原始市场汇率、历史交易手续费金额与原币金额，计算新的实际汇率和订单金额快照；默认预览，显式 `--apply` 写入并保留逐单新旧报告。

**原因与影响：** 不能把当前市场行情当作历史市场价，也无法从已截断的历史手续费金额精确还原百分比费率。仅处理已入账、无退款/争议历史且原资金流水与净入账快照相符的订单；其余列原因跳过。原余额和台账均不改，显示“含汇损与无汇损之差”以及“本次净入账变化”两个口径，后者作为此次人工调账参考。历史统计需按报告日期另行补算，正常新单的快照规则不变。

**依据：** [RecalculateOrderSurcharge](../app/Console/Commands/RecalculateOrderSurcharge.php)、[OrderSurchargeRecalculationService](../app/Services/OrderSurchargeRecalculationService.php)、[RecalculateOrderSurchargeTest](../tests/Feature/RecalculateOrderSurchargeTest.php)、[操作手册](../doc/order-surcharge-recalculation.md)。

## D-17 商户独立财务配置、订单结算与保证金

默认配置复制及逐渠道结算的后续扩展见 [D-22](#d-22-商户默认财务配置按分配复制)。

**状态：用户已确认；当前工作区实现，未提交（2026-10-16）。** 商户有权使用的每个渠道可独立覆盖财务条件，空值继承默认；财务参数由超管/所属管理员维护，商户只读。新单保存手续费、结算、保证金快照，后续改配置不追溯；历史订单、余额和流水不重算。

支付成功按净额计入总额及待结算。商户选择支付成功或首次有效发货起算，按 N×24 小时到期；结算时按净额分入循环保证金与可提现，锁定期从实际结算开始，0 天不冻结。人工固定保证金只允许冻结可提现。争议期间暂停本单结算/循环保证金释放，恢复后保留原到期时间。

退款/拒付本金依次扣本单待结算、本单循环保证金、可提现，额外手续费直接扣可提现，原交易手续费不返还。不自动挪用固定保证金、其他订单专属资金和待出款；不足允许负可提现并禁止新增提现/确认放款。提现申请占用待出款，后台确认放款即扣总额与占用，驳回恢复可提现。

**原因与影响：** 同渠道不同商户需要不同财务条件，支付成功与可提现需要分开。余额分类保持同一商户行事务更新并写划转台账；现存提现以读时归类兼容，不回填原冻结额。新增可靠记账待办恢复状态已提交但账务失败的场景，统一商户优先锁序；扫描分批限量，每 10 秒后台执行，以正常负载一分钟内处理为目标，实际峰值容量仍需实测。

**依据：** [MerchantPaymentSettingsService](../app/Services/MerchantPaymentSettingsService.php)、[OrderCreationService](../app/Services/OrderCreationService.php)、[BalanceService](../app/Services/BalanceService.php)、[OrderAccountingService](../app/Services/OrderAccountingService.php)、[OrderSettlement](../app/Models/OrderSettlement.php)、[调度](../routes/console.php)。

## D-18 主动查询已支付结果优先于本地状态

**替代关系：2026-11-06 的 [D-29](#d-29-订单主状态由结算与售后事实统一推导) 已替代下述“`paid` 无条件改为本地 `paid/shipped`”规则。以下保留为历史实现记录；当前查询确认支付事实，再结合结算及售后事实推导主状态。**

**状态：当前工作区已实现，未提交（2026-10-17，按用户要求）。** `OrderPaymentStatusService::queryAndApply()` 查询网关返回 `paid` 时，无论本地是过期、失败、退款、拒付、已完成或人工审核等状态，都纠正为 `paid`；本地已为 `paid` 时幂等跳过。此例外补充 D-08，webhook 与查询非 `paid` 结果继续使用原有状态守卫。

2026-11-03 工作区修正：曾收款订单恢复 `paid` 时，有本商户未软删除的物流记录则恢复为 `shipped`，避免争议取消后误回到待发货。查询和允许落地的 webhook 共用此规则，按最终本地状态判重；已被旧逻辑改成 `paid` 且仍有有效物流的订单再次查询即可纠正。首次支付沿用原有入账、通知及预录物流推进流程。

**原因与影响：** 主动核对确认付款后，本地终态不能阻止支付状态纠正。从未支付状态恢复 `paid` 复用 `BalanceService` 入账幂等与首次通知；曾收款订单仅纠正状态，不重复入账、商户通知、广告转化或指定渠道付款提醒。首次支付/失败时间、退款金额、资金台账和人工审核冻结均保留，不将状态纠正解释为撤销退款/拒付或关闭审核。已存在拒付本金流水时，无论当前状态如何，都禁止再次退款或拒付，防止纠正状态后重复扣款。

商户 `/api/order/query` 仍只读取本地状态；定时补查仍只选择最近 48 小时未收款的 `pending` 订单，不因本规则扩大扫描范围。

**依据：** [OrderPaymentStatusService](../app/Services/OrderPaymentStatusService.php)、[BalanceService](../app/Services/BalanceService.php)、[SendTelegramNotification](../app/Listeners/SendTelegramNotification.php)、[查询回归测试](../tests/Feature/OrderPaymentStatusQueryTest.php)、[退款/拒付测试](../tests/Feature/GatewayRefundChargebackTest.php)。

## D-19 待支付订单按创建时间最多自动补查两次

**状态：当前工作区已实现，未提交（2026-10-17，按用户要求）。** 最近 48 小时的 `pending` 且 `paid_at` 为空的订单，分别在创建满 30 分钟、90 分钟时获得一次定时补查机会，每单最多两次。调度由每 30 分钟执行改为每分钟扫描，避免整点/半点调度使任意创建时间的订单晚查近半小时；繁忙或停机时在窗口内顺延，每轮每单最多补一次。

**原因与影响：** 避免未付款订单在 48 小时内反复请求网关。订单持久化 `pending_status_query_count` 与 `pending_status_last_queried_at`，在网关调用之前按当前状态、窗口、到期条件及原次数原子领取，异常、未知状态和缺凭证都消耗一次，重复或并发调用不会突破两次上限。第一次查询后已离开待支付状态则停止；手工查询不计入自动额度，客户端内部连接重试仍沿用原策略。

首次部署须执行新增迁移。此前没有可恢复的查询计数，历史订单默认从 0 累计并保留 48 小时窗口，不从日志推断次数；回滚/重建计数会重开额度，生产优先前向修复。本规则仅改变定时查询的选择和次数，支付状态落地当前遵循 D-29；此前的 D-18 规则保留为历史记录。

**依据：** [PendingOrderStatusSyncService](../app/Services/PendingOrderStatusSyncService.php)、[Order](../app/Models/Order.php)、[迁移](../database/migrations/2026_10_17_024742_add_pending_status_query_tracking_to_orders_table.php)、[调度](../routes/console.php)、[回归测试](../tests/Feature/SyncPendingOrderStatusesTest.php)。

## D-19 后台表格导出使用 XLSX，非金额字段保存为文本

**状态：当前工作区已实现，未提交（2026-10-22，按用户要求）。** 物流模板和观察者订单列表导出改为 XLSX；除订单金额外，所有字段及空填写格均使用文本单元格和文本格式。金额保留数值类型、两位小数和原有观察者显示比例。

**原因与影响：** CSV 不能指定单元格类型，Excel 自动推断会使纯数字编号显示为科学计数、丢失前导零或长数字精度。统一使用已安装的 OpenSpout 按行写出 XLSX，显式字符串单元格也能保留公式样式文本的原值；不添加公式、单引号或制表符来伪装文本。导出保留查询筛选、商户及观察者权限范围，物流 XLSX 可填写后直接上传，旧 CSV/XLS 导入仍支持。物流模板最多容纳 1,048,574 条订单及两行表头/说明，超限拒绝下载并提示分批筛选，防止自动分表后上传遗漏后续工作表。仅改变文件表示，不修改数据库中的编号或金额。

**依据：** [XlsxExport](../app/Support/XlsxExport.php)、[LogisticsImportService](../app/Services/LogisticsImportService.php)、[ObserverOrderExportService](../app/Services/ObserverOrderExportService.php)、[物流导出与回传测试](../tests/Feature/LogisticsTemplateTest.php)、[观察者导出测试](../tests/Feature/Filament/ObserverOrdersTest.php)。

## D-20 前三候选随机路由与同请求网关故障切换

**历史实现（2026-10-28）。** 本节记录当时的首次选路、故障切换和远端引用设计。2026-11-03 的 [D-24](#d-24-网关建单失败立即返回与原渠道重试) 替代故障切换规则，2026-11-30 的 [D-84](#d-84-普通支付组按最低成交负载选取渠道) 替代普通首次选路的前三候选随机规则。历史远端引用继续兼容。

普通组内路由先筛选启用、商户可使用且通过限额风控的渠道，再沿用“当天已成交金额 / 组内权重”升序、权重降序、ID 升序，从前三个候选中等概率随机选择；不足三个时全部参与。待支付订单仍不计成交负载，随机结果可能连续相同，不承诺逐单轮转或严格的成交占比。

网关失败时在同一次下单请求内排除已尝试渠道，再按相同规则重选；`payment_gateway.failover_max_attempts` 默认 3，含首选渠道。候选耗尽或达到上限时返回最后的网关异常并保留本地订单；不会将故障排除后的耗尽当成初次风控失败发送提醒。指定 `payment_method_key` 的订单保留直连语义，不自动切换；成功取得支付链接后，幂等请求直接复用。

**原因与影响：** 仅看已成交金额时，尚未付款的连续订单会因排名不变集中到同一渠道；随机候选让新流量分散，当前请求内切换减少商户手工重试。每次切换都重新检查渠道可用性和限额，在同一本地订单上更新渠道、交易手续费、净入账、保证金及退款/拒付手续费快照，并清除旧匹配商品重新准备。原始商品、金额、汇率和首次自动折扣保持，不重复建立本地订单或产生资金流水。

`orders.gateway_order_no` 保存可空且唯一的当前远端引用，切换时重新生成；`Order::gatewayOrderReference()` 对 NULL 回退本地 `order_no`。插件 `/pay`、查询、日志和物流调用统一使用当前引用；webhook 与主动查询在状态落地前再次核对引用，防止旧尝试的迟到结果改变新渠道订单或触发其账务。商户侧订单号、支付 token 和协议字段保持不变。新引用用于隔离尝试，不能代替网关的远端取消接口；超时仍可能意味着旧站点已经创建过未返回链接的订单。

事件日志将网关尝试加入生成列唯一约束，保留旧渠道和新渠道相同外部日志 ID 的不同记录。首次部署须执行订单和事件日志两项迁移；历史订单引用保持 NULL，历史日志来源保持空字符串，不改写历史远端编号。已有尝试引用或来源日志时拒绝破坏性回滚。回归测试使用模拟 HTTP，不触发真实建单或账务。

**依据：** [PaymentService](../app/Services/PaymentService.php)、[OrderCreationService](../app/Services/OrderCreationService.php)、[Order](../app/Models/Order.php)、[OrderPaymentStatusService](../app/Services/OrderPaymentStatusService.php)、[网关配置](../config/payment_gateway.php)、[迁移](../database/migrations/2026_10_28_142012_add_gateway_order_no_to_orders_table.php)、[路由测试](../tests/Feature/PaymentRoutingTest.php)、[故障切换测试](../tests/Feature/OrderCreationFailoverTest.php)。

## D-21 付款链接邮件统一使用应用发信配置

**状态：当前工作区实现，未提交（2026-11-03，按用户要求，含后续移除支付方式正文的补充要求）。** `Order::resolveMailSender()` 只使用订单所属商户的应用发件人、发信驱动和完整凭证；取消支付方式优先选择。应用关闭邮件则跳过，缺配置则由 `SendPaymentLinkJob` 记录发送失败，不回退支付方式历史配置或平台账号。`resolveMailTemplate()` 只使用应用正文，留空则使用系统默认模板。

**原因与影响：** API 通过应用鉴权，选择 `send_mail=Y` 后，客户邮件应使用该应用配置的发信账号和正文，避免路由到不同支付方式时改变邮件设置。后台发信账号配置集中在应用编辑页顶部“邮件发送”，正文在应用表单编辑；支付方式移除邮件配置入口、正文表单与相关列表列。手工建单及重发沿用同一 Job；API 发信意图、`payment-links` 队列、补单成功后派发与幂等规则保持。

应用已有配置直接沿用。支付方式同名五列仅保留历史数据和密文解读兼容，移出批量赋值且复制渠道不携带，不修改已执行迁移或自动跨应用迁移邮件设置；原先仅在支付方式配置的账号与正文需在对应应用重新配置。

**依据：** [Order](../app/Models/Order.php)、[SendPaymentLinkJob](../app/Jobs/SendPaymentLinkJob.php)、[MailCredentialsAction](../app/Filament/Support/MailCredentialsAction.php)、[PaymentMethodResource](../app/Filament/Resources/PaymentMethodResource.php)、[邮件发送测试](../tests/Feature/SendPaymentLinkJobTest.php)、[API 重试邮件测试](../tests/Feature/OrderCreateRetryMailTest.php)。

## D-22 商户默认财务配置按分配复制

**状态：当前工作区实现，未提交（2026-11-03，按用户要求）。** 创建/编辑商户与入驻向导提供默认手续费、结算模式/周期及保证金比例/锁定天数。新分配系统级支付方式时，将商户当时的默认值复制到 `merchant_payment_settings`，之后可在商户编辑页按支付方式独立修改。交易、退款及拒付手续费均使用同一默认配置入口。

**原因与影响：** 商户默认值是首次分配的模板，分配后的独立值不随默认值变化；已有配置及取消后重新分配保留，不批量覆盖历史。分配关系与配置初始化共用事务，先锁商户再写分配；配置唯一约束和 `firstOrCreate` 防止覆盖。商户自有渠道保留既有覆盖入口与回退规则。2026-11-03 后续按用户反馈补充：保存商户时为该商户已有有效分配中缺失的配置补齐默认值，避免存量分配一直回退渠道费率；已有记录（含空值或 0）不改写，不后台扫描全平台。

2026-11-04 按用户后续要求，**商户编辑弹窗**取消授权时保留配置的规则由 [D-27](#d-27-商户编辑页集中授权系统支付渠道) 替代：同步删除对应独立财务配置，重新授权使用商户当时的默认值。原支付方式编辑页及直接 Pivot 解除关系仍保留配置，不将删除钩子扩散到系统渠道转商户自有等旧路径。 2026-11-11 的 [D-32](#d-32-支付方式管理员边界与点选授权) 又将支付方式编辑页改为点选授权，其明确撤销也清理独立配置；直接 Pivot 解除关系继续保留。

本项扩展 [D-17](#d-17-商户独立财务配置订单结算与保证金)：结算模式和周期也允许逐渠道设置。新订单从选中渠道的独立配置生成全部财务快照；手续费/保证金空值回退渠道默认，结算空值回退商户默认。[D-24](#d-24-网关建单失败立即返回与原渠道重试) 的原渠道重试不重算已保存快照，已有支付链接、已收款及历史订单亦不重算。新迁移只添加商户默认列和独立配置结算列，不改既有余额或账务记录。

**依据：** [MerchantPaymentSettingsForm](../app/Filament/Support/MerchantPaymentSettingsForm.php)、[MerchantPaymentMethod](../app/Models/MerchantPaymentMethod.php)、[MerchantPaymentSettingsService](../app/Services/MerchantPaymentSettingsService.php)、[PaymentMethod](../app/Models/PaymentMethod.php)、[OrderCreationService](../app/Services/OrderCreationService.php)、[分配回归测试](../tests/Feature/MerchantPaymentDefaultsAssignmentTest.php)、[独立结算表单测试](../tests/Feature/MerchantPaymentSettlementOverridesTest.php)。

## D-23 仪表盘统一读取每日统计与时间快捷切换

**状态：日期和统计口径继续沿用，筛选维度由 [D-69](#d-69-仪表盘统一筛选与统计明细) 更新。** 仪表盘使用当天、昨天、近 7/30 天、本月、上月及自定义快捷按钮，自定义区间通过弹窗确认。全部交易卡片、排名与图表共用所选窗口，订单数与 USD 成交额分成独立趋势图。

**原因与影响：** 仪表盘交易数据统一从 `order_daily_stats` 读取，沿用 [D-10](#d-10-统计按事件时间归日整日重建汇总) 的事件归日规则。新增 `created_orders` 按创建日统计全部未删除订单，`unpaid_terminal_orders` 统计失败、取消、过期，排除待支付；支付成功率分母为支付成功数加未支付终态数，退款和拒付不重复加入。失败按失败日、取消/过期按创建日；创建单量与支付金额在跨日付款时可以出现在不同日期。

按系统时区，日期区间包含首尾；近 7/30 天含当天，本月截至当天。新聚合在同一事务提交数据及执行版本 2，旧执行记录保留为版本 1 并提示需重算；不在仪表盘请求中回查订单或自动聚合，调度频率保持不变。交易商户数按所选窗口发生支付成功的商户去重，交易指标与实时余额分别取数。

商户用户具备 `finance.view` 才展示当前商户的余额分类，独立于日期筛选；组件每次取数检查权限、用户和商户启用状态，按登录账号确定商户，复用现有旧提现占用分类。平台账号不显示单商户余额卡，不能通过隐藏组件的直接请求绕过权限。

**依据：** [AdminDashboard](../app/Filament/Pages/AdminDashboard.php)、[DashboardService](../app/Services/DashboardService.php)、[OrderStatsAggregator](../app/Services/OrderStatsAggregator.php)、[OrderStatsRun](../app/Models/OrderStatsRun.php)、[MerchantBalanceOverview](../app/Filament/Widgets/MerchantBalanceOverview.php)、[页面测试](../tests/Feature/AdminDashboardTest.php)、[组件测试](../tests/Feature/DashboardWidgetsTest.php)、[统计口径测试](../tests/Feature/DashboardOrderStatsAlignmentTest.php)。

## D-24 网关建单失败立即返回与原渠道重试

**2026-11-03 已实现。** 按用户要求替代 [D-20](#d-20-前三候选随机路由与同请求网关故障切换) 的故障切换规则。当前普通首次选路见 [D-84](#d-84-普通支付组按最低成交负载选取渠道)。网关建单或明确的商品准备失败后，本次请求立即停止，返回“建单失败，请重试”，不再尝试其他渠道。后续同商户单号重试保留，只沿用原渠道，不切换到其他通道。

**原因与影响：** 用户要求只移除“重试切换其他通道”，保留原渠道补建。币种及原始金额一致、无付款链接、未收款且为 `pending/failed` 的订单重试时，必须重新校验原渠道仍启用、未软删且商户有权使用。普通路由还要求原支付组有效、原渠道仍在组内并通过当前风控；不合格返回 `NO_AVAILABLE_PAYMENT_METHOD`，即使其他渠道可用也不另选。已有付款链接、已收款或已离开可建单状态时返回现有订单，不继续远端创建。

重试模式以订单已保存的支付组、`designated_payment_method_key`、渠道 ID 及回跳 URL 为准，不采纳新请求的 `group_key` / `payment_method_key` 或 URL 改变原订单。指定渠道重试重新校验原渠道 ID 的商户授权、启用、软删状态及保存的三个 URL，失效返回 `PAYMENT_METHOD_NOT_AVAILABLE`，域名不符返回 `PAYMENT_METHOD_DOMAIN_MISMATCH`；仍保留跳过普通组内风控的语义。

重试保留同一本地订单、`order_no`、付款 token、原渠道、远端引用、全部财务快照、原始商品、应付金额、汇率及首次自动折扣；CREATE/COPY 复用此前已创建的商品。历史 `payment_method_id` 为空时仅补齐同一渠道关联，不改引用或金融快照。写链接前继续在行锁内核对当前引用与渠道，建单前和失败后仍检查支付时间、付款链接及状态，保留并发收款/链接结果。

删除 `payment_gateway.failover_max_attempts` 配置，订单号缓存锁按单渠道 HTTP 重试和同步商品准备预算计算；同渠道连接失败的 HTTP 重试仍沿用现有 `retry_times` / `retry_sleep_ms`。历史切换产生的网关引用、日志来源及迟到回调的引用核对继续保留，不删除金融审计数据、不增加迁移或批量改写历史订单；当前重试不再产生新渠道引用。同渠道恢复依赖插件的引用幂等，本地锁和历史引用隔离不构成全链路绝无重复支付的保证。

**依据：** [OrderCreationService](../app/Services/OrderCreationService.php)、[网关配置](../config/payment_gateway.php)、[API 控制器](../app/Http/Controllers/Api/OrderController.php)、[建单失败与幂等补建测试](../tests/Feature/OrderCreationFailoverTest.php)、[API 重试邮件测试](../tests/Feature/OrderCreateRetryMailTest.php)。

## D-25 渠道连续建单失败达到阈值自动停用

**状态：当前工作区实现，未提交（2026-11-03，按用户要求）。** 新增系统配置 `payment.max_failed_times`，默认 5；渠道 `max_failed_times` 可填写大于等于 1 的整数单独覆盖，留空由 `PaymentMethod::maxFailedTimes()` 动态继承当前系统值。`consecutive_failed_times` 按渠道 ID 持久化、跨商户累计，共享渠道不按商户、组或订单分桶。此处失败指建单或明确的商品准备失败，不是客户后续支付失败。

**原因与影响：** 在 [D-24](#d-24-网关建单失败立即返回与原渠道重试) 的失败立即返回和原渠道重试基础上，连续失败达到阈值时自动将渠道 `is_active` 置为 false，防止异常渠道继续接收新单；不自动切换渠道或重新启用。`OrderCreationService::createPayment()` 通过 `PaymentMethodFailureService::recordFailure()` 记录一次最终失败，内部 HTTP 连接重试无论执行几次只计一次，直接调用底层网关客户端的工具操作不在统计入口内。

有效 `pay_url` 成功落库后调用 `recordSuccess()` 清零；已有链接的幂等命中、金额/授权校验或风控拒绝既不计数也不清零。记录结果时在同一事务先锁原订单、再锁渠道，显式限定订单商户并核对当前 `payment_method_id` 与远端引用；失败结果还须确认无链接、未收款且仍为 `pending/failed`，避免迟到结果计入其他尝试。成功只清零，不自动恢复被停用渠道；渠道复制不复制累计次数。

2026-11-03 按用户后续要求补充：人工核验恢复后，通过 `PaymentMethod` 模型将渠道从停用改为启用时，同次保存自动清零连续失败次数，开始新一轮计数。模型 `updating` 事件仅在 `is_active` 变更为 true 时重置，普通编辑保持启用状态及新建不误清；运行计数继续 `saveQuietly()`，不受此事件影响。编辑页仅写入主动修改的启用状态，事务中锁定并读取最新渠道后保存，避免旧页面误启用自动停用渠道或重复清零新失败。该补充无需新增迁移，不批量清空其他渠道计数，也不改变自动停用后须人工核验恢复的规则。

仅在启用渠道达到阈值并转为停用时发送一次停用提醒，收件人为原订单商户与 `PaymentMethod::notifiableMerchantIds()` 返回的全部关联商户，合并去重；共享渠道包括所有分配商户。计数事务提交后复用 `TelegramNotificationService::send()`，未配置或未启用机器人、触发限流等情况沿用原服务的跳过规则，通知异常不覆盖建单异常。原有每次网关建单最终失败的 `PaymentLinkCreationFailed` / 队列提醒继续保留；商品准备失败新增计数，但不改变原事件范围。

新增迁移为渠道添加可空 unsigned integer `max_failed_times`（默认 NULL）及 unsigned integer `consecutive_failed_times`（默认 0），不回推历史失败、不更改订单快照或资金。迁移和专用 `PaymentFailureSettingsSeeder` 均以 `insertOrIgnore` 补缺系统配置，不覆盖管理员保存的值；`SystemConfigSeeder` 调用该专用 Seeder。部署需先执行新迁移，回滚只删除渠道新列并保留系统配置。后台风控区支持阈值覆盖及动态默认值提示，列表提供默认隐藏的只读连续失败次数列。

首次上线执行 `2026_11_03_223806_add_failure_limits_to_payment_methods_table` 即可同时补缺默认配置；若已执行，人工重新启用清零只部署代码。专用 Seeder 可以安全重跑，但不是迁移完成后的必需步骤；具体命令见 [数据库上线操作](database.md#2-租户身份和渠道)。

**依据：** [PaymentMethod](../app/Models/PaymentMethod.php)、[PaymentMethodFailureService](../app/Services/PaymentMethodFailureService.php)、[OrderCreationService](../app/Services/OrderCreationService.php)、[PaymentMethodResource](../app/Filament/Resources/PaymentMethodResource.php)、[新增迁移](../database/migrations/2026_11_03_223806_add_failure_limits_to_payment_methods_table.php)、[PaymentFailureSettingsSeeder](../database/seeders/PaymentFailureSettingsSeeder.php)、[SystemConfigSeeder](../database/seeders/SystemConfigSeeder.php)、[建单失败保护测试](../tests/Feature/PaymentMethodCreationFailureTest.php)、[阈值配置测试](../tests/Feature/PaymentFailureSettingsTest.php)。

## D-26 物流异常统一判定、可配置阈值与商户提醒

**状态：当前工作区实现，未提交（2026-11-04，按用户要求）。** 物流 Provider 的 `Exception`、`DeliveryFailure`、`Expired` 主状态统一设置 `logistics_anomaly=true`，用于列表红色、异常筛选和 Telegram 提醒；仍展示原状态的中文含义。当前 `Delivered` 清异常并保存签收时间，不推进订单业务状态为 `completed`。供应商异常优先于时间异常；其他状态按已有签收时间豁免、发货超期、事件陈旧依次判断。

**原因与影响：** 仅按时间标异会遗漏投递失败或运输过久；写死 5/15 天也不能适应不同物流时效。新增系统配置 `logistics_tracking.stale_days`（默认 5）与 `logistics_tracking.no_delivery_days`（默认 15），均为 1–3650 整数天，连续 24 小时算一天，满阈值即判异。没有事件时间时从发货时间计算陈旧；保存清缓存，非法旧值回退默认。保留历史原因码 `stale_5d` / `no_delivery_15d`，展示使用当前配置，提醒携带触发时的阈值快照。

每天 06:00 的扫描保留原订单快照和业务状态范围，补扫供应商异常及已有异常，支持调大阈值后清除时间异常；按缓存游标分批轮转。首次预测异常且驱动、订单快照、商户凭证均允许时先主动查一次，查询确认已签收或轨迹新鲜则不误报；查询失败仍按本地数据判定。已有异常不反复查询。

异常保存时锁定当前商户的物流行，正常→异常才在提交后派发 `LogisticsAnomalyDetected`；重复回调不重复排队，恢复正常后再次异常可再提醒。独立队列监听器复用 `TelegramNotificationService`，仅向订单所属商户 Bot 发送订单号、商户单号、运单号、状态和原因，不发送凭证或客户资料。动态内容截断并 HTML 转义；缺失/禁用 Bot 跳过，限流或 HTTP 失败每 60 秒重试，最长 24 小时，提醒故障不回滚物流。

更换运单号清除原 Provider 注册、承运商、主/子状态、轨迹事件、签收时间、查询时间、错误和异常字段；同号编辑保留。迟到的旧号注册或查询结果不得覆盖新号。未填写新发货时间时仍保留原发货时间，沿用原录入规则；本次不批量清洗历史物流，也不改变支付插件同步、商户网站物流回传或账务。

迁移与专用 Seeder 仅补缺失系统配置，不覆盖已保存值，回滚保留配置。部署需执行新配置迁移；已有运单由后续扫描或回调逐步应用新判定，不回填历史轨迹。

**依据：** [LogisticsTrackingSyncService](../app/Services/LogisticsTracking/LogisticsTrackingSyncService.php)、[异常扫描命令](../app/Console/Commands/ReflagLogisticsTrackingAnomaliesCommand.php)、[OrderShipping](../app/Models/OrderShipping.php)、[异常事件](../app/Events/LogisticsAnomalyDetected.php)、[提醒监听器](../app/Listeners/SendLogisticsAnomalyNotification.php)、[配置迁移](../database/migrations/2026_11_04_094301_add_logistics_anomaly_thresholds_to_system_configs.php)、[配置 Seeder](../database/seeders/LogisticsAnomalySettingsSeeder.php)、[异常判定测试](../tests/Feature/LogisticsAnomalyTrackingTest.php)、[配置测试](../tests/Feature/LogisticsAnomalySettingsTest.php)、[Telegram 测试](../tests/Feature/LogisticsAnomalyTelegramTest.php)。

## D-27 商户编辑页集中授权系统支付渠道

**状态：当前工作区实现，未提交（2026-11-04，按用户要求及后续澄清）。** 商户编辑页顶部提供“授权支付渠道”，弹窗左侧显示可授权系统渠道，右侧显示已有授权和本商户自有支付方式；点击左侧授权、点击右侧系统渠道取消授权并即时移动，操作逐项立即保存，关闭不撤销。本商户自有支付方式固定在右侧并标记“商户自有（不可取消）”，不提供变更按钮。支持名称/编码搜索、数量和停用状态展示，不提交商户主表单中的未保存资料或默认财务配置。

**原因与影响：** 从商户维度连续授权多个渠道，减少逐个打开支付方式编辑页的操作。启用的平台账号须同时具备商户管理与渠道管理权限；超管可选择所有商户，商户级管理员限自己名下商户。按用户最终澄清，系统渠道范围依据该商户已保存的所属管理员（`payment_methods.owner_id=merchants.owner_id`、`payment_methods.merchant_id IS NULL`、未软删除），不按当前登录管理员筛选；超管代管其他管理员商户时可以调整该商户所属管理员的系统渠道。所属管理员为空的平台直管商户延续当前超管名下渠道的行为，不合并其他超管渠道或无归属渠道。商户自有渠道（`payment_methods.merchant_id=当前商户 ID`）无需 Pivot 授权，直接显示在右侧，服务端也拒绝通过本入口增删其授权。范围外系统渠道及其他商户自有渠道隐藏，已有隐藏分配保留。直接调用授权/撤销也须符合相同渠道归属条件，不改变支付方式 Resource 原有的管理权限。停用与授权独立，停用渠道仍可配置授权，使用时继续受既有启用检查限制。

`MerchantPaymentMethodAssignmentService` 每次重读操作者、权限与归属，在事务内先锁商户、再锁渠道，以显式授权/撤销实现幂等，不整表覆盖分配关系。授权复用 `MerchantPaymentMethod` 的默认财务初始化，沿用 [D-22](#d-22-商户默认财务配置按分配复制)。按用户后续要求，在此弹窗取消授权时同步删除该商户与渠道的 `merchant_payment_settings`，替代此前取消后保留配置的规则；重新授权复制商户当时已保存的默认配置。撤销同时移除当前商户支付组（含软删除组）内该渠道引用，保留其他商户及该商户其他渠道的配置、分配和支付组；重新授权不自动恢复旧组引用。即使分配已不存在，重复撤销也会清除该商户与渠道的残留配置。本次仅修改商户弹窗的明确撤销路径，不批量清理历史残留，不改变旧支付方式编辑页或直接 Pivot 解除关系的配置保留行为，避免系统渠道转为商户自有时误删仍有效的费率。页面同步刷新独立财务配置表，不调用支付网关，不改变渠道归属、历史订单或账务，无需新增迁移。

**依据：** [EditMerchant](../app/Filament/Resources/MerchantResource/Pages/EditMerchant.php)、[MerchantPaymentMethodAssignmentService](../app/Services/MerchantPaymentMethodAssignmentService.php)、[弹窗模板](../resources/views/filament/resources/merchant-resource/payment-method-authorization.blade.php)、[授权回归测试](../tests/Feature/Filament/MerchantPaymentMethodAssignmentTest.php)。

## D-28 支付组内支付方式常驻双栏管理

**状态：当前工作区实现，未提交（2026-11-04，按用户要求及后续补充）。** 支付组创建和编辑页共用未加入/已加入双栏面板，名称/编码搜索、数量、停用状态以及右侧进单权重输入均在页面内操作。渠道信息、固定宽度权重和移出图标按行对齐，编辑时只在权重改变后失焦/回车保存，去掉逐行保存按钮；校验错误显示在对应行。创建页先选择商户再加载渠道，未选择时显示引导，成员和权重随创建一起保存。编辑页点击加入或移出即时保存，原当天成交、笔数、负载率和候选序表格保留；软删除的有效组内成员显示在右侧供移除，不允许加入已删除渠道或修改其权重。

**原因与影响：** 减少逐次打开添加/编辑弹窗的步骤，同时保留组内路由权重。候选按支付组当前所属商户的 `PaymentMethod::forMerchant()` 读取，包含商户自有及已分配系统渠道，与商户授权弹窗按渠道归属管理员筛选的用途不同。普通商户账号也可操作自己的支付组，须有支付组管理权限。Service 和独立关系组件每次重查操作者启用状态、权限、组/商户归属；写入先锁商户、再锁组及渠道，防止与商户撤销授权并发时插回失效关系。

操作仅修改 `payment_group_methods`，不解除商户授权、不删除财务配置、不改其他组；新选择默认权重 100，重复加入保留已有权重。权重为 1–2,147,483,647 整数，编辑保存后同时刷新表和路由负载快照缓存。停用渠道可配置组关系，实际下单受启用和风控规则约束。当前普通组路由见 [D-84](#d-84-普通支付组按最低成交负载选取渠道)。

创建页通过非 relationship 的 `ViewField('paymentMethods')` 暂存 `[{id,priority}]`。选择商户后才返回该商户可用的安全字段；切换商户由服务端清空暂存选择与权重，并按商户重建面板，加载期间禁用旧面板。`CreatePaymentGroup` 提交时提取暂存列表，`PaymentGroupMethodService::createGroup()` 锁商户并重读操作者权限/归属，校验列表键、唯一渠道 ID、权重及每个渠道的当前可用性，再原子创建支付组和带权重的关系。已撤销授权、软删除、越权商户或非法权重均拒绝，不留下支付组；空选择可创建。此流程替代初版创建页多选下拉，创建之前不写组或 Pivot。

编辑页彻底移除主表单的 `paymentMethods` 关系字段，避免主表单保存覆盖即时成员变更，或把权重重置为旧 `pivotData` 中的 100。按用户后续明确要求，**支付组创建后不能转移到其他商户，超级管理员也无例外**：编辑页禁用所属商户选择；保存时锁定当前商户和组，若提交商户与数据库归属不同则报字段验证错误，整次保存不写入，也不清理组成员。`PaymentGroup::updating` 还会拒绝模型实例的 `merchant_id` 变更，保护其他 Eloquent 实例更新路径；创建和同商户普通编辑正常。此要求替代中间实现中的“转移商户后清理旧成员”，移除转移逻辑和初始商户追踪。面板始终使用数据库已保存的所属商户，普通保存后仍派事件刷新关系组件。无需新增迁移或数据库触发器，不通过本次改动批量修正历史数据或重置存量权重。

**依据：** [PaymentGroupResource](../app/Filament/Resources/PaymentGroupResource.php)、[CreatePaymentGroup](../app/Filament/Resources/PaymentGroupResource/Pages/CreatePaymentGroup.php)、[EditPaymentGroup](../app/Filament/Resources/PaymentGroupResource/Pages/EditPaymentGroup.php)、[PaymentGroup](../app/Models/PaymentGroup.php)、[PaymentMethodsRelationManager](../app/Filament/Resources/PaymentGroupResource/RelationManagers/PaymentMethodsRelationManager.php)、[PaymentGroupMethodService](../app/Services/PaymentGroupMethodService.php)、[共用列表](../resources/views/filament/resources/payment-group-resource/method-panel-lists.blade.php)、[行为测试](../tests/Feature/Filament/PaymentGroupMethodManagementTest.php)。

## D-29 订单主状态由结算与售后事实统一推导

**状态：当前工作区实现，未提交（2026-11-06，按用户要求）。** 补充 D-07、D-17，替代 D-18 中“主动查询 `paid` 可无条件覆盖订单主状态”的行为及 D-08 中人工审核期间吞掉最终网关退款/拒付的处理。`completed` 表示本单正常结算阶段完成，仍可进入网关争议、人工审核、退款或拒付；不是售后终态。

**原因与影响：** 旧完成状态只能由人工标签产生，实际结算未同步主状态；同时完成保护吞掉真实售后回调。支付、履约、结算和售后使用同一状态字段的多个直接写入入口，还会在查询/审核关闭后错误回到待发货。现在由 `OrderLifecycleService` 复用真实结算、有效物流、退款/拒付流水、活动审核和网关事实统一推导。

- 支付后起算（数据库仍为 `immediate`）确认支付后进入 `pending_settlement`，实际结算成功后进入 `completed`；发货后起算（`shipped`）先 `paid`，首次有效物流启动周期后 `shipped`，真实结算后 `completed`。0 天周期可同次完成，不强制停留在中间状态。
- 起算和金额规则不变：支付按首次 `paid_at`；物流按首次有效录入与支付时间中较晚者，改号/补发不重启；N×24 小时；结算只划转剩余净额，循环保证金期限从实际结算起算。部分退款保留售后主状态，结算 `cancelled` 不能等同订单已全退。
- 已完成也接收网关 `disputing/refunded/confused`，后者映射 `chargeback`；保存可靠反向待办再尝试记账。重复事件、账务唯一键、退款累计和已拒付本金流水共同防重；部分退款后拒付仍需人工核对，不重复扣本金。旧单新收到反向结果可以补偿该反向记账，不重做历史收入或结算。
- 人工审核开立支持合理已收款阶段，保留权限、租户范围和 TOTP；关闭只处理该事件冻结并重新推导主状态，不固定回 `paid`。活动审核、网关争议和未结清反向待办直接阻止结算或保证金释放，不依赖主状态标签；暂停保留原周期。
- 网关事实独立保存在 `gateway_status/gateway_status_updated_at/gateway_status_version`，接收结果写 `order_gateway_status_events`，只保留标准化白名单摘要。保留当前网关尝试引用校验，对旧事件、同时间冲突及查询期间新回调做保护。`conflict/query_race` 保留审计和警告，由后台“查询最新状态”核对，不自动批量重查。查询 `paid` 不抹掉实际退款/拒付、活动审核或已完成结算；不重复首次入账、商户通知、广告转化或指定渠道付款提醒。
- 首次通知及广告转化意图与首次支付事实同事务保存、提交后派发，持久化失败则回滚以支持回调重试；首次支付通知继续固定 `status=paid`。后台新增待结算、真实结算展示/筛选，人工直接“设为完成”取消。API 旧 `status` 将待结算映射为 `paid`，新增 `order_status/settlement_status/shipping_status`；观察者待结算归支付成功，风控/统计仍取曾支付成功和 `paid_at`。

**历史兼容与上线：** 迁移仅新增字段及审计表，不批量改状态、回填事件、全量查询网关或重记账。`settlement_mode=NULL` 的历史订单保留原资金规则，旧人工完成阶段在后续事件中通过 `normal_status` 保存，以便争议往返恢复。已有结算快照的存量订单随新事件和到期处理收敛；历史忽略的售后需单独核对。部署先执行新增迁移，再使用新代码并重启队列进程；已有接收审计后禁止破坏性回滚，使用前向修复。

**依据：** [OrderLifecycleService](../app/Services/OrderLifecycleService.php)、[OrderPaymentStatusService](../app/Services/OrderPaymentStatusService.php)、[BalanceService](../app/Services/BalanceService.php)、[OrderAccountingService](../app/Services/OrderAccountingService.php)、[网关状态审计迁移](../database/migrations/2026_11_06_102253_add_gateway_status_tracking_to_orders.php)、[API 控制器](../app/Http/Controllers/Api/OrderController.php)、[生命周期测试](../tests/Feature/OrderLifecycleTest.php)、[结算测试](../tests/Feature/OrderSettlementBalanceTest.php)、[API 兼容测试](../tests/Feature/OrderStatusApiCompatibilityTest.php)、[后台动作测试](../tests/Feature/Filament/OrderLifecycleActionsTest.php)。

## D-30 净入账保留两位小数并舍去千分位

**状态：当前工作区实现（2026-11-06，按用户要求）。** 净额不向下取整到整数美元。百分比手续费先按更高精度计算，再保留两位小数，第三位及之后直接舍去，不四舍五入；固定手续费本身已是两位小数。净额为 USD 成交额减去这两项手续费，同样只保留两位小数。手续费仍超过成交额时拒单；净额为正的美分金额可以下单。历史订单快照不重算。

**依据：** [Money](../app/Support/Money.php)、[OrderCreationService](../app/Services/OrderCreationService.php)、[精度测试](../tests/Feature/SettlementAmountPrecisionTest.php)。

## D-31 crypto-payment-amount-mutex

**状态：已撤销（2026-11-10，当前工作区，按用户要求移除并重新设计）。** 原固定地址、金额互斥和 Tatum 监听方案已移除；对应迁移回滚后删除，订单折算金额恢复为 `decimal(15,2)`。新工作流尚未确定，不沿用原方案约束。原实现可查 Git 历史。


## D-32 支付方式管理员边界与点选授权

**状态：当前工作区实现，未提交（2026-11-11，按用户要求）。** 商户级管理员只能查看自己归属的系统级渠道及自己名下商户自有渠道，不因分配关系获得其他管理员渠道的可见性。普通商户使用渠道仍遵循自有及已授权范围，`forMerchant()` 的下单语义保持；列表财务筛选额外检查管理员归属。

**原因与影响：** 支付方式禁止跨商户级管理员新增分配，超级管理员代操作也按渠道与商户的归属判断。Pivot 写入及双向页面入口都校验。平台直管商户（无 `owner_id`）只接受超管归属或历史无归属系统渠道，不能使用普通商户级管理员渠道进行新分配。历史跨管理员授权关系保留，不批量修改既有渠道使用、支付组、订单和账务；管理员不再从历史授权关系看到对方渠道。

支付方式编辑页移除管理员转交动作并锁定已有商户归属，顶部显示管理员标签；新增最多 5,000 字符的可空备注。当时 `PaymentMethodOwnershipService` 仅供内部使用，拒绝会使现有分配跨管理员的转交。2026-12-07，[D-86](#d-86-超级管理员可转交系统级支付方式) 恢复了超级管理员的转交入口。按用户后续调整，创建、编辑页授权放在手续费配置下方的独立常驻双栏面板，不使用弹窗；仅未设置所属商户的系统级支付方式显示，商户自有支付方式隐藏。按名称/ID 搜索并立即保存，主表单不提交已有分配字段。新授权复制商户最新已保存的手续费、保证金和结算默认值，已有独立值不覆盖；明确撤销清理分配、该商户含软删除支付组引用及独立财务配置，重新授权重新初始化。此规则替代 [D-22](#d-22-商户默认财务配置按分配复制) 和 [D-27](#d-27-商户编辑页集中授权系统支付渠道) 中“原支付方式编辑页取消保留配置”的旧约定；直接 Pivot 解除关系仍保留配置。

**依据：** [PaymentMethod](../app/Models/PaymentMethod.php)、[MerchantPaymentMethod](../app/Models/MerchantPaymentMethod.php)、[PaymentMethodResource](../app/Filament/Resources/PaymentMethodResource.php)、[PaymentMethodMerchantAssignmentService](../app/Services/PaymentMethodMerchantAssignmentService.php)、[管理员边界测试](../tests/Feature/PaymentMethodAdministratorBoundaryTest.php)。

## D-33 新版区块链基础分阶段接入与精确账务

**状态：当前工作区初始实现，未提交、未开放收款（2026-11-11）。** 用户已从方案讨论进入代码开发。当前仅实现支付类型、永久绑定和独立账务基础，保留法币路由与原订单流程；链上渠道暂不能通过原网关建单。旧 [D-31](#d-31-crypto-payment-amount-mutex) 的金额互斥匹配不恢复。

**口径：** BTC／LTC／ETH／两个网络 USDT 的数量以最小单位整数字符串保存，应用层用 bcmath 校验 uint256 范围并精确计算。v1 报价上浮作用于应付数量并全部归商户；百分比服务费加同价 USD 固定费折币合计后向上取整，形成净额，费用不得耗尽实收。法币两位小数及 D-30 不受影响。比例取值初始限制为服务费 `[0,100)`、报价上浮 `[0,100]`；后续若改舍入规则必须使用新版本，不能回算旧单。

自动账务入口初始仅接受已经由内部核验器确认的事件，累计数量恰好等于应付、事件在请求创建至报价到期内上链且不早于起扫高度；到期后才达到确认条件仍可按冻结报价入账。少付、多付、迟到及重组差异由后续明确处理流程接管，不能用放宽金额或时间匹配来让测试通过。

**边界与影响：** 本条记录第一批基础实现；后续后台配置和只读派生进展见 [D-34](#d-34-链上配置隔离与只读公钥地址分配)。请求仍先为 `preparing`，Tatum 核验器、显式重新报价、可靠记账待办、订单事实／通知编排、取款及本地工具未完成。`CryptoBalanceService` 目前仅记独立账务，不代表完整支付确认服务；未经后续集成不得对外开放。现有法币资金入口对链上订单做服务端拒绝。地址和金融审计不会通过软删除释放唯一性，具体表与 MySQL 待验证项见[数据库第 8 节](database.md#8-新版区块链收款基础当前工作区待集成)。

**依据：** [CryptoQuoteService](../app/Services/CryptoQuoteService.php)、[CryptoPaymentRequestService](../app/Services/CryptoPaymentRequestService.php)、[CryptoBalanceService](../app/Services/CryptoBalanceService.php)、[报价测试](../tests/Feature/CryptoQuoteTest.php)、[基础测试](../tests/Feature/CryptoPaymentFoundationTest.php)。

## D-34 链上配置隔离与只读公钥地址分配

**状态：当前工作区初始实现，未提交、未真实链联调（2026-11-11）。** 按继续开发授权完成后台类型 Radio、文本／下拉模板、配置校验、五类模板补缺、Tatum 行情及公钥地址只读客户端。现有渠道／模板禁止切换类型；链上配置不要求 WordPress 凭证，也不能被自动或手动同步到插件；商户与管理员仍沿用现有管理归属和授权范围。

2026-12-09 起，该条的远端公钥派生与 Credits 估算由 [D-90](#d-90-服务器本地派生链上收款地址) 取代。

初版采用 Tatum v3 的公钥地址接口，不增加签名依赖，不调用钱包生成、私钥派生、签名或广播接口。只接收 Base58Check `xpub/tpub`、固定兼容方案及本地独立恢复的索引 0／1 地址；这会向 Tatum 提交扩展公钥，后台已明示。尚未完成实际钱包路径和本地工具的恢复实测，接口响应与两个地址比对不等于本地独立验证了全部派生或网络监听能力。只能使用专用未占用分支；地址历史检查仍是发布付款要求前的必要工作。

技术派生源按链族＋chain code／公钥身份全局去重，多个渠道／商户使用同源时共用计数器，不按钱包归属模式拆账。先在事务中预留索引，再在事务外请求；正常新分配先查恢复索引 0／1，再查目标索引，订单从 2 开始。失败不释放索引，同一分配键重试复用；分配、地址绑定和报价仍独立留审计记录。恢复校验与目标派生的 Credits 均需计入成本，不能沿用只有收款订阅的旧估算。

行情只请求受支持资产的 USD 价格，保留十进制字符串及供应商毫秒时间；按资产共享最多十秒缓存，读缓存时再检查新鲜度，禁止故障时退回旧报价。凭证按正式／测试网络分别从配置环境变量取得，HTTP 超时与安全 GET 重试有界，不跟随重定向；错误不携带凭证、完整公钥 URL 或原始异常链。正式 USDT 合约固定，测试代币需平台白名单，不从名称推断资产身份。

本条记录第二批内部地址／报价准备，未创建真实订阅、不公开可支付页面、不进入法币账务。第三批订阅及 HMAC 的实现边界见 [D-35](#d-35-订阅代次回调线索与保守退订)；链上核验／确认／补查、可靠待办和订单通知仍是后续开放前的必需工作。详见[方案第 3.5 节](blockchain-payment-plan.md#35-当前代码采用的配置与只读派生方式)。

**依据：** [配置校验](../app/Services/CryptoPaymentConfigurationService.php)、[只读客户端](../app/Services/TatumReadClient.php)、[行情缓存](../app/Services/CryptoMarketPriceService.php)、[地址分配](../app/Services/CryptoAddressAllocationService.php)、[后台测试](../tests/Feature/Filament/CryptoPaymentMethodTest.php)、[分配测试](../tests/Feature/CryptoAddressAllocationTest.php)。

## D-35 订阅代次、回调线索与保守退订

**状态：当前工作区第三批实现，未提交、未真实 Tatum 联调（2026-11-11）。** 订阅按请求与代次保存不可变身份，回调 UUID 不跨代次复用；创建前查回、超时再查回，避免盲目重复 POST。远端操作在金融事务外完成，按代次加锁并保留失败与重试状态；API Key 指纹变化阻止继续操作原订阅。

HMAC 校验仅证明回调来源，不能证明交易最终到账。回调先校验请求大小、环境密钥、原始 body 签名及限定的 JSON 空白兼容签名，再按本地监控绑定商户，保存摘要与白名单线索到可靠收件箱；不信任回调商户 ID，不保存任意原始数据，不直接写余额或订单已支付事实。已取消／旧代次的有效线索仍接受。第三批未实现核验与消费；第四批以太坊进展见 [D-36](#d-36-以太坊规范链核验与冻结确认策略)，其他链和订单通知编排仍待实现。

**本段退订接管条件已由 [D-65](#d-65-退订后两轮地址补查替代持续扫块) 替代，保留为第三批历史。** 即时订阅到期不等于可以安全退订：必须有新鲜连续历史扫描及补查覆盖证明，并无待核验收件或未确认事件。缺少任一条件就保留订阅，避免为节约 Credits 失去迟到款发现能力。重新订阅只在有效报价、恢复次数和补查条件满足时创建新代次。第三批当时无真实历史扫描器，不能手工伪造检查点来启用收款或退订。后台必要参数当时以补缺 Seeder 留空／关闭初始化；该初值策略已由 [D-42](#d-42-区块链系统配置随部署迁移初始化) 替代，收款开关仍关闭。HMAC 配置使用专用 API Key 并与其已有回调约定一致。

**依据：** [监控服务](../app/Services/CryptoAddressMonitorService.php)、[订阅客户端](../app/Services/TatumSubscriptionClient.php)、[验签](../app/Support/TatumWebhookSignature.php)、[回调收件](../app/Services/TatumWebhookService.php)、[维护命令](../app/Console/Commands/MaintainCryptoSubscriptions.php)、[监控测试](../tests/Feature/CryptoAddressMonitorTest.php)、[回调测试](../tests/Feature/TatumWebhookTest.php)、[配置测试](../tests/Feature/CryptoSettingsTest.php)。具体设置与未完成项见[方案第 6.8 节](blockchain-payment-plan.md#68-当前第三批代码的落地边界未开放收款)。

## D-36 以太坊规范链核验与冻结确认策略

**状态：当前工作区第四批实现，未提交，仅模拟 RPC 验证（2026-11-11）。** 核验层先实现 ETH 顶层直接转入及 USDT ERC20，限定 Tatum 正式／Sepolia 固定网关和只读方法。核对 chain ID、交易／收据／规范区块及交易位置，数量由十六进制精确转整数字符串，ERC20 必须匹配冻结合约与正确的 Transfer 事件。ETH 内部转账及 BTC／LTC／TRC20 不由本适配器处理。

确认策略采用 `evm-finalized-v1`：显式配置最小确认数并要求 finalized 覆盖，最后再次查询规范区块防止读取过程中发生切链。请求创建时冻结配置和确认阈值，之后不读取新配置替换旧单标准；缺快照或 finalized 信息就拒绝确认。该策略的等待时长与套餐 RPC 能力仍需真实测试，不默认生产安全阈值。

收件消费独立开关、默认关闭，按请求加锁；HTTP 在事务外，事件和收件状态在商户 → 订单 → 请求 → 收件 → 事件锁序中一起落库。重复线索不重复生成经济事件，错误退避重试；已最终确认的收件不无限轮询。后续冷扫描还须负责持续规范链审计，不能用本阶段的按线索核验代替历史发现或完整重组监控。

规范区块变化会将旧事件标孤块并撤销确认，同身份同金额重新入块可恢复。金额冲突、迟到款及已记账后的规范链异常转审核，不重写金额、不自动反向调整余额；收件核验也不直接更新订单或调用账务。独立入账与安全退订均检查 pending／confirming／review 收件，入账额外拒绝未确认有效事件。完整付款状态／通知和可靠记账编排仍待实现。

**依据：** [只读 RPC 客户端](../app/Services/TatumEvmRpcClient.php)、[以太坊核验](../app/Services/CryptoEvmVerificationService.php)、[消费服务](../app/Services/CryptoReceiptVerificationService.php)、[维护命令](../app/Console/Commands/VerifyCryptoReceipts.php)、[核验测试](../tests/Feature/CryptoEvmVerificationTest.php)、[客户端测试](../tests/Feature/TatumEvmRpcClientTest.php)、[方案第 6.9 节](blockchain-payment-plan.md#69-当前以太坊核验与收件消费第四批未开放收款)。

## D-37 UTXO 原始数量与 TRON 固化收据

**状态：当前工作区第五批实现，未提交，仅模拟接口验证（2026-11-11）。** 延续 [D-36](#d-36-以太坊规范链核验与冻结确认策略) 的只读、冻结策略和收件消费边界，增加 `utxo-canonical-v1` 与 `tron-solidified-v1`。按正式／测试网络冻结确认数和创世区块哈希，默认无值，不在消费时读取当前配置替代旧单网络标准。新适配器只生成核验事件，不发布付款要求或自动记账。

BTC／LTC 金额从原始交易 uint64 字节读取，不从 JSON 小数转换；重算非 witness txid，并核对脚本、规范区块和交易成员，末尾再读链高／区块。输入来源另行核对，订单地址参与花出时，返回该地址的找零不作为新收入。每次最多检查十六个不同历史输入交易；缺少归档权限、coinbase、MWEB、未知序列化和超出预算均保持待核验，不放宽金额或跳过检查。混合自有与外部输入的联合交易不自动拆净额。

TRC20 核对 Base58Check、冻结 USDT 合约、raw_data_hex 对应交易 ID、规范区块／时间／成员及交易执行状态；仅解析合约 Transfer 日志。FullNode 可查不等于最终确认，必须满足冻结深度及 Solidity 同区块／同收据的固化证据，再复查规范块。原生 TRX 燃料补充、其他合约、转出、自转和零额不计入 USDT。

事件继续复用现有唯一约束：UTXO 位置 `vout:{索引}`，TRC20 位置 `log:{交易内索引}`。共享消费锁期限十分钟，覆盖有界历史输入请求；HTTP 仍在金融事务外，失败记录固定错误码并退避。没有新增迁移、依赖或真实钱包数据。历史发现、持续规范链审计、ETH 内部转入和完整付款／账务编排仍待实现；测试通过不等于正式／测试网络已联调。

**依据：** [链查询客户端](../app/Services/TatumChainReadClient.php)、[UTXO 核验](../app/Services/CryptoUtxoVerificationService.php)、[原始解码](../app/Support/CryptoUtxoTransaction.php)、[TRON 核验](../app/Services/CryptoTronVerificationService.php)、[地址校验](../app/Support/CryptoTronAddress.php)、[策略快照](../app/Support/CryptoVerificationPolicy.php)、[UTXO 测试](../tests/Feature/CryptoUtxoVerificationTest.php)、[TRON 测试](../tests/Feature/CryptoTronVerificationTest.php)、[客户端测试](../tests/Feature/TatumChainReadClientTest.php)、[方案第 6.10 节](blockchain-payment-plan.md#610-btcltc-与-trc20-核验第五批未开放收款)。


## D-38 连续历史覆盖与订单原子入账

**状态：当前工作区第六批实现，未提交，仅隔离库与模拟接口验证（2026-11-11）。** 承接 D-35 至 D-37 的可靠线索和核验边界。**持续扫描与退订接管部分于 2026-11-18 被 [D-65](#d-65-退订后两轮地址补查替代持续扫块) 替代；以下为当时实现。** 新历史服务读取完整区块，按网络／下一高度合并最多 500 个请求的发现查询，继续扫描过期、冷地址及已入账请求；不依赖付款页打开、不复用旧地址、不按金额配单。请求游标和发现线索一起提交；只有追平新鲜链头才形成退订接管证明。新增扫描和自动记账开关均默认关闭。

ETH 通过 Geth callTracer 补齐内部价值转移；整块 trace 必须完整，核验另取交易 trace 并匹配顶层交易。撤销子树、委托调用的表面 value、自转和零值不作为收入。调用路径用作事件位置，顶层仍为 native:0，避免重复叠加。冻结 internal_transfers 能力，旧报价不静默重写。节点返回不是独立多源共识，真实 trace／历史权限必须单独验收。

扫描保存最近 64 个规范块哈希，发现分叉回到共同祖先并重新扫描、撤销孤块确认；超出窗口从起扫点补查并转审核。已记账异常保留原流水和付款事实，不自动伪造法币退款或冲正；人工处理界面仍待实现。链上 UTC 时间在数据库落库前转系统时区，避免无时区字段解释偏移。

`CryptoSettlementService` 在历史新鲜、无待核验或审核、所有有效事件均确认且总额恰好付足时，以商户 → 订单 → 请求锁序，在一个事务内提交净额加密余额、唯一收入流水、请求入账标记、订单付款事实与首次商户通知记录。调用现有 `OrderPaymentStatusService` 的独立链上入口，复用通知及事件；原法币网关拒绝链上订单。消息提交后发送，滞留的同一通知记录可重投；通知协议仍要求幂等。部分付款等待，异常款保留审核原因，资金不跨网络／资产或混入法币。

**限制：** 逐请求游标合并仍有长期数据库写入和分批重复查询成本，全年地址规模吞吐未验证；生产前需要容量／Credits 验收，必要时再演进全网络共享游标。统一建单、付款页、重开报价、取款和本地归集不由本批完成。

**依据：** [历史读取](../app/Services/CryptoBlockHistoryService.php)、[扫描服务](../app/Services/CryptoHistoryScanService.php)、[记账编排](../app/Services/CryptoSettlementService.php)、[状态入口](../app/Services/OrderPaymentStatusService.php)、[新增迁移](../database/migrations/2026_11_11_221155_add_history_tracking_to_crypto_payment_requests.php)、[历史测试](../tests/Feature/CryptoHistoryScanTest.php)、[入账测试](../tests/Feature/CryptoSettlementTest.php)、[方案第 6.11 节](blockchain-payment-plan.md#611-历史补查冷地址与自动入账第六批未开放收款)。


## D-39 统一链上下单与可恢复付款页

**状态：当前工作区第七批实现，未提交，默认关闭（2026-11-11）。** 承接 D-33 至 D-38 的附表、独立币账、连续补查与订阅代次规则。用户授权先完成统一下单、付款页、重开补查与显式重新报价；统计、取款与本地归集不在本批范围。

三个建单入口继续复用 `OrderCreationService`，以锁定渠道的 `payment_type` 分流。链上原币法币金额保留，USD 参考值与 `exchange_rate` 用原始汇率，汇损为零；法币手续费／净额写零且不创建法币结算。约定服务费在 `crypto_checkouts.fee_snapshot` 冻结，重新报价只更新币价、数量上浮和有效期，不追随渠道后来修改的费率。指定链上渠道用订单应用 website 校验回跳域名，仍要求渠道授权；法币指定渠道规则不变。

付款链接指向本地页面。GET 只读；受 CSRF、Host、token/IP 限流保护的 POST 保存准备意图，后台有界任务执行外部请求。完整旧历史 → 查回或恢复订阅 → 交接窗口再次补查 → 再核对远端健康和全部订单请求 → 发布地址。持续使用已健康的订阅不会延长期限。缺口或异常时保持不可付款，公开响应不带配置、公钥源或凭证。

过期不会因访问自动换价，须显式 requote 且附当前请求 ID；同一旧报价只允许一个直接后继。创建后继与更新当前指针同事务，派生预留可重试，旧地址永久保留。旧请求出现款项或未核验线索时阻止继续发布；不同请求不合并金额，正常收入依旧订单唯一。webhook 落地同样锁商户→订单→请求，避免绕过报价和记账并发边界。

实现选择：每单最多 50 个报价请求、普通重开 30 秒冷却、准备任务每十秒默认最多 5 个订单；这些是当前代码的资源边界，不是已验证的长期容量承诺。真实测试链、生产 MySQL、浏览器操作及长期吞吐仍待验证；`CRYPTO_CHECKOUT_ENABLED` 默认 false。

**依据：** [统一建单](../app/Services/OrderCreationService.php)、[后台准备](../app/Services/CryptoCheckoutService.php)、[公开展示](../app/Services/CryptoCheckoutPresenter.php)、[保护条件](../app/Support/CryptoCheckoutGuard.php)、[附表迁移](../database/migrations/2026_11_11_232321_create_crypto_checkouts_table.php)、[付款页测试](../tests/Feature/CryptoCheckoutTest.php)、[下单测试](../tests/Feature/CryptoOrderCreationTest.php)、[方案第 6.12 节](blockchain-payment-plan.md#612-统一下单付款页与重开第七批默认关闭)。


## D-40 独立资产后台与人工取款核销

**状态：当前工作区第八批实现，未提交（2026-11-12）。** 按用户授权增加后台独立余额、链上交易明细和取款审核；取款只做审核与账务确认，不实际出款。

保留 `crypto_ledger_entries.order_id` 收入唯一约束，另建取款申请与不可修改的 `crypto_withdrawal_events`。两类凭证共同记录资产总额变化及占用，不为复用流水表而放松订单幂等约束。全部币账变动仍由 `CryptoBalanceService` 完成，先锁商户，余额／状态／审计同事务。

申请人确定本金及同资产费用上限；审批保留占用，人工核销扣本金与实际费用并释放余款，不把其他资产 Gas 自动折算扣费。申请人可撤销待审单；平台可驳回，已通过审核的申请须确认未在线下支付后才能释放。重复终态处理不再扣账；已入账交易出现复核或链证据异常时暂停该资产支出，保留释放占用的途径。

新的查看、申请、审核、核销权限独立；审核和核销还要求平台身份及当前商户归属。列表与提交均做隔离，资金操作重新读取账号／权限并复用 TOTP。使用独立账页展示精确币数量，订单列表和聚合统计的币种口径仍待单独调整。

本期仅提供明确标注的人工账务核销，线下凭证没有自动链上真实性验证，不把 completed 解释为系统已出款。实际链交易核验、批量输出分配、异常收入处理与反向纠错不由本批实现。迁移已在隔离 SQLite 测试中执行，生产 MySQL 迁移／并发及真实浏览器仍待验证。

**依据：** [账务入口](../app/Services/CryptoBalanceService.php)、[当前权限与租户过滤](../app/Support/CryptoFinanceAccess.php)、[取款 Resource](../app/Filament/Resources/CryptoWithdrawalResource.php)、[迁移](../database/migrations/2026_11_11_234945_create_crypto_withdrawals_and_events_tables.php)、[资金测试](../tests/Feature/CryptoWithdrawalTest.php)、[后台测试](../tests/Feature/Filament/CryptoFinanceTest.php)、[方案第 9.3 节](blockchain-payment-plan.md#93-当前后台实现第八批仅人工账务核销)。


## D-41 区块链订单展示、人工对账与重组欠额

**状态：当前工作区第九批实现，未提交（2026-11-12）。** 用户授权补齐订单列表／汇率／服务费汇总与异常款处理；钱包自动化归集推迟到交易测试完成后。

链上订单保留原法币金额及原始汇率 USD 参考成交额，净入账与服务费使用币数量，网络／资产分别汇总。继续保留 `paidEver()` 的历史口径；冲正不抹去曾支付事实。订单当前币账优先取最近人工接受／调整记录，不把原收入和累计处理后金额重复累加。当前汇总是筛选订单的现值口径，不是已完成的月度服务费账单系统。

保留订单收入唯一、不可修改的原凭证，另追加 `crypto_payment_resolutions`。人工处理按整单收集全部历史付款地址，只接受完整且新鲜的历史证明和已核验、已确认的规范链事件。相同网络／资产可以经平台人工确认汇总；这是对 D-39“不同报价不合并”自动处理边界的显式人工例外，不改变自动入账门槛。非零实收可人工接受少付、迟到、多付；过期订单需同样的明确确认，取消等其他终态不自动恢复。

实现选择：以首次收入的冻结报价计算累计实际收款的百分比费和一次固定费；无原收入时选最早有款报价。人工处理费用不超过实收，全部冲正时一并撤销服务费；确认窗口展示处理后的费用及净额。该选择针对异常处理，不改变普通报价净额必须为正的规则。它是本批实现口径，不代表用户已另外确认费用减免政策。

重组冲正先用未占用余额，不够时形成独立欠额；保持取款占用的授权事实，禁止继续支出。新收入、取消／驳回释放的余额优先抵扣，全部保存欠额前后值。不用失败并留旧余额的方式跳过已取款后的损失，也不擅自把已批准取款标为未出款。

`crypto_payments.reconcile` 与查看权限独立，还要求平台身份、当前商户归属、TOTP、原因及明示确认。商户初期仅可查看，后续 [D-95](#d-95-商户角色可确认本商户的链上待审核订单) 开放本商户待审核订单的首次确认。补查操作同样留审计，并保持待复核直至人工确认。不在服务器签名、归集、发退款或验证线下出款；已完成取款的凭证纠错仍与本次收入调整分开。

**依据：** [账务服务](../app/Services/CryptoBalanceService.php)、[证据核对](../app/Services/CryptoPaymentEvidenceService.php)、[后台入口](../app/Filament/Resources/CryptoPaymentReviewResource.php)、[展示](../app/Filament/Support/CryptoOrderDisplay.php)、[汇总](../app/Services/CryptoOrderStatisticsService.php)、[迁移](../database/migrations/2026_11_12_001838_add_crypto_payment_reconciliation.php)、[资金回归测试](../tests/Feature/CryptoPaymentReconciliationTest.php)、[后台与统计测试](../tests/Feature/Filament/CryptoOrderPresentationTest.php)。

## D-42 区块链系统配置随部署迁移初始化

**状态：当前工作区实现，未提交（2026-11-12）。** 用户要求上线执行迁移时一并初始化后台区块链配置，避免仅依赖手工运行 Seeder。本条替代 D-35 的空初值初始化方式，不改变订阅、补查、核验和入账条件。

实现采用七项初始化基线：报价上浮 `0`、报价有效期 `3600` 秒、行情最大年龄 `300` 秒、订阅时长 `7200` 秒、订阅覆盖 `{}`、恢复订阅上限 `3`、扫描健康门槛 `300` 秒。上浮默认 0，不把此前举例的 2% 自动作为商户报价政策；这些数值是本次实现选择，正式启用前仍需按业务和链验证。

新迁移冻结本次初值，通过查询构造器在事务内补缺，并仅填充旧记录的 `NULL`／空字符串，保留非空值、`0` 和已有元数据；提交后逐项清配置缓存。Seeder 使用一致初值，只补缺。迁移不调用可变 Seeder、不持有钱包密钥或 Tatum 凭证、不启用收款，也不重算历史报价和账本。回滚保留配置，避免误删迁移前已有或管理员之后修改的数据。

**依据：** [数据迁移](../database/migrations/2026_11_12_163459_add_crypto_defaults_to_system_configs.php)、[配置 Seeder](../database/seeders/CryptoSettingsSeeder.php)、[迁移测试](../tests/Feature/CryptoSettingsMigrationTest.php)。部署步骤与参数见[方案第 6.8 节](blockchain-payment-plan.md#68-当前第三批代码的落地边界未开放收款)。

## D-43 应用级组合付款与动态逐笔收款

**状态：当前工作区实现，未提交（2026-11-13，按用户确认的最新方案）。** 仅新增父单表，不创建子单草稿，不提前创建所有远端支付；每次客户发起当前付款才创建真实 orders 子单。此方案替代讨论中的预拆草稿和全程固定支付方式方案：每轮允许重新选择原支付组内有权使用的渠道，已发起的一笔仍锁定原渠道和远端引用。

后续修订：每轮重新选渠道的规则已由 [D-45](#d-45-组合付款优先沿用已选支付渠道) 替代，改为原渠道可用时持续沿用。应用级开关及开启后修改应用通知版本的规则已由 [D-50](#d-50-支付组控制组合付款开关与最高金额) 替代，改为支付组独立开关和整单上限，组合单固定 V2。未决子单占用渠道额度的部分已由 [D-85](#d-85-渠道累计额度和笔数仅统计已成交订单) 替代，其余父子单、拆分金额和通知规则保留。

**原因与影响：** 单笔限额不足时进入独立组合收银台；本轮优先一次付清余额，否则在最高三个合格上限中随机选渠道，并随机收取上限的 70%～90%。日/月可用额度须能覆盖完整上限，真实订单占用在渠道锁内复查；不保证未来付款额度。父单锁和当前子单指针限制为串行付款，网络失败不可用新号替代未决订单。

应用开启组合同时选择 V2 通知，原 V1 体保持；每笔首次成功通知包含父单进度、真实子单数组、event_id 和付款 version。商户原订单只在全部付清后成功，完整 JSON 参与旧算法签名。查询、物流、邮件、广告和子单结算约束见 [API 协议](../doc/api.md#组合付款与-v2-通知) 与 [数据设计](database.md#组合付款数据演进2026-11-13当前工作区)。父单不参与余额记账。部分付款到期或异常需要核对，不自动退款，不伪造物流号。

**依据：** [CombinedOrderService](../app/Services/CombinedOrderService.php)、[CombinedPaymentRouter](../app/Services/CombinedPaymentRouter.php)、[CombinedPaymentStatusService](../app/Services/CombinedPaymentStatusService.php)、[核心测试](../tests/Feature/CombinedPaymentTest.php)。

## D-44 组合付款排除 COPY/CREATE 商品模式

**状态：按用户明确要求采用，当前工作区实现，未提交（2026-11-13）。** 补充 D-43 的渠道资格规则：组合付款仅使用 `MATCH` / `VIRTUAL`，空配置仍按既有 `MATCH` 默认处理；`COPY` / `CREATE` 不参与首笔、后续随机付款或余额一次付清。普通订单仍允许这两种模式，不能因为组合限制把本可普通全额付款的订单改成组合单。

**原因与影响：** 组合子单使用本笔金额的付款明细，未实现父单原商品到子单的分配；直接使用 COPY 会把付款描述当作商品名。按用户选择限制渠道，不改写现有创建/复制商品规则。组合报价和每次付款前均复查模式，已有未决子单的远端补建和付款链接复用同样受限；不自动取消外部支付、不删除原子单或释放未决占用，已发生的真实付款继续登记。无合格渠道时返回原 `COMBINE_PAYMENT_UNAVAILABLE`。未决子单的额度口径已由 [D-85](#d-85-渠道累计额度和笔数仅统计已成交订单) 替代。

**依据：** [渠道资格](../app/Services/CombinedPaymentRouter.php)、[报价校验](../app/Services/CombinedOrderService.php)、[真实建单与续付](../app/Services/OrderCreationService.php)、[路由回归](../tests/Feature/CombinedPaymentRoutingTest.php)、[未决子单回归](../tests/Feature/CombinedPaymentTest.php)。

## D-45 组合付款优先沿用已选支付渠道

**状态：按用户明确要求采用，当前工作区实现，未提交（2026-11-13）。** 替代 D-43 中每轮重新随机选渠道的规则；优先沿用已选报价渠道，否则使用最近一笔已付子单的渠道。报价过期或有其他限额更高的渠道不构成切换理由；原渠道不能一次收清但能按既有规则拆付时继续使用。原渠道可收清则一次收尾。

**切换条件：** 原渠道已停用/删除、不在商户可用范围或原支付组内、商品模式不符合 D-44，或日/月金额、日笔数、手续费及金额精度无法满足本笔规则。首次尚未选定渠道，或原渠道确实不合格时，才按原规则优先找可一次收清的渠道，否则从最高三个合格上限随机选一。切换后继续沿用新渠道，旧渠道恢复不自动回切；所有金额仍按原规则计算。

**数据与资金边界：** 使用已有报价 JSON 和按序号排序的已付子单记录，不新增字段或迁移。未决子单仍受 `current_order_id` 保护，网络失败不能换渠道另建一笔；回调、资金、查询和物流协议不变。依据见 [路由实现](../app/Services/CombinedPaymentRouter.php)、[渠道回归](../tests/Feature/CombinedPaymentRoutingTest.php)、[逐笔付款回归](../tests/Feature/CombinedPaymentTest.php)。

## D-46 组合订单及商户配置的独立查看权限

**状态：按用户要求采用，当前工作区实现，未提交（2026-11-13）。** 新增 `combined_orders.view`、`checkout_links.view`、`merchant_domains.view`、`replace_keywords.view`，可在「角色权限分配」独立授予。组合订单不再借用普通订单 `orders.view`；只能查看组合订单的账号可看父单和子单摘要，不能进入完整子单详情。

**读写边界：** 收款链接、自有域名、关键词替换的 `manage` 继续包含查看，`view` 本身不授予任何写权限。列表提供只读详情；创建、编辑、删除、关键词导入与域名验证显式验证管理权限和记录归属。仅隐藏按钮不足以授权，已打开操作提交时仍检查权限；商户用户只看本商户，商户级管理员只看名下商户，启用的超级管理员保留全局访问。

**数据与兼容：** 复用 Spatie 权限表，无迁移。新增权限由现有 Seeder 或角色模板保存补齐；新商户内置订单、物流、财务管理员模板增加组合订单查看，保持这些默认角色原来的组合订单可见能力。存量已保存模板和自建角色不自动扩权，需由超管按需勾选并保存同步。依据见 [权限定义](../app/Support/Permissions.php)、[角色模板](../app/Services/MerchantRoleProvisioningService.php)、[只读边界回归](../tests/Feature/Filament/ResourceViewPermissionsTest.php)、[组合订单回归](../tests/Feature/CombinedPaymentAdminTest.php)。

## D-47 链上支付与法币组合付款的合并边界

**状态：当前工作区合并兼容策略，未提交（2026-11-13）。** 用户要求消除两分支冲突并保留区块链支付及拆单组合付款。本次保留各自已实现的资金口径：链上支付仍是独立普通单和独立币种账本；组合付款只汇总法币真实子单。不据此推定已支持跨币种组合付款。

**原因与实现：** 现有组合父单保存两位法币总额，通过网关状态汇总；链上核验按最小币单位入账，不存在对应的父单累计协议。`CombinedPaymentRouter` 在报价、复用、建子单和续付入口排除 crypto；普通路由仍可选链上渠道，组合开关不阻止独立链上支付。混合组是否需拆单按各渠道实际口径判断：法币使用现有汇损汇率，crypto 使用原始汇率 USD；链上开关关闭时排除对应候选。

后续修订：组合开关移至支付组，通知版本按订单保存，见 [D-50](#d-50-支付组控制组合付款开关与最高金额) 与 [D-51](#d-51-通知协议随支付组自动确定并按订单保存)。未决订单计入渠道额度的规则已由 [D-85](#d-85-渠道累计额度和笔数仅统计已成交订单) 替代。

**额度与通知：** 保留组合分支新增的未决额度锁定读，并为 crypto 使用相同原始汇率金额；链上原子入账同步更新 consumed 状态。API 同时保留父子身份和链上公开状态；V2 订单的链上通知仍是独立 `single` 事件，不产生法币结算。公开组合页的四种请求各自限流，状态轮询不消耗付款配额。

**依据：** [统一下单](../app/Services/OrderCreationService.php)、[渠道路由](../app/Services/PaymentService.php)、[组合路由](../app/Services/CombinedPaymentRouter.php)、[共存回归](../tests/Feature/CryptoCombinedPaymentCompatibilityTest.php)、[链上补查回归](../tests/Feature/CryptoCheckoutTest.php)。不新增数据库迁移，不改变钱包签名／归集和审核取款边界。

## D-48 组合收银台仅英文且完成后不返回商户

**状态：按用户明确要求采用，当前工作区实现，未提交（2026-11-13）。** 组合付款的客户收银台只显示英文，移除语言切换入口；旧中文参数和会话语言偏好不再生效，报价及发起付款的错误提示也固定英文。

**完成行为：** 订单付清后显示 “Your order has been paid in full.”，不提供返回商户链接，不自动跳转商户页面。首次加载已付清订单和轮询确认最后一笔均使用该提示，并隐藏付款说明及操作；后续短暂网络错误不覆盖已经确认的付清提示。原币累计金额和付款记录仍可查看。

**接口边界：** 收银台状态接口不再下发 `return_url`，父单保存的商户地址不删除；发送给 WordPress 的子单回跳仍指向组合收银台。商户以原 webhook 和查询协议确认成功。此决定仅调整组合收银台，不修改普通付款流程、后台及 API 文档的语言支持，无数据库迁移。依据见 [入口](../app/Http/Controllers/CombinedPaymentController.php)、[页面](../resources/views/payment/combined.blade.php)、[交互](../resources/js/combined-payment.js)、[页面回归](../tests/Feature/CombinedPaymentTest.php)、[前端状态回归](../tests/JavaScript/combined-payment.test.mjs)。

## D-49 组合物流回传用父级原商户号定位订单

**状态：按用户明确要求采用，当前工作区实现，未提交（2026-11-13）。** 商户网站物流接收端通常只认识原商户订单号，因此组合子单的物流回传将 `merchant_order_no` 改为父级原号，另用 `child_merchant_order_no` 保存真实子商户号。子单系统号 `order_no` 及原有父单引用继续保留，完整请求体参与原 HMAC 验签；具体字段与示例见 [API 协议](../doc/api.md#商户物流上传与回传)。

**边界与兼容：** 每个子单仍独立保存物流、生成回传快照和重试；商户可按原商户号 + 真实运单号去重。普通订单回传、商户上传物流的子商户号、支付站点物流同步和支付结果 webhook 不变。无表结构变更，既有审计快照不重写；需要更新旧回传时，通过订单详情手动推送生成新格式快照，同时停止该子单旧待发或重试任务。依据见 [回传服务](../app/Services/MerchantShipmentSyncService.php)、[物流回传回归](../tests/Feature/MerchantShipmentSyncTest.php)。

## D-50 支付组控制组合付款开关与最高金额

**状态：按用户明确要求采用，当前工作区实现，未提交（2026-11-14）。** 组合付款开关从应用移到支付组，支付组另设整笔组合订单的 USD 最高金额。开启必须填写正数、最多两位小数；按实际汇率（含汇损）折算后的总应付金额比较，等于上限允许，超过则返回 422 / `COMBINE_AMOUNT_LIMIT_EXCEEDED`，不保存父子单或创建远端支付。缺失或非正数上限不表示无限额。

后续修订：下述“应用通知版本控制普通单”的规则已由 [D-51](#d-51-通知协议随支付组自动确定并按订单保存) 替代，应用不再提供协议选择；支付组组合开关自动决定新普通单的 V1/V2，并在订单上保存。

**生效范围：** 同一应用下，各支付组独立配置。统一下单服务在商户→支付组锁内复查开关和上限，API、手工下单与公开收款链接共用。上限仅控制新组合单；普通单和指定渠道保留原规则，已建父单可幂等获取并继续付清，后续关闭组合开关或降低上限不截断付款。

**通知与结构：** 移除应用开关及保存时强制 V2 的逻辑，应用通知版本仅控制普通单；组合父单始终固定 V2，不修改应用设置。支付组新增布尔开关（默认关闭）及可空 decimal(15,2) 上限，应用删除原开关字段。按用户说明当前尚未上线，仅做结构调整，不搬迁旧应用配置、不回填、不保留旧字段兼容。此决定替代 D-43 的开关归属和应用通知联动约定。

**依据：** [下单服务](../app/Services/OrderCreationService.php)、[支付组表单](../app/Filament/Resources/PaymentGroupResource.php)、[组创建服务](../app/Services/PaymentGroupMethodService.php)、[字段迁移](../database/migrations/2026_11_14_143454_move_combined_payment_settings_to_payment_groups.php)、[创建回归](../tests/Feature/CombinedPaymentTest.php)、[后台回归](../tests/Feature/CombinedPaymentAdminTest.php)。协议见 [API 手册](../doc/api.md#支付组开关金额上限与创建)。

## D-51 通知协议随支付组自动确定并按订单保存

**状态：按用户提出的简化规则采用，当前工作区实现，未提交（2026-11-14）。** 应用移除通知协议选择及 `webhook_version` 字段。支付组开启组合付款时，该组新普通单与组合单都使用 V2；关闭时新普通单使用 V1，无额外配置开关。

**订单快照：** `OrderCreationService` 在普通单建单时写入 `orders.webhook_version`，组合父单固定 V2，子单继承父单版本。首次通知读订单版本，重试继续使用原通知快照；后续切换组开关、幂等重提、关闭组合后的子单续付都不改变已经确定的协议。字段扩展和验签规则本身不变。

**结构与范围：** 新增 orders 的 unsigned tinyint 版本列（默认 1），删除应用版本列；按当前测试阶段要求不迁移旧配置、不增加旧字段兼容读取。该决定替代 D-50 中应用为普通单单独选择协议的部分。依据见 [下单服务](../app/Services/OrderCreationService.php)、[通知服务](../app/Services/OrderNotificationService.php)、[结构迁移](../database/migrations/2026_11_14_172734_move_webhook_version_from_applications_to_orders.php)、[协议及签名回归](../tests/Feature/CombinedPaymentTest.php)、[后台回归](../tests/Feature/CombinedPaymentAdminTest.php)。

## D-52 组合付款仅允许超管或直属管理员开启

**状态：按用户要求采用，当前工作区实现，未提交（2026-11-14）。** 创建启用组合付款的支付组，或将现有支付组从关闭改为开启，只允许启用的超级管理员，或商户当前 `owner_id` 指定且具有支付组管理权限的商户级管理员。绑定具体商户的普通账号即使具有支付组管理权限，也不能开启；其他商户的管理员同样没有授权。

**执行与范围：** 表单禁用无权限的启用入口，创建和编辑保存时在商户行锁内另行校验；不信任传入开关或页面首次加载时的归属。普通商户保留原有支付组管理能力，可以保存已经开启的状态或关闭，但关闭后不能重新开启，旧页面也不能恢复已经关闭的开关。关闭后既有组合父单续付、订单通知协议快照仍沿用 D-50 / D-51，无新增表字段或权限项。

**依据：** [权限与创建服务](../app/Services/PaymentGroupMethodService.php)、[支付组表单](../app/Filament/Resources/PaymentGroupResource.php)、[编辑保存校验](../app/Filament/Resources/PaymentGroupResource/Pages/EditPaymentGroup.php)、[权限与伪造提交回归](../tests/Feature/CombinedPaymentAdminTest.php)。

## D-53 API 文档按协议版本独立展示

**状态：按用户要求采用，当前工作区实现，未提交（2026-11-14）。** `/docs/api` 默认显示最新 2.0，语言切换右侧提供版本按钮，通过 `?version=1.0|2.0` 选择。两种语言都使用各自独立的 `api_docs_v1.php` / `api_docs_v2.php` 接口正文，共享签名和附录由原 `api_docs.php` 提供。版本由固定白名单映射到语言文件，非法值返回 404。

**内容与边界：** 1.0 展示普通订单和 V1 支付通知，不夹杂组合付款字段、示例和错误码；2.0 展示普通单与组合付款，普通单示例也采用完整 V2 通知。两版仍说明当前共用的 API 路径，切换只影响文档，不改变订单协议或后台配置。语言切换保留所选版本，版本切换保留语言，两者都保留稳定章节锚点。公开配置附录和不读取私有应用凭证的约束保留，无数据库变更。

**依据：** [入口](../app/Http/Controllers/ApiDocumentationController.php)、[页面](../resources/views/api-documentation.blade.php)、[中文 1.0](../lang/zh_CN/api_docs_v1.php)、[中文 2.0](../lang/zh_CN/api_docs_v2.php)、[英文 1.0](../lang/en/api_docs_v1.php)、[英文 2.0](../lang/en/api_docs_v2.php)、[版本与示例回归](../tests/Feature/ApiDocumentationTest.php)、[双版公开配置附录](../tests/Feature/ApiDocumentationReferenceTest.php)。

## D-54 Telegram 平台机器人快速绑定

**状态：按用户提出的简化需求实现，当前工作区未提交（2026-11-16）。** 商户不再需要各自创建机器人和查找 Chat ID。平台统一配置一个机器人，商户在服务配置页选择个人或群聊，通过 Telegram 深链接完成绑定；原有自建机器人仍可使用。当前沿用每商户一个接收目标，个人与群聊二选一，新绑定成功才替换旧目标并启用通知。

**权限与凭证：** 平台 Token 只由服务端部署配置持有。未绑定或已关闭通知的商户不自动收到通知，自建模式不回退平台凭证。绑定链接 10 分钟有效、仅可消费一次；重新生成、保存 Telegram 配置或解除绑定都会撤销旧链接，避免旧请求覆盖后续设置。数据库仅保存令牌摘要。生成和回调都检查账号、商户启用与当前管理权限，商户转交后原管理员的链接失效；群聊另校验 Telegram 群主/管理员。回调独立验证 Telegram Secret Header，不复用商户 API 签名或后台登录态。

**实现与运维：** 商户行锁串行化配置变化，目标更新与令牌消费同事务；重复回调不重复改绑，群管理员查询失败返回 503 等待上游重试。页面轮询只更新 Telegram 区块。平台通过 `telegram:register-webhook` 校验机器人用户名和群组能力后注册回调，不丢弃既有待投递消息。部署需执行新增迁移并完成平台机器人配置，操作见 [部署手册](../doc/deployment.md#31-telegram-快速绑定)。

**依据：** [绑定服务](../app/Services/TelegramBindingService.php)、[回调控制器](../app/Http/Controllers/TelegramWebhookController.php)、[通知服务](../app/Services/TelegramNotificationService.php)、[配置页面](../app/Filament/Pages/ServiceSettings.php)、[绑定回归](../tests/Feature/TelegramBindingTest.php)、[页面回归](../tests/Feature/Filament/ServiceSettingsTest.php)、[注册命令回归](../tests/Feature/TelegramWebhookRegistrationTest.php)。

## D-55 区块链运行配置集中管理与密钥加密

**状态：当前工作区实现，未提交（2026-11-16）。** 用户确认 `APP_URL` 保留环境配置，其他区块链平台运行参数统一放入 `system_configs`。本条替代 D-35～D-42 关于 Tatum 凭证、开关、网络策略继续从环境变量读取的部分，不改变钱包只读、商户公钥模板和独立账本边界。

运行服务、回调和命令经 `CryptoRuntimeSettings` 读取数据库，不在服务提供者启动阶段加载数据库配置，也不把解密凭证写入 Laravel 配置缓存。普通参数保留原值列；API Key／HMAC 用独立 encrypted TEXT 列，普通值清空、模型隐藏、后台只显示已设置状态，输入留空保留，显式清除才删除。共享缓存仅保存密文，保存后失效，事务内不缓存未提交配置。

后台仍只允许启用的超级管理员保存。验证 HTTPS origin、哈希、确认数、时间范围、密钥长度及测试合约地址。凭证修改和订阅创建以配置行锁串行；任一使用相关凭证的非冷订阅存在时，拒绝直接替换／清除，以免通知失验或无法退订。安全退订完成后允许更换，新代次创建前同步 HMAC。回调域名变更仅用于新代次，部署方继续保留旧回调入口。确认策略仍按请求冻结。新下单开关与既有订单处理分开，关闭新下单不会停止原付款页和后台核验入账。

新增迁移一次性读取旧有效配置缓存或环境，优先保留数据库已有值；新安装保持关闭。完成迁移后 `.env` 旧键失效，不作为运行回退。数据回滚保留配置，有密文时禁止删除密钥列。未执行真实供应商请求或业务库迁移。

**依据：** [读取入口](../app/Support/CryptoRuntimeSettings.php)、[安全保存](../app/Services/CryptoRuntimeSettingsService.php)、[配置模型](../app/Models/SystemConfig.php)、[迁移](../database/migrations/2026_11_16_163325_move_crypto_runtime_settings_to_system_configs.php)、[密钥测试](../tests/Feature/CryptoSecretSettingsTest.php)、[运行配置测试](../tests/Feature/CryptoRuntimeSettingsTest.php)、[部署说明](../doc/deployment.md#32-区块链系统配置与升级)。

## D-56 管理员 Telegram 与支付通道通知归属

**后续修订：** 下述通知接收人和无归属时广播规则由 [D-58](#d-58-telegram-按业务归属统一管理) 替代；管理员绑定能力保留。

**状态：按用户确认采用（2026-11-16）。** 超级管理员和商户级管理员在账号设置页给自己保存 Telegram 接收目标，不在「平台管理 → 管理员」编辑页。可选平台机器人的个人或群聊快速绑定，也可填写自建 Bot Token 和 Chat ID。规则与商户服务配置相同：每名管理员只有一个接收目标，保存自建配置会替换快速绑定；快速绑定未完成时不能只保存平台模式。链接只能由本人生成和完成。账号停用或不再是平台账号后，未完成链接失效。这块配置与姓名、密码分开保存。普通商户用户仍使用服务配置里的商户机器人。

**通知：** 支付通道因网关账号不可用或连续建单失败被自动禁用时，默认仍按通道归属发送：商户自有通道只通知该商户；系统通道通知 `owner_id` 对应管理员。没有归属管理员时通知所有启用的超级管理员。订单、物流和支付组无可用通道的通知默认仍发给商户。接收人可以在「通知接收人」页面改掉，见 [D-45](decisions.md#d-45-telegram-通知接收人可配置)。未绑定或未启用则跳过。

**依据：** [账号设置](../app/Filament/Auth/EditProfile.php)、[绑定服务](../app/Services/TelegramBindingService.php)、[通道通知](../app/Services/PaymentChannelTelegramNotifier.php)、[回归](../tests/Feature/AdminTelegramBindingTest.php)。

## D-57 Telegram 通知接收人可配置

**已替代：** 接收人选择方案由 [D-58](#d-58-telegram-按业务归属统一管理) 替代，以下保留为历史记录。

**状态：按用户确认采用（2026-11-16）。** 超级管理员在平台管理的「通知接收人」页面，为每一种正在发送的 Telegram 通知勾选接收人。全平台共用一套规则，商户和商户级管理员不能改。可选：事件所属商户、通道归属、使用该通道的商户、全部已启用超级管理员、不发送。「不发送」不能和其他选项同时选择。没有对应通道的通知不能选通道归属或使用该通道的商户。

**默认与未配置：** 没保存过的模板沿用原来的接收人。通道自动禁用发给通道归属；站点商品同步发给使用该通道的商户；其余订单、退款拒付、争议、物流和没有可用通道发给事件所属商户。无效或空的保存值回退到这个默认，不因此停发。付款链接邮件和绑定测试消息不进入这个页面。

**发送：** `TelegramNotificationRouter` 在各通知入口解析接收人。同一条消息里的订单内容会发给每一个被勾选的对象。同一商户或同一管理员只发一次。没有可用机器人、已关闭或触发限流时跳过，不影响原业务结果。物流异常在有可用接收人但发送失败时继续重试；物流回传失败没有可用接收人时仍标为 `unavailable`，选择不发送则结束这批提醒，避免反复重试。

**依据：** [接收人页面](../app/Filament/Pages/TelegramNotificationRoutes.php)、[路由](../app/Services/TelegramNotificationRouter.php)、[回归](../tests/Feature/TelegramNotificationRouterTest.php)、[页面回归](../tests/Feature/Filament/TelegramNotificationRoutesPageTest.php)。

## D-58 Telegram 按业务归属统一管理

**后续修订：** 正文和订单信息的分框编辑由 [D-59](#d-59-telegram-完整消息统一编辑) 替代；本节归属与发送策略保持。

**状态：按用户确认的归属规则实现，当前工作区未提交（2026-11-16）。** 仅完善 Telegram，分为商户通知 13 项和支付通道通知 7 项。商户通知按订单/事件/任务/支付组所属商户发送；支付通道通知包含禁用、连续失败禁用、支付链接创建失败、源网站建单、源网站付款成功和商品同步完成/失败，均按当前通道归属发送。商户专属通道发给商户，系统通道发给 `owner_id` 对应管理员；源网站两项不经商户反查管理员。系统通道缺少归属时跳过，不回退其他管理员，不广播已分配商户。

**后台：** 超级管理员在「Telegram 通知管理」按两类查看、搜索和筛选，每条单独维护启用状态、正文、变量预览与适用策略。源网站付款成功次数默认 5（允许 1–5），无可用通道冷却默认 10 分钟、争议审核网关状态提醒冷却默认 1440 分钟，争议到期提醒默认提前 24 小时，未发货提醒默认超 10 天且系统时区每天 10:00。这些是通知参数，不修改下单、资金或物流异常判定阈值。恢复默认只影响当前项，实际接收人预览不发送消息、不暴露 Token 或 Chat ID。

**正文与存储：** 白名单变量仅做字符串替换和 HTML 转义，不执行代码；订单信息在消息内容编辑区单独展示，允许按通知调整字段、顺序和文案，预览与发送共用模板。该区块追加在正文后，汇总消息对每笔订单重复渲染；留空恢复默认订单信息。配置 `order_template` 最大 1000 字符，替换后的订单信息同样限长，给正文保留消息长度预算；历史配置缺少此项时使用默认，不改写已有正文。新设置保存在 `system_configs.telegram.notification_settings`，首次保存创建并按项合并；无新增表或迁移。旧路由选择失效，仅在尚未保存新设置时继承旧 `none` 停发状态。用户明确不需要发送记录，因此不新增通知历史表或页面；已有物流重试状态、争议提醒去重和运行错误日志继续保留。

**依据：** [通知类型](../app/Support/TelegramNotificationKind.php)、[配置](../app/Services/TelegramNotificationSettings.php)、[模板](../app/Services/TelegramMessageTemplate.php)、[发送路由](../app/Services/TelegramNotificationRouter.php)、[后台](../app/Filament/Pages/TelegramNotificationRoutes.php)、[配置回归](../tests/Feature/TelegramNotificationSettingsTest.php)、[调度回归](../tests/Feature/TelegramNotificationScheduleTest.php)。

## D-59 Telegram 完整消息统一编辑

**状态：按用户明确要求实现，当前工作区未提交（2026-11-17）。** 正文与订单信息合并为一个完整消息模板，编辑框直接回填全部文字和变量。默认消息继续包含订单信息，但用户删除或重排后，发送时不再追加隐藏内容。预览使用示例数据，与实际发送共用渲染、转义、限长和分条路径。

**变量与汇总：** 原事件变量含义不变；订单信息使用 `:order.*`，避免退款金额、折算金额覆盖订单原币金额。未发货及物流回传失败支持一组 `[orders]…[/orders]`，每笔订单重复该段，段外文字作为每条消息的开头和结尾。物流回传的应用名、商户引用号、运单号、失败原因改为可编辑的 `:shipment.*`；订单及物流变量仅允许出现在重复区内。允许删除整个重复区只发送汇总文字，不允许空重复区作为整条消息。分条时保持每笔订单与提醒 ID 对应，物流回传最多每条 5 笔。

**兼容与长度：** 同一配置 JSON 使用 `message_template` 区分新完整模板；旧 `template` 与 `order_template` 读取时合成，不写库、不覆盖自定义文案，下次保存只替换当前通知项。空模板使用完整默认值。模板最多 4000 字符；动态事件值、订单值和物流值分别沿用 200／100／50 字符限制，输出按转义后的 UTF-16 长度限制为 4000，不切断 HTML 实体或 UTF-16 字符对；汇总为订单重复区保留至少 2000 的长度预算，过长单段按预览规则截短。只做白名单替换，不执行模板代码；不新增迁移、接收人选择或发送记录。

**依据：** [统一模板](../app/Services/TelegramMessageTemplate.php)、[兼容读取与保存](../app/Services/TelegramNotificationSettings.php)、[单框编辑与预览](../app/Filament/Pages/TelegramNotificationRoutes.php)、[渲染回归](../tests/Feature/TelegramMessageTemplateTest.php)、[编辑与发送一致性回归](../tests/Feature/Filament/TelegramNotificationRoutesPageTest.php)。


## D-60 商城插件同仓管理、独立发布与 API 协议同步

**状态：按用户明确要求实现，当前工作区未提交（2026-11-17），未生产发布。** WordPress PayPal 与信用卡源码迁入 `plugins/wordpress/`，各自保留 slug、主文件及配置标识，以独立 `plugins/{slug}/v{version}` tag 构建安装包。Laravel 负责插件目录、公开元数据和下载，版本文件保存在配置磁盘，生产支持 OSS；运行应用的部署版本不充当插件最新发布版本。

**更新兼容：** 原独立仓库保留过渡 Release，让已安装的旧 GitHub 更新器取得新包。新更新器按插件标识请求本项目，使用固定版本地址，校验大小和 SHA-256；更新请求不携带商户 API Key 或 GitHub Token。稳定元数据只在上传完成后切换，同一版本不同包或协议拒绝覆盖。商城插件使用 PHP 7.4 兼容语法，独立于 Laravel 服务端检查。

**协议同步：** 商户 API 请求、响应、签名、通知和物流实现与文档进入 `PluginProtocol` 指纹范围；变化必须同时检查两个插件、补充适配回归、更新指纹并递增版本，CI 与打包命令检查该要求。v2 仍沿用原订单 API 路径；组合付款只有父单付清才确认商城支付，部分付款、重复及乱序通知保留进度，不因重试另造商户订单号。通知事件采用完整体验签，金额以十进制字符串核对，物流映射到真实子单。

**依据：** [协议检查](../app/Support/PluginProtocol.php)、[发行服务](../app/Services/PluginReleaseService.php)、[客户端状态处理](../plugins/wordpress/sscpay-payment-paypal/includes/class-sscpay-paypal-order-state.php)、[服务端与插件契约](../tests/Feature/WordPressV2ContractTest.php)、[发布操作](../doc/deployment.md#电商插件发布与更新)。

## D-61 日常部署自动同步插件

**状态：按用户明确要求实现，当前工作区未提交（2026-11-17），未在线上执行。** 补充 D-60 的发布入口：日常上线统一运行 `deploy.sh`，由 `plugins:sync` 自动发现、构建并发布已接入插件，使源码部署同时生成下载中心所需安装包和稳定索引。GitHub tag 发布继续负责 Release 附件和旧仓库镜像。

**原因：** 只部署源码不会同步 Git 忽略的本地安装包，下载页面可能显示“安装包尚未发布”；手工记忆插件发布、缓存和队列命令容易遗漏。用户要求将后续上线必需操作统一纳入部署入口。

**执行身份：** root 启动时自动识别账号：优先采用本站运行目录的唯一非 root 属主，其次采用项目目录与 `.env` 的唯一非 root 属主，均无证据时才参考 PHP-FPM worker 的唯一非 root UID；每级出现冲突、无候选或 UID 无系统账号时停止。非 root 启动沿用当前账号；`DEPLOY_USER` 保留为显式覆盖，不能与实际执行身份不符。通过 `runuser` 或非交互 `sudo` 切换后，先检查代码、Git、依赖、缓存、插件及前端目录和已有文件的实际权限，再创建锁并部署。`--check` 仅预检，不进入维护模式；权限不足报告路径，不自动修改属主或 ACL。此方式使普通部署无需反复指定账号，并解决非交互 Composer 因 root 禁用插件的问题。

**前端运行环境：** 登录账号与部署账号可能使用不同的 Node。按显式 `DEPLOY_NODE_BIN`、站内工具目录、`/opt/sscpay-node/bin`、原 PATH 的顺序选择可访问的配套 Node/npm，Node 兼容性在维护模式前检查；npm 安装启用严格引擎校验。缓存固定到站点私有的 `storage/app/deploy-cache/npm`，预检并准备目录，内容缓存允许只读，索引与日志需要可写。既有 nvm 运行时可由管理员一次性迁入共享目录，部署脚本不安装系统软件或修改 root 家目录权限。

**影响与边界：** 脚本在维护模式下更新，并在迁移前完成协议和插件版本预检；失败停止且保留维护状态，不自动回滚数据库。相同版本内容可重试，缺失索引或 ZIP 可由相同源码补齐；版本冲突、降级仍拒绝发布。使用配置中的插件磁盘，OSS bucket/prefix 需与网页运行环境一致；本地存储需要持久化，多实例部署由平台统一调度。预检不试写远端，多个插件的稳定入口不作为一个存储事务切换。

**依据：** [部署脚本](../deploy.sh)、[同步命令](../app/Console/Commands/SyncPluginReleases.php)、[发布服务](../app/Services/PluginReleaseService.php)、[命令回归](../tests/Feature/SyncPluginReleasesTest.php)、[隔离的部署流程回归](../tests/Feature/DeploymentScriptTest.php)、[部署操作](../doc/deployment.md#9-日常自动部署)。

## D-62 全额退款后转拒付仅补扣拒付费

部分退款的人工确认入口与剩余本金规则由 [D-63](#d-63-部分退款人工转拒付扣剩余本金及拒付费) 补充；以下全额退款规则保持。

**状态：针对本次退款转拒付需求在当前工作区实现，未提交（2026-11-17）。** 拒付拦截可能先以退款通知到达；已有全额退款账务的订单可由具备拒付权限的人员在订单详情页转为拒付，只额外收取一次拒付手续费。普通退款通知不自动判定拒付，部分退款继续要求人工核对本金。

**原因与影响：** 原实现禁止所有有退款金额的订单拒付，无法补扣拦截费；直接再扣全额会重复扣本金。复用 `BalanceService::chargeback()`，在商户→订单锁内重读退款金额和费用快照，保留原退款本金、退款费及结算审计，只扣拒付费。全额退款转换追加零本金的 `chargeback` 凭证，兼容既有防重、主状态推导、可靠待办和待入账筛选，零手续费也有凭证。真实网关拒付确认复用该路径；重复回调或查询不再扣费，后续 `paid/refunded` 结果不覆盖拒付事实。

后台按钮使用“退款转拒付（补扣手续费）”，弹窗金额按订单 `chargeback_fee_snapshot` 展示并扣款，旧单 NULL 回退原渠道配置，显式 0 不回退。沿用 Resource 商户范围、提交时权限复查及 `FinanceSecurity` TOTP，不新增远端退款动作、迁移或历史批量转换。统计保留原退款，转换当天计一笔拒付、拒付新增本金为 0，费用仍独立记账。

**依据：** [账务服务](../app/Services/BalanceService.php)、[订单详情动作](../app/Filament/Resources/OrderResource/Pages/ViewOrder.php)、[退款与拒付回归](../tests/Feature/GatewayRefundChargebackTest.php)、[后台权限与 TOTP 回归](../tests/Feature/Filament/OrderLifecycleActionsTest.php)、[结算分类回归](../tests/Feature/OrderSettlementBalanceTest.php)、[统计回归](../tests/Feature/OrderStatsAggregatorTest.php)、[MySQL 并发回归](../tests/Feature/MySqlSettlementConcurrencyTest.php)。

## D-63 部分退款人工转拒付扣剩余本金及拒付费

**状态：用户明确选择“剩余本金＋拒付费”；当前工作区实现，未提交（2026-11-17）。** 例如 USD 100 订单已退 USD 30、拒付费 USD 15，本次人工转拒付再扣 USD 85。补充 D-62 的全额退款转换，不将普通退款自动认定为拒付。

**原因与影响：** 部分退款后再扣整单本金会重复扣款，只扣手续费又会漏掉剩余本金。后台“部分退款转拒付”展示已退本金、剩余本金、拒付费和合计，要求理由、拒付权限及 TOTP。`BalanceService::chargebackPrincipalAmount()` 在锁内按实际记账的 USD 退款计算剩余本金，核对退款单原币合计、USD 合计与本金台账；异常历史数据先核对，不猜金额。转换保留原退款和已收退款费；本金依次消耗本单待结算、本单循环保证金，再由可提现承担，拒付费直接扣可提现。

网关自动拒付遇部分退款仍转人工待办，不能用无操作人的自动路径代替金额确认。人工补录凭证后可核销原待办；后续网关又报退款时，不重复扣已由退款＋拒付结清的本金。可靠待办、生命周期与资金释放查询均识别拒付凭证，避免因原退款累计未达全额而永久阻塞出款。统计按实际退款本金与拒付剩余本金分别归日，不重复计本金；不新增迁移、商户 API 协议或远端退款操作。

**依据：** [账务服务](../app/Services/BalanceService.php)、[可靠记账](../app/Services/OrderAccountingService.php)、[生命周期](../app/Services/OrderLifecycleService.php)、[订单详情](../app/Filament/Resources/OrderResource/Pages/ViewOrder.php)、[退款与拒付回归](../tests/Feature/GatewayRefundChargebackTest.php)、[后台操作回归](../tests/Feature/Filament/OrderLifecycleActionsTest.php)、[MySQL 并发回归](../tests/Feature/MySqlSettlementConcurrencyTest.php)。

## D-64 OpenCart 两代独立安装包与共享协议客户端

**状态：按用户要求实现，当前工作区未提交（2026-11-17），未生产发布。** 用户要求同时支持 OpenCart 3.x、4.x。新增 `sscpay-opencart3` 与 `sscpay-opencart4` v1.0.0；每包注册 PayPal 和信用卡，不共用不同平台的可安装目录。3.x 使用传统 MVC 与 `upload/`；4.x 使用命名空间与扩展目录，兼容早期 `getMethod` / 字符串支付方式及后期 `getMethods` / 多选项结构，避免在公开动作地址依赖不同版本的方法分隔符。

**复用与边界：** 协议、金额计算、状态归约、存储和模板维护在 `plugins/opencart/shared/`，由构建白名单注入两个包。客户端无 Laravel 运行依赖，以订单币种汇率快照换算，沿用原商户号重试；完整签名通知及主动查询验证身份、币种和金额，组合单只在全额收齐后更新商城已付款分类。商城 MySQL 命名锁、独立状态、事件和物流去重共同防止重复状态副作用。管理端查询为只读，发货前验证全额付款并拆分到真实子单；不提供循环扣款或真实退款操作。

**发布与同步：** 两个包均加入下载中心、`plugins:sync`、协议与版本检查、CI 契约回归和 tag 发布；4.x 公开下载及 Release 附件固定名 `sscpay.ocmod.zip`，供安装器识别 `sscpay` 代码。OpenCart 后台提供版本、下载地址及校验值检查，升级通过安装包 / 覆盖扩展目录完成，保留订单记录。服务端 API 本次未变，不递增现有 WordPress 版本；以后协议关联文件变化须检查并递增全部四个包。

**验证边界：** 契约测试覆盖两代 PayPal / 信用卡、真实 Laravel API 建单与同号重试、分次付款通知、主动查询及双向物流；独立 MySQL 库验证建表、事务回滚、nonce 与同单四并发。打包后入口在模拟注册表中执行，本机 OpenCart 3.0.3.8 Twig 能渲染并转义模板；完整商城安装、4.x 运行时、主题 / 第三方结账、库存与优惠券联动及真实收款尚需专用测试站验收。

**依据：** [共享客户端](../plugins/opencart/shared/Gateway.php)、[两个安装包清单](../plugins/opencart/sscpay-opencart3/plugin.json)、[4.x 清单](../plugins/opencart/sscpay-opencart4/plugin.json)、[契约回归](../tests/Feature/OpenCartV2ContractTest.php)、[MySQL 回归](../tests/Feature/OpenCartStorageTest.php)、[操作说明](../doc/deployment.md#opencart-安装配置与升级)。


## D-65 退订后两轮地址补查替代持续扫块

**状态：用户确认，当前工作区实现，未部署（2026-11-18）。** 替代 D-35 的连续历史接管退订门槛和 D-38 的持续冷地址扫块；保留 RPC 核验、事件幂等、独立账本及人工异常款边界。

**决策：** 按整单首次实际退订时间固定 +72／+168 小时两轮地址补查，每三小时调度到期计划。每轮读取所有历史报价地址的完整地址交易索引，固定本轮链头并持久化分页；两轮以唯一键去重。第 7 天可覆盖停机遗漏的第 3 天并保留审计。订阅重开、重新报价或手动查询不新增这两轮。后台订单列表、详情和异常款页面支持即时入队的地址查询，现有审核重新核查接入同一任务，分别沿用当前租户权限和审核权限／TOTP。

**原因与费用：** 不再为无限增长的旧地址持续读块。两轮是业务查询次数，不是 HTTP 次数；分页、内部转账和交易核验仍按实际调用计费。失败最多三次后停止自动重试，保留错误并允许另发手动任务。已发现未确认交易继续按原确认任务处理，手续费和法币账务口径不变。

**一致性与边界：** 退订成功与计划落库同事务。地址 API 只给出交易线索，RPC 决定真实金额、规范链归属和确认结果；完整查询期间阻止提前自动入账。正常回调不再依赖不断刷新的历史扫描证明。迟到、少付、多付、历史地址同时来款及重组异常仍人工处理，不自动冲正。第 7 天以后新增转入／深度重组不再保证自动发现，需手动查询或合法链接重开；索引延迟和套餐／测试链权限须真实联调。

**部署与依据：** [增量迁移](../database/migrations/2026_11_18_111740_create_crypto_address_checks_table.php)、[计划与执行](../app/Services/CryptoAddressCheckService.php)、[地址分页](../app/Services/CryptoHistoryScanService.php)、[Tatum 适配](../app/Services/TatumAddressHistoryClient.php)、[调度](../routes/console.php)、[回归](../tests/Feature/CryptoAddressCheckTest.php)。`deploy.sh` 在迁移后自动初始化旧取消记录；保留审核数据，非空审计拒绝向下迁移。测试与人工验收步骤见[开发方案](blockchain-payment-plan.md#611-历史补查冷地址与自动入账第六批未开放收款)。


## D-66 售后订单独立列表与退款转拒付展示时间

**状态：用户确认方案后在当前工作区实现，未提交、未部署（2026-11-18）。** 平台和商户后台在订单管理分组增加“退款订单”“拒付订单”，复用原 `orders.view` 和商户数据范围，观察者面板不增加入口。列表只读并链接回原订单详情；查看售后时间、退款历史和拒付费用无需财务或资金操作权限，原资金动作仍检查各自权限及 TOTP。

**分类与时间：** 部分和全额退款进入退款列表；主状态、网关拒付事实或真实拒付本金凭证（含零本金）存在时，优先归入拒付列表，转换订单不重复出现在退款列表。退款时间取最后一次成功退款，普通拒付取首次本金流水时间；退款转拒付按原退款时间展示、排序和筛选。缺少本地时间时仅回退同商户、当前网关引用、已接受事件的远端时间或接收时间，仍无依据显示未记录。旧主状态与凭证不一致时只按事实查询，不批量改写历史订单。

**费用与边界：** 拒付费用按实际费用流水展示；零费用的本金凭证也视为已记账，防止配置变化后显示成新费用。未记账金额优先取订单快照，NULL 回退原渠道，显式 0 不回退，并标明待记账。详情保留逐次退款及退款费。展示时间不会回写资金流水或改变原统计归日；没有新增迁移、权限、API 字段、插件协议、远端退款或部署步骤，沿用既有资源发现及部署流程。

**依据：** [只读查询服务](../app/Services/OrderAfterSaleService.php)、[共享列表](../app/Filament/Support/OrderAfterSaleTable.php)、[退款入口](../app/Filament/Resources/RefundOrders/RefundOrderResource.php)、[拒付入口](../app/Filament/Resources/ChargebackOrders/ChargebackOrderResource.php)、[原订单详情](../app/Filament/Resources/OrderResource/Pages/ViewOrder.php)、[展示与权限回归](../tests/Feature/OrderAfterSaleDisplayTest.php)。

## D-67 回调交易核验合并与有界重试

2026-12-11 起，已按时足额入块且仅等待确认的收件改由 [D-93](#d-93-区分报价入块期限和确认等待时间) 持续跟踪。

**状态：本次请求量优化的当前工作区实现，未提交、未部署（2026-11-18）。** 保留 D-35 的验签线索、RPC 核验及原请求最低确认数快照，收敛重复观察和无上限重试；不变更入账、权限或商户 API 协议。

**订阅：** 新 EVM／TRON 订阅查询官方 `/v4/subscription/chains` 能力表，只有网络、环境及 `ADDRESS_EVENT` 匹配且 `finality=true` 才请求 `finality=final`。能力结果按凭证指纹加锁缓存一天；失败或结构不符时短缓存一分钟，沿用普通通知与同一套本地确认策略。BTC／LTC 不发送该选项，已有订阅不批量修改。接口能力及字段依据 [Tatum 链能力](https://docs.tatum.io/reference/getsupportedalertchains)、[创建订阅](https://docs.tatum.io/reference/createsubscriptionv4)。

**核验：** 在请求互斥下固定本轮开始前已存在的同商户、同请求、同交易收件集合，共用一次链上观察并保留各份原始摘要／线索。新到的回调不被旧观察完成；后续地址补查仍重新观察规范链，不用长期缓存替代重组核查。正常调度重新读取收件状态，跳过已由同组完成的记录。

**预算与恢复：** 未确认及失败观察以 BTC 600 秒、LTC 150 秒、其他网络 60 秒起步，指数退避最多一小时，下一次不越过首次接收后 24 小时。未完成记录到 48 次或 24 小时即转 `review`／`verification_exhausted` 并停止重查；积压零次记录仍先观察一次。新地址查询若查实已确认或无收入，可以更新预算耗尽收件的核验状态，其他复核原因保持。请求保留人工复核，按既有证据和 TOTP 流程处理；不自动接受迟付、冲正或释放资金。

**依据与部署：** [订阅客户端](../app/Services/TatumSubscriptionClient.php)、[核验服务](../app/Services/CryptoReceiptVerificationService.php)、[核验命令](../app/Console/Commands/VerifyCryptoReceipts.php)、[地址查询](../app/Services/CryptoAddressCheckService.php)、[请求量及恢复回归](../tests/Feature/CryptoReceiptPollingTest.php)、[订阅契约回归](../tests/Feature/TatumSubscriptionClientTest.php)。无新表、字段、配置项或依赖；沿用 `deploy.sh` 的代码、队列和调度更新流程。真实供应商 finality 行为及并发规模仍待隔离环境验收。

## D-68 带金额付款二维码与 TRC20 地址展示

**状态：按用户最终确认的简化方案在当前工作区实现，未提交、未部署（2026-11-18）。** TRC20 保留地址、二维码与转账金额展示，撤回本轮未提交的钱包连接／确认方案。真实手机钱包扫码兼容性尚未验收。

**格式与原因：** BTC／LTC 使用 `bitcoin:`／`litecoin:` 的十进制 `amount`，ETH／ERC20 使用 [EIP-681](https://eips.ethereum.org/EIPS/eip-681) 的链 ID、最小单位整数与冻结代币合约。TRC20 使用纯收款地址二维码，用户扫码填入地址、复制页面展示的精确应付数量，在钱包内完成转账，减少钱包浏览器连接和网页确认步骤。

**边界：** 金额与 ERC20 合约只取请求快照，缺少合约快照时回退地址二维码和复制金额。TRC20 地址二维码不依赖合约或创世区块快照，公开状态不下发 TRON 钱包转账参数。非 ready 状态不返回地址、URI 或二维码。页面不连接 TRON 钱包、不构建或签署交易，到账继续走既有核验和入账服务。

2026-11-19 的付款页调整在倒计时归零时立即撤下二维码、复制和钱包入口。到期或重新报价期间，以删除线呈现旧金额及同一浏览器标签页看过的旧地址。标签页仅存放对应付款链接最后一次实际展示的报价，新地址等服务端返回 ready 才展示。失联及离开页面时隐藏付款信息。

**依据与部署：** [付款数据](../app/Services/CryptoCheckoutPresenter.php)、[页面交互](../resources/js/crypto-payment.js)、[付款页](../resources/views/payment/crypto.blade.php)、[二维码回归](../tests/Feature/CryptoCheckoutQrTest.php)、[前端展示回归](../tests/JavaScript/crypto-payment.test.mjs)。没有新增迁移、依赖、商户 API 或商城插件协议，沿用 `deploy.sh` 现有资源构建与缓存步骤；完整二维码内容作为缓存键，旧二维码缓存不需手工清除。

## D-69 仪表盘统一筛选与统计明细

**状态：当前工作区实现，未部署（2026-11-19）。** 首页用页签展示报表，默认打开“数据统计”总览，随后依次显示有权限查看的代理统计、商户统计、应用统计和支付统计。切换时保留顶部筛选，只挂载当前页签的组件。两后台共用筛选和明细组件。侧栏移除订单统计和数据报表入口，旧订单统计地址沿用 `orders.view`，供已保存的链接及手动刷新继续使用。

**筛选与范围：** 超级管理员可选择统计周期、代理、商户、应用和支付方式。代理按商户当前 `owner_id` 匹配商户级管理员。商户级管理员从名下商户筛选，普通商户从本商户的应用筛选。选项逐级收窄，提交值按当前登录账号及上级选择重新校验。支付方式选项来自可见订单日汇总，包含有历史交易的共享及软删除渠道。

**影响：** 首页交易指标和明细共用已确认的筛选条件及原日汇总口径。明细沿用 `orders.view`，商户分组限平台人员，代理分组仅超级管理员可查。代理统计按商户当前归属汇总，没有商户级管理员归属的交易归入“平台直管”。余额卡继续读取实时余额。首页读取预先聚合的数据；仅查看今天且有 `orders.view` 时，可复用日聚合器刷新当天数据，读数的商户范围不变。

**依据：** [仪表盘](../app/Filament/Pages/AdminDashboard.php)、[筛选与查询](../app/Services/DashboardService.php)、[明细表](../app/Filament/Widgets/OrderStatsBreakdownTable.php)、[页面测试](../tests/Feature/AdminDashboardTest.php)、[统计范围测试](../tests/Feature/DashboardOrderStatsAlignmentTest.php)。

## D-70 订单导出按账号类型控制支付方式列

**状态：当前工作区实现，未部署（2026-11-19，按用户要求）。** 商户在订单列表下载物流模板时，不输出支付方式列；商户级管理员和超级管理员输出支付方式的“名称”（`method_name`），不使用标识或展示名称替代。可见的软删除渠道保留名称，无法解析关联名称时留空。

**原因与影响：** 商户导出不包含内部渠道资料，平台账号仍可用名称核对订单。`LogisticsImportService::generateTemplate()` 接收明确的导出账号，重新读取其当前身份、启用状态和物流导出权限决定列；缺省不输出支付方式。订单查询继续沿用已有授权范围、筛选与分批读取。表头、说明行与金额列位置同步调整，文本单元格与数值金额格式保持原口径，商户可继续填写并上传模板；旧模板也能导入。观察者的独立导出沿用原有授权及字段，不变更商户 API 或商城插件协议。

**依据：** [订单列表导出入口](../app/Filament/Resources/OrderResource/Pages/ListOrders.php)、[模板导出与导入](../app/Services/LogisticsImportService.php)、[账号类型导出回归](../tests/Feature/Filament/OrderListFiltersTest.php)、[模板回传回归](../tests/Feature/LogisticsTemplateTest.php)。

## D-71 收款站插件同仓与本地测试包

**状态：2026-11-20 的初始导入记录；独立商品包方案已由 [D-73](#d-73-商品-api-并入收款站聚合插件) 替代。** 当时按用户指定放在 `plugins/merchant/`，保留两个独立插件，便于与 Laravel 调用方一起维护。

**来源与边界：** `sscpay-gateway-aggregator` 从原仓库 `v1.13.7`（`cc1694376d5a30dd4fb91603698a6a06a3cf4c9f`）导入；`sscpay-products-api` 从 `v2.0.0`（`b67bd067843cd9f18b11097599bc9ff72ad077f3`）导入。保留原业务代码、版本和更新器，源码保留 Composer 锁文件；各插件的生产依赖仅装到本地及测试 ZIP，不纳入主仓跟踪。旧仓库的发布工作流、现场配置、未跟踪文件和旧 ZIP 不迁入。

**影响与依据：** 这两个包是 WordPress 收款站的服务端接口，不是商户 API 客户端。不登记 `plugin.json`，不进入公开目录、更新接口或自动发布；[测试打包脚本](../plugins/merchant/build-test-zips.sh)仅在私有本地目录生成安装包。[安装与验收](../doc/wordpress/wordpress-site-setup.md#41-按站点用途安装插件)和[公开分发回归](../tests/Feature/PluginDistributionTest.php)记录本阶段边界。原站点与现有部署不变。

## D-72 商城结账客户 IP 透传

**状态：当前工作区实现，未部署（2026-11-20）。** 商城插件只读取 PHP 的 `REMOTE_ADDR`，依赖商城源站按其可信代理配置恢复客户端地址，不接受浏览器提供的任意转发头。验证单个 IPv4／IPv6 后作为可选字段随订单签名；未知时省略。

**原因与兼容：** 旧 API 的 `customer_ip` 列是调用者的连接地址，不能识别历史订单的买家。另加可空 `checkout_customer_ip` 保存商城签名上报的地址，旧值不迁移，原广告转化不改变。普通单与组合父单保留首次快照，重试不改；子单继承父单地址。收款站聚合插件使用 WooCommerce 原生订单字段；旧请求无地址时不展示 API 调用方地址。该字段不提供给第三方支付通道、商户查询／通知、公开付款页或导出。

**依据：** [商户请求](../app/Http/Requests/Api/CreateOrderRequest.php)、[统一建单](../app/Services/OrderCreationService.php)、[收款站建单](../plugins/merchant/sscpay-gateway-aggregator/src/Core/OrderManager.php)、[兼容用例](../tests/Feature/OrderCustomerIpTest.php)与[部署说明](../doc/deployment.md#商城客户-ip)。

## D-73 商品 API 并入收款站聚合插件

**聚合插件 `1.15.0` 已在本机 WordPress 验证。** 取消独立 `sscpay-products-api` 源码目录和构建目标。原商户 API、四个商城插件协议及 Laravel 商品同步请求不变。现在的网关分发由 [D-74](#d-74-网关插件随部署发布并在后台下载) 说明。

**商品兼容：** 保留 `GET /wp-json/wc/v3/products-with-variations`、兼容状态接口 `GET /wp-json/wc/v3/ninox-status` 和原响应字段。用有读取权限的 WooCommerce 密钥鉴权，要求所属用户具有 `manage_woocommerce`；继续支持 HTTPS query 和旧 Authorization 格式。缓存只按分页和商品版本区分，不使用凭证，缓存命中也附带总数和分页头。旧插件尚启用时由旧插件提供路由；停用后聚合插件接管，无须更改 Laravel 地址或重新生成商品密钥。

**回调密钥：** `1.15.0` 允许有设置权限的管理员查看、修改与保存。查看能力已由 [D-75](#d-75-网关公开更新与回调密钥只写) 撤销；已保存的值仍优先，签名算法和重试语义不变。

**依据：** [兼容商品接口](../plugins/merchant/sscpay-gateway-aggregator/src/API/Controllers/ProductCatalogController.php)、[收款站设置页](../plugins/merchant/sscpay-gateway-aggregator/src/Admin/SettingsPage.php)、[出站签名](../plugins/merchant/sscpay-gateway-aggregator/src/Core/OutboundSigner.php)、[升级步骤](../doc/wordpress/wordpress-site-setup.md#41-按站点用途安装插件)。

## D-74 网关插件随部署发布并在后台下载

网关聚合插件随 `deploy.sh` 构建并由 `plugins:sync` 发布，复用现有版本 ZIP、发布清单和稳定版入口。构建前安装锁定的 Composer 运行依赖，网关使用自身的 WordPress 插件版本。商户 API 指纹与公开插件目录继续使用四个商城插件的清单。本决策替代 D-71 中当时仅生成本地测试 ZIP 的分发范围。

平台和商户面板的支付方式创建、编辑页各使用本面板的下载地址。下载经过面板登录和 `payment_methods.manage` 权限校验，从私有存储流式返回已发布的稳定版，并附带 SHA-256 校验值。见[部署说明](../doc/deployment.md#网关插件的后台下载)和[下载回归](../tests/Feature/Filament/GatewayPluginDownloadTest.php)。

## D-75 网关公开更新与回调密钥只写

**状态：`1.15.2` 的历史方案。** [D-81](#d-81-付款侧网关使用单一公开包) 于 `1.17.0` 替代独立初始化包，保留 HTTPS 更新和回调密钥只写。自 `1.15.2` 起网关安装包和更新元数据允许匿名 HTTPS 下载，默认域名可在 WordPress 设置中修改。只公开不含共享凭证的新版本，保留 D-74 的私有存储及后台下载，商城目录与协议校验不变。默认更新源拒绝重定向和跨源 ZIP。

**密钥与日志：** 付款回调使用共享密钥验签，不能与可匿名下载的程序一起分发。受信任站点用私有初始化包写入默认值；后台只可替换，不回显，自定义值优先。旧收款站须在升级前用该初始化包封存旧版网关凭证解密密钥；公开包不含该密钥。日志清空须后台权限、nonce 和确认，只删除本站支付日志且不重置 ID；未同步日志会永久丢失。

**依据：** [更新客户端](../plugins/merchant/sscpay-gateway-aggregator/src/Core/UpdateChecker.php)、[发布接口](../app/Http/Controllers/PluginDownloadController.php)、[部署说明](../doc/deployment.md#网关插件的后台下载)。

## D-76 拒付预警按服务商驱动接入

**状态：已实现 WeTech 首期，待真实接口联调。**

WeTech 是预警服务商，Ethoca 和 RDR 是服务类型。统一的公网入口通过驱动读取待验签账号标识，驱动负责验签和回执。不同驱动可以从请求头或原始报文读取凭证，并分别实现补查或反馈能力。匹配、历史绑定、租户权限、后台和审计由公共模块处理。

同一个收单账号可关联多个本地支付方式。支付方式复制只复制本地渠道，服务商绑定由有权管理员显式选择。验签账户确定允许匹配的交易范围，订单实际商户确定预警查看和处理权限。相同商户单号、相同金额或相同 MID 都不足以自动确定订单。

WeTech 预警和 Ethoca 处理反馈独立保存。已退款反馈需要支付机构的退款凭证号并由后台显式提交，反馈成功不代表本站已记账。RDR 收费级别变更只维护外部案件资料。自动退款、预警费入账和 RDR 自主决策需要独立的资金执行和验证方案。

代码依据：[驱动接口](../app/Services/ChargebackAlerts/ChargebackAlertDriver.php)、[Webhook 收件](../app/Services/ChargebackAlerts/ChargebackAlertInbox.php)、[订单匹配](../app/Services/ChargebackAlerts/ChargebackAlertMatcher.php)、[后台绑定](../app/Filament/Resources/ChargebackProviderAccounts/Pages/EditChargebackProviderAccount.php)。

## D-77 拒付预警按产品启停、按账号验签

**状态：当前工作区，未部署。** 在 D-76 的驱动之上，管理员分别管理 WeTech · Ethoca 和 WeTech · RDR。服务开关和支付方式绑定可以不同；同一 Secret ID 的签名身份、密钥、环境和 webhook 只配置一次。服务停用不解除渠道绑定，不删除历史预警，也不代表向 WeTech 注销产品。继续使用现有账号和服务代码，无需重建账号或回填历史数据。

代码依据：[账号配置服务](../app/Services/ChargebackAlerts/ChargebackAccountConfiguration.php)、[预警服务管理](../app/Filament/Resources/ChargebackProviderAccounts/Pages/EditChargebackProviderAccount.php)。


## D-78 逐笔退款按实际入账封顶

**状态：已实现，待部署。** 替代 D-07、D-29 中仅凭网关退款状态扣完剩余本金的处理，更新 D-63 中部分退款转拒付的剩余本金口径。

按渠道成功退款号、原币及实际金额入账，回调、查单、重试共用同一凭证。累计原币退款折算后的本次增量用于扣本金，整笔订单最多扣至实际净收入。每个成功退款号另收一次订单约定的退款手续费，剩余可扣本金为零时仍记该笔费。无可核对的入账流水或既有退款无法对应时转人工。历史欠缺渠道退款号的退款单可在核验凭据后关联，保留原账并登记操作人。

代码依据见 [GatewayRefundService](../app/Services/GatewayRefundService.php)、[BalanceService](../app/Services/BalanceService.php) 和[回调契约](../doc/wordpress/s-system-payment-status-notify.md#逐笔退款通知)。

## D-79 ETH 报价与显示使用 8 位小数

**状态：当前工作区，未部署。** 账本、`decimals` 和链上核验继续使用 18 位 wei，已有付款请求不改写。新的 ETH 报价先按 [D-33](#d-33-新版区块链基础分阶段接入与精确账务) 向上取整到 1 wei，再向上取整到 8 位 ETH（步长 10^10 wei）。手续费按取整后的应付数量计算。取整规则名仍是 `due_ceil_fee_total_ceil_v1`；步长写在报价快照的 `payment_decimals`。没有该字段的旧报价按 1 wei 重算，避免结算对不上。

收款页、订单、账务和统计对能被该步长整除的数量显示 8 位，例如 `1.00000000`。不能整除的数量（旧报价、1 wei 到账）仍显示全部 18 位，避免把差额显示成 `0.00000000`。付款页进度条按这两段显示各自的小数位数对齐后再计算，差 1 wei 不会显示为已收齐。BTC、LTC、USDT 的应付步长等于链上位数，显示不变。EIP-681 仍传 wei 整数。

代码依据：[报价](../app/Services/CryptoQuoteService.php)、[应付位数](../app/Support/CryptoAssetRegistry.php)、[显示](../app/Support/CryptoAmount.php)。

## D-80 已删除的地址订阅按 403 释放

**状态：当前工作区，未部署。** 按订阅编号查询和取消都带上 `type=mainnet` 或 `type=testnet`。Tatum 对已经不存在的订阅返回 HTTP 403，不是 404：主网范围是 `subscription.not.exists`，测试网曾经是 `subscription.subscription.not.match`，正文都以 `No such subscription` 开头。这两种响应和 404 一样视为订阅已不存在，本地监控可以进入退订。额度用尽等其他 403 仍视为失败，不释放本地监控。

代码依据：[订阅客户端](../app/Services/TatumSubscriptionClient.php)。

## D-81 付款侧网关使用单一公开包

**当前工作区，未部署。** `1.17.0` 起，所有环境安装和更新同一份公开 ZIP。为使软件分发独立于平台回调密钥，运维单独向网关管理员提供该环境的密钥，后者在设置页输入，插件加密保存。旧站已保存的自定义值及默认值继续生效。平台停止生成含密钥的初始化包，替代 [D-75](#d-75-网关公开更新与回调密钥只写) 的双包流程。

WordPress 继续从匿名 HTTPS 更新源取得清单和同源版本包。允许自动更新的新装单站首次由具备更新权限的管理员激活时默认开启。已有安装尊重原更新选择，多站点由网络管理员控制。低于 `1.15.2` 的未迁移网关在旧代码仍加载时运行公开 ZIP 附带的 WP-CLI 脚本，先封存本站可用的旧密钥，再覆盖安装。

实现见[更新器](../plugins/merchant/sscpay-gateway-aggregator/src/Core/UpdateChecker.php)、[出站签名](../plugins/merchant/sscpay-gateway-aggregator/src/Core/OutboundSigner.php)、[公开分发回归](../tests/Feature/PluginDistributionTest.php)及[部署步骤](../doc/deployment.md#网关插件的后台下载)。

## D-82 PayPal 和 Stripe 的原文与付款人快照独立归档

**当前工作区，未部署。** 为保留交易发生时可取得的付款人资料，付款站按每次渠道投递保留原文，首次确认收款后异步补查。平台按来源记录快照和字段路径，分别保存付款账户、联系、账单和收货资料，以便解释不同来源的取值。首期只采集和存储。

付款站先加密暂存，平台通过已注册的 HTTPS 连接认证领取，原文持久化后才确认清理。渠道重投产生新的原文收件，平台重领同一投递只存一份。付款状态、商户通知和记账继续使用既有入口。实现见[付款站收件](../plugins/merchant/sscpay-gateway-aggregator/src/Core/PaymentEvidence.php)、[补查工作器](../plugins/merchant/sscpay-gateway-aggregator/src/Core/PaymentEvidenceLookup.php)和[平台接收协议](../doc/wordpress/s-system-payment-status-notify.md#付款用户资料归档)。

## D-83 订单付款人资料按渠道归属授权

**当前工作区，未部署。** 付款人账户、邮箱、地址和渠道原文使用相同的可见范围。用户须能查看当前订单，并且是系统超级管理员或实际支付渠道的归属方。商户自有渠道按 `payment_methods.merchant_id` 匹配登录账号所属商户，系统渠道按 `payment_methods.owner_id` 匹配归属管理员本人。共享渠道使用权、上级管理员代管商户的权限和观察者的渠道分配均不授予付款资料读取权。

查看原文时，按当前订单、商户、渠道和已核实的 webhook 收件重新授权并读取正文。付款人资料保留各渠道字段的角色和来源，组合付款按实际付款子单查看。实现见[订单详情](../app/Filament/Resources/OrderResource/Pages/ViewOrder.php)和[付款人资料读取服务](../app/Services/OrderPayerDetails.php)。

## D-84 普通支付组按最低成交负载选取渠道

**当前工作区，未部署（2026-11-30）。** 按用户要求，普通新单在本单可用且通过风控的渠道中始终选最低负载。该选择替代 [D-20](#d-20-前三候选随机路由与同请求网关故障切换) 的前三候选随机规则，让支付组的排序直接决定首选渠道。

负载为该渠道在系统时区当天跨商户的已成交金额除以组内权重。比值相同按权重降序，再按支付方式 ID 升序。候选资格相同且排名未变时，连续新单会落在同一渠道。当时未付款的预占参与额度校验，此口径已由 [D-85](#d-85-渠道累计额度和笔数仅统计已成交订单) 替代。支付组后台展示当前排名，实际下单还须按订单金额核对限额及手续费。[路由实现](../app/Services/PaymentService.php)、[额度检查](../app/Services/PaymentCapacityService.php)、[路由回归](../tests/Feature/PaymentRoutingTest.php)。

组合付款沿用已有渠道的条件及按单笔上限拆付的抽选见 [D-45](#d-45-组合付款优先沿用已选支付渠道)。已建订单补单时沿用原渠道的行为见 [D-24](#d-24-网关建单失败立即返回与原渠道重试)。

## D-85 渠道累计额度和笔数仅统计已成交订单

**当前工作区，未部署（2026-12-02）。** 按用户要求，渠道的日/月累计金额及当日笔数只统计实际成交，待付款订单不占额度或笔数。普通单、链上订单和组合子单均按此规则处理，建单时仍校验单笔金额，并在渠道行锁内复查成交数据。

已成交金额和笔数按渠道 ID 跨商户累计，系统时区的日/月窗口按首次支付时间划分，退款或拒付后的订单仍计入原成交窗口。多笔订单可以基于相同的剩余额度取得付款链接，随后都付款时，实际成交额或笔数可能超过建单时的累计上限。每个组合父单仍通过当前子单指针保证同一时间只有一笔可付。[额度计算](../app/Services/PaymentCapacityService.php)、[组合付款](../app/Services/CombinedOrderService.php)、[额度回归](../tests/Feature/CombinedPaymentRoutingTest.php)。

## D-86 超级管理员可转交系统级支付方式

**用户已确认，当前工作区实现（2026-12-07）。** 为交接渠道维护职责，启用的超级管理员可将系统级支付方式转交给已启用的平台管理员，包括其他超级管理员。转交作为独立操作，只写入新的管理员归属。此项取代 [D-32](#d-32-支付方式管理员边界与点选授权) 中移除转交入口的约定。

所有已授权商户都须符合接管后的分配规则，包括已停用和软删除的商户。已有所属管理员的商户须与新管理员匹配，平台直管商户的渠道只可转交给超级管理员。任一商户冲突，整次转交中止并列出冲突商户。转交成功后，历史法币订单的付款人资料仍按当前订单查看权和渠道归属鉴权。见 [D-83](#d-83-订单付款人资料按渠道归属授权)、[归属服务](../app/Services/PaymentMethodOwnershipService.php)和[转交回归](../tests/Feature/Filament/PaymentMethodOwnershipTest.php)。

## D-87 首次打开付款页时准备链上地址和报价

用户已确认，2026-12-08 在当前工作区实现。为避免未访问的订单消耗 Tatum credits，统一建单只冻结服务费并返回本地付款链接。顾客打开页面后，页面自动发出带 CSRF 校验的 `open` 请求。服务端在订单锁内安排首次准备，有效期从实际生成报价时起算。商户可以立即把 `payment_url` 给顾客，单独查单或预览链接不会启动准备。

已有地址、报价和订阅沿用原进度，迟到款按第 3、7 天的整单计划补查。详见[付款准备服务](../app/Services/CryptoCheckoutService.php)、[旧待办迁移](../database/migrations/2026_12_08_101500_defer_unopened_crypto_checkouts_until_first_visit.php)及[首次打开回归](../tests/Feature/CryptoOrderCreationTest.php)。

## D-88 新 BTC 地址先订阅再按派生高度补查

2026-12-08 在当前工作区实现。首次开页或显式重新报价产生的新 BTC 地址，在预留索引时冻结链头高度和哈希。订阅身份核实后只做一次完整地址补查，起点包含派生高度。交接窗口内的来款进入原核验流程，发布地址前再次确认订阅健康。已有地址恢复订阅前仍补查原空档，新报价仍需核对旧地址。

履行一次交接比订阅前后各查一次少读一页 BTC 历史和六次标准 RPC。报价或订阅重试使用冻结的起点。出现重组时扩大历史范围，派生高度以下的来款保留证据并进入人工复核。退订后第 3、7 天仍按整单补查。[派生预留](../app/Services/CryptoAddressAllocationService.php) · [付款准备](../app/Services/CryptoCheckoutService.php) · [地址补查](../app/Services/CryptoHistoryScanService.php)

2026-12-09 起，[D-91](#d-91-五类链上收款共用一次订阅交接补查) 将这条新地址规则扩展到其他四类收款方式。

## D-89 每单链上付款准备最多重试三次

2026-12-09 按用户要求限制同一订单在准备持续失败时对提供商的重复请求。首次失败后最多重试 3 次，新旧订单均适用。等待下一次调度、补查分页和等待链上确认均不消耗次数。成功推进、重新打开付款页和重新报价都沿用已有计数。

尚未发布的当前报价由付款准备任务负责首次激活订阅。累计第 4 次失败后，该单停止准备和重新报价。独立维护任务会核对该报价先前的订阅创建结果，远端已有匹配订阅时接管，查实不存在时转为冷地址并安排补查。已发布地址的监听、历史补查及到账核验继续处理。[付款准备服务](../app/Services/CryptoCheckoutService.php) · [订阅维护](../app/Services/CryptoAddressMonitorService.php) · [旧订单计数回填](../database/migrations/2026_12_09_165930_add_preparation_failures_to_crypto_checkouts_table.php)

## D-90 服务器本地派生链上收款地址

2026-12-09 按用户要求，BTC、LTC、ETH、USDT ERC20 与 USDT TRC20 全部使用服务端 BIP32 公钥派生，覆盖主网和已支持的测试网。原 Tatum v3 派生接口在 Free 套餐返回 HTTP 403，导致已预留的索引无法生成地址。本地派生使用现有 PHP 依赖和 OpenSSL，扩展公钥仅在服务端处理。

分配服务从配置快照读取接收分支的公钥，先核对钱包导出的子索引 0 和 1。BTC 按第一个恢复地址选用原生隔离见证 P2WPKH 或传统 P2PKH，LTC 使用 P2PKH。以太坊地址使用 EIP-55 大小写校验，TRON 地址以 `0x41` 为版本字节并使用 Base58Check。ERC20、TRC20 分别使用所属网络的地址。

原有 `tatum-v3-*-v1` 标识、网络和源指纹继续标识原分支。订单从索引 2 开始，旧预留继续使用原索引，已有地址继续绑定原订单。两个恢复地址任一核对失败即停止本次分配。行情、订阅、历史查询和到账核验继续使用 Tatum。[本地派生](../app/Services/CryptoAddressDerivationService.php) · [地址分配](../app/Services/CryptoAddressAllocationService.php)

## D-91 五类链上收款共用一次订阅交接补查

2026-12-09 在当前工作区实现，扩展 [D-88](#d-88-新-btc-地址先订阅再按派生高度补查)。新分配的地址在派生前记录链头，创建并核实订阅后，按地址补查派生区块至新的链头，再核对结束区块和订阅健康。发现来款先行核验，完整覆盖且没有冲突才显示二维码。ETH 同时查询普通转账与内部转账。TRC20 使用派生时刻及结束区块的毫秒边界。若链重组导致已记录的哈希失效，带派生锚的地址扩大补查范围，之后继续覆盖该范围。[付款准备](../app/Services/CryptoCheckoutService.php) · [历史补查](../app/Services/CryptoHistoryScanService.php)

HMAC 按实际 API Key 同步。共享缓存记录同步成功的密钥版本摘要，最多复用 24 小时。新监控持久化首次创建标记，发送请求前消耗标记。请求结果不确定、进程中断或升级遗留的监控，按原回调地址和订阅身份核对远端。旧地址恢复和重新报价先补查原地址。首次退订后第 3、7 天的全单补查继续覆盖先前的区块，以发现延迟进入索引的转账。[订阅处理](../app/Services/CryptoAddressMonitorService.php) · [补查调度](../app/Services/CryptoAddressCheckService.php)

## D-92 法币渠道支持全额交易手续费

2026-12-10 按业务要求，法币渠道及其商户独立配置的交易费率上限为 100%。固定手续费为 0 时，顾客支付订单应付金额，百分比手续费等于折算后的 USD 成交额，付款成功后记录金额为 0.00 USD 的商户收入流水。有正固定费时，总手续费超过成交额，该渠道无法承接该单。[下单费用快照](../app/Services/OrderFinancialService.php) · [付款入账](../app/Services/BalanceService.php)

区块链渠道的费率上限仍为 99.9999%，链上报价要求扣费后有正数净额。商户通用默认费率会复制到新分配的两类渠道，因此也保留 99.9999% 上限。[支付方式](../app/Models/PaymentMethod.php) · [独立配置](../app/Services/MerchantPaymentSettingsService.php) · [链上报价](../app/Services/CryptoQuoteService.php)

## D-93 区分报价入块期限和确认等待时间

2026-12-11 在当前工作区实现。报价期限限制链上入块时间。按时足额进入规范链的交易在「核验中」持续等待冻结的确认数，即使超过 24 小时也可自动入账。调度按网络共用链头，到达目标后重新核对交易和最终性。没有付款证据的回调和持续故障沿用有界重试。[收件核验](../app/Services/CryptoReceiptVerificationService.php) · [调度](../app/Console/Commands/VerifyCryptoReceipts.php)

确认少付或超额、超期入块、同单不同报价地址收到款，以及规范链变化导致的证据冲突进入「待审核」。未决收件先核实再判断是否少付。人工处理复用整单证据快照、平台权限、TOTP 和账本审计。入账后的新冲突保留原付款时间与收入凭证，人工按实际差额处理。两种未入账状态对商户查询均映射为 `pending`。[结算](../app/Services/CryptoSettlementService.php) · [人工账务处理](../app/Services/CryptoBalanceService.php) · [商户查询](../app/Services/OrderApiPayload.php)

## D-94 链上异常款人工确认后的订单状态

2026-12-14 在当前工作区实现。平台接受已核验的异常来款后，商户需要在订单列表看到下一步履约阶段。首次人工确认以确认时的商户结算模式为准：支付起算进入「待结算」，发货起算进入「待发货」，后续录入物流可进入「已发货」。加密资产净额在确认时入账，财务凭证、手续费和余额仍由加密账本记录。已入账订单后续出现证据变化时保留原履约状态，由平台复核并按差额纠正账务。[人工确认](../app/Services/CryptoBalanceService.php) · [履约状态](../app/Services/OrderLifecycleService.php)

## D-95 商户角色可确认本商户的链上待审核订单

2026-12-14 在当前工作区实现，扩展 D-41 和 D-94 的首次确认权限。商户可自行决定是否接受实际来款并按该金额履约。平台按角色显式授予 `crypto_payments.confirm`。具备 `orders.view` 的商户账号可在本商户待审核订单详情使用该权限，提交时核验本人动态验证码，并在事务中复核权限、归属、订单状态及链上证据。首次确认生成一份收入凭证，并沿用 D-94 的结算模式。平台继续负责已入账订单的账务纠正。[角色模板](../app/Services/MerchantRoleProvisioningService.php) · [授权](../app/Support/CryptoFinanceAccess.php) · [入账](../app/Services/CryptoBalanceService.php)

## D-96 未发货提醒排除支付后起算的订单

2026-12-14 按业务要求在当前工作区实现。支付后起算的订单无需上传物流单。[每日 Telegram 汇总](../app/Console/Commands/NotifyUnshippedOverdueCommand.php)在按商户计数前排除 `orders.settlement_mode = immediate` 的订单，包括待结算和已完成订单。链上人工确认按 [D-94](#d-94-链上异常款人工确认后的订单状态) 保存履约阶段，`payment_type = crypto` 且 `normal_status = pending_settlement` 的订单也排除。

没有上述标记的订单不按商户当前配置推断结算模式，避免商户后来调整配置影响历史订单。物流导入、手工发货与结算流程不变。[回归测试](../tests/Feature/TelegramNotificationScheduleTest.php)

## D-97 未发货提醒排除已删除订单并核对组合付款进度

2026-12-14 在当前工作区实现，补充 D-96。已删除的订单无需催发货，组合付款未付清时商户还不能录入物流。[每日提醒](../app/Console/Commands/NotifyUnshippedOverdueCommand.php)保留订单软删除过滤，复用 [Order::withCompletedCombinedPayment()](../app/Models/Order.php) 核对同一商户的组合父单仍有效且状态为 `paid`。父单付清后，按各子单原付款时间判断是否超期，与[物流录入](../app/Services/OrderShippingService.php)的父单要求一致。

## D-98 首次人工确认收款时查询链上交易

2026-12-15 在当前工作区实现，补充 D-95。为避免商户在输入验证码后才发现补查过期，[确认收款](../app/Filament/Resources/CryptoPaymentReviewResource.php)在打开时按原订单查看权限发起[地址查询](../app/Services/CryptoAddressCheckService.php)，复用进行中及最近一分钟的手动查询。仅有异常款处理权限、没有订单查看权限的平台账号沿用原复核入口。已入账纠正不自动发起查询。

查询完成后冻结本次预览的查询编号和证据指纹。商户可接受非零、已确认的少付款，按链上实际到账计算费用和净入账，订单继续按 D-94 履约。[入账服务](../app/Services/CryptoBalanceService.php)在商户和订单锁内核对本次查询已完成且未被新查询替代，并复查全部地址的证据。查询完成本身不会接受少付或触发异常款入账。

## D-99 商户财务直接确认组合尾款

2026-12-15 已采用。客户改用其他方式补齐尾款后，具备独立权限的本商户财务人员可凭本人动态验证码直接确认，无需平台逐笔审批。确认全额剩余金额，收款凭证可选。保留原失败记录与原始网关事件。原先要求核实原会话不可再付款的条件已由 [D-100](#d-100-确认组合尾款时只关闭本地待付款子单) 替代。收银台和后台共用付款锁，旧支付回调不再推进同一父单。

为使商城的实付子单合计与父单进度一致，另记一笔明确标记来源的收款子单。商户自行收款和关联其他实付法币订单不新增余额。平台代收先确认履约，可信对账匹配后才按净额入账。原网关迟到款保留为异常，关联付款发生退款或争议时父单进入核对。见[确认服务](../app/Services/CombinedReceiptService.php)、[付款事实](../app/Services/OrderPaymentStatusService.php)、[对账](../app/Services/CombinedReceiptReconciliationService.php)和[回归](../tests/Feature/CombinedReceiptTest.php)。

## D-100 确认组合尾款时只关闭本地待付款子单

2026-12-15 在当前工作区实现。客户通过其他方式付清后，商户财务无需等原付款链接过期。三种收款来源都通过[现有查单接口](../app/Services/OrderPaymentStatusService.php)核实原付款，已付按原渠道处理，结果不明则停止。确认未付后，[确认服务](../app/Services/CombinedReceiptService.php)在同一事务内取消本地待付款子单、清除旧链接并登记收款。确认失败时本地关单一并回滚。

不要求付款站提供 `receipt_check_safe`，也不请求远程关单。付款站可能返回缓存状态，客户保存的外部链接也可能仍可付款。[确认弹窗](../app/Filament/Resources/CombinedOrders/Pages/ViewCombinedOrder.php)提醒旧链接风险。原渠道迟到款按 D-99 记录异常，财务须核对实际收款。见[尾款回归](../tests/Feature/CombinedReceiptTest.php)。

## D-101 PayPal JS 和 REST 强制即时付款

2026-12-17 在当前工作区实现。为避免电子支票清算期间订单长期待付，付款站网关 `1.20.0` 在[共用建单入口](../plugins/merchant/sscpay-gateway-aggregator/src/Gateways/PayPalRestClient.php)按 [PayPal Orders v2](https://developer.paypal.com/api/orders/v2/definitions/order_request) 设置 `payment_source.paypal.experience_context.payment_method_preference` 为 `IMMEDIATE_PAYMENT_REQUIRED`。两种渠道新建 PayPal 订单时均生效，包括会话轮换。渠道拒绝时不放宽限制重试。

已创建的 PayPal 订单保留原付款条件，不为切换策略重建在途订单。仍以成功扣款通知或主动查单确认实收，`PENDING` 不触发入账。见[升级说明](../plugins/merchant/sscpay-gateway-aggregator/UPGRADE.md)和[建单回归](../plugins/merchant/sscpay-gateway-aggregator/tests/gateway-session-state.php)。

## D-102 钱包首版离线恢复与地址核对

首版的锁定会撤销整个会话。1.1.0 工作区改为单独锁定操作界面，备份恢复规则保留，见 [D-138](#d-138-钱包界面锁定与后台签名授权分离)。

2026-12-18 在当前工作区实现。按用户授权将第一阶段放在独立的 [wallet](../wallet/) 工程，隔离服务端依赖。正式、测试环境各有五个固定分支，按 [D-90](#d-90-服务器本地派生链上收款地址) 的公钥身份核对地址。分支路径和脚本属于恢复格式，后续修改需升级格式并保留旧版恢复能力。

为了避免钱包秘密随服务器部署或令牌同步传播，第一阶段只在本地操作。[加密文件](../wallet/src/core/backup.ts)采用 Argon2id 和 AES-256-GCM，版本 1 固定 64 MiB、3 轮、并行度 4。优先使用 Node 原生实现，仅在运行时缺少支持时使用同参数的兼容实现。密码按原始字符处理，BIP39 附加口令另行保存。通过临时文件与硬链接发布新备份，拒绝覆盖或向不支持硬链接的文件系统写入。Windows 目录访问控制需由使用者保障。

解密后[重算分支](../wallet/src/core/wallet.ts)并核对备份元数据，核对界面仅接收显示所需的公开字段。助记词展示与录入会经过本地沙箱渲染进程，锁定会撤销会话，无法保证 JavaScript 内存中的历史字符串已物理擦除。首次发布前仍需独立设备恢复验证及安全复核。见[跨端测试](../wallet/test/hd.test.ts)和[桌面回归](../wallet/test/desktop.e2e.ts)。

## D-103 钱包公开配置与渠道绑定

主网准入及跨保管方复用规则已由 [D-115](#d-115-逐资产主网准入与原保管方隔离) 更新。

2026-12-18 在当前工作区实现。钱包与收款后台通过[公开配置包](sscpay-wallet-development-plan.md#42-配置包约定)交换接收分支公钥、公开来源资料和两个核对地址，避免逐项抄录。钱包仅输出白名单字段。浏览器在读取文件后先确认格式和公钥指纹，服务端再逐项重算地址并匹配模板、合约和环境。文件不能指定商户、费率、权限或资金去向。通过校验只能说明地址和公钥相符，操作者仍需在独立设备核对来源并验证恢复。

[导入服务](../app/Services/CryptoWalletImportService.php)要求渠道管理权限、独立导入权限和一次性动态验证码。归属、模板、环境和来源共同决定[唯一绑定](database.md#钱包配置导入)。重复导入返回原渠道，保留已调整的业务设置。新渠道停用且无商户分配。为防止原钱包继续收取新归属订单的资金，[支付方式](../app/Models/PaymentMethod.php)禁止直接更换已绑定渠道的归属、模板或配置。新来源另建渠道，旧绑定保留。复制仅沿用可见渠道设置，不复制绑定。此阶段不授予地址同步或资金操作权限。见[后台回归](../tests/Feature/Filament/CryptoWalletImportTest.php)。

## D-104 钱包只读授权按原始归属和订单商户隔离

2026-12-18 在当前工作区实现。系统渠道可共享，一张订单的商户、导入操作人和控制私钥的人可能不同。[授权服务](../app/Services/CryptoWalletAccessService.php)沿用 [D-103](#d-103-钱包公开配置与渠道绑定) 的归属。商户自有渠道限该商户的获权用户。代理和超管的系统渠道限绑定管理员本人，一次只授权一个实际订单商户。超管可紧急撤销其他渠道设备。分配记录、权限或身份变化会触发重新核验，解除分配后原保管方可为尚有历史地址的活跃商户单独重新配对。地址归属不随业务交接重写。

[只读接口](../routes/wallet.php)使用独立设备签名、短期配对码、限期令牌和单范围游标。[地址服务](../app/Services/CryptoWalletAddressService.php)交叉核对配置和原报价，按最新核准证据区分各地址来款。[本地工具](../wallet/src/core/sync.ts)复派地址，按来源和商户分开缓存及核查余额。历史地址每轮分批扫描，保留版本以支持断点续传。大规模上线前必须验证扫描、锁等待和存储成本。

各保管方应分别持有钱包和备份。授权无法隔离复用同一助记词的链上支配权。后续目标必须由原保管方在本地独立核准，共享渠道仍按订单商户对账。商户应结算净额和实际链上资金调拨分开处理。第三阶段只读，第四阶段的手动归集见 [D-106](#d-106-btc-和-ltc-手动归集按保管方和订单商户隔离)。详见[授权边界](sscpay-wallet-development-plan.md#43-授权边界)。

## D-105 已入账订单收到新交易通知时独立核验

2026-12-18 在当前工作区实现。[回调收件](../app/Services/CryptoReceiptVerificationService.php)可能先于补费或转出交易回执到达。新哈希待查时限次重试，暂缓取款。原入账交易失去证明仍进入复核。[人工核准证据](../app/Services/CryptoPaymentEvidenceService.php)保留原快照和哈希算法，兼容比较只排除新增且已查明确无对应来款事件的收件，未决收件不能解除取款限制。真实追加、旧事件变化、重组或持续不明仍需复核。见[收件回归](../tests/Feature/CryptoReceiptPollingTest.php)与[人工复核回归](../tests/Feature/CryptoPaymentReconciliationTest.php)。

## D-106 BTC 和 LTC 手动归集按保管方和订单商户隔离

2026-12-18 在当前工作区实现，仅开放测试网手动操作。同一共享渠道可能有多家商户的来款，平台结算净额和链上可转出额不同。沿用 [D-104](#d-104-钱包只读授权按原始归属和订单商户隔离) 的原始保管责任。[后台](../app/Services/CryptoWalletSweepCheckService.php)只读核查授权和入账区块证据，拒绝保管方不唯一的来源或命中订单、预留地址的目标摘要。商户自有渠道由商户保管。系统渠道由原绑定的代理或超管本人保管，每次只处理一个实际订单商户。归集结果保存在设备上，不改商户余额和结算记录。

[桌面端](../wallet/src/core/manual-sweeps.ts)逐笔核对未花费输出与原区块，按本地确认的单一目标全额转出，费用由同批输入承担。签名与验签分开执行，先加密保存交易并[锁住输入](../wallet/src/core/sweep-journal.ts)，再广播。锁定钱包或凭证失效时停止新操作，保留历史。结果不明时查原交易，只允许重新确认并重播同一签名原文。确认后仍保存占用以免重复处理。每个钱包限一个保管方、一个活跃签名设备。不同保管方各用独立助记词和总钱包。平台权限不能阻止持有私钥的人使用其他工具转账。放行条件见[验收与发布](sscpay-wallet-development-plan.md#12-验收与发布)。

## D-107 Sepolia 归集分步授权与补费隔离

默认单次补费保留。新增的二次补差授权和费率复核见 [D-134](#d-134-代币归集的资源委托和补费限额)。

2026-12-19 在当前工作区实现。沿用 [D-106](#d-106-btc-和-ltc-手动归集按保管方和订单商户隔离) 的原保管方和实际订单商户边界。ETH 与 USDT 的同一接收地址不可混用，USDT 转出还可能需要补入另一种资产。为此新增独立的 [Sepolia 凭证核查权限](../app/Support/Permissions.php)，不扩大已有 BTC 和 LTC 授权。原有五个分支、钱包 ID 和加密备份格式保持兼容。手续费账户按 `m/44'/60'/4'/0/0` 从同一测试钱包恢复，独立于收款分支。持有同一助记词及附加口令的人可控制这些账户，各保管方必须使用独立钱包。

[归集流程](../wallet/src/core/evm-sweeps.ts)将单个订单地址的补费、转出及余费回收分开签名与确认，首次预览固定总钱包及费用预算。手续费账户仅能向当前核验通过的 USDT 来源补一次缺口，按实际订单商户记录支出。每步核实上一笔规范链回执和余额变化，转出只允许指定合约的 `transfer`。余费仅在初始无 ETH、余额可逐笔解释、回收经济合理时转回原手续费账户。执行失败保留实际费用，禁止重复补费。发送地址及 nonce 在[本地记录](database.md#钱包手动归集记录)中跨商户互斥。当前未开放交易加价替换，未决交易需核对原哈希。只验证测试钱包，主网转出继续关闭。

## D-108 Shasta 归集按保管方核算资源和补款

新任务的激活、带宽及资源不足处理方式见 [D-134](#d-134-代币归集的资源委托和补费限额)。原任务沿用原设置。

2026-12-19 在当前工作区实现。沿用 [D-107](#d-107-sepolia-归集分步授权与补费隔离) 的原保管方与实际订单商户边界。TRON 的激活、能量委托、TRX 转账及 USDT 转出会分别消耗资源，交易过期也不能仅凭节点暂时查无记录推断未执行。

- [平台核查](../app/Services/CryptoWalletSweepCheckService.php)新增独立权限，核对 Shasta 创世块、合约、订单及回执内日志，拒绝复用其他渠道的来源或已知收款与预留地址。钱包同时核对总钱包和手续费账户。系统渠道的不同订单商户分别配对，保管方在自己的设备逐笔确认。商户结算及余额不随链上归集改变。
- [资源策略](../wallet/src/core/tron-policy.ts)先使用已有资源，再按上限委托自有能量，最后只补一次 TRX 差额。补款包含激活转入，委托预留撤回费用。只撤回本任务已确认的委托，仅回收能归属于本次补入的余额。以实际回执计费，超预算、混入资金、权限或凭证变化时暂停。
- [归集记录](../wallet/src/core/tron-journal.ts)固定步骤顺序和交易 ID。每笔签名先加密落盘，发送方有未决交易时阻止再次出款。重播只使用原文。[核对固化链](../wallet/src/core/tron-node.ts)跨过有效期且查明未执行后，才允许重新预览过期步骤。限单设备、Shasta 专用测试代币，尚无外部租赁或无人值守授权。

## D-109 限时自动归集由钱包保管方逐来源开启

> 1.1.1 工作区暂停逐来源自动归集。见 [D-142](#d-142-钱包暂停自动归集与远程显示)。

平台主网归集设备的新运行方式见 [D-124](#d-124-平台归集设备永久配对和本机持续运行)。下文的锁屏指操作系统锁屏。钱包界面锁定不延长或中止原定时限，见 [D-138](#d-138-钱包界面锁定与后台签名授权分离)。

2026-12-19 在当前工作区实现。共享支付方式的使用权、服务器管理权和本地资金保管权不同。自动归集会在没有逐笔弹窗的情况下执行链上操作，因此将授权入口和签名权保留在本地测试钱包。服务器无法开启开关或指定总钱包。

- 默认关闭。[策略版本](../wallet/src/core/auto-policy.ts)绑定站点、保管方、原渠道、订单商户、网络、资产、接收分支、合约、目标、节点与限额。先核验同范围、同目标的成功手动归集，再试运行、重新验证备份和系统弹窗确认。自动签名限时，关闭、到期、锁屏、休眠和重启后不得自行续期。
- [自动凭证](../app/Services/CryptoWalletSweepCheckService.php)沿用按网络隔离的原有权限，并排除人工核销、非准确入账、迟到、冲突和待核查的来款。自动路径只认可新的签名查询，不允许降级。通知和账务沿用原入口。资金归集不会替代平台的商户取款或退款。
- [独立签名进程](../wallet/src/core/auto-grant.ts)使用临时随机密钥和 AES-256-GCM 将本次策略与获准分支绑定。主进程仅在授权期间保留加密授权和解封密钥，签名进程重新校验授权与交易。接收私钥和手续费私钥均不传给渲染进程。内存隔离不能替代对设备和操作系统的保护。
- [执行器](../wallet/src/core/auto-engine.ts)与[本机归档](database.md#钱包手动归集记录)共用各链已有输入、序号、发送方占用。一个钱包串行执行，预占当日上限，重启先核对在途任务。停用后可人工接管，重新授权前核实后继交易。旧数据库不能作为重置额度的工具。主网、双机并行和无人值守重启仍未开放。
## D-110 钱包候选包与逐链安全验收

主网准入及跨保管方复用规则已由 [D-115](#d-115-逐资产主网准入与原保管方隔离) 更新。

2026-12-19 在当前工作区采用。延续 D-104 和 D-109。自动和手动归集都可能在签名、落盘、发送之间遭遇撤权。桌面界面和只读同步权限不能单独证明转出仍获授权。

- [后台授权](../app/Services/CryptoWalletAccessService.php)将共享渠道的历史查账和当前转出权限分开。解除分配后历史配对只供核对。[归集前核查](../app/Services/CryptoWalletSweepCheckService.php)对五个分支统一排除其他渠道可证明的恢复地址。超管跨归属只可紧急撤销，代理不能接管商户渠道。
- BTC、LTC、Sepolia 和 Shasta 都在发送前复核原始账户范围与证据。ERC20 手动与自动均校验手续费账户。归档后被拒绝仍保留占用。BTC/LTC 的[底层签名](../wallet/src/core/utxo-sign.ts)也拒绝主网，保留公开地址和费用核对。平台已签发的只读响应不等于对链上交易的永久授权。
- [候选包](../wallet/scripts/package.mjs)只提供本地验收构建。Linux 服务在图形会话内使用原进程与原任务库，同样默认停签。不新增代签接口或系统启动密钥。[独立公钥验签](../wallet/scripts/verify-release.mjs)、[逐链证据核对](sscpay-wallet-development-plan.md#124-逐链证据表)、设备实测、安全复核及资金所有者的明确授权分别验收。任一缺失均不开放对应主网。

## D-111 钱包随部署自动发布

钱包构建及投递方式已由 [D-128](#d-128-钱包本机打包签名与后台上传) 替代。

2026-12-19 在当前工作区采用。发布渠道和 OSS 上传方式已由 [D-117](#d-117-钱包分渠道构建与部署补建) 更新。平台范围已由 [D-112](#d-112-windows-钱包签名与三平台发布) 扩展，Apple 凭据和公证要求已由 [D-114](#d-114-macos-自有签名与三平台直发) 替代。钱包归档不进 Git，构建与 macOS 公证可能晚于网站部署。分离构建、签名和下载发布，让网站及时恢复，避免手工上传、半成品或回退旧代码造成的版本覆盖。

- 以 [wallet/package.json](../wallet/package.json) 为版本来源。当时受保护的 GitHub 工作流只处理高于 0.8.0 的递增正式版本。Apple 凭据、Ed25519 发布私钥和 OSS 写权限由受控环境持有，支付服务器验签只用公钥。
- [部署脚本](../deploy.sh)恢复站点后调用 [wallet:sync](../app/Console/Commands/SyncWalletRelease.php)。[调度器](../routes/console.php)补查迟到的签名包。[同步服务](../app/Services/WalletReleaseService.php)用独占锁、[签名清单校验](../app/Support/WalletReleaseManifest.php)、双平台摘要和同卷重命名保证整版切换。失败保留旧版，不进行同版改写或自动降级。
- [面板下载](../app/Http/Controllers/WalletDownloadController.php)仅对具备支付方式管理权限的用户开放，安装包不携带租户资料。分发不改变钱包签名、设备配对和逐链放行条件。操作及下架见[部署手册](../doc/deployment.md#3211-钱包本机打包与后台发布)。 已配对设备的更新下载另见 [D-126](#d-126-正式版钱包内置更新)。

## D-112 Windows 钱包签名与三平台发布

下述工作流已退役。Windows 原生测试按 [D-128](#d-128-钱包本机打包签名与后台上传) 在独立验收机执行。

2026-12-19 在当前工作区采用。Windows 签名来源已由 [D-113](#d-113-windows-自有签名与后台直发) 替代。扩展 [D-111](#d-111-钱包随部署自动发布) 的平台范围。Windows 纳入同一版本，避免商户从其他渠道寻找可执行文件，或在三个平台之间收到不同的版本。

- [Windows 安装器](../wallet/scripts/windows.nsi)按用户安装。仅清理安装清单所列的程序文件、快捷方式及卸载注册项。使用[本机用户资料目录](../wallet/src/core/windows.ts)保存钱包记录，备份和归集授权不进入分发流程。
- Windows 签名任务使用独立环境，通过 OIDC 访问 Azure Artifact Signing。先签主程序和卸载程序，再签完整安装器。在不具备签名权限的 Windows 节点执行[安装自检](../wallet/scripts/test-windows.ps1)。发布工作流等待 macOS、Linux、Windows 全部检查通过后，统一签署三份清单。
- [服务器](../app/Services/WalletReleaseService.php)仅在三个平台的签名、大小、文件名、版本和摘要全部匹配时切换新版。在旧双平台版本的下载目录中不补写 Windows 文件。新目录记录平台列表，缺件时报错。既有后台权限和保管方隔离保持不变。见[签名与发布](../doc/deployment.md#3211-钱包本机打包与后台发布)。

## D-113 Windows 自有签名与后台直发

2026-12-19 在当前工作区采用。按用户指定，Windows 版直接由 SSCPay 后台分发，不向软件商店提交。替代 D-112 的 Azure 签名步骤，保持三平台整版切换与既有下载权限。

- 独立生成带代码签名用途的[自签证书](../wallet/scripts/create-windows-certificate.sh)。签名任务已按 [D-128](#d-128-钱包本机打包签名与后台上传) 迁到本机，继续使用加密 PFX，按独立配置的 SHA-256 指纹验签。不再申请云签名权限，凭据不进入网站或安装测试任务。
- [安装测试](../wallet/scripts/test-windows.ps1)按上游已验签的文件摘要和证书指纹验证主程序、卸载器、安装器。在最终安装器完成签名后，保留三平台 Ed25519 签名清单。测试不修改系统信任配置。
- 自签名无法保证 Windows 默认信任。商户需通过独立渠道获取预期信息，核对失败或系统阻止时停止。配置、更新证书和验证见[部署手册](../doc/deployment.md#windows-证书与原生回归)。

## D-114 macOS 自有签名与三平台直发

2026-12-19 在当前工作区采用。按用户要求，macOS 不再依赖 Apple 开发者证书、公证或 App Store。替代 D-111 中 Apple 身份和公证相关步骤。Windows 继续使用 D-113 的自有证书。

- [构建程序](../wallet/scripts/package.mjs)对 macOS 候选版和正式版统一调用[本地签名](../wallet/scripts/sign-mac.sh)，不传递未签名应用到单独任务。Ad Hoc 无 Team ID，应用进程为加载自带框架需要库验证例外。保留运行时强化，限制授权范围并[验签、检查权限、启动和验证篡改拒绝](../wallet/test/packaged.e2e.mjs)。
- 发布流程已按 [D-128](#d-128-钱包本机打包签名与后台上传) 改为本机构建，完成跨平台检查后使用同一独立 Ed25519 发布密钥签署最终包的清单。服务端继续整版验签切换。没有变更商户下载权限、资金密钥、钱包标识和主网开关。
- 自有发布签名不能提供 Apple 公证或系统默认信任。商户可能遇到系统拦截，升级还可能需要重新授权钥匙串。适用范围及处置见[安装说明](../doc/deployment.md#macos-自有签名与安装)。

## D-115 逐资产主网准入与原保管方隔离

> 0.11.0 起，主网授权来源和商户设备范围以 [D-132](#d-132-钱包后台授权和商户长期配对) 为准。

平台主网归集的部署核准和桌面启动变量由 [D-123](#d-123-平台归集后台授权与钱包换机) 替代。

未绑定的 BTC 主网手填渠道自 [D-118](#d-118-手填-btc-xpub-仅收款) 起可按独立范围开通收款。商户自有钱包收款自 [D-120](#d-120-商户自有钱包收款与归集分开验收) 起无需验收报告。当前工作区的 [D-121](#d-121-平台钱包按后台分配收款) 将已绑定的系统级钱包收款统一改为后台分配。平台主网归集的逐商户验收和配对由 [D-122](#d-122-平台主网钱包由支付方式归属人按渠道授权归集) 替代。

2026-12-19 在当前工作区采用。用户要求主网默认关闭、按资产独立放行，商户、代理与超级管理员之间不得接管资金。补充 D-104、D-106～D-109，替代 D-103 允许不同保管方复用同一主网配置的行为及 D-110 主网永久拒签的实现范围。旧候选包仍禁止主网交易。

- [网络策略](../app/Support/CryptoNetworkPolicy.php)把新收款、手动归集、自动归集和急停分开。生产测试网新单、缺失或不合法的链参数、无绑定或冲突来源均不放行。线上已有订单继续监听和核实。
- [验收范围](../app/Support/CryptoMainnetRollout.php)按站点、订单商户、原保管方、渠道、绑定版本、来源和资产核对。受信任的部署人员按[证据工具](../wallet/test/evidence.ts)输出登记正式发行包与报告摘要。自动归集另需同一范围主网试运行记录。摘要用于锁定记录，不是链上事实证明。独立验签、资金所有者授权及外部审计仍需真实验收。
- [钱包授权](../wallet/src/core/session.ts)按解锁会话确认，授权允许自动归集后仍须另行启动限时策略。手续费账户从所属钱包独立派生，平台没有签名和远程启动能力。原保管方可按商户使用自己的共享渠道，其他人不能通过分配关系获得资金权限。不同数据库或外部软件中的助记词复用不能由此系统杜绝。
- [部署后预检](../app/Console/Commands/WalletPreflight.php)异常不阻断站点恢复和已有交易查证。发布新包不会自动批准该版本的主网操作。准备上线时按[直接操作步骤](../doc/deployment.md#3212-钱包主网准入与停签)执行。

## D-116 美加收货地址在建单前校验

商户 API 的邮编必填要求已由 [D-127](#d-127-商户-api-邮编选填) 替代，格式要求由 [D-133](#d-133-商户-api-取消美加邮编格式校验) 取消。

2026-12-19 在当前工作区采用。此前建单只读取可选的 `zip`，只传 `postal_code` 的地址可能丢失邮编，直到支付站创建会话时才报错。用户要求将此类地址错误在本地拦截，避免创建无效订单或影响渠道失败统计。

- [API](../app/Http/Requests/Api/CreateOrderRequest.php)先按原始请求验签，随后优先读取非空 `zip`，缺省时兼容 `postal_code`。美加地址必须提供邮编与州省或地区代码，详见[字段格式](../doc/api.md#美加收货地址校验)。
- [共用规则](../app/Support/ShippingAddress.php)保留完整 ZIP+4。按用户要求分别检查邮编格式和州省代码，不核对邮编与省州的对应关系，不按邮编改写州省。
- [下单服务](../app/Services/OrderCreationService.php)校验待保存或补建时实际使用的地址。首次校验失败可修正后原号再次提交。旧单及支付站可能已使用旧快照，重试禁止用新请求覆盖原地址。校验失败不请求支付站，不改变渠道连续失败次数。

## D-117 钱包分渠道构建与部署补建

本节中的 OSS 存储与无令牌读取规则已由 [D-119](#d-119-钱包从-github-直接发布到本机) 替代。自动构建、签名材料托管和补建由 [D-128](#d-128-钱包本机打包签名与后台上传) 替代，保留版本和渠道隔离规则。

2026-12-20 在当前工作区采用，扩展 [D-111](#d-111-钱包随部署自动发布) 的版本规则，并替代由 GitHub 工作流写入 OSS 的做法。原先只有正式分支递增版本才会构建，测试站部署不会得到对应的安装包。两个渠道需要独立的发布身份，测试版不得用于主网。

- 当时的构建流程对 `dev` 使用基础版本与 `wallet/` 的 Git 目录树标识，对 `main` 保留递增正式版本。[初始化工具](../wallet/scripts/init-signing.mjs)分别生成两套签名材料，私钥由各自的 GitHub 环境保管。Windows、macOS、Linux 使用渠道独立的安装及数据位置。
- 复用站点已有的 OSS 账号，避免向 CI 提供业务存储凭据。GitHub Actions 保留签名制品 90 天，服务器使用仓库 Actions 读取权限拉取，独立验签后写入 OSS。两个渠道分别使用桶根的 `sscpay-wallet/dev` 和 `sscpay-wallet/main`，不改变业务 `OSS_PREFIX`。共享账号时，分目录不能限制账号对另一目录的访问。
- [部署脚本](../deploy.sh)固定分支、提交及源码目录树。[同步服务](../app/Services/WalletReleaseService.php)要求渠道、站点环境、签名、平台与文件匹配。开发版以最后一次完整验签的版本为准，正式版禁止自动降级。测试站和[测试客户端](../wallet/src/core/session.ts)同时限制主网操作，保留原有商户、代理、系统保管方的授权边界。
- 当时补建仅在站点配置具备 Actions 写权限的补建令牌后启用，读取令牌留空时可复用该令牌拉取制品。无令牌仍可发布 OSS 中已有的已签名制品。实际同步发现缺包时按部署提交请求工作流，预检和商户访问均不触发构建。当前操作见[部署说明](../doc/deployment.md#3211-钱包本机打包与后台发布)。

## D-118 手填 BTC xpub 仅收款

> 0.11.0 起，主网授权来源和商户设备范围以 [D-132](#d-132-钱包后台授权和商户长期配对) 为准。

2026-12-21 在当前工作区采用。按用户要求，外部 BTC 钱包保管人可以保留原手填渠道、支付组和地址序号。此项仅替代 D-115 对这些渠道必须导入钱包、验收桌面发行包才能收款的要求。

- [独立授权](../app/Support/BitcoinXpubCheckout.php)默认关闭。部署人员核准站点、商户、支付方式、保管方、模板及完整公开配置。预检独立重算两个恢复地址，地址分配再次核对。摘要只锁定配置，资金所有者仍须核实外部钱包控制权。
- [网络策略](../app/Support/CryptoNetworkPolicy.php)保留主网收款开关、链参数、商户分配与历史来源检查。已绑定钱包、与其他渠道共用来源或配置已变化时，手填授权无效。不签发设备或归集凭证。启用和停用见[部署手册](../doc/deployment.md#3213-手填-btc-xpub-仅收款)。

## D-119 钱包从 GitHub 直接发布到本机

GitHub 制品下载已由 [D-128](#d-128-钱包本机打包签名与后台上传) 的后台上传替代。保留私有存储、整版验签及历史版本清理规则。

2026-12-21 在当前工作区采用。按用户要求替代 [D-117](#d-117-钱包分渠道构建与部署补建) 的 OSS 中转。减少大文件上传、回读与重复下载，并限制服务器历史包占用。

- [同步服务](../app/Services/WalletReleaseService.php)复用部署和定时入口，直接下载 GitHub 签名包，在同卷私有目录[解包](../app/Services/WalletArtifactPublisher.php)、验签并核对三个安装包的摘要，整版切换。保留原有下载权限、正式版防降级和开发版按源码目录树发布的限制。
- 在发布锁内按渠道保留最近 4 个完整版本，含当前版。正式版比较数字版本号，开发版记录最近启用顺序。预检、下载失败或验签失败均不得淘汰旧版。保留显式选择的本地离线投递，详见[部署手册](../doc/deployment.md#3211-钱包本机打包与后台发布)。

## D-120 商户自有钱包收款与归集分开验收

> 0.11.0 起，主网授权来源和商户设备范围以 [D-132](#d-132-钱包后台授权和商户长期配对) 为准。

下文系统级钱包收款的要求在当前工作区由 [D-121](#d-121-平台钱包按后台分配收款) 替代。平台主网归集范围另见 [D-122](#d-122-平台主网钱包由支付方式归属人按渠道授权归集)。

2026-12-21 在当前工作区采用。商户自有钱包仅收款使用已核对的公开配置，无需桌面钱包签名。按用户要求替代 [D-115](#d-115-逐资产主网准入与原保管方隔离) 对这类收款的发行包和验收报告要求，避免钱包升级或未申请归集时阻断新订单。

- [收款策略](../app/Support/CryptoNetworkPolicy.php)按支付方式的 `merchant_id` 与原绑定的 `merchant:商户ID` 确认订单商户。平台代导入同样适用。已有渠道沿用原绑定和启用状态，新导入渠道仍默认停用。主网开关、凭据、链参数、启用模板和来源冲突检查均保留。`SSCPAY_MAINNET_CHECKOUT` 为空时按后台开关开放，填写后仅限名单内资产。
- 系统级钱包收款和[主网归集凭证](../app/Services/CryptoWalletSweepCheckService.php)继续要求[逐范围验收](../app/Support/CryptoMainnetRollout.php)。归集验收不影响商户自有钱包的收款资格。未绑定的手填 BTC 渠道沿用 [D-118](#d-118-手填-btc-xpub-仅收款)。部署前检查及[指定渠道预检](../app/Console/Commands/WalletPreflight.php)见[操作手册](../doc/deployment.md#商户自有钱包仅收款)。

## D-121 平台钱包按后台分配收款

2026-12-22 在当前工作区实现，尚未提交。为避免每次新增商户都重新部署，所有已绑定的系统级 SSCPay Wallet 主网渠道统一按当前商户分配关系收款，替代 [D-115](#d-115-逐资产主网准入与原保管方隔离) 和 [D-120](#d-120-商户自有钱包收款与归集分开验收) 中该类收款的部署验收要求。

- [收款策略](../app/Support/CryptoNetworkPolicy.php)对这类渠道无需 `SSCPAY_MAINNET_CHECKOUT`、`SSCPAY_MAINNET_APPROVALS` 或钱包安装包。仍检查正式渠道、收款开关、链配置、商户分配、管理员归属、启用的渠道与模板以及绑定来源。直接复用现有绑定与分配记录，无需迁移或切换。部署前按[操作手册](../doc/deployment.md#平台钱包后台分配收款)核对商户名单，撤销不应继续生效的渠道分配。
- [手动和自动归集](../app/Services/CryptoWalletSweepCheckService.php)保留逐范围部署验收、设备权限和签名授权。商户自有钱包及[手填 BTC 渠道](#d-118-手填-btc-xpub-仅收款)沿用各自规则。

## D-122 平台主网钱包由支付方式归属人按渠道授权归集

> 0.11.0 起，主网授权来源和商户设备范围以 [D-132](#d-132-钱包后台授权和商户长期配对) 为准。

原归属人及按渠道覆盖现有和后续有效分配的规则继续适用。下文的渠道部署核准由 [D-123](#d-123-平台归集后台授权与钱包换机) 替代。

2026-12-22 在当前工作区实现，尚未提交。替代 [D-115](#d-115-逐资产主网准入与原保管方隔离) 及 [D-121](#d-121-平台钱包按后台分配收款) 中平台主网渠道逐商户核准和配对的要求。商户增加不会改变原保管方和签名来源，无需逐户修改部署配置。

- [支付方式归属人](../app/Services/CryptoWalletAccessService.php)本人确认覆盖当前及后续分配的商户，使用动态验证码签发渠道配对。超级管理员可以紧急暂停或撤销他人的渠道授权，不能代为授权、恢复或签名。两种停签操作都作废未兑换码和现有归集设备，收款和单商户查账不受影响。
- [部署核准](../app/Support/CryptoMainnetRollout.php)沿用正式发行验签、逐资产开关及手动与自动分别验收。平台主网从钱包 0.9.2 起只接受渠道范围。商户自有、测试网和手填 BTC 保留原规则。操作见[主网归集](../doc/deployment.md#绑定钱包的主网归集)。
- [渠道名单](../app/Services/CryptoWalletChannelService.php)动态取当前分配。撤销分配立即阻止后续核查，换分配 ID 后旧引用失效。每笔按实际订单商户核账。桌面在本机确认渠道和总钱包，按渠道共享试转和限时预算，保持同一来源单签名设备和单商户交易。设备和本机授权仍有期限。

## D-123 平台归集后台授权与钱包换机

> 0.11.0 起，主网授权来源和商户设备范围以 [D-132](#d-132-钱包后台授权和商户长期配对) 为准。

平台主网设备有效期、暂停后的恢复方式、最低版本和本机运行时长由 [D-124](#d-124-平台归集设备永久配对和本机持续运行) 更新。

2026-12-22 在当前工作区实现，未提交。平台统一钱包归集的业务授权由支付方式归属人负责。按用户要求移除首次上线和后续变更的渠道部署核准，替代 D-115、D-120、D-122 中相关要求。商户自有钱包继续使用部署核准，手填 BTC 和测试网规则不变。

- [平台主网准入](../app/Support/CryptoMainnetRollout.php)核对签名正式版 0.9.3 或以上、站点和当前绑定。[网络策略](../app/Support/CryptoNetworkPolicy.php)核对急停、总开关、币种和单独的自动开关。平台归集不生成或消费部署授权摘要。[预检](../app/Console/Commands/WalletPreflight.php)用于诊断，不能授予权限。
- [后台授权](../app/Services/CryptoWalletAccessService.php)默认仅手动，自动须归属人明确同意。换机时先按绑定作废所有有效设备及待用码。超级管理员可紧急暂停或撤销，不代替他人授权。正式桌面包正常启动后仍为只读，本次解锁须本机确认，收款方、额度及限时自动执行由本机控制。
- [加密迁移包](../wallet/src/core/migration.ts)携带原加密钱包和交易、地址及策略记录，不携带设备凭证。新机确认摘要和目标后重新封装记录，保留未决交易约束和已用预算，重新配对及小额试转。撤销设备不能改变已签交易或泄露的私钥。操作见[部署和换机手册](../doc/deployment.md#绑定钱包的主网归集)。

## D-124 平台归集设备永久配对和本机持续运行

> 1.1.1 工作区暂停持续运行，永久配对仍有效。见 [D-142](#d-142-钱包暂停自动归集与远程显示)。

> 0.11.0 起，主网授权来源和商户设备范围以 [D-132](#d-132-钱包后台授权和商户长期配对) 为准。

另选无人值守时的锁屏、登录恢复规则和平台主网最低版本由 [D-125](#d-125-平台钱包无人值守自动归集) 更新。1.1.0 工作区由 [D-138](#d-138-钱包界面锁定与后台签名授权分离) 替代手动锁定即停签的规则。系统锁屏和休眠规则保留。

2026-12-22 在当前工作区实现，尚未提交。为免除归属人每 30 天重新配对和每 24 小时重开任务的操作，平台统一钱包从 0.9.4 起分开管理后台设备配对和钱包本机自动运行。更新 D-109、D-122 和 D-123 中对应的时限及暂停规则，保留原归属、换机、现有和后续商户分配及本机目标核对边界。

- [配对服务](../app/Services/CryptoWalletDeviceService.php)只对已配对的平台主网归集设备返回空到期时间。待用码仍限 5 分钟，其他设备仍为 30 天。设备名称是选填备注，身份核验使用设备公钥、令牌、请求签名和后台绑定。应用密钥保护授权范围和模式。旧渠道临时授权不能自动变为永久授权。
- [渠道管理](../app/Services/CryptoWalletAccessService.php)暂停时作废待用归集码，保留已配对设备和读取能力。仅原归属人可以用动态验证码恢复同一有效设备和原授权模式。撤销或换机立即作废旧授权，撤销后恢复无效。超级管理员可以停签或撤销他人渠道，不能代为恢复。
- [自动策略](../wallet/src/core/auto-policy.ts)默认限时，持续运行须在永久配对的主网平台渠道上显式选择。[签名器](../wallet/src/core/auto-grant.ts)把运行方式与策略一同验证，试运行确认和单笔请求仍有独立期限。[调度器](../wallet/src/core/auto-runner.ts)跨日保持运行，按 UTC 核算额度，并保留时钟、费用、在途交易和授权检查。手动停止、锁定、系统锁屏、休眠或退出会清除运行权限，重启和换机不会自动开启。实际操作见[运行手册](../doc/deployment.md#绑定钱包的主网归集)。

## D-125 平台钱包无人值守自动归集

> 1.1.1 工作区暂停无人值守和授权恢复。见 [D-142](#d-142-钱包暂停自动归集与远程显示)。

> 0.11.0 起，主网授权来源和商户设备范围以 [D-132](#d-132-钱包后台授权和商户长期配对) 为准。
> 1.1.0 工作区由 [D-138](#d-138-钱包界面锁定与后台签名授权分离) 替代主动锁定钱包即取消自动恢复的规则。

2026-12-22 在当前工作区实现，未提交。为减少专机锁屏和重启后重复输入密码的操作，平台主网归集最低[正式发行](../app/Support/CryptoMainnetRollout.php)提高至 0.9.5。在 D-124 基础上增加可选的[无人值守模式](../doc/deployment.md#无人值守自动归集)，保留默认限时、原有持续运行和手动授权规则。只在原用户登录后的桌面程序内运行。

- 仅永久配对且原归属人已允许自动归集的渠道可启用。首次授权仍须同一目标手动试转、试运行及本机密码确认。单独同意后按来源[封存授权](../wallet/src/core/unattended.ts)，绑定钱包、原设备、配对凭证、目标和额度等策略。设备失陷仍可能影响资金安全，使用专机并限制额度。后台不能修改目标，备份和换机均不迁移签名授权。
- [桌面程序](../wallet/src/main.ts)在系统锁屏时清除手动权限，保留无人值守执行。休眠、注销、断电时不运行。登录或唤醒后[调度器](../wallet/src/core/auto-runner.ts)复核设备、本机策略和旧账，再处理新款。手动停止或主动锁定钱包取消自动恢复。重启不清空每日额度或交易占用。
- [设备状态](../app/Services/CryptoWalletDeviceService.php)复用设备签名、权限、渠道绑定和单设备检查，暂停与拒绝分开处理。紧急暂停阻断新转出，原归属人恢复后可继续未主动停止的任务。撤销和换机立即使旧凭证失效。[逐笔核查](../app/Services/CryptoWalletSweepCheckService.php)继续验证实际订单商户和原始入账证据。

## D-126 正式版钱包内置更新

2026-12-22 在当前工作区实现，未提交。为减少逐次手动下载、验签和停机操作，0.9.6 起在 D-111、D-117 和 D-119 的发布流程上增加[已配对设备的更新入口](../routes/wallet.php)。首次安装仍须独立验签。保留面板下载权限和 D-125 的平台归集最低版本 0.9.5，避免更新依赖主网签名或重新授权。

- [设备服务](../app/Services/CryptoWalletDeviceService.php)复用只读签名、渠道权限、随机值和审计。[发布服务](../app/Services/WalletReleaseService.php)只返回当前正式版的原始清单、签名及指定平台归档。后台不能借更新下发执行命令、替换客户端公钥或改变归集目标。
- [桌面下载器](../wallet/src/core/update-download.ts)使用构建时固定的正式公钥，在配对原站检查递增版本，并验签、核对大小和摘要。[更新流程](../wallet/src/core/updates.ts)要求用户在本机确认后才暂停新归集。等待超时或授权复核失败则放弃本次安装，不能跳过交易占用。
- [安装与重启](../wallet/src/update-installer.ts)保留用户目录和密钥库，重启按原设备、授权、额度和交易复核。更新不会启用未授权的无人值守归集。交付、信任信息轮换及失败处置见[部署手册](../doc/deployment.md#钱包内置更新)。

## D-127 商户 API 邮编选填

保留邮编选填规则，非空邮编的格式要求由 [D-133](#d-133-商户-api-取消美加邮编格式校验) 取消。

2026-12-22 在当前工作区实现，未提交。为支持未采集邮编的商城建单，调整 [D-116](#d-116-美加收货地址在建单前校验) 中商户 API 的邮编要求。公开收款页、手工下单和商城自身的表单规则不变。

- [商户建单请求](../app/Http/Requests/Api/CreateOrderRequest.php)允许省略邮编。[地址校验](../app/Support/ShippingAddress.php)继续校验美加州省代码和非空邮编格式。别名优先级、签名及字段级 422 见[接口手册](../doc/api.md#美加收货地址校验)。
- [下单服务](../app/Services/OrderCreationService.php)按原订单来源复核地址。API 组合父单和原单缺少邮编时可以继续创建子单或补建付款链接。原有非空邮编格式有误时仍拦截，不用重试请求改写原地址。支付渠道仍可独立校验地址。

## D-128 钱包本机打包签名与后台上传

2026-12-22 在当前工作区实现，尚未提交或部署。按用户要求取消钱包 GitHub Actions，减少跨机器传包、重复安装依赖和构建排队。取代 D-111 至 D-114、D-117、D-119 中的钱包工作流、远端签名、制品下载及补建。商城插件发布不变。

- 在受控的 Apple Silicon Mac 上[构建](../wallet/scripts/local-release.mjs)三个平台的安装包。[签名材料](../wallet/scripts/signing-material.mjs)保存在 Git 工作区之外，沿用各渠道已有私钥和 Windows 证书，保留 [D-126](#d-126-正式版钱包内置更新) 的更新信任。跨平台检查不能证明 Windows 安装成功，[原生验收](../wallet/scripts/test-windows.ps1)可在独立 Windows x64 设备上执行。
- 启用的超级管理员通过[钱包版本发布](../app/Filament/Pages/WalletRelease.php)手动上传一个 ZIP。[解包服务](../app/Services/WalletArtifactPublisher.php)仅接收部署目标对应的三份安装包及各自的清单和签名。[发布服务](../app/Services/WalletReleaseService.php)按渠道加锁，逐一验签并核对摘要，全部通过才切换。每个渠道保留最近四版，不覆盖同版或降级正式版。
- 网站部署与钱包构建独立。部署及定时同步只复核本地版本及可选的私有目录投递。缺包或验签失败时继续提供原版。原有下载权限、设备授权和主网条件不变。签名迁移、上传限制及操作步骤见[部署手册](../doc/deployment.md#3211-钱包本机打包与后台发布)。

## D-129 钱包独立站点

2026-12-22 在当前工作区实现，尚未提交或部署。为使钱包走 API 域名并保持收款站点不变，服务器可独立配置 `WALLET_BASE_URL`。未设置或留空时继续使用 `APP_URL`，不根据面板 Host 或 `API_DOMAIN` 自动切换。

- [站点校验](../app/Support/CryptoMainnetRollout.php)复用原 HTTPS 规则，显式无效配置会阻止签发配对码和设备访问。收款与原站点的主网验收摘要保持不变。
- [设备授权](../app/Services/CryptoWalletAccessService.php)及[主网本地身份](../wallet/src/core/sync-store.ts)均绑定钱包站点。已配对主网钱包沿用原站点，换域名需要另行安排迁移。详见[部署说明](../doc/deployment.md#325-钱包只读同步与离线清单)。

## D-130 独立钱包与订单归集记录

2026-12-22 在当前工作区实现，未提交、未部署。少付、多付及过期后的实际来款需要及时归集，商户入账和人工审核继续执行各自的业务判断。

- 钱包可[独立扫描](../wallet/src/core/local-scan.ts)并签名。后台配对改为可选。主网仍需明确授权，自动归集保留手动首笔、目标、额度、费用和查链要求。独立范围的持续运行不跨锁屏，后台撤销无法使本机密钥失效。[D-123](#d-123-平台归集后台授权与钱包换机) 的平台核查及急停只适用于配对来源。
- [配对地址投影](../app/Services/CryptoWalletAddressService.php)对符合条件的金额或时效异常使用 `confirmed` 标识链上已确认，保持 `credited=false`。证据冲突、确认不足和来源不明仍予拦截。归集不更改订单或商户余额。
- 仅向已授权且能匹配订单地址的站点[回传](../wallet/src/core/sweep-reports.ts)实际转出记录。后台将设备报告保存在[独立表](database.md#钱包归集回传记录)，不把报告当作收入或取款证据。

## D-131 同一地址的补款归集

2026-12-22 在当前工作区实现，未提交、未部署。补充 [D-130](#d-130-独立钱包与订单归集记录)。客户可以在首次归集后补足货款。按地址永久占用会把未花费的新来款一起锁住。

- [本机归集记录](../wallet/src/core/sweep-journal.ts)按交易哈希和输出或事件位置防重。上轮转出达到确认要求后，手动和自动归集共用[未归集来款](../wallet/src/core/sync-store.ts)，金额和额度按本轮计算。未决、冲突及未完成的资源委托仍阻止新任务。
- BTC、LTC 复核上轮转出及新输出。ETH、ERC20、TRC20 根据[上次转出](../wallet/src/core/previous-sweep.ts)核对区块、交易、余额和新来款，覆盖上轮等待确认期间收到的补款。ETH 另核对扣除实际费用后的余额和交易序号。
- [配对地址投影](../app/Services/CryptoWalletAddressService.php)提供累计证据。已入账后再有符合条件的追加付款时使用 `status=confirmed`、`credited=true`，未入账的确认来款仍为 `credited=false`。已人工处理的单报价需能核对原审核快照。历史证据改变、来源冲突或确认不足时不放行。仅在回执正常等待确认时标记 `sweep_pending` 并保留复核限制，运行中的授权可在下一轮同步后重试。每次归集独立回传，按地址和转出哈希去重，不参与订单状态和商户账务处理。

## D-132 钱包后台授权和商户长期配对

2026-12-22 在当前工作区实现，未提交或部署。商户和代理分别保管钱包，新增渠道和更新版本不应要求运维逐条写入主网环境变量。本决策替代 D-115、D-118、D-120 中的部署名单、验收摘要及手填授权方式，将 D-122～D-125 的主网设备模式扩展到商户自有钱包。

- [收款及归集策略](../app/Support/CryptoNetworkPolicy.php)从后台读取开关。旧商户收款限制和有效手填 BTC 授权由[一次性迁移](../database/migrations/2026_12_22_234342_create_crypto_btc_xpub_authorizations_table.php)保留。手填 BTC 仅收款，变更要求超管与动态码。三平台签名正式版和独立查链要求保留。
- [设备服务](../app/Services/CryptoWalletDeviceService.php)按实际归属、账号、授权模式和绑定重新核对。商户只覆盖本商户，系统渠道由原归属人授权并动态核对分配。旧的临时主网设备不升级。无人值守须经过手动试转、试运行及本机单独确认。后台仅展示授权。
- 支付方式分法币与虚拟币标签，法币保留原列表。归集及其报告不更改订单状态、账务或商户取款条件。

## D-133 商户 API 取消美加邮编格式校验

2026-12-23 在当前工作区实现，未提交。为避免商城提交的非标准邮编阻断建单，按用户要求取消 D-116、D-127 中商户 API 的美加邮编格式限制。公开收款页、手工下单和商城自身的表单规则不变。

- [建单请求](../app/Http/Requests/Api/CreateOrderRequest.php)对两种邮编字段统一检查字符串类型和 20 字符上限。[地址规则](../app/Support/ShippingAddress.php)保留美加州省校验和常规邮编的自动整理。详见[接口手册](../doc/api.md#美加收货地址校验)。
- [下单服务](../app/Services/OrderCreationService.php)按原订单来源复核地址。API 新单、组合子单和旧单补建均允许非标准邮编，重试仍使用已保存的地址。支付渠道可独立校验地址。

## D-134 代币归集的资源委托和补费限额

2026-12-24 按用户指定的两条链处理方向在当前工作区实现，未提交、未发布。保留每单一个收款地址。首次补费和实际转出之间的报价变化可能使已补款的订单停滞，TRON 新地址逐笔补入 TRX 还可能留下零钱。本轮扩展 D-107 和 D-108，具体等待时长与默认开关为本轮实现选择。后续 D-135 替代了新建 TRC20 策略的手动选项与 Sepolia ERC20 的默认付费方式。

- [TRON 专户](../wallet/src/core/tron-stake.ts)复用同一保管方、同一网络的 TRX 手续费账户。专户直接激活新地址，使用已有 Stake 2.0 质押按上限委托能量和带宽，转出后收回本轮委托。[资源不足](../wallet/src/core/tron-policy.ts)时新策略默认等待，只有取消等待且有可用补款额度时才可补一次转币缺口。质押操作始终手动确认，旧授权不增加权限。
- [ERC20 流程](../wallet/src/core/evm-sweeps.ts)保留 ETH 补费和合约转出。每步按[节点模拟](../wallet/src/core/evm-node.ts)和已确认回执重新计算。转出费率受原报价、余额和可用费用约束。默认只补一次，显式允许后，首次补费确认满 60 分钟仍有缺口才可补差一次。累计补款与全程费用分别受原上限约束。余费回收仍须核清来源和成本。
- [调度器](../wallet/src/core/auto-runner.ts)轮流复核等待任务和新订单，保留已签任务的原策略及每日预占。结果未知时仅查原交易。高费率和资源不足不计为连续失败。余额、权限、交易序号和回执冲突仍走原保护流程。平台账务和商户协议不变。

## D-135 资源专户简化与 Sepolia 直接代付

2026-12-24 按用户要求在本地实现，未提交、未发布。TRC20 不使用智能合约激活。ERC20 直接代付限 Sepolia 测试配置，合约仅部署在隔离的本地模拟链。主网沿用 D-134 的补费流程，原生 ETH 仍由收款地址支付 Gas。

- [TRC20 面板](../wallet/src/renderer.ts)集中展示专户余额、估算笔数和自动归集状态。新策略由专户创建账户，按需委托及收回已有资源，不补 TRX。质押会锁定本金，保留单独授权与确认。[默认上限](../wallet/src/core/tron-defaults.ts)为每单费用 3 TRX，能量和带宽分别最多委托对应 10,000 TRX 的质押。按 13 万能量加 20% 估算新地址需求，实际执行仍须查链复核。
- 为避免补入 ETH 后遇到费率变化和余费，[代付签名](../wallet/src/core/evm-sponsor.ts)将订单的代码委托与单次支付指令分开。[受限合约](../wallet/src/core/RestrictedSweep.sol)仅在链 ID 11155111 执行。手续费专户支付本笔交易 Gas，不能借此指定任意收款人或调用任意方法。指令最长 15 分钟，委托会保留，执行回滚也可能消耗授权序号。选择代付后不自动改成补 ETH。
- [自动策略](../wallet/src/core/auto-policy.ts)绑定同一合约地址、目标和费用上限。原手动补费记录不能解锁代付。节点、签名和查链校验失败时不另签、不释放未决占用。该阶段未启用主网或部署正式合约。委托保留策略由 D-136 替代。

## D-136 归集后批量撤销 Sepolia 代码委托

1.1.0 工作区由 [D-138](#d-138-钱包界面锁定与后台签名授权分离) 替代手动锁定即暂停撤销的规则。网络和签名范围不变。

2026-12-24 按用户要求在当前工作区实现，未提交、未发布。保留 D-135 的受限代付和 TRC20 资源专户。

- [EIP-7702](https://eips.ethereum.org/EIPS/eip-7702) 先处理授权再执行调用，调用回滚也可能留下委托。撤销必须在独立的后续交易中执行。归集签名时用订单密钥预签仅限 Sepolia、下一序号、零地址的授权。[撤销签名器](../wallet/src/core/evm-revoke-sign.ts)复验原交易、钱包、订单地址、专户和原费用上限。每个订单按独立撤销 46,000 Gas 预留预算，合批按 21,000 加每地址 25,000 Gas 设置上限。自动归集在原任务预占额度，撤销不再重复扣减策略额度。
- [调度](../wallet/src/core/evm-revocations.ts)从首次观测原交易最终确认或执行失败开始计时。同组满 10 个地址或首笔等待 10 分钟后尝试发送。费率超过上限、专户余额不足、节点不可用或专户另有未决交易时等待复查。此时限针对发起条件，链上最终确认另需时间。
- [查链](../wallet/src/core/evm-node.ts)逐笔核对原交易和目标委托，批次上链后按代码与授权序号分别判断。部分授权被跳过时保留未核实地址的占用并告警。清除后若收到新款，重查来款凭证，以新序号再次授权。历史指令不复用。
- [钱包会话](../wallet/src/core/session.ts)闲置时可继续清理已授权的任务。关闭自动归集不取消已签交易的清理。锁定、休眠或退出清除会话密钥，下次打开原钱包后恢复。签名已存档而广播结果未知时，仅复查或重播原字节。未接入主网。

## D-137 按安装包隔离钱包网络

2026-12-24 按用户要求在当前工作区实现，未发布。

- 为减少重复填写和误选网络，[安装包](../wallet/scripts/release.mjs)只保留当前环境的公开服务网址。候选包和测试包只使用测试币，正式包只使用主网资产。未打包开发环境保留双网测试能力。[主进程](../wallet/src/main.ts)按安装包信息限制钱包网络，三个渠道分开使用本机目录。
- 由用户点选服务商。[连接测试](../wallet/src/core/probe-connection.ts)只查询链标识或起始区块。查询前核对已知预设与网络，实际查款、签名和转出仍要通过各链的现有核验。失败时不切换网络或服务商。
- [本机连接](../wallet/src/core/sync.ts)按钱包及网络保存。ETH 与同网络的 USDT-ERC20 共用连接。默认连接不能修改既有自动策略。TronGrid 的只读请求遇到限流最多重试一次，广播不自动重试。Litecoin Space 使用同网推荐费率，沿用费率和费用上限。

## D-138 钱包界面锁定与后台签名授权分离

> 1.1.1 工作区暂停锁定后的自动归集，保留已授权的 Sepolia 委托撤销。见 [D-142](#d-142-钱包暂停自动归集与远程显示)。

2026-12-25 按用户要求在 1.1.0 工作区实现，未提交、未发布。操作人离开电脑时需要隐藏钱包信息，并让已批准的归集和委托撤销继续执行。此变更替代 D-102、D-124、D-125 和 D-136 中主动锁定钱包时清除会话或停止后台任务的规则。下列默认值为本轮实现选择。

- [会话](../wallet/src/core/session.ts)锁定后阻止查看资料、修改设置和发起手动交易，取消待确认的操作和授权预演。[自动归集](../wallet/src/core/auto-runner.ts)继续受原来源、目标、额度和期限约束。Sepolia 直接代付的[委托撤销](../wallet/src/core/evm-revocations.ts)可独立收尾，不扩展到主网。
- 同一次打开钱包后，使用备份密码在主进程[验证原加密备份](../wallet/src/core/backup.ts)，无需重新选文件。密码错误或后台任务结束时界面仍锁定。解锁不会恢复手动主网权限。无人值守在重启后只恢复受限任务，进入界面仍须选择同一钱包的原备份、输入密码及已设置的附加口令。
- [桌面程序](../wallet/src/main.ts)默认闲置 5 分钟或最小化时锁定。已打开钱包时，关闭窗口默认锁定并收起到托盘。选择完全退出后进程停止。系统锁屏仅允许已授权的无人值守归集继续，休眠期间所有任务暂停。下次登录或唤醒须复核原无人值守授权，其他归集模式需重新授权。
- 暂停自动归集会停止对应授权，保留已授权的委托撤销。紧急停签同时停止两类签名，清除本机自动恢复授权，保留原交易和额度记录。已广播交易仍可能确认。
- [应用偏好](../wallet/src/preferences.ts)按本机应用保存，不含钱包密钥、备份密码或签名授权。[登录启动](../wallet/src/startup.ts)只对支持的正式安装开放。无人值守期间须保留登录启动，单独开启登录启动不授予签名权限。关闭常规桌面通知不影响紧急告警。回归见[会话测试](../wallet/test/session.test.ts)、[自动归集测试](../wallet/test/auto-engine.test.ts)和[托盘与退出测试](../wallet/test/lock.e2e.ts)。

## D-139 钱包使用客户自有的 Tatum API Key

> 1.1.2 在 BTC 和 LTC 上增加 Tatum 选项，并扩展这两条链的连接测试。见 [D-143](#d-143-btc-和-ltc-支持-tatum-节点)。客户自备密钥和按钱包、网络隔离的规则继续适用。

2026-12-25 按用户选定的方案 A 在 1.1.0 工作区实现，未提交、未发布。延续 D-137 的安装包网络隔离。客户分别管理节点额度和密钥轮换，安装包只提供[服务地址](../wallet/src/core/network-presets.ts)，不分发平台的 Tatum 凭证。

- 在[节点设置](../wallet/src/renderer.ts)录入当前网络的 API Key，先核对链标识或创世块，再由[主进程](../wallet/src/main.ts)使用系统安全存储加密，按钱包 ID 和网络保存到本机。核验或加密失败时保留原设置。界面不回显已保存的密钥，迁移包不含该凭证，换机后需重新填写。
- [凭证读取](../wallet/src/core/node-credentials.ts)复核钱包、网络和预设地址。[请求入口](../wallet/src/core/balances.ts)仅向指定 Tatum 服务的允许路径附加 [`x-api-key` 请求头](https://docs.tatum.io/reference/authentication)，禁止重定向。公共节点、自定义节点、签名请求和自动归集策略均不携带此密钥。切换服务商或清除设置时移除本机凭证。有依赖该节点的[待撤销委托](../wallet/src/core/evm-revoke-journal.ts)时，允许更新密钥，须等撤销确认后才能切换或清除。
- ETH 与 USDT-ERC20 共用同网的 [Ethereum RPC](https://docs.tatum.io/reference/rpc-ethereum)。USDT-TRC20 使用 [TRON RPC](https://docs.tatum.io/reference/rpc-tron-restapi) 和 [TRC20 转账索引](https://docs.tatum.io/reference/tronaccounttx20)，[本机扫描](../wallet/src/core/tron-node.ts)只从索引提取交易 ID，再核实固化区块、回执、日志和余额。BTC 和 LTC 保留 Esplora 兼容节点，仍需核实交易原文、区块包含证明与输出花费情况。
- [连接测试](../wallet/src/core/probe-connection.ts)只确认所选网络。历史查询、估费和广播仍取决于客户套餐和节点支持。验证使用模拟节点，未用真实密钥或执行链上转账。回归见[桌面节点设置](../wallet/test/tatum.e2e.ts)、[连接与存储](../wallet/test/sync.test.ts)、[本机扫描](../wallet/test/local-scan.test.ts)和[撤销队列](../wallet/test/evm-revoke-journal.test.ts)。

## D-140 钱包待归集金额和归集地址设置

> 1.1.1 工作区暂停自动策略筛选与执行，保留待归集统计和地址预填。见 [D-142](#d-142-钱包暂停自动归集与远程显示)。

2026-12-25 在 1.1.0 工作区实现，未提交、未发布。操作人需要知道已扫描地址中还有多少钱待处理，以及最近一次转出了哪些地址的来款。旧地址仍可能有补款，最后一次转出的索引不能作为下次扫描的起点。

- [总览和币种详情](../wallet/src/workspace.ts)默认读取本机快照。手动或定时刷新只访问已有配对和已保存节点的本机范围，自动归集期间复用任务已有结果。同步失败保留原结果并提示。索引范围由用户指定，不向服务商自动扩展查询。
- [待归集](../wallet/src/core/dashboard.ts)只统计已确认且未被占用的新来款，按交易和输出或事件去重。未确认、在途和有疑点的记录另列。单笔金额条件只比较对应自动策略的上下限，日额度、费用、资源及签名权限还须在执行前核实。缺少数据与已查明为零分别显示，详见[统计口径](database.md#桌面钱包待归集与运行报告)。
- [本机归集地址](../wallet/src/core/profile.ts)按钱包和币种保存，可为单独来源覆盖。更改需暂停自动归集，核验备份密码和原附加口令。保存会清除待确认的手动预览和自动试运行，保留原交易目标及占用。新目标用于表单预填，自动执行仍须通过试转和独立授权。回归见[钱包设置](../wallet/test/profile.test.ts)、[统计](../wallet/test/dashboard.test.ts)与[桌面交互](../wallet/test/workspace.e2e.ts)。

## D-141 付款链接允许永不过期

2026-12-25 按用户要求在当前工作区实现，未部署。原先设置 0 天会让链接立即失效。现在[有效期配置](../app/Support/PaymentLinkExpiry.php)为 0 时不限制链接时长，正整数仍从建单起计时。订单状态、访问权限和付款条件继续生效。

[普通订单](../app/Models/Order.php)继续随当前配置变化。[组合父单](../app/Models/CombinedOrder.php)保留建单时的付款条件，以空截止时间表示无限期，避免改配置时重开已过期的父单。[链上报价](../app/Services/CryptoPaymentRequestService.php)继续独立计时，过期后须核对历史地址并主动重新报价。

## D-142 钱包暂停自动归集与远程显示

2026-12-25 按用户要求在 1.1.1 工作区实现，未提交、未发布。保管人手动发起归集，旧设备上的授权不能在升级后自行恢复。此决定暂时替代 D-109、D-124、D-125、D-138 和 D-140 中有关自动归集执行、恢复及界面展示的规则。后台设备权限、永久配对、手动归集和直接代付后撤销委托继续适用。

- [归集模式](../wallet/src/core/collection-mode.ts)固定关闭自动归集。[主进程](../wallet/src/main.ts)不启动调度器并拒绝自动请求，[签名进程](../wallet/src/sign-process.cts)独立检查策略签名和主网自动权限。登录、唤醒和解锁均不恢复旧授权。[本机记录](../wallet/src/core/auto-journal.ts)保留历史交易、占用、预算和旧授权密文。新格式标识同时用于记录筛选和[密文校验](../wallet/src/core/unattended.ts)，不沿用旧授权。界面锁定期间已批准的 Sepolia 委托撤销仍可继续。
- [工作区](../wallet/src/workspace.ts)各页沿用总览的导航和尺寸。扫描与手动归集各有入口，地址与配对仅在钱包设置中管理。币种名称和网络下方集中展示节点和归集地址，只有 USDT-ERC20、USDT-TRC20 提供手续费账户。[最近归集](../wallet/src/core/dashboard.ts)最多列出三笔已确认转出的时间、金额和索引。详见[统计口径](database.md#桌面钱包待归集与运行报告)。
- 为方便远程协助，「钱包设置 → 安全与锁定」提供「允许远程显示」，[应用偏好](../wallet/src/preferences.ts)默认关闭。启用后普通钱包信息可能被共享。创建钱包、导入或查看助记词前，[界面](../wallet/src/renderer.ts)须先收到主进程的窗口保护确认。退出敏感流程并清除页面和草稿后才恢复偏好。系统和采集工具会影响保护效果，不能保证阻止所有截图或录制。此设置不授予签名或远程访问权限。
- 回归覆盖[桌面操作](../wallet/test/workspace.e2e.ts)、[应用偏好](../wallet/test/startup.test.ts)、[界面锁定](../wallet/test/lock.e2e.ts)、[统计](../wallet/test/dashboard.test.ts)及[旧授权隔离](../wallet/test/auto-engine.test.ts)。

## D-143 BTC 和 LTC 支持 Tatum 节点

2026-12-25 在 1.1.2 工作区实现，未提交、未发布。更新 [D-139](#d-139-钱包使用客户自有的-tatum-api-key) 中 BTC 和 LTC 的节点选择和连接测试。用户在 BTC Testnet3、LTC 测试网及两条链各自的主网上均可保留 Esplora 兼容节点，或选择 [Tatum 预设](../wallet/src/core/network-presets.ts)。按地址查余额需要索引服务，核实可花费输入还需要链上交易原文和区块证明。

- 部分 RPC 网关允许匿名查询。[测试连接或保存 Tatum 设置](../wallet/src/core/probe-connection.ts)时先用 Core RPC 的 `getblockhash(0)`，再用 V4 Data API 的 `/v4/data/blockchains/block/hash` 查询指定网络的 0 号区块。两次结果都须与[本机预期的创世块](../wallet/src/core/mainnet.ts)一致。第二次请求同时检查数据接口鉴权，无需发送收款地址。测试通过不能保证套餐覆盖历史交易、证明、估费和广播。
- [凭证](../wallet/src/core/node-credentials.ts)由客户填写，按钱包和网络独立加密，沿用[原有节点表](database.md#桌面钱包的网络设置)。只向本网络的 Tatum 网关和限定路径、参数的 V4 数据接口发送密钥。验证失败保留旧设置。
- [V4 地址索引](../wallet/src/core/tatum-index.ts)核对确认余额、待确认收支和全部未花费输出，逐项比对交易哈希、输出序号、金额、脚本和高度。存在待确认交易时暂停使用该地址。[归集前](../wallet/src/core/utxo-node.ts)用 `getrawtransaction`、`gettxoutproof` 和 `gettxout` 核实原始交易、[区块包含证明](../wallet/src/core/tatum-proof.ts)及未花费状态。
- [Core RPC](../wallet/src/core/tatum-rpc.ts)通过 `estimatesmartfee` 查询 6 个区块的目标费率。[本机签名](../wallet/src/core/utxo-sign.ts)和归档后，每次获准广播只调用一次 `sendrawtransaction`。结果不明时保留原签名和输入占用，先核查原交易。沿用既有主网授权及[暂停自动归集](#d-142-钱包暂停自动归集与远程显示)的规则。
- 回归见[网络和凭证隔离](../wallet/test/probe-connection.test.ts)、[地址索引](../wallet/test/tatum-index.test.ts)、[包含证明](../wallet/test/tatum-proof.test.ts)及[归集流程](../wallet/test/tatum-utxo.test.ts)。模拟响应不代表真实节点或客户套餐已通过验收。

## D-144 源网站建单提醒仅限指定法币渠道

2026-12-28 按用户要求在工作区实现，未提交。为统一排除所有虚拟币订单，[建单服务](../app/Services/OrderCreationService.php)和 [Telegram 队列监听器](../app/Listeners/SendTelegramNotification.php)共用[订单类型和指定渠道判断](../app/Events/DesignatedOrderCreated.php)，也跳过升级前已排队的虚拟币建单提醒。保留订单的指定渠道标记、首次付款成功提醒和 [D-58](#d-58-telegram-按业务归属统一管理) 的接收人规则。

## D-145 Windows 钱包站点使用系统代理

2026-12-28 在 1.1.3 工作区实现，未提交、未发布。旧版钱包独立直连站点，可能出现 Windows 浏览器可达而配对连接被重置的情况。保留 [D-129](#d-129-钱包独立站点) 的站点绑定和签名协议。

- [主进程](../wallet/src/main.ts)只把已核对的站点源交给 Electron 解析代理。[每次请求](../wallet/src/core/site-proxy.ts)只采用首条直连、HTTP 或 HTTPS 代理规则。解析失败、代理不支持或拒绝连接时停止，不自动重试签名请求，不回退直连。
- [设备请求](../wallet/src/core/sync-protocol.ts)和[安装包下载](../wallet/src/core/update-download.ts)使用 Node HTTPS，保留证书验证、禁跳转、无 Cookie 和下载验签。代理只能从 CONNECT 请求看到目标主机与端口。钱包不保存代理凭证，错误提示不回显代理地址或响应。回归见[系统代理测试](../wallet/test/site-proxy.test.ts)。

## D-146 多币种一次确认与逐渠道配对

2026-12-28 在 1.2.0 工作区实现，未提交、未发布。为减少同一钱包在多个渠道反复填写站点和验证码的操作，同时让用户能在发送前识别币种，后台提供合并复制，钱包一次确认。保留 [D-132](#d-132-钱包后台授权和商户长期配对) 的渠道权限和 [D-142](#d-142-钱包暂停自动归集与远程显示) 的本机限制。

- [授权服务](../app/Services/CryptoWalletAccessService.php)在事务中按渠道 ID 锁定和复核同一归属、环境和授权范围。只读批次须为同一订单商户。每个币种只选一个渠道，USDT 按网络区分。全部符合条件才验证一次动态码并分别签发 5 分钟的一次性码。换机和恢复暂停的归集设备仍逐渠道处理。
- 后台保存各分支的公钥指纹，无法仅靠归属确认同一钱包。[钱包主进程](../wallet/src/core/sync.ts)按本机备份复核整批分支、路径、站点、合约与保管方，确认前不发送配对请求。批量的[签名请求](../wallet/src/core/sync-protocol.ts)把预览绑定引用和授权模式一并交给[设备服务](../app/Services/CryptoWalletDeviceService.php)核对，错配时不消费该码。旧单项格式继续有效，不能用于兑换批量码。
- 逐项兑换并独立保存令牌和同步进度。单项失败不撤销同批已成功的渠道，也不自动重试一次性码。[桌面界面](../wallet/src/pairing.ts)只为本次成功的来源轮流拉取地址，按站点限流节奏续传。恢复操作见[配对指南](../doc/blockchain-local-sweep-guide.md#接入后台收款和配对)。

## D-147 全额退款后核对网关凭证

2026-12-28 工作区实现，未提交、未发布。先人工退款再收到网关凭证时，旧核对入口无法处理已经报过「全额退款并完成扣款」的凭证。保留原有出款检查，在[订单详情](../app/Filament/Resources/OrderResource/Pages/ViewOrder.php)复用核对操作。全退时仅允许有该商户订单查看及退款权限的平台管理员经 TOTP 关联已有退款，禁止另行扣账。

[GatewayRefundService](../app/Services/GatewayRefundService.php)锁定商户、订单和凭证，重新核对原交易、渠道、金额、币种、冲突和关联状态。[BalanceService](../app/Services/BalanceService.php)按 [D-78](#d-78-逐笔退款按实际入账封顶) 核对净入账和实际本金，兼容旧退款按折美元金额扣款的流水。成功后仅更新该凭证的关联、处理状态和审核人。多个同额候选由操作人明确选择，其他待办和争议冻结保持原状。

## D-148 商户下单按笔覆盖自动折扣

2026-12-30 工作区实现，未提交、未发布。商户可为个别订单开启或关闭自动折扣，无需修改应用默认值。沿用 [D-14](#d-14-应用自动折扣保存原始金额与减免快照) 的金额和幂等规则。

[请求校验](../app/Http/Requests/Api/CreateOrderRequest.php)只从已签名的 JSON 读取开关，区分空值和明确关闭。[统一建单](../app/Services/OrderCreationService.php)仅在首次建单时处理，组合付款只在父单计算。为避免商城把合法减免当作少付，[金额响应](../app/Services/OrderApiPayload.php)在实际减免时提供原始金额和自动减免金额。各商城核对原始请求金额、减免范围及付款进度，保留严格的金额校验。详见[商户协议](../doc/api.md)。

## D-149 美元订单用 USDT 付款免报价上浮

2026-12-30 工作区实现，未提交、未发布。为避免美元订单用 USDT 付款时客户额外承担报价上浮，[新报价](../app/Services/CryptoPaymentRequestService.php)以订单原币种和经校验的渠道资产判断。适用于 ERC20、TRC20 首次报价及到期后的显式重报。其他原币种即使换算为美元也沿用配置。

仅将本次报价的上浮比例设为零。继续使用有效市场价、原精度和[下单时冻结的商户服务费](#d-39-统一链上下单与可恢复付款页)。[通用报价计算](../app/Services/CryptoQuoteService.php)继续支持按历史快照复算，已有报价和入账凭证不变。
