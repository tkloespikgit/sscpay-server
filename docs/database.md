# 数据库与重要模型

核对日期：2026-11-11。结构依据是 [database/migrations/](../database/migrations/) 的完整迁移链，运行语义依据是 [app/Models/](../app/Models/) 和 [app/Services/](../app/Services/)。本文不替代字段级迁移定义，也不代表已核验生产库。

## 1. 核心关系

```mermaid
erDiagram
    merchants ||--o{ applications : owns
    merchants ||--o{ payment_groups : owns
    merchants ||--o{ orders : owns
    merchants ||--o{ merchant_payment_methods : assigned
    payment_methods ||--o{ merchant_payment_methods : shared
    payment_groups ||--o{ payment_group_methods : contains
    payment_methods ||--o{ payment_group_methods : routes
    applications ||--o{ combined_orders : combines
    combined_orders o|--o{ orders : groups
    applications ||--o{ orders : authenticates
    payment_methods o|--o{ orders : selected
    orders ||--o{ order_items : original
    orders ||--o{ order_matched_items : gateway
    orders ||--o{ order_refunds : refunds
    orders ||--o{ order_dispute_events : reviews
    merchants ||--o{ merchant_balance_transactions : ledger
    checkout_links o|--o{ orders : creates
    checkout_links ||--o{ checkout_link_items : configures
    merchant_domains o|--o{ checkout_links : hosts
```

图为核心关系摘要；具体外键、可空与删除策略以迁移为准。`payment_methods.merchant_id` 还支持商户直接拥有渠道（系统级渠道该字段为 NULL）。

支付方式备注：迁移 `2026_11_11_120955_add_remark_to_payment_methods_table` 新增 `payment_methods.remark`（可空 `TEXT`），后台限制 5,000 字符；不回填历史记录、不修改订单和资金数据。渠道新增分配由 `MerchantPaymentMethod` 检查管理员边界，已有跨管理员分配不在本次批量清理。

## 2. 租户、身份和渠道

| 表 / 模型 | 关键语义 |
|---|---|
| `merchants` / `Merchant` | 商户主体；`owner_id` 为所属平台管理员；余额均为 USD；`default_*` 保存默认手续费/保证金，`settlement_mode/days` 保存默认结算模式/周期 |
| `users` / `User` | `is_super_admin`、`merchant_id` 区分超管、商户级管理员和商户用户；范围入口为 `manageableMerchantIds()` |
| `roles`、权限相关表 | Spatie 权限；商户角色有商户归属，平台共享角色另有范围。定义见 `app/Support/Permissions.php` 与 `PermissionSeeder` |
| `applications` / `Application` | 商户接入身份、`app_id`、加密 `api_key`、应用网站与邮件/广告配置；含 `is_auto_discount_enabled`、`is_logistics_tracking_enabled`（均仅影响新单） |
| `payment_methods` / `PaymentMethod` | 渠道、站点、网关配置、限额、费率、商品模式及连续建单失败保护。`merchant_id=NULL` 表示系统级渠道；`owner_id` 标识维护者；网关参数保存在 `config`，由配置模板定义字段 |
| `merchant_payment_methods` | 系统级渠道分配给商户的多对多表；不是所有订单的商户归属表 |
| `merchant_payment_settings` | 商户与可使用渠道的独立财务配置，交易/退款/拒付手续费、保证金比例/锁定天数、结算模式/周期；金融 NULL 继承渠道默认值，结算 NULL 继承商户默认值，0 为显式零值 |
| `merchant_logistics_tracking_settings` | 商户物流跟踪：选用 `driver`、可选 `base_url`、encrypted `api_token` / `webhook_secret`、公开 `webhook_token`；每商户至多一条有效记录 |
| `payment_groups` / `PaymentGroup` | 商户的路由组，`group_key` 在该商户未删除记录内唯一。`logo_path` 精确匹配 [LOGO_PRESETS](../app/Models/PaymentGroup.php) 时是 `public` 下的相对路径，其他非空值沿用 `checkout.media_disk` 的上传路径，空值回退到链接 Logo 或组名 |
| `payment_group_methods` | 组内渠道，`group_id`/`method_id`，`priority` 为分流权重 |
| `payment_method_config_maps`、`payment_method_profiles` | 网关字段模板及渠道资料附表；profile 每渠道至多一条 |
| `observers`、`observer_payment_methods` | 独立观察者账户与允许查看的渠道；展示缩放不修改账务金额 |

独立查看权限 `combined_orders.view`、`checkout_links.view`、`merchant_domains.view`、`replace_keywords.view` 复用现有 `permissions` 和角色关联表，无表结构迁移。`PermissionSeeder` 幂等补齐权限及平台商户级管理员；「角色权限分配」保存时也会补齐权限并按勾选同步商户默认角色。已有模板按保存值生效，不自动扩权；后三项原有 `manage` 权限仍包含查看能力。

