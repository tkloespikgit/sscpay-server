# 生产环境部署与运维配置

> 本文档面向**项目上线之后**的服务器运维配置，覆盖运行身份、目录权限、Crontab 定时任务、Supervisor 队列 Worker、日志轮转、Nginx / PHP-FPM 与发布流程。
>
> **核心约定：所有常驻进程与定时任务统一以 `www-data` 用户运行**（Nginx worker、PHP-FPM、Cron、Supervisor 队列 Worker），避免不同身份写文件导致 `storage/` 权限错乱。

## 目录

- [0. 占位符与运行身份](#0-占位符与运行身份)
- [1. 前置软件](#1-前置软件)
- [2. 目录与权限（www-data 属主）](#2-目录与权限www-data-属主)
- [3. 生产环境变量（.env）](#3-生产环境变量env)
- [3.1 Telegram 快速绑定](#31-telegram-快速绑定)
- [3.2 区块链系统配置与升级](#32-区块链系统配置与升级)
  - [3.2.5 钱包只读同步与离线清单](#325-钱包只读同步与离线清单)
  - [3.2.11 钱包自动发布](#3211-钱包自动发布)
    - [macOS 自有签名与安装](#macos-自有签名与安装)
    - [Windows 证书与原生回归](#windows-证书与原生回归)
  - [3.2.12 钱包主网准入与停签](#3212-钱包主网准入与停签)
  - [3.2.13 手填 BTC xpub 仅收款](#3213-手填-btc-xpub-仅收款)
- [3.3 法币渠道 WordPress 授权](#33-法币渠道-wordpress-授权)
- [3.4 WeTech 拒付预警配置](#34-wetech-拒付预警配置)
- [4. Crontab 定时任务](#4-crontab-定时任务)
- [5. Supervisor 队列 Worker](#5-supervisor-队列-worker)
- [6. 日志轮转（logrotate）](#6-日志轮转logrotate)
- [7. Nginx + PHP-FPM（www-data 运行）](#7-nginx--php-fpmwww-data-运行)
- [8. 首次部署流程](#8-首次部署流程)
- [9. 日常自动部署](#9-日常自动部署)
- [10. 上线检查清单](#10-上线检查清单)
- [11. 常见坑与排查](#11-常见坑与排查)

---

## 0. 占位符与运行身份

本文所有配置中的路径 / 二进制请按实际环境替换：

| 占位符 | 示例值 | 说明 |
|---|---|---|
| `APP_PATH` | `/var/www/sscpay-server` | 项目根目录 |
| `PHP_BIN` | `/usr/bin/php8.2` | **PHP CLI 绝对路径**，用 `which php8.2` 确认；多版本环境下 `php` 可能指向旧版本 |
| `RUN_USER` | `www-data` | 统一运行用户（Debian/Ubuntu 默认；CentOS/RHEL 上通常是 `nginx` 或 `apache`，请全局替换） |
| `LOG_DIR` | `/var/log/sscpay-server` | Worker 日志目录 |

**运行身份一览（全部 `www-data`）：**

| 进程 | 管理者 | 运行用户 |
|---|---|---|
| Nginx worker | systemd | `www-data` |
| PHP-FPM pool | systemd | `www-data` |
| `schedule:run`（定时任务） | cron | `www-data`（`crontab -u www-data`） |
| 队列 Worker（`queue:work`） | supervisor | `www-data`（每个 program `user=www-data`） |

---

## 1. 前置软件

| 组件 | 版本要求 | 备注 |
|---|---|---|
| PHP-FPM | **8.2+** | 必须启用 `bcmath`、`openssl`、`curl`、`mbstring`、`pdo_mysql`、`zip` |
| MySQL | **8.0**（5.7+ 可用） | 迁移使用 `virtualAs('IF(...)')` 虚拟生成列，**不兼容 SQLite** |
| Redis | 6+ | 队列 / 缓存 / 会话 / 分布式锁 |
| Supervisor | 4.x | 守护队列 Worker |
| Nginx | 1.18+ | Web 服务器（也可用 Apache，本文以 Nginx 为例） |
| Composer | 2.x | 依赖安装 |
| Node.js | 20.19+（20.x）或 22.12+ | Vite 7 要求；**仅构建期需要**（`npm run build`），可在 CI / 本地构建后上传完整 `public/build` |
| `mysqldump` | 随 MySQL 客户端 | `db:backup:upload` 备份命令依赖，确认 `which mysqldump` 在 cron 的 `PATH` 内 |

---

## 2. 目录与权限（www-data 属主）

```bash
# 1. 代码与依赖目录整体归属 www-data
sudo chown -R www-data:www-data /var/www/sscpay-server

# 2. 需要可写的目录（日志、缓存、上传、备份临时文件）
sudo find /var/www/sscpay-server/storage -type d -exec chmod 775 {} \;
sudo find /var/www/sscpay-server/storage -type f -exec chmod 664 {} \;
sudo chmod -R ug+rwx /var/www/sscpay-server/bootstrap/cache

# 3. Worker / 备份日志目录
sudo mkdir -p /var/log/sscpay-server
sudo chown -R www-data:www-data /var/log/sscpay-server
```

要点：

- `storage/app/backups/` 由备份命令按需创建，属主必须是 `www-data`（cron 以 www-data 运行才能写入）。
- `.env` 含密钥，权限收紧：`sudo chmod 640 /var/www/sscpay-server/.env && sudo chown www-data:www-data /var/www/sscpay-server/.env`。
- **禁止用 root 跑 artisan / queue:work**，否则会在 `storage/` 里生成 root 属主文件，后续 www-data 进程写入时报权限错误。

---

## 3. 生产环境变量（.env）

在 README「11.3 环境变量」基础上，**上线必须确认以下项**：

```ini
APP_ENV=production
APP_DEBUG=false                 # 生产必须关闭，避免泄露堆栈与配置
APP_URL=https://pay.example.com
APP_TIMEZONE=PRC                # 调度按此时区计算到期（config/app.php 默认 PRC）
APP_LOCALE=zh_CN

# 队列 / 缓存 / 会话统一走 Redis
QUEUE_CONNECTION=redis
CACHE_STORE=redis
SESSION_DRIVER=redis
REDIS_HOST=127.0.0.1
REDIS_PORT=6379
REDIS_PASSWORD=…

# ⚠️ 关键：必须 > 慢队列 Worker 的 --timeout（下文设为 1800），否则长任务
# 未跑完就被 Redis 判定"丢失"并重复派发，导致商品同步被并发执行两次。
# 框架默认仅 90 秒，上线前务必显式配置。
REDIS_QUEUE_RETRY_AFTER=1900

# 失败任务落库，便于排查
QUEUE_FAILED_DRIVER=database-uuids

# 域名限制（按实际后台 / API 域名填写；留空则不限制域名）
FILAMENT_PLATFORM_DOMAIN=sma.example.com
FILAMENT_MERCHANT_DOMAIN=applo.example.com
API_DOMAIN=apios.example.com       # 仅限制商户 API，支付网关 webhook 不限制域名

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=order_system
DB_USERNAME=…
DB_PASSWORD=…

# 阿里云 OSS（数据库备份 / 争议附件）——生产可用同地域内网 Endpoint 省流量
OSS_ACCESS_KEY_ID=…
OSS_ACCESS_KEY_SECRET=…
OSS_BUCKET=…
OSS_ENDPOINT=…
OSS_PREFIX=…
OSS_SSL=true
OSS_THROW=true

# 邮件 / 支付网关插件 / 汇率 / 百度翻译，见 README 11.3
MAIL_MAILER=smtp
PGA_WEBHOOK_SECRET=…
EXCHANGE_RATE_URL=…
EXCHANGE_RATE_KEY=…
BAIDU_TRANSLATE_API_KEY=…
BAIDU_TRANSLATE_SECRET_KEY=…
```

> `APP_KEY` 必须与生产环境保持一致：`applications.api_key` 用了 `encrypted` cast，换 key 会导致历史加密数据无法解密。

### 3.1 Telegram 快速绑定

平台只需创建和维护一个通知机器人，商户无需自行创建机器人或查询 Chat ID。平台管理员通过 BotFather 取得 Token 和机器人用户名，并允许机器人加入群组；生产环境配置：

```dotenv
TELEGRAM_BOT_TOKEN=平台机器人的Token
TELEGRAM_BOT_USERNAME=机器人用户名不含@
TELEGRAM_WEBHOOK_SECRET=至少32位随机字母数字下划线或短横线
# 可选：API 独立域名时设置完整回调地址，留空使用 APP_URL
TELEGRAM_WEBHOOK_URL=
```

回调密钥独立于 Bot Token，长度为 32–256。可使用 `php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'` 在部署环境生成，然后写入环境配置。此机器人应专用于本系统：Telegram 每个机器人只有一个 webhook，注册会更新该机器人的既有回调。

日常使用 `deploy.sh` 时，脚本会在配置缓存、迁移及路由缓存完成后自动运行 `telegram:register-webhook --if-configured`，无需额外手动注册。平台 Telegram 配置全部为空时跳过；部分填写、用户名不匹配或注册失败会中止部署并保留维护状态，修正后重新部署。API 使用独立域名时，将完整回调地址写入 `TELEGRAM_WEBHOOK_URL`，避免下次部署覆盖成默认地址。

不使用部署脚本时，按实际 PHP 路径和运行用户执行：

```bash
sudo -u www-data /usr/bin/php artisan migrate --force
sudo -u www-data /usr/bin/php artisan config:cache
sudo -u www-data /usr/bin/php artisan route:cache
sudo -u www-data /usr/bin/php artisan telegram:register-webhook
sudo -u www-data /usr/bin/php artisan queue:restart
```

默认回调为 `APP_URL` 下的 `/api/webhooks/telegram`，必须是 Telegram 可访问的公网 HTTPS 地址。地址优先级为命令行 `--url`、`TELEGRAM_WEBHOOK_URL`、默认路由；临时 `--url` 不会持久保存，独立入口应配置环境变量。网关须转发 `X-Telegram-Bot-Api-Secret-Token` 请求头，不对此路径施加交互式登录或人机验证。命令先校验 Token 对应的用户名及群组能力，再注册 `message` 更新，不清空已有待处理消息。更换 Token、回调域名或 Secret 后重新部署即可同步配置缓存、回调和队列；更换 Token 也会使未完成的绑定链接失效。

商户在「服务配置 → Telegram 通知」选择「快速绑定」，点击个人或群聊按钮生成链接，再前往 Telegram：个人聊天点 Start，群聊由群主/管理员选择群并添加机器人，确保机器人有发言权限。链接 10 分钟有效且只能用一次，不应转发；后台会自动显示绑定结果，可发送测试消息、关闭通知或解除绑定。每个商户当前只有一个接收目标，完成新绑定会替换旧目标并开启通知；已有自建机器人沿用原配置，手动模式也可继续使用。

**已进群但没有绑定成功**：生成链接只证明本地配置完整，不证明 Telegram 已向本站投递消息。先在线上以站点账号运行只读检查，命令不会注册回调或发送聊天消息：

```bash
sudo -u www-data /usr/bin/php artisan telegram:register-webhook --check
```

检查输出包含预期/已登记地址、等待投递数量及最近投递错误（隐藏已知凭证及 URL 查询参数）。未注册、地址不一致或未订阅 `message` 时，核对配置后运行注册命令；403 检查代理/WAF 及 Secret 请求头，404 检查域名与路由缓存，503 检查维护模式、有效配置和应用日志，SSL/连接错误检查公网证书与网络。`getWebhookInfo` 不返回 Secret，且可能保留历史错误；没有待投递消息时的历史错误不能单独证明当前故障，检查通过也不等于实际绑定已验证。

回调恢复后重新生成链接，由群主/管理员通过该链接选群，Telegram 应发送 `/start@机器人用户名 绑定码`。普通“添加成员”操作不携带绑定码；匿名管理员身份无法通过发送者校验。已有机器人也应使用新链接完成绑定，无需重新创建机器人。不要转发绑定码或 Bot Token。

实现采用 Telegram 官方的 [深链接机制](https://core.telegram.org/bots/features#deep-linking) 和 [webhook Secret Header](https://core.telegram.org/bots/api#setwebhook)。平台凭证不会发给商户浏览器，未绑定的商户不会自动使用平台机器人。


### 3.2 区块链系统配置与升级

2026-11-16 起，区块链平台参数统一在「系统配置 → 区块链收款」维护。`APP_URL` 继续保留 `.env`；商户扩展公钥、核对地址及资产网络仍保存在支付方式模板的 JSON 中。服务端不保存钱包私钥。

运行付款准备的 PHP 进程需要启用 OpenSSL 的 `secp256k1` 曲线，以便在本地从扩展公钥派生收款地址。ETH、USDT ERC20 和 USDT TRC20 使用 Keccak-256，当前实现需要 64 位 PHP。BTC 与 LTC 地址使用 SHA-256 和 RIPEMD-160。

此次升级新增两份迁移：`2026_11_16_163325_add_secret_value_to_system_configs_table` 和 `2026_11_16_163325_move_crypto_runtime_settings_to_system_configs`。部署代码后先执行迁移，再重新生成配置缓存及重载任务：

```bash
php artisan migrate --force --no-interaction
php artisan config:cache
php artisan queue:restart
php artisan schedule:interrupt
```

首次升级前保留原 `.env` 和旧配置缓存供一次性导入；迁移优先使用旧有效 `services.tatum` 缓存，缓存不存在的键再读环境／环境文件。已存在的数据库值不会被覆盖，包含明确关闭和清空。新安装五个开关默认关闭，凭证及确认策略默认空。迁移不调用 Tatum、不创建支付方式、不重算原订单／账本。完成后核对后台配置，可移除旧 `TATUM_*`／`CRYPTO_*` 环境变量；运行时不再使用它们。保留原 `APP_KEY`，不能重新生成，否则已加密数据无法解密。

日常改后台参数无需再次运行 `config:cache` 或重启队列，后续操作读取新值。密钥输入留空表示保留，列表只显示“已设置（加密）”；清除需显式打开“明确清除此密钥”。不同环境分别配置，尽量使用独立 API Key。正在使用的订阅凭证不可直接替换；应先关闭新下单、保持后台任务运行，等待订阅有完整扫描覆盖并安全转冷后更换。新订阅使用当前 API Key 对应的 HMAC。成功同步的版本最多复用 24 小时，凭证变更后重新同步。主网与测试网若共用同一个 API Key，两边已填写的 HMAC 必须相同。回调域名改变不会重写已有订阅 URL，原域名需继续可达。配置数据回滚保留值，存在密文时列迁移拒绝回滚删除。

核对配置后，若 Tatum 实际投递的回调持续验签失败，可在启用订阅的环境执行 `php artisan crypto:maintain-subscriptions --sync-hmac=mainnet --no-interaction`，测试网使用 `--sync-hmac=testnet`。此命令向 Tatum 重新同步指定凭证的当前 HMAC，成功时退出码为 0。

先填齐并核对该环境的 API Key 与 HMAC，再开放新下单；本地缺少任一凭证时不会创建监控记录。凭证更换保护也包含准备中、失败待重试等尚未确认安全退订的记录，不能仅凭“当前没有活跃订阅”绕过。

BTC 测试需在独立数据库／Redis 环境填写以下后台键；这里的 2 和 3600 仅为测试示例，不是生产确认策略：

| 后台配置键 | BTC 测试填写 |
| --- | --- |
| `crypto.api_key` | 有 BTC/USD 行情权限的 Tatum Key，加密保存 |
| `crypto.testnet_key` | 测试网 RPC、订阅和地址历史查询 Key，加密保存 |
| `crypto.testnet_hmac_secret` | 独立随机 HMAC，16–100 字符，加密保存 |
| `crypto.webhook_base_url` | 公网 HTTPS origin，不带回调路径 |
| `crypto.utxo_min_confirmations.bitcoin-testnet` | `2` |
| `crypto.genesis_hashes.bitcoin-testnet` | 与实际 Tatum 测试 RPC 核对的 64 位创世块哈希 |
| `crypto.history_max_head_age_seconds` | `3600` |
| `crypto.quote_markup_percent` | `0`，首轮不加报价上浮 |
| `crypto.quote_ttl_seconds` | `3600`，报价有效一小时 |
| `crypto.max_market_price_age_seconds` | `300`，行情最多五分钟旧 |
| `crypto.subscription_ttl_seconds` | `7200`，订阅两小时，实际期限至少覆盖报价 |
| `crypto.subscription_ttl_overrides` | `{}`，使用全局订阅时长，不能填 `[]` |
| `crypto.subscription_reopen_max_renewals` | `3` |
| `crypto.history_scan_interval_seconds` | `300`，补查健康窗口；不是定时任务执行间隔 |
| `crypto.timeout` | `10`，行情请求超时秒数 |
| `crypto.connect_timeout` | `3`，行情连接超时秒数 |
| `crypto.subscriptions_enabled` | 开启订阅及回调 |
| `crypto.verification_enabled` | 开启核验 |
| `crypto.history_enabled` | 开启补查 |
| `crypto.settlement_enabled` | 开启入账 |
| `crypto.checkout_enabled` | 其余配置核对后开启新建单 |

其余网络的确认数在 `crypto.evm_min_confirmations.*`／`crypto.utxo_min_confirmations.*`／`crypto.tron_min_confirmations.*` 下；BTC／LTC／TRON 链身份在 `crypto.genesis_hashes.*` 下；测试代币合约在 `crypto.test_tokens.ethereum-sepolia` 和 `crypto.test_tokens.tron-shasta`。`crypto.timeout` 和 `crypto.connect_timeout` 控制行情请求超时，其他链查询仍保留各适配器的短超时预算。

核验优化不改变上述最低确认数或旧请求快照。新 EVM／TRON 订阅查询 `/v4/subscription/chains`，仅在对应网络、主／测试网及 `ADDRESS_EVENT` 明确支持时发送 `finality=final`；成功能力结果按凭证指纹缓存一天，查询失败或结构不符时缓存一分钟并沿用普通通知和本地核验。BTC／LTC 不查询该能力、不发送 `finality`。创建和回查订阅时，莱特币主网／测试网分别发送 `litecoin-core-mainnet`／`litecoin-core-testnet`，Shasta 发送 `tron-testnet`；回调中的同名链视为同一内部网络，主网与测试网不能互换。库内网络名、派生和创世块配置不变。已有远端订阅保持原配置，后续新建或恢复出的新代次采用新逻辑；Tatum 的最终确认级别不能代替本地冻结的最低确认数。

`crypto:verify-receipts` 每分钟按有待确认交易的网络共享链头，达到目标高度后提前安排逐笔核验。若链头查询失败，原定逐笔复查仍会运行。确认数沿用报价快照。报价期内足额入块的交易可以等待超过 24 小时，核实达标后由 `crypto:settle-payments` 自动入账。一直没有可靠来款证据的收件仍受 24 小时／48 次预算限制。

日常 `deploy.sh` 自动执行本次两份增量迁移。升级后，已有复核记录的未付异常单进入「待审核」，已有来款的在途订单由调度重新评估。后台「订单」可按「核验中」或「待审核」筛选，核验已满 24 小时的订单会在状态列显示提示。首次确认按实收入账，支付起算的订单进入「待结算」，发货起算的订单进入「待发货」。平台人员可凭原异常款处理权限重新补查、确认收款或纠正已入账订单。

常规部署会通过 `PermissionSeeder` 登记「确认收款」权限。要开放给商户，超级管理员在「角色权限分配」中为相应角色勾选「确认收款」并保存。该角色还需具备「查看订单」。模板会同步到各商户的同名角色，角色成员只能确认自己商户尚未入账的待审核链上订单。在订单详情的「区块链信息」点击「确认收款」，核对应收、已收和差额，填写原因并使用本人的动态验证码提交。

**钱包公开配置导入。** [日常自动部署](#9-日常自动部署)登记 `crypto_wallet.import` 并补齐五种链上支付模板。商户默认角色和平台共享的「商户级管理员」角色均不自动获得导入权限。超级管理员可在「角色权限分配」中为指定角色同时勾选「管理支付方式」和「导入钱包公开配置」，保存后同步到所有商户的同名默认角色，新商户也沿用此模板。撤权时取消勾选并保存，重新部署不会恢复已撤销的授权。导入时使用本人的动态验证码。服务器不需要安装桌面钱包，也不要上传助记词、私钥或加密备份。

测试步骤和验收结果记录沿用[开发方案第 13 节](../docs/blockchain-payment-plan.md#13-测试容量与实施顺序)。仅关闭 `crypto.checkout_enabled` 会停止新建链上订单，已有订单继续处理；其余开关是独立的运维控制，关闭会停止对应监听／核验／补查／入账能力。

#### 3.2.1 BTC 测试网络、钱包和平台凭证

以下按当前代码整理，使用独立测试数据库、缓存、商户和钱包；不是已完成真实链验收的记录。

1. `APP_URL` 填测试付款站点的完整 HTTPS origin。`crypto.webhook_base_url` 填 Tatum 能访问的公网 HTTPS origin，可与付款站点相同，只填域名，不附加 `/api/...`。系统会生成 `/api/webhooks/tatum/testnet/{监控UUID}`；该路径须能接收外部 POST，反向代理保留原始请求体和签名头，不能出现登录／人机验证页。
2. 准备有 BTC/USD 行情权限的 Key 填 `crypto.api_key`，有测试 RPC、v4 订阅管理及地址历史 Data API 权限的 Key 填 `crypto.testnet_key`。即使收测试币，当前代码仍用前者获取 BTC/USD 参考报价。独立随机 HMAC 填 `crypto.testnet_hmac_secret`，16–100 字符；例如在本地用 `php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'` 生成 64 位十六进制字符串。系统创建订阅前会同步 HMAC。只测试 BTC 时，主网 HMAC、其他链确认参数及测试代币合约可留空。
3. 用测试 Key 调用 [Tatum 支持网络接口](https://docs.tatum.io/reference/getsupportedalertchains) `GET /v4/subscription/chains`，确认目标测试网络列有 `ADDRESS_EVENT`。官方说明该列表不按 Key／套餐过滤，仍要由后续订单验证实际创建权限；不能只凭列表判断账号已具备权限。
4. 当前代码的 BTC 测试网络键是 `bitcoin-testnet`，RPC 固定指向 `https://bitcoin-testnet.gateway.tatum.io/`。Tatum 另列独立 Testnet4 与 Signet 网关，不能直接把模板改成 `bitcoin-testnet4` 或把 Testnet4 创世哈希填到现有配置中当作切网。见 [Tatum Bitcoin 网络列表](https://tatum.io/chain/bitcoin)。在所用 RPC 分别提交以下 JSON，检查 `chain`、`initialblockdownload=false`、链头进度和创世哈希：

```json
{"jsonrpc":"2.0","id":1,"method":"getblockchaininfo","params":[]}
```

```json
{"jsonrpc":"2.0","id":2,"method":"getblockhash","params":[0]}
```

如果确认为 Bitcoin Testnet3，`crypto.genesis_hashes.bitcoin-testnet` 应与下面的 [Bitcoin Core Testnet3 标识](https://github.com/bitcoin/bitcoin/blob/v28.0/src/kernel/chainparams.cpp)逐字一致；不一致先查网络映射，不直接接受供应商返回的任意哈希：

```text
000000000933ea01ad0ee984209779baaec3ced90fa3f408719526f8d77f4943
```

5. 在同一测试网络准备发送钱包和商户收款派生钱包。测试币先领到发送钱包，留足链上手续费，之后精确转入订单地址；入口可查 [Tatum 测试币索引](https://docs.tatum.io/docs/testnet-faucets)，逐一确认具体网络。不要把水龙头直接转入金额不可控的订单地址当作正常付款测试。
6. 从备份恢复收款钱包，导出其专用接收分支的扩展公钥（`xpub` 或 `tpub`），并从钱包抄录该分支的 `/0`、`/1` 地址。例如传统 BTC 测试钱包可使用 `m/44'/1'/0'/0` 的分支公钥。服务端直接派生其子索引，使用第一个恢复地址确定 BTC 脚本类型（原生隔离见证 P2WPKH 或传统 P2PKH），并核对两个地址。钱包的助记词和私钥由持有人保管。

#### 3.2.2 支付方式配置填写表

SSCPay Wallet 从 0.2.0 起可直接[导出并批量导入](../docs/sscpay-wallet-development-plan.md#第二阶段试用)。浏览器本地校验依赖 Web Crypto，生产后台使用 HTTPS，开发可使用 localhost。反向代理和调试工具不要记录 Livewire 请求正文。导入只创建停用渠道，不分配商户或启用链上收款。已有导入记录的环境请保留钱包绑定及审计表，回退应用版本前先停用相关渠道，避免旧版修改绑定来源。

使用 Sparrow 管理 BTC 钱包时，可按 [Sparrow 收款与归集教程](sparrow-bitcoin-wallet.md) 从账户公钥离线导出本表所需的接收分支公钥，并与钱包中的接收地址核对。

配置莱特币时，请按 [LTC 莱特币收款教程](litecoin-wallet.md) 准备 Legacy 收款钱包、核对接收分支并填写 `Crypto / Litecoin` 模板。该教程也列出了两个网络的创世区块哈希和本地归集步骤。

若模板列表没有 `Crypto / Bitcoin`，先按 `crypto_bitcoin_btc` 标签检查是否改名、停用或与其他模板冲突。尚未运行自动部署的测试环境可用 `php artisan db:seed --class=CryptoPaymentTemplatesSeeder --force --no-interaction` 补齐缺失模板。系统配置仍仅超级管理员可编辑。

新建测试支付方式，首轮直接归属测试商户；若使用管理员共享渠道，则先授权给该商户。名称可填“BTC 测试收款”，唯一代码例如 `btc_test`；支付类型选“区块链支付”，模板选 `Crypto / Bitcoin` 并启用。已有法币渠道不能直接切换支付类型。模板的网络默认主网，必须主动切换到测试网络。

| 页面字段／JSON 键 | 填写内容 |
| --- | --- |
| 配置版本 `config_version` | `1` |
| 网络 `network` | `bitcoin-testnet` |
| 资产 `asset` | `BTC` |
| 只读扩展公钥 `extended_public_key` | 上一步本地准备并核对的测试收款分支 `tpub...`／兼容 `xpub...`，不能填写示例占位文本 |
| 派生兼容方案 `derivation_profile` | `tatum-v3-bitcoin-v1`，沿用历史配置标识，服务端本地执行派生 |
| 本地恢复校验地址 `recovery_address_0` | 同一分支的索引 0 地址 |
| 本地恢复校验地址 `recovery_address_1` | 同一分支的索引 1 地址，必须与索引 0 不同 |
| 确认策略引用 `confirmation_policy` | `bitcoin-configured-v1`；确认数 `2` 填在系统配置，不填在这里 |
| 代币合约 `contract_address` | BTC 不填写；标准 Bitcoin 模板不会提供此字段 |

BTC、LTC、ETH、USDT ERC20 和 USDT TRC20 的主网及对应测试网均在服务端本地派生。升级后继续使用原渠道配置和预留索引，已有订单地址可照常收款。Tatum 凭证仍用于行情、RPC、订阅和链上查询。见 [D-90](../docs/decisions.md#d-90-服务器本地派生链上收款地址)。

这些字段保存到支付方式 `config` JSON；Tatum Key、HMAC、报价有效期、创世哈希不应添加到模板 JSON。校验地址是本地恢复能力的核对样本，不是所有订单重复收款的地址。新公钥源首次分配订单地址从索引 2 开始；已使用的公钥源继续既有全局计数，不因新增渠道或商户重置。

费用区域首轮填交易百分比费 `0`、固定费 `0`；第二轮改百分比费为 `1`（即 1%，不是 `0.01`）、固定费仍为 `0`，创建新订单验证净额。若该商户有独立费用覆盖，以商户生效配置为准。固定费的单位是 USD，会按冻结币价折算 BTC。链上钱包实际收到总 BTC，平台账本记录扣服务费后的净 BTC；本系统不会链上分走服务费。

建一个仅含此渠道的测试支付组，启用支付组及渠道关联，将测试应用绑定该组；首轮关闭该组的组合付款，单笔限额允许测试金额，避免误路由到法币渠道。保留正常商户、应用、渠道权限与启用校验。

#### 3.2.3 从下单到到账的测试顺序

1. 按 3.2 完成迁移并核对后台值；本节测试值只用于隔离环境。填齐凭证、网络策略及支付方式后，依次开启订阅、核验、历史补查、入账，最后开启 `crypto.checkout_enabled`。日常保存配置无需再执行 `config:cache`；旧订单确认策略、费率和报价仍取原快照，改配置后用新订单测试。
2. 保持调度和队列运行。本地测试可在两个终端分别执行 `php artisan schedule:work`、`php artisan queue:work`；服务器已有调度／Supervisor 时沿用原运行方式。链上准备、订阅、核验、入账及每三小时的补查派发由 Scheduler 调用，单独启动 Queue Worker 不会启动这些定时命令；default 队列 Worker 负责地址补查与手动查询，通知沿用原队列。
3. 从现有统一下单入口创建一笔 `USD 10.00` 订单，使用测试应用和仅含 BTC 渠道的支付组，商户订单号每笔唯一。提交的仍是法币金额／币种，不将 API 的 `currency` 改为 BTC。先用 USD 验证收款，再用 AUD／GBP 等验证法币原始汇率快照与数量上浮。订单金额须满足现有渠道限额。
4. 首次打开前，确认订单为 `unopened`、没有下次准备时间，也没有地址或报价。用浏览器打开返回的付款链接，页面自动提交 `open` 后开始派生地址、报价、补查历史并建立订阅。付款页应展示 `bitcoin-testnet`、BTC 应付数量、独立地址和报价到期时间。Tatum 中应有该地址的有效订阅。没有通过核对前页面不显示可付款地址；不要向两个校验地址付款。
5. 报价有效时，从发送钱包将页面要求的 BTC **精确足额**转到该订单地址，发送手续费另付，不勾选从收款金额扣除矿工费。保存订单号、地址、报价数量、txid、上链高度与时间。当前迟到判定看规范区块时间，报价到期前广播不保证到期前上链。
6. 达到两次确认并完成链上核验后，检查订单支付成功、「虚拟币资金」中 `bitcoin-testnet / BTC` 的净余额和入账凭证，以及服务费。首次零费时净额等于应付；第二轮 1% 费用时按聪向上舍入服务费后扣除。例：应付 `0.00010000 BTC`、1%、固定费 0 时，服务费为 `0.00000100 BTC`，净额 `0.00009900 BTC`。实际应付以冻结报价为准，法币余额不应增加。
7. 同时核对真实 Tatum 投递成功和本系统验签接收记录。只靠历史补查到账只能证明补查可用，不能把 webhook 标为通过。反复刷新付款页及重复运行核验／入账后，余额与原始收入凭证应只增加一次；再建第二单确认地址不同。

BTC／LTC 的规范区块时间允许最多提前服务器时间 7200 秒，历史读取和收款核验使用同一上限，EVM／TRON 仍为 300 秒。2026-11-18 的测试环境实测 BTC Testnet3 链头提前 7019 秒；旧版统一五分钟校验会报 `Invalid history timestamp`，付款页因此持续等待。依据见 [Bitcoin Core](https://github.com/bitcoin/bitcoin/blob/v28.0/src/chain.h) 和 [Litecoin Core](https://github.com/litecoin-project/litecoin/blob/v0.21.4/src/chain.h)。这项修复保留原始区块时间和报价期限判断；若测试链时间提前接近两小时，前文一小时报价示例可能使后续付款转人工审核，正常足额测试应在建新单前为测试环境设置足够的报价时长，例如 `crypto.quote_ttl_seconds=14400`，并核对订阅时长。不能通过改写区块时间或延长已有报价规避审核。

需要定位后台处理阶段时，可在该隔离测试环境逐项运行以下现有命令；不要以命令退出成功替代订单／链上结果核对，部分命令存在下一次重试时间，链上确认仍须真实出块：

```bash
php artisan crypto:prepare-checkouts --limit=5 --no-interaction
# 查询实际付款请求地址；替换以下示例商户 ID、crypto_payment_requests.id
php artisan crypto:scan-history bitcoin-testnet --merchant=123 --request=456 --limit=100 --no-interaction
php artisan crypto:check-addresses --limit=1000 --no-interaction
php artisan crypto:maintain-subscriptions --limit=5 --no-interaction
php artisan crypto:verify-receipts --limit=25 --no-interaction
php artisan crypto:settle-payments --limit=100 --no-interaction
```

`crypto:prepare-checkouts` 处理某一单时抛出异常，会在应用日志写入 `Crypto checkout preparation failed for order.`。用 `order_no` 查平台订单，或用 `merchant_id` 和 `merchant_order_no` 查对应商户的订单。`step` 给出出错时的应用方法调用路径，`cause` 说明失败原因。有 `provider_http_status` 时，可结合该 HTTP 状态码判断提供商返回了什么错误。命令行仍显示本轮处理数量、每条记录的状态和阶段，以及失败时的异常类型、源文件、行号和可用的提供商 HTTP 状态码。没有到期任务时，命令会显示下次计划时间或提示没有待办。部署中的增量迁移会把尚无地址和报价的旧初始待办改为 `unopened`，保留已预留的索引。已有派生地址、报价、订阅和迟到款补查按原进度继续。

每单首次准备失败后最多再重试 3 次。订阅监控明确记录本次核对失败时，即使本轮输出 `0 failed` 也会计数。仅等退避或继续补查不计数。累计第 4 次失败会报错并停止该单的付款准备，刷新页面或重新运行命令都不会重启。已有地址仍会核验来款。部署脚本 `deploy.sh` 自动执行计数迁移，旧订单带 `preparation_retry` 标记的从 1 次起算，其他订单从 0 次起算。

若出现 `Provider HTTP status: 429`，表示提供商限流，见 [Tatum 429 说明](https://docs.tatum.io/docs/error-429)。RPC、行情、历史查询和订阅读取会遵守 `Retry-After`（秒数或 GMT HTTP 日期），每次调用仍最多两次尝试；缺失／无效值至少等一秒。单次建议等待超过五秒时不占用后台处理窗口、不提前进行第二次请求，保留既有任务重试机制。相同 HMAC 的 PUT 配置可安全重试，创建订阅 POST 仍先查回结果，不盲目重复创建。持续限流时核对 Tatum 控制台的实际套餐、账户并发和剩余 Credits；退避处理不代表增加供应商配额。

`checking` 且 `0 failed` 时，付款页可能仍在等待补查或订阅重试，地址尚未发布。若地址预留已是 `derived`、付款请求已生成，而监控记录为 `remote_identity_mismatch`，应检查订阅身份。Tatum 可能返回顶层 `chain=bitcoin-testnet`、`attr.chain=BTC`；代码仅在顶层网络与当前监控完全一致时接受所属网络的旧币种代码（BTC／LTC／ETH／TRON），同时继续核对订阅 ID、地址、回调和启用状态。缺少明确网络的币种代码、主／测试网冲突仍拒绝，接口兼容依据见 [Tatum 网络字段说明](https://docs.tatum.io/reference/getsupportedalertchains)。剩余准备次数内可继续核对已有订阅，保留当前地址、付款请求和订阅 ID。

`checking (subscribing)` 表示正在核对订阅。标准部署的增量迁移支持 BTC、LTC、ETH、ERC20 和 TRC20 新地址保存派生前的区块高度与哈希，TRC20 还保存毫秒时间。首次创建订阅遇到超时会按原回调 UUID 核对远端。升级前的监控同样先查远端。新地址在订阅核实后从派生高度做一次完整交接补查。恢复旧地址时先补查监听空档。如果升级前的预留缺少派生区块哈希且尚未生成报价，则从高度 0 开始补查。订阅失败时，付款准备和订阅维护共用监控记录上的 `next_attempt_at`。订阅恢复后再补查交接窗口，若先到报价期限，则补查等待期间的付款。旧的 `quote_not_payable` 记录会在维护任务到期时核对远端，确认没有该订阅或成功退订后进入 `cold`，并沿用整单第 3、7 天的补查计划。

首轮成功后再做异常测试：

| 用例 | 预期结果 |
| --- | --- |
| 少付／多付 | 不按正常足额款直接完成入账；核验及补查后进入对应状态或人工复核 |
| 报价过期后转入旧地址 | 找回原订单，按迟到款处理，不命中新订单 |
| 测试环境短暂阻断回调，再点订单“查询链上到账” | 不等待三小时即入队，地址 API 发现交易后由 RPC 核验；区分回调重投和补查，不重复入账 |
| 过期链接重新打开／重新报价 | 先补查旧地址；有款先核验处理，无款且覆盖完整、链头已越过到期时间后才允许显式重新报价及新地址 |
| 单独关闭新下单开关 | 新建链上单停止，已有单的发现、核验和入账继续 |

测订阅到期时，可对**新测试订单**使用报价 `300` 秒、订阅 `600` 秒等短值。订阅期限至少覆盖报价；到期在历史功能开启、远端身份核对及取消成功后，记录实际取消时间并创建第 3／7 天计划，不再等待持续扫描接管。已发现的未确认交易继续核验。BTC 长时间不出块仍可能使付款页的链头新鲜度检查失败，不能绕过。退款／取款依旧是人工审核核销，真实钱包归集另测。

#### 3.2.4 两轮地址补查升级与验收

新增迁移 `2026_11_18_111740_create_crypto_address_checks_table`，需要上线执行。已有 `deploy.sh` 自动按“迁移 → 初始化旧退订计划 → 重启队列”推进；无需在正式库重建数据。若不用该脚本，沿用本站部署账号和 PHP 版本执行：

```bash
php artisan migrate --force --no-interaction
php artisan crypto:check-addresses --initialize --no-interaction
php artisan queue:restart --no-interaction
```

初始化只读本地取消记录并补缺计划，不调用 Tatum，重复执行不重置已完成计划。存在审计记录时新迁移的 `down()` 会拒绝删除；生产优先向前修复。原有 `schedule:run` 保持每分钟触发，代码内每三小时派发一次到期补查；手动按钮直接进入 default 队列。移除运维层自行添加的全网 `crypto:scan-history` cron，该命令现必须明确 `--merchant` 和 `--request`。

- 核对实际退订时间 T0：只产生 day3/day7 两条，due_at 分别为 T0+72 小时和 T0+168 小时。到期后最近一轮三小时调度派发，队列等待另计；不会承诺恰好在截止秒完成。
- 在独立测试环境让真实时间经过两轮，或由自动化测试使用时间旅行覆盖；不要修改服务器系统时间或正式订单计划。到期前无查询，到期后记录完成、分页进度及结果；完成后再次派发不增加 Tatum 请求。
- 在退订空档转入旧地址，第 3／7 天应归属原订单并按迟到款规则审核。第 7 天后转入不会再自动轮询；点“查询链上到账”或合法重开付款链接补查，仍不改变地址归属。
- 查询中遇到限流／失败，不记完成并保留分页。每轮最多三次失败后停止自动请求；排除故障后可点手动查询。队列超时也保留失败状态。暂停服务直到两轮均到期时，只执行第 7 天完整查询，第 3 天记录由该次结果覆盖。
- 重开付款页恢复订阅或手动查询，不重置两轮。重新报价的旧地址一起查；反复点击一分钟内复用手动任务，既有已入账交易不重复记账，多个历史地址同时有款进入审核。
- 平台／商户只能查当前权限内订单；撤销商户归属或权限后，已有页面／排队任务不能继续查询。法币订单仍使用原网关查询按钮。
- 查看系统配置 `crypto.history_scan_interval_seconds` 的新说明：它仍是付款页／人工核账的结果新鲜度窗口，**不是三小时调度间隔**。第 3／7 天和三小时周期固定于本次实现，不需要新增密钥或私钥。

两轮查询不等于两次 HTTP 调用：分页、链身份／链头、ETH 内部转账和发现交易后的 RPC 核验分别计费。真实测试需记录 Tatum Credits、索引延迟、各网络 API 权限及完成耗时。

#### 3.2.5 钱包只读同步与离线清单

第三阶段适用于已通过公开配置导入并建立来源绑定的渠道。桌面端可核对历史地址和收款状态。服务器不接收钱包私钥，也不发送归集指令。仅启用链上收款或手工填写扩展公钥不会产生设备授权。

**上线前检查**

1. 将 `APP_URL` 设为钱包实际访问的 HTTPS 站点根地址，例如 `https://pay.example.com`，使用小写主机名，不附路径、查询参数或默认端口。服务端签发配对码及导出离线清单都要求该配置和 PHP Sodium 的 `sodium_crypto_sign_verify_detached` 可用。检查实际 PHP-FPM 运行环境，不能只检查 CLI。各实例保持相同的 `APP_URL` 和原有 `APP_KEY`。站点变更前先撤销旧授权，变更后重新配对。
2. 按[日常自动部署](#9-日常自动部署)发布。[部署脚本](../deploy.sh)缓存配置、执行增量迁移、登记权限、补齐支付模板并缓存路由。检查[三张新表](../docs/database.md#钱包只读授权与地址版本)及 `php artisan route:list --path=wallet/v1 --no-interaction` 的五条路由（含第四阶段凭证核查）。同步由桌面端主动发起，不新增定时任务或队列，也不要求服务器安装 Electron。
3. 为 `/wallet/v1/*` 提供可信 TLS 证书，确保 Laravel 识别到 HTTPS 和正确的外部主机及端口。[项目默认](../bootstrap/app.php)只信任 Cloudflare 网段的代理头。保留请求方法、原始路径、查询参数顺序、正文、`Authorization`、`X-Wallet-Time`、`X-Wallet-Nonce` 和 `X-Wallet-Signature`。关闭该路径的缓存、重定向和交互式挑战。服务器与设备均需校时，签名允许相差 120 秒。
4. 禁止代理、CDN、应用调试及错误追踪工具记录钱包接口和后台 Livewire 的请求与响应正文。剔除认证头、签名、随机值、地址引用和查询参数，避免把配对码、凭证、清单或动态验证码写进日志。排查时使用路由名、状态码、耗时和数据库访问审计。

**授权与撤销**

- 操作者须有「管理支付方式」。按需分别授予「导入钱包公开配置」`crypto_wallet.import`、「配对只读钱包设备」`crypto_wallet.pair`、「导出钱包地址清单」`crypto_wallet.export`、「核对 BTC 和 LTC 手动归集凭证」`crypto_wallet.sweep_check`、「核对 ETH 和 ERC20 手动归集凭证」`crypto_wallet.evm_sweep_check` 和「核对 USDT-TRC20 手动归集凭证」`crypto_wallet.tron_sweep_check`。商户默认角色和平台共享角色均不自动获得这六项权限。商户角色模板会同步至各商户同名默认角色。给代理单独授权时，超级管理员在「平台管理 → 管理员」选择目标商户级管理员的「钱包权限」，用本人动态验证码确认。
- 单商户对账在「支付方式 → 钱包管理」选择「配对只读设备」或导出，使用本人动态验证码。平台主网归集请用[授权渠道归集](#绑定钱包的主网归集)。商户自有渠道只允许该商户账号操作。系统渠道只允许原归属管理员操作，每次选择一个启用中的订单商户。解除渠道分配后，原授权无法继续同步。确有历史地址时，渠道所有者可为该商户单独重新配对查账。该对账授权不能归集，重新分配后须重新签发单商户查账配对。超级管理员不能代其他所有者配对或下载清单。
- 将一次性配对内容在 5 分钟内粘贴到自己的钱包，核对站点和商户后完成兑换，随后清空剪贴板。单商户设备授权有效 30 天。[平台主网归集设备](#绑定钱包的主网归集)单独按渠道永久配对。同账号、渠道和商户完成新配对后旧设备失效。遗失设备时立即选择「撤销钱包授权」并通过动态验证码。系统渠道所有者可以选择单个商户或整个渠道。撤销单商户配对不会取消其现有的渠道分配。超级管理员可紧急撤销其他渠道的全部授权。撤销同时清除范围内的待用配对码，已下载的数据仍需另行保护。
- 收回配对或支付方式管理权限后，后台角色同步与账号编辑会检查实际权限，仍有其他有效授权的账号可继续使用。账号停用、账号所属商户或超级管理员身份变更会撤销旧设备。后台禁用或软删除商户、软删除渠道时，模型事件撤销对应范围内的配对码和令牌，恢复后需重新配对。直接批量更新数据库会绕过模型事件。仅停用收款渠道仍保留历史对账权限。平台主网渠道配对按当前分配关系核对，商户停用后自动退出归集范围，仍有效的其他商户不受影响。

**容量与验收**

离线文件 `sscpay-wallet-addresses.json` 最多包含 5,000 个地址，最大 8 MiB。更大的范围使用在线同步，每页最多 100 条。[同步服务](../app/Services/CryptoWalletSyncService.php)在首次快照和每轮增量开始时，持有绑定行锁，按每批 200 个地址扫描该商户、该渠道的全部历史记录，续页沿用本轮版本上限。减小页长无法减少首轮扫描量。上线前用接近实际规模的测试数据检查首屏耗时、数据库锁等待、版本表增长和同一共享渠道并发访问。桌面端单次 HTTPS 请求超时为 20 秒，大渠道应错峰同步。

在独立测试环境验证两个商户共用渠道时互不可见、旧地址状态变化能进入后续同步、单商户撤销不影响另一商户。检查多实例共享限流缓存。[默认限流](../app/Providers/AppServiceProvider.php)为配对每 IP 每分钟 10 次，读取每 IP 每分钟 240 次且每令牌每分钟 60 次。遇到 `429` 应降低请求频率。来源或历史配置快照无法核实时，先核对原绑定、分配及报价记录，避免通过修改来源绕过检查。

### 3.2.6 BTC 和 LTC 测试网手动归集

第四阶段沿用上一节的设备授权和部署流程。`deploy.sh` 调用的 `PermissionSeeder` 登记新增的凭证核查权限，无新增服务端迁移、签名进程或定时任务。允许配对设备通过 HTTPS 访问 `GET /wallet/v1/sweep-check/{ref}`，保留签名中的 `destination_key` 查询参数并从日志剔除。该值可关联已知地址。每次请求都重新核实原保管方、实际订单商户、配对权限和归集凭证核查权限。撤销核查权限会阻止新归集和原交易重播，不影响仍获授权的普通同步。

[钱包试用](../docs/sscpay-wallet-development-plan.md#第四阶段试用)仅限 BTC Testnet3 和 LTC 测试网。使用可信的 [Esplora 兼容索引器](https://github.com/Blockstream/esplora/blob/master/API.md)，须支持区块头、创世块、链顶、地址统计、UTXO、交易原文、Merkle 证明、花费状态、6 区块费率和交易广播。远端用 HTTPS，本机可用回环 HTTP。节点禁止跳转，不在地址中填写认证信息或查询参数。先确认与平台配置为同一网络，缺少接口、交易证明或可靠费率时停止。保护桌面账号、系统密钥库及[本地交易档案](../docs/database.md#钱包手动归集记录)。每个收款来源只运行一台签名设备。迁移或回退前停止签名，保存原设备并查清全部在途交易，恢复钱包备份不会恢复该设备的输入占用。

### 3.2.7 Sepolia 测试网手动归集

1. 按上一节保留 HTTPS、签名头、路径和查询参数。日常部署已用 `PermissionSeeder` 同步 `crypto_wallet.evm_sweep_check`。第五阶段没有新平台迁移、常驻任务或服务器签名依赖。仅在相应测试账户上按需授权。撤销该权限会阻止新核查与原文重播，设备上仍可查询已签交易。
2. 核对 `crypto.evm_min_confirmations.ethereum-sepolia`。使用 USDT-ERC20 时，`crypto.test_tokens.ethereum-sepolia` 须登记独立的六位小数测试合约，与收款配置一致，转账模拟须返回 true。更换合约前核对旧渠道及在途任务。禁止将正式 USDT 地址填作测试合约。
3. 用[桌面钱包](../docs/sscpay-wallet-development-plan.md#第五阶段试用)连接可信 Sepolia JSON-RPC。须支持链 ID 11155111、最新与最终确定区块、待处理状态、按区块哈希读取账户与合约、模拟调用、估算 Gas、优先费、原文广播、交易查询及回执。代币来源 ETH 不足时需要节点支持在模拟与估费中临时覆盖余额。仅接受 HTTPS 或回环 HTTP，地址中不带用户名、密码、查询参数或片段。节点会收到地址、哈希和调用数据。避免代理记录敏感请求。
4. 每个保管方用独立备份和总钱包。仅用测试 ETH 准备手续费账户。先做低额测试，逐笔查到最终确认。发现广播结果不明、合约回滚、nonce 冲突或区块变化时先保留[归集记录](../docs/database.md#钱包手动归集记录)并复核，禁止清空状态重做。

### 3.2.8 Shasta 测试网手动归集

1. 复用设备授权、签名和「核查归集凭证」路由。按 3.2.6 保留 HTTPS 与签名查询参数，过滤日志中的敏感值。常规部署的 `PermissionSeeder` 会登记 `crypto_wallet.tron_sweep_check`，仅给负责该测试钱包的人员授权。没有新增平台数据库迁移、后台任务或签名依赖。原配对权限和其他网络的核查权限不能用于 Shasta 转出。
2. 在创建测试报价前设置 `crypto.tron_min_confirmations.tron-shasta`、`crypto.genesis_hashes.tron-shasta` 和 `crypto.test_tokens.tron-shasta`。按[钱包常量](../wallet/src/core/tron.ts)独立核实 Shasta 创世块。使用专用六位小数测试合约，要求 `decimals()`、`balanceOf(address)` 和 `transfer(address,uint256)` 可模拟，转出返回 true 并有唯一对应的 Transfer。下单快照、绑定与当前设置须兼容，确认数取两者较高值。更换配置前先处理在途交易和未撤回的委托。
3. [钱包 0.6.0](../docs/sscpay-wallet-development-plan.md#第六阶段试用)使用可信的 Shasta FullNode HTTP 接口，须支持 `/wallet` 和 `/walletsolidity`，使用 HTTPS 或仅本机 HTTP。提供区块详情、交易和固化回执、账户资源、链参数、`triggerconstantcontract`、`getdelegatedresourcev2`、`getcandelegatedmaxsize`、`gettransactioncountbyblocknum` 及 `/wallet/broadcasthex`。优先使用独立节点，老节点或限流网关可能无法完成多次复核与过期区块扫描。勿把节点密钥写在地址里。
4. 使用独立的测试单签钱包。先小额核对激活、可用能量与带宽、补款和手续费，再查每笔交易的固化结果。委托只动用本保管方专用账户已有的可委托能量。撤权后仍能查链，继续、回收及原文重播需要原保管方在原商户及渠道下重新授权。保留[本机档案](../docs/database.md#钱包手动归集记录)。切勿删除数据库、并行启动同一助记词或将测试备份用于正式资产。

### 3.2.9 自动归集测试环境

1. 先部署兼容版本的 Laravel 应用，再按[启动说明](../docs/sscpay-wallet-development-plan.md#第一阶段试用)更新独立桌面钱包。原部署脚本、钱包设备配对及各网络归集核查权限继续适用。没有新的服务端迁移、调度器或代签服务，不在服务器保存自动归集开关或私钥。
2. 网关保留完整设备签名与原始 URL。自动查询固定为 `GET /wallet/v1/sweep-check/{ref}?automatic=1&destination_key={摘要}`，顺序不能变，禁止缓存并在代理和应用日志中隐藏凭证及查询参数。保留手动接口的原始格式。旧服务器不支持新查询时停止自动操作，禁止改用手动接口绕过。核对 `auto-sweep-check` 和 `auto-sweep-denied` 访问审计。
3. 在同一台可信设备上操作。核对系统时钟、系统安全存储、独立的测试备份、节点限流和本地通知。每个来源先完成有效报价内的普通收款、入账和向指定总钱包手动归集，查链确认后才能在[钱包内手动开启](../docs/sscpay-wallet-development-plan.md#第七阶段试用)。费用账户使用 [Sepolia](#327-sepolia-测试网手动归集) 或 [Shasta](#328-shasta-测试网手动归集) 既有分支。无需启用开机启动。
4. 核对试运行、审批、首次小额转出、重复入账防护、急停和重启关闭。自动归集不改变平台对账规则。紧急情况先在钱包全部关闭，再视情况撤销设备配对。升级、迁移或回退前核清在途交易，保留系统密钥库和[本机记录](../docs/database.md#钱包手动归集记录)，禁止用旧快照重置当日额度。

### 3.2.10 钱包候选包与回退

**0.9.6 的本地候选包仅供验收，五种资产主网转出关闭。** 中英文「支付方式 → 归集指南」和静态界面图随网站部署。正式包走[自动发布](#3211-钱包自动发布)。本节的候选包构建用于独立验收，日常网站部署无需安装 Electron 或手工打包。

**构建与核对**

1. 在独立可信构建机核查锁文件和版本，按[钱包启动说明](../docs/sscpay-wallet-development-plan.md#第一阶段试用)安装独立依赖。用 Node.js 24.7 以上版本。在 `wallet/` 运行 `npm audit`、`npm test` 和 `npm run test:desktop`。桌面回归需要图形会话。另用 `node --test dist/test/capacity.acceptance.js` 执行容量测试。预留数 GB 临时空间。
2. 在 macOS Apple Silicon 构建机执行 `npm run package:mac`、`npm run package:linux` 和 `npm run package:win`。需有 macOS 开发工具、npm 离线缓存及准确版本的 Electron 包。Windows 交叉构建另用 NSIS 3 与 7-Zip（`brew install makensis sevenzip`），不会安装到支付服务器。若缺失，从 [Electron 官方发布页](https://github.com/electron/electron/releases)取得与锁文件一致的 `electron-v45.8.2-darwin-arm64.zip`、`electron-v45.8.2-linux-x64.zip` 和 `electron-v45.8.2-win32-x64.zip` 放入 `wallet/release/cache/`。[打包程序](../wallet/scripts/package.mjs)比对锁定版本和 SHA-256，重新编译、从缓存安装运行依赖，归档中包含 `components.json`。仅在可信构建机对自行生成的包运行 `npm run test:package` 和 `npm run test:windows`。后者静态解包核对，原生安装测试由隔离的 Windows 任务执行。检查所有编译模块、界面、服务文件和权限，并在匹配的系统上隔离启动。跨平台检查不会启动另一系统的包。
3. 当前产物为 `release/SSCPay-Wallet-0.9.6-darwin-arm64-candidate.zip`、`release/SSCPay-Wallet-0.9.6-linux-x64-candidate.tar.gz` 和 `release/SSCPay-Wallet-0.9.6-win32-x64-candidate.exe`。macOS 候选包与正式包使用同一套 [Ad Hoc 签名与解包自检](#macos-自有签名与安装)。候选包不能作为正式版分发。
4. 如需进行候选包验签演练，在隔离环境使用独立测试密钥对 `<安装包>.json` 原始字节做 Ed25519 签名，保存为 `<安装包>.sig` 的 64 字节二进制。也可在三份候选包完成上述检查后，在已安装 `osslsigncode` 的构建机执行 `WALLET_EXPORT_TEST=all npm run test:windows-sign`。脚本使用临时证书重签 Windows 包，再用同一对临时 Ed25519 密钥签署并复核三份候选清单。输出到 `release/self-signed-test-*/`，仅保留测试包、清单、签名和公钥材料。即使签名有效，服务器也拒绝发布候选清单。
5. 操作者从独立可信渠道获取校验工具、预期版本和发布公钥，核实公钥指纹。在受保护的本机目录保留安装包及同名 `.json` 和 `.sig`。从可信版本的 `wallet/` 工作区运行下列命令。`ARCHIVE` 为原始归档路径，`TRUSTED_PUBLIC_KEY` 为 Ed25519 SPKI PEM 公钥路径，`EXPECTED_VERSION` 为独立确认的版本号，不带 `v`。确认输出为正式包且平台与设备匹配后才解包。禁止使用下载包自带的验证程序建立信任。

```bash
npm run verify:release -- "$ARCHIVE" "$TRUSTED_PUBLIC_KEY" "$EXPECTED_VERSION"
```

**安装与启动**

- Windows 10/11 x64 使用受支持且已更新的本地用户环境。安装前按[自有签名说明](#windows-证书与原生回归)验签，核对独立获取的证书指纹及安装包 SHA-256。遇到系统阻止或核对失败时停止安装。退出旧版后双击安装，当前用户可从开始菜单打开。安装目录为 `%LOCALAPPDATA%\Programs\SSCPay Wallet`，卸载只删除程序文件及注册项，保留 `%LOCALAPPDATA%\SSCPay Wallet\User Data` 和独立备份。升级或卸载前先核清在途交易。每个保管人使用独立的 Windows 用户，数据路径不允许重定向或目录联接，导出及备份使用支持硬链接的本地 NTFS 目录。系统[安全存储](https://www.electronjs.org/docs/latest/api/safe-storage)无法防御同用户下的恶意进程。
- macOS 13 及以上的 Apple Silicon 设备按[安装说明](#macos-自有签名与安装)完成验签并安装。新版本首次启动只打开本机钱包，核验来源和旧交易。勿复制运行中的数据库。测试机可用应用内可执行文件的 `--self-test` 在隔离目录核对首页和沙箱后退出，此模式不能打开备份或签名。
- Linux x64 仅支持非 root 本地图形桌面。需要 Chromium 用户命名空间沙箱、桌面密钥库、[图形会话目标](https://www.freedesktop.org/software/systemd/man/latest/systemd.special.html)及 [loginctl](https://man7.org/linux/man-pages/man1/loginctl.1.html)。[Electron 的锁屏事件](https://www.electronjs.org/docs/latest/api/power-monitor)未覆盖 Linux。程序检查本机图形会话的 UID、座席、活动状态和锁定提示，并在签名和最终授权时复核。仅无人值守任务允许同一用户的本地活动会话锁屏。切换用户、远程会话或状态无法确认时停签。实测锁屏和切换用户时 `LockedHint`、会话状态与程序响应是否一致。不能可靠上报的桌面不得作为签名机。禁用明文密钥后端，禁止以 `--no-sandbox` 绕开限制。
- Linux 验签成功后以签名机普通用户解包到全新的 `~/.local/opt/sscpay-wallet`，确认所有文件仅本人可修改。放置[用户服务](../wallet/scripts/sscpay-wallet.service)后在该用户本地图形会话执行下列命令。服务只启动桌面钱包，不提供 HTTP 签名服务。登录恢复须另在本机授权[无人值守](#无人值守自动归集)。

```bash
install -d -m 700 "$HOME/.config/systemd/user"
install -m 600 "$HOME/.local/opt/sscpay-wallet/sscpay-wallet.service" "$HOME/.config/systemd/user/sscpay-wallet.service"
systemctl --user daemon-reload
systemctl --user start sscpay-wallet.service
systemctl --user status sscpay-wallet.service
```

**停签与回退**

1. 先「停止自动归集并锁定」，记录受影响来源、原交易 ID、手续费、额度和在途状态。必要时在「钱包管理」暂停或撤销平台主网渠道归集。单商户查账配对可单独撤销。后台停用受影响的新收款入口时保留历史监听、补查、回调、核验与审计。撤权无法撤回已发交易。
2. 完全退出桌面程序。Linux 另执行 `systemctl --user stop sscpay-wallet.service`。对停止写入的[本地交易库及恢复文件](../docs/database.md#钱包手动归集记录)、系统密钥库和原备份分别保全。禁止同时运行两台签名设备、删库、恢复旧快照重置占用或退回旧版撤权记录。
3. 若平台需回退到不支持这些权限检查的版本，先在网关阻断归集核查路径，保留其他支付接口。钱包优先使用同版或更高版本的已验证修复包。旧程序无法证明理解新记录时，仅可在隔离环境只读核对，不能降级签名。保留当前数据库和历史绑定。
4. 重新上线前使用第二个可信节点逐笔确认原交易、补费、委托和余款。核对订单及台账，解除重复广播风险。保管方与财务分别复核后，在原有效范围重新配对，先手动试转，最后才按来源低限额恢复自动归集。执行[故障交接与复核](../docs/sscpay-wallet-development-plan.md#125-演练和交接)。

---

### 3.2.11 钱包自动发布

[GitHub Actions](../.github/workflows/wallet-release.yml)按分支打包、签名并保存三平台制品。服务器直接将对应版本下载到本机私有目录，独立验签后开放后台下载。**每个渠道保留最近 4 个完整版本，每个平台各 4 份。** 普通网站改动不触发打包。

| 分支 | 构建条件与版本 | GitHub 环境（仅允许同名分支） | 站点 |
|---|---|---|---|
| `dev` | `wallet/` 内容变化即构建，版本为 `0.9.6-dev.<40 位 wallet 目录树 ID>`。网站单独变动时复用同一版 | `wallet-dev-windows`、`wallet-dev-publish` | 测试站设 `APP_ENV=staging`。也支持 `local`、`testing`。独立应用 SSCPay Wallet Dev，只能使用测试网 |
| `main` | 提升 [package.json](../wallet/package.json) 的三段数字版本并同步锁文件后构建，如 `0.9.6` | `wallet-windows`、`wallet-publish` | 正式站设 `APP_ENV=production`。保留正式包防降级和独立主网准入 |

正式发版可在 `wallet/` 执行 `npm version patch --no-git-tag-version --ignore-scripts` 并一起提交两个版本文件。各段不超过 65535，正式版本须高于 0.8.0 及上一正式版。切勿用相同版本号替换已发布包。开发版另有独立安装和数据目录，不要导入正式助记词、凭证或备份。

**服务器配置**

使用本项目签名的测试站、正式站，通常只需各自在服务器的 [`.env`](../.env.example) 添加 **`WALLET_ARTIFACT_TOKEN`**，然后按下方步骤重新部署。PHP CLI 需要 `sodium` 和 `zip` 扩展。

使用一枚长期只读令牌时，打开 [GitHub 创建页面](https://github.com/settings/personal-access-tokens/new?name=SSCPay+Wallet+Artifacts&target_name=tkloespikgit&expires_in=none&actions=read)，确认 Resource owner 是 `tkloespikgit`，Repository access 选 **Only select repositories** 并仅勾选 `sscpay-server`。核对 **Actions → Read-only** 和默认的 Metadata 读取权限。账号策略允许时，Expiration 可设为 **No expiration**。复制生成结果到两台服务器的 `WALLET_ARTIFACT_TOKEN`，不要写进 GitHub Actions、仓库或示例文件。两站共用时，撤销后需同时更新。即便不设到期日，[GitHub 也会移除一年未使用的个人令牌](https://docs.github.com/en/authentication/keeping-your-account-and-data-secure/managing-your-personal-access-tokens)。

| 服务器设置 | 用途 |
|---|---|
| `WALLET_ARTIFACT_TOKEN` | 在 GitHub 个人 Settings → Developer settings → Personal access tokens → [Fine-grained tokens](https://docs.github.com/en/authentication/keeping-your-account-and-data-secure/managing-your-personal-access-tokens#creating-a-fine-grained-personal-access-token) 创建令牌。只选目标仓库，Repository permissions → [Actions 设为 Read-only](https://docs.github.com/en/rest/actions/artifacts#download-an-artifact)。令牌仅存于服务器，注意有效期 |
| `WALLET_BUILD_REPOSITORY` | 默认 `tkloespikgit/sscpay-server`，仅在更换仓库时填写 `owner/repo` |
| `WALLET_BUILD_TOKEN` | 可选。仅在需要缺包自动补建时授予该仓库的 [Actions 读写权限](https://docs.github.com/en/rest/actions/workflows#create-a-workflow-dispatch-event)。若已配置此令牌，`WALLET_ARTIFACT_TOKEN` 可留空，读取时会沿用它。两个令牌均为空时，本地已发布版本仍可下载，服务器无法拉取新版本 |

- [部署脚本](../deploy.sh)识别 `dev` 或 `main` 时，[发布配置](../config/wallet-release.php)默认选择对应渠道的公钥。若使用自己的签名，请分别设置各自的 `WALLET_RELEASE_PUBLIC_KEY`。**显式填写空值会停用发布和下载**。站点只保留验签公钥，签名私钥和 PFX 禁止放在服务器。
- 原来设置 `WALLET_RELEASE_DISK=oss` 的站点重新部署后自动改用 GitHub。钱包发布不再读取 `WALLET_OSS_*` 或访问 OSS，原有云端文件不会被删除。保留业务所需的 `OSS_*` 配置。若曾显式设置 `WALLET_RELEASE_DISK=local`，改用直下载时需删除该项或设为 `github`。
- 升级前让旧版 `wallet:sync` 结束。同步命令和调度器使用同一渠道的 `.sync.lock`，进程退出会自动释放锁。不要手动删锁或清空运行中的临时目录。

**GitHub 签名配置（仅首次）**

已有两套签名材料时跳过生成步骤，保留原密钥。首次初始化在受控 Mac 或 Linux 电脑准备 Node.js 24.7+ 和 OpenSSL 3+，从项目根目录执行[初始化工具](../wallet/scripts/init-signing.mjs)。目标是所有 Git 仓库以外的新目录，父目录须归本人且其他用户不可写。若 Mac 默认使用 LibreSSL，可先执行 `export PATH="$(brew --prefix openssl@3)/bin:$PATH"`。

```bash
cd wallet
npm run signing:init -- "$HOME/SSCPay-Signing"
```

1. 工具离线生成 `dev/` 与 `main/` 两套独立 Ed25519 密钥、自签 Windows 证书、随机密码和配置模板。**目录含明文私钥材料与密码，禁止提交或整体上传。** 加密离线备份，分开保管 PFX 与密码。通过独立渠道交付各自的 `release-public.pem`、`release-public.sha256`、`windows/windows.sha256` 和预期版本。
2. 保护 `dev` 和 `main`，审查工作流、依赖和签名脚本。按 [GitHub 环境说明](https://docs.github.com/en/actions/how-tos/deploy/configure-and-manage-deployments/manage-environments) 创建上表四个环境，逐个限定可部署分支，不允许标签及另一分支使用。环境若要求人工批准，构建会等待审批。
3. 分渠道配置下表。模板里的 `RELEASE_ENABLED` 默认关闭，核实后再开启对应仓库开关。

| 生成文件（相对于渠道目录） | 填写位置和内容 |
|---|---|
| `github-variables.env` | 仓库 Settings → Secrets and variables → Actions → Variables，逐项使用文件中的完整变量名。开发设置 `WALLET_DEV_RELEASE_PUBLIC_KEY`、`WALLET_DEV_WINDOWS_CERT_SHA256`、`WALLET_DEV_RELEASE_ENABLED=true`，正式设置 `WALLET_RELEASE_PUBLIC_KEY`、`WALLET_WINDOWS_CERT_SHA256`、`WALLET_RELEASE_ENABLED=true` |
| `github-secrets/<对应 windows 环境>/` | 在**对应环境**的 Secrets 录入同名文件的内容 `WALLET_WINDOWS_PFX` 和 `WALLET_WINDOWS_PFX_PASSWORD` |
| `github-secrets/<对应 publish 环境>/` | 在对应环境的 Secrets 录入同名文件 `WALLET_RELEASE_SIGNING_KEY`。两个渠道的环境 Secret 名相同，值须分开 |
| `server.env.example` | 按上方服务器说明合并本渠道设置。旧模板中的 OSS 参数和 `oss.env.example` 不再使用 |

如果 Windows 签名提示「凭据未传入」，先核对对应环境下的两个 Windows Secret，再检查[主工作流](../.github/workflows/wallet-release.yml)的 `sign-payload` 和 `sign-installer` 是否都按名称传递这两项凭据。[GitHub 的可复用工作流](https://docs.github.com/en/actions/how-tos/reuse-automations/reuse-workflows#using-inputs-and-secrets-in-a-reusable-workflow)即使设置了环境也需要调用方显式传递。修复工作流后须运行新提交，[重跑原任务仍使用原提交](https://docs.github.com/en/actions/how-tos/manage-workflow-runs/re-run-workflows-and-jobs)。无需将私钥复制到仓库级 Secrets。

**缺包自动补建（可选）**

仅在可信服务器设置 `WALLET_BUILD_TOKEN`，该权限可操作本仓库其他工作流。仓库[默认分支必须包含支持手动触发的工作流](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax#onworkflow_dispatch)。

- [补建服务](../app/Services/WalletBuildRequest.php)只在实际同步缺少完整签名包时请求构建，按仓库、渠道、提交和版本检查运行记录并用共享缓存去重。已有排队、运行或已发布记录时不重复构建。若发布中断，先检查 GitHub Actions 并重试原任务。已发请求按运行编号核对，远端分支已向前移动时先部署对应分支最新提交。
- 手工恢复可在 Actions 选择 `Publish SSCPay Wallet` 对应分支，输入 `expected_commit`（`git rev-parse HEAD`）及 `expected_release`（同步命令显示的完整版本，开发版后缀取 `git rev-parse HEAD:wallet`）。提交、渠道或版本有一项不一致即停止。不要重复构建已经写入过的同版文件。

#### macOS 自有签名与安装

Mac 构建使用 Apple Silicon 运行器和系统自带的 `codesign`。无需 Apple 开发者账号、开发者证书、公证密钥或单独的 macOS 签名环境。流水线不会将应用提交给 Apple，也不需要商店账号。旧环境中钱包专用的 Apple 凭据已不再使用，可在确认没有其他工作流依赖后撤销。

- [签名脚本](../wallet/scripts/sign-mac.sh)从内到外给动态库、框架、辅助进程和主应用做 Ad Hoc 签名。保留 Hardened Runtime。由于 Ad Hoc 没有 Team ID，加载内置 Electron 框架的应用进程保留 JIT 和[库验证例外](https://developer.apple.com/documentation/bundleresources/entitlements/com.apple.security.cs.disable-library-validation)。后者会减弱进程对外来库的防护，安装和运行目录不得允许不受信任的用户写入。
- [解包测试](../wallet/test/packaged.e2e.mjs)检查应用标识、版本、签名、授权项和沙箱，实际启动后篡改隔离副本，要求严格验签失败。Ad Hoc 只检查应用内容完整性。发布者身份由独立可信的 Ed25519 公钥和最终 ZIP 的签名清单验证。
- 商户从「支付方式 → 归集指南」下载 macOS ZIP、同名 JSON 与 SIG。先按[清单验签](#3210-钱包候选包与回退)核实版本、签名和文件摘要。解压后将 `SSCPay Wallet.app` 放入「应用程序」。仅支持 Apple Silicon、macOS 13 及以上。**未经 Apple 公证，Gatekeeper 可能阻止打开。** 本机启动通过不代表下载到另一台 Mac 后会获准运行。系统拦截、提示损坏或风险时停止安装并联系管理员，保留系统防护。参见 [Apple 安全打开应用说明](https://support.apple.com/zh-cn/102445)。
- 手动升级前先停签，核清在途交易，确认加密备份可恢复，完全退出旧版后再替换应用。保留用户目录与钥匙串。使用[钱包内置更新](#钱包内置更新)时，让程序在核清交易后自行重启，无需主动停签。升级后[系统钥匙串可能重新询问授权](https://www.electronjs.org/docs/latest/api/safe-storage)。若凭据或原交易记录无法解密，保持停签，先核实安装包来源和在途交易。不要清理数据、重置钥匙串或重复转账。

#### Windows 证书与原生回归

Windows 版由 SSCPay 后台直接分发，使用自有代码签名证书及独立的 Ed25519 清单签名。无需申请 Azure 签名账户或向商店提交应用。**自签证书不具备 Windows 默认公信力**，可能出现未知发布者、不受信任或阻止安装。请阅读[微软对各签名方式的说明](https://learn.microsoft.com/en-us/windows/apps/package-and-deploy/code-signing-options)。若商户设备要求公信签名，该方式无法满足其安装策略。

**单独换发 Windows 证书**

首次使用上方双环境初始化即可。下列命令以正式渠道为例，开发渠道需在生成命令末尾加 `dev`，更新 `wallet-dev-windows` 环境及 `WALLET_DEV_WINDOWS_CERT_SHA256`。

1. 在受控 Mac 或 Linux 电脑上准备 OpenSSL 3 或更高版本。在 `wallet/` 运行下方命令。指定仓库外不存在的目录，输入 16 到 128 个字符的独立密码。不要在聊天、命令行参数、日志或支付服务器保存密码和 PFX。

```bash
npm run certificate:win -- "$HOME/SSCPay-Windows-Signing"
```

2. [生成工具](../wallet/scripts/create-windows-certificate.sh)创建 RSA 3072 位、有效期 730 天、仅用于代码签名的自签证书。离线备份加密私钥包 `windows.pfx` 并另存密码。公开证书为 `windows.pem`，其 DER 指纹为 `windows.sha256`。禁止安装为系统根证书。不得复用钱包助记词、设备密钥或 Ed25519 发布私钥。
3. 将 PFX 的单行 Base64 和密码分别设为上表 `wallet-windows` 环境的两个 Secrets。可在安装了 GitHub CLI 的受控终端将 PFX 直接送入指定仓库的 Secret（先核实 `gh repo view` 指向正确仓库）。在 GitHub 的环境设置中单独录入密码。将 `windows.sha256` 的内容设为仓库变量 `WALLET_WINDOWS_CERT_SHA256`，供签名和无凭据检查任务共同使用。

```bash
set -o pipefail
openssl base64 -A -in "$HOME/SSCPay-Windows-Signing/windows.pfx" | gh secret set WALLET_WINDOWS_PFX --env wallet-windows
```

4. 换证时使用新目录，更新环境和仓库变量，并独立通知商户新指纹。自签流程未使用外部时间戳服务，须在到期前以新证书发布更高版本。私钥泄露时停止发布、下架受影响版本并轮换密钥。不要仅依靠证书显示名识别发布者。

**发版与验收**

- [签名任务](../.github/workflows/wallet-windows-sign.yml)仅在受保护的对应分支和环境使用 PFX。[签名脚本](../wallet/scripts/sign-windows.mjs)通过 [osslsigncode](https://github.com/mtrojnar/osslsigncode) 先签署并验签 x64 主程序和卸载程序，再通过 [NSIS](../wallet/scripts/windows.nsi) 组装，最后签署并验签安装器。指纹、有效期、用途、签名或密码不符时停止，不自动降为无签名构建。
- [Windows 回归](../wallet/scripts/test-windows.ps1)在独立的无签名权限环境核对三个文件与上游已验签的 SHA-256、内嵌证书指纹及签名，验证安装、重装、拒绝降级、开始菜单、系统加密、隔离启动、异常参数、卸载和用户文件保留。正式版还执行[内置更新预检](../wallet/test/windows-update.e2e.mjs)，让已打包的 PowerShell 辅助程序核对签名后取消，检查其清理临时文件。预检不提交安装，仍需用两个递增版本验收实际升级。测试不修改系统信任。正式安装器的最终字节由 Ed25519 清单绑定。
- 遇到 `Timed out running` 时，先看用例名和最后记录的阶段。`startup` 检查隔离启动，依次记录临时目录（`profile`）、窗口初始化（`ready`）、页面与沙箱（`page`）、系统加密（`storage`）和检查完成（`passed`）。即使已到 `passed`，进程仍须正常退出。`reject-user-data-dir` 要求进程在创建自检目录前拒绝外部数据路径。两次启动分别使用临时目录，进程退出后由父进程清理。失败时流程会阻止发布。
- 本地在构建候选包后安装 `osslsigncode` 并执行 `npm run test:windows-sign`。该测试临时生成独立的两套验收密钥，将签过的主程序及卸载器重新打包、签署安装器、解包核对并验证篡改拒绝。测试密钥不用于正式分发。
- 商户在「支付方式 → 归集指南」下载同版 EXE、JSON 与 SIG。从独立的可信渠道获取 Ed25519 公钥、预期版本、安装包 SHA-256 和 Windows 证书 DER SHA-256，执行[清单验签](#3210-钱包候选包与回退)并按下载页的 PowerShell 提示比对两项摘要。无证书、验签失败、资料不全、系统阻止时停止安装并联系平台。不要关闭安全防护、绕过系统拦截或将自签证书导入受信任根。

#### 部署和下载

- [发布工作流](../.github/workflows/wallet-release.yml)检查版本和锁文件。macOS 完成 [Ad Hoc 签名](../wallet/scripts/sign-mac.sh)及解包启动测试，Linux 核对归档内容及用户服务，Windows 完成两轮 [Authenticode 签名](../.github/workflows/wallet-windows-sign.yml)及安装测试。全部通过后才用[独立发布密钥](../wallet/scripts/release-ci.mjs)签署三份清单，两条分支的完整签名制品均设置[保留 90 天](https://docs.github.com/en/actions/how-tos/manage-workflow-runs/download-workflow-artifacts)。确认仓库允许该期限，及时同步到各下载节点。
- 首次升级先检出含新版脚本的 `dev` 或 `main` 本地分支，再执行 `bash deploy.sh --no-pull`。后续常规部署使用 `bash deploy.sh`。避免分离头指针（detached HEAD）。[脚本](../deploy.sh)在缓存配置前自动记录分支、提交和 `wallet/` 目录树，显式渠道须与分支一致。不要手填这三个 Git 元数据，单独重建配置缓存会丢失脚本注入值，应重新运行部署脚本。`--check` 只检查部署条件。
- 若测试站日志仍显示「预检钱包正式版」且没有版本号，检查是否由旧脚本在运行中拉取了新版。确认当前分支和脚本已更新后，重新执行上面的首次升级命令。新版步骤为「预检钱包发布版本」，测试渠道应显示 `0.9.6-dev.<目录树 ID>` 或相应的新版本。主网保持只读不影响安装包发布。
- 恢复访问后自动执行 `php artisan wallet:sync --dry-run --no-interaction` 和 `php artisan wallet:sync --no-interaction`。公钥为空或仍为 0.8.0 时跳过。预检只检查本地版本和配置，不访问 GitHub、不清理文件。提示「将从 GitHub 下载」表示下一步会检查远端。确保每分钟运行 `schedule:run`，[调度器](../routes/console.php)每十分钟检查一次。构建晚于站点部署时，下一轮同步自动拉取。
- [下载服务](../app/Services/WalletArtifactDownload.php)只从本仓库对应分支成功的发布工作流拉取 `sscpay-wallet-signed-<完整版本>`，核对 ZIP 大小和 SHA-256。[解包服务](../app/Services/WalletArtifactPublisher.php)只接受三份安装包及各自的 `.json`、`.sig`，共九个文件。临时 ZIP 解包后移除。[同步服务](../app/Services/WalletReleaseService.php)核对每份签名、平台、版本、文件名、大小及 SHA-256 后才整版切换。缺包、维护中、版本变化、下载或验签失败时保留原版。
- 正式版位于 `storage/app/private/wallet-releases/`，按数字版本号保留最新 4 版，禁止自动降级。开发版位于其 `dev/` 子目录，使用 `.current` 指定当前版本，`.recent` 记录最近启用顺序。首次升级时旧开发版按目录修改时间补足历史。切回保留的开发版会重新验签。
- 发布成功或已安装版本复核通过后，持锁清理超出范围的历史版本，首次升级也会执行。每个渠道含当前版最多保留 4 套，三平台共 12 份安装包及各自签名和清单。保留 `platforms.json`。未知目录、软链接和无法确认归属的文件不自动删除。旧双平台包仍可使用到下一版，不允许同版补包。下载页只提供当前版。
- 若工作流成功但未发布，先在该次运行的 Artifacts 检查签名包是否存在、是否过期。核对服务器令牌、私有目录写权限、剩余空间以及对 `api.github.com`、`*.blob.core.windows.net`、`results-receiver.actions.githubusercontent.com` 的 HTTPS 出站访问。可在服务器以站点运行用户执行 `php artisan wallet:sync --no-interaction`。提示「已发布，无需更新」表示本地已有对应版本并已复核。
- 仅供外部流水线离线投递时，可显式设置 `WALLET_RELEASE_DISK=local`，把九个文件放入 `storage/app/private/wallet-incoming/<版本>/` 或 `storage/app/private/wallet-incoming/dev/<完整版本>/`。投递目录由外部流水线管理。
- 下载目录必须持久化，禁止 Web 直连。预留历史版本、临时下载和新归档空间。多节点优先共享支持 `flock` 及同卷原子重命名的私有存储。独立磁盘需逐节点运行调度、确保主机名唯一并保持会话粘性，节点版本一致后再切流量。
- 有支付方式管理权限的账号从「支付方式 → 归集指南」下载当前版本的安装包、清单和签名。按[验签步骤](#3210-钱包候选包与回退)核对后自行安装。支持 Windows x64、macOS Apple Silicon 和 Linux x64。自动发布不会静默安装、开启自动归集或开放主网转出。
- 紧急下架时在所有节点清空 `WALLET_RELEASE_PUBLIC_KEY` 并重建配置缓存，停用仓库发布开关，保全已发布目录与审计信息。停用工作流本身不会撤回已发布包。查明原因后使用更高版本修复并核实签名，密钥泄露时同时更换信任公钥并独立通知下载方。已安装客户端按[停签与回退](#3210-钱包候选包与回退)处置。

#### 钱包内置更新

**第一次先手动安装。** 旧程序没有更新入口。请按[安装与启动说明](#3210-钱包候选包与回退)独立验签并安装 0.9.6 或更高正式版，保留原系统账号、程序位置、钱包数据与系统密钥库。未安装过钱包的用户还需要在线配对。主网平台归集最低正式版仍为 0.9.5。后台升级、发布新包、设备更新及归集授权分别生效。

1. **发布前核对信任信息。** 正式构建把既有仓库变量 `WALLET_RELEASE_PUBLIC_KEY` 和 `WALLET_WINDOWS_CERT_SHA256` 固定到客户端。站点照常部署，使用同一正式发布公钥并等 `wallet:sync` 验签成功。无需为内置更新、设备或商户新增 `.env` 配置。轮换公钥或 Windows 证书时，安排独立核验并手动安装带有新信任信息的正式包。不要让旧版从下载响应自动接受新公钥。
2. **允许设备访问原配对站点。** 仅正式桌面版在启动、完成在线配对及每 6 小时检查，也可点钱包底部「检查更新」。开发版、候选包和仅导入离线清单的设备不使用此流程。网关须直通[设备签名的两个 GET 请求](../docs/sscpay-wallet-development-plan.md#51-只读接口)，保留授权头、签名头、原始路径及归档的 `Content-Length`。禁止重定向、缓存、压缩或转换安装包。无需登录面板，也无需启用归集。
3. **核实更新提示。** [下载器](../wallet/src/core/update-download.ts)核对原始清单的 Ed25519 签名、平台、文件名和递增的三段正式版本号。仅下载同一站点的对应归档，限制 1 GiB。文件写入钱包私有数据目录下的 `updates-v1/`，大小及 SHA-256 均通过后提示安装。重用缓存仍须重新验签和核对文件。「稍后提醒」可推迟，点底部「查看更新」可提前返回。
4. **本人确认。** 先核对备份并保存当前操作。在钱包前台点「立即安装」，在系统弹窗核对版本、平台和 SHA-256，再选「确认安装并重启」。随后暂停新归集，等待本机在途交易核清。等候时可点「取消更新」，超过 15 分钟自动取消本次安装。停签、锁屏或休眠会取消尚未交给安装程序的确认。请按原记录查链，不能删记录、强退或重复发款来跳过等待。
5. **核对重启结果。** [安装前](../wallet/src/core/updates.ts)再次验证本机归档，按有效设备向原站点复核当前发布。确认仍为空闲后，钱包自行退出、替换程序并重启。升级保留原设备配对、本机交易及额度，原有效的[无人值守授权](#无人值守自动归集)通过系统密钥库、设备和交易复核后自动恢复。手动签名仍锁定，限时及持续运行需要重新开启。暂停、换机或撤销不会因升级而解除。商户自有归集的[独立准入要求](#3212-钱包主网准入与停签)不变。

| 安装环境 | 交付检查 |
| --- | --- |
| macOS Apple Silicon | 当前用户拥有应用，位于 `/Applications` 或 `~/Applications`，可在安装目录旁写入。核对应用标识和版本并执行严格 `codesign` 验证。仍为 Ad Hoc 签名，未经 Apple 公证，系统可能阻止安装或重启 |
| Windows x64 | 原用户默认路径 `%LOCALAPPDATA%\Programs\SSCPay Wallet`，系统 PowerShell 可用。校验安装包签名和固定证书指纹，确认后由 NSIS 完成当前用户安装。无需提升权限或导入根证书 |
| Linux x64 | 普通用户的本地图形会话，路径 `~/.local/opt/sscpay-wallet`。按上文加载原版 `sscpay-wallet.service`，服务文件须与新旧包一致。确认 `systemctl --user` 与 `systemd-run --user` 均可用 |

**交付验收与故障排查**

- 在三种系统的隔离验收机分别用两版递增的签名正式包演练。核对稍后提醒、取消、等待超时和重启版本。比较升级前后的设备指纹、目标、交易 ID、占用、当日额度与无人值守状态。分别验证急停期间不转账，撤销后旧设备无法继续，手动和限时授权不自动恢复。仅有候选包验签记录无法证明升级成功。
- 无更新或下载失败时，检查设备配对、原 HTTPS 站点、系统时间和密钥库，再检查当前正式包、站点公钥、网关和可用空间。发布切换、撤回、签名异常或安装包不完整时重新检查更新。切勿直接执行缓存文件。
- [安装程序](../wallet/src/update-installer.ts)在原安装目录同卷暂存，为下载、展开和原程序预留空间。若提示「上次更新未完成」或未重启，先核对实际运行版本、目录权限及系统拦截记录。[替换程序](../wallet/src/update-handoff.ts)在部分失败时尝试恢复原程序，成功启动后清理可确认归属的旧程序文件。安装目录旁 `.sscpay-update-*/previous` 可能保留未识别文件，不保证有完整备份。无法确认结果时按[停签与回退](#3210-钱包候选包与回退)保全记录，手动验签安装同版或更高的修复版。不要关闭系统防护、复制运行中的数据库或回滚用户数据。

---

### 3.2.12 钱包主网准入与停签

**升级前核对已启用的商户自有渠道。** 已导入的商户自有钱包沿用原绑定、地址索引和启用状态。即使未配置钱包验收报告，只要满足下列收款条件，升级后也能接收新单。需要暂停的渠道请先停用，保留已有地址的监听、补查、核验和入账。升级不会开启归集。

#### 商户自有钱包仅收款

商户自己导入或平台代商户导入，均按渠道归属及原钱包绑定判断。BTC、LTC、ETH、USDT-ERC20 与 USDT-TRC20 都适用。仅收款无需服务器持有钱包安装包、填写 `SSCPAY_MAINNET_APPROVALS` 或启用归集。平台统一收款见[平台钱包后台分配收款](#平台钱包后台分配收款)。手填 BTC 扩展公钥的渠道使用[独立授权流程](#3213-手填-btc-xpub-仅收款)。

1. 在 `main` 分支正常部署，确认 `APP_URL` 为实际 HTTPS 站点根地址。生产环境不接收测试网新单。不要在生产导入开发助记词或测试配置。
2. 在「系统配置 → 区块链收款」核对主网订阅凭据、HMAC、HTTPS 回调和[链参数](../app/Support/CryptoNetworkPolicy.php)。开启下单、订阅、历史补查、核验和入账。由超级管理员使用动态验证码开启 `crypto.mainnet_checkout_enabled` 和对应资产的主网收款开关，例如 `crypto.mainnet_checkout.btc`。
3. `SSCPAY_MAINNET_CHECKOUT` 留空时，商户自有钱包按后台开关收款。已填写时，只有名单内的资产可用。**清空名单不能停收商户自有钱包。** 仅收款无需将资产加入 `SSCPAY_MAINNET_SWEEP` 或 `SSCPAY_MAINNET_AUTOMATIC`。保留其他钱包的授权。变更部署变量后重新运行 `deploy.sh`。
4. 确认商户、支付方式和模板已启用，收款来源与原保管方一致且无冲突。新导入渠道默认停用，核对费率、限额和恢复地址后再启用。原渠道无需重新导入。按支付组下单时，核对该渠道已加入对应商户的支付组并有候选序。
5. 在服务器项目目录按实际资产、订单商户 ID 和支付方式 ID 检查单个渠道。预检输出的 `scopeRef` 和 `scopeDigest` 可留待将来申请归集。仅收款无需提交这两个值。

```bash
php artisan wallet:preflight --asset=btc --merchant=17 --method=42 --no-interaction
```

部署脚本运行 `php artisan wallet:preflight --deployed --verify-archives --no-interaction`。部署和每 15 分钟的定时预检按主网开关和已启用的商户绑定核对相应资产的收款基础条件。核对单个渠道的绑定和来源时请用上面的指定渠道命令。预检告警不更改开关，也不中断已有地址的监听。

#### 平台钱包后台分配收款

所有通过 SSCPay Wallet 公开配置导入的系统级主网渠道均按商户分配收款。正式站按原流程从 `main` 运行 `deploy.sh`，脚本会自动执行[渠道归集迁移](../database/migrations/2026_12_22_113958_enable_channel_pairing_for_crypto_wallet_devices.php)。平台钱包收款不读取 `SSCPAY_MAINNET_CHECKOUT` 和 `SSCPAY_MAINNET_APPROVALS`，不依赖服务器上的钱包安装包或版本。保留商户自有钱包正在使用的部署设置。

1. 核对正式站点、队列和调度器。已启用且已分配的渠道在收款条件满足时立即可接新单，请提前核对分配名单。在「系统配置 → 区块链收款」按[上节](#商户自有钱包仅收款)前两步开启服务、主网收款及相应币种。
2. 在「支付方式 → 导入钱包配置」选择系统级，导入已核对的主网公开包。新渠道初始停用，检查模板、费率和限额后启用。已绑定的渠道直接使用，无需重新导入或切换模式。
3. 在「支付方式 → 编辑」给目标商户分配渠道。按支付组下单时还须加入该商户支付组并设置候选序。新增商户只做本步。按商户筛选可核对实际收款配置。列表另列归集开关、正式版和设备授权状态。已授权归集的渠道会在下轮同步纳入新商户。撤销分配立即阻止该商户的新收款和后续归集核查，其他商户继续使用。
4. 可选执行上节的指定渠道预检，替换资产和实际编号。检查「平台钱包后台收款」结果。站点级预检只按资产检查收款基础条件。预检不发交易，实际收款还需按受控订单核对到账及入账。

**收款和归集独立。** 获得渠道使用权的商户没有授权归集或签名的权限。尚未授权归集的渠道可以收款。停收请停用对应渠道或关闭对应主网币种开关，保留历史订单的监听、补查、核验及入账。

#### 绑定钱包的主网归集

**平台统一钱包从首次归集起就在后台授权。** 不需要填写或修改 `.env`，不生成渠道验收摘要，桌面端直接启动正式版。以下所有平台操作只适用于系统级主网钱包。商户自有钱包保留本节末尾的独立审批流程。

**上线准备**

1. 从 `main` 正常部署，核对调度器、队列和 HTTPS 站点。[部署脚本](../deploy.sh)执行[设备授权模式迁移](../database/migrations/2026_12_22_120413_add_sweep_mode_to_crypto_wallet_devices_table.php)、[自动归集开关迁移](../database/migrations/2026_12_22_120428_add_crypto_mainnet_platform_automatic_to_system_configs.php)和[永久配对迁移](../database/migrations/2026_12_22_122254_allow_non_expiring_channel_devices_on_crypto_wallet_devices_table.php)。以往的临时渠道授权及待用码失效，历史和商户分配保留。在新版首次配对后无需定期续期。请先停签并核清在途交易。
2. 确认站点已同步三个平台的签名正式版，最低版本 0.9.5。空白站点若没有可用的制品下载凭据或本地正式发行，请先按[钱包自动发布](#3211-钱包自动发布)完成站点发布配置。归集操作本身无需新增环境变量。部署时验证签名和文件摘要。运行时核对正式渠道、签名清单、版本、文件及大小。更新正式包无需逐渠道改配置。首次和手动升级须[独立验签](#3210-钱包候选包与回退)，后续可用[钱包内置更新](#钱包内置更新)。后台无法证明电脑实际运行的程序版本。本地开发包、测试包和候选包不能开启主网签名。
3. 在隔离环境用测试钱包验证真实回调、到账、补查、入账及[各链归集流程](../docs/sscpay-wallet-development-plan.md#124-逐链证据表)。可执行 `php artisan wallet:preflight --environment=testnet --asset=eth --probe --no-interaction` 只读检查节点。检查不创建订阅、不发交易。按[平台收款步骤](#平台钱包后台分配收款)核对正式配置、模板和现有商户分配，完成备份异机恢复演练。

**平台归属人操作**

1. 超级管理员在「系统配置 → 区块链收款」使用动态验证码开启主网归集总开关和所需币种，例如 `crypto.mainnet_sweep_enabled` 和 `crypto.mainnet_sweep.eth`。检查全局急停未生效。若计划自动归集，另开 `crypto.mainnet_platform_automatic_enabled`，默认关闭。开启这些开关不会代替归属人授权。
2. **原支付方式归属人**进入「支付方式 → 钱包管理 → 授权渠道归集」，确认覆盖当前及后续有效分配，选填设备名称，输入动态验证码。名称供识别，不能替代指纹核对。默认仅手动，确需自动时勾选「另允许自动归集」。账号须启用并有支付方式管理、钱包配对及对应链的归集核查权限。可以在分配首个商户前授权。新增商户只需在后台分配，下一轮同步纳入该渠道。
3. 在 5 分钟内，在钱包「地址与余额」输入可信 HTTPS 站点并粘贴一次性配对内容。核对绑定和公钥指纹。到「授权设备」比对桌面显示的设备指纹。**平台主网渠道设备一次配对，永久有效。** 保留本机系统密钥库、钱包数据和原归属权限时，正常重启和更新无需重新配对。一个渠道只保留一台归集设备。普通重新配对成功后原归集令牌失效，从自动降为手动在签发新码时即生效。单商户配对只供查账。
4. 在「主网授权与手续费账户」逐来源确认权限，补费和委托按需单独打开。归集目标只在本机填写并核对完整地址，后台不能指定或替换。小额手动转出并查链确认到账、手续费及账本无重复入账后，再按需允许自动归集，设定限额和运行方式并试运行，最后在本机确认开启。同渠道共享试转、目标和预算。BTC 和 LTC 不跨商户混合输入。手动权限在锁定、重启后需重新确认。
5. 排查时可运行 `php artisan wallet:preflight --asset=eth --method=42 --no-interaction`，替换实际资产和支付方式编号。加 `--merchant=17` 核对实际分配，加 `--probe` 检查节点。检查不会授予权限。部署级检查不要求每个渠道都已配对。

**本机运行模式**

在「自动归集 → 设置自动归集策略」核对来源、总钱包、可信节点、单笔金额、每日额度、手续费和补款上限。默认限时 60 分钟，可设置 5 至 1,440 分钟。只有永久配对的平台主网渠道可在「运行模式」另选「持续运行」或「无人值守」。设备配对本身不会开启自动归集。

限时和持续运行都允许最小化和界面闲置，系统锁屏、休眠或退出后须重新授权。持续运行不设到期时间。所有模式的每日额度按 UTC 日期计算，重启不会清零。切换模式、修改目标或额度前先停止原策略、核清在途交易，再试运行并重新授权。

##### 无人值守自动归集

**首次在签名专机开启**

1. 由支付方式归属人在后台允许自动归集，按上文完成永久配对、主网授权和小额手动试转。保持系统密钥库可用，使用独立的本地系统账号。允许钱包登录启动，勿设置电脑自动登录。
2. 在本机选择「无人值守」，点「仅试运行」。检查总钱包和额度，在 3 分钟内重新输入完整目标、备份密码和原附加口令。勾选同意锁屏继续和登录后免钱包密码恢复，点「授权并开启无人值守归集」，核对系统弹窗并确认。
3. 核对[登录启动项](../wallet/src/startup.ts)。macOS 将正式版放在 `/Applications` 或 `~/Applications` 并允许登录项，Windows 使用当前用户的默认安装目录并允许启动项。Linux 按上文安装用户服务，须支持 XDG 桌面自启动。系统拒绝登录启动、密钥库不可用或要求系统确认时，先在原账号下解决问题，勿关闭系统防护。此版本 macOS 包未公证，[登录项可能被系统拒绝](https://www.electronjs.org/docs/latest/api/app#appsetloginitemsettingssettings-macos-windows)，请实测重启登录。

**运行和恢复**

- 锁屏、最小化或关闭窗口后，获准的无人值守任务继续在后台执行。手动操作保持锁定。休眠、关机或注销期间不执行。重启后须由原用户登录本机图形桌面，钱包启动并复核后恢复。系统可能另行提示授权访问密钥库。
- 唤醒、登录或断网恢复后，先核对本机记录、在途交易及原额度。钱包用设备签名请求 `GET /wallet/v1/bindings?automatic=1`。仅 `ready` 允许继续核查，每笔仍须通过原有归集凭证检查。后台暂停期间保留配对，归属人恢复后原任务可能继续。撤销和换机立即使旧设备失效。
- **要取消自动恢复，请在钱包停止任务或主动锁定钱包。** 关窗或锁屏不能代替停签。新机必须重新授权。平台归集无需新增环境变量。
- 钱包遇到可捕获的崩溃时尝试重新启动，10 分钟最多 3 次。系统强制结束进程时可能无法立即重启，须检查程序状态。再次启动后仍须通过授权及交易复核。
- 本机使用[系统安全存储](https://www.electronjs.org/docs/latest/api/safe-storage)加密保存获准的收款分支和必要的手续费签名材料，后台和迁移备份都不接收这份授权。专机或同一系统账号失陷仍可能造成资金损失。设备丢失时立即撤销授权，核查所有在途交易和密钥暴露风险。

**正式启用前**在目标操作系统上逐项验证锁屏仍运行、休眠不签名、原账号登录后无需钱包密码恢复、断网和后台暂停时不签名。核对恢复后不重复补款、不重置当日额度。再验证主动停签、撤销和换机后重启，旧任务均不会恢复。密钥库不可用时必须停止签名。

**平台钱包换机**

1. 旧机关闭全部自动任务并停止签名。打开钱包，点「换机 · 导出迁移备份」。验证原备份密码和可选 BIP39 附加口令，另设 12 至 256 字符的独立迁移密码。保存 `.sscmove`，核对回读结果，留存文件 SHA-256、钱包 ID、目标和在途记录。导出成功会锁定本机，后台授权仍须下步撤销。分开保管文件和密码，不上传后台。
2. 将最新文件离线交给新机。原归属人在「支付方式 → 钱包管理 → 更换设备」核对渠道、授权模式和动态验证码。确认后立即撤销该渠道所有有效设备和待用码，包括只读设备。**同一钱包的每个渠道都要办理**。若准备恢复需要较长时间，可先暂停所有相关渠道，在新机恢复后再逐个签发并兑换新码。过期须重新签发。
3. 新机使用尚未保存此钱包记录的系统配置目录，在首页点「恢复迁移备份」。输入上述密码和附加口令，比对钱包 ID、文件摘要、完整目标及待核对笔数。确认后另存原加密 `.backup`，本机重新加密并导入记录。不会覆盖旧文件、合并已有钱包记录或迁移设备密钥和令牌。若仅另存成功，保留旧机与迁移包，处理错误后用新文件名重试。
4. 打开新保存的备份，重新配对各渠道、核对新设备指纹并同步。逐笔查原交易哈希、补费、委托和未决交易，核对原总钱包及剩余额度。旧机的交易不算作新机试转。新机先手动小额试转，确认后再按需授权自动归集。验收完成前保留旧机与独立离线备份，禁止双机同时签名。

丢失设备时先紧急暂停并撤销设备。只有助记词或普通备份时不能恢复本机交易记录和预算，须先独立对账。后台撤销仅阻止后续授权请求，不能作废已泄露的私钥或已签名的交易。详见[换机和灾备](../docs/sscpay-wallet-development-plan.md#33-设备遗失或换机)。

**仅商户自有钱包使用部署核准**

在已授权的验收机 `wallet/` 目录使用正式包对应代码。通过 `php artisan wallet:preflight --asset=eth --merchant=17 --method=42 --no-interaction` 取得该商户的 `scopeRef` 和 `scopeDigest`。将完整 `scopeRef` 作为 `SCOPE`，独立核验的安装包摘要作为 `WALLET_SHA256`，脱敏报告放在 `EVIDENCE_DIR`。复核人检查原件和资金所有者授权后执行。

```bash
npm run build
node dist/test/evidence.js approve ETH "$WALLET_SHA256" "$SCOPE" "$EVIDENCE_DIR/ETH.json"
```

将整行结果放入 `SSCPAY_MAINNET_APPROVALS`，多个范围用英文逗号分隔，同一范围只保留一条。将本次手动归集资产加入 `SSCPAY_MAINNET_SWEEP`，暂不开启 `SSCPAY_MAINNET_AUTOMATIC`。名单接受 `btc,ltc,eth,usdt_erc20,usdt_trc20`，不支持通配符。正常部署、开启相应主网和币种开关，按本商户配对，在正式钱包本机确认并小额手动试转。仅在申请自动归集时生成主网报告，填入 `scopeDigest` 和全部证据后再执行第二条命令。

```bash
( set -C; umask 077; node dist/test/evidence.js canary-template ETH "$WALLET_SHA256" > "$EVIDENCE_DIR/ETH-canary.json" )
node dist/test/evidence.js approve ETH "$WALLET_SHA256" "$SCOPE" "$EVIDENCE_DIR/ETH.json" "$EVIDENCE_DIR/ETH-canary.json"
```

用新记录替换该商户范围的手动记录，仅将通过的资产加入 `SSCPAY_MAINNET_AUTOMATIC`。部署复检后在本机按限额试运行并确认开启。安装包版本或摘要变化后商户自有归集需重新验收。部署记录只表示运维人员确认了证据摘要，不证明链上事实和人员身份。保护配置写权限，报告留在验收机。平台统一钱包不使用以上三项设置。

**单渠道暂停、恢复和撤销**

在「支付方式 → 钱包管理」操作。各项均需动态验证码，不改变收款、单商户查账或审计记录。

| 操作 | 可操作人 | 结果 |
|---|---|---|
| 紧急暂停归集 | 归属人或超级管理员 | 停止核发该渠道新的手动和自动归集凭证，保留原设备和查账能力，作废待用归集码 |
| 恢复归集 | 原支付方式归属人 | 核对名称、设备指纹和授权模式后恢复原设备，无需重新配对，不能恢复已撤销设备 |
| 撤销归集授权 | 归属人或超级管理员 | 该渠道归集设备和待用码立即失效，下一次必须重新授权配对 |

恢复前请查清在途交易。仍在运行的本机自动任务可能在恢复后继续执行，本机已停签的任务须手动开启。设备遗失或不再可信时直接撤销全部钱包授权。换机按上文处理，会一并撤销该渠道的查账设备。单独取消某个商户的分配会阻止该商户后续收款和归集，其他有效商户不受影响。

**全局紧急处理。** 立即在设备停止并锁定，后台将 `crypto.sweep_paused` 置为真以阻断所有网络的新归集核查，必要时撤销设备。仅暂停某一资产可关闭对应 `crypto.mainnet_sweep.*`。需要停收时另关对应 `crypto.mainnet_checkout.*`。不要停掉已付款地址的核验或重建钱包库。已发出的交易不可撤回，最后一次授权核对和发往节点之间仍有时间窗口。逐笔查原哈希和手续费余额，确认没有未决签名和重复补款风险后再恢复。解除全局急停须重新做动态验证码校验。

### 3.2.13 手填 BTC xpub 仅收款

适用于原来在「支付方式」手填 BTC 主网 xpub 的渠道。继续使用原支付方式、支付组和地址索引。资金仍由外部钱包保管。无需安装 SSCPay Wallet、导入公开包或提供私钥。已绑定桌面钱包的渠道按[钱包主网准入](#3212-钱包主网准入与停签)办理，不能使用手填授权。

1. 按正常流程部署 `main` 分支。确认 `APP_URL` 为实际 HTTPS 站点，商户已获授权，支付方式和模板已启用。支持原有的 `1…` 与 `bc1q…` 地址。请钱包保管人确认仍能控制原钱包，逐一核对收款分支索引 0、1 的地址与后台保存的两个恢复地址。服务器只能验证公钥与地址是否匹配。
2. 在服务器项目目录执行下方命令。将 17 换成订单商户 ID，42 换成支付方式 ID。共享渠道按每个订单商户分别执行。

```bash
php artisan wallet:preflight --asset=btc --merchant=17 --method=42 --no-interaction
```

3. 首次未授权时，命令会提示「未通过」并以 1 退出。如果渠道校验通过，仍会打印一行 `SSCPAY_MAINNET_BTC_XPUB_SCOPES=…`。核对后将该行写入部署环境，多个值在同一行用英文逗号分隔。这里填命令输出的范围，切勿填公钥、助记词或私钥。仅用手填 BTC 收款时，`SSCPAY_MAINNET_CHECKOUT`、`SSCPAY_MAINNET_APPROVALS`、`SSCPAY_MAINNET_SWEEP` 和 `SSCPAY_MAINNET_AUTOMATIC` 均保持空白。其他已授权钱包的配置应保留。
4. 在「系统配置 → 区块链收款」核对主网订阅凭据、HTTPS 回调、BTC 主网创世块和至少 6 个确认。保持下单、订阅、历史补查、核验和入账五项服务启用。由超级管理员使用动态验证码开启 `crypto.mainnet_checkout_enabled` 和 `crypto.mainnet_checkout.btc`。无需开启归集。
5. 重新运行 `deploy.sh` 刷新各节点配置和队列。部署预检和每 15 分钟的定时预检会检查授权。再次执行上述命令确认「配置核对通过」，可加 `--probe` 只读检查节点。核对支付组候选序及限额。仅手填 BTC 收款无需钱包安装包，若另行申请了桌面钱包功能，预检会分别核对两种配置。

若没有输出授权行，请检查商户分配、渠道归属、xpub 和恢复地址、同一来源的其他渠道（含软删除）、历史地址与分配记录。不要删除旧记录或重置索引。更换站点、渠道归属、模板或公钥配置后需重新核准。停用单个范围时从部署配置移除对应项并重新部署。需要立即停止所有 BTC 主网新收款时关闭 BTC 收款开关，保持已有地址的监听、核验和入账运行。

### 3.3 法币渠道 WordPress 授权

创建或编辑法币支付方式时，填写 WordPress 网站的 HTTPS 地址，点击域名输入框右侧的「授权绑定」，在新标签页用该站管理员账号批准 WooCommerce 读写授权。原窗口收到 CK 和 CS 后，域名标签旁会显示绿色勾选，按钮变为「重新授权」，此时可保存支付方式。编辑已有两项凭据的网站时，会直接显示勾选和「重新授权」。更改域名后，按钮恢复为「授权绑定」，完成新站点授权后即可保存。

网站需已启用 WooCommerce。`APP_URL` 必须是 WordPress 服务器可访问的公网 HTTPS 地址，并允许向 `/integrations/woocommerce/authorization/{token}` 投递 JSON POST；此入口不使用商户 API 签名或后台会话，而使用本次授权的随机令牌和请求标识。多实例部署须沿用共享缓存，回调与后台页面才能读取同一份授权状态。不要给此路径加交互式登录或浏览器挑战。

授权链接 10 分钟有效。请保留原弹窗；过期、取消授权、关闭弹窗后未回填时，可重新发起。授权期间修改网站或支付类型会取消本次回填。新版本无需新增迁移、WordPress 插件或部署命令，沿用 `deploy.sh` 的代码、视图及路由缓存更新；真实站点回调连通性仍需在公网环境验收。

### 3.4 WeTech 拒付预警配置

常规 `deploy.sh` 执行增量迁移、缓存路由并完成上线。已有每分钟的 Laravel 调度会运行 `chargeback-alerts:process` 和 `chargeback-alerts:sync`。新账户默认停用，测试账号和生产账号分别配置。统一入口通过 Secret ID 定位账户，同一驱动下该编号唯一。密钥保存在后台的加密配置中。

1. 使用有权限的平台账号登录后，直接打开 `/admin/chargeback-provider-accounts`。预警相关入口已暂时从后台菜单和全局搜索中隐藏。已有相同 Secret ID 就打开已有账号；新账号选择 WeTech，填写一次环境、WeTech 数据时区、Secret ID 和 Secret Key 后保存。存量商户角色按需分配「查看拒付预警」和「处理拒付预警」，后者配合查看权限使用。
2. 在账号编辑页分别管理 **WeTech · Ethoca** 和 **WeTech · RDR**。按需启用服务，在对应服务下点「绑定支付方式」：Ethoca 填已注册的 Descriptor，RDR 填推送里完整的 MID。选择起始时间，再逐个点击需要的支付方式；同一支付方式可以同时绑定到两个服务。A、B 共用收单账号时由超管在相应服务下绑定两条渠道。历史订单按付款是否落在绑定区间匹配。默认使用核过的 ARN，其他交易引用需先确认服务商字段和本地含义一致。现有支付插件回调没有 ARN 字段，可在待核对预警关联订单时根据收单记录核实并保存，供以后匹配。
3. 将平台固定的公网 HTTPS 域名与配置页中的 `/api/webhooks/chargeback/wetech` 组成完整回调地址，并在 WeTech 设置普通预警、Ethoca 反馈和注册状态推送。各类型可使用相同的本站入口。平台密钥能覆盖哪些事件由服务商账号决定。开启账户后确认 WAF 允许该路径接收服务器发来的 JSON POST。
4. 用 WeTech 测试投递核对回执与原始签名格式。重点核对 RDR 的 `data` 数组、Ethoca 设置变更的 `data`、RDR 设置字段及时间口径。在 `/admin/chargeback-alerts` 验证详情、收费级别重推、实际订单归属和 Ethoca 反馈。只返回 HTTP 200 不代表已匹配订单，待核对记录由超管处理。

存量账号沿用原来已开启的服务、密钥和各自绑定，没有额外迁移或重填步骤。只想暂停一个服务时，使用该服务的开关；账号总开关会同时暂停两者。账号开启期间，已停用服务的合法推送仍会收到正常回执，但不会写入预警；重新启用后，补查只能找回服务商查询窗口内仍可获取的记录。本站开关不会变更 WeTech 侧的注册或计费约定。

补查默认覆盖最近 7 天内的窗口，起点预留一小时用于分页，每个账户每次执行最多读取四页，各接口分别保留分页和失败重试进度，完成后约 30 分钟重新拉取。可通过 `php artisan chargeback-alerts:sync --account=ID --no-interaction` 对一个已启用的账户立即推进补查，命令只查询预警与注册状态。补查失败可在账户表里看结果码。Ethoca 反馈网络超时显示为结果待核对，由回调或查询确认；不要凭超时再次提交。RDR 自主决策地址留待后续阶段配置。

## 4. Crontab 定时任务

Laravel 调度只需**一条每分钟触发**的入口，具体频率由 [`routes/console.php`](../routes/console.php) 内部定义。

### 4.1 以 www-data 安装 crontab

```bash
sudo crontab -u www-data -e
```

写入（把 `APP_PATH` / `PHP_BIN` 换成实际值）：

```cron
* * * * * cd /var/www/sscpay-server && /usr/bin/php8.2 artisan schedule:run >> /dev/null 2>&1
```

- `schedule:run`：每分钟启动一次，存在子分钟任务时会持续运行到该分钟结束，每 10 秒启动资金结算/释放任务；Laravel 按 `APP_TIMEZONE`（PRC）判断到期。两项资金命令使用后台进程和防重叠锁，必须允许 PHP CLI 派生后台进程；**cron 仍只需要这一条**。多节点应共用可靠缓存并明确只由指定调度节点运行。
- ⚠️ **不要把 `schedule:finish` 单独写进 crontab**：它是框架内部命令（`hidden=true`），签名为 `schedule:finish {id} {code=0}`，`{id}` 是调度事件的互斥名（`mutexName()`）。`runInBackground()` 任务结束时框架会自动带参调用以清理互斥锁。手动裸跑缺少 `id` 会报错。发布完成后执行 `php artisan schedule:interrupt`，让仍在当前分钟内运行的旧版本调度尽快退出；下一分钟 cron 使用新代码。
- **必须用 `crontab -u www-data`**，让定时任务以 www-data 身份运行，写入 `storage/` 的文件属主才与 Web / Worker 一致。
- cron 环境 `PATH` 精简（通常 `/usr/bin:/bin`），`db:backup:upload` 内部调用的 `mysqldump` 需在此 `PATH` 中；不在时在命令里写绝对路径或补充 `PATH=`。

> 备选：若不便用 www-data 的 crontab，可放 root crontab 并显式降权：
> `* * * * * cd /var/www/sscpay-server && sudo -u www-data /usr/bin/php8.2 artisan schedule:run >> /dev/null 2>&1`

### 4.2 已配置的调度任务清单

以下为常用业务调度任务，完整清单见 [`系统架构`](../docs/architecture.md#5-队列和调度)（`schedule:run` 每分钟评估一次，实际频率见下表）：
来自 [`routes/console.php`](../routes/console.php)，共 **13 个调度条目**（每分钟启动入口，实际频率见下表）：

| 命令 | 频率 | 说明 |
|---|---|---|
| `exchange:fetch` | 每小时 | 拉取汇率更新 `exchange_rates`，向 `exchange_rate_histories` 追加快照并按保留期清理 |
| `db:backup:upload` | 每 6 小时 | `mysqldump` 导出 → gzip → 上传阿里云 OSS `backups/` → 清理本地临时文件 |
| `order-events:sync` | 每分钟（`withoutOverlapping`） | 逐笔拉取插件 `/order-logs` 归档订单日志，实际间隔由 `order_event.sync_interval` 动态控制 |
| `gateway:sync-payer-receipts` | 每分钟，单节点后台执行 | 从 PayPal / Stripe 付款站领取加密暂存的原文，逐笔落库后确认，同时重试待关联的付款人快照 |
| `orders:sync-pending-status` | 每分钟扫描（`withoutOverlapping`） | 最近 48 小时创建、`pending` 且 `paid_at` 为空的订单按创建满 30/90 分钟各补查一次，每单最多两次，失败也计次；单笔失败继续，整轮有失败时返回非零 |
| `order-notifications:process-due` | 每分钟（`withoutOverlapping`） | 扫描到期的失败通知记录并发起下一次尝试 |
| `ad-conversions:process-due` | 每分钟（`withoutOverlapping`） | 扫描到期的广告转化通知重试记录并发起下一次尝试 |
| `order-disputes:close-due` | 每 5 分钟（`withoutOverlapping`） | 自动结束已到期的争议事件（释放冻结资金） |
| `order-disputes:send-reminders` | 每 5 分钟（`withoutOverlapping`） | 24 小时内到期的争议事件发 Telegram 提醒 |
| `fund-freezes:release-due` | 每 10 秒，后台、防重叠 | 分批释放到期固定/循环保证金；循环保证金争议期间暂停；默认单次最多 500 条 |
| `orders:settle-due` | 每 10 秒，后台、防重叠 | 补偿新单记账、启动发货周期、结算到期资金；每类默认单次最多 500 条 |
| `order-stats:aggregate --days=8` | 每天 02:00 | 滚动重算统计 |
| `order-stats:aggregate --days=2` | 每 3 小时 | 重算近期统计 |
| `checkout:check-cloudflare-ips` | 每周一 09:00 | 核对 Cloudflare IP 段 |
| `checkout:sync-domains` | 每 15 分钟 | 同步商户自有域名状态 |

资金命令通过无锁候选扫描、逐笔商户优先行锁和幂等流水处理，不将全批次包进一个事务。`--limit=1..10000` 可手动调节单次上限；生产需监测到期积压、最早未处理到期时间、锁等待、错误日志与 `order_accounting_tasks.status=manual_review`，按实测吞吐调整，不应只增加 Worker 数。当前配置以正常负载下到期一分钟内完成为目标，数据库故障或积压期间无法承诺固定延迟。不要为清理积压批量改写金融记录状态。

新增财务迁移只建立新规则所需结构，**不会回填历史订单或重算余额**。旧订单继续原入账规则；旧待审核提现继续使用原冻结额并在展示时归类。先在独立 MySQL 测试库验证升级，发布时执行新迁移；已有新结算/待办审计后禁止破坏性回滚，应前向修复。`release_at` 扩为 DATETIME，需按表规模评估 ALTER 的执行时间。

### 4.3 验证

```bash
# 以 www-data 身份列出调度计划与下次运行时间，确认无遗漏
sudo -u www-data /usr/bin/php8.2 artisan schedule:list
```

---

## 5. Supervisor 队列 Worker

### 5.1 队列与 Job 映射

系统按优先级拆成 **4 个队列**（Job 类构造函数里 `onQueue()` 指定），由快 / 慢两个 Worker 池处理，避免商品同步等长任务阻塞订单通知 / 支付链接：

| 队列 | Job / 监听器 | tries | backoff | 归属池 |
|---|---|---|---|---|
| `notifications` | `SendOrderNotificationJob` | 1 | — | 快 |
| `payment-links` | `SendPaymentLinkJob` | 3 | `[60,300,600]` | 快 |
| `default` | `SendTelegramNotification`（队列化监听器） | 无（跟随 CLI） | — | 快 |
| `low` | `NotifyAdConversionJob` | 1 | — | 慢 |
| `low` | `SyncOrderTrackingJob` | 无（跟随 CLI） | — | 慢 |
| `low` | `ProcessLogisticsImportJob` | 3 | `[60,300,600]` | 慢 |
| `low` | `SyncSiteProductsJob` | 3 | `[60,300,600]` | 慢 |

> **重试次数优先级**：Job 类内的 `$tries` / `$backoff` **优先于** `queue:work --tries`。因此下文 CLI 里的 `--tries=1` 只是"未定义 tries 的 Job"（如 Telegram 监听器、`SyncOrderTrackingJob`）的兜底值；`SendPaymentLinkJob` / `SyncSiteProductsJob` 等定义了 `$tries=3` 的 Job 仍会重试 3 次，不受 CLI 影响。

### 5.2 配置文件

`/etc/supervisor/conf.d/sscpay-server-worker.conf`（替换 `APP_PATH` / `PHP_BIN`）：

```ini
; ---- 快车道：订单通知 / 支付链接 / Telegram，永不被慢任务阻塞 ----
[program:sscpay-server-worker-fast]
process_name=%(program_name)s_%(process_num)02d
command=/usr/bin/php8.2 /var/www/sscpay-server/artisan queue:work redis --queue=notifications,payment-links,default --sleep=3 --tries=1 --timeout=120 --max-time=3600
autostart=true
autorestart=true
user=www-data
numprocs=3
redirect_stderr=true
stdout_logfile=/var/log/sscpay-server/worker-fast.log
stdout_logfile_maxbytes=50MB
stdout_logfile_backups=5
stopwaitsecs=150
environment=APP_ENV="production"

; ---- 慢车道：商品同步 / 物流同步 / 物流导入 / 广告转化 ----
[program:sscpay-server-worker-slow]
process_name=%(program_name)s_%(process_num)02d
command=/usr/bin/php8.2 /var/www/sscpay-server/artisan queue:work redis --queue=low --sleep=3 --tries=1 --timeout=1800 --max-time=7200
autostart=true
autorestart=true
user=www-data
numprocs=1
redirect_stderr=true
stdout_logfile=/var/log/sscpay-server/worker-slow.log
stdout_logfile_maxbytes=50MB
stdout_logfile_backups=5
stopwaitsecs=1830
environment=APP_ENV="production"
```

### 5.3 参数说明

- **`--queue` 列表即优先级顺序**：快车道按 `notifications` → `payment-links` → `default` 取任务，前一队列取空才看下一个。
- **`--timeout`**：单任务最长执行秒数。慢车道 `SyncSiteProductsJob`（WooCommerce 商品同步）**最坏约 18 分钟**，必须设 `1800`；默认 `60` 会直接杀死任务。快车道任务都很短，`120` 足够。
- **`stopwaitsecs` 必须 ≥ 对应 `--timeout`**：否则优雅停机时正在执行的任务会被 SIGKILL 强杀，导致数据不一致（慢车道 `1830 > 1800`）。
- **`REDIS_QUEUE_RETRY_AFTER` 必须 > 慢车道 `--timeout`**（设为 `1900`），否则 Redis 会在任务没跑完时就认为它"丢失"并重新派发，导致同一商品同步任务被并发执行两次。
- **`--max-time`**：Worker 运行满该秒数后自动重启，兜底加载新代码（配合发布时的 `queue:restart`）。
- **`numprocs`**：每个 Worker 独占一个 MySQL 连接。快车道 `3` + 慢车道 `1` = 4 个常驻连接，按服务器规格与 MySQL `max_connections` 规划，不要盲目调大。
- **`user=www-data`**：Supervisor 以 root 启动后降权到 www-data 运行 Worker，保证写文件属主一致。
- **`environment=APP_ENV="production"`**：必须显式设置，否则 Worker 可能跑在错误模式下。

### 5.4 启用与管理

```bash
sudo supervisorctl reread
sudo supervisorctl update
sudo supervisorctl status                       # 确认两池 RUNNING

# 单独重启某一池
sudo supervisorctl restart sscpay-server-worker-fast:*
sudo supervisorctl restart sscpay-server-worker-slow:*

# 查看实时日志
sudo tail -f /var/log/sscpay-server/worker-slow.log
```

---

## 6. 日志轮转（logrotate）

`/etc/logrotate.d/sscpay-server`（只管 Laravel 应用日志）：

```
/var/www/sscpay-server/storage/logs/*.log {
    daily
    rotate 14
    compress
    delaycompress
    missingok
    notifempty
    copytruncate
    su www-data www-data
}
```

- **`copytruncate`**：先复制旧日志再原地清空，文件 inode 不变，常驻进程（Monolog）无需重开句柄就能继续写入。**不要用 `create`**——那样 logrotate 把旧文件移走后，Monolog 仍写已被移走的旧 inode，新日志文件会一直是空的。
- **`su www-data www-data`**：以 www-data 身份执行轮转，保证属主一致；若 logrotate 以 root 运行时报父目录权限错误，这一行可解决。
- **Worker 日志不纳入这里**：`/var/log/sscpay-server/*.log` 已由 Supervisor 的 `stdout_logfile_maxbytes=50MB` / `stdout_logfile_backups=5`（见 5.2）自行轮转，两处同时轮转会冲突，交给 Supervisor 即可。

---

## 7. Nginx + PHP-FPM（www-data 运行）

> 仓库不自带 Nginx / PHP-FPM 配置，以下为参考模板，按实际域名与路径调整。

### 7.1 PHP-FPM pool（`/etc/php/8.2/fpm/pool.d/www.conf`）

```ini
[www]
user = www-data
group = www-data
listen = /run/php/php8.2-fpm.sock
listen.owner = www-data
listen.group = www-data
listen.mode = 0660
pm = dynamic
pm.max_children = 20
pm.start_servers = 4
pm.min_spare_servers = 2
pm.max_spare_servers = 6
```

### 7.2 Nginx 站点（`/etc/nginx/sites-available/sscpay-server.conf`）

```nginx
server {
    listen 80;
    server_name pay.example.com sma.example.com applo.example.com apios.example.com;
    root /var/www/sscpay-server/public;
    index index.php;

    client_max_body_size 20M;   # 物流批量导入 CSV 上传

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.2-fpm.sock;
        fastcgi_read_timeout 120;
    }

    # 禁止访问隐藏文件（.env / .git）
    location ~ /\. {
        deny all;
    }
}
```

- Nginx `worker_processes` 以 `www-data` 运行（`/etc/nginx/nginx.conf` 顶部 `user www-data;`）。
- `root` 必须指向 `public/`，而非项目根目录，避免 `.env` 等敏感文件被直接下载。
- 上线后建议配置 HTTPS（Let's Encrypt / 云厂商证书），并将 `APP_URL` 与各域名限制项改为 `https://`。

---

## 8. 首次部署流程

```bash
cd /var/www/sscpay-server

# 1. 依赖（PHP 用绝对路径，Node 仅构建期需要）
composer install --no-dev --optimize-autoloader
npm ci --include=dev && npm run build   # 或在 CI 构建后上传完整 public/build

# 2. 环境变量
cp .env.example .env                    # 按第 3 节填写生产配置
/usr/bin/php8.2 artisan key:generate    # 必须：Application.api_key 依赖 APP_KEY

# 3. 建库 + 迁移 + 种子（顺序不可调，权限必须先于角色）
/usr/bin/php8.2 artisan migrate --force
/usr/bin/php8.2 artisan db:seed

# 4. 创建超级管理员（不要用 make:filament-user）
/usr/bin/php8.2 artisan make:super-admin

# 5. 存量库补建商户默认角色（幂等，新库可跳过）
/usr/bin/php8.2 artisan merchants:provision-roles

# 6. 生产优化缓存
/usr/bin/php8.2 artisan filament:upgrade
/usr/bin/php8.2 artisan config:cache
/usr/bin/php8.2 artisan route:cache
/usr/bin/php8.2 artisan view:cache
/usr/bin/php8.2 artisan storage:link    # 如使用 public 磁盘

# 7. 权限归位（部署过程可能产生非 www-data 文件）
sudo chown -R www-data:www-data /var/www/sscpay-server
sudo chmod -R ug+rwx /var/www/sscpay-server/storage /var/www/sscpay-server/bootstrap/cache

# 8. 拉起 Worker + 配置 cron（第 4、5 节）
sudo supervisorctl reread && sudo supervisorctl update
sudo crontab -u www-data -e
```

---

## 9. 日常自动部署

每次正常部署恢复访问后自动[检查和发布钱包](#3211-钱包自动发布)。签名安装包还未就绪时平台照常提供上一版，调度器每十分钟重新检查。

已有站点以仓库根目录的 [deploy.sh](../deploy.sh) 作为日常上线入口。首次使用前将脚本所在版本部署到服务器，确认站点运行账号能拉取 Git、写入项目目录，并已按前文配置 `.env`、原有 `APP_KEY`、数据库、Redis 和插件存储。服务器需具备 Git、Composer、符合第 1 节要求的 Node/npm 和 `flock`（Linux 的 util-linux），PHP 还需安装 ZIP 扩展。

```bash
cd /var/www/sscpay-server

# 自动识别账号并检查权限，检查通过后再正式部署。
bash deploy.sh --check
bash deploy.sh

# 多 PHP 版本时指定实际 CLI；Composer 也使用所选 PHP 执行。
DEPLOY_PHP=/usr/bin/php8.3 bash deploy.sh

# CI 已检出目标提交时，跳过 Git 拉取，其他上线步骤完整执行。
bash deploy.sh --no-pull
```

非 root 启动时沿用当前账号。root 启动时，脚本依次从本站 `storage/`、日志/框架目录与 `bootstrap/cache/` 的非 root 属主、项目目录与 `.env` 的非 root 属主中识别账号；两级文件归属均无候选时，才参考 PHP-FPM worker 进程。每一级必须得到唯一 UID，多账号冲突会列出来源并停止；无证据或 UID 没有对应系统账号时也会停止。优先使用本站目录证据，避免仅根据另一站点的全局 PHP-FPM 进程选择账号。特殊混合属主环境仍可用 Shell 环境变量 `DEPLOY_USER` 显式覆盖。

选中账号后，通过 `runuser` 切换执行；缺少 `runuser` 时使用 `sudo -n -H`。保留原参数、`PATH`、`DEPLOY_PHP` 与 `DEPLOY_COMPOSER`，全部部署命令使用该账号执行；非 root 启动但与显式 `DEPLOY_USER` 不一致时停止。账号和切换工具检查均在创建部署锁、进入维护模式及执行 Composer 前完成。Composer 在 root 非交互执行时会禁用插件，说明见 [Composer 官方文档](https://getcomposer.org/root)。

权限预检在切换后的实际账号下执行：`.env`、部署脚本和 PHP 自动加载文件必须可读；源码的目录链和 Git 目录必须可读、可写、可进入；依赖树检查目录可操作且文件可读；框架缓存、日志、插件构建/本地发布及前端生成目录还会检查已有文件可写。检查覆盖 Git 公共目录、已有部署锁和嵌套目录，缺失目录检查最近的已有父目录，错误输出具体路径。`.env` 仅需读取，Git 对象及依赖文件可保持只读；运行目录中的 `.gitignore` 也仅需读取。此前 root 运行产生的属主问题按第 2 节核对，预检只报告问题，不修改属主、模式或 ACL。

前端工具在切换账号后选择：显式 `DEPLOY_NODE_BIN` 优先，否则依次检查本站 `storage/app/deploy-tools/node/bin`、共享 `/opt/sscpay-node/bin`，均未配置时使用原 PATH。所选目录必须同时提供可执行的 `node` 与 `npm`，脚本将其加入本次部署的 PATH 开头并打印实际路径。Node 版本在维护模式前按 `^20.19.0 || >=22.12.0` 检查，与 `package.json` / 锁文件的根 `engines.node` 保持一致；不兼容版本直接停止，安装依赖另加 `--engine-strict`。调整最低版本时同步维护三处声明及 `check_node_runtime()`。

npm 缓存固定为本站 `storage/app/deploy-cache/npm`，通过大小写两种 npm 配置环境变量覆盖原缓存位置，避免站点账号依赖不可写的 HOME 缓存。预检检查缓存目录、索引及日志可写，允许 `_cacache/content-v*/` 中的内容文件保持只读；正式部署在维护模式前创建缓存目录，`--check` 只检查而不创建。该目录由现有 `storage/app/.gitignore` 忽略，不随 Git 提交。

`--check` 执行上述预检及 Git 工作区/上游分支检查后退出，不创建部署锁、拉取代码、进入维护模式、执行迁移或发布文件；Git 状态检查关闭可选索引锁。正式部署也会自动执行同样的预检，失败时站点保持原访问状态。预检反映当前文件系统权限，后续磁盘空间、外部存储或并发变更造成的失败仍按部署错误处理。

脚本先检查工作区干净并取得本机部署锁，使用维护模式保护更新窗口，通过 `git pull --ff-only` 更新当前分支，随后安装生产 PHP 依赖、构建前端、更新 Filament 资源并缓存当前环境配置。插件协议检查与 `plugins:sync --dry-run` 在迁移前完成，提前发现协议遗漏、构建错误、版本冲突或降级。之后执行 `migrate --force`、权限同步、链上支付模板补建、区块链地址补查计划初始化、路由缓存、`telegram:register-webhook --if-configured`、视图缓存、`plugins:sync`、`queue:restart`，全部成功才恢复站点访问。Telegram 全部未配置时跳过，已配置时按[快速绑定说明](#31-telegram-快速绑定)同步回调。注册期间站点仍处维护模式，实际投递需恢复访问后验证。`filament:upgrade` 会清除配置、路由和视图缓存，因此这些最终缓存必须在它之后生成。

每次迁移后，脚本自动执行 `php artisan db:seed --class=PermissionSeeder --force --no-interaction`，补齐 `web` 权限记录、刷新权限缓存，并按预设同步平台共享的「商户级管理员」角色。若旧版本建号时提示缺少 `crypto_finance.view`，升级后用超级管理员打开「平台管理 → 管理员」，按登录账号查找。已有记录时，确认账号类型为「商户级管理员」并保存，以补上角色绑定。没有记录时可重新创建。

权限同步后，脚本执行 `php artisan db:seed --class=CryptoPaymentTemplatesSeeder --force --no-interaction`，逐项检查 BTC、LTC、ETH、USDT-ERC20 和 USDT-TRC20。仅当默认名称和标签都未被使用时才新增模板，已有模板的名称、字段、标签和启停状态均保持不变。若标签重复、模板被停用或名称被其他模板占用，需由超级管理员核实。补建模板不会创建支付渠道或打开链上收款开关。

首次登记 `combined_orders.confirm` 时，`PermissionSeeder` 会为已有「查看组合订单」权限的商户「财务管理员」角色和对应模板补上「确认组合订单尾款」。保留其他权限、自建角色和用户绑定。再次部署会保留之后的撤销操作。超级管理员可直接操作，平台「商户级管理员」无此权限。商户操作人须具备查看和确认权限，绑定身份验证器后在组合订单详情核对尾款并输入本人动态验证码。上传的凭证保存在 `storage/app/private`，多实例部署须共享并持久化该目录。

**组合尾款与本地关单**

本地关单无需升级付款站插件。关联已付款订单、平台代收和商户自收都沿用现有查单接口。有原尾款单时，系统先查单。原渠道已收款时按实际付款处理，查单失败或结果不明确时暂停确认。核实未付后，系统在同一事务内取消本地待付款子单、清除付款链接并确认尾款，无需等到过期。未发起下一笔付款时跳过查单。商户网站沿用 V2 协议，凭证、流水号和备注不下发。

系统不会请求付款站关单。客户保存的付款站链接可能仍可支付，确认前请提醒客户停止使用旧链接。若原渠道后来报告收款，请在组合订单列表筛选「原子单迟到款」核对。

**平台代收尾款对账**

商户财务可先确认收齐并正常履约。平台代收款在匹配可信账单前标为「平台待对账」，不增加商户余额。平台账单系统可在服务器运行 `php artisan combined-orders:import-receipts /path/to/statement.csv --no-interaction`，不需要逐单审批。只导入收款方核实过的已到账交易，文件由受信任的账单系统提供，不能使用商户上传的凭证代替。未接入银行或支付机构的自动拉取，未导入的流水保持待对账。

UTF-8 CSV 首行固定为 `merchant_id,reference,currency,amount,net_usd`。各列依次填写商户 ID、平台账户全局唯一的收款流水号、三位大写原币代码、原币实收金额、扣费后应入账的美元净额。金额最多两位小数，净额不得超过尾款折算额。流水号去除首尾空白，保留大小写。多个收款账户可能使用相同流水号时，请统一使用包含账户标识的流水号，财务确认时填写相同内容。

账单可先于确认导入，匹配后按商户结算和保证金设置仅入账一次。错误行返回非零退出码，其他已成功的行不会回滚。修正错误行后可再次导入，同一条已导入的账单不会被新数据覆盖。组合订单可筛选「平台待对账」与「原子单迟到款」。迟到的原渠道付款保留在网关事件中，需核对实际收款，系统不会自动再入账或退款。

物流批量上传支持商户订单号的升级包含[新增明细字段迁移](../database/migrations/2026_11_18_171052_add_merchant_order_no_to_logistics_import_task_records_table.php)，由上述 `migrate --force` 自动执行，随后 `queue:restart` 让物流导入 Worker 加载新匹配规则，无需额外手工命令或历史数据回填。原系统订单号模板继续兼容；商户订单号模板最少保留 `merchant_order_no`、`logistics_company`、`tracking_number` 三列。本次仅调整文件导入，不变更商户 API 或商城插件物流协议。

`plugins:sync` 自动处理 `PluginCatalog` 已接入的全部插件，包括 WordPress PayPal、信用卡、OpenCart 3 / 4 商城插件及付款站聚合网关。发布使用与下载页面相同的 `PLUGIN_RELEASE_DISK`。所有包先构建并完成版本预检，再逐个发布；相同版本和内容可重复执行，保留原发布时间，缺失的索引或 ZIP 可由相同源码补齐。各插件按独立稳定入口发布，OSS 写入失败时命令返回失败；跨插件切换不提供事务。预检读取存储并在本机构建安装包，不会试写 OSS，写权限或上传故障仍会在实际发布时阻止恢复站点。

任一步骤失败均返回非零退出码；进入维护模式后的失败会保留维护状态，并输出失败阶段。修复后重新执行 `bash deploy.sh`，迁移和相同内容的插件发布可重试；脚本不自动回滚数据库，也不覆盖未提交代码、不复制 `.env`、不重新生成密钥或执行种子。多实例部署需由部署平台统一调度并使用共享插件存储，本机 `flock` 只串行化同一项目目录的部署。

后续功能若增加上线必需操作，须同步接入此脚本或其调用的 Artisan 命令，保证能重复运行，并补充回归和本节说明。GitHub Release 及原仓库过渡镜像继续由下文的 tag 工作流负责；日常部署直接维护本站下载与更新入口。

- `queue:restart` 对**所有** Worker 生效，依赖 Redis 连通性；若 Redis 认证失败（如 `WRONGPASS`）则不生效，此时改用 `sudo supervisorctl restart sscpay-server-worker-fast:* sscpay-server-worker-slow:*`。
- `--max-time` 是兜底：即使漏跑 `queue:restart`，Worker 也会在运行满设定秒数后自动重启加载新代码。

### 登录账号与部署账号使用不同的 Node

root 执行 `node -v` 不能代表站点账号所用的版本。例如 root 的 `/root/.nvm/versions/node/v22.23.4/bin/node` 与 `www-data` 的 `/usr/bin/node`（18.x）是两套环境，22.23.4 已满足构建要求。将既有 Node 与配套 npm 放到站点可访问的共享目录即可；下面以首次设置 `/opt/sscpay-node` 为例，在服务器用 root 执行，来源路径按实际 nvm 版本调整：

```bash
(
    set -e
    deploy_node_source=/root/.nvm/versions/node/v22.23.4
    deploy_node_target=/opt/sscpay-node
    if [ -e "$deploy_node_target" ] || [ -L "$deploy_node_target" ]; then
        echo '共享目录已存在，请先核对其中的 Node/npm，避免覆盖现有运行时。' >&2
        exit 1
    fi
    install -d -m 755 "$deploy_node_target/bin" "$deploy_node_target/lib/node_modules"
    install -m 755 "$deploy_node_source/bin/node" "$deploy_node_target/bin/node"
    cp -a "$deploy_node_source/lib/node_modules/npm" "$deploy_node_target/lib/node_modules/"
    ln -s ../lib/node_modules/npm/bin/npm-cli.js "$deploy_node_target/bin/npm"
    ln -s ../lib/node_modules/npm/bin/npx-cli.js "$deploy_node_target/bin/npx"
    chmod -R a+rX,go-w "$deploy_node_target"
)
```

随后同步新版脚本，在项目目录执行 `bash deploy.sh --check`，确认打印的 Node 是共享目录中的 22.23.4，npm 路径也来自同一目录，再执行 `bash deploy.sh`。脚本会自动选择共享目录，后续无需每次指定 `DEPLOY_NODE_BIN`，也不需要给站点账号开放 root 家目录。若前一次失败已留下维护模式，完成整次部署后才会自动恢复访问。

### 收款页报错：Vite manifest 缺少 checkout.js

如果出现 `Unable to locate file in Vite manifest: resources/js/checkout.js`，表示服务器上的 manifest 没有收款页入口。当前 `vite.config.js` 已配置该入口；应确认部署的是最新代码，并重新构建配套资源，无需修改 `.env`。

```bash
cd /var/www/sscpay-server
node -v                                 # 需满足上方 Node.js 版本要求
npm ci --include=dev                     # Vite 等构建工具位于 devDependencies
npm run build                           # 成功后再继续发布
node -e 'const fs = require("node:fs"); const m = JSON.parse(fs.readFileSync("public/build/manifest.json", "utf8")); const e = m["resources/js/checkout.js"]; if (!e || !fs.existsSync("public/build/" + e.file)) { throw new Error("收款页构建产物缺失"); } console.log(e.file);'
```

`public/build` 被 Git 忽略，单独 `git pull` 不会更新它。若服务器不安装 Node.js，在 CI 或本地针对同一版本代码构建，然后将 **整个 `public/build` 目录**随本次版本部署（包含 manifest、JS、CSS、动态加载模块和图片）。只上传 manifest 或仅清理 Laravel 缓存无法补齐构建产物。多实例部署需要每个实例使用同一份产物。

---

## 10. 上线检查清单

- [ ] `.env`：`APP_ENV=production`、`APP_DEBUG=false`、`APP_KEY` 已生成且与生产一致
- [ ] `QUEUE_CONNECTION=redis` / `CACHE_STORE=redis` / `SESSION_DRIVER=redis`
- [ ] **`REDIS_QUEUE_RETRY_AFTER=1900`**（> 慢车道 `--timeout=1800`）
- [ ] `storage/`、`bootstrap/cache/`、`storage/app/backups/` 属主为 `www-data` 且可写
- [ ] `crontab -u www-data -l` 含且仅含 `schedule:run`（**不要**放 `schedule:finish`，裸跑会报 `missing: "id"`，见 4.1）
- [ ] `sudo -u www-data php artisan schedule:list` 列出全部 8 个调度任务
- [ ] `sudo supervisorctl status` 两池均 `RUNNING`，且 `user=www-data`
- [ ] `mysqldump` 在 cron 的 `PATH` 内，`db:backup:upload` 手动跑一次能上传到 OSS
- [ ] `/etc/logrotate.d/sscpay-server` 已配置（`copytruncate` + `su www-data www-data`）
- [ ] Nginx `root` 指向 `public/`，`.env` / `.git` 被 deny
- [ ] `deploy.sh` 已成功执行；Filament 资源更新后已重新缓存配置、路由及视图
- [ ] 健康检查 `GET /up` 返回 200
- [ ] 后台 `/admin` 能用超级管理员登录；`GET /sync/products/{paymentMethod}` 调试入口已按 README「12.10」移除或加权限中间件
- [ ] `failed_jobs` 表存在，监控失败任务：`php artisan queue:failed`

---

## 电商插件发布与更新

WordPress PayPal / 信用卡的维护源在 `plugins/wordpress/`，OpenCart 3 / 4 的维护源在 `plugins/opencart/`（每代一个安装包，内含 PayPal 与信用卡）；原 WordPress 独立仓库保留作为旧安装的兼容分发入口。本项目的主页链接到 `/plugins`，更新检查接口为 `GET /plugins/updates/v1/{slug}`，下载地址为 `GET /plugins/{slug}/{version}/download`。更新服务的 `v1` 是元数据接口版本，与支付协议 `2.0` 分开编号。接口公开只读，不要求商户 API 密钥；安装包从私有磁盘流式下载，保留 SHA-256 校验。

### 本地构建与验收

```bash
php artisan plugins:check --no-interaction
php artisan test --compact tests/Unit/WordPressPaymentProtocolTest.php tests/Feature/PluginDistributionTest.php tests/Feature/WordPressV2ContractTest.php
php artisan plugins:build sscpay-payment-paypal --no-interaction
php artisan plugins:build sscpay-payment-creditcard --no-interaction
php artisan plugins:build sscpay-opencart3 --no-interaction
php artisan plugins:build sscpay-opencart4 --no-interaction
php artisan test --compact tests/Unit/OpenCartPaymentProtocolTest.php tests/Feature/OpenCartGatewayTest.php tests/Feature/OpenCartV2ContractTest.php tests/Feature/OpenCartDistributionTest.php
COMPOSER_ROOT_VERSION=dev-main composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction --working-dir=plugins/merchant/sscpay-gateway-aggregator
php artisan plugins:build sscpay-gateway-aggregator --no-interaction
```

安装包和 `release.json` 输出到 `storage/app/plugin-builds/{slug}/{version}/`，不会打包 Laravel 源码、配置、Git 文件或测试。WordPress 文件列表固定为插件主文件、`index.php`、`includes/`、`assets/`、`languages/`；OpenCart 3 打包 `upload/` 与 `install.json`，4 打包 `admin/`、`catalog/`、`install.json`，两者注入白名单共享客户端、模板及版本文件。共享代码使用 PHP 7.4 语法，OpenCart 4 运行时至少 PHP 8.0；Laravel Pint 排除整个插件目录，CI 以 PHP 7.4 / 8.0 / 8.3 检查语法。

`plugins:publish {slug}` 会构建并上传单个插件；`plugins:sync` 会预检并发布全部已接入插件，已纳入日常部署脚本。两者都使用 `config/plugins.php` 指定的磁盘。未配置 `PLUGIN_RELEASE_DISK` 时为本地私有 `local`，文件实际位于执行机器的 `storage/app/private/plugin-releases/`，必须在对应服务器发布并持久保存该目录；多实例及 GitHub Actions 发布使用 `PLUGIN_RELEASE_DISK=oss`，与运行应用对齐 bucket/prefix。版本 ZIP 和清单均写入成功后才更新该插件的 `stable.json`；同一版本不同内容拒绝覆盖，旧版本不能替换更新的稳定版本。下载页始终从已发布记录读取版本；单独 `git pull` 或 `plugins:build` 不会创建线上发布记录。

### 网关插件的后台下载

`deploy.sh` 从 `plugins/merchant/sscpay-gateway-aggregator/composer.lock` 安装生产依赖，随后由 `plugins:sync` 预检并发布网关 ZIP。`1.17.0` 起只分发这一份公开包。构建使用源码、静态资源和运行依赖，所有环境共用相同的 ZIP，回调密钥与支付账号凭证均单独配置。网关版本取自主文件，修改发布内容后同步递增插件头部 `Version` 和 `PGA_VERSION`。使用固定的 Composer 根包版本避免无关的 Git 提交改变同一网关版本的打包内容。

平台和商户后台的「创建支付方式」及「编辑支付方式」页面保留「下载网关插件」。从 `1.15.2` 起，免登录的 HTTPS 地址 `GET /plugins/gateway/download` 也提供最新安装包。文件仍存放在私有发布磁盘；不要把整个历史发布目录设为公开。商城下载中心不混入收款站插件。

**付款资料归档（网关 1.18.0）。** 先通过现有 `deploy.sh` 部署平台。其增量迁移创建两张归档表，`plugins:sync` 发布网关包。各付款站升级后自动运行插件 DB 1.8.0 迁移。Laravel Scheduler 每分钟执行 `gateway:sync-payer-receipts`，付款站沿用 WP-Cron 执行查单、重试及漏排恢复。归档连接使用现有 HTTPS 站点地址、WooCommerce 读写密钥及两端一致的回调签名密钥。Woo 密钥所属用户须有付款站的网关配置管理权限。保留 Laravel `APP_KEY` 和付款站用于加密的密钥。旧插件未提供归档接口时继续处理原支付流程，升级启用后开始采集。协议和排障见[付款用户资料归档](wordpress/s-system-payment-status-notify.md#付款用户资料归档)。

**在线更新。** WordPress 默认从 `https://www.ssecurepay.com/plugins/gateway/updates/v1` 查版本，从同源的 `GET /plugins/gateway/updates/v1/{version}/download` 匿名下载 ZIP。反向代理须正确传递 HTTPS 信息。自建更新服务时，由具备更新权限的管理员在「支付网关聚合 → 设置 → 修改更新域名」填写提供相同接口的可信 HTTPS 域名。公开接口只提供标记为可公开更新且版本至少为 `1.15.2` 的包。

WordPress 在允许自动更新的新装单站上，由具备插件更新权限的管理员激活时默认开启本插件自动更新。已有站点沿用原选择，多站点由网络管理员管理。可在「插件 → 已安装的插件」检查或调整。站点须能定期执行 WP-Cron，检查和下载更新均无需回调密钥。

**首次设置。** 运维通过独立的私密渠道向受信任的站点管理员提供当前平台环境的回调签名密钥，与 Laravel 的 `PGA_WEBHOOK_SECRET` 一致。管理员安装公开包后，在「支付网关聚合 → 设置 → 出站回调签名密钥 → 修改回调密钥」输入并保存。密钥加密保存在当前站点，设置页仅显示是否可读取。多站点分别配置。缺少密钥时网关无法签发支付回调。

**旧站升级。** 已经在设置页保存的密钥优先，原先由初始化插件写入的站点默认值也可继续使用。升级前备份数据库、原插件及 WordPress 安全盐。对低于 `1.15.2`、尚未保存旧通道凭证解密密钥的站点，须在旧版仍启用时先完成凭证迁移，再覆盖安装新 ZIP。旧更新器未报告完成准备时，平台拒绝为其提供自动更新清单。迁移站点 ID 或轮换 WordPress 安全盐前也须安排凭证迁移。

1. 把同一个公开 ZIP 解压到网站根目录之外的私有目录，保留线上旧插件并保持启用。
2. 在旧 WordPress 根目录运行下面的命令，将示例路径换成实际解压路径。多站点加 `--url=<子站地址>`，逐个网关站执行。脚本使用该站已加载的旧配置，封存可用的旧通道凭证解密密钥和默认回调密钥。

   ```bash
   wp eval-file /私有解压目录/sscpay-gateway-aggregator/src/prepare-legacy-upgrade.php
   ```

3. 命令成功后，在 WordPress「插件 → 安装插件 → 上传插件」上传原 ZIP，选择覆盖当前版本。打开设置检查回调密钥，若尚未配置则手工填写。核对通道配置可读取，并通过沙箱订单验证平台收到支付结果。此后的版本可直接使用 WordPress 自动更新。

### 商城客户 IP

WordPress PayPal／信用卡从 `1.2.0`、OpenCart 3／4 从 `1.1.0` 起，在结账时读取商城服务端的 `REMOTE_ADDR`，不读取未经验证的转发头。直连不需额外配置；商城若使用 CDN 或反向代理，应在商城源站只信任实际代理的 IP 网段，恢复真实地址到 PHP 的 `REMOTE_ADDR`。否则商城只能看到代理地址。不要信任所有来源的 `X-Forwarded-For` 或 `CF-Connecting-IP`。

分阶段升级时，先验证商城源站的地址识别，再部署 Laravel（增量迁移沿用 `deploy.sh`）并升级收款站的 [聚合插件](wordpress/wordpress-site-setup.md#41-按站点用途安装插件)到 `1.14.0`，再让商城站安装或更新插件。旧商城不传、旧 Laravel 忽略新字段、旧收款站忽略新字段，都不阻断下单，但须三端都升级后才会完整保存及显示。旧单不补录；用测试凭证下新单，核对后台订单、组合子单及收款站 WooCommerce 订单。

### GitHub Actions 配置

`.github/workflows/plugins.yml` 检查协议指纹、四个安装包版本递增、插件行为及服务端 v2 回归；建议将 `verify` 与 `php-compatibility` 设为分支合并必需检查。发布工作流只接受 `plugins/{slug}/v{version}`，如 `plugins/sscpay-payment-paypal/v1.1.0` 和 `plugins/sscpay-payment-creditcard/v1.1.0`，新增 OpenCart 使用 `plugins/sscpay-opencart3/v1.0.0` / `plugins/sscpay-opencart4/v1.0.0`；每个包各打一个 tag。

GitHub 仓库配置：

| 类型 | 名称 | 用途 |
|---|---|---|
| Secret | `PLUGIN_OSS_ACCESS_KEY_ID`、`PLUGIN_OSS_ACCESS_KEY_SECRET` | 发布账号，仅需插件对象前缀的读写权限 |
| Variable | `PLUGIN_OSS_BUCKET`、`PLUGIN_OSS_ENDPOINT`、`PLUGIN_OSS_PREFIX` | 与应用运行时 OSS 的 bucket、endpoint、prefix 对齐；CI 使用可从 GitHub 访问的公网 endpoint |
| Secret（兼容镜像可选） | `LEGACY_PLUGIN_RELEASE_TOKEN` | 可写两个原插件仓库 Release 的凭证，仅用于 CI |
| Variable（兼容镜像可选） | `LEGACY_PLUGIN_OWNER` | 原插件仓库所属账号或组织；仓库名分别为两个插件 slug |

推送 tag 后，工作流先检查对应 tag 的代码，生成 Actions 安装包附件，发布 OSS 稳定版本，再将安装 ZIP 与清单附到本仓库 Release。已配置兼容镜像时，把同一 ZIP 附到原仓库的 `v{version}` Release；原仓库只承担旧更新器的分发，不再作为新源码依据。GitHub 自动生成的整仓库 Source ZIP 不能作为插件安装包。发布工作流支持手动指定已有 tag 重试，整个发布任务串行执行，避免不同版本同时切换稳定入口。

### 首次迁移

1. 先部署下载与更新服务，再发布新插件包，并验证运行地址的元数据和 ZIP 可访问。
2. 将过渡版本的同一安装 ZIP 发布到原 PayPal / 信用卡仓库 Release。旧站点仍通过已有 GitHub 更新器升级；过渡版本启用后改为读取本项目。
3. 新更新器默认使用生产 API 根地址，留空时使用沙箱根地址；可在插件设置填写独立 HTTPS 更新服务根地址，或通过 `SSCPAY_UPDATE_BASE_URL` / 对应插件的 `SSCPAY_PAYPAL_UPDATE_BASE_URL`、`SSCPAY_CREDITCARD_UPDATE_BASE_URL` 覆盖。更新过程不发送支付 API Key 或 GitHub Token。
4. 升级保留原 slug、主文件、支付方式 ID、配置和订单引用。不要删除其他插件仍在使用的共用 GitHub Token。原仓库过渡 Release 保留，便于长期未升级的站点接入。

### OpenCart 安装、配置与升级

| 安装包 | 商城范围 | 插件 PHP 下限 | ZIP 结构 / 文件名 |
|---|---|---|---|
| `sscpay-opencart3` v1.0.0 | 3.0.x | 7.4 | `upload/`，下载 `sscpay-opencart3.ocmod.zip` |
| `sscpay-opencart4` v1.0.0 | 4.0.x / 4.1.x | 8.0（同时满足商城要求） | 根目录 `admin/`、`catalog/`、`system/`、`install.json`，文件名必须为 `sscpay.ocmod.zip` |

1. 在 OpenCart「扩展 → 安装器」上传对应包；4.x 再执行包的安装，然后在支付扩展中分别安装 `SSCPay PayPal`、`SSCPay Credit Card`，保存配置后启用需要的支付方式。使用默认结账入口；不支持订阅、循环扣款或无需商品记录的纯礼品券订单。
2. 每种支付方式分别填写 HTTPS API 根地址、App-ID、API Key、支付组和可选的指定渠道。后台密钥留空保留已保存值，不回显；默认平台标识 `opencart` 必须已在 SSCPay 的 `order.platforms` 中启用。不要使用带 `/api` 的根地址。配置通过 OpenCart 标准 setting 模型写入默认店铺，其他店铺继承时仍按 `store_id` 隔离订单和回调。
3. 配置状态映射：全额付款选择系统「处理中 / 完成」分类之一，其他映射必须属于非已付款分类；建议新建独立部分付款、退款和拒付状态。部分付款不减为零、不触发付款完成；过期但已付部分款项保留进度，不再引导继续付款；组合订单的售后 review 保留曾付款事实并显示远端状态，需人工处理。
4. 支付通知地址由客户端随建单发送。需要物流回传时，在 SSCPay 应用中填写插件设置显示的完整 shipment 地址，如 `https://商城域名/index.php?route=extension/payment/sscpaypaypal&sscpay_action=shipment`（3.x）或 `https://商城域名/index.php?route=extension/sscpay/payment/sscpaypaypal&sscpay_action=shipment`（4.x）；信用卡把末段换成 `sscpaycreditcard`。多店铺使用实际店铺域名。回传仅追加配送备注与去重记录，不改变付款状态。
5. 插件设置中的订单工具输入 OpenCart 订单 ID 可只读查询远端进度；商城状态由签名通知或持有不可猜回跳 key 的主动查询更新。发货填写 SSCPay 已登记的承运商代码、运单号及带时区 ISO 8601 时间。组合订单全额付清后逐个向真实已付款子单发送，同一请求重试跳过已确认成功的子单。
6. 可填写独立 HTTPS 下载站根地址并「检查新版本」，不发送支付密钥；返回版本、下载地址和 SHA-256。升级前备份，3.x 重新上传安装包；4.x 将 ZIP 根目录内容覆盖到 `extension/sscpay/`，不先卸载或删除支付记录。4.x 安装器通过 ZIP 文件名识别扩展代码，因此下载后不可改名；GitHub 自动生成的源码 ZIP 不能安装。

OpenCart 建单商户号固定为 `OC{3|4}-{store_id}-{order_id}`；第一次请求前持久保存，超时后沿用原号补单，跨支付方式 / 应用 / API 地址的复用被拒绝。卸载支付方式保留对账记录；不在卸载时删除扩展表。共享客户端修改后应重测并递增两个 OpenCart 包版本。

CI 另在独立 MySQL 8 临时库验证建表、事务回滚、nonce 防篡改及同单四并发回调。手工运行 `OpenCartStorageTest` 时显式提供 `OPENCART_TEST_MYSQL_DSN=mysql:host=127.0.0.1;port=3306`、`OPENCART_TEST_MYSQL_USER`、`OPENCART_TEST_MYSQL_PASSWORD`；测试自行创建并删除随机 `sscpay_oc_test_*` 库，完全不读取应用数据库配置。未配置时该专项跳过。协议契约测试仍使用隔离 SQLite 内存库。

当前验证覆盖协议、打包后入口、MySQL 存储及本机 3.0.3.8 的模板运行时；完整 OpenCart 3/4 安装、4.x 实际运行、主题/第三方结账、库存/优惠券等核心扩展联动及真实收款需在专用商城测试站验收。退款与拒付使用主动查询同步已有状态，本插件不提供真实退款发起动作。

### 插件开发与 API 同步规范

商户 API 与已接入商城插件在同一开发任务内交付。当前同步范围是 WordPress PayPal、信用卡及 OpenCart 3、4 四个安装包；后续平台接入后纳入相同流程。协议定义继续维护在 [API 手册](api.md)，本节只规定开发和交付约束。

商户 API 的美加地址仍需两位州省或地区代码，邮编改为选填，非空时校验格式。请先部署服务端，再允许商城省略邮编。商城自身的结账表单、公开收款页和后台手工下单保留各自的必填规则。自接 API 的商户按[美加收货地址校验](api.md#美加收货地址校验)核对请求。

本次配套的 WordPress PayPal 和信用卡插件均为 1.3.1，OpenCart 3 和 4 插件均为 1.2.1。WordPress 两个插件从 1.3.0 起显示地址纠错提示。OpenCart 从 1.2.0 起优先发送 `zone_code` 并提示错误。旧版 OpenCart 如发送州省全称会收到 422，请同步升级商城端。服务端沿用 `deploy.sh` 调用的 `plugins:sync` 分发，无需数据库迁移。

| 范围 | 开发约定 |
|---|---|
| 源码与职责 | 以本仓库 `plugins/{platform}/{slug}/` 为维护源，原独立仓库仅作兼容分发。插件独立安装运行，不依赖 Laravel 的 `vendor/` 或另一个 SSCPay 支付插件已启用；只负责商城数据转换、API 调用、结果验证与商城状态映射，汇率、渠道路由及账务由服务端处理。 |
| 运行环境 | 每个平台声明并验证自己的商城、PHP 与 API 兼容版本。WordPress 与 OpenCart 共享客户端保持 PHP 7.4 语法，OpenCart 4 运行时至少 PHP 8.0，沿用相邻文件的 WordPress 风格，与 Laravel 服务端分别格式化、检查。 |
| 升级兼容 | 保留现有 slug、主文件、支付方式 ID、配置键、订单 meta 和已公开钩子的语义。保留目前支持的 V1 / V2 格式；不兼容变更需有服务端兼容期和升级迁移安排，不能假设所有商户会立即升级。 |
| 签名与数据 | 请求和回调遵循同一规范化签名算法，先对完整报文验证再转换字段。金额保持十进制字符串，不以浮点数判断已付金额；日志和更新请求不暴露 API Key、GitHub Token 等凭证。 |
| 支付与物流 | 同一订单重试沿用原商户号和已保存引用；事件去重、进度版本只前进，只有原订单付清才确认商城付款。按真实子单上传物流，按父商户号与运单号去重回传，不由物流回传改变支付状态。 |
| 测试 | 使用实际服务端报文验证每个已接入插件，覆盖完整验签、错误身份和金额、重复与乱序、部分与全部付款、同号重试及物流去重；发布检查覆盖包结构、版本和下载校验。变更行为时补充相应失败场景。 |
| 版本与安装包 | 插件版本独立于 Laravel 版本，使用三段版本号：缺陷修复递增修订号，兼容新增功能递增次版本，不兼容升级递增主版本。WordPress 头部 `Version`、版本常量与 `plugin.json.version` 一致；OpenCart 的 `install.json.version` 与清单一致，后台显示的版本由打包时注入，更新说明写清 API 变化与兼容范围。已发布版本包保持不可变。 |

每次涉及请求字段、响应字段、错误码、签名、付款通知、查询状态或物流协议变化，按以下顺序完成：

1. **确认影响。** 核对执行代码、API 文档和相关测试，逐个检查已接入插件的调用、验签、状态处理及数据保存。当前四个安装包都须给出兼容性结论；无需修改运行逻辑时说明原因，不为制造代码差异改写原有行为。
2. **同步适配。** 在本次任务中完成服务端与插件修改，保留旧订单、旧配置和兼容协议。字段新增也要检查完整体验签、金额类型和状态分支，不能仅凭 HTTP 200 判定已收款。
3. **补充并运行回归。** 更新相关插件测试与 [WordPress 契约测试](../tests/Feature/WordPressV2ContractTest.php)、[OpenCart 契约测试](../tests/Feature/OpenCartV2ContractTest.php)，验证旧格式与本次变化；新增行为的用例同时覆盖成功和重要失败路径。真实商城安装、升级或 MySQL 并发未验证时在交付记录中注明。
4. **同步版本与协议声明。** 当前指纹规则要求 API 关联文件变化后四个包都递增版本，维护各自版本值、`api_version` 和更新说明。格式化与协议文档更新完成后，执行 `php artisan plugins:check`，按输出的当前 SHA-256 更新各自 `plugin.json.protocol_hash`，然后重新检查；不能仅改版本或指纹代替适配与测试。
5. **检查并构建。** 执行本节的本地构建与验收命令。开发中可用 `php artisan plugins:check --base=HEAD` 比较未提交修改；CI 使用相应基线提交检查全部插件升版。确认四个安装包可独立构建，并核对 ZIP 内目录、版本与校验值。
6. **交付与发布。** 一起报告服务端变化、各插件版本、兼容性结论、验证结果和安装包位置，明确是否已经发布。版本准备、构建完成与生产发布分别记录；按兼容性安排部署服务端及发布插件，不将“API 已完成、插件尚待适配”作为默认交付状态。

**检查范围与能力边界：** [PluginProtocol::files()](../app/Support/PluginProtocol.php) 当前按登记文件的完整内容计算指纹，命中的文案或格式变化也会触发同步检查。指纹只能证明登记内容与插件声明对应，语义正确性仍由代码适配、回归和审查确认。新增协议实现文件或电商平台时，一并扩充插件目录发现、指纹覆盖、参数化契约测试、运行环境检查和发布工作流；下载页出现平台名称不代表插件已接入。CI 检测不一致并执行测试，不会自动重写插件业务代码。开发任务中的同步由开发者或 AI 完成；插件发布后的商户站安装升级遵循对应平台方式：WordPress 使用后台更新；OpenCart 使用版本检查和安装包升级，当前不在线自动覆盖文件。

V2 使用原建单、查单和发货路径；使用组合付款时，清空插件的「指定支付渠道」，并在对应支付组开启组合付款。已有指定渠道配置不会自动清除，指定渠道下单继续原语义。组合付款按父单 `event_id` / `version` 处理，只有付清父单才确认 WooCommerce 付款完成。商城物流集成可调用插件网关的 `sync_shipping($order, $shipment)`，按真实子单上传同一运单，不向父单上传。更完整的协议定义继续以 [API 手册](api.md#组合付款与-v2-通知) 为准。

如启用应用的「物流回传」，将完整接收地址设置为插件 WooCommerce 配置页显示的地址，通常为商户站的 `/wc-api/sscpay_shipment/`。该入口兼容两个支付方式，按商城订单实际网关的凭据对完整 body 验签；组合子单使用父商户号与父系统号定位，并按原商户号＋运单号去重。配送记录保存为 `_sscpay_shipments` 及订单备注，不改变付款或完成状态；需要同步到其他物流扩展时接入实际支付方式的 `sscpay_paypal_shipment_received` / `sscpay_creditcard_shipment_received` 钩子。

## 11. 常见坑与排查

| 现象 | 原因 | 处理 |
|---|---|---|
| 商品同步任务反复从头开始 / 被并发执行两次 | `REDIS_QUEUE_RETRY_AFTER`（默认 90）< 慢车道 `--timeout`（1800），任务没跑完就被判定丢失重新派发 | 设 `REDIS_QUEUE_RETRY_AFTER=1900`，重启 Worker |
| WooCommerce 同步每次约 60 秒就被杀 | `--timeout` 用了默认 60，覆盖不了 18 分钟最坏耗时 | 慢车道 `--timeout=1800`，`stopwaitsecs=1830` |
| 部署后队列仍跑旧代码 | 常驻 Worker 未重启 | `php artisan queue:restart`；Redis 不通时用 `supervisorctl restart` |
| `storage/` 报权限错误 / 日志写不进 | 曾用 root 跑 artisan；或 logrotate 用了 `create` 而非 `copytruncate`，Monolog 仍写旧 inode 导致新日志文件为空 | `chown -R www-data:www-data storage bootstrap/cache`；logrotate 用 `copytruncate` + `su www-data www-data` |
| `db:backup:upload` 失败，日志 `mysqldump failed` | cron 精简 `PATH` 找不到 `mysqldump`，或 DB 凭证 / 网络不通 | 确认 `mysqldump` 在 `PATH`（或写绝对路径），核对 `.env` DB 配置 |
| OSS 备份 SSL 连接超时 | 生产误用了仅内网可达的 Endpoint，或本地误用了内网 Endpoint | 生产（阿里云 ECS 同地域）可用内网 Endpoint；跨网络环境用公网 Endpoint |
| 定时任务不按预期时间跑 | 服务器时钟漂移，或 `APP_TIMEZONE` 与预期不符 | 开启 NTP 校时；`config/app.php` 默认 `PRC`，按需在 `.env` 设 `APP_TIMEZONE` |
| `queue:restart` 无效 | Redis 认证失败（`WRONGPASS`），时间戳写不进 cache | 核对 `REDIS_PASSWORD`；临时改用 `supervisorctl restart` |
| 后台/API 在错误域名下仍可访问 | `FILAMENT_PLATFORM_DOMAIN` / `FILAMENT_MERCHANT_DOMAIN` / `API_DOMAIN` 未配置（留空即不限制） | 按实际域名填写，见 README「11.3」 |

---

> 相关文档：README「11. 环境要求与部署」、「9. 异步任务与定时调度」；`doc/wordpress-integration.md`（插件对接）；`doc/s-system-payment-status-notify.md`（支付回调）。

## 法币逐笔退款上线

先运行现有 `deploy.sh` 部署平台。它会执行退款凭证及实扣本金的增量迁移，并通过 `plugins:sync` 发布付款侧聚合插件（逐笔退款需要 `1.16.0` 或更高版本）。随后在各收款 WordPress 站更新该插件并确认 WP-Cron 正常运行。按插件[升级说明](../plugins/merchant/sscpay-gateway-aggregator/UPGRADE.md)核对支付渠道的退款事件订阅；在测试环境重发一笔部分退款，核对订单详情中的渠道退款号、本金和手续费。

升级期间收到旧 `refunded` 状态时，`orders:settle-due` 分批对已锁定渠道的订单退避补查；财务也可从订单详情立即查询最新明细。已在旧系统或后台扣过的记录先核对渠道退款凭据，再关联已有退款或确认该笔独立退款。缺少凭据的历史订单保留待核对状态。参见[逐笔退款协议](wordpress/s-system-payment-status-notify.md#逐笔退款通知)。

## 平台监控与通知上线

正常部署会执行增量迁移、前端构建和队列重启。部署后，在「平台管理 → 系统配置 → 监控与通知」启用监控并填写需要接入的 Ping URL。首次上线总开关默认关闭，可先在后台配置，再手动启用。默认状态下，监控不会运行采集、探针或运维投递，外部回传接口不接收事件。Healthchecks.io 和 HetrixTools 各用一枚加密保存的回传令牌，运维 Telegram Bot Token 也加密保存。调度器、监控采集、运维投递与队列的 Ping URL 和运维群 ID 可直接编辑。

| 监控项 | 配置和触发方式 |
| --- | --- |
| 网站不可达 | 在独立 HTTPS 探测服务检查生产站点的 `/up`，期望 HTTP 200。建议每分钟探测，连续失败后由该服务直接通知运维群，并推送 down/up 至后台回调。 |
| 调度器心跳 | 新增每分钟一次的心跳检查，宽限 2 分钟，将所选服务商的 Ping URL 填入「调度器心跳地址」。Laravel 调度每分钟发送一次。 |
| 监控采集心跳 | 单独新增 1 分钟检查，建议宽限 3 分钟起。将 URL 填入「监控采集 Ping URL」。采集命令成功完成后才发送心跳。 |
| 运维投递心跳 | 单独新增 1 分钟检查，建议宽限 3 分钟起。将 URL 填入「运维投递 Ping URL」。需要有效的运维群配置。投递执行正常且没有仍未送达的失败消息时才发送心跳，重试耗尽的记录也会阻止心跳恢复。 |
| 四个队列 | 本次上线将四个队列 Ping URL 留空，后台队列采集和站内积压告警仍可使用。 |
| 业务积压 | 订单记账、结算、保证金自动释放、链上核验和链上记账每分钟读取到期数据。满 5 分钟且连续两次观测产生预警，满 15 分钟产生严重告警，连续两次正常后恢复。到期规则以对应业务查询为准。 |
| 支付状态不一致 | 默认暂停。启用时将环境变量 `PLATFORM_MONITOR_PAYMENT_DISCREPANCIES_ENABLED` 设为 `true`，由常规部署刷新配置缓存，并启用平台监控总开关。法币查单确认支付事实仍冲突时按渠道汇总。独立调度每轮最多复查 5 笔，间隔依次为 5、15、30 分钟，之后每小时复查。暂停期间可在通知中心「全部」查看历史记录，未发送的相关消息暂缓投递。 |
| 汇率拉取及更新时效 | 沿用每小时 `exchange:fetch` 和手动同步。全部失败立即生成严重告警。平台采集每分钟检查配置币种的最后写入时间，2 小时 15 分钟未更新预警，4 小时 15 分钟未更新升级严重。USD 对 USD 不参与检查。恢复以汇率表写入为准，沿用运维机器人及现有投递调度。 |

超级管理员在「系统配置 → 监控与通知」可分别编辑网站可用性、调度器、监控采集和运维投递的外部服务商。这四项默认选择 Healthchecks.io。已经配置的开发库会保留原 Ping URL、令牌值及回传地址。心跳只发往所选服务商，且只接收所选服务商的状态变化。

- **Healthchecks.io** 在系统配置的 `platform_monitoring.healthchecks_token` 生成并保存回传令牌。为对应检查的 up 和 down 事件配置 `POST /api/platform-monitoring/{monitor}`，`{monitor}` 对应 `website`、`scheduler`、`collector` 或 `ops-delivery`。请求头设为 `Content-Type: application/json` 和 `Authorization: Bearer <Healthchecks 回传令牌>`，发送体为 `{"status":"$STATUS","observed_at":"$NOW"}`。如果网站项选 Healthchecks.io，由独立于生产的执行器访问 `/up` 并向 Healthchecks 上报结果。Healthchecks.io 的 Telegram 集成关联实际启用的检查。
- **HetrixTools** 为 `/up` 创建 Website Monitor，给三个心跳分别创建 Heartbeat Monitor → Cron Job。为每个使用 HetrixTools 的监控项绑定对应的 32 位监控 ID。三个心跳的地址仍填入原有 Ping URL 字段。在 `platform_monitoring.hetrixtools_token` 生成并保存独立的 HetrixTools 回传令牌，在 Contact Lists 的 Webhook URL 填 `https://<生产 API 域名>/api/platform-monitoring/hetrixtools/events`，Webhook Authentication Token 填该令牌。共用一份 Contact List 即可，SSCPay 按监控 ID 路由。HetrixTools 发送原生 `monitor_id`、`monitor_status`（`offline` 或 `online`）和 Unix 秒级 `timestamp`。在同一联系人列表添加现有运维 Telegram 群并关联所用监控。[HetrixTools 回传文档](https://docs.hetrixtools.com/uptime-monitoring-webhook-notifications/) · [Webhook 鉴权](https://docs.hetrixtools.com/webhook-authentication-token/)

两种回传正常接收均返回 HTTP 204。切换前先配置新服务商及其回传，测试首次心跳、故障和恢复。验证后暂停旧检查，避免站外直接投递重复。站外服务商直接向 Telegram 投递这四项告警。若需在整站宕机后补齐后台历史，在 Webhook 前配置独立于生产的持久队列中继，保留原时间戳并按每个监控的事件顺序重试。整站宕机时生产回传地址可能不可达，立即提醒以运维群直发为准。

如果这三个心跳使用 Healthchecks.io，在该项目的 **Project Settings** 创建 **Read-write API Key**，填入 SSCPay「系统配置 → 监控与通知 → Healthchecks 管理 API Key」。同一把项目 Key 需能管理所有在本环境启用的 Healthchecks 心跳。此 Key 与 Healthchecks.io 回传令牌分别配置，加密保存，编辑时不回显。建议三个心跳使用独立项目。[Healthchecks 管理 API](https://healthchecks.io/docs/api/)

从 SSCPay 后台保存监控总开关时，关闭操作会先确认已配置的 Healthchecks 心跳均已暂停。若某项失败，保持 SSCPay 开启并提示检查名称，同时尝试恢复本次已暂停的项。重新开启时仅恢复 SSCPay 记录的检查，由下一次真实心跳确认运行。已在 Healthchecks 人工暂停的检查保持暂停。多台应用实例应共用调度所用的缓存，以便切换时与正在发送的心跳互斥。HetrixTools 的站外网站探测与告警照常运行。

在「监控与通知 → 运维通知」点击「Telegram 运维群绑定」，选择由启用中的超级管理员快速绑定的群或超级群。平台告警直接复用该群及其机器人。群解绑、停用或改绑后，投递暂停，重新明确选择后恢复。留空时沿用「系统配置 → 监控与通知」原有的手动 Bot Token 和群 ID。平台告警的投递记录和重试仍在「运维通知」查看，原「Telegram 通知管理」继续负责业务通知。先在测试环境验证探针超时、恢复、群消息与后台回调。网站故障期间后台回调可能暂时不可达，排障应先看外部监控及其 Telegram 投递记录。

采集和投递检查分别关联所选服务商的运维群 Telegram 集成。确认两项都已收到首次心跳，再分别停止一项任务，核对调度器仍正常、对应检查超时提醒及恢复回传。测试群的接收设置在 Healthchecks 项目内单独配置。

数据库备份继续每 6 小时上传 OSS。平台监控已停止备份心跳和告警。若 Healthchecks 项目中已有备份检查，在部署时暂停该检查，避免外部服务因收不到心跳而继续提醒。

队列页读取默认队列连接，支持 Redis 和数据库驱动。数据库驱动须先拥有正常的 Laravel `jobs` 表。每个环节取最多 200 条，达到上限时计数为下限。Redis 就绪重试任务的年龄可能使用任务创建时间。队列环节基于实际存储状态，可识别等待领取、预留执行和到期重试。定位 Job 内部步骤需要该任务本身提供日志或独立状态。外部心跳在探针排不过去时也可能超时，可结合队列环节和最长等待区分拥堵与 Worker 停止。SSCPay 读取队列失败时仍将任务读数标为不可用，同时对该队列创建严重告警。消费探针超时也由 SSCPay 投递，配置 Ping URL 后仍保留这条路径。若对应检查同时启用了 Healthchecks Telegram，群内可能收到两个来源的消息，可按发送者区分。

手动 AI 分析的数据库变更由 `deploy.sh` 原有迁移步骤执行。超级管理员在「系统配置 → 监控与通知」填写 OpenAI API Key 与支持结构化输出的模型 ID，默认模型为 `gpt-6.1-terra`。Key 保存后不可回显，留空保留已保存的值，清除密钥可停用。服务器需要能通过 HTTPS 访问 `api.openai.com`。到一条未恢复的测试告警点击「AI 分析」，核对结果引用的证据和快照时间。当前只在管理员主动点击时请求 API。
