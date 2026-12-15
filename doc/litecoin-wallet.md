# 商户用 Electrum-LTC 接入莱特币收款与归集

**商户自己保管钱包，无需购买硬件。** 订单地址都来自专用收款钱包。收款时支付系统只用公钥生成地址，归集时商户用原钱包签名，把选定的款项转到独立保管钱包。每个资金归属建议用独立的钱包，测试和正式环境分开。

以下为测试网演练及当地法规允许的业务提供技术说明。涉及中国大陆客户时，建议提供合规法币支付渠道。请先核对[中国人民银行等八部门银发〔2026〕42 号通知](https://www.csrc.gov.cn/csrc/c100028/c7614318/content.shtml)及自身业务适用的监管要求。

**本系统的 LTC 订单地址只支持 Legacy（P2PKH）。** 主网接收地址以 `L` 开头，测试网以 `m` 或 `n` 开头。`ltc1…`、`M…`、`tltc1…` 和 MWEB 均不适用于这里的收款配置。参见[系统派生实现](../app/Services/CryptoAddressDerivationService.php)和 [Litecoin 地址说明](https://docs.tatum.io/reference/rpc-litecoin)。

## 1. 创建收款钱包

### Electrum-LTC 桌面版

先从 [Litecoin 基金会官方发布页](https://github.com/litecoin-foundation/electrum-ltc/releases)下载，核对安装包校验值及签名。下文按 **4.8.3 桌面版 Qt 界面**说明。安装包名称可能只写 Electrum，务必核对来源，避免和 Bitcoin 版混淆。

| 使用方式 | 收款和归集怎么分工 |
| --- | --- |
| 单机演练 | 专用电脑上的一个完整钱包查看来款、签名、广播。联网电脑被入侵会危及资金 |
| 双机操作 | 离线电脑持有助记词并签名。联网电脑只有观察钱包，用于查账、生成未签名交易和广播。建议先在测试网走通一遍 |

#### 1.1 启动并新建 Legacy 钱包

先完全退出已打开的 Electrum-LTC。按下表启动，双机方案先在离线电脑建完整钱包。离线电脑应保持断网，仅添加 `--offline` 参数无法隔离整台电脑。

| 环境 | 单机钱包启动参数 | 双机方案的离线签名钱包启动参数 |
| --- | --- | --- |
| 测试网 | `gui --testnet --nosegwit` | `gui --testnet --nosegwit --offline` |
| 主网 | `gui --nosegwit` | `gui --nosegwit --offline` |

- **Windows** 在快捷方式「目标」里，保留原可执行文件路径，在最后一个双引号外加空格和对应参数。如果路径没有引号，在路径末尾加空格和参数。例如 `"D:\Wallets\electrum-4.8.3.exe" gui --testnet --nosegwit`，按实际安装路径替换。
- **macOS** 在终端输入 `open -n` 和一个空格，将已核验的 Litecoin 钱包应用拖到终端，再加空格、`--args` 和对应参数。例如命令结尾为 `--args gui --testnet --nosegwit`。
- **Linux** 在已核验的可执行文件路径后加空格和对应参数。

`--nosegwit` 影响新建钱包。已有隔离见证钱包需另外新建 Legacy 钱包，保留原文件和备份。重开测试钱包仍须指定 `--testnet`。参见[启动参数](https://github.com/litecoin-foundation/electrum-ltc/blob/4.8.3/electrum/commands.py)和[新建钱包向导](https://github.com/litecoin-foundation/electrum-ltc/blob/4.8.3/electrum/gui/qt/wizard/wallet.py#L410-L471)。

1. 核对网络。进入 `File → New/Restore`，新建 `LTC-Orders-Test` 或 `LTC-Orders-Main`，选 `Standard wallet → Create a new seed`。按提示离线抄录助记词并复核，给钱包文件设置独立密码。若启用种子附加口令，另行备份。
2. 打开 `Wallet → Information`，检查 `Script type` 为 `p2pkh`。复制 `Master Public Key`。主网应为 `xpub…`，测试网为 `tpub…`。若显示 `zpub…`、`vpub…` 或 `p2wpkh`，先停下来核对启动参数和钱包类型，不能改写前缀凑数。
3. 在 `View` 勾选 `Addresses`，打开地址页，筛选 `Receiving`。右键地址选 `Details`，看 `Derivation path`。按路径分别抄下 `m/0/0`、`m/0/1`、`m/0/2` 的完整地址。列表可能经过排序，要以路径为准。`m/1/…` 是找零地址。[地址详情](https://github.com/litecoin-foundation/electrum-ltc/blob/4.8.3/electrum/gui/qt/address_dialog.py#L97-L103)
4. 用备份在可信离线环境另建一个恢复文件。选择 `Standard wallet → I already have a seed`，使用原生 Electrum 种子格式和原附加口令，核对恢复后的三个接收地址。不要覆盖原文件。再用另一套独立助记词创建保管钱包，作为归集目标。

#### 1.2 双机方案再建一个联网观察钱包

单机用户直接读第 2 节。双机用户只将上一步的原始 `Master Public Key` 传到联网电脑。在相同网络启动 Electrum-LTC，选择 `File → New/Restore → Standard wallet → Use a master key`，粘贴该主公钥，命名为 `LTC-Orders-Watch`。确认钱包显示 `watching-only`，完整钱包和观察钱包的前三个接收地址相同。观察钱包不能签名，联网机不需要助记词。

两种方案都应让联网钱包完成同步，并检查 `Preferences → Units → Base unit` 为 `LTC`，防止把 `mLTC` 当成 `LTC`。若无可用测试网络节点，先解决同步问题，不用真币代测。[钱包信息](https://github.com/litecoin-foundation/electrum-ltc/blob/4.8.3/electrum/gui/qt/wallet_info_dialog.py) · [上游 Electrum 双机原理](https://electrum.readthedocs.io/en/latest/coldstorage.html)

### 已有 Trezor 时的可选方案

1. 安装[官方 Trezor Suite](https://trezor.io/trezor-suite)，连接支持 Litecoin 的多币种设备。新设备按提示创建钱包、设置 PIN、离线备份并执行备份校验。已有设备直接添加专用账户，无需重置。若使用附加口令，恢复时还需要同一口令。[备份与恢复](https://trezor.io/guides/backups-recovery/general-standards/how-to-use-a-wallet-backup)
2. 启用 Litecoin，添加 **Legacy / P2PKH** 账户。以第一个 Legacy 账户为例，在 `Details` 核对账户路径 `m/44'/2'/0'`，复制账户扩展公钥（可能为 `Ltub…` 或 `xpub…`）。若没有 Legacy 选项或路径不符，先停止。[账户管理](https://trezor.io/guides/trezor-suite/manage-accounts-in-trezor-suite) · [Litecoin 账户路径](https://docs.trezor.io/trezor-suite/packages/desktop-app/skills/trezor-mcp/references/tools-reference.html)
3. 在全新未使用的账户打开 `Receive`，依次显示前三个接收地址，逐个在设备屏幕核对。路径末尾分别是 `/0/0`、`/0/1`、`/0/2`。若已用过该账户，当前显示的“新地址”可能已经跳过索引 0，请另选专用账户。[显示多个接收地址](https://trezor.io/guides/trezor-suite/use-new-address-for-each-transaction)

**助记词、私钥、钱包文件、密码都留在持有人手中。** 不要发给客服、聊天工具或服务器，也不要输入在线公钥转换网站。扩展公钥虽不能单独花币，但能关联整批地址和收款记录，应限制访问。[扩展公钥的隐私影响](https://trezor.io/learn/supported-assets/bitcoin/what-is-a-public-key-xpub)

## 2. 取得后台的三个钱包字段

**有两个看起来很像的公钥。** Electrum-LTC 用主公钥先派生 `/0` 接收分支，再从分支派生每个地址。系统只做最后一步。把主公钥直接填到后台，会错一层。[钱包派生实现](https://github.com/litecoin-foundation/electrum-ltc/blob/4.8.3/electrum/keystore.py#L635-L650) · [系统地址分配](../app/Services/CryptoAddressAllocationService.php)

| 用途 | 本文新建的 Electrum 原生 Legacy 钱包 | Trezor 第一个主网 Legacy 账户 |
| --- | --- | --- |
| 建观察钱包、作为转换输入 | 原始主公钥 `m` | 账户公钥 `m/44'/2'/0'` |
| 后台 `extended_public_key` | 接收分支 `m/0` | `m/44'/2'/0'/0` |
| 后台 `recovery_address_0` | `m/0/0` 的地址 | `m/44'/2'/0'/0/0` 的地址 |
| 后台 `recovery_address_1` | `m/0/1` 的地址 | `m/44'/2'/0'/0/1` 的地址 |
| 仅供首单核对 | `m/0/2` 的地址 | `m/44'/2'/0'/0/2` 的地址 |

按[文末操作](#附录-离线核对接收分支)运行 [ltc_receive.py](ltc_receive.py)。输入钱包原始扩展公钥，再依次输入从钱包独立抄下的三个地址。脚本匹配成功才显示后台所需的三项。`m/0` 是路径，后台填写脚本输出的完整 `xpub…` 或 `tpub…` 字符串。不要把它再当成观察钱包的主公钥，否则观察钱包会多派生一层。

**索引 0、1 只供核对，不给顾客付款。** 实际分配地址时系统会再次核对这两项。仅保存表单不能证明钱包可恢复或能转出。

## 3. 填写支付方式与支付组

有「管理支付方式」权限的商户进入 **支付配置 → 支付方式 → 创建**，所属商户自动锁定为自己。希望资金直接到商户自有钱包时，使用商户自有渠道，核对好公钥和地址再打开「启用」。没有权限时，由平台授权人员为该商户配置，仅提供第 2 节的三项只读资料。

平台共享渠道的收款地址来自该渠道绑定的钱包。分配给商户使用不会让商户获得钱包的签名权。归集前先确认谁掌握这条渠道的钱包。

| 表单项 | 测试网 | 主网 |
| --- | --- | --- |
| 名称、标识示例 | LTC 测试收款、`ltc_test` | LTC 莱特币、`ltc_main` |
| 支付类型、配置模板 | 区块链支付、`Crypto / Litecoin` | 同左 |
| 配置版本、资产 | `1`、`LTC` | 同左 |
| 网络 | **主动改为** `litecoin-testnet` | 模板默认 `litecoin-mainnet` |
| 只读扩展公钥 | 离线输出的接收分支 `tpub…` | 离线输出的接收分支 `xpub…` |
| 派生兼容方案 | `tatum-v3-litecoin-v1` | 同左 |
| 本地恢复校验地址（索引 0、1） | 两个测试网接收地址，按顺序各填一栏 | 两个主网 `L…` 地址，按顺序各填一栏 |
| 确认策略引用 | `litecoin-configured-v1` | 同左 |

标识须唯一。LTC 是原生资产，无须合约地址。保留模板里的 `tatum-v3` 名称，当前版本在服务端本地派生地址。Tatum 凭证只进系统配置。手续费由平台管理员核对。测试首轮可将百分比费和固定费设为 0，并检查商户是否有单独费率。主网按商户约定填写，固定费及金额限额以 USD 为单位。[模板字段](../database/seeders/CryptoPaymentTemplatesSeeder.php) · [校验规则](../app/Services/CryptoPaymentConfigurationService.php)

在 **支付配置 → 支付组** 新建同一商户的 LTC 专用组，在「设置组内支付方式」只加入刚才的渠道。确认组和渠道均启用后，用该商户的启用应用下单，选择这个组。API 下单使用它的 `group_key`，仍提交法币金额和币种，例如 `10.00 USD`。测试组应留在隔离环境，避免测试币触发真实履约。

## 4. 超级管理员核对平台配置

先按[部署说明](deployment.md#32-区块链系统配置与升级)核对目标环境已完成链上迁移、`APP_URL`、Scheduler 和默认队列。进入 **平台管理 → 系统配置 → 区块链收款**。这些参数影响其他链上渠道，切勿在业务环境用测试参数覆盖。

| 配置项 | 填写要求 |
| --- | --- |
| `crypto.api_key` | 有 LTC/USD 行情权限的 Tatum Key，测试报价也会用到。主网还需有对应 RPC、通知及地址历史权限 |
| `crypto.testnet_key` | 测试网 RPC、通知及地址历史查询 Key |
| `crypto.testnet_hmac_secret` 或 `crypto.mainnet_hmac_secret` | 用密码管理器生成 16–100 个无空白字符的随机回调密钥。建议主网、测试网各用独立的 API Key 和 HMAC。若复用同一 API Key，两边的 HMAC 必须一致 |
| `crypto.webhook_base_url` | 外部可达的 HTTPS 站点根地址，不加路径。系统自动生成 `/api/webhooks/tatum/{environment}/{monitor}` |
| `crypto.utxo_min_confirmations.litecoin-testnet` 或 `crypto.utxo_min_confirmations.litecoin-mainnet` | 测试可先用 `2` 演练。主网按平台风控确定，已有报价保留原确认门槛 |
| `crypto.genesis_hashes.litecoin-testnet` 或 `crypto.genesis_hashes.litecoin-mainnet` | 用对应 [Litecoin RPC](https://docs.tatum.io/reference/rpc-litecoin) 的 `getblockhash(0)` 核对下表。若不一致，停止并检查网络 |
| `crypto.history_max_head_age_seconds` | 链头允许的最大年龄，测试示例 `3600` 秒。另核对行情时效、报价有效期和订阅时长，订阅应覆盖报价 |

| 网络 | [Litecoin Core 创世区块哈希](https://github.com/litecoin-project/litecoin/blob/v0.21.5.8/src/chainparams.cpp#L116-L223) |
| --- | --- |
| 测试网 | `4966625a4b2851d9fdee139e56211a0d88575f59ed816ff5e6a63deb4e3e29a0` |
| 主网 | `12a765e31ffd4059bada1e25190f6e98c99d9714d334efa41a195a7e7e04bfe2` |

检查 [Tatum 支持的通知网络](https://docs.tatum.io/reference/getsupportedalertchains)和账号实际权限。系统会自动把通知链名映射为 `litecoin-core-testnet` 或 `litecoin-core-mainnet`，支付模板仍填上表的 `litecoin-testnet` 或 `litecoin-mainnet`。还要能查历史交易及其输入来源，单有 RPC 访问权限不足以验证完整流程。

在隔离环境依次启用 `crypto.subscriptions_enabled`、`crypto.verification_enabled`、`crypto.history_enabled`、`crypto.settlement_enabled`，最后打开 `crypto.checkout_enabled`。[五个开关](../app/Support/CryptoCheckoutGuard.php)共同控制新单。生产环境先确认其他渠道和现有订单的影响范围。

## 5. 用两笔订单验收

先把同一 Litecoin 测试网的测试币准备在发送钱包里，留足矿工费。不要让发放数量不可控的测试币水龙头直接给订单地址打款。

1. 创建一笔小额订单，打开付款链接后等待地址、LTC 数量和到期时间显示。全新、未消耗过索引的分支首次分配索引 2。核对钱包里的完整地址，**不一致就停，不转账**。已有分支按该报价的实际索引核对，失败预留和重新报价也可能占号。
2. 从独立发送钱包按页面金额精确支付，矿工费另付，留出入块时间。记录订单号、地址、数量和交易 ID。以系统核实的入块时间判断是否按时，广播成功不代表已入块。
3. 等足确认数，核对钱包实收、Tatum 回调验签、订单状态以及 **虚拟币资金 → 加密资产流水**。钱包收到链上实收总额，平台记入扣服务费后的 LTC 净额。仅靠补查到账时，仍需单独排查回调。
4. 再建一单，确认地址不同、每单只入账一次。做完下一节的小额试归集，再考虑用独立的正式钱包小额验收主网。

## 6. 用 Electrum-LTC 归集订单款

同一收款分支下的订单地址都由原收款钱包管理。归集是从这个钱包发起一笔普通的 Litecoin 链上转账，可同时花费多笔已确认来款。矿工费从本批 LTC 支付，无需给每个地址补手续费。**不要用 `Wallet → Private keys → Sweep`，也不要导出各地址的私钥。**

### 6.1 选择本批来款

1. **取目标地址。** 在独立保管钱包的 `Receive` 页取得同一网络的普通透明地址，通过另一个可信渠道核对完整地址。不要使用订单地址或校验地址。新目标先做一笔小额试转，等保管钱包确认到账后再扩大批次。
2. **对账。** 打开已同步的收款钱包，双机用户打开联网观察钱包。在 `History` 查看确认情况，在 `View` 勾选 `Coins`。每行代表一笔未花费输出（UTXO）。按订单收款地址、实收数量和 `txid:vout`（交易 ID 和输出序号）核对。右键单行，在复制菜单选 `Long Output point` 可获取完整编号。排除未确认、待审核、冻结、存在争议或已用于其他待广播交易的款项。
3. **选币。** 如果底部已有 `Coin control active`，先点旁边的 `Reset` 清掉上次选择。用 Ctrl 多选（macOS 通常用 Command），右键选 `Add to coin control`。核对底部的输出数和总金额。**高亮行还没完成选币。没有看到 `Coin control active` 时，不要点 `Max`。** 此时钱包可能使用其他可用资金。[选币菜单](https://github.com/litecoin-foundation/electrum-ltc/blob/4.8.3/electrum/gui/qt/utxo_list.py#L299-L345) · [输入选择规则](https://github.com/litecoin-foundation/electrum-ltc/blob/4.8.3/electrum/gui/qt/main_window.py#L1426-L1438)
4. **预览。** 到 `Send`，在 `Pay to` 填保管钱包地址。首次试转可输入小额，整批转完才选 `Max`。点 `Pay…`，检查费用后选 `Preview`。逐笔核对输入属于本批，核对输出只有目标地址和必要的自有找零。若出现陌生输出、金额或单位有误、手续费过高，取消操作。[发送页](https://github.com/litecoin-foundation/electrum-ltc/blob/4.8.3/electrum/gui/qt/send_tab.py#L236-L355)

例如选择两笔 `0.40 LTC` 和 `0.80 LTC`，全额归集到一个地址且没有找零。假设预览中的矿工费为 `0.00010000 LTC`，则预期到账 `1.19990000 LTC`。固定金额转出时还应核对 **输入合计 = 转出金额 + 自有找零 + 矿工费**。费用以本次预览为准。

### 6.2 签名和广播

**单机钱包**在交易预览里点 `Sign`，只在本机钱包解锁。签名完成后最后核对目标、数量和手续费，点 `Broadcast`。若钱包显示 `watching-only`，请按下面的双机流程操作。

**双机钱包**按以下顺序操作。请使用专用、可信的传输介质。只传递交易文件，勿复制助记词、私钥或完整钱包文件。

| 在哪里 | 怎么做 |
| --- | --- |
| 联网观察钱包 | 交易预览里点 `Share → Save to file`，导出未签名的 `.psbt`。发送页上的 `Save` 用于保存付款请求 |
| 离线签名钱包 | 打开原收款钱包，在 `Tools → Load transaction → From file` 载入 `.psbt`。从可信来源独立核对目标地址、金额、手续费及所有找零。无法核实输入或有异常签名警告时停止 |
| 离线签名钱包 | 确认无误再点 `Sign`。签名完整后用 `Share → Save to file` 另存已签名的 `.txn`。仍显示未签完时不要广播 |
| 联网观察钱包 | 用 `Tools → Load transaction → From file` 载入签好的 `.txn`，核对交易 ID、收款人、金额和手续费，点 `Broadcast` |

菜单和文件格式见 [Electrum-LTC 交易窗口](https://github.com/litecoin-foundation/electrum-ltc/blob/4.8.3/electrum/gui/qt/transaction_dialog.py#L518-L555)、[导出逻辑](https://github.com/litecoin-foundation/electrum-ltc/blob/4.8.3/electrum/gui/qt/transaction_dialog.py#L745-L779)。已签交易文件可被广播，勿上传或交给客服。

### 6.3 到账与核销

- 保存本批商户、网络、订单号、输入清单、目标地址、数量、手续费、找零和归集交易 ID。到保管钱包核对确认数、净到账数量，再回原钱包检查这些输出已经花费。广播超时先查询原交易 ID，勿重复创建转账。
- 按商户和资金归属分批，定期或达到内部金额阈值后再归集。合并多个输入会公开关联对应地址。若小额来款的手续费过高，可以先跳过。
- **内部归集不扣平台账面余额，不点「加密资产取款」。** 钱包实际持有链上实收，平台流水为扣服务费后的净额，矿工费另记。只有实际履行商户取款时，才另走审批、在系统外用钱包转账并凭证核销。

### 6.4 订单显示已到账，钱包却看不到

先核对网络、原钱包、附加口令、原始主公钥和订单地址。新订单分配过的索引不会因未付款或过期而回收。Electrum-LTC 4.8.3 默认向前扫描连续 20 个未用接收地址。如果前面大量订单没有付款，后面的来款可能落在扫描范围外。此时不要要求顾客再付一次。

1. 先由有权管理员按商户、渠道及公钥来源核对 `crypto_address_allocations.derivation_index`，含旧报价。记录每个历史收款分支的最高已分配索引。假设已分配到 80，恢复时要覆盖 0 到 80 共 81 个地址。
2. 以当前范围不足、最高索引为 80 为例，先在**测试钱包或只读观察钱包**演练。备份并记录原设置。在 `View → Console` 中先看 `wallet.gap_limit`。若原值较小，理解恢复影响后可用内置命令 `changegaplimit(100, iknowwhatimdoing=True)` 把连续空地址的扫描范围调到 100。该数字是例子，不要缩小原值或盲目设成很大的数字。控制台可以执行任意代码，不要粘贴他人发来的脚本或输入助记词。[内置命令与风险提示](https://github.com/litecoin-foundation/electrum-ltc/blob/4.8.3/electrum/commands.py#L1363-L1380)
3. 看到 `true` 后重开钱包，等联网钱包同步完成，在 `Addresses` 核对 `m/0/80` 与后台地址，再按交易 ID 查找来款。完整钱包和离线签名钱包也须能识别相关输入与找零。若无法核实，停止签名。钱包恢复后须重新检查扫描范围，备份资料应同时保留最高索引和扫描设置。[地址同步实现](https://github.com/litecoin-foundation/electrum-ltc/blob/4.8.3/electrum/wallet.py#L4199-L4203) · [扫描逻辑](https://github.com/litecoin-foundation/electrum-ltc/blob/4.8.3/electrum/wallet.py#L4322-L4359)

营业前在测试网跳过一段未使用的地址，演练一次恢复与转出。若订单量超出钱包可同步范围，暂停扩大收款规模，先验证能持续找回和签出高索引地址的款项。

## 附录 离线核对接收分支

下载本教程配套的 [ltc_receive.py](ltc_receive.py)，在可信电脑上核对脚本内容，放到一个空目录。脚本仅使用公钥和地址，不连接网络、不生成钱包、不签名。无须在支付服务器或持有私钥的离线签名机上安装。准备好 Python 3，在该目录联网安装 [embit 0.8.0](https://pypi.org/project/embit/0.8.0/)。

**macOS / Linux**

```sh
python3 -m venv .venv
.venv/bin/python -m pip install --upgrade pip
.venv/bin/python -m pip install "embit==0.8.0"
```

**Windows PowerShell**

```powershell
py -3 -m venv .venv
.\.venv\Scripts\python.exe -m pip install --upgrade pip
.\.venv\Scripts\python.exe -m pip install "embit==0.8.0"
```

安装完断网，macOS / Linux 执行 `.venv/bin/python ltc_receive.py`，Windows 执行 `.\.venv\Scripts\python.exe .\ltc_receive.py`。按提示输入原始扩展公钥（字符隐藏），接着依次输入从钱包抄下的 `/0/0`、`/0/1`、`/0/2` 地址。工具识别 Electrum 原生 Legacy 主公钥和 BIP44 账户公钥，也会校验 [Litecoin 公钥版本](https://github.com/trezor/trezor-firmware/blob/main/common/defs/bitcoin/litecoin.json)。

出现不匹配立即停下，检查脚本类型、网络、钱包和地址路径。切勿用工具计算的地址替换钱包独立显示的地址来绕过核对。操作完成后清空剪贴板和终端记录，按敏感资料保管扩展公钥。

本指南按桌面版源码及本系统实现核对。公钥派生可用公开测试向量验证，实际设备同步、签名、广播及 Tatum 回调仍需在目标环境验收。