Telegram 通知管理复用 `system_configs`，不新增表。`telegram.notification_settings` 为 JSON，首次保存时创建；按通知枚举值保存 `enabled`、完整消息 `message_template` 和该项适用的参数（`repeat_count`、`cooldown_minutes`、`reminder_hours`、`unshipped_days`、`send_time`）。保存时锁定配置行，仅合并当前通知项并刷新缓存。空 `message_template` 使用当前语言的完整默认模板；旧 JSON 中的 `template`（正文）与 `order_template`（订单信息）只在读取时合成，缺省部分使用默认，读取不写库。新保存时以 `message_template` 替换该项旧模板字段，未编辑的其他通知不变，无需数据迁移。订单变量使用 `:order.*` 保留原币金额，汇总重复区与物流变量也保存在同一字符串，见 [D-59](decisions.md#d-59-telegram-完整消息统一编辑)。接收人按事件/通道当前归属计算，不存入此 JSON，不新增发送记录。

旧 `telegram.notification_routes` 保留。迁移 `2026_11_16_173651_add_telegram_notification_routes_to_system_configs` 仅补缺失行、回滚保留配置；新设置尚未保存的通知仅继承旧值 `none` 对应的停发状态，其余旧接收人选择不再参与路由。上述两条配置都从通用系统配置编辑器隐藏，只允许超级管理员在「Telegram 通知管理」维护新设置。无需为此改造执行新增迁移，见 [D-58](decisions.md#d-58-telegram-按业务归属统一管理)。

支付方式新增可空 `display_name`（最长 100 字符），`method_name` 保留原名称。商户交易列表及渠道筛选优先读取展示名称，空值/空白回退原名称；平台账号（含商户级管理员）继续显示原名称。自有、共享及软删除渠道沿用原授权范围；无渠道关联的订单回退已有渠道代码。迁移只新增字段，不回填或改写历史订单。

`PaymentMethod::forMerchant()` 的含义是“商户可使用”，包含自有与已分配渠道；不能用普通商户外键过滤替代。`site_products.merchant_id` 也可为空，商品实际按支付渠道关联，避免假设所有业务模型均有非空商户 ID。

迁移 [2026_11_03_223806_add_failure_limits_to_payment_methods_table](../database/migrations/2026_11_03_223806_add_failure_limits_to_payment_methods_table.php) 新增 `payment_methods.max_failed_times`（可空 unsigned integer，默认 NULL）和 `consecutive_failed_times`（unsigned integer，默认 0）。前者大于等于 1 时覆盖系统阈值，NULL 由 `PaymentMethod::maxFailedTimes()` 动态继承 `system_configs` 的 `payment.max_failed_times`（默认 5）；后者记录该渠道跨商户的连续建单失败次数，不按商户、支付组或订单单独分桶，也不统计客户后续支付失败状态。

`OrderCreationService` 调用 `PaymentMethodFailureService`，在同一事务先锁原订单、再锁渠道，确认商户、渠道和远端引用仍匹配后记录最终建单或商品准备失败；有链接、已收款或已离开 `pending/failed` 的结果不增加次数。每次创建调用最多增加一次，不按内部 HTTP 重试次数增加。有效 `pay_url` 成功落库时清零；幂等直接返回、校验或风控拒绝不修改计数。达到有效阈值即停用 `is_active`，不自动换渠道，成功清零也不恢复启用。新列从 0 开始，不从历史订单或日志回推旧失败次数，不影响已有余额、金融快照或资金流水；复制渠道不复制累计次数。

人工核验后通过 `PaymentMethod` 模型将 `is_active` 从 false 改为 true 时，`updating` 事件在同次保存中将 `consecutive_failed_times` 设为 0，开始新的连续失败计数；普通编辑、启用状态未变及新建不触发这次重置。编辑页仅提交主动修改的启用状态，保存时先锁定并重新读取渠道，避免旧页面误启用或重复清掉新失败。运行计数使用 `saveQuietly()` 保留其自身计数/清零规则。人工重新启用的补充无需新增数据库字段或迁移，不需要批量清空存量渠道计数。

迁移和 [PaymentFailureSettingsSeeder](../database/seeders/PaymentFailureSettingsSeeder.php) 都只补齐缺失的 `payment.max_failed_times`，不覆盖已保存配置；[SystemConfigSeeder](../database/seeders/SystemConfigSeeder.php) 调用该专用 Seeder。配置默认值采用数字类型、`payment` 分组。部署必须执行新增迁移；回滚移除新增渠道列但保留系统配置，避免删除管理员后续调整的值。规则见 [D-25](decisions.md#d-25-渠道连续建单失败达到阈值自动停用)。

本功能首次上线时，执行原有失败保护迁移即可同时新增两个渠道字段并补缺默认配置：

```bash
php artisan migrate --force --no-interaction --path=database/migrations/2026_11_03_223806_add_failure_limits_to_payment_methods_table.php
```

若该迁移已经执行，人工重新启用清零只需部署更新后的代码，无需再次变更表结构。专用 Seeder 可按需安全重跑以补缺配置，但正常执行上述迁移后并非必需，也不需要重跑完整 `SystemConfigSeeder`：

```bash
php artisan db:seed --class=PaymentFailureSettingsSeeder --force --no-interaction
```

以上为上线操作说明，不代表已在正式数据库执行。

迁移 `2026_11_03_173100` 为商户新增 `default_fee_percent`、`default_fee_fixed`、`default_refund_fee`、`default_chargeback_fee`、`default_reserve_percent`、`default_reserve_days`（均默认 0），为独立配置新增可空 `settlement_mode`、`settlement_days`。比例保留 4 位小数，USD 费用保留 2 位。新分配系统级渠道时，分配与复制商户默认值在同一事务完成；`merchant_payment_settings(merchant_id,payment_method_id)` 的唯一配置存在时保留，不因重新分配或商户默认值变化而覆盖。保存商户时会为该商户既有有效分配中缺失的配置补齐默认值；已有记录（含空值或 0）和历史订单不改写，也不自动扫描全平台。自有渠道仍沿用原有覆盖/渠道默认规则。

商户编辑页的“授权支付渠道”弹窗取消系统渠道授权时，在同一事务删除当前 `(merchant_id,payment_method_id)` 独立配置及分配关系、清理该商户支付组引用；重复取消也清理该组合残留配置。其他商户及其他渠道的配置不变，重新授权按商户最新已保存的默认值新建配置，不回写订单财务快照。该清理仅用于此弹窗的明确取消动作，旧支付方式编辑页及直接 Pivot 解除关系仍保留配置；不批量删除历史未授权配置。见 [D-27](decisions.md#d-27-商户编辑页集中授权系统支付渠道)。

支付组内的加入、移出和权重修改只写 `payment_group_methods`，移出不改变 `merchant_payment_methods` 或 `merchant_payment_settings`。新选择默认权重 100，重复加入保留已有权重；权重限 1–2,147,483,647 整数，对应 MySQL signed integer。创建页的渠道与权重暂存为 `[{id,priority}]`，提交时按当前商户重新核对全部渠道可用性，在同一事务创建组并写入每项权重；非法列表或授权变化不留下半成组。支付组编辑主表单不再同步渠道关系。`payment_groups.merchant_id` 仅创建时确定，创建后不支持跨商户转移；编辑保存入口及模型实例更新均校验不可变，不因伪造归属提交清除成员或修改权重。未添加数据库触发器，直接 SQL 或绕过模型事件的批量更新不属于业务入口。见 [D-28](decisions.md#d-28-支付组内支付方式常驻双栏管理)。

商户不再要求填写联系方式。历史 `contact_person`、`contact_phone`、`contact_email` 列保留原结构与已有值；`Merchant` 模型为未提供的字段统一使用空字符串缺省值，普通创建和入驻向导共用这一行为。后台表单不再收集这些字段，编辑已有商户不会清空历史联系方式；管理员登录账号和订单客户邮箱仍独立使用。

付款链接邮件仅使用 `applications.sender_email` / `sender_name` / `mail_driver` / 加密 `mail_credentials`，正文使用应用的 `payment_link_mail_template`，留空使用系统默认模板。`payment_methods` 中同名五列保留历史数据及凭证解密兼容，但已退出批量赋值、配置界面和邮件配置选择；复制渠道时也不复制这五列。此变更无需新增迁移，不自动把渠道邮件设置复制给应用。

商户网站物流回传使用 `applications.is_shipment_sync_enabled`（默认 false）和可空 `shipment_sync_url`（最长 2048 字符）；开启时必须提供完整 HTTPS 接口地址，路径及 query 原样使用。每次发送读取当前应用配置及已有加密 `api_key`，不增加独立凭证。新增字段与回传表由迁移 `2026_11_03_153030_add_merchant_shipment_sync_configuration` 引入，不自动生成历史订单回传记录。

### Telegram 快速绑定（2026-11-16，当前工作区）

`telegram_bots` 新增 `uses_platform_bot`（默认 false）、`chat_title` 和 `chat_type`（可空）。已有 `merchant_id_uniq` 生成列及唯一索引保持不变，每商户仍最多一条未删除配置。旧记录继续使用加密的自建 `bot_token`；快速绑定记录将该字段保存为加密的空字符串，通过明确的 `uses_platform_bot=true` 在发送时读取部署配置，平台密钥不复制进商户记录，也不返回商户页面。重新绑定会替换接收对象并清空旧目标的发送时间；解除绑定沿用软删除。

`telegram_bots.merchant_id` 改为可空，并新增可空 `user_id` 与 `user_id_uniq`。一条未删除配置要么属于商户，要么属于一名平台管理员，二者互斥；管理员配置不挂商户。管理员的自建机器人同样把 Token 加密存在 `bot_token`，`uses_platform_bot` 为 false。`telegram_binding_requests.merchant_id` 改为可空并保留唯一，新增可空且唯一的 `target_user_id` 表示被绑定的管理员。商户请求仍由发起人 `user_id` 记录操作者。见 [D-44](decisions.md#d-44-管理员-telegram-与支付通道通知归属)。

新增 `telegram_binding_requests` 保存每商户或每名管理员一个当前请求：商户或目标管理员、发起用户外键、唯一 `token_hash`、平台 Token 指纹 `bot_fingerprint`、目标类型 `private/group`、到期及消费时间。令牌为 32 字节安全随机数的 64 位十六进制表示，库中仅保存 SHA-256 摘要；有效期 10 分钟。生成、手动保存、解绑与回调写入都先锁商户行或目标管理员行，回调再锁对应请求并原子保存目标/消费令牌；以一次性令牌保证绑定幂等，不依据未授权的商户 ID 或仅依赖全局 scope。请求不保存 Telegram 原始消息或平台密钥。新迁移不改历史商户配置、不执行数据回填；MySQL 上的既有生成列约束继续保留。 管理员归属迁移的回滚先删除 `target_user_id` 外键，再删除其唯一索引与列；若仍有管理员配置（含软删除记录）或管理员绑定请求，则在执行任何 DDL 前拒绝回滚，避免恢复非空 `merchant_id` 时失败并丢失管理员归属。

## 3. 订单及金额快照

`orders` / [Order](../app/Models/Order.php) 是中心模型：

| 字段组 | 语义与限制 |
|---|---|
| `order_no` | 稳定的本地系统订单号，商户 API、通知及后台继续使用；通过生成器与唯一约束处理碰撞 |
| `gateway_order_no` | 可空、唯一的当前网关引用，保留历史切换生成的值；重试始终沿用，NULL 时由 `gatewayOrderReference()` 回退 `order_no` |
| `merchant_id` + `merchant_order_no` | 未软删订单的幂等键。重复请求比较 `currency` 和原始请求金额 `original_amount`（历史订单为空时回退 `amount`），并非校验所有明细字段一致 |
| `application_id`、`payment_group_id` | 建单应用与支付组 |
| `payment_method_id`、`payment_method` | 锁定的渠道 ID 与代码快照；后续重试不换渠道，历史空 ID 只补齐同一渠道关联；当前渠道代码在未删除渠道中全局唯一，历史解析复用 `paymentMethodConfig()` |
| `designated_payment_method_key` | 记录本次是否显式指定渠道，区别于普通组内路由 |
| `source`、`platform`、`checkout_link_id` | 入口来源（`api`/`manual`/`checkout_link`）、平台类型、可选的收款链接关联 |
| `currency`、`subtotal`、`shipping_fee`、`discount`、`tax`、`amount` | 订单原币种金额；公式容差当前为 0.01，商品小计按两位小数核对 |
| `converted_currency`、`converted_amount`、各 `*_converted` | 下单时折算金额，结算基准 USD；成交额统计使用 `converted_amount`。列精度 `decimal(15,2)`，按两位小数保存 |
| `original_exchange_rate`、`exchange_rate`、`surcharge_*` | 市场汇率、实际汇率与汇损快照；不能用当前汇率回算历史单 |
| `fee_percent_amount`、`fee_fixed_amount`、`settlement_amount` | 首次建单保存手续费与净入账快照，百分比手续费与净额按两位小数截断。支付入账使用 `settlement_amount`，重试沿用快照。法币费率为 100% 且固定费为 0 时，净入账为 0.00，支付成功仍写入 `order_paid` 流水。[D-92](decisions.md#d-92-法币渠道支持全额交易手续费) |
| `settlement_mode`、`settlement_days` | 法币订单首次建单优先保存该商户/渠道的独立起算方式与周期，空值回退商户默认，重试不重算。起算方式为 NULL 的历史单不补建结算记录。[未发货提醒](decisions.md#d-96-未发货提醒排除支付后起算的订单)排除 `immediate`，链上人工确认另看 `normal_status` |
| `reserve_percent`、`reserve_days`、`refund_fee_snapshot`、`chargeback_fee_snapshot` | 首次建单保存的保证金及反向手续费快照；重试不重算，历史反向手续费快照为 NULL 时沿用原渠道规则 |
| `refunded_amount` | 累计退款原币种金额，不是 USD |
| `checkout_customer_ip` | nullable VARCHAR(45)；保存已签名的商城结账 IPv4 / IPv6 快照。组合父单保存在 `order_snapshot`、子单继承。历史 `customer_ip` 仍记录入口请求地址、维持原广告转化用法，不用于补录或显示商城客户 IP |
| `accept_language` | 浏览器语言偏好列表，nullable VARCHAR(255)；统一建单入口最多保留 255 字符，避免请求头导致建单失败 |
| `shipping_state`、`shipping_city` | 美加新单保存两位大写州省或地区代码。收款链接按 PayPal `admin_area_1` / `admin_area_2` 语义保存省州代码或名称、城镇名称。详见[收款链接地址规则](../doc/checkout-link.md#地址字段与-paypal-rest) |
| `shipping_zip` | 商户 API 优先取非空 `zip`，缺省时取 `postal_code`。两者均为空时，普通单及组合父单快照保存 `null`。接受最长 20 个字符的字符串，保留前导零。美国连写 9 位数字补连字符，加拿大常规邮编转大写并补空格，其他写法保留原有大小写。不回填旧地址。详见[地址校验](../doc/api.md#美加收货地址校验) |
| `pay_url`、`wp_order_id`、`transaction_id` | 远端收银台链接、WordPress 订单 ID、网关交易号。缺少 `pay_url` 的本地单可能需要补建远端。加密单的 `pay_url` 为本站 `/payment/{token}` |
| `payment_link_token`、`send_mail`、`payment_link_sent_at` | 订单级付款链接与邮件意图/发送时间，不等同于 `checkout_links.slug` |
| `normal_status` | 正常履约阶段快照。链上异常款首次人工确认时，支付起算商户写入 `pending_settlement`，发货起算商户按物流事实进入 `paid` 或 `shipped`。币账实收和净额由独立账本记录。法币订单继续按结算和物流推导，旧单保留人工完成记录 |
| `gateway_status`、`gateway_status_updated_at`、`gateway_status_version` | 最近接受的标准化网关状态、网关事件时间及本地递增版本；用于区分网关事实和订单主状态，并防止旧回调或查询结果覆盖新事实；新增列不回填历史事件 |
| `paid_at`、`failed_at` | 首次支付/失败时间；插件支付时间按 UTC 解析后转系统时区，首次写入后不覆盖 |
| `pending_status_query_count`、`pending_status_last_queried_at` | 定时补查已领取次数（默认 0）和最近领取时间（默认 NULL）；创建满 30/90 分钟各一次，最多两次，调用网关前原子递增，失败也计次；手工查询不占用 |

金额计算应保持十进制字符串/bcmath；数据库金额多为 `decimal`，模型用相应 decimal cast。远端 JSON 或现存风控部分代码有 float 转换，不应据此将账务计算改为浮点运算。

网关建单或明确的商品准备失败后立即返回；后续同商户订单号重试仅对无链接、未收款的 `pending/failed` 订单沿用原渠道补建。每次重新检查原渠道启用、未软删及商户授权，普通路由还检查原支付组有效、组内成员关系和当前风控；不合格返回 `NO_AVAILABLE_PAYMENT_METHOD`，即使存在其他可用渠道也不另选。指定渠道按保存 ID 及三个 URL 重新检查，不合格返回 `PAYMENT_METHOD_NOT_AVAILABLE` 或域名错误；不采纳新请求改变原模式、支付组、key 或 URL。

重试保留同一本地订单、付款 token、原始商品、应付金额、汇率、首次自动折扣、财务快照和远端引用，并复用 CREATE/COPY 此前已创建的商品。历史空 `payment_method_id` 仅补齐同一渠道关联，不产生新网关引用或财务快照。写入付款链接仍在订单行锁内核对当前引用/渠道；建单前及失败后重新检查收款、链接和状态，保留已得到的结果。支付创建、查询、日志和物流继续使用当前引用；兼容历史切换数据的旧回调/查询隔离、迁移 `2026_10_28_142012` 的可空引用/唯一约束及来源日志均保留。本次不新增迁移或批量改写历史数据。详见 [D-24](decisions.md#d-24-网关建单失败立即返回与原渠道重试)。

历史漏配汇损的专用纠错入口 `orders:recalculate-surcharge` 是修改汇率快照的显式例外：保留 `original_exchange_rate` 和手续费金额，更新实际汇率、汇损、订单折算字段及净入账；原币金额、原台账均不改。仅处理已入账无退款/争议订单，必须保留命令生成的新旧快照审计报告；余额由人工另记调整流水，历史统计按受影响日期补算。详见[汇损补算](../doc/order-surcharge-recalculation.md)。

商品数据分为四层：

- `order_items`：商户传入的原始明细及折算单价。
- `order_matched_items`：支付站点实际接收的明细、来源变体及自动创建信息。
- `site_products` / `site_product_variations`：按渠道同步的站点商品/变体快照，用于匹配与复制。
- `replace_keywords`：`COPY` 模式所用的商户商品名称替换规则。

`order_matched_items.product_name` 使用非空 `TEXT` 保存站点商品名称快照，避免站点商品名（`site_products.name` 最多 500 字符）或远端创建响应的长名称在建单时超出旧 255 字符列。原始 `order_items` 与 `checkout_link_items` 的名称长度和输入协议保持 255 字符。新增迁移 `2026_10_16_153313` 仅扩容匹配快照名称；如含超过 255 字符的名称（包括软删除记录），回滚会拒绝缩回旧列宽，避免截断历史数据。

### 支付方式进货单（2026-10-19，当前工作区）

`purchase_orders` 是独立的本地进货留档，不参与 `orders` 支付状态、商户余额或成交统计。通过 `payment_method_id` 关联支付方式，`created_by` 保留生成用户；两者的物理删除受外键限制，关系包含软删除记录。`order_no` 固定 19 位（`33` 加 17 位随机数字），`transaction_id` 为下单时间 `YmdHis` 加 20 位随机数字，各有独立唯一约束。

`ordered_at` 可设置；`paid_at` 为下单后 1 秒至 1 小时，`shipped_at` 为付款后 1–2 天，`received_at` 为发货后 3–5 天，均按系统时区保存模拟时间。`currency` 固定 `CNY`，`subtotal` 为商品明细之和，`total = subtotal + shipping_fee - discount`；默认运费/优惠分别为商品合计的 3%–8% / 10%–20%，允许手动编辑非负金额，优惠不超过商品合计。

`purchase_orders.perks_words` 为可空 JSON 数组，`null` 表示尚未初始化（包括迁移前的历史订单），空数组表示已初始化且不展示权益。生成进货单时不选权益词；启用的超级管理员首次打开采购页或详情页时，在事务行锁内从 10 个候选词中随机选取 4–8 个并保存，保持候选原有顺序且不重复。后续访问复用保存的数组，不重新随机；初始化不改变 `updated_at`、金额或商品快照。

`purchase_order_items` 保存商品名称（优先中文翻译）、SKU、USD 原价 `source_price = site_products.price_min`、人民币 `unit_price`、数量和行金额 `subtotal`；单价按 USD 原价 × 7 × 0.3 四舍五入两位小数。金额列为 `decimal(20,2)`，计算使用 bcmath，修改源商品不回写快照。商品物理删除仅将可空 `site_product_id` 置空；进货单物理删除才级联删除其明细，后台不提供删除入口。

采购页面沿用上述快照，图片和供需方资料没有额外保存快照：分别读取 `site_products.image_url` 和支付方式当前档案，商品关联不存在或图片地址不安全时显示占位。编辑运费/优惠后重新打开或刷新采购页面会显示最新金额；页面首次读取只初始化权益词。

采购订单详情的收货人/手机号使用档案 `legal_representative_name` / `legal_representative_phone`，收货地址取 `stock_addresses` 字符串数组中首个非空地址（无可用值时回退 `company_address`）。卖家联系人与供货商名称分别使用 `supplier_contact_person`、`supplier_name`，其他卖家资料同样读取当前档案；这些字段不是进货时的快照，修改档案后页面会变化。采购单尚无物流公司和运单号字段，详情页不从模拟时间推导物流单号。

### 应用自动折扣（2026-09-30，当前工作区）

`applications.is_auto_discount_enabled` 默认关闭，仅影响新订单。商户 API 可用 `auto_discount` 覆盖单笔开关，未传、`null` 或空串继承应用设置。开关不写入订单金额列。按折扣前应付金额、订单原币种计算：不超过 200 随机减 0.01～0.10，超过 200 随机减 0.01～0.50，以 0.01 为步长。极小金额缩小随机范围，至少保留 0.01 应付；金额不超过 0.01 时跳过。

`applications.is_logistics_tracking_enabled` 默认关闭，仅影响新订单。建单时拷贝到 `orders.logistics_tracking_enabled` 快照；补单与开关变化不回写旧单。轨迹启用门闩：系统 `logistics_tracking.available_drivers` 非空 ∧ 订单快照 true ∧ 商户已选可用 `driver` 且凭证齐全。快照 false 时跳过 register / Webhook 写入 / 异常边沿主动查；**无历史运单回填**，仅上线后新发货 register。超期未发货 TG 不看此开关。无独立商户「启用」开关。

系统配置 `logistics_tracking.available_drivers`（JSON 枚举，空=[]=平台关闭）由超管维护；商户在「物流跟踪」页选用驱动并配置 `base_url` / API Token / Webhook Secret / `webhook_token`。

物流异常天数也由超管在系统配置的物流跟踪分组维护：`logistics_tracking.stale_days` 默认 5、`logistics_tracking.no_delivery_days` 默认 15，均为 1–3650 的整数天，按连续 24 小时计算。保存清缓存，扫描和回调立即采用当前值；放宽阈值后已有时间异常由下一轮扫描重算。新增数据迁移 `2026_11_04_094301_add_logistics_anomaly_thresholds_to_system_configs` 与 `LogisticsAnomalySettingsSeeder` 仅补缺失配置、不覆盖已保存值，回滚保留配置；部署执行新增迁移即可，无需重跑全部 Seeder。

`logistics_anomaly_reason` 保留历史原因码 `stale_5d` / `no_delivery_15d` 以兼容旧数据，码中的数字不再代表当前阈值；展示读取配置，Telegram 事件携带触发时的天数。新增原因码 `delivery_failure` / `expired` / `provider_exception` 对应供应商异常主状态。换运单号清空旧 `tracking_*` 和三个异常字段（不影响插件 `sync_*` 的独立同步流程）；原发货时间仍沿用录入规则，未指定新时间时保留。

`orders.original_amount` 保存折扣前请求应付金额供幂等比较，历史订单为 NULL 时回退 `amount`；`auto_discount` 保存本次自动减免，默认 0，已包含在 `discount` 中。先验证请求公式和原始商品，再增加折扣、减少 `amount`，随后计算汇率、风控、手续费与结算快照。原始商品不变，商品匹配溢出折扣仍可叠加；补单与开关变化不重新抽取自动折扣。查询、通知与远端支付使用折扣后实际金额。

### 自动匹配商品的订单折扣（2026-09-30）

MATCH / VIRTUAL 的商品保留站点原价（折算为订单币种的两位小数单价）。尾件超额加入订单 `subtotal` 与 `discount`，同步更新两者的 USD 折算字段，`amount`、`converted_amount` 和结算金额不变。商户原始 `order_items` 保持原样；匹配后的 `subtotal` 对应 `order_matched_items`，因此可能不再等于原始明细之和。

补单按原始明细之和恢复目标小计，并从当前折扣扣除上一轮小计增量，再加入本轮超额，避免重试重复抵扣。新匹配结果将旧的独立 `matched_discount` 归零，网关 `discount_fee` 只发送 `discount`。不批量修改历史订单。

## 4. 状态、资金与审计

`Order::NEVER_PAID_STATUSES` 包含 `pending`、`failed`、`cancelled`、`expired`、`crypto_verifying` 和 `crypto_review`。`paidEver()` 取其补集，包含待结算、发货、完成、部分退款、退款、拒付、网关争议和人工争议审核状态。新增状态会影响风控和统计，必须同步审查这个口径。

订单主状态由 `OrderLifecycleService` 根据独立事实推导：支付后起算为 `pending_settlement`，发货后起算为 `paid/shipped`，只有真实结算记录 `settled` 才推进为 `completed`；部分退款等售后优先保留。`completed` 不阻止网关争议、退款或拒付。主动查询 `paid` 只更新支付事实，不擦除退款/拒付台账、人工审核或已完成结算，首次支付/失败时间不重置，也不重放首次入账或通知。详见 [D-29](decisions.md#d-29-订单主状态由结算与售后事实统一推导)。

定时补查使用 `orders_pending_status_sync_index(status, paid_at, pending_status_query_count, created_at)` 支持全平台到期扫描。新增迁移只添加补查字段及索引，历史查询没有可恢复的次数记录，既有订单从 0 开始累计，仍限最近 48 小时；不会按历史日志臆测已执行次数。回滚会删除补查计数和时间，生产优先前向修复，避免重新开放已消耗的补查机会。详见 [D-19](decisions.md#d-19-待支付订单按创建时间最多自动补查两次)。

| 表 / 模型 | 关键语义 |
|---|---|
| `merchant_balance_transactions` | 总余额及分类划转台账；分类划转 `amount=0`，由 `pending_settlement_change`、`frozen_change`、`pending_withdrawal_change` 记录去向，可提现变化为总额变化减三类变化。支付/结算分别使用 `order_paid:{order_id}`、`order_settlement:{order_id}` 唯一键 |
| `merchant_withdrawals` | 新申请 `uses_pending_balance=true`，占用 `pending_withdrawal_balance`；后台确认放款扣总额与占用，驳回只释放占用。旧记录 false，继续使用原冻结额，不回填 |
| `merchant_fund_freezes` | `order_id=NULL` 为固定保证金，否则为本单循环保证金；原额 `amount` 不变，`remaining_amount` 保存余额，旧 NULL 回退原额；`consumed` 表示已抵扣完。系统生成允许 `frozen_by=NULL` |
| `order_settlements` | 每订单一条结算审计记录，净额、剩余待结算额、实际保证金/可提现分配、起算/预计/实际结算时间；状态 waiting_shipment/pending/settled/cancelled |
| `order_accounting_tasks` | 新单状态事务内写入 paid/refund/chargeback 可靠待办；旧单新收到反向结果也保存 refund/chargeback 待办；仅本次首次确认收款可保存 paid 待办并沿用原即时入账，不补建历史收入和结算；按订单+类型唯一；含次数、重试时间、完成时间、脱敏错误和需人工处理状态。执行前校验商户归属；不删除审计记录 |
| `order_refunds` | 退款单：原币种 `amount`、USD `amount_usd` 等；同一订单允许多次部分退款 |
| `order_dispute_events` | 人工审核事件，`processing`/`closed`、冻结金额快照、到期与关闭原因。`final_action` 是拟定方向，不自行退款/拒付 |
| `order_dispute_event_replies` | 回复、操作人及凭证附件；不延长原审核期限 |
| `dispute_reply_reads` | 每条回复按查看账号记录 `read_at`，`user_id + reply_id` 为主键。启用迁移记录已有回复 ID 上限 `order_dispute.unread_reply_baseline_id`，此值不开放后台编辑。此前回复保留在时间线，不计未读。自己的回复不计未读 |
| `order_shippings` | 每订单最多一条未删除物流记录；含 WP 插件 `sync_*`，以及中性轨迹字段（`tracking_*`）与 `logistics_anomaly*`（Webhook / 异常边沿主动查 + 每日本地重算；与 WP sync 无关） |
| `order_shipment_syncs` | 商户网站物流回传批次；关联商户、子单或普通订单、应用、物流记录，保存本次业务 `payload` 快照、状态、尝试次数、下次尝试时间、最近错误、成功时间及 Telegram 提醒状态；组合单回传用父级原商户号定位，子商户号另存，见 [D-49](decisions.md#d-49-组合物流回传用父级原商户号定位订单) |
| `order_shipment_sync_attempts` | 每批回传的逐次 HTTP 请求结果；保存地址、鉴权头、HTTP 状态、响应、错误及请求时间，不保存应用 API 密钥；签名在实际发送时现算 |
| `order_events` | 插件事件归档，按系统订单号与外部日志 ID 去重，不驱动订单状态 |
| `order_gateway_status_events` | 网关 webhook/主动查询的标准化接收审计，记录商户、订单、网关尝试引用、来源、映射状态、事件时间、处理结果和白名单摘要；不保存凭证或完整客户 body，不等同插件日志 |
| `order_notification_attempts` | 商户回调每次尝试的请求、响应、结果、下次重试时间 |
| `ad_conversion_attempts` | 按订单/广告平台/尝试编号记录转化发送与重试 |
| `logistics_import_tasks`、`logistics_import_task_records` | 批量物流导入任务及逐行结果 |

售后页面的 `after_sale_*` 是 `OrderAfterSaleService` 查询时派生的只读属性，不是新增数据库列。退款展示时间优先取本订单、同商户 `order_refunds.created_at` 的最大值；普通拒付取同单同商户 `chargeback` 本金流水最早的 `created_at`（零本金也有效），已退款后转拒付复用退款展示时间。缺少本地记录时只读取当前 `gateway_reference`、`outcome=accepted` 的对应状态审计，优先用 `gateway_updated_at`，空值用该审计的接收时间；仍无依据则显示未记录，不用订单创建或更新时间推断。列表排序与时间筛选使用同一表达式，时间按系统时区展示；原统计继续按真实退款单和拒付流水归日。

售后列表的付款成功范围直接比较首次 `orders.paid_at`，不要求订单当前仍为 `paid`；后续退款或拒付仍使用原付款时间，NULL 不回退订单创建或更新时间。退款范围复用上述最后一次退款展示时间，拒付列表可单独按该范围筛选退款转拒付订单；无退款时间的普通拒付不命中已启用的退款范围。付款、退款和拒付范围分别包含起止时刻，可取条件交集，不改变底层时间快照。

拒付展示费用优先取同单同商户 `chargeback_fee` 实扣流水的扣款合计；有拒付本金凭证、无费用流水时为已记账零费用。尚无凭证时按订单 `chargeback_fee_snapshot` 展示待记账金额，NULL 回退订单原渠道（兼容软删除及旧渠道代码），显式 0 保留。原退款金额及逐次手续费从退款单展示；页面读取不补记账、不改余额、快照或审计记录。详见 [D-66](decisions.md#d-66-售后订单独立列表与退款转拒付展示时间)。

物流导入任务表的两个文件名语义不同：`original_file_name` 是商户上传时的本地文件名（2026-10-22 起记录，历史数据为 NULL，展示时回退 `file_name`），`file_name` 是 OSS 上的保存名（Filament 随机串）。`started_at`/`finished_at` 记录解析起止，仅用于识别 worker 中断与审计，不在界面展示耗时；`status=processing` 且 `started_at` 超过 30 分钟按中断处理。任务表只存汇总数，逐行结果一律查明细表。记录保留 90 天，由 `logistics-imports:prune` 每日分批物理删除任务及其明细（含已软删任务）。

物流导入明细通过[增量迁移](../database/migrations/2026_11_18_171052_add_merchant_order_no_to_logistics_import_task_records_table.php)新增可空 TEXT `merchant_order_no`，保存文件中的商户订单号原文；使用 TEXT 避免超长输入在批量入库阶段中断整个任务，逐行匹配前限制为 80 个字符，超长行失败且不截断匹配。历史明细保持 NULL、不回填。系统订单号与商户订单号至少填写一项，二者同时填写须匹配同一订单，查询始终显式限定任务商户；不改写 `orders` 的订单号或唯一约束。失败行 CSV 在既有列末尾追加 `merchant_order_no`，保留原列顺序并支持修正后重传。

商户网站回传批次与本地物流分开：本地改单覆盖原记录，每次启用回传的保存或手动推送创建新的业务快照。状态为 `pending/processing/retrying/success/failed/superseded/paused`；出现新版本后旧待发、待重试或暂停批次停止投递。`next_attempt_at` 同时作为处理租约到期时间，`processing` 超过两分钟可由调度回收；含首次最多 5 次请求，尝试表按批次与尝试编号唯一。终败的 `alert_status` 从 `pending` 转为 `sent` 或机器人不可用时的 `unavailable`；Telegram 失败或限流保留 `pending`，`next_alert_at` 延后 5 分钟；到期时间参与提醒扫描索引，避免长期失败商户占住候选。两表保留审计记录，外键使用限制删除，和 WP 插件的 `order_shippings.sync_*` 无关。

余额可为负；可提现 = `balance - frozen_balance - pending_settlement_balance - pending_withdrawal_balance`。商户显示的待出款由 `pendingWithdrawalBalance()` 将新待出款加旧待审核提现合计；`reserveBalance()` 将原冻结额减去这部分旧提现。两者按读时归类，不改历史余额或流水，且保持总额 = 待结算 + 保证金/冻结 + 可提现 + 待出款。列表使用 `legacyPendingWithdrawals` 的预聚合避免逐行查询。

结算及锁定天数按 N×86400 秒计算。发货周期取首次有效物流录入时间与支付时间中较晚者，不采用可补填的发货时间；起算后修改运单不重置周期。实际结算事务同步推进正常订单完成，保证金释放时间独立，售后不撤销原结算审计。循环保证金基数为当次结算净额，金额 bcmath 截至分；锁定天数为 0 时不冻结。新结算 `due_at` 和冻结 `release_at` 使用 DATETIME，支持较长锁定期，避免 MySQL TIMESTAMP 的 2038 年边界。迁移不批量修正旧订单状态或余额；`settlement_mode=NULL` 仍不补建结算记录，存量新结算订单仅随新事件或到期处理按原快照推进。金融审计已产生后，新增结算/可靠待办/网关接收审计相关迁移会拒绝破坏性回滚，应使用前向修复。

迁移 `2026_11_06_102253_add_gateway_status_tracking_to_orders` 新增正常阶段及网关事实字段，并创建接收审计表。新字段可空或有默认值，不批量回填订单；审计 `merchant_id` 有意无外键，避免持订单锁时反向锁商户，写入服务显式限定商户。`order_id` 限制删除；已有审计时迁移拒绝回滚删除。接收审计保留重复、过期、冲突等处理结果；业务幂等由可靠待办和资金流水约束保证，不把同状态永久去重当作网关事件顺序。

退款/拒付本金优先消耗本单待结算和循环保证金，其余及额外手续费扣可提现。原交易手续费不返还；固定保证金、其他订单专属金额、待出款不自动挪用。人工争议对新单只追加扣除本单待结算/循环保证金后尚未保护的部分，避免重复冻结；旧事件的冻结金额快照保持原值。金融审计表不能套用普通配置表的删除策略。

全额退款转拒付保留 `orders.refunded_amount`、`order_refunds` 及原退款费；新增 `type=chargeback, amount=0.00` 的结清凭证，仅 `chargeback_fee` 扣除额外费用。零费用仍有结清凭证，不能把“拒付本金必须为负数”作为已完成拒付的判据；现有 `hasChargebackLedger()`、反向待办及待入账筛选统一按凭证存在性判断。转换不再次计入收入或消耗结算/保证金分类；部分退款仍需人工核对。统计原退款金额保留，转换当天拒付笔数增加 1、拒付新增本金为 0，手续费不计入拒付本金。详见 [D-62](decisions.md#d-62-全额退款后转拒付仅补扣拒付费)。

部分退款经人工确认转拒付时，从该单实际入账扣除已记账退款本金，拒付费另计。历史扣减以实际流水核对。详见 [D-78](decisions.md#d-78-逐笔退款按实际入账封顶)。

`gateway_refunds` 按支付渠道家族、正式或测试环境、渠道退款号的 SHA-256 摘要唯一，另对订单与退款号的摘要加唯一约束。PayPal JS 与 REST 共用渠道家族。不同收单账号碰巧使用同号且本地无法区分时，冲突保存在 `gateway_refund_conflicts` 供核对。`order_refund_id` 唯一关联已记账退款；待处理或审核中的凭证参与出款、保证金释放和结算检查。

`order_refunds.amount` 是原币退款额，`amount_usd` 是该笔退款折合美元的金额，`principal_deducted_usd` 是实际扣除的美元本金，`fee` 是另扣的手续费。历史记录新列为 NULL，旧扣款按原退款记录及本金流水核对。实际入账以该订单的 `order_paid` 台账为准。


### 付款网关原文与付款人快照

`gateway_webhook_receipts` 保存来源付款站、投递 UUID、渠道事件或补查对象、来源时间及平台接收时间。原始正文和允许归档的请求头加密，正文保留 SHA-256。平台按付款插件的投递 UUID 幂等；渠道重新投递同一事件会产生另一份收件。未核实归属的收件保留为空，对应订单的商户取自本地实际付款子单。

`payment_payer_snapshots` 按来源收件唯一，每次来源独立留存。渠道身份、邮箱、电话、地址和卡指纹使用加密列；`field_sources` 记录实际字段路径。PayPal 钱包邮箱、Stripe Checkout 联系邮箱和 Charge 账单邮箱分列。付款账户地址、账单地址、收货地址也分列；未返回的字段为 NULL。入账金额继续取既有账务记录。见[字段和接收边界](../doc/wordpress/s-system-payment-status-notify.md#付款用户资料归档)。

### 拒付预警

迁移增加以下独立记录及两项可分配权限。原订单状态、结算和退款台账沿用现有表。

| 表 | 关键语义 |
|---|---|
| `chargeback_provider_accounts` | 驱动加外部账户标识唯一。平台账户的 `owner_id` 为空，商户级管理员可拥有自己的配置。账号共用一份加密凭证与时区，`enabled` 是账号总开关，`services` 保存独立开启的服务代码；空数组表示全部服务停用。关闭服务不删除绑定或预警。 |
| `chargeback_channel_bindings` | 账号、服务、外部收单标识与本地支付方式的关联。标识按精确值摘要查找。用 `valid_from <= paid_at < valid_until` 区分历史区间，结束绑定保留原记录。 |
| `chargeback_provider_settings` | 按账户、服务和远端设置编号保存观察到的注册状态。注册状态与本地支付方式绑定独立。 |
| `chargeback_alerts`、`chargeback_alert_events` | 按账户、服务和外部预警编号幂等。记录原交易金额和币种、案件金额和币种、匹配、远端状态和反馈。事件只保存白名单字段，不保存原始报文、签名或完整卡号。 |
| `order_chargeback_references` | 保存人工从收单记录核实的 ARN，绑定订单、真实商户和当前网关尝试引用。相同 ARN 多候选转人工。 |
| `chargeback_alert_feedback` | 保存人工提交、结果和重试时间。结果未知时等待远端反馈或补查核对，保留本地审计。 |

新迁移不生成历史订单或资金记录。配置和审计产生后拒绝回滚删除。

## 5. 收款链接与域名

| 表 | 语义 |
|---|---|
| `merchant_domains` | 商户域名、Cloudflare 自定义 hostname/证书状态，未删除 `host` 全局唯一 |
| `checkout_links` | 商户可重复使用的收款配置；关联应用、支付组及可选商户域名，支持固定/范围金额、支持国家、说明等；`auto_redirect` 默认 true，控制建单后自动跳转或展示付款链接 |
| `checkout_links` | 商户可重复使用的收款配置；关联应用、支付组及可选商户域名，支持固定/范围金额、支持国家、说明等。`link_name` 是商户**内部标识**（后台列表/搜索用，不展示给客户），与对客展示的 `title` 分工不同，两者均必填 |
| `checkout_link_items` | 链接预设商品；实际下单时转换为 `order_items` |
| `orders.checkout_link_id` | 订单来源追踪；一个链接可以产生多笔订单 |

链接的 `slug` 在未删除记录中唯一；每次公开下单生成新的商户订单号，不能把 slug 或客户邮箱作为跨提交固定幂等键。自有域名是否可用由 `MerchantDomain::isReady()` 和 `CheckoutLink::allowedHosts()` 配合判断。

## 6. 汇率与统计派生数据

- `exchange_rates`：当前汇率，`base_currency + target_currency` 唯一；下单汇率数据源。
- `exchange_rate_histories`：追加式历史展示数据，不参与下单金额计算。
- `order_daily_stats`：按 `stat_date + merchant_id + application_id + payment_method_id` 唯一；渠道 ID `0` 表示未知维度，刻意不设渠道外键，避免删除渠道改写汇总维度。仪表盘全部交易指标由此表读取，余额另读商户当前值。
- 代理统计在读取时按商户当前 `owner_id` 分组。平台直管及没有商户级管理员归属的历史记录归入“平台直管”。商户转移代理后，历史统计随当前归属展示。
- `order_stats_runs`：每个统计日的执行完成记录；`rows_written=0` 表示已算但无交易，与未运行区分。`metrics_version` 默认 1 保留旧执行事实，新聚合版本为 2；旧版本日期需重算才具备新计数字段，不清空旧记录。

| 指标 | 归日时间 | 金额口径 |
|---|---|---|
| 创建订单数 `created_orders` | `orders.created_at`，排除软删除 | 仅计数，含待支付、失败、取消与过期 |
| 未支付终态 `unpaid_terminal_orders` | failed 按 `failed_at`，缺省创建日；取消/过期按创建日 | 仅计数，排除 pending；与 `paid_orders` 相加作为成功率分母 |
| 支付成功 | `orders.paid_at`，旧数据为空时回退 `created_at` | `converted_amount`，含曾支付成功的后续状态 |
| 支付失败 | `orders.failed_at`，旧数据为空时回退 `created_at` | `converted_amount`，只数 `failed` |
| 退款 | `order_refunds.created_at` | 实退 `amount_usd`，当日订单数去重 |
| 拒付 | 拒付本金流水 `created_at` | 本金流水金额绝对值，不含拒付手续费 |

按系统时区分日；商户展示时区不改变分桶。汇总可重算，每日事务内删除旧桶再插入新桶，并一并记录执行结果；超出滚动窗口的历史修正需按受影响日期补算。

迁移 `2026_11_03_214235` 只增加两项计数列和执行版本列，不自动重算历史或修改订单/资金。新版聚合把每日数据与执行版本 2 在同一事务提交。仪表盘订单数按创建日、成交额按支付日，跨日付款时两张趋势图不要求同一天单量与金额对应；退款/拒付不重复增加支付成功率的分母。所选窗口的交易商户数为 `paid_orders > 0` 的商户去重数。

## 7. 唯一约束与迁移

软删除表使用生成列：有效记录映射原值，删除记录映射 NULL，再建唯一索引。不要简化为 `(业务键, deleted_at)`；MySQL 对 NULL 的唯一性处理不能达到同样效果。

| 约束 | 当前含义 |
|---|---|
| `orders.order_no_uniq`、`payment_link_token_uniq` | 未删除订单的系统号/付款 token 唯一 |
| `orders.gateway_order_no` | 非空网关尝试引用在全表唯一；NULL 兼容未切换和历史订单，软删除不释放已保存引用 |
| `order_events.order_no_log_id_uniq` | 有效日志按 `order_no + gateway_order_no + external_log_id` 唯一；原始及历史尝试的来源为空字符串，跨渠道相同外部日志 ID 不相互覆盖 |
| `orders(merchant_id, merchant_order_no_uniq)` | 商户内有效订单幂等 |
| `payment_methods.method_code_uniq` | 有效渠道代码全局唯一，已由 2026-09-21 迁移替换早期商户内唯一规则 |
| `applications.app_id_uniq` | 有效应用 ID 全局唯一 |
| `payment_groups(merchant_id, group_key_uniq)` | 商户内有效支付组键唯一 |
| `order_shippings.order_id_uniq` | 每订单仅一条有效物流记录 |
| `telegram_bots.merchant_id_uniq` | 每商户仅一条有效 Telegram 配置，快速绑定与自建模式共用 |
| `telegram_bots.user_id_uniq` | 每名管理员仅一条有效 Telegram 配置，且不与商户配置混用 |
| `telegram_binding_requests.merchant_id`、`target_user_id`、`token_hash` | 每商户或每名管理员仅保留一个当前绑定请求；令牌摘要全局唯一 |
| `order_shipment_sync_attempts(order_shipment_sync_id, attempt_number)` | 同一物流回传批次的尝试序号唯一，不同物流快照各自计数 |
| `order_dispute_events.order_id_active_uniq` | 仅 `processing` 状态参与，同一订单最多一个处理中审核事件 |
| `merchant_balance_transactions.idempotency_key` | 自动资金动作幂等；允许人工动作无幂等键 |
| `merchant_payment_methods(merchant_id, payment_method_id)` | 渠道分配不重复 |
| `merchant_payment_settings(merchant_id, payment_method_id)` | 商户渠道财务配置不重复 |
| `order_settlements.order_id`、`merchant_fund_freezes.order_id` | 本单最多一次结算及一笔循环保证金，固定保证金的 NULL 不参与限制 |
| `order_accounting_tasks(order_id, type)` | 状态重放不能重复创建同类可靠记账任务 |

迁移存在 `IF`、`CONCAT`、带排序的 `GROUP_CONCAT` 等 MySQL 特征；`phpunit.xml` 目前仍使用 SQLite 内存库，测试兼容性需单独核验。不要仅根据初始建表迁移推断最终约束。2026-10-28 的订单和事件日志网关引用迁移在已有非空尝试引用时拒绝回滚，避免丢失远端定位及日志来源；生产优先前向修复。

新增数据结构同时检查：模型 fillable/casts/关系、权限与租户范围、现有数据回填、索引、删除策略、相关 FormRequest/Resource 和测试。种子顺序见 `DatabaseSeeder`，商户角色创建前必须已存在权限记录。

`Application::api_key` 及部分邮件/广告凭证依赖 Laravel 加密 cast；沿用原 `APP_KEY` 才能读取已有数据。文档与测试样例只用占位凭证。

## 8. 新版区块链收款基础（当前工作区，待集成）

用户已授权开始开发。新增迁移 [支付类型](../database/migrations/2026_11_11_165602_add_blockchain_payment_types.php) 为 `payment_method_config_maps`、`payment_methods`、`orders` 增加 `payment_type`（默认 `fiat`）；订单、支付方式及模板实例保存后禁止修改类型。后台支持类型 Radio 与分类型 JSON 配置；第七批已接统一建单，只有 `CRYPTO_CHECKOUT_ENABLED` 及依赖开关全部开启时才能选择链上渠道，默认关闭。

[基础表迁移](../database/migrations/2026_11_11_165602_create_crypto_payment_foundation_tables.php) 定义以下五张表，未在业务库执行：

| 表 | 当前数据与约束 |
| --- | --- |
| `crypto_addresses` | 商户、订单、渠道、网络、已校验地址及派生源指纹／索引、起扫高度；规范化网络地址哈希全局唯一，源指纹＋索引唯一，不按软删除释放 |
| `crypto_payment_requests` | 一个地址只绑定一个请求；网络／资产／精度、应付／服务费／净额、JSON 报价及有效期；初始 `preparing`，同一订单可保存历史请求，首次请求幂等，显式重新报价创建后继请求；新增可空唯一 `replaces_request_id` 保证一个旧报价只有一个直接后继 |
| `crypto_chain_events` | 同一网络＋规范化交易哈希＋事件位置生成唯一哈希；记录数量、区块、时间和核验／确认／重组状态，已接 EVM／UTXO／TRON 内部核验器，真实链联调未完成 |
| `crypto_asset_balances` | 商户＋网络＋资产唯一；总数量、占用数量默认 `0`，与现有商户法币字段隔离 |
| `crypto_ledger_entries` | 当前仅支持订单净额收入；订单及幂等键唯一，保存实收、费用、净额、前后余额与费用快照；取款另记 `crypto_withdrawal_events`，保留本表订单收入唯一约束；人工调整仍待实现 |

数量用 `VARCHAR(78)` 保存规范化无符号十进制整数字符串，应用层校验不超过 uint256，并使用 bcmath；不能按字符串大小判断金额或直接用数据库数值 SUM 聚合。中间报价使用精确分子／分母，最终取整。`CryptoQuoteService` 的 v1 规则为应付向上取整、百分比和固定 USD 费折币合计向上取整，保存舍入版本，不受全局 `bcscale` 设置影响；见 [D-33](decisions.md#d-33-新版区块链基础分阶段接入与精确账务)。

`CryptoBalanceService` 按商户 → 订单 → 请求 → 事件 → 资产账户顺序加锁并在事务内入账，核对事件归属、确认、时窗、起扫高度及核准数量；异常／多付／迟到款拒绝自动入账。存在待核验／确认／审核收件或未完成核验／确认的有效事件时也拒绝入账，不能只累计已确认部分后忽略其他转入。一单正常收入只允许一次，多请求不能重复增加余额。该服务自身只处理独立账务与请求入账标记；第六批由 `CryptoSettlementService` 在外层同一事务中再写订单付款事实及首次商户通知。真实链联调与 MySQL 竞争验证仍是开放收款前提。

模型实例更新禁止重写地址、请求绑定与报价、已记录事件身份／金额及账务流水，审计关联外键删除采用 RESTRICT。未添加数据库触发器；直接 SQL 或绕过模型事件的批量写入不属于允许的业务入口。迁移 `down()` 会删除新增表和类型列，已有审计数据后属于破坏性回滚，生产优先向前修复。

第二批迁移 [公钥源与地址分配](../database/migrations/2026_11_11_171059_create_crypto_public_accounts_and_allocations.php) 新增 `crypto_public_accounts` 和 `crypto_address_allocations`，并为 `crypto_addresses` 增加可空且唯一的 `crypto_address_allocation_id` 外键。源指纹使用链族＋BIP32 chain code／压缩公钥的规范身份，不按标签、资产、渠道或主测试网络拆独立计数；全局技术表不作为商户 Resource 暴露。计数默认从 2 开始，0／1 留作本地恢复校验，消耗后不可回退。五类链上收款都在预留派生索引的事务内冻结 `derivation_block_height` 和 `derivation_block_hash`。创建报价时分别复制到永久地址的 `scan_from_block` 和报价快照的 `derivation_block_hash`。TRON 另保存 [`derivation_block_time_ms`](../database/migrations/2026_12_09_222558_add_derivation_block_time_to_crypto_address_allocations.php)，按派生区块的毫秒时间查询。升级前缺失的字段保持空值。已预留的地址重试时沿用原始起点。旧预留缺少区块哈希且尚未生成报价时从高度 0 补查。分配记录按商户隔离，分配键及源＋索引唯一，派生地址哈希唯一，保存网络／资产和只读配置快照；预留提交后，服务端按快照中的网络、公钥和恢复地址在本地派生。旧的待派生记录复用原分配键和索引，已派生记录直接使用原地址。

`PaymentMethodConfigMap.fields` 新增受控 `type`（文本／下拉）、`options` 与 `default` 元数据，旧模板缺类型继续按文本渲染。五类初始模板由专用 `CryptoPaymentTemplatesSeeder` 补缺，不覆盖旧模板、不创建支付方式。本次未在业务库运行 Seeder；在隔离环境完成所需新迁移后，可执行 `php artisan db:seed --class=CryptoPaymentTemplatesSeeder --no-interaction` 准备模板。它不替代 Tatum 凭证、系统报价参数或实际钱包恢复验收。

第三批迁移 [订阅与回调收件箱](../database/migrations/2026_11_11_191318_create_crypto_monitors_and_webhook_receipts.php) 新增两表，并为请求增加可空 `current_monitor_id` 外键：

| 表 | 当前数据与约束 |
| --- | --- |
| `crypto_address_monitors` | 请求内代次唯一，回调 UUID 全局唯一，远端订阅 ID 可空且唯一；冻结商户／请求／地址、网络／环境、TTL、API Key 指纹与回调 URL。记录准备、创建、激活、失败、取消、冷地址状态和重试时间，保留历代订阅审计和旧补查字段；地址补查完成后更新 backfill 检查点，停止写 cold_scan 证明 |
| `crypto_webhook_receipts` | 按商户、监控代次保存请求绑定、body 摘要、规范化交易哈希、白名单线索、验签模式和处理状态；监控 ID＋摘要唯一。原始 body、签名及任意客户端字段不存库。该去重只针对投递，经济事件仍由链上事件表判定 |

模型禁止删除监控与回调证据，禁止改写代次身份、已有远端订阅 ID、激活期限和回调证据，外键采用 RESTRICT；当前请求指针不使旧代次失效。到期退订在核对远端身份后取消，历史功能关闭时不自动退订；成功取消的事务内保存第 3／7 天计划。API Key 与 HMAC 现从加密 System Config 读取，不存渠道 JSON；指纹用于阻止换 Key 后误认远端状态。

[配置数据迁移](../database/migrations/2026_11_12_163459_add_crypto_defaults_to_system_configs.php) 随普通 `migrate` 补齐七个 `crypto.*` 配置，并填充旧 Seeder 留下的 `NULL`／空字符串。初值为上浮 `0`、报价 `3600` 秒、行情最大年龄 `300` 秒、订阅 `7200` 秒、覆盖对象 `{}`、恢复次数 `3`、历史扫描健康门槛 `300` 秒。已有非空值（包括恢复次数 `0`）和元数据保留，更新在同一事务内提交并逐项失效缓存；回滚保留所有配置。`CryptoSettingsSeeder` 同步采用这些初值，仅补缺。后台保持上浮比例的十进制字符串和订阅覆盖对象校验；缺失／非法参数仍拒绝相关操作，不增加运行时兜底。具体键与部署步骤见[方案第 6.8 节](blockchain-payment-plan.md#68-当前第三批代码的落地边界未开放收款)。已有环境不需为这七项执行可能重设其他配置的总 Seeder；权限与支付模板仍单独初始化。

第四批 [核验跟踪迁移](../database/migrations/2026_11_11_193729_add_verification_tracking_to_crypto_webhook_receipts.php) 只为收件表增加 `verification_attempts`（默认 0）、`last_checked_at`、`next_attempt_at`、`last_error_code`（均可空）和状态＋下次时间索引。原始投递证据继续不可变；状态为 pending／confirming／verified／ignored／review，最后三者不由正常调度持续轮询，review 留待审核入口实现。迁移 down 会丢失核验重试审计字段，生产优先向前修复。

2026-11-18 的核验优化沿用这些字段，不新增迁移。同商户、同请求、同交易且在本轮 RPC 前已存在的待处理收件共用观察结果，各自的 `verification_attempts` 记录参与次数；不同 body 的摘要、线索及来源保持不变。之后新到的收件不复用旧观察。未完成收件在 48 次观察或首次接收后 24 小时转 `review`／`verification_exhausted`，清空下一次时间，并将尚无其他复核原因的请求设为同名复核；零次、积压超时收件仍允许首次核查。新一轮地址补查确认成功或判定无收入时，可更新先前因耗尽预算而停止的收件结果；其他复核原因不被覆盖，请求仍须人工处理。该规则最初覆盖所有收件。自 2026-12-11 起，按时足额入块、仅等待确认的收件改按 [D-93](decisions.md#d-93-区分报价入块期限和确认等待时间) 持续跟踪。

[确认进度迁移](../database/migrations/2026_12_11_113438_add_confirmation_targets_to_crypto_webhook_receipts_table.php) 在收件上保存本次核实的入块高度 `confirmation_block_height`、目标高度 `confirmation_target_height`、确认数 `observed_confirmations` 和连续失败次数 `confirmation_failures`。目标高度等于入块高度加冻结的最低确认数减一。旧收件的空高度由后续核验补全。`confirmed_at` 是系统核实达到门槛的时间，`block_time` 用于判断报价是否按时。

[订单回填](../database/migrations/2026_12_11_113458_backfill_crypto_order_review_states.php) 将未支付且已有复核事项的待付款或过期链上订单标为 `crypto_review`，有部分来款或确认进度的待付款订单重新进入结算评估。余额和历史复核原因保留原值。存在在途新状态时，回滚会中止以保护这些订单。

[订单列表](../app/Filament/Resources/OrderResource.php)的「待审核」计数和筛选只看 `orders.status = crypto_review`。「已入账待复核」是独立筛选项 `crypto_credited_review`，不写入订单状态。它匹配有付款时间和入账凭证、且至少一条报价处于 `review` 或 `review_reason` 非空的链上订单。

新准备请求的报价 JSON 增加公用配置快照与冻结的以太坊核验策略，确认数来自独立环境配置，缺配置不在消费时回填。公钥配置快照不得整体暴露到公开付款页。ETH 直接转入位置为 `native:0`，ERC20 为 `log:{全区块日志索引}`；发现规范链变化时保留原经济事件、撤销确认并标孤块，重新入块时同身份同金额可更新规范区块字段。金额冲突不覆盖原金额，转审核；第六批增加持续规范链检查，资金逆向调整和人工审核界面仍未接通。详见[方案第 6.9 节](blockchain-payment-plan.md#69-当前以太坊核验与收件消费第四批未开放收款)。

第五批未改表结构。`CryptoVerificationPolicy` 为 BTC／LTC 冻结 `utxo-canonical-v1`、TRON 冻结 `tron-solidified-v1`，除确认数外还保存 `genesis_hash`；EVM 继续原版本和字段。BTC／LTC 事件位置为 `vout:{输出索引}`，数量来自原始 uint64 字节；TRC20 为 `log:{交易内日志索引}`，不同网络不会与 ERC20 混同。三种策略继续使用同一商户／请求绑定及经济事件唯一约束，不新增法币流水，也不自动改变请求的 preparing 状态。完整范围、失败限制与归档要求见[方案第 6.10 节](blockchain-payment-plan.md#610-btcltc-与-trc20-核验第五批未开放收款)。

第六批新增[历史与记账调度迁移](../database/migrations/2026_11_11_221155_add_history_tracking_to_crypto_payment_requests.php)，给请求增加可空字段：`history_to_block/hash/time` 保存连续游标，`history_recent_blocks` 保存最近 64 个连续哈希与时间，`history_checked_at` 仅在追平本轮链头时写入，`history_next_attempt_at/error_code` 支持有界补查重试；`review_reason` 保存异常款原因，`settlement_next_attempt_at` 支持可重跑的记账消费。新增网络＋扫描重试、状态＋记账重试索引。`down()` 丢失这些扫描／审核审计与进度，不能把它当作生产数据安全回滚。

历史发现复用 `crypto_webhook_receipts`，用 `signature_mode=history_rpc` 标明扫描来源，摘要由请求、交易哈希、区块哈希生成，不能把此来源当作 HMAC 验签通过。线索与当前请求的完整块游标一起提交，新的区块归属允许重新核验；事件经济身份仍全局唯一。新 EVM 请求增加 `verification_policy.internal_transfers=true`，内部价值转入使用 `trace:{路径}`，顶层仍为 `native:0`。旧报价缺少此能力时不回填不可变 JSON。

自动记账只接受已核验确认、足额、按时报价内的事件；持续历史新鲜度门槛已被下述地址补查方案替代，并在同一事务提交独立余额、收入流水、请求 credited 标记、订单付款事实和通知待办。`paid_at` 取付足的最后一笔链上时间；事件 `block_time` 和扫描时间在写入数据库前转换为系统时区，避免 UTC 对象写入无时区字段后被误读。请求状态另包含 partial／expired／review；迟到、超额、到期不足额及已入账后证据变化不会自动冲正或创建法币结算。已入账的异常仍保留原账，后续人工调整需独立审计设计。

本阶段只在 SQLite 内存测试库随测试执行迁移。独立 MySQL 的 DDL、锁竞争和并发压测仍待验证，不能将上述描述视为正式库已经部署。独立取款的实际结构见下方第八批；教程网页目标结构继续见[完整方案](blockchain-payment-plan.md)；只读派生边界见 [D-34](decisions.md#d-34-链上配置隔离与只读公钥地址分配)，本批订阅与验签边界见 [D-35](decisions.md#d-35-订阅代次回调线索与保守退订)。


2026-11-18 的[地址补查迁移](../database/migrations/2026_11_18_111740_create_crypto_address_checks_table.php) 替换持续扫描：

- `crypto_address_checks` 保存商户、订单、`kind`（day3/day7/manual/recheck）、`check_key`、首次取消／到期时间、请求人、状态、运行次数／失败次数、派发／开始／完成／重试时间、固定错误码和结果。唯一键 `(order_id, check_key)` 固定两轮计划；到期及商户订单索引支持有界调度。三次失败后保留 error，不再自动派发；分页续跑不算失败。任务身份与计划不可改写，审核记录不可通过模型删除。
- `crypto_payment_requests.history_query_state` 为可空 JSON，保存查询 UUID、固定起止高度、链头哈希与时间、阶段和分页位置。BTC 按高度查询，新进度省略 `from_time`，旧进度仍可续查。TRON 按时间范围查询，需要起始区块时间。旧 `history_to_*` 改为上次完整地址查询的链头，`history_checked_at` 为本轮开始时间；完成后不再设置下一次持续扫描时间，`history_recent_blocks` 不再维护全链窗口。交接开始时写入带唯一 `restart` 标记的待查状态，使更早的分页失效。`history_from_block` 保存最近完成查询的起始高度。带派生锚的 BTC 地址遇重组会从高度 0 扩大查询，并沿用扩大后的范围。
- 本地查询收件使用 `signature_mode=address_history` 和请求＋查询 UUID＋交易哈希摘要；不是 HMAC 通知。`crypto_address_monitor_id` 改为可空，允许从未订阅的历史地址核查；实际回调仍必须匹配真实监控。事件与独立账本唯一约束不变，不用地址余额差额记账。
- [`first_create_pending`](../database/migrations/2026_12_09_222552_add_first_create_pending_to_crypto_address_monitors_table.php) 对旧记录默认为 false。系统创建新监控时写入 true，首次向提供商创建订阅前置为 false。工作进程中断后按已保存的回调 UUID 核对订阅。
- `cancelled_at` 记录监控转为冷地址的时间。报价已不可付款时，成功退订或查实远端没有本代订阅都会登记该时间。整单最早的 `cancelled_at` 决定第 3、7 天的补查日期。`deploy.sh` 调用 `crypto:check-addresses --initialize` 幂等补齐缺少的计划。两轮都逾期时执行第 7 天，第 3 天记录 `covered_by_check_id`；恢复订阅不重置计划。
- 空数据可以回滚；存在补查审计或无监控的收件时，`down()` 在改表前拒绝，避免丢弃资金核查证据。生产保留数据向前修复。MySQL DDL／并发仍需在隔离 MySQL 验证，不能把 SQLite 回归当作生产迁移验收。

第七批新增[收款流程附表迁移](../database/migrations/2026_11_11_232321_create_crypto_checkouts_table.php)：`crypto_checkouts.order_id` 唯一，显式保存 `merchant_id/payment_method_id` 和不可改写的 `fee_snapshot`（约定百分比费率、固定 USD 费）；`current_request_id` 指向当前报价，`action/phase/status` 与 `requested_at/handoff_at/ready_at/next_attempt_at/error_code` 保存首次打开、重开和交接进度。新单的 `status=unopened`、`next_attempt_at=NULL`，首次有效的 `open` 会写入 `checking/allocate` 并刷新 `requested_at`。创建报价及更新当前请求指针同事务提交，中断后沿用已预留的派生索引和请求。请求表新增唯一可空自关联 `replaces_request_id`，旧请求、地址、订阅及收件全部保留。

`crypto_checkouts.preparation_failures` 按订单累计准备失败次数。第 4 次失败时写入 `status=failed`、`error_code=preparation_exhausted` 并清空 `next_attempt_at`。旧表只保存最近一次失败标记，[计数迁移](../database/migrations/2026_12_09_165930_add_preparation_failures_to_crypto_checkouts_table.php) 将带 `preparation_retry` 标记的订单记为 1 次，其余从 0 次起算。

链上订单继续保存原币种 `amount/original_amount`，折扣幂等不变；`exchange_rate` 等于 `original_exchange_rate`，汇损百分比／每单位汇损／总汇损均为零，`converted_amount` 仅为原始汇率 USD 参考值。现有 `fee_percent_amount/fee_fixed_amount/settlement_amount` 写零，`settlement_mode=NULL`，不表示商户净入账为零；币数量应读当前请求的 `due_units/fee_units/net_units`，已入账读独立账本。第八批提供独立余额、入账凭证和链上明细；第九批订单列表及详情已按资产展示，筛选汇总读取原凭证或最新接受／调整记录。

`crypto_payment_requests.quote_snapshot.markup_percent` 保存本次实际应用的上浮比例。USD 原币订单通过 ERC20 或 TRC20 支付 USDT 时，新报价写入 `"0"`。不改写旧报价、全局上浮配置或 `crypto_checkouts.fee_snapshot`。

第七批 webhook 持久化也按商户 → 订单 → 请求锁序执行，与重新报价、地址发布及资金入账串行核对。跨请求正常入账先检查同单其他请求的款项线索与新鲜完整覆盖，不能把两笔请求的数量合并配单。所有新增结构只在隔离 SQLite 测试库验证，生产 MySQL 迁移／锁竞争尚未实测；带审计数据的 `down()` 仍是破坏性操作。


第八批新增[取款与操作记录迁移](../database/migrations/2026_11_11_234945_create_crypto_withdrawals_and_events_tables.php)，不改变原订单收入唯一约束，不写法币资金表：

| 表 | 数据与约束 |
| --- | --- |
| `crypto_withdrawals` | 商户＋UUID 申请键唯一；资产账户、网络、资产、精度、本金、同币种费用上限、初始占用、目标地址与申请人不可改写。保存审核与核销人／时间／说明、实际同币种费用、未经链上验证的线下凭证编号。外键删除 RESTRICT；模型禁止删除和终态修改 |
| `crypto_withdrawal_events` | 商户、资产账户、申请、操作者，操作类型及前后状态，前后总额／占用、原因、人工凭证；申请＋操作类型唯一，模型禁止更新／删除，与余额及状态同事务提交 |

取款数量仍为 `VARCHAR(78)` 最小单位字符串，输入先校验币精度和 uint256 范围，运算只用 bcmath。申请占用 `amount_units + fee_limit_units`；审核通过保持总额／占用；完成扣 `amount_units + actual_fee_units`，释放全部本次占用，未用费用恢复可申请余额。驳回／撤销只释放占用。`crypto_withdrawals.reserved_units` 是申请时不可变快照，不是该申请的当前占用；待审核和已审核状态才仍占用账户。

锁顺序：入账沿用商户 → 订单 → 请求 → 事件 → 资产账户；取款先锁商户，再锁申请（处理时）和资产账户。同商户入账与取款以商户锁串行，申请余额判断在锁内执行；操作记录写入失败全部回滚。审核／核销平台账号权限和商户归属重新读取；同一请求键只有内容一致且同申请人时返回原申请，重复终态操作拒绝且不再扣款。已入账付款请求待复核、存在复核原因或事件失效／未核验／未确认时，该资产阻止新申请、审批和核销，仍可安全驳回或撤销。

收入凭证和取款操作日志分别审计，不把占用释放写成新的收入，也不把人工凭证标为链上确认。线下凭证编号不是经济事件唯一键；本期无链上出款核验及输出分配。`down()` 会删除这两张审计表，仅适用于可丢弃环境；有实际取款数据的生产库应保留审计并向前修复。MySQL DDL 和多进程锁竞争仍待独立环境验证。


### 第九批：异常款处理、冲正与欠额

[新增迁移](../database/migrations/2026_11_12_001838_add_crypto_payment_reconciliation.php) 不修改旧迁移，不移除原收入的订单唯一约束：

- `crypto_payment_resolutions`：商户、订单、报价基准请求、资产账户、操作人、商户＋UUID 唯一键、网络／资产、`accept/adjust/recheck` 类型、证据指纹及完整快照、费用快照、原收款／服务费／净额以及账户总额／欠额的前后值、当时占用和原因。模型禁止修改／删除，外键 RESTRICT。纯补查可没有资产账户，保存零金额快照，不产生收入。
- `crypto_asset_balances.debt_units`：最小单位非负字符串，默认零。冲正先消耗未占用余额，余数形成欠额，不破坏正在处理的取款占用。实际账面权益为 `balance_units - debt_units`；存在欠额时可申请金额为零，禁止申请／批准／核销取款。新收入、驳回／撤销释放的金额优先抵扣欠额。
- `crypto_ledger_entries` 和 `crypto_withdrawal_events` 新增 `debt_before_units/debt_after_units`（默认零），用于追溯收入或释放占用抵扣欠额。全部数量仍是 `VARCHAR(78)` 最小单位字符串和 bcmath，不用负数占用或浮点记账。

每单当前收款／费用／净额优先取最后一条 `accept/adjust`，没有人工处理时取唯一原始收入；`recheck` 不覆盖财务投影。不要把原收入与所有处理后的累计值再次相加。费用报表采用当前筛选订单的这个投影，按网络＋资产汇总；筛选的时间维度仍是订单列表提供的时间条件，并非财务期间发生额报表。原成交额与 `paidEver()` 作为曾支付历史保持不变，重组后不能以它们当作仍可支出的币额。

人工确认在商户 → 订单锁内重新读取全部报价、地址、事件和收件，所有地址均需新鲜完整覆盖，非孤块事件须已核验且确认。界面证据指纹必须匹配，不接受用户自行填写的入账金额。正常自动入账仍不合并不同报价；只有明确人工确认才汇总同一订单、同一网络和资产的历史地址。初次入账仍复用付款状态／可靠通知事务；后续冲正保留原 `paid_at` 和原收入，不伪造退款状态。

服务费按累计实际收款与冻结费率重算、只收一次固定费；有原收入时沿用原报价，否则采用最早有款报价。为保持非负净额，人工处理的费用上限为实收数量，全部收款失效时费用和净额同时归零；此选择在确认窗口展示。复原链证据时追加恢复差额。证据变化或重新补查后恢复待复核，重复指纹不会重复记账，重复 UUID 返回原结果。

生产 MySQL DDL／锁竞争尚未验收；迁移只在隔离测试库验证。含真实账务时不可通过回滚迁移删除上述审计记录。

## 组合付款数据演进（2026-11-13，当前工作区）

迁移只新增一个业务表 `combined_orders`，不创建子单草稿表；实际支付沿用 `orders`、物流、结算、审计和通知尝试表。定义见 [父单迁移](../database/migrations/2026_11_13_012113_create_combined_orders_table.php) 与 [关联字段迁移](../database/migrations/2026_11_13_012114_add_combined_payment_fields_to_orders_and_applications.php)。

| 表 | 新增或变更 |
|---|---|
| applications | 删除 `is_combine_payment_enabled` 和 `webhook_version`，不再配置组合付款或通知协议 |
| payment_groups | `is_combine_payment_enabled` 默认 false；`max_combined_amount` 为可空 decimal(15,2)，开启时须为正数，限制组合订单整笔 USD 总额，包含等于上限 |
| combined_orders 身份 | merchant/application/payment_group/可空 checkout_link 外键；系统号、原商户号、来源、币种 |
| combined_orders 金额 | original_amount、auto_discount、amount、converted_amount、paid_amount、paid_converted_amount、remaining_amount、remaining_converted_amount 均 decimal(15,2)；汇率 decimal(15,6) |
| combined_orders 快照 | exchange_snapshot / order_snapshot JSON；客户、商品、物流跟踪开关和建单信息，不保存应用 API Key |
| combined_orders 进度 | status、current_order_id、next_sequence、付款 version；current_quote JSON 只缓存当前报价（金额/渠道/版本/有效期），不是预生成子单 |
| combined_orders 链接及时间 | 不可猜 payment_link_token、checkout_host/origin、三个 URL、通知协议快照、邮件状态、首次/全部付款时间、到期时间及错误码。[expires_at 可空](../database/migrations/2026_12_25_132852_allow_non_expiring_payment_links_on_combined_orders_table.php)，NULL 表示建单时链接不设期限，已有截止时间保持不变 |
| orders | 可空 combined_order_id / combined_sequence；risk_reservation_status / risk_reserved_at；商户号及原生成列扩至 80；`webhook_version` 为 unsigned tinyint，普通单按建单时支付组组合开关保存 1/2，子单沿用父单版本 |
| order_notification_attempts | 可空 combined_order_id、event_id、event_version；沿用原尝试表保存逐笔付款时的不可变业务快照 |

父单系统号、token 唯一；未软删除的 merchant_id + merchant_order_no 通过生成列唯一约束；子单 (combined_order_id, combined_sequence) 唯一；通知 (event_id, attempt_number) 唯一。原 orders 生成列唯一约束保持，原号建单仍校验 64，物流上传允许 80。

后续付款的优先渠道复用 `current_quote.payment_method_id`（报价到期仍保留选择），没有报价时读取最近已付子单的 `payment_method_id`，按 `combined_sequence` 倒序并包含软删除历史。只有原渠道不符合本笔规则时才重选，不新增父单渠道列、不回填历史数据；已有未决子单仍由 `current_order_id` 限制为同一笔。

渠道日/月金额及当日笔数按 `orders.payment_method_id` 跨商户汇总，统计曾支付成功的订单，包括后来已退款或拒付的订单。金额取 `converted_amount`，按系统时区的 `paid_at` 归窗，曾支付成功但缺少支付时间的历史记录才回退到 `created_at`。真实建单在渠道行锁内复查成交数据。

人工收齐尾款保留原付款尝试。经查单仍为 `pending` 的子单在本地置为 `cancelled`，已失败、已取消、已过期的子单保留原状态。清空被替代子单的 `pay_url`，释放仍占用的风险预留，保留 `gateway_status` 和原交易引用。本地取消与网关仍待付可以并存。后续原渠道报告成功时，以 `combined_receipts.original_order_id` 关联原单，记录 `duplicate_paid_at` 和网关事件，不再累计实付。

尾款另记一笔 `orders.source=combined_receipt` 的真实子单，无付款站或渠道 ID，原币和 USD 取父单各自剩余金额，初始结算净额为零。仅平台代收对账后按实际净额建立结算。渠道和订单的成交统计排除这类子单，关联的真实支付独立统计。

- [combined_receipts](../database/migrations/2026_12_15_161436_create_combined_receipts_table.php) 每个父单、确认子单、被替代的原子单、关联的独立实付订单分别唯一。商户 ID 和流水摘要联合唯一。保存确认人、备注、两种金额、可选的私有凭证路径、平台入账与原子单迟到款时间。
- [combined_receipt_statements](../database/migrations/2026_12_15_161448_create_combined_receipt_statements_table.php) 属于受信任账单，流水摘要全局唯一，每笔只可绑定一条确认记录。两张表都按去首尾空白的原始流水号计算 SHA-256，匹配时再次核对商户、原文、币种和金额。已写入记录时阻止回滚删表。

新订单的 `risk_reservation_status`、`risk_reserved_at` 留空。已有预占标记的旧单沿用原有状态更新流程，例如收款后写入 `consumed`，未收款且明确取消或过期写入 `released`。新旧订单的额度和笔数都按成交数据计算，无需回填。见 [D-85](decisions.md#d-85-渠道累计额度和笔数仅统计已成交订单)。

`combined_orders` 只汇总法币子单。链上订单的 `combined_order_id` 留空，币数量写入独立的加密资产附表和账本。链上订单首次入账后的渠道成交额取 `converted_amount` 的原始法币汇率 USD 参考值，法币结算金额为零。

父单累计是已确认毛收款，不是净结算额；子单手续费与结算快照照常保存，父单不参与余额入账及成交统计。累计 USD 以累计原币折算差额分配舍入尾差。子单退款/争议保留曾收款事实，父单转 review；本功能不自动执行退款。

[Telegram 未发货提醒](decisions.md#d-97-未发货提醒排除已删除订单并核对组合付款进度)只统计 `orders.deleted_at` 为空的订单。组合子单还要求同商户的父单未软删除且当前 `status = paid`。超期时间从子单的 `orders.paid_at` 起算。

开关迁移到支付组使用 [字段调整迁移](../database/migrations/2026_11_14_143454_move_combined_payment_settings_to_payment_groups.php)：仅调整结构，不搬迁应用旧配置、不回填上限；测试阶段按新规则为支付组重新配置。回滚该迁移会移除组设置并恢复默认关闭的应用字段，不恢复历史值。组合父单始终保存 V2 通知快照，开关或上限的后续变更只控制新建。

通知版本通过 [订单快照迁移](../database/migrations/2026_11_14_172734_move_webhook_version_from_applications_to_orders.php) 从应用配置移到 `orders.webhook_version`：数据库默认 1，统一建单服务按支付组开关明确写入 1/2，组合子单取父单的 2。无旧配置回填或兼容读取；既有通知尝试仍沿用业务快照。回滚移除订单版本字段并恢复应用默认 1，不还原旧配置值。

回滚原关联字段迁移会移除关联和原开关，但保留 80 字符长度防截断。已有真实组合收款后应前向修复，不应通过回滚迁移删除父子关系或金融审计。

### 钱包配置导入

[钱包导入迁移](../database/migrations/2026_12_18_125956_create_crypto_wallet_bindings_and_imports.php)新增两张表，未修改公钥源计数、地址分配、报价或账务表。

- `crypto_wallet_bindings` 按渠道 ID 唯一，按 `ownership_scope + template_tag + environment + source_fingerprint` 再次唯一。商户渠道以 `merchant:商户ID` 为归属，系统渠道以 `user:归属管理员ID` 为归属。保存模板 ID、路径、脚本、按键排序的配置摘要、创建人、时间和绑定版本 1。渠道、模板、创建人外键限制物理删除。停用或软删除不释放绑定。原始公钥只保留在渠道现有的 `config` 中，后续报价继续使用原来的公开快照。
- `crypto_wallet_imports` 逐批记录操作人、已确认的归属、包版本、环境、时间、结果与条目摘要。成功时含指纹、模板、渠道 ID、绑定版本和新建或复用结果，与渠道一同提交。拒绝时在回滚后仅记录已校验的信息，无法解析的预览不保存任何条目。审计不保存源文件、验证码、备份、助记词或私钥。已产生数据的环境优先向前修复，执行迁移回滚会删除这两张表。

[来源指纹索引](../database/migrations/2026_12_19_032840_add_source_fingerprint_index_to_crypto_wallet_bindings.php)为非唯一索引 `wallet_binding_fingerprint_index`，供跨保管方冲突检查使用。既有归属联合唯一约束与历史绑定保留。主网导入锁定模板后检查整包各来源，不允许拆分给其他保管方。旧有冲突不自动合并、解绑或改账。主网配对复用钱包、站点及保管方对应的设备公钥，密封凭据仅在桌面 SQLite 的 `mainnet_devices` 中存放，删除单个来源不解除保管方绑定。

[主网开关迁移](../database/migrations/2026_12_19_031705_add_crypto_mainnet_switches_to_system_configs.php)在 `system_configs` 中补两个主网总开关、每项资产分别收款和归集的十个开关，以及全网 `crypto.sweep_paused`。均为 boolean 类型、初始字符串 `false`，升级保留已选值，回退不删除。急停缺失、格式错误也阻断归集。[平台自动归集迁移](../database/migrations/2026_12_22_120428_add_crypto_mainnet_platform_automatic_to_system_configs.php)补充布尔值 `crypto.mainnet_platform_automatic_enabled`，默认 `false`，回退保留。此键沿用原名，控制服务端对主网配对自动归集的许可，不能让 1.1.1 桌面钱包恢复自动归集。商户自有和系统级钱包都要求明确的设备授权。自动启动、补费和委托仍须本机确认。核查和归集不新增账本写入。

[后台授权迁移](../database/migrations/2026_12_22_234342_create_crypto_btc_xpub_authorizations_table.php)补充 `crypto.mainnet_merchant_checkout.<资产>` 五个布尔值，默认 `true` 表示跟随对应主网收款开关。首次迁移保留旧非空收款范围，不覆盖后台现有选择。旧归集配置不会产生授权。

`crypto_btc_xpub_authorizations` 仅保存手填 BTC 的收款授权。`scope` 绑定站点、商户、渠道、归属、模板与配置摘要，不保存原公钥。按 `payment_method_id / revoked_at / merchant_id` 建索引。[授权服务](../app/Services/BitcoinXpubAuthorizationService.php)锁定渠道行，重复授权幂等，变更保留被替代的记录。`granted_by` 仅迁入旧授权时为空，撤销写 `revoked_by` 和 `revoked_at`。运行时重新核对分配及指纹，授权变更和迁移回退保留历史。

### 钱包只读授权与地址版本

[第三阶段迁移](../database/migrations/2026_12_18_131736_create_crypto_wallet_access_tables.php)依赖[钱包配置导入](#钱包配置导入)的渠道绑定。下面三张表均在平台数据库中，设备端另用[本地 SQLite](../wallet/src/core/sync-store.ts)保存已核验的地址及同步进度。

| 表 | 数据及约束 |
|---|---|
| `crypto_wallet_devices` | 每次签发一条，关联操作者、绑定、支付方式和可选订单商户，外键限制物理删除。`binding_hash` 覆盖站点与授权范围。`assignment_id` 保存当时共享渠道的分配记录 ID，不建外键，商户自有渠道或仅凭历史地址授权时为空。重新分配产生新 ID，旧单商户授权无法沿用。平台主网渠道配对将 `merchant_id` 和 `assignment_id` 同时留空，商户自有主网归集设备固定本商户 ID 且不使用分配 ID。签发、兑换和每次请求均检查渠道归属。 |
| `crypto_wallet_access_logs` | 记录签发、兑换、读取、导出、撤销与自动失效的操作、操作者、渠道、可选商户及设备 ID、条数和时间。成功的签名请求将设备 ID 和随机值合成唯一的 `nonce_hash` 防重放。后台操作可为空。`update-check` 和 `update-archive` 记录通过设备验证的更新请求，条数为 0。事务提交后才读取发布文件，记录不能证明下载或安装成功。审计不保存配对码、令牌原文、动态验证码、设备私钥或请求正文。 |
| `crypto_wallet_changes` | 按绑定、订单商户和地址追加版本，`id` 用作条目版本。仅当新内容的 SHA-256 摘要与上一版不同时写入。`payload` 保存地址与付款请求引用、派生索引、地址、状态、入账和审核标记，以及已入账的链上交易证据。证据金额使用最小单位整数字符串。地址外键指向 `crypto_addresses`，不修改分配索引或账本。 |

[签发](../app/Services/CryptoWalletAccessService.php)使同一账号、渠道、商户的旧待用码失效，新码有效 5 分钟。[兑换](../app/Services/CryptoWalletDeviceService.php)在锁内清空 `code_hash`、写入设备公钥和 `token_hash`，归集授权替换该绑定的旧归集设备，对账授权仅替换同账号、同商户、同绑定的旧对账设备。主网只读和测试网设备的 `expires_at` 设为兑换后 30 天。两个凭证摘要列均可空且各自唯一。撤销时清空两个摘要并写入 `revoked_at`。判断有效性还须检查到期时间和当前授权范围。

1.2.0 的[批量配对](decisions.md#d-146-多币种一次确认与逐渠道配对)仍按渠道写入独立设备和审计。批量码的 `code_hash` 在计算摘要前加入固定的 `wallet-batch-v1` 前缀和换行，单项保持原格式。批量码无法通过省略渠道和授权方式的旧请求兑换。无新增表或字段。

[平台主网渠道迁移](../database/migrations/2026_12_22_113958_enable_channel_pairing_for_crypto_wallet_devices.php)保留设备外键，增加 `crypto_wallet_bindings.sweep_paused_at`。暂停写入暂停时间，作废待用归集码，保留有效设备。原归属人验证动态码和原设备后清除暂停时间并记 `resume-channel`。撤销清除设备的令牌和待用码。单商户对账设备独立。已有渠道设备、暂停状态或渠道版本时迁移拒绝回滚，避免删除审计历史或使旧配置重新生效。

[永久配对迁移](../database/migrations/2026_12_22_122254_allow_non_expiring_channel_devices_on_crypto_wallet_devices_table.php)允许 `crypto_wallet_devices.expires_at` 为空，增加选填的单行 `device_name`（最多 64 字符，仅供识别）。仅已兑换且具备明确手动或自动权限的在线主网归集设备（包括商户自有）使用空到期时间。配对码仍限 5 分钟，迁移撤销已有临时渠道授权和待用码。存在永久设备记录或设备名称时拒绝回滚。桌面侧用 `scope.timestamp = null` 表示永久配对，迁移恢复的未配对状态仍为 Unix 纪元起点。仅显式选择 `durationMinutes = "continuous"` 且满足永久配对条件时，运行中的本机策略才允许 `expires = null`。停签和退出会清除会话权限。

[归集模式迁移](../database/migrations/2026_12_22_120413_add_sweep_mode_to_crypto_wallet_devices_table.php)增加可空 `crypto_wallet_devices.sweep_mode`，系统级和商户自有的主网归集设备只接受 `manual` 或 `automatic`。其余配对为空。迁移撤销无明确模式的渠道授权，已有模式记录时拒绝回滚。渠道 `binding_hash` 是使用应用密钥生成的 HMAC，覆盖授权模式、绑定、期限及待用码或已兑换设备凭证。更换设备在签发时撤销该绑定全部有效授权和待用码，含单商户只读设备，写入 `replace-device` 审计。降级时立即撤销原自动授权。

[离线迁移](../wallet/src/core/migration-records.ts)在桌面 SQLite 增加 `wallet_imports(wallet, owner)` 与 `imported_transfers(id, wallet)`。前者保存钱包和原保管方摘要，后者标记不可用于新机试转的旧签名。导入不合并已有记录，先验证钱包和历史，用新机安全存储重新封装，再在一个写事务内重建来源、地址、签名记录、占用、策略、预算及审计。在线来源无令牌、游标清空、到期时间为 Unix 纪元起点，重新配对并同步后才能使用。设备私钥及授权令牌不导入。平台数据库不保存迁移包。

[渠道版本](../app/Services/CryptoWalletChannelService.php)仍保存实际 `merchant_id`，`crypto_wallet_changes.channel_assignment_id` 保存当时的分配 ID，不对可删除的分配行建外键。普通单商户版本此列为空。渠道地址引用绑定分配 ID，重新分配后产生新引用和版本，付款请求引用保持稳定。渠道列表的访问日志商户为空，核查成功按实际商户记录。名单或分配 ID 变化后旧游标返回 409，钱包自动重建快照。取消分配的地址不再返回，单项核查拒绝旧引用。

[同步](../app/Services/CryptoWalletSyncService.php)在绑定行锁内按商户刷新地址版本。每轮起始时确定本轮最大版本，续页按该上限取每个地址的最新版本。游标使用 `APP_KEY` 认证并绑定设备和授权引用，记录已返回位置及本轮上限。后续轮次能发现旧地址的新到账或确认变化。单项复核只刷新已有引用对应的地址。分页依赖历史版本，不能只保留每个地址的最后一条记录。

回滚该迁移会删除设备、访问审计和地址版本。已有授权的环境优先向前修复。恢复旧备份可能回退令牌撤销和防重放记录，应先隔离钱包访问，核对并撤销旧授权，再重新配对。

### 钱包归集回传记录

[crypto_wallet_sweeps](../database/migrations/2026_12_22_173145_create_crypto_wallet_sweeps_table.php) 保存配对设备回传的已确认转出。按 `merchant_id` 和 `order_id` 查询，按 `crypto_address_id` 归属原报价，`device_id` 记录首次上报设备。地址 ID 与 `transaction_hash` 联合唯一，同址不同哈希逐笔保存，同一合并交易可分别关联多个订单。哈希统一为小写 64 位十六进制。重复上报不同净额或时间会返回冲突，已有记录禁止覆盖。

`amount_units` 为目标净收的最小单位整数字符串。BTC、LTC 按输入金额比例以累计整数除法分配净输出。设备以 UTC 毫秒发送首次查到确认的时间，`confirmed_at` 以系统时区保存，`created_at` 为服务器接收时间。[回传服务](../app/Services/CryptoWalletSweepService.php)不写订单、链上入款、余额或台账。该记录只能用于对账展示。

桌面 SQLite 的 `local_proofs` 按本机范围、地址引用保存当前轮次的区块证据和最低确认数。历史签名档案保留原交易和原证明。独立范围没有设备凭证。`sweep_reports` 按链类型和本机交易记录 ID 保存接收方、已确认送达的地址索引和重试进度。链上交易仍以原封存记录为准。授权或配对变化不会解锁已签输入。迁移后新机重新扫描和授权，重报由服务端去重。

### 桌面钱包待归集与运行报告

自 1.1.0 起，[币种统计](../wallet/src/core/dashboard.ts)读取本机 SQLite，按当前钱包、网络和收款分支汇总。不同代币合约只能逐条查看，不合并金额。统计只供查看，不创建签名、不预占额度，也不改变平台结算。

- [地址缓存](../wallet/src/core/sync-store.ts)升级时为 `scopes` 增加 `synced_at`，记录整段本机扫描或最后一页配对同步完成的 Unix 毫秒。旧库、重新配对、迁移后和分页未结束时为 0，表示完成时间未知。首页时间取各来源最早值。覆盖数按派生索引去重，表示已完成收款凭证同步或扫描的已知地址数量。离线清单与过期授权不提供待归集金额。
- [刷新](../wallet/src/core/sync.ts)只访问已登记的索引范围和有效配对。本机须先保存当前网络的节点，无法读取时不发送地址。每批最多查询 100 个地址，整段成功再替换快照。配对按每页最多 100 条、每轮最多 5 页续传，未完成的来源暂不计入。刷新失败保留可用的旧快照，同一会话内保留提示直至重新同步。最近归集的索引只描述该笔交易，旧址的新增来款仍须核对。
- 待归集按已确认、未占用的新来款合计，使用最小单位整数，尚未扣除转出手续费。`address_dashboard` 索引按来源、索引编号筛选含来款凭证或状态待核实的地址。同一合约下按交易哈希及输出序号或事件位置跨来源去重。不同配对来源同时声明同一地址时列入复核。未确认、复核中和已签在途分别展示。转出完成后仍需撤销委托或收回资源时，`local_proofs.observation` 可暂存同址新观察值，原签名证明保持不变。解除占用后须重新扫描，观察值不能直接用于签名，也不会带到新设备。
- 已归集取本机已核验的手动及历史自动转出净额，以首次查到确认的 `observed` 事件为准。后续复查不改变时间，发生冲突时撤下对应成功记录。BTC 和 LTC 每批计一笔并保留全部地址索引。今日按本机自然日，最近 24 小时、7 天、30 天采用滚动窗口，累计限本机保存的记录。失败数只统计转出步骤执行失败或过期的次数。费用按各步骤首次确认或执行失败时的实际网络费计算，包含补费、资源操作、回收及按批次去重的撤销费用，排除补款本金、委托本金与独立质押。旧版自动额度按 UTC 日控制。
- 1.1.1 的[统计结果](../wallet/src/contracts.ts)在 `last` 之外增加 `recent`。按本机首次确认时间 `at`（Unix 毫秒）从新到旧取最多三笔，逐笔返回地址索引数组 `indices` 和以最小单位表示的转出净额字符串 `units`。失败、在途、补费及撤销等步骤不计入。不同代币合约并存时 `last` 为 `null`，`recent` 为空数组。两者均从现有记录计算，不另存表，也不能作为扫描起点。

### 钱包手动归集记录

第八阶段保留全部既有表。系统渠道解除分配后，可按历史记录取得只读范围，但 `assignment_id` 为空时不能取得转出凭证。受影响的原授权不会随重新分配恢复。商户自有渠道按原商户身份核验。五个分支都检查已分配的收款地址和其他渠道可通过对应公钥证明的恢复地址。

- [本地 SQLite](../wallet/src/core/sync-store.ts) 打开时幂等创建 `address_lookup`、`address_observations`、`address_priority`、`address_reviews` 和 `address_credits` 索引。首次升级预留建索引的时间与磁盘空间。先检查整来源的复核标记。如果复核项均为 `sweep_pending`，保留运行中的授权并等待下轮同步。复核通过后按钱包和来源核对 EVM／TRON 每次到账的交易哈希及事件位置，或 UTXO 交易 ID 与输出序号。未决签名同样排除。脱离当前来源的地址不能进入候选。
- [本地文件检查](../wallet/src/core/local-file.ts)拒绝数据库及 SQLite 恢复文件的链接或异常归属。新库在私有目录创建，既有目录权限异常时暂停同步及交易。转出前最后一次检查未通过的事件记为 `blocked`，与可能已提交的 `timeout` 分开，两者均保留 `unknown` 状态及占用，不会因重启或解除配对自动解锁。

第四阶段复用平台的设备授权、地址版本和访问审计表。[`crypto_wallet.sweep_check`](../app/Support/Permissions.php) 按请求检查，不写入长期设备令牌。[核查请求](../wallet/src/core/sync.ts)传入地址引用和 `destination_key`，即网络名、冒号和目标地址拼接后的 SHA-256，后台用它排查保留地址。授权范围内的核查成功记 `sweep-check`，未通过资格校验记 `sweep-denied` 并返回 422，两者均占用防重放随机值。目标摘要可与已知地址关联，访问日志也需保护。平台不新增归集任务、链上转出账本或签名材料表。

[桌面端](../wallet/src/main.ts)在 Electron 用户目录的 `readonly-v1/addresses.sqlite` 中通过 [SweepJournal](../wallet/src/core/sweep-journal.ts) 管理三张本地表。写入使用 `BEGIN IMMEDIATE` 和 `synchronous=FULL`。签名成功后，归集记录、输入永久占用、首条事件及来源余额过期标志在同一事务提交，完成后才能广播。

| 本地表 | 数据及约束 |
|---|---|
| `sweep_jobs` | 随机任务 ID 为主键，`network + txid` 唯一。记录钱包 ID、授权范围 ID、保管方摘要、网络、目标地址摘要、交易 ID、状态及 UTC 更新时间。保管方摘要覆盖站点和原始归属。已有记录阻止同一钱包或同网络目标被不同保管方复用。 |
| `sweep_inputs` | `network + txid + vout` 为主键，锁定前序交易输出，跨钱包和商户防止重复使用。签名前预留到计划过期，`expires` 是毫秒时间戳。未签成可释放，过期预留在下一次预留时清理。已签归档后 `expires` 置空，确认后仍保留。按来源地址摘要关联历次转出，只排除已使用的输出，新增输出可再次归集。 |
| `sweep_events` | 按任务追加签名、广播、超时、原文重播和查链事件，保留当次状态及可得的区块高度、区块哈希、确认数和时间。任务状态包括 `unknown`、`pending`、`confirmed`、`conflict`。已观察的区块发生变化或原确认丢失时保留冲突状态。 |

`sweep_jobs.sealed` 使用操作系统安全存储加密，内含授权范围、核准来款及原区块证据与最低确认数、分支公开资料、前序交易、完整目标、费用限制与已签交易原文。金额用最小单位整数字符串。加密归档不含助记词、钱包私钥、备份密码或设备令牌。其余任务元数据、事件、输入和只读地址缓存未整库加密，须保护本机账号、用户目录和磁盘备份。

第五阶段仅在桌面 SQLite 增加 [Sepolia 归集记录](../wallet/src/core/evm-journal.ts)。固定链 ID 11155111。平台沿用现有设备签名和访问审计，新增 `crypto_wallet.evm_sweep_check` 权限，`destination_key` 中的以太坊地址转为小写后再计算摘要。转出时核对原总钱包摘要，ERC20 在手动与自动模式下均同时核对手续费地址摘要。

| 本机表 | 约束及金额口径 |
| --- | --- |
| `evm_jobs` | 钱包、保管方摘要、授权范围和地址引用，收款、补费及总钱包地址保存小写地址的 SHA-256。来源和范围内收款引用均可重复。`deposits` 保存本轮来款、最低确认数、分支、合约、起始高度和上轮转出信息。ETH 另存手续费预留总额，扣除实际费用确定下次核对的余款。地址角色不能混用。与 BTC、LTC 本地归档交叉检查保管方。 |
| `evm_legs` | 每笔动作一个 ID。任务与步骤、发送地址摘要与 nonce、交易哈希各自唯一。加密档案保存证据、余额和费率快照、额度、完整交易及目标。ETH 输入与费用按 wei，测试 USDT 按六位小数最小单位，全部为整数字符串。补入 ETH 属内部调拨，实际成本按每笔回执 Gas 用量乘实际单价。 |
| `evm_events` | 追加签名、广播、原文重播、超时、查链事件及 UTC 时间。结果为 `unknown`、`pending`、`confirmed`、`failed` 或 `conflict`。执行失败保留实际 Gas，区块冲突保留原记录。 |

第六阶段在桌面 SQLite 增加 [Shasta 归集记录](../wallet/src/core/tron-journal.ts)，平台复用配对与核查审计。每次对总钱包和专用手续费账户分别传 `destination_key`，计算 SHA-256 前拼接 `tron-shasta:` 和区分大小写的 Base58Check 地址。不同交易的 `log:N` 可在同一区块内重复，归集证明以交易 ID 和回执内序号共同定位。

| 本机表 | 约束及金额口径 |
| --- | --- |
| `tron_jobs` | 按来源地址摘要及范围内收款引用查找多轮任务。`deposits` 记录本轮来款、确认要求、分支、合约、起始高度和上轮转出信息。钱包、站点与保管方摘要、范围、收款引用、总钱包和手续费账户摘要在首次签名后固定。跨 BTC、LTC、Sepolia 和 Shasta 检查同一钱包的保管方。 |
| `tron_legs` | 首笔 ID 等于任务 ID，后继唯一引用前一笔，交易 ID 唯一。保存发送方摘要、操作、失效毫秒时间、状态和系统密钥库加密档案。已签未知先占用，过期也保留记录。交易本金、委托额度和实际费用为 sun 整数字符串，代币数量按六位最小单位。 |
| `tron_events` | 追加签名、发送前拦截、发送、重播、超时和查链记录。回执保存高度、区块哈希、确认数、实际费用、能量和带宽。状态包括 `unknown`、`pending`、`confirmed`、`failed`、`expired` 和 `conflict`。失败计实际费用，过期不计补款，冲突不能自动清除。 |
| [`tron_stakes`](../wallet/src/core/tron-stake-journal.ts) | 本机打开数据库时幂等创建。按交易 ID 唯一保存钱包 ID、专户地址摘要、保管方摘要、加密的质押操作和签名原文、最新查链状态。未决时阻止同专户归集、换机导出和程序更新安装。已结束的专户操作记录只留在原设备，当前质押与待提取款从链上重查。 |

2026-12-24 工作区扩展了归集步骤，无服务端迁移。TRON 的 `create` 直接激活只计网络费，旧 `activate` 的 1 SUN 计入补款。能量和带宽分别以 `delegate`、`delegateBandwidth` 登记，逐项确认 `reclaim` 和 `reclaimBandwidth` 后才清除对应委托占用。委托本金不计为订单支出。EVM 的首次补费与可选补差在 `evm_legs.step` 中分别为 `fund` 和 `topup`，沿用任务与步骤唯一约束。两笔签名意图均为 `fund`，后者记录非零累计已补额。以首次补费的首条已确认观察事件和创建时间中较晚者计算等待期。[迁移校验](../wallet/src/core/migration-records.ts)复核步骤关联、原授权和累计金额。

Sepolia 专户代付的 `evm_jobs.source` 仍对应订单地址，唯一的 `evm_legs` 步骤为 `token`，`sender` 和 `nonce` 对应手续费专户。订单的授权序号为加密快照的 `sourceNonce`，`sponsor` 保存委托合约和指令截止的 Unix 秒数。实际费用取专户回执，补款预占与累计补款均为零。自动策略将 `sponsorDelegate` 计入版本摘要。迁移时校验原签名、期限与创建时间、单步任务和在途策略的委托地址。指令过期仍可查询原交易，不能重新签发或重播。须先完成委托撤销才能迁移。TRON 预计笔数由实时快照推算，不落库、不作为授权额度。

[本机 SQLite 撤销记录](../wallet/src/core/evm-revoke-journal.ts)与原交易使用同一数据库，不涉及服务端商户账务。

- 原代付交易的加密档案含节点地址及零地址授权签名。写入交易时在同一事务新增 `evm_revoke_tasks`，以原步骤 ID 为主键。表内留摘要、批次 ID、需复核标记、首次观测原交易最终确认或执行失败的 `ready_at` 和逐址核实清除的 `cleared_at`，时间均为 Unix 毫秒。授权签名、节点地址和原始交易不写明文列。
- `evm_revoke_batches` 保存专户发送者摘要、nonce、加密交易、整批签名费用上限、确认要求、状态和创建时间。新签名前与 `evm_legs` 交叉检查专户序号及未决占用，事务内复查。整批实际费用只按一个撤销交易哈希计一次。`evm_revoke_events` 记录回执变化和已核实的成员 ID。原交易的失败、冲突不会因委托清除而改为归集成功。
- 存在待清理地址时阻止迁移导出和应用内安装更新。清理完毕才允许迁移原交易，剔除节点及授权，撤销回执与事件保留在原设备。锁定或退出清除内存授权，再次打开同一钱包后按本机日志恢复。


0.9.6 在[钱包本机 SQLite](../wallet/src/core/sync-store.ts)幂等创建 `update_handoff`。唯一一行 `id=1` 的 `expected` 仅保存待核对的目标版本，启动时取出并删除，用于报告升级结果。该行不能触发安装、恢复用户同意或开启归集。更新程序以 `scopes` 中仍有效的在线配对访问原站，安装前检查全部 `sweep_jobs`、`evm_legs` 和 `tron_legs` 的未决记录。私有缓存 `updates-v1/` 只存归档及临时文件。原交易、占用、额度、系统密钥库与授权按原规则保留。平台无新增表或迁移。见[钱包内置更新](../doc/deployment.md#钱包内置更新)。

**1.1.1 工作区**　自动归集暂停。升级保留历史交易、预算、在途占用和原授权密文，不重置历史记录。[授权读取](../wallet/src/core/auto-journal.ts)仅识别以 `sscpay-unattended-v2` 和一个零字节开头的 `sealed`，密文内部也核对[授权格式](../wallet/src/core/unattended.ts)。旧格式不列举、不解封、不自动转换或恢复。版本隔离沿用原列，无需新表。见 [D-142](decisions.md#d-142-钱包暂停自动归集与远程显示)。

**历史实现**　第七阶段新增以下[本机 SQLite 记录](../wallet/src/core/auto-journal.ts)，0.9.5 另为无人值守增加本地授权表。平台没有新增表。限时与持续运行的签名授权只留在内存。所有模式均不保存备份密码、附加口令或明文签名密钥。平台沿用设备审计，用 `auto-sweep-check` 和 `auto-sweep-denied` 区分逐笔自动核查。设备状态查询另记 `auto-status-ready`、`auto-status-paused` 或 `auto-status-denied`。

| 本机表 | 约束及金额口径 |
| --- | --- |
| `auto_books` | 每个钱包一份系统安全存储加密的当前快照。按原在线范围 ID 保存策略、版本、在途引用、已补款标记、上次检查与确认时间、每日预占和最近 200 条脱敏异常。来款与费用分币种按最小单位整数字符串保存，UTC 日期切换只影响额度，不删除在途交易 |
| `auto_events` | 钱包和递增版本联合主键，保存范围摘要、事件、时间和密文摘要。写入前验证最近版本，和快照在同一即时事务提交。运行中拒绝回退与并发覆盖。完整系统快照同步回退不在本机可检测范围内 |
| `auto_attempts` | 以预览 ID 为主键，绑定钱包、范围与预占版本。三类链上归档表的插入触发器在同一事务内标记已有签名。未落签名时可重核该步，曾有签名而原件丢失时停签。已签交易的加密原件内另有策略版本，手动记录无此字段 |
| `unattended_grants` | 仅供无人值守模式。主键 `scope` 同时引用 `scopes.id`，`sealed` 保存[系统安全存储封存的授权](../wallet/src/core/unattended.ts)。校验原配对、设备、钱包、授权版本及完整策略。旧版删除来源、替换配对或主动停签会移除对应授权。该表不进入迁移包。仅删除授权不重置在途记录或预算 |

自动任务以单一收款地址推进，预占原始来款、最高费用和最高补款。一个任务在同一 UTC 日只预占一次，跨日继续签名时在新一天重新校验额度。各步骤以回执记录实际支出，补款和委托本金不计网络费。重新授权不为原范围重置日限额。`auto_books` 可按来源保存 `waiting` 队列，仅接收有前序交易且没有未决签名的任务。恢复及迁移保留原记录引用、当日预占和策略版本。新策略字段只在显式设置时纳入摘要，旧授权不自动增加权限。

归集表不随只读来源删除而级联清空。撤权后仍可凭本地归档查原交易，重播需要有效在线授权。钱包加密备份不含本地归集记录，复制数据库也不保证能在另一台设备解密。输入占用只在同一本地数据库内生效，换机或恢复旧副本前应先停用旧设备并核对全部在途交易。

### 区块链运行配置与加密密钥（2026-11-16）

新增[密钥列迁移](../database/migrations/2026_11_16_163325_add_secret_value_to_system_configs_table.php)为 `system_configs` 增加可空 TEXT `secret_value`，以及[运行配置迁移](../database/migrations/2026_11_16_163325_move_crypto_runtime_settings_to_system_configs.php)补齐 29 项 `crypto.*` 参数。`value_type=secret` 的配置将普通 `config_value` 置空，密钥经 Laravel encrypted cast 保存到 `secret_value`，模型隐藏该列；API Key 和 HMAC 不保存到订单快照。普通七项报价／时长参数及商户支付方式的公钥 JSON 保持原位置。

数据迁移冻结配置映射。新安装默认关闭五个开关，凭证、网络确认策略留空；升级优先采用旧版本有效 `services.tatum` 配置缓存，其次进程环境与旧环境文件，只导入缺失项。已有数据库配置（包括 false、空值）保留；若密钥曾误存普通值列，仅将其加密并清除普通列，不输出原值。`APP_URL`、订单、报价、账本和原订阅身份不改变。Seeder 只补默认项，不重新导入环境变量。

写入后清除普通值与密文缓存，并在事务提交后再失效；事务内读取不填共享缓存。密钥显式解密只供服务端本次操作使用。应用重启或 `config:cache` 不会覆盖数据库配置，丢失或损坏的密钥不回退旧环境变量。

配置数据迁移回滚保留值；列迁移在存在任何密文时拒绝删除，避免回滚丢失凭证。仅空密钥列可定向回滚／重建。生产修正应向前迁移，不还原明文密钥。加密依赖原 `APP_KEY`，与数据库一同妥善保管其既有恢复能力，不能重新生成。

### OpenCart 商城侧支付记录（2026-11-17）

以下表由插件安装时在 **OpenCart 自己的数据库** 创建，不属于 Laravel 迁移或余额账本；定义见 [Repository](../plugins/opencart/shared/Repository.php)。不保存商户 API Key，不增加 SSCPay 服务端表。

| 表（含商城 DB_PREFIX） | 约束与用途 |
|---|---|
| `sscpay_order` | InnoDB；`(store_id, order_id)` 主键，ASCII 区分大小写的 `merchant_order_no` 唯一。保存支付方式、App-ID、API 根地址、原币 `decimal(18,2)` 金额、商城币种、远端订单号、付款地址及随机回跳 key；重试保留原引用并拒绝跨应用、接口地址或支付方式复用。 |
| `sscpay_order.state_json` | 支付类型、进度、最高版本、最近 128 个 event_id、曾全额付款事实、真实子单、出站物流确认及入站配送去重。金额核对使用十进制字符串；部分付款、过期及 review 均不自行确认全额付款。 |
| `sscpay_nonce` | InnoDB；App-ID + nonce 的 SHA-256 主键与规范化 body 摘要，保存 600 秒。相同 body 重投交由事件 / 物流去重，复用 nonce 改 body 拒绝；接收端时间窗口为正负 300 秒，验证完整报文后才写入。 |

商城同单 MySQL 命名锁覆盖建单、回跳查询、付款和物流回传；独立状态写入与核心历史调用置于事务中，核心订单状态仍经 OpenCart 的 `addOrderHistory`（3.x）/ `addHistory`（4.x），不直接修改商城库存。核心表若使用非事务引擎或第三方事件外部副作用，不受扩展表事务完整保护；不能据自有 InnoDB 表回归宣称整个商城跨扩展事务已验证。卸载不删除支付引用与去重记录，重新启用可继续对账。保留其他店铺和支付方式的记录。

## 平台监控

- `platform_monitor_readings` 按监控键保存最近观测、连续次数和聚合数据。外部回调有独立键，时间较旧的回调不覆盖新状态。
- `platform_monitor_alerts` 保存告警、负责人和状态历史。写入锁定对应的观测行，同一监控键的未恢复事件合并。严重升级及恢复增加版本，`platform_monitor_alert_reads` 按用户保存读到的版本。
- `platform_monitor_alerts.ai_diagnosis` 保存该告警最近一次成功的手动 AI 分析，含版本、快照时间、模型、脱敏证据和已校验的引用。OpenAI API Key 复用 `system_configs.secret_value` 的加密存储。
- `platform_monitor_deliveries` 按告警和事件唯一入箱，记录发送时间、退避重试次数及最近的固定失败原因码。成功投递后清除原因码，Telegram 响应和凭证不入库。外部监控事件由提供方投递。采集结果仅包含任务类、环节、计数和等待时间等聚合数据。
- `system_configs.platform_monitoring.telegram_group_binding` 的配置值保存 Telegram 绑定 ID 和选定的群 ID，复用 `telegram_bots` 的凭证。已选群与当前绑定不一致时暂停投递。
- `order_gateway_status_events.monitor_snapshot` 保存支付差异监控所需的查单与平台状态，`monitor_pending` 标记待采集记录。历史审计不回填。`platform_payment_discrepancies` 保留逐笔渠道尝试的首末证据、发现和恢复时间、复查计划。采集锁定渠道观测行和订单行，明细与告警在同一事务更新。

Healthchecks.io 回传令牌保存于 `system_configs` 的 `platform_monitoring.healthchecks_token`，HetrixTools 使用 `platform_monitoring.hetrixtools_token`。两者的令牌都存入加密的 `secret_value`。

## 桌面钱包的网络设置

1.0.0 工作区由 [SyncStore](../wallet/src/core/sync-store.ts) 在桌面 SQLite 幂等创建 `network_nodes(wallet, network, sealed)`，联合主键为钱包 ID 和完整网络名。1.1.0 工作区沿用原表和普通节点密文格式，另加本机钱包偏好表。平台数据库没有新增表。

- [WalletSync](../wallet/src/core/sync.ts) 通过系统安全存储加密 `wallet`、`network`、`nodeUrl`。只有对应网络的 Tatum 预设在同一密文中另存 `apiKey`，ETH 与 USDT-ERC20 共用同网记录，TRON 独立保存。[读取凭证](../wallet/src/core/node-credentials.ts)时复验钱包、网络和预设地址，界面只取连接信息。验证新密钥失败保留原行。切换到其他服务商时替换密文，清除设置时删除该行。使用此节点的待撤销委托处理完毕前只允许替换密钥。历史自动归集策略单独保存获准的连接，不复制密钥。
- 1.1.2 的 [BTC 和 LTC 节点](decisions.md#d-143-btc-和-ltc-支持-tatum-节点)继续使用 `network_nodes`。同一钱包的 `bitcoin-mainnet`、`bitcoin-testnet`（Testnet3）、`litecoin-mainnet`、`litecoin-testnet` 分别保存设置。同一网络的 Tatum Core RPC 和 V4 Data API 共同使用该行的加密凭证，数据接口地址由[请求白名单](../wallet/src/core/node-credentials.ts)确定。保存前须通过[两项创世块核验](../wallet/src/core/probe-connection.ts)。原有 Esplora 记录继续有效，本次不新增本机或平台数据表。
- `wallet_profiles(wallet, sealed)` 以钱包 ID 为主键。[钱包偏好](../wallet/src/core/profile.ts)密文封装钱包 ID 和 `profile`。其中 `name` 为本机显示名，`lowEth`、`lowTrx` 为以 wei、sun 计的十进制整数字符串，`lowCapacity` 为预计可归集笔数提醒下限。`scanMinutes` 取 0、5、15、30 或 60，0 表示仅手动查链。`targets` 按分支指纹和来源保存地址及备注，来源为空时作为币种默认地址，仅用于预填。
- 上述本机偏好和节点凭证不写入支付配置、普通加密备份或换机包。[应用偏好](../wallet/src/preferences.ts)按系统用户另存于 `desktop-preferences-v1.json`，包括闲置锁定、最小化、关闭窗口、通知和登录启动选项，不含钱包密钥、备份密码或签名授权。
- 1.1.1 在该偏好文件中增加布尔值 `allowRemoteDisplay`，默认 `false`。读取缺少该字段的旧文件时补入默认值并保留其他有效偏好。创建、导入和查看助记词时临时请求窗口保护，不覆盖用户保存的选择。
