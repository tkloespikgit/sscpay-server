# 系统架构

核对日期：2026-11-12。本文按当前仓库实现整理；基线与旧资料差异见 [开发记录](development-log.md)。入口约定见 [AGENTS.md](../AGENTS.md)，数据语义见 [database.md](database.md)。

## 1. 系统职责与技术栈

[SSCPay Wallet](sscpay-wallet-development-plan.md) 是独立的 Electron 桌面工程，当前[源码版本](../wallet/package.json)为 1.2.0，工作区未提交、未发布。[主进程](../wallet/src/main.ts)限制本地资源和文件选择，[会话](../wallet/src/core/session.ts)负责助记词核对、加密备份、锁定和公开配置导出。钱包离线派生五个分支，平台部署不安装桌面依赖。见 [D-102](decisions.md#d-102-钱包首版离线恢复与地址核对)。

**钱包操作界面（1.1.1 工作区）**　[工作区](../wallet/src/workspace.ts)统一使用左侧导航和固定内容区。总览和币种页分别提供「扫描收款地址」与「手动归集」。配对管理仅在「钱包设置 → 地址与配对」。节点设置与归集地址只在币种名称和网络下方展示，只有 USDT-ERC20 和 USDT-TRC20 提供手续费账户。[本机设置](../wallet/src/core/profile.ts)独立保存显示名、目标地址和告警阈值，地址只作预填。

[统计](../wallet/src/core/dashboard.ts)从本机扫描、已配对地址和已核验的交易记录计算，币种页可查看最近三笔归集的时间、金额与地址索引。[统计口径](database.md#桌面钱包待归集与运行报告)与平台账务分开。打开总览默认只读本机快照。主动刷新或按用户选定的周期查链时只使用已保存的连接。

[应用偏好](../wallet/src/preferences.ts)中的「允许远程显示」默认关闭。[界面](../wallet/src/renderer.ts)在创建钱包、导入或查看助记词前仍要求主进程开启窗口保护，清除敏感页面后恢复原偏好。保护效果受操作系统和采集工具限制。

**钱包网络隔离（1.1.0 起）**　[打包脚本](../wallet/scripts/release.mjs)为候选包、测试包保留测试网预设，为正式包保留主网预设。[会话](../wallet/src/core/session.ts)核对创建、导入与恢复的网络。[网络连接](../wallet/src/core/sync.ts)按钱包和网络保存，[请求入口](../wallet/src/core/balances.ts)拦截错配节点，实际查询另行核实网络身份。[节点凭证](../wallet/src/core/node-credentials.ts)将客户自备的 Tatum API Key 限定在本机钱包和网络。详见 [D-137](decisions.md#d-137-按安装包隔离钱包网络) 与 [D-139](decisions.md#d-139-钱包使用客户自有的-tatum-api-key)。

**BTC 和 LTC 节点（1.1.2 工作区）**　BTC Testnet3、LTC 测试网和两条链的主网均可选 [Esplora 兼容节点或 Tatum](../wallet/src/core/network-presets.ts)。保存 Tatum 前，[连接测试](../wallet/src/core/probe-connection.ts)核对 Core RPC 与 V4 Data API 的创世块及数据接口鉴权。[地址索引](../wallet/src/core/tatum-index.ts)查余额、待确认收支和未花费输出。[归集适配器](../wallet/src/core/utxo-node.ts)通过 [Core RPC](../wallet/src/core/tatum-rpc.ts)取交易原文、区块和未花费状态，在本机验证[交易包含证明](../wallet/src/core/tatum-proof.ts)。估费和广播走同一网络的 RPC，签名仍在本机。见 [D-143](decisions.md#d-143-btc-和-ltc-支持-tatum-节点)。

**钱包独立归集**　从 0.10.0 开始，[本机范围](../wallet/src/core/local-source.ts)和[节点扫描](../wallet/src/core/local-scan.ts)独立于配对与订单。钱包按指定网络及索引范围派生地址，签名前另行核对实际转入、区块及可用余额。主网手动操作仍须在本机明确授权。以下平台授权与暂停规则只作用于配对来源。后台要为支付方式分配订单地址仍需登记公开配置。详见 [D-130](decisions.md#d-130-独立钱包与订单归集记录)。

**同一地址多次归集**　0.10.1 起，[归集记录](../wallet/src/core/sweep-journal.ts)按输入和到账事件区分每轮来款。[地址缓存](../wallet/src/core/sync-store.ts)筛选本轮新款。配对时[凭证核查](../wallet/src/core/sync.ts)先核对平台的累计证据，再匹配本次使用的事件。原转出未确认或发生冲突时，暂停该地址的新任务。详见 [D-131](decisions.md#d-131-同一地址的补款归集)。

[钱包站点](../app/Support/CryptoMainnetRollout.php)由 `WALLET_BASE_URL` 指定，未配置时沿用 `APP_URL`。[设备授权服务](../app/Services/CryptoWalletAccessService.php)用同一站点签发配对码、导出离线清单和绑定设备。[钱包接口](../routes/wallet.php)按设备签名核对请求站点。收款与手填 BTC xpub 授权继续以 `APP_URL` 为准。见 [D-129](decisions.md#d-129-钱包独立站点)。

**Windows 钱包站点连接（1.1.3 工作区）**　[主进程](../wallet/src/main.ts)按钱包站点解析[系统代理](../wallet/src/core/site-proxy.ts)。配对、查账、归集核查与回传、内置更新共用[独立 HTTPS 请求](../wallet/src/core/sync-protocol.ts)。链节点查询和广播保留原连接方式。见 [D-145](decisions.md#d-145-windows-钱包站点使用系统代理)。

**主网边界（当前工作区）**　五资产共用 [CryptoNetworkPolicy](../app/Support/CryptoNetworkPolicy.php)，覆盖新单候选、组合拆分、指定渠道、锁定后的财务快照、初始收银台、新地址和新报价。先按 `forMerchant` 保留自有与共享渠道，再核对网络、原保管方、钱包绑定和历史公钥冲突。关闭新收款不撤销历史核验和入账。测试网新单仅允许 local、testing、staging。以下第 1～8 阶段记录保留历史范围。

**虚拟币渠道与商户钱包（0.11.0 起）**　[支付方式](../app/Filament/Resources/PaymentMethodResource/Pages/ListPaymentMethods.php)默认法币，虚拟币使用[单独的列和筛选](../app/Filament/Support/CryptoPaymentMethodTable.php)。按原绑定识别保管方，平台代导入不改变商户归属。商户自有渠道受主网收款和商户资产开关控制。未绑定的手填 BTC 另由[超级管理员按商户和渠道授权](../app/Services/BitcoinXpubAuthorizationService.php)，仅用于收款。见 [D-132](decisions.md#d-132-钱包后台授权和商户长期配对)。

商户自有渠道只有本商户获授权的操作人可签发主网归集码。每次核查设备、账号、商户、来源和链权限，撤销或换角色后不能沿用旧权限。服务端仍区分已配对设备的手动和自动权限，商户主网配对归集要求三平台签名正式包至少为 0.11.0。独立归集及[原订单入账](../app/Services/CryptoSettlementService.php)不以配对状态为依据。

**平台钱包（2026-12-22，工作区未提交）**　所有已绑定的系统级 SSCPay Wallet 主网渠道统一按[后台分配收款](../doc/deployment.md#平台钱包后台分配收款)。仅收款无需部署名单、逐商户验收或钱包安装包。原有分配在部署后直接生效，上线前须核对已启用渠道的商户名单。平台人员可按商户查看[收款与归集状态](../app/Filament/Support/WalletCheckoutStatus.php)。[预检](../app/Console/Commands/WalletPreflight.php)分开检查收款与归集，两类归集都核对[正式发行和当前绑定](../app/Support/CryptoMainnetRollout.php)及后台开关。见 [D-121](decisions.md#d-121-平台钱包按后台分配收款)。

**平台主网归集与换机**　[授权服务](../app/Services/CryptoWalletAccessService.php)核对支付方式原归属人、导入绑定、权限和动态码。归属人确认覆盖当前及未来分配，可额外允许自动归集。超级管理员能停签或撤销他人授权，不能代为开启。[设备服务](../app/Services/CryptoWalletDeviceService.php)逐次验证授权模式和设备凭证。[渠道同步](../app/Services/CryptoWalletChannelService.php)只纳入当前有效分配，名单变化后重取快照。单项核查锁定原分配，再按订单商户核对入账凭证。渠道共享试转、目标和自动额度。BTC 和 LTC 不混合不同商户的输入。见 [D-123](decisions.md#d-123-平台归集后台授权与钱包换机)。

平台、代理和商户的主网归集设备一次配对永久有效。[设备服务](../app/Services/CryptoWalletDeviceService.php)只允许已兑换的渠道授权没有到期时间。紧急暂停保留配对并阻止归集核查，原授权人验证动态码后恢复同一设备。撤销和换机会立即使旧设备失效。详见 [D-124](decisions.md#d-124-平台归集设备永久配对和本机持续运行)。

**桌面签名边界（1.1.1 工作区）**　[归集模式](../wallet/src/core/collection-mode.ts)固定关闭自动归集。[主进程](../wallet/src/main.ts)不启动自动调度器，[签名进程](../wallet/src/sign-process.cts)也拒绝自动授权和策略签名。升级保留旧记录和无人值守授权密文，登录和解锁均不恢复旧授权。服务端给旧版客户端保留的权限不会解除此限制。界面锁定后，手动操作须用备份密码解锁，主网需重新授权。已获准的 Sepolia 直接代付后委托撤销仍可继续，紧急停止签名会中止该任务。见 [D-142](decisions.md#d-142-钱包暂停自动归集与远程显示)。

**历史行为（截至 1.1.0）**　桌面正式版自 0.9.5 起支持无人值守。当时的[自动策略](../wallet/src/core/auto-policy.ts)默认限时，独立主网钱包可选持续运行，主网长期配对并明确授权自动归集的设备可使用持续运行和无人值守。界面锁定仅清除手动权限，已授权的归集与 Sepolia 委托撤销继续。限时与持续运行的授权均在系统锁屏、休眠、退出时清除。无人值守须在签名专机上明确同意，由[本机密钥库](../wallet/src/core/unattended.ts)封存指定收款分支和必要手续费账户的受限授权。系统锁屏时保留无人值守任务，原用户再次登录或设备唤醒后由[调度器](../wallet/src/core/auto-runner.ts)复核，手动钱包保持锁定。暂停归集清除相应的自动恢复授权，紧急停签同时停止委托撤销。见 [D-138](decisions.md#d-138-钱包界面锁定与后台签名授权分离) 和 [D-125](decisions.md#d-125-平台钱包无人值守自动归集)。

换机由归属人按支付方式作废全部有效设备并重新配对。[离线迁移](../wallet/src/core/migration.ts)只传递原加密备份和[经核对的本机记录](../wallet/src/core/migration-records.ts)，新机重新封存记录，保留在途交易和预算。旧签名不能充当本机试转。设备密钥、令牌、无人值守授权和会话权限不迁移，后台不能设置总钱包。

未绑定钱包的 [BTC 主网手填 xpub 渠道](../app/Support/BitcoinXpubCheckout.php)可按站点、订单商户和原支付方式[单独授权收款](../doc/deployment.md#3213-手填-btc-xpub-仅收款)。预检核对两个恢复地址，订单继续使用原有地址分配、报价和核验链路。此授权不依赖桌面安装包，不创建钱包绑定，也不授予归集权限。已有钱包绑定的渠道不能使用手填授权。

[归集凭证](../app/Services/CryptoWalletSweepCheckService.php)在手动和自动请求中分别核验作用域、签名、设备、急停、冻结区块和已确认转入证据。服务端只能拒绝或返回证据。桌面[本次解锁授权](../wallet/src/core/mainnet.ts)在本地核实原始来源和权限。旧版另有[自动归集策略](../wallet/src/core/auto-policy.ts)。撤权后仍可在已解锁的界面查原交易。费账户派生、总钱包、交易和预算均留本机。部署、验收、连续检查和回退见[运行手册](../doc/deployment.md#3212-钱包主网准入与停签)与 [D-115](decisions.md#d-115-逐资产主网准入与原保管方隔离)。

后台[支付方式列表](../app/Filament/Resources/PaymentMethodResource/Pages/ListPaymentMethods.php)的[导入操作](../app/Filament/Support/ImportWalletAction.php)只接收[浏览器预检](../resources/js/wallet-package.js)通过的公开 JSON。[配置包校验](../app/Services/CryptoWalletPackageService.php)匹配启用模板、重算指纹与地址。[导入服务](../app/Services/CryptoWalletImportService.php)提交时重验权限、归属、配置和动态验证码，事务内创建停用渠道、记录版本化来源及审计。导入不创建订单、预留地址或访问外部节点。商户协议及单笔下单流程不变。见 [D-103](decisions.md#d-103-钱包公开配置与渠道绑定)。

第三阶段的[桌面同步](../wallet/src/core/sync.ts)支持在线配对和导入离线地址清单。[协议校验](../wallet/src/core/sync-protocol.ts)核对用户输入的 HTTPS 站点、来源指纹、网络、合约和派生路径，按本地公钥与索引重算地址。[本地 SQLite](../wallet/src/core/sync-store.ts)分开保存在线和离线记录，设备认证私钥与令牌经操作系统安全存储加密后才落盘。地址、订单状态与余额观察值仍需保护。用户可通过[本地指定节点](../wallet/src/core/balances.ts)独立核对交易位置、金额和余额。设备签名仅用于请求认证，这一阶段不签署或广播链上交易。

第四阶段仅开放已在线配对的 **BTC Testnet3 原生 P2WPKH 和 LTC 测试网透明 P2PKH 手动归集**。每批固定一个站点、钱包保管方、渠道、订单商户及接收分支。同一代理给甲乙两家商户分配一个渠道时，应分别预览和签名。系统渠道的保管方是原绑定的代理或超管账号。商户自有渠道由商户保管，代导入、渠道分配和紧急撤权都不转移保管权。

1. [手动归集](../wallet/src/core/manual-sweeps.ts)从单个授权范围选择最多 5 个地址、20 个输入。预览、签名前和已签交易落盘前均向后台逐项核对授权与证据。离线清单只供对账。发现同一钱包关联多个在线保管方时停止签名。
2. [节点适配器](../wallet/src/core/utxo-node.ts)连接操作者指定的 Esplora 兼容索引器，固定创世块，核实规范区块、交易包含证明、前序交易原文及每个未花费输出。预览、签名前与签后重复核对输入、区块哈希、高度和金额。每笔来款取本地 3 个确认、原报价与当前策略中最高的确认要求。按节点的 6 区块费率向上取整，预览有效 3 分钟，输入或报价变化须重新核对。
3. 主进程显示原生确认框，要求核对完整目标并重新验证备份。一次性的[独立签名进程](../wallet/src/sign-process.cts)解密备份并[重算钱包、分支与归属范围](../wallet/src/core/sign-request.ts)。[签名器](../wallet/src/core/utxo-sign.ts)在本地构造 PSBT，只接受全额转至一个目标且无找零的交易。矿工费从输入扣除，受单批上限、实际虚拟字节费率上限及输入总额 5% 限制。粉尘或不足以覆盖新增手续费的输入会使整批停止。
4. 主进程再次验签，先将已签交易和占用写入[本地归集记录](database.md#钱包手动归集记录)，再向节点广播。广播成功只表示节点已接收。用户主动查询原交易，核对全部输入的花费交易、目标实收、费用、交易原文及区块，达到 3 个确认才记为已确认。超时后仅在节点明确查无原交易且所有输入未花费时，才能重新授权、核验并手动重播同一份签名数据。冲突或重组须人工复核。

第五阶段新增 [Sepolia 手动归集](sscpay-wallet-development-plan.md#第五阶段试用)，限 ETH 普通转入与已登记 USDT 测试合约。接收分支不变。[手续费地址](../wallet/src/core/hd.ts)从独立硬化账户派生，仅供同一保管方支付手续费，平台不接收该扩展公钥。

1. [本地流程](../wallet/src/core/evm-sweeps.ts)每次选择一个已配对渠道内的一个订单地址。平台与[独立节点](../wallet/src/core/evm-node.ts)均须核准来款位置和区块。复核合约、最终状态、待处理余额和交易序号，排除有合约代码的接收方及未核准的资金变动。未登记合约时不能排查任意代币。
2. 原生 ETH 先留足最高 Gas 费。USDT 采用补费模式时先模拟合约，缺 ETH 时由手续费账户补足差额。确认后在原报价、地址余额与剩余预算内重算可用费率。默认只补一次，单独授权后才可在首次确认满一小时后追加一次差额。回收限于能核实的本次补款余量，先前费用计入总预算。使用 [EIP-1559](https://eips.ethereum.org/EIPS/eip-1559) 交易，[签名器](../wallet/src/core/evm-sign.ts)从本地备份重新派生，只签指定网络、资产、金额、费用和目标。手动操作每步均需独立确认。
3. Sepolia 测试配置下，USDT 默认使用 [EIP-7702](https://eips.ethereum.org/EIPS/eip-7702) 专户直接代付。[节点](../wallet/src/core/evm-node.ts)比对受限合约的固定代码哈希，检查各地址角色、余额、两个交易序号及最终性。订单地址只能无代码或已委托给同一实现。只模拟代币转账，按估算加 20% 再预留 100,000 Gas，最高 300,000 Gas。估费时不发送签名。
4. [隔离签名](../wallet/src/core/evm-sponsor.ts)在订单密钥签署委托后，另签固定专户、代币、目标、金额、序号和截止时间的 EIP-712 指令。专户签署一笔发往订单地址的零 ETH 类型 4 交易。[受限合约](../wallet/src/core/RestrictedSweep.sol)拒绝重放、余额不符和未足额到账。指令到期本身不会清除委托。自动授权包含受限合约地址，试转须匹配。详见 [D-135](decisions.md#d-135-资源专户简化与-sepolia-直接代付)。
5. [本地记录](database.md#钱包手动归集记录)锁定原订单地址和发送地址的 nonce。主进程复验签名，加密落盘后提交节点。查链核对区块、执行结果、实际 Gas 与转账日志。执行失败计费，冲突锁定，重播只能使用原签名。不能通过移除授权、切换商户或重启重置占用。详见 [D-107](decisions.md#d-107-sepolia-归集分步授权与补费隔离)。
6. [自动撤销](../wallet/src/core/evm-revocations.ts)在手动或自动代付落盘时开始跟踪。订单密钥只预签下一序号的零地址授权。原交易最终确认后才可使用，执行回滚时也核实残留。相同钱包、来源、订单商户与分配、目标、专户、代币、实现和节点的地址累计 10 个，或最早一个等待 10 分钟，专户才签署清除交易。专户向自己发零值空调用，按地址查链验收。未清除时阻止同址再次归集，清除后可处理新增凭证。详见 [D-136](decisions.md#d-136-归集后批量撤销-sepolia-代码委托)。

第六阶段增加 [Shasta USDT-TRC20 手动归集](sscpay-wallet-development-plan.md#第六阶段试用)。收款账户和手续费账户使用不同硬化分支，配置包、服务器和渲染进程均不获得签名密钥。

1. [归集流程](../wallet/src/core/tron-sweeps.ts)固定站点、保管方、实际订单商户、原渠道、来款证明、总钱包和预算。逐步重查前序固化回执和当前授权。后台同时核对总钱包及手续费账户的地址摘要，已签名后发往节点前再次核对。
2. [节点适配](../wallet/src/core/tron-node.ts)核实网络、收款事件、账户状态、代币余额、委托和资源费率。[本地策略](../wallet/src/core/tron-policy.ts)使用专户原生激活，分别计算能量和带宽委托，预留撤回费用。新建策略不向订单地址补 TRX。节点明确拒绝模拟未激活地址时，可按估算检查激活条件，激活后必须按实际模拟值复核。资源不足时等待，转出固化后逐笔收回本轮委托。手动操作每步独立确认，各步共同占用原费用预算。
3. [签名进程](../wallet/src/core/tron-sign.ts)独立重算交易并验证派生地址，主进程验签并[加密归档](../wallet/src/core/tron-journal.ts)后广播。未决交易占用发送账户。只有查明过期且未执行才可重新预览。依据见 [D-108](decisions.md#d-108-shasta-归集按保管方核算资源和补款)。

主网和测试网 TRON 共用[专户管理流程](../wallet/src/core/tron-stake.ts)，沿用各自网络的手续费分支。[资源查询](../wallet/src/core/tron-stake-node.ts)核对最新和固化状态。质押、解除及提取到期款只能手动签署，主网须单独授权。[专户记录](../wallet/src/core/tron-stake-journal.ts)与归集共用发送账户互斥检查。旧版主网自动授权不包含质押操作。[界面](../wallet/src/renderer.ts)汇总余额和[可归集笔数估算](../wallet/src/core/tron-capacity.ts)，估算结果只供查看。见[操作说明](../doc/blockchain-local-sweep-guide.md#代币手续费与资源专户)。

**历史实现（1.1.1 暂停运行）**　第七阶段为以上五种资产增加[限时自动归集](sscpay-wallet-development-plan.md#第七阶段试用)，仅在桌面测试钱包中手动开启。服务器继续只提供收款凭证。

1. [本机策略](../wallet/src/core/auto-policy.ts)把完整授权范围、独立总钱包、可信节点、限额和时效绑定到一个版本。自动核查在设备签名请求中使用 `automatic=1`，后台额外要求原始准确普通入账、有效期内入块、无人工处置或未清异常。禁止把其他订单商户、其他保管方、其他目标或先前的自动转出当作手动验收。
2. [主进程](../wallet/src/main.ts)按当前会话串行唤醒[调度器](../wallet/src/core/auto-runner.ts)。启用须试运行、重新输入目标、密码及原附加口令，并通过系统弹窗。一次性[授权及签名进程](../wallet/src/core/auto-grant.ts)只封装获准的测试分支和必要的手续费子密钥。最小化或闲置后清除手动会话，仅保留已批准的限时执行。手动锁定、系统锁屏、休眠、关窗和退出都会清除授权。
3. [五资产执行器](../wallet/src/core/auto-engine.ts)复用手动流程的构造、验签、加密归档和节点核对。先查原记录再处理新款，每步检查授权及[本机预算](../wallet/src/core/auto-journal.ts)。自动模式不做重签、替换或冲突解锁。恢复时单独核对手动接管的后继交易。见 [D-109](decisions.md#d-109-限时自动归集由钱包保管方逐来源开启)。
4. 代币归集遇到暂时的费率或资源不足时，未签名的新订单跳过本轮，已核清前序交易的任务保留原预算，和新订单轮流处理。未决、未知或冲突交易不能通过等待队列放行。见 [D-134](decisions.md#d-134-代币归集的资源委托和补费限额)。

第八阶段提供[验收候选版与测试边界](sscpay-wallet-development-plan.md#第八阶段验收)。后台[中英文归集指南](../resources/views/filament/resources/payment-method-resource/wallet-guide.blade.php)按保管人角色说明权限。管理后台和商户后台「支付方式」顶部的[钱包图文教程](../app/Filament/Resources/PaymentMethodResource/Pages/WalletTutorial.php)沿用该授权和下载入口。[教程页面](../resources/views/filament/resources/payment-method-resource/pages/wallet-tutorial.blade.php)在[演示截图](../public/images/wallet-tutorial)上按原图比例标注操作位置。教程使用 1.2.0 五币配对截图，其他示例沿用 1.1.2 界面，区分独立扫描、后台收款、设备配对和本机主网授权。切换资产会更新币种页、节点设置和归集地址的截图，以及手动归集的步骤，不会操作真实钱包。TRC20 专户、ERC20 撤销状态、归集报告和远程显示均有快捷入口。见[操作说明](../doc/blockchain-local-sweep-guide.md)。历史配对只保留核对能力，共享渠道仍需当前有效的分配才返回归集凭证。手动转出在节点发送前复核，包含 ERC20 补费账户与原目标。归档后撤权保留原签名及占用。见 [D-110](decisions.md#d-110-钱包候选包与逐链安全验收)。

- [本机打包](../wallet/scripts/local-release.mjs)在 Apple Silicon Mac 上构建并签署三平台安装包和清单，输出单个 ZIP。`dev` 绑定 `wallet/` Git 目录树，仅支持测试网。`main` 按数字版本递增。两个渠道的[签名材料](../wallet/scripts/signing-material.mjs)各自独立，私钥不进入网站或分发包。Windows 原生安装与升级预检在[独立验收机](../wallet/scripts/test-windows.ps1)执行。见 [D-128](decisions.md#d-128-钱包本机打包签名与后台上传)。
- 仅启用的超级管理员可在[钱包版本发布](../app/Filament/Pages/WalletRelease.php)上传部署目标对应的 ZIP。[上传入口](../app/Http/Controllers/WalletReleaseUploadController.php)接收分片，[解包服务](../app/Services/WalletArtifactPublisher.php)检查文件清单并写入私有暂存目录。[站点部署](../deploy.sh)恢复访问后执行 [wallet:sync](../app/Console/Commands/SyncWalletRelease.php)，[调度器](../routes/console.php)每十分钟复核本地版本及可选的离线投递。两条发布路径共用渠道锁和验签流程，每个渠道保留最近 4 个完整版本。正式版按数字版本排序，开发版按最近启用顺序保留。见[部署手册](../doc/deployment.md#3211-钱包本机打包与后台发布)。
- [发布服务](../app/Services/WalletReleaseService.php)以本渠道的 Ed25519 公钥验证清单，Windows x64、macOS Apple Silicon、Linux x64 三份安装包的版本和摘要均通过才切换私有下载目录。[面板下载入口](../app/Http/Controllers/WalletDownloadController.php)受面板登录及支付方式管理权限保护，仅提供当前版。Windows 使用[自有证书](../wallet/scripts/sign-windows.mjs)并固定证书 SHA-256，macOS 使用 [Ad Hoc 签名](../wallet/scripts/sign-mac.sh)并解包启动验证。见 [D-111](decisions.md#d-111-钱包随部署自动发布)、[D-112](decisions.md#d-112-windows-钱包签名与三平台发布)、[D-113](decisions.md#d-113-windows-自有签名与后台直发) 和 [D-114](decisions.md#d-114-macos-自有签名与三平台直发)。
- 自 0.9.6 起，正式桌面版可用[设备签名接口](../routes/wallet.php)向配对站点检查更新并下载当前 `main` 正式包。[设备服务](../app/Services/CryptoWalletDeviceService.php)在事务内验证权限、记录随机值和审计，[控制器](../app/Http/Controllers/CryptoWalletController.php)在事务外读取私有文件。不经过商户 API。[桌面主进程](../wallet/src/main.ts)负责[下载与验签](../wallet/src/core/update-download.ts)，[更新流程](../wallet/src/core/updates.ts)等待用户确认和本机在途交易核清后才[安装并重启](../wallet/src/update-installer.ts)。原授权按既有规则复核。见 [D-126](decisions.md#d-126-正式版钱包内置更新) 和[交付检查](../doc/deployment.md#钱包内置更新)。
- [打包](../wallet/scripts/package.mjs)和[客户端验签](../wallet/scripts/verify-release.mjs)在支付服务器之外运行。[Linux 用户服务](../wallet/scripts/sscpay-wallet.service)运行同一个 Electron 桌面程序，依赖[本地活跃图形会话](../wallet/src/linux-session.ts)和系统密钥库。桌面主进程始终单实例，1.1.1 登录启动不会恢复旧版[无人值守任务](../doc/deployment.md#无人值守自动归集)。
- [本地记录](database.md#钱包手动归集记录)先按钱包、来源和输入或地址排除已归集项，逐一重算其余候选。独立的[容量回归](../wallet/test/capacity.acceptance.ts)、[进程中断演练](../wallet/test/crash-recovery.test.ts)和[证据核对](../wallet/test/evidence.ts)不进入分发包。见[安装与故障回退](../doc/deployment.md#3210-钱包候选包与回退)。

已入账订单新增交易通知时，按 [D-105](decisions.md#d-105-已入账订单收到新交易通知时独立核验) 区分尚未落块的新交易与原收款证据丢失。未查明的收件会阻止取款，确认无匹配收入的补费不改变原始收入或人工核准快照。

新版区块链收款已接入统一下单和付款页，新下单由系统配置 `crypto.checkout_enabled` 控制（新安装默认关闭）。新的 ETH 报价在 1 wei 之后再向上取整到 8 位并按 8 位显示，账本仍是 wei，见 [D-78](decisions.md#d-78-eth-报价与显示使用-8-位小数)。API、手工下单和公开收款链接共用 `OrderCreationService`：法币渠道继续插件流程，链上渠道保存原始汇率 USD 参考值、独立收款附表及本地付款链接。顾客首次打开付款页后，页面自动提交 `open`，`CryptoCheckoutService` 才在后台准备地址和报价，完成订阅与历史补查。未打开的订单不调用 Tatum。报价有效时复用原地址，失效后须显式重新报价，新地址与旧地址永久分别绑定。

付款二维码由 `CryptoCheckoutPresenter` 按冻结报价生成：BTC／LTC 使用带十进制数量的支付 URI，ETH／ERC20 使用 EIP-681 的网络 ID、最小单位整数及冻结合约。TRC20 显示收款地址、纯地址二维码和应付数量，并提供分别复制地址与金额；用户在钱包内填写金额、核对后转账。页面不连接 TRON 钱包或发起签名、广播。ERC20 缺少合约快照时也保留地址二维码；非 ready 状态不下发地址、支付 URI 或二维码。到账仍由原服务端链上核验与入账流程确认。真实钱包扫码仍待验收，见 [D-68](decisions.md#d-68-带金额付款二维码与-trc20-地址展示)。

Tatum 回调、按地址历史线索及 EVM／UTXO／TRON 核验复用既有链上服务。2026-11-18 起取消持续扫块：首次退订后第 3／7 天各安排一轮整单地址补查，每 3 小时派发；付款链接重开和后台手动查询按需执行，见 [D-65](decisions.md#d-65-退订后两轮地址补查替代持续扫块)。`CryptoSettlementService` 将净额加密余额、账本、订单付款事实和首次通知一起提交；同单其他请求有款或补查未完成时阻止自动入账。法币余额与网关状态入口保持隔离。真实 Tatum／钱包、MySQL 并发及长期地址规模尚未验收。现已提供订单展示、异常款处理和钱包图文教程。主网自动归集另需独立验收和试运行记录。边界见[方案第 6.12 节](blockchain-payment-plan.md#612-统一下单付款页与重开第七批默认关闭)。

回调核验按交易合并本轮开始前已排队的收件，保留每份投递证据；之后新到的回调仍触发新观察，历史查询也可重新核查规范链。新 EVM／TRON 订阅按 Tatum 链能力选择 `finality=final`，能力缓存 24 小时；接口失败或结构不符时短缓存一分钟并沿用普通通知。BTC／LTC 不发送该参数。通知接口使用自己的链名：莱特币主网／测试网为 `litecoin-core-mainnet`／`litecoin-core-testnet`，Shasta 为 `tron-testnet`。创建、回查、能力表和回调按这些名字核对；库内网络名、地址派生和创世块配置保持不变。确认数沿用报价冻结的门槛。每分钟任务按有待确认交易的网络读取链头，到达目标高度后提前重查交易，最终性、收款地址和金额仍由逐笔核验确定。按时足额入块后可以跨天等待。未识别或无法持续核实的线索仍有重试上限。见 [D-93](decisions.md#d-93-区分报价入块期限和确认等待时间)。

普通订单以 `crypto_verifying`（核验中）展示已核实的足额来款，以 `crypto_review`（待审核）展示未入账异常款。两者都属于未付款状态，商户查询返回 `pending`，英文付款页停止出示付款地址。普通订单列表可按这两种状态筛选，核验已满 24 小时的订单在状态列显示提示。[订单列表](../app/Filament/Resources/OrderResource.php)的菜单数字与「待审核」筛选只匹配主状态 `crypto_review`。已入账后发生证据冲突时，列表和详情继续显示订单的履约状态，可用「已入账待复核」单独查找，复核原因见报价明细。平台人员可在订单详情查看审核原因、各笔交易入块时间及确认进度。

运行配置统一由 `CryptoRuntimeSettings` 从 `system_configs` 读取；`APP_URL` 仍为部署环境配置。新增 29 个运行参数覆盖 Tatum 主／测试网凭证、回调域名、开关、确认数、链身份、测试合约及地址／行情请求超时。`SystemConfig.secret_value` 使用 Laravel encrypted cast；密钥不进入普通值列、模型序列化或表单回显，共享缓存只保存密文，事务内读取不缓存未提交值。保存由 `CryptoRuntimeSettingsService` 重查超管权限、校验并清除缓存；凭证编辑与新监控创建使用配置行锁，仍有非冷订阅时拒绝替换相关凭证。新订阅按实际 API Key 复用已成功同步的 HMAC 版本，缓存有效期 24 小时，换密钥后重新同步。原回调域名和确认策略保持快照。仅关闭新下单开关后，已有付款页、监听、补查及入账继续运行。首次升级一次性导入旧环境／配置缓存，之后不再回退 `.env`；部署和 BTC 测试填写见[部署说明](../doc/deployment.md#32-区块链系统配置与升级)。

第八批增加四个共享后台入口：`CryptoAssetBalanceResource`（总额／占用／可申请）、`CryptoLedgerEntryResource`（实收／服务费／净额凭证）、`CryptoChainEventResource`（链上事件及确认／重组状态）、`CryptoWithdrawalResource`（申请／审核／人工核销）。`CryptoFinanceAccess` 按当前账号、权限及商户归属显式过滤，观察者和匿名请求不能读取；`CryptoBalanceService` 是全部加密余额变动入口。申请占用本金与同币种费用上限，审批不扣总额，人工核销扣本金与实际费用并释放余款；每次资金操作复用 TOTP，独立追加 `crypto_withdrawal_events`。本期只记录未经链上验证的线下凭证，不签名、不广播、不实际出款；见[方案第 9.3 节](blockchain-payment-plan.md#93-当前后台实现第八批仅人工账务核销)。

加密订单详情在「区块链信息」内集中展示订单状态、网络、已收、服务费（平台账号可见）与净入账。已收金额后以红色括号显示占报价应收数量的百分比。未入账时按同网络、同资产已确认的转账合计，对应最早有已确认转账的报价；已入账时取账本实收和入账凭证关联的报价。服务费和净入账以账本为准。只有多条报价时，订单摘要另外显示同网络、同资产的整单已确认转账笔数。报价金额、收款地址和各笔交易仅在各自的「报价与转账」中展示，每条报价标注确认笔数，部分确认时同时显示总笔数。复核标题展示可读原因，展开后保留原始代码、核验与确认时间，复制反馈出现在对应地址或哈希旁。商户角色具有「查看订单」和「确认收款」权限时，可从区块标题打开「确认收款」，核对金额并凭本人动态验证码接受本商户待审核订单的实际来款。平台人员按原异常款处理权限确认收款、重新补查或纠正已入账订单。授权范围见 [D-95](decisions.md#d-95-商户角色可确认本商户的链上待审核订单)。首次人工确认按确认时的商户结算模式写入履约状态，见 [D-94](decisions.md#d-94-链上异常款人工确认后的订单状态)。链上详情隐藏法币退款、网关退款核对与拒付入口。客户与物流默认收起，在标题下展示发货和商户回传状态；展开可查客户、地址、物流轨迹和回传明细。`CryptoLedgerEntryResource`、`CryptoChainEventResource` 和 `CryptoPaymentReviewResource` 不再进入导航。左侧「加密资产流水」按时间只读列出原始入账和取款申请，不另建表；状态列对入账显示已入账、对取款显示取款进度，并带出变动前余额和变动后余额。取款的变动余额取该申请最新一次操作记录。取款审核和核销仍在取款页，那里的筛选项仍叫取款状态。余额、流水和取款三个列表可按商户、网络、资产筛选。虚拟币资金排在资金管理下面、观察者账户上面。商户筛选只对平台账号显示。加密资产余额页仍可按账户打开凭证列表。原异常款页面保留相同操作，只是不出现在左侧菜单。

[链上报价](../app/Services/CryptoPaymentRequestService.php)按订单原币种和渠道实际资产判断上浮。USD 订单用 USDT 支付时，首次报价和显式重报价均免客户报价上浮，保留市场价和商户手续费快照。历史复核仍按原报价计算。

第九批增加 `CryptoOrderDisplay` 和 `CryptoOrderStatisticsService`：订单保留原币价格与 USD 参考成交额，链上净入账、资产／网络、报价汇率及服务费读取独立账本和最新人工处理记录。筛选汇总按网络＋资产分别计算，不把币数量合并到美元或法币余额。`CryptoPaymentReviewResource` 是异常处理入口，`CryptoPaymentEvidenceService` 汇总整单所有历史地址的证据，`CryptoBalanceService::reconcileOrder()` 完成人工接受和冲正。原收入凭证保持不变，`crypto_payment_resolutions` 追加证据快照、操作人、理由与账务前后值；已支出或占用造成的冲正差额记 `debt_units`，后续收入／释放占用抵扣。取款与人工处理均检查当前商户归属、独立权限及 TOTP，仍无签名或出款。详细流程见[方案第 9.4 节](blockchain-payment-plan.md#94-订单展示费用汇总与异常款处理第九批)。

系统连接商户应用、WordPress/WooCommerce 支付站点和管理后台，负责下单路由、支付状态、商户账务、物流、通知、统计与公开收款链接。

| 层面 | 当前实现 |
|---|---|
| 服务端 | PHP `^8.2`、Laravel `^12.0`、bcmath；具体安装版本以 `composer.lock` 为准 |
| 管理端 | Filament `^5.0`，Spatie Permission `^6.25` |
| 数据 | MySQL 为生产目标；Eloquent、软删除、生成列唯一约束 |
| 缓存/队列 | Laravel Cache/Queue 抽象，生产部署文档使用 Redis；驱动由环境配置决定 |
| 前端 | Blade、Vite `^7.0.7`、Tailwind CSS `^4.0.0`，依赖见 `package.json`/锁文件 |
| 文件与外部集成 | 阿里云 OSS、WordPress 支付插件、WooCommerce 商品、邮件、Telegram、广告转化、Cloudflare SaaS/Turnstile |

```mermaid
flowchart TD
    API[商户签名 API] --> OC[OrderCreationService]
    Admin[Filament 手工建单] --> Manual[ManualOrderService]
    Manual --> OC
    Page[公开收款页] --> Checkout[CheckoutLinkOrderService]
    Checkout --> OC
    OC --> Route[PaymentService 路由与风控]
    OC --> DB[(MySQL 订单与快照)]
    OC --> LocalPage[本地付款链接]
    LocalPage -->|顾客首次打开| Crypto[CryptoCheckoutService 链上准备及补查]
    Crypto --> CryptoLedger[独立加密账本]
    OC --> Items[OrderItemService 商品准备]
    OC --> Gateway[PaymentGatewayService]
    Gateway --> WP[WordPress 支付插件]
    WP --> Hook[验签后的 webhook]
    Hook --> Status[OrderPaymentStatusService]
    Status --> Balance[BalanceService 账务]
    Status --> Async[通知 / 广告 / Telegram]
    DB --> Stats[每日统计聚合]
```

这是主要职责图，非完整状态机；远端 HTTP 建单在本地订单事务提交后执行。

## 2. 请求入口与访问边界

**钱包只读访问与归集前核查**

- 后台[钱包管理](../app/Filament/Support/WalletAccessAction.php)通过[授权服务](../app/Services/CryptoWalletAccessService.php)校验动态验证码、角色权限和原绑定。商户渠道限本商户账号，系统渠道限原归属管理员。单商户对账或导出每次只选一个订单商户，平台主网归集单独按渠道授权。超级管理员可紧急暂停或撤销其他渠道的归集授权，这项能力不授予读取权限。授权和回收步骤见[部署说明](../doc/deployment.md#325-钱包只读同步与离线清单)。
- 多币种配对从同一渠道入口加选其他币种。[配对界面](../wallet/src/pairing.ts)按本机分支分组，一次核对和确认最多五个币种。[同步服务](../wallet/src/core/sync.ts)在兑换前验证所有分支，随后分别注册设备并自动分页同步，详见 [D-146](decisions.md#d-146-多币种一次确认与逐渠道配对)。
- [独立路由](../routes/wallet.php)挂在 `/wallet/v1`，使用 `api` 中间件组及[专用限流](../app/Providers/AppServiceProvider.php)。[控制器](../app/Http/Controllers/CryptoWalletController.php)约束 HTTPS、请求方法、原始 URI 和正文格式。[设备服务](../app/Services/CryptoWalletDeviceService.php)验证 Ed25519 签名、时间和随机值。配对码一次兑换，后续读取同时验证令牌和签名。每次都在事务中重新检查账号、商户、渠道归属、分配记录和来源快照。设备不使用商户 API 密钥或后台登录会话。
- [钱包回传](../wallet/src/core/sweep-reports.ts)仅从已确认的转出档案生成 `POST /wallet/v1/sweeps`。配对时以设备签名发送。未配对或未匹配时保留本机记录。服务端[验证地址及渠道归属](../app/Services/CryptoWalletSweepService.php)后单独记载。订单[区块链信息](../resources/views/filament/resources/order-resource/crypto-blockchain.blade.php)按报价地址展示，记录不参与支付核验、商户结算或回调。
- `GET /wallet/v1/bindings?automatic=1` 只核查无人值守任务的设备与渠道状态。原样签名的查询才会在绑定之外返回 `automatic`。永久配对、归属人明确同意自动归集、设备独占、站点发行与相关开关都有效才返回 `ready`。暂停和站点暂不可用返回 `paused`，不具备无人值守权限返回 `denied`，失效凭证或无权读取时继续返回 401 或 403。普通绑定查询格式不变。即使状态正常，签名和广播前仍需逐笔核验。
- [地址服务](../app/Services/CryptoWalletAddressService.php)核对原订单、地址分配、公钥来源与报价快照，汇总付款状态、审核标记和已确认交易证据。来源无法核实时整次读取失败。[同步服务](../app/Services/CryptoWalletSyncService.php)按请求刷新[地址版本](database.md#钱包只读授权与地址版本)，支持快照、增量分页、单地址复核及离线导出。同步只读本地收款数据，写入设备、访问审计和版本记录，不触发链上补查、下单或入账。
- `GET /wallet/v1/sweep-check/{ref}` 在设备配对权限之外按网络核查[单独的权限](../app/Support/Permissions.php)。BTC 和 LTC 使用 `crypto_wallet.sweep_check`，Sepolia 使用 `crypto_wallet.evm_sweep_check`，Shasta 使用 `crypto_wallet.tron_sweep_check`。[核查服务](../app/Services/CryptoWalletSweepCheckService.php)检查原订单与渠道、来款证据、人工补查状态和冻结网络策略，拒绝被其他保管方或无绑定旧渠道复用的分支，以及命中已知订单地址、预留地址或本分支核对地址的目标。跨商户检查只判断有无冲突，不返回其他商户资料。成功返回当前绑定、地址证据、最低确认数和逐笔来款的区块位置。Sepolia 另返回当前登记的代币合约，ETH 未登记时为空。Shasta 返回已登记测试合约和创世块哈希，检查日志在交易内的位置。平台不保管签名密钥、不下发目标、不广播交易。归集不记商户取款、不改订单净入账或结算余额。

链上待审核订单的「确认收款」入口由订单详情和异常款页面共用。具备订单查看及确认权限时，打开弹窗会通过 `CryptoAddressCheckService::requestManual()` 查询整单历史地址。[弹窗](../app/Filament/Support/InteractsWithCryptoReceipt.php)等查询完成后重新加载收款金额和差额。商户可以接受已确认的少付款，实际入账仍须核对实收、明确接受差额并通过动态验证码。见 [D-98](decisions.md#d-98-首次人工确认收款时查询链上交易)。

商城插件以 `plugins/{platform}/{slug}/` 为维护源，源码和服务端同仓管理，GitHub Release 使用独立 `plugins/{slug}/v{version}` tag。WordPress PayPal / 信用卡各自一个包；OpenCart 3 / 4 各一个包，每包注册 PayPal 与信用卡。`PluginCatalog` 发现两层目录，`PluginProtocol` 检查商户 API 协议指纹及四个包的版本，`PluginReleaseService` 按平台构建 ZIP 并发布到配置磁盘；稳定入口只在文件上传成功后更新。插件共享代码保留 PHP 7.4 语法，OpenCart 4 运行时要求 PHP 8.0+，与 Laravel 环境分别检查。

法币收款站安装 `plugins/merchant/` 下的 `sscpay-gateway-aggregator`，同时处理远程建单、回调和商品／变体同步。旧商品插件已合并，原 REST 路径、响应形状及 WooCommerce 鉴权方式仍可用。从 `1.17.0` 起，部署通过 `plugins:sync` 发布一个不含密钥的公开网关 ZIP，WordPress 通过 HTTPS 获取更新。新站在插件设置页录入回调密钥，旧站沿用已有配置。低于 `1.15.2` 的未迁移网关可使用同一 ZIP 中的 WP-CLI 脚本在覆盖安装前封存本站历史凭证。见 [D-73](decisions.md#d-73-商品-api-并入收款站聚合插件)、[D-74](decisions.md#d-74-网关插件随部署发布并在后台下载) 和 [D-81](decisions.md#d-81-付款侧网关使用单一公开包)。

PayPal 和 Stripe 付款站在原入站 webhook 上保留原始字节。首次确认实际收款后，付款站另行排队获取 PayPal Order 或 Stripe Session 与成功 Charge。平台调度 [GatewayPayerReceiptSync](../app/Services/GatewayPayerReceiptSync.php) 从已配置付款站分批领取，逐条提交后确认；[GatewayPayerReceiptService](../app/Services/GatewayPayerReceiptService.php) 核对订单归属及本次收款引用后保存独立来源快照。原成功通知、退款凭证和商户入账继续由各自入口处理。详见[归档协议](../doc/wordpress/s-system-payment-status-notify.md#付款用户资料归档)。

付款站网关 `1.18.4` 支持逐单核实 Stripe 历史收款。订单凭证快照解密失败时，平台主动查单或已验签的付款成功事件可使用该笔交易原先绑定、目前仍启用的 Stripe 配置，向 Stripe 查回本站已记录的 Checkout Session。渠道确认已实收、金额和币种与订单一致、交易引用吻合且无退款或争议迹象时，沿用原有付款状态同步流程。旧单保留原凭证快照，缺少绑定或核实证据的款项留待核对。见[付款站升级说明](../plugins/merchant/sscpay-gateway-aggregator/UPGRADE.md)。

付款站网关 `1.18.5` 将逐单核实扩展到 PayPal JS 和 REST。平台主动查单或付款站收到已验签的成功扣款事件时，若历史凭证快照解密失败，付款站使用该笔交易原先绑定、目前启用的 PayPal 配置，查询本站已记录的 PayPal Order 并核对实际扣款。核实成功后走现有付款状态同步与入账流程。操作见[付款站升级说明](../plugins/merchant/sscpay-gateway-aggregator/UPGRADE.md)。

从付款站网关 `1.18.6` 起，PayPal JS、PayPal REST 和 Stripe 在历史快照无法读取时，也可以用原订单绑定且仍启用的当前配置验证其他渠道通知。成功付款沿用渠道查单与金额核实，其他事件按通知类型核对交易引用。原支付方式重新同步后继续使用原配置编号。操作见[付款站升级说明](../plugins/merchant/sscpay-gateway-aggregator/UPGRADE.md)。

平台和商户后台的订单详情在「付款人资料」中展示渠道返回的资料，订单原有的「客户信息」继续展示建单资料。查看已关联的 webhook 原文时，服务端重新核对订单范围与渠道归属。访问边界见 [D-83](decisions.md#d-83-订单付款人资料按渠道归属授权)。

法币退款走独立的逐笔通知。付款侧网关插件保存已验签的渠道退款凭证和投递任务，向同一签名入口发送 `payment_refund`。本系统 [GatewayRefundService](../app/Services/GatewayRefundService.php) 绑定原交易、查验重复及冲突，随后通过 [BalanceService](../app/Services/BalanceService.php) 扣款。原币累计决定部分或全额退款，定时任务 `orders:settle-due` 同时重试未完成凭证。旧版整单退款状态只触发核对。见[逐笔退款协议](../doc/wordpress/s-system-payment-status-notify.md#逐笔退款通知)。

OpenCart 两代入口分别保留 MVC 类与命名空间结构，复用 `plugins/opencart/shared/` 的签名、十进制计算、v1/v2 状态处理与注册表适配。打包时注入共享代码和模板：3.x 使用 `upload/`，4.x 根目录直接部署到 `extension/sscpay/`，公开下载保留文件名 `sscpay.ocmod.zip`。商城独立保存支付引用、支付进度、事件及物流去重，以 MySQL 同单命名锁串行处理建单、回跳及通知；只有签名通知或主动查询确认收齐全额才调用商城核心历史接口。插件设置提供中英文配置、只读支付查询、物流发送和版本检查；退款/拒付按远端查询映射，不发起扣款或退款。边界与验收范围见 [D-64](decisions.md#d-64-opencart-两代独立安装包与共享协议客户端)。

日常上线由根目录 `deploy.sh` 统一执行：维护模式下更新代码、依赖及资源，预检协议和全部插件版本，执行增量迁移与缓存、同步已配置的平台 Telegram 回调、调用 `plugins:sync` 发布安装包及下载索引，再通知队列重启并恢复访问。`telegram:register-webhook --if-configured` 仅在平台 Telegram 配置全部为空时跳过；部分配置或注册失败会停止部署，独立回调地址通过 `TELEGRAM_WEBHOOK_URL` 持久保存。命令的 `--check` 选项只读核对登记地址、消息订阅、待投递数量及最近错误，不代替实际绑定验收。`PluginReleaseService::sync()` 在写入前构建并预检所有已接入插件，支持 `--dry-run` 和相同版本重试；各插件分别切换稳定入口，不提供跨插件存储事务。GitHub tag 工作流继续承担 Release 附件和旧仓库过渡镜像。边界与重试见[日常自动部署](../doc/deployment.md#9-日常自动部署)。

脚本在维护模式前自动识别并切换非 root 站点账号，优先采用本站运行目录及项目目录属主，无文件归属证据时才参考唯一的 PHP-FPM worker UID；来源冲突则停止。随后以实际账号预检代码、Git、依赖、缓存、插件与前端目录权限；`--check` 仅执行账号、权限和 Git 预检，不创建部署锁或执行上线动作。

前端预检同时选择站点可访问的 Node/npm 目录并检查实际 Node 版本；优先使用站内工具目录或 `/opt/sscpay-node/bin`，支持沿用管理员 nvm 中已安装的兼容版本。npm 缓存位于 `storage/app/deploy-cache/npm`，在维护模式前检查并准备，不依赖站点账号 HOME 可写；版本声明与根 `engines.node` 同步，依赖安装严格校验引擎要求。

主页的 `/plugins` 提供公开下载，`/plugins/updates/v1/{slug}` 提供按插件隔离的更新元数据，固定版本下载由 `/plugins/{slug}/{version}/download` 读取私有存储并流式输出。生产可复用 OSS，工作流与运行应用的 bucket/prefix 必须对齐；旧 GitHub Release 镜像仅用于把既有安装接到新更新器。商城插件支持 V1 与 V2 普通单、组合父单进度、完整体验签、事件去重、版本保护和逐子单物流；部分付款不确认 WooCommerce 付款成功。同单重试复用原商户订单号，状态落地通过 MySQL 连接级订单锁串行化。商户站的 `sscpay_shipment` WooCommerce API 入口按实际支付方式的凭据接收物流回传，父商户号＋运单号去重；只写配送 meta 和备注，不改变付款状态。协议联调由 `WordPressV2ContractTest` 覆盖实际服务端建单、通知、查单、发货与物流回传。发布配置见[部署说明](../doc/deployment.md#电商插件发布与更新)。

插件下载中心的 `/plugins/guide` 免登录展示[双端插件安装指南](../doc/payment-plugin-installation.md)。网页从这份中文手册生成目录和正文，并在 HTTPS 页面提供公开网关 ZIP 下载入口。

路由装配在 [bootstrap/app.php](../bootstrap/app.php)。

| 入口 | 路由/代码 | 访问方式 |
|---|---|---|
| 平台后台 `/admin` | `app/Providers/Filament/AdminPanelProvider.php` | 超管、商户级管理员；可限制平台域名 |
| 商户后台 `/merchant` | `app/Providers/Filament/MerchantPanelProvider.php` | 归属商户的用户；与平台端共享 Resource 配置 |
| 观察者 `/observer` | `app/Providers/Filament/ObserverPanelProvider.php` | 独立 `Observer` 模型及 `observer` guard，按渠道授权只读 |
| `/api/order/create`、`query`、`ship` | [routes/api.php](../routes/api.php) | POST，受 `API_DOMAIN` 限制，`api.auth` 验签，身份从 Application 取得 |
| `/api/webhooks/payment-gateway/status` | `PaymentGatewayWebhookController` | POST，不限制域名，独立 `X-PGA-Signature` 原始 body 验签，允许收款链接自定义域名回调 |
| `/api/webhooks/tatum/{environment}/{monitor}` | `TatumWebhookController` | POST，独立主／测试网 HMAC 与代次 UUID，速率及 64 KiB 限制；默认关闭，仅持久化待核验线索 |
| `/api/webhooks/telegram` | `TelegramWebhookController` | POST，以 `X-Telegram-Bot-Api-Secret-Token` 校验平台机器人回调；一次性链接定位商户或管理员，并重新检查绑定发起人的权限 |
| 接口文档 `/docs/api/{locale?}?version=1.0\|2.0` | `ApiDocumentationController`、`resources/views/api-documentation.blade.php` | 公开只读，支持 `zh_CN` / `en` 和独立的 1.0 / 2.0 文档，未指定版本默认 2.0；不查询商户应用或展示真实凭证 |
| `/combine-payment/{token}` | `CombinedPaymentController` | 独立组合收银台；token + Host 校验，状态 GET、报价/付款 POST 受 CSRF 与限流保护 |
| `/payment/{token}` | [routes/web.php](../routes/web.php)、`PaymentPageController` | 已存在订单的付款链接 |
| `/c/{slug}` | [routes/checkout.php](../routes/checkout.php)、`CheckoutLinkController` | 可反复建单的公开收款链接，使用 web/session/CSRF 中间件 |
| 争议附件 | `DisputeAttachmentController` | 控制器内检查访问权限，不因公开路由而公开文件 |
| 争议回复未读 | `OrderDisputeEventResource`、`DisputeReplyReadService` | 侧栏统计可见的有未读争议数，列表显示每单未读数，时间线只确认当前页已加载的回复 |

平台日志页仅由 `AdminPanelProvider` 注册并限制超级管理员访问。`RecentLogProvider` 复用日志插件解析器，在请求内复用解析结果。按文件修改时间优先读取，按单文件和累计 2 MiB 的预算从大文件末尾取样，保留其中最新 1000 条完整记录。页面筛选和统计只覆盖这部分记录，日期范围包含结束日期当天，完整历史仍在服务器日志中。清空操作沿用插件的 `LOG_ENABLE_DELETE` 开关和单文件大小限制。`LogViewer` 关闭自动发现，避免被共享页面扫描加入商户后台。

商户配置分组的“服务配置”由 `ServiceSettings` 统一提供时区、物流跟踪与 Telegram 三个区块，共用商户选择器，分别校验和提交；保存一个区块不会提交另一区块的改动。时区区块对能打开页面的用户都可见，只更新所选商户的 `merchants.timezone`，留空回退系统时区。物流和 Telegram 仍只向具备对应权限的用户展示并加载凭证，所有保存、测试消息和回调令牌轮换再次检查对应权限及商户范围。切换商户重载三个区块；旧 `LogisticsTrackingSettings` / `TelegramSettings` 地址保留权限检查并跳转新页，不再显示独立菜单。

Telegram 支持平台机器人快速绑定与原有自建机器人两种模式。平台在部署配置中设置 Token、用户名和回调密钥，运行 `telegram:register-webhook` 注册 HTTPS 回调；商户通过个人聊天的 `start` 或群聊的 `startgroup` 链接完成绑定，不接触平台 Token。`TelegramBindingService` 生成 10 分钟有效的一次性随机令牌，数据库只存摘要，每个商户只保留一个当前请求；重新生成、保存 Telegram 配置或解除绑定会使旧链接失效。回调在商户行锁内重新检查发起账号启用状态、`telegram.manage`、当前商户归属和商户启用状态，再保存聊天目标并消费令牌。超级管理员和商户级管理员在账号设置页给自己保存同样的两种模式，配置单独保存，不随姓名和密码提交。链接只能由本人生成。回调锁定这名管理员，并复查发起人仍是这名启用中的平台账号。自建配置只写入这名管理员的记录。普通商户用户不在账号设置里绑定个人机器人。群聊另通过 Telegram API 检查发送者是否群主或管理员，查询失败返回 503 供 Telegram 重试。已消费令牌的重放不修改记录。

每商户和每名管理员仍只有一个接收目标，个人与群聊二选一；新绑定完成才替换旧配置并启用通知。页面等待期间每 3 秒查询绑定状态，完成后只重载 Telegram 区块；解除绑定软删除配置并撤销未完成链接。`TelegramNotificationService` 根据 `uses_platform_bot` 显式选用平台或商户 Token，未绑定或已关闭通知时继续跳过，自建机器人缺少 Token 不回退平台。部署步骤见 [Telegram 快速绑定](../doc/deployment.md#31-telegram-快速绑定)，边界见 [D-43](decisions.md#d-43-telegram-平台机器人快速绑定)。

Telegram 业务通知统一由 `TelegramNotificationRouter` 发送，分为商户通知 15 项和支付通道通知 7 项。订单、资金、物流及支付组无可用通道的通知只发给事件所属商户；通道禁用、支付链接创建失败、源网站建单/付款成功、商品同步完成/失败按当前通道归属发送：商户专属通道发给该商户，系统级通道发给 `owner_id` 对应管理员。缺少归属管理员时跳过并提示配置异常，不广播给其他管理员或已分配商户。超级管理员在平台管理的「Telegram 通知管理」维护各项开关、正文和适用发送参数，也可只读预览实际接收人。`TelegramNotificationSettings` 保存配置；`TelegramMessageTemplate` 仅替换白名单变量并转义 HTML，不执行模板代码。不新增发送记录表或页面，见 [D-58](decisions.md#d-58-telegram-按业务归属统一管理)。

订单相关 Telegram 通知通过 `OrderTelegramSummary` 构造订单数据，默认包含系统订单号、商户订单号、三方交易号（`transaction_id`）、支付方式名称、系统时区付款时间和原币实际交易金额（`currency` + `amount`，不取折算 USD 或折扣前金额）。通知编辑页用一个「完整消息」编辑框展示正文及订单字段，可删除、重排或改写；发送时不再隐式追加订单信息。订单变量使用 `:order.*`，与通知事件的金额等变量区分。未发货和物流回传失败汇总使用 `[orders]…[/orders]` 重复订单内容，物流回传的应用、运单号、错误原因也在模板内。预览和发送共用 `TelegramMessageTemplate` 的变量替换、HTML 转义、限长与分条逻辑；物流回传每条最多 5 笔，提醒 ID 随对应消息保留。旧正文和订单模板读取时合成完整消息，下次保存采用新字段，见 [D-59](decisions.md#d-59-telegram-完整消息统一编辑)。空订单字段显示暂无，未付款显示未付款。创建支付链接失败和物流异常事件携带标量摘要快照。`OrderDisputeService::open()` 成功后在事务提交时派发 `OrderDisputeOpened`，事务回滚不发通知，派发异常不改变已成功的冻结结果。商户自有渠道自动禁用时，只有触发订单属于该商户才提供其订单数据。下单前无可用渠道时仅传入已知商户订单号和原币金额，其余字段保留空值，不为通知提前建单；文件导入、商品同步等批次通知不关联单笔订单，也不提供订单变量。

租户过滤有三种场景：

- 登录 `User`：`MerchantScope` 调 `User::manageableMerchantIds()`；超管返回 `null` 表示不限，商户级管理员返回名下商户 ID，普通用户返回自身商户 ID。
- API、CLI、队列：没有后台用户，业务调用必须显式限定商户，或说明为何执行全平台任务。
- 观察者：`MerchantScope` 不处理 `Observer`，Resource 根据 `observer_payment_methods` 过滤订单。不能依赖默认 guard 的用户一定是 `User`。

组合订单、收款链接、自有域名和关键词替换分别使用 `combined_orders.view`、`checkout_links.view`、`merchant_domains.view`、`replace_keywords.view` 查看权限，统一加入平台「角色权限分配」的可选项。后三项的既有 `manage` 权限同时允许查看；单独授予 `view` 仅开放列表和只读详情，不允许创建、修改、删除、关键词导入或域名验证。组合订单不再复用 `orders.view`，子单详情链接仍要求普通订单查看权限。Resource 的记录校验和操作按钮均沿用商户范围，写操作在提交时重新鉴权。查看权限按 [D-46](decisions.md#d-46-组合订单及商户配置的独立查看权限) 通过角色权限页面同步。尾款确认另需 `combined_orders.confirm`，首次部署对已有查看权限的财务管理员增量授权，见 [D-99](decisions.md#d-99-商户财务直接确认组合尾款)。

`MerchantResource::canEdit()` 在每次编辑页请求和保存时重新查询数据库中的商户归属，并检查用户启用状态与商户管理权限；不能只依赖初次打开页面时的 `getEloquentQuery()`。商户转交其他管理员或平台后，原管理员已打开的编辑页也会失去保存权限。

商户编辑页顶部的“授权支付渠道”弹窗按未授权/已授权双栏展示渠道，支持名称/编码搜索与逐项点击即时保存，不提交商户主表单。`MerchantPaymentMethodAssignmentService` 每次重新读取操作者状态、商户管理/渠道管理权限及商户当前归属；可调整的系统级渠道须未软删且 `owner_id` 等于该商户已保存的 `owner_id`，超管代管商户时也按商户所属管理员筛选。未设置所属管理员的平台直管商户沿用当前超级管理员名下渠道。本商户自有支付方式无需分配关系，固定显示在右侧并禁止授权/撤销操作；其他商户自有渠道及范围外系统渠道隐藏，已有隐藏分配保留。系统渠道授权复用分配 Pivot 初始化独立财务配置；在此弹窗撤销时，同一事务内清理分配关系、该商户全部支付组（含软删组）的渠道引用及该商户与渠道的独立财务配置，并刷新配置表。其他商户或渠道的配置保留；重新授权复制该商户最新已保存的默认值。详见 [D-27](decisions.md#d-27-商户编辑页集中授权系统支付渠道)。

法币支付方式新增、编辑页共用域名输入框右侧的 WooCommerce 授权入口，当前域名已有完整 CK / CS 时在标签旁显示绿色勾选，复用官方 `/wc-auth/v1/authorize` 创建读写 CK / CS，不接收 WordPress 管理员密码。[`WooCommerceAuthorizationService`](../app/Services/WooCommerceAuthorizationService.php) 将授权请求绑定发起账号、商户身份、当前支付方式与站点，使用 10 分钟随机令牌、独立请求标识及加密缓存接收回调；发起、接收和回填均重新检查当前权限及渠道归属，共享渠道的使用授权不提供配置权。`PaymentMethod::canBeManagedBy()` 与 Resource 共用记录管理判断。回填只修改当前表单，用户保存后继续原有创建／更新及配置同步；更改域名会清空表单中的旧凭据，须重新授权后保存。授权期间更改域名、支付类型或凭据会取消本次回填。浏览器回跳的 `success` 不作为授权依据。回调是独立 web POST 路由，仅该路由免 CSRF，表单保留原校验；不改变商户 API 或商城插件协议。运行条件见[法币渠道 WordPress 授权](../doc/deployment.md#33-法币渠道-wordpress-授权)。

支付组创建、编辑页共用未加入/已加入双栏面板，渠道行按名称/编码、固定宽度权重输入和移出按钮对齐。创建页先选择商户，再由 `availableForMerchant()` 加载其可用渠道；`ViewField('paymentMethods')` 暂存 `[{id, priority}]`，切商户清空旧选择与权重，未提交不写组或关系。`createGroup()` 在商户行锁事务内重新验证用户权限、商户范围、渠道授权/软删状态、ID 唯一和整数权重，再一次保存组及关系。编辑页由 `PaymentMethodsRelationManager` 逐项即时加入/移出，修改权重失焦或回车时保存；下方保留当天负载快照。`PaymentGroupMethodService` 每次核对启用用户、支付组管理权限、组和商户当前归属，渠道使用 `forMerchant()` 限定为该商户自有及已授权系统渠道。组内操作不撤销商户授权或删除独立财务配置。编辑主表单不构建渠道关系字段，避免覆盖即时结果和权重。新选择默认权重 100，创建时可设置独立值。支付组创建后不能更换所属商户：编辑字段禁用、保存入口锁定当前商户及组并拒绝篡改归属，`PaymentGroup::updating` 也阻止实例变更 `merchant_id`。详见 [D-28](decisions.md#d-28-支付组内支付方式常驻双栏管理)。

创建、编辑商户与入驻向导通过 `MerchantPaymentSettingsForm` 共用默认财务表单：商户保存交易/退款/拒付手续费、保证金比例及锁定天数，并沿用商户的结算模式/周期作为默认值。新分配系统级支付方式时，双向分配关系使用 `MerchantPaymentMethod`，在事务内先锁商户，再写分配并由 `MerchantPaymentSettingsService::initializeForAssignment()` 复制最新默认值到 `merchant_payment_settings`。配置仍存在时不覆盖，修改商户默认值仅影响后续需要首次初始化的分配；商户编辑弹窗取消会删除配置，重新授权重新初始化。支付方式编辑页的新点选撤销入口也清理配置；直接 Pivot 解除关系仍保留配置。保存商户时还会通过 `initializeMissingForMerchant()` 为该商户已有分配中缺失的独立配置补齐默认值，与商户保存共用事务；已有记录（含空值或 0）保留。商户自有渠道保留原有独立配置入口和渠道默认回退规则，不后台扫描全平台历史分配。

`PaymentMethod` 自己覆盖商户 scope：商户级管理员仅能看到 `owner_id` 为自己的系统渠道及名下商户自有渠道，不再因分配关系看到其他管理员的系统渠道；普通商户用户仍可看到自己自有及已授权系统渠道。支付方式列表的商户财务筛选另加相同归属限制，防止 `forMerchant()` 移除全局 scope 后放宽列表范围。编辑主表单锁定已有记录的商户归属，保存时丢弃传入的 `owner_id`。备注可空，最多 5,000 字符。

启用的超级管理员可在系统级支付方式编辑页的「归属管理员」旁打开转交弹窗。提交时，[归属服务](../app/Services/PaymentMethodOwnershipService.php) 重新核对操作者、接管账号和全部已有商户授权，含停用和软删除商户。授权冲突时弹窗列出商户名称和 ID。成功后只更新渠道归属，页面随即刷新管理员和可授权商户。商户自有支付方式的管理员取自所属商户。见 [D-86](decisions.md#d-86-超级管理员可转交系统级支付方式)。

支付方式创建、编辑页在手续费配置下方共用独立的“授权商户”面板，内部保留固定两列的点选操作；仅未设置所属商户的系统级支付方式显示，商户自有支付方式隐藏。按商户名称/ID 搜索；创建页将选择暂存在 `assignedMerchants`，切换所属商户清空选择，提交时重新验证商户范围、启用及软删状态，并在创建事务内写入分配与财务默认配置。编辑页逐项立即保存，不提交主表单。`PaymentMethodMerchantAssignmentService` 每次重查操作者状态、支付方式管理权限及渠道当前归属，仅列出同一管理员名下的启用商户；创建时以当前管理员为渠道归属，超管代编辑也按已有渠道归属筛选。`MerchantPaymentMethod` 在关系写入时校验同一管理员边界，保护正反两个关联入口。平台直管（`owner_id=NULL`）商户只允许超管归属或历史无归属系统渠道，不允许普通商户级管理员渠道。明确撤销会清理该商户全部支付组（含软删除组）引用和独立财务配置，重新授权按商户最新已保存默认值初始化；编辑主表单保存不覆盖点选结果。历史跨管理员分配暂保留，不批量撤销现有商户使用权；管理员列表不因这些历史关系放宽。详见 [D-32](decisions.md#d-32-支付方式管理员边界与点选授权)。

支付方式列表在商户端固定使用当前商户的生效手续费、保证金及结算配置；平台端未选商户时显示渠道默认值，使用“查看商户生效配置”筛选后，通过 `forMerchant()` 展示该商户自有和已分配渠道，并加载仅限该商户的独立配置。筛选值须属于当前平台用户可管理的启用商户，非法或越权选择返回空表；商户账号伪造此筛选不会切换财务上下文。列表显示与下单保持相同空值回退规则，未初始化的存量分配仍回退渠道费率，不能仅改变显示值伪装配置已生效。

超级管理员可以在同一列表用「已删除记录」筛选查看软删除的支付方式并恢复。默认仍不显示已删除记录。恢复只清除删除时间，启用状态、商户分配和支付组引用保持删除前的样子。`method_code` 在未删除记录之间全局唯一；原代码已被占用时，恢复改为仍未被未删除记录占用的 `_recover`、`_recover2`……后缀（总长度不超过 50，过长时保留后缀、从原代码前面截断），并提示新代码。只存在于其他已删除记录上的代码可以继续使用。商户级管理员和商户用户没有这个筛选，列表查询也不会带上已删除记录，因此不能恢复。

商品同步 `WooCommerceProductSyncService` 只拉取原商品及变体，不调用翻译 API；原名称未变时保留 `site_products.name_translated`，原名称变化则清除旧译名。`PurchaseOrderService` 在选品后、进货单写入事务前调用 `ProductNameTranslationService`，只为选中且缺少译名的商品请求百度翻译并保存，下次复用；未配置或翻译失败时使用原名称，后续生成可重试，不改已有进货单名称快照。

支付方式详情页提供“生成进货单”，历史记录由 `PurchaseOrdersRelationManager` 展示，仅启用的超级管理员可生成、查看和编辑运费/优惠。`PurchaseOrderService` 从所选支付方式的 `siteProducts()` 随机选品并保存独立进货快照：商品不足 30 种全选，否则随机选 30 至总数种，每种 10–20 件；价格采用 `price_min`（视作 USD）× 7 × 0.3，四舍五入为人民币两位小数。默认运费按商品合计 3%–8%、优惠按 10%–20% 随机生成，也可手动输入金额。下单时间可设置，付款/发货/签收时间及交易号为模拟数据。此入口只写 `purchase_orders` 和 `purchase_order_items`，不创建收款订单、不调用网关或改变商户余额；运费/优惠编辑通过 Service 锁单重算总额。

历史记录的“查看采购订单”在新标签页打开 `purchase-orders.show`（`/purchase-orders/{purchaseOrder}`），由 `PurchaseOrderController` 再次校验启用的超级管理员身份后查询记录，并用 `resources/views/purchase-orders/show.blade.php` 展示 1688 样式的采购页面。商品、价格、数量和时间来自进货快照，图片读取关联站点商品的当前安全 HTTP(S) 地址，供需方名称读取支付方式当前档案；没有图片时显示占位。权益词由 `PurchaseOrderService::initializePerksWords()` 在首次打开任一采购页面时随机选取 4–8 个并保存到该单的 `perks_words`；事务中锁行并再次检查，后续两页读取相同结果，已保存的空数组也不重选。首次初始化仅写权益词，不改金额、明细或订单更新时间；运费和优惠仍从后台编辑。

采购页面的“订单详情”进入 `purchase-orders.details`（`/purchase-orders/{purchaseOrder}/details`），模板为 `resources/views/purchase-orders/details/show.blade.php`，展示四步时间线、收货与卖家资料、采购明细、费用及打印区域；两个页面共享控制器的鉴权与数据构造。收货地址优先使用档案 `stock_addresses` 中首个非空字符串，再回退到 `company_address`；联系人、手机号、供应商信息读取当前档案。现有采购单不保存物流公司和运单号，详情以缺省文案展示，不发起物流、评价或支付请求。

订单列表的物流模板导出沿用当前筛选与搜索条件，不要求平台账号选定单个商户；超管可跨商户导出，其他用户限定在 `manageableMerchantIds()` 范围。物流上传仍绑定登录用户所属商户。订单支付方式筛选及观察者账户的渠道分配包含软删除渠道，保留渠道的租户可见性过滤；观察者关联也包含软删除渠道，以便回显和保留已有分配。

物流批量上传支持 `order_no`（系统订单号）或 `merchant_order_no`（商户订单号）至少一项，加 `logistics_company`、`tracking_number` 的三列 CSV / XLSX / XLS 文件，无需其余模板列。逐行匹配限定任务所属商户及 `paidUnshipped()` 范围；同时填写两种订单号时取交集，必须指向同一订单。发货时间留空仍按文件上传时间记录。商户订单号原文保存在导入明细，后台可查看、搜索，失败行导出保留该字段供修正后重传；不改变商户 API 或商城插件物流协议。

API 文档页覆盖创建订单、查询订单、上传物流、商户网站物流回传，并补齐共用签名、支付结果通知、状态与错误码。两种语言分别由 `api_docs_v1.php`、`api_docs_v2.php` 保存版本独立的接口正文，`api_docs.php` 只保存共享文案、签名及参考附录，按执行代码与 [API 手册](../doc/api.md) 同步维护。语言按钮右侧的版本按钮切换 `?version=1.0|2.0`，省略参数打开最新 2.0，未知或非字符串版本返回 404；1.0 不显示组合付款内容，2.0 的普通单和组合单示例均使用 V2 通知。两种语言与版本的章节锚点保持一致，切换保留语言、版本及当前章节，不改变后台会话语言或支付配置。首页、应用列表及创建/编辑表单仍使用默认文档入口。`ApiDocumentationReferenceService` 为两版只读取 `exchange.supported_currencies` 与 `order.platforms` 两个公开配置，沿用系统配置缓存及清除机制动态展示列表。币种列表是部署配置参考，不新增 API 币种枚举校验；原 `order-statuses` 锚点保留，完整状态表位于附录 C。

商户网站物流回传由应用的 `is_shipment_sync_enabled` 开关与完整 HTTPS `shipment_sync_url` 配置，默认关闭；地址保留路径和 query，发送时读取该应用当前地址及 `app_id` / `api_key`，复用 `SignatureCanonicalizer`。`OrderShippingService::record()` 在物流保存后调用 `MerchantShipmentSyncService`，新增独立物流快照并提交后派发 `SyncMerchantShipmentJob`。本地改单仍覆盖 `order_shippings`；已有待发、待重试或暂停的旧版本标为 `superseded`，只尝试最新物流。历史物流不自动回填，具备订单查看、物流权限及租户访问权限的用户可在订单详情手动推送当前物流。

应用表单的回传地址提供“检测地址”按钮，使用当前输入的完整 URL 发起不带应用凭证和业务数据的 HEAD 请求，复用公网 DNS 校验及固定 IP 连接，禁止跟随重定向。检测不保存应用、不创建物流记录，只展示连通性和 HTTP 状态；401/403/405 等不能证明带签名 POST 可用，实际回传仍在订单详情手动验证。

回传成功要求 HTTP 200 且 JSON `code = 0`。网络异常、429、5xx 含首次最多尝试 5 次，间隔 30 秒、5 分钟、30 分钟、1 小时；其他响应直接终止。`order_shipment_syncs` 与 `order_shipment_sync_attempts` 保留物流快照、请求及响应结果，开关关闭时暂停待发任务，调度回收超过两分钟的 `processing` 任务。终败 Telegram 按商户每组最多 5 笔合并，发送失败或限流保留提醒待办并冷却 5 分钟，按提醒到期时间扫描；商户没有可用机器人时标记 `unavailable`，保留回传失败记录。该链路不改变支付插件的 `sync_*` 或物流 Provider 轨迹字段；外部接收协议见 [API 手册](../doc/api.md#外部物流回传协议附件-v11)。

物流模板与观察者订单导出使用 XLSX，共用 `XlsxExport` 按行写出。除订单金额外，所有单元格均显式保存为文本并设置文本格式，保留纯数字编号、前导零、长物流号和公式样式文本的原值；金额为数值单元格并显示两位小数。物流模板的空物流号等填写格同样设为文本，商户保留 XLSX 和单元格格式填写后可直接上传；旧 CSV/XLS 导入仍兼容。物流模板受单表容量限制，超过 1,048,574 笔订单时不生成下载文件，并提示缩小筛选范围，以免上传仅读首表时遗漏记录。查询继续分批读取，导出格式不改变商户/观察者范围或金额口径。订单列表的物流模板按当前导出账号选择列：商户省略 `payment_method_name`，商户级管理员和超级管理员输出支付方式的 `method_name`，包含可见的软删除渠道；关联名称缺失时留空。导出服务接收明确的账号参数并重新读取身份、启用状态及导出权限，未传账号默认省略支付方式列。表头、说明行和金额列索引同步调整，移除列后的模板仍可填写并上传。见 [D-70](decisions.md#d-70-订单导出按账号类型控制支付方式列)。

观察者订单使用 `ObserverOrderStatus` 统一状态口径：`paid/pending_settlement/shipped/completed` 展示为支付成功（`paid` 即待发货），`refunded/partially_refunded` 归并退款，`disputing/dispute_review` 归并争议中，拒付独立；其他状态在查询入口排除，列表、详情及导出一致。

列表按所属代理、商户名称、系统单号、商户单号、渠道单号、支付方式、状态、发货状态、交易金额、美金金额、入账金额、创建时间排列，不显示查看按钮；详情路由保留。发货状态复用普通订单的 `OrderResource::shippingInfoColumn()` 及只读物流弹窗：没有有效物流记录时显示未发货并禁用点击；已有记录显示运单号，颜色表示同步状态，点击可查看物流公司、单号、追踪链接、发货时间、同步信息、操作人及备注。观察者预加载 `shipping.operator`，弹窗记录仍由当前观察者表查询解析，保留渠道及可见状态限制。

代理读取订单商户的 `owner`，无归属时显示平台直管；代理及商户筛选选项只来自当前观察者可见订单。筛选按代理、商户、开始日期、结束日期、支付方式、三种单号、交易金额、客户邮箱、订单状态、发货状态排列，桌面每行四项；日期包含起止当天。`ObserverOrderQueryService` 使用 bcmath 反推原金额区间，交易金额按观察者已折算、截断到两位的显示值精确筛选，零比例仅匹配零值。

`ObserverOrderExportService` 流式导出当前筛选/搜索命中的全部记录，重新限定观察者授权渠道及可见状态；导出订单编号、商户归属、金额及创建时间，追加客户邮箱、币种和物流单号。三项金额均沿用账户显示比例，法币入账读取 `settlement_amount`，缺失快照及链上入账留空，不混入真实加密财务数据。

订单状态颜色由 `OrderStatusColor` 统一读取系统配置 `order.status_colors`（`json` 类型、`order` 分组）。普通订单列表与详情、客服查询、观察者列表与详情均按原始订单状态取色；观察者归并文案不参与配色。公开收款结果页的订单状态文字使用同一配置及调色板的 `600` 色阶。超级管理员在系统配置中直接编辑 JSON 对象，键为现有订单状态，值限于 `gray/primary/success/info/warning/danger`，允许部分覆盖或空对象；默认沿用普通订单列表配色，缺失或无效配置回退默认，未知状态为灰色。保存立即清除对应缓存；数据迁移和 Seeder 仅补齐缺失配置，不覆盖已保存颜色，数据迁移回滚保留配置。采购订单页面独立展示。

收款链接 `auto_redirect` 默认开启，提交后自动跳转到 `pay_url`；关闭时跳转到 `/c/{slug}/payment` 展示付款地址。展示页按 Host、启用状态、会话订单 ID 及订单所属商户/链接校验，刷新不重复建单。

收款页地址由 `CheckoutAddress` 按国家整理为 PayPal 地址语义：`state` 对应 `admin_area_1`，`city` 对应城镇 `admin_area_2`。Google 自动填充与服务端共用省州映射表；FormRequest 归一化并校验，`CheckoutLinkOrderService` 再检查省州值，后续沿用插件原有 `state`/`city` 协议。国家限制、字段来源及数据更新约定见 [收款链接手册](../doc/checkout-link.md#地址字段与-paypal-rest)。

支付方式新增、编辑表单将“名称、标识、展示名称”排为同一行，界面将 `method_code` 称为“标识”。标识支持大小写英文字母、数字和下划线；新增时根据名称自动生成小写标识并保留数字，中文转拼音，截取最多 50 个字符；手动修改后保留自定义值。新建或主动修改标识时执行格式及原有全局唯一校验，软删除标识仍可复用。编辑既有渠道时，修改名称保留原标识，历史格式未变更也可保存，以兼容现有商户对接；数据库字段与商户 API 的 `payment_method_key` 协议不变。回归见 [PaymentMethodIdentifierTest](../tests/Feature/Filament/PaymentMethodIdentifierTest.php)。

## 3. 下单链路

主要入口：[OrderCreationService.php](../app/Services/OrderCreationService.php)。

[商户建单请求](../app/Http/Requests/Api/CreateOrderRequest.php)验签后从 JSON 读取收货地址。邮编选填，各国统一限制为最长 20 个字符的字符串。[ShippingAddress](../app/Support/ShippingAddress.php) 校验美加地址的两位州省或地区代码。商户 API 跳过邮编格式校验，收款链接和手工下单保留原有规则。地址不合法时，API 在选渠道和落库前返回字段级 422。服务层按订单来源复核地址，组合子单继承父单来源及快照，补建付款链接使用原单来源及地址。拒绝时不调用网关，不累计渠道失败次数。见 [D-133](decisions.md#d-133-商户-api-取消美加邮编格式校验)。

商城 API 的可选 `customer_ip` 只从签名 JSON 读取，作为独立订单快照保存；组合付款父单与子单共享首单地址。法币有值才透传到收款站的 `/pay`，后台详情按原商户权限且仅有值时显示，不进查询响应、通知或公开收银台。详情见 [D-72](decisions.md#d-72-商城结账客户-ip-透传)。

1. 对 `merchant_id + merchant_order_no` 加缓存锁。查到旧单时比较币种与原始请求金额（`original_amount`，历史单回退 `amount`）；冲突拒绝，匹配则复用本地订单。已有 `pay_url`、已收款或不处于 `pending/failed` 时直接返回；只有无链接且未收款的 `pending/failed` 订单可沿用原渠道补建。普通及指定渠道重提均重新检查原渠道，不另选通道，详见下文。
2. 校验 `amount = subtotal + shipping_fee - discount + tax`，公式容差由 `Order::AMOUNT_TOLERANCE` 定义（当前 0.01）；商品明细按两位小数核对小计。
3. 商户 API 可在签名 JSON 中用 `auto_discount` 覆盖本单开关，未传或为空时与其他入口一样使用应用设置。首次建单先校验原始金额，再随机减免并保存原价与折扣快照。组合付款仅父单折扣一次。实际发生减免时，[OrderApiPayload](../app/Services/OrderApiPayload.php) 为建单、查单、通知提供一致的金额。回跳域名规则见 [D-05](decisions.md#d-05-下单域名策略)。
4. 校验支付组归属且启用。普通路径经 `PaymentService` 筛选风控后，按当天渠道已成交金额除以组内权重升序排列，选择第一名。负载相同先选权重较大的渠道，仍相同则选 ID 较小的渠道。指定 `payment_method_key` 的路径跳过组内路由与限额检查，但仍检查渠道可用范围、启用状态和三个回跳 URL 的渠道域名，并且不自动切换渠道。
5. 通过 `PaymentMethod::configurationForMerchant()` 优先使用商户与渠道的独立财务配置；手续费和保证金空值继承渠道默认值，结算模式/周期空值继承商户默认值。百分比手续费与 `settlement_amount` 保留两位小数并舍去千分位；手续费超过 USD 金额拒单。在数据库事务内写订单、原始商品明细，以及结算模式/周期、保证金比例/天数、退款与拒付手续费快照。旧订单的 `settlement_mode` 为 NULL，沿用原规则，不追溯重算。
6. 仅指定法币渠道的新单在本地落库后触发 `DesignatedOrderCreated`。虚拟币订单跳过[源网站建单提醒](decisions.md#d-144-源网站建单提醒仅限指定法币渠道)，仍保留指定渠道的首次付款成功提醒。法币订单随后准备匹配商品并调用插件 `/pay`，回填 `pay_url`、`wp_order_id`。网关建单或明确的商品准备失败（`OrderItemPreparationException`）后，当前请求立即停止，返回“建单失败，请重试”，不再尝试其他渠道；本地订单和已锁定的渠道、财务快照保留。同渠道的 HTTP 连接重试沿用原配置；若失败期间已取得付款链接或已收款，则返回最新订单，不覆盖已有结果。首次选渠道仍跳过手续费超过订单金额的候选。
7. 是否派发付款链接邮件由调用方决定，Service 仅保存意图。API 重试补单后的发信行为由 `OrderCreateRetryMailTest` 覆盖。

付款链接邮件的发件人、驱动和凭证统一读取订单所属商户的 `Application`，由应用编辑页顶部“邮件发送”配置，受应用 `is_order_email_enabled` 开关控制。应用未配置完整时记录发送失败，不使用支付方式历史账号或平台默认账号。邮件正文在应用表单配置，留空使用系统默认模板；支付方式不再提供发信账号或正文配置，也不读取其历史邮件模板。已有仅配置在支付方式上的邮件设置需在对应应用重新配置，不自动跨应用复制，详见 [D-21](decisions.md#d-21-付款链接邮件统一使用应用发信配置)。

失败后再次提交同商户订单号时，按订单已保存的支付组、指定渠道标记和回跳 URL 决定校验方式，不采用新请求的 `group_key` / `payment_method_key` 改变原模式。原渠道必须仍启用、未软删除且商户有权使用；普通路由还要求原支付组有效、渠道仍在组内且通过当前风控，失效返回 `NO_AVAILABLE_PAYMENT_METHOD`，即使其他渠道可用也不切换。指定渠道按保存的原 ID 重新校验授权、启用/软删除状态及三个回跳 URL，失效返回 `PAYMENT_METHOD_NOT_AVAILABLE`，域名不符返回 `PAYMENT_METHOD_DOMAIN_MISMATCH`，仍保留其跳过普通组内风控的语义。

重试保留同一本地订单、`order_no`、商户单号、付款 token、原渠道、原远端引用、财务快照、原始商品、应付金额、汇率和首次自动折扣；CREATE/COPY 继续复用此前已创建的商品，不因重提切换站点或重新计算金融快照。历史 `payment_method_id` 为空时只补齐同一渠道的关联，不改写引用或快照。`Order::gatewayOrderReference()` 对 NULL 回退本地 `order_no`；支付创建、主动查询、日志及支付插件物流同步使用该引用，商户网站物流回传仍使用原 `merchant_order_no`。普通新单的首次选路见 [D-84](decisions.md#d-84-普通支付组按最低成交负载选取渠道)，失败和重试规则见 [D-24](decisions.md#d-24-网关建单失败立即返回与原渠道重试)。

保留历史渠道切换产生的网关引用、来源日志和迟到结果校验，旧尝试回调/查询不能改变当前尝试的状态及账务；本次及后续同单号重试不生成新的渠道尝试引用。同渠道恢复依赖插件对同一 `s_order_id` 的幂等处理，不把本地锁或引用校验描述成全链路绝无重复支付的保证。

`PaymentGatewayService::createPayment()` 最终失败时（包括业务错误、连接重试耗尽、异常响应和缺少付款链接），根据 `OrderCreationService` 传入的本地订单派发 `PaymentLinkCreationFailed`。现有 `SendTelegramNotification` 队列监听器将脱敏后的原因、错误码、订单号/商户单号、金额和渠道信息按通道当前归属发送。每次调用最终失败仅派发一次，通知异常不覆盖原异常，本地订单继续支持幂等补建；没有可信订单上下文时只记跳过日志，不按全局订单号猜测上下文。进入 `createPayment()` 前的渠道/商品准备异常不在此事件范围。

连续建单失败保护由 `OrderCreationService::createPayment()` 调用 [PaymentMethodFailureService](../app/Services/PaymentMethodFailureService.php) 的 `recordFailure()` / `recordSuccess()` 统一记录：网关建单或明确的商品准备最终失败时，针对当前渠道累计一次 `consecutive_failed_times`；一次创建内部的多次 HTTP 连接重试只计一次。成功保存有效 `pay_url` 才清零；已有链接的幂等命中、金额/授权校验或风控拒绝既不计数也不清零。计数按支付方式 ID 跨商户持久化，事务中先锁原订单、再锁渠道，核对原商户、当前渠道/引用及收款/链接状态，过期结果不计入其他尝试。直接调用底层网关客户端的工具操作不在该统计入口内。

系统配置 `payment.max_failed_times` 默认 5，渠道 `max_failed_times` 可单独设置大于等于 1 的整数，留空由 `PaymentMethod::maxFailedTimes()` 动态继承当前系统值。连续次数达到有效阈值时将渠道 `is_active` 置为 false；不自动换通道，成功清零也不自动重新启用。仅由启用转为停用时，在计数事务后按通道当前归属发 Telegram；逐次支付链接创建失败也采用相同归属。关闭通知、归属缺失、机器人不可用或发送异常不影响禁用结果，不另选其他接收人。业务阈值仍在支付通道设置中维护，通知页仅控制通知行为，见 [D-25](decisions.md#d-25-渠道连续建单失败达到阈值自动停用) 与 [D-58](decisions.md#d-58-telegram-按业务归属统一管理)。

人工核验渠道恢复后，通过 `PaymentMethod` 模型将停用渠道重新启用（`is_active: false → true`）时，同次保存自动将 `consecutive_failed_times` 清零，开始新一轮计数。普通编辑但启用状态未变时不清零；运行中的成功/失败计数使用 `saveQuietly()`，不触发该模型事件。编辑页只提交主动修改的启用状态，在事务内重新锁定并读取渠道后保存，避免旧页面恢复自动停用状态或重复清掉新计数；保存后同步页面的启用状态。此补充无需新增字段或迁移。

两类明细不可混用：`order_items` 保存商户原始商品，`order_matched_items` 保存发给支付站点的商品。`OrderItemService` 支持 `MATCH`、`VIRTUAL`、`CREATE`、`COPY`；同站点直连优先于模式选择。`CREATE`/`COPY` 需要远端真实商品 ID，因此下单过程同步建品。

[订单详情](../app/Filament/Resources/OrderResource/Pages/ViewOrder.php)中的「商品明细」和「匹配商品明细」仅对启用的系统超级管理员开放。商户管理员和代理即使有 `orders.view` 权限，也不能查看这两张表。[两张表共用的权限检查](../app/Filament/Resources/OrderResource/RelationManagers/OrderItemDetailsRelationManager.php)覆盖标签展示、首次加载及后续请求。没有匹配记录时隐藏「匹配商品明细」。

同一商户订单号的建单锁租期至少为 `payment_gateway.creation_lock_seconds`（默认 600 秒），并按单渠道 HTTP 重试及原始商品条数的同步建品超时预算向上调整，不再读取 `failover_max_attempts`。写入链接时仍以订单行锁核对当前远端引用和渠道。负载按支付方式 ID 汇总系统时区当天曾支付成功的订单成交额，跨商户、跨组计算。日/月累计金额及当日笔数也只计曾支付成功的订单。候选资格和排序相同时，连续普通新单会选择同一渠道。

链上渠道使用同一选路与幂等入口，只有全部链上运行开关开启时才加入候选。指定链上渠道仍限定商户授权，三个回跳地址改与订单应用 `website` 比对；指定法币渠道继续比对渠道 `domain`。组内不同资产不会在付款页再切换，建议按网络／资产配置独立支付组。链上订单 `exchange_rate = original_exchange_rate`，汇损字段为零，`converted_amount` 为原汇率 USD 参考值；法币手续费／净额字段为零且 `settlement_mode=NULL`，真正费用和净额在链上请求与账本。

链上收款地址由服务端从专用接收分支的扩展公钥本地派生。地址分配服务先预留索引，再用该分配的快照核对钱包恢复地址 0、1，最后生成订单地址。五类支付方式共用此流程。行情、链头、订阅及链上核验继续使用 Tatum。[地址派生服务](../app/Services/CryptoAddressDerivationService.php) · [D-90](decisions.md#d-90-服务器本地派生链上收款地址)

`/payment/{token}` 的链上页面验证平台 Host 与链接有效期，已付款仍可显示结果。`GET /payment/{token}/crypto` 只读状态；同路径 POST 经 CSRF 与独立 token/IP 限流提交 `open` 或 `requote`，必须携带当前 `request_id`。`crypto_checkouts` 保存不可改写费率快照、当前请求和可恢复进度；`crypto:prepare-checkouts` 每十秒分批执行。BTC、LTC、ETH、ERC20 和 TRC20 新分配的地址在派生前冻结区块高度和哈希，TRON 同时冻结毫秒时间。先建立并核实订阅，再从派生区块（含）补查到订阅后的链头。首次创建结果不明时按原回调地址查询远端订阅。恢复已有地址先补查监听空档。展示地址前需要所有历史请求补查完整、远端订阅健康、交接补查完成且无款项冲突。页面不输出 xpub、配置或提供商凭证。见 [D-91](decisions.md#d-91-五类链上收款共用一次订阅交接补查)。

## 4. 支付状态与账务

### 拒付预警

平台统一接收服务商的预警，按驱动注册回调协议。WeTech 的 Ethoca 预警、反馈和注册状态，以及 RDR 普通预警和注册状态共用 POST 回调。路由见 [独立回调路由](../routes/chargeback-webhooks.php)，由 [ChargebackAlertDrivers](../app/Services/ChargebackAlerts/ChargebackAlertDrivers.php) 解析服务商，每个驱动单独识别账户、验签、解析并返回确认。扩展其他服务商时注册新驱动，主动补查和提交反馈为可选接口。

[账户配置](../app/Filament/Resources/ChargebackProviderAccounts/ChargebackProviderAccountResource.php) 保存共享的驱动、环境、数据时区和加密验签凭证。WeTech · Ethoca 与 WeTech · RDR 分别启停，账户总开关控制两者是否实际运行。每项服务都有自己的支付方式绑定面板：Ethoca 按 Descriptor、RDR 按 MID 绑定，点击双栏列表即可选择多个渠道。超管可为平台账户绑定不同管理员名下的法币渠道；商户级管理员限于自己的账户和有权维护的渠道。一个实际收单账号可覆盖原渠道和多个合法副本，按付款时间匹配有效的绑定记录。

[ChargebackAlertMatcher](../app/Services/ChargebackAlerts/ChargebackAlertMatcher.php) 先限于已验签账号、服务类型和收单标识，再核对已付法币订单的交易引用以及原交易金额、币种。组合付款直接按实际支付子单匹配。匹配成功由订单决定商户归属；金额时间近似只列入候选。待匹配、冲突及候选待办由超管核对，已关联记录按商户隔离。后台通过 [预警列表](../app/Filament/Resources/ChargebackAlerts/ChargebackAlertResource.php) 查看详情、关联订单、记录核对和提交 Ethoca 反馈。首次匹配及反馈到期提醒按实际订单商户发送。

预警、处理反馈与订单资金事实分别保存。此批次接收 RDR 普通预警及收费级别更新，Ethoca 反馈仅报告已有处理结果。真实退款执行及 RDR 实时自主决策分别安排后续接入。协议边界和上线步骤见 [D-76](decisions.md#d-76-拒付预警按服务商驱动接入) 与 [WeTech 拒付预警配置](../doc/deployment.md#34-wetech-拒付预警配置)。


[OrderPaymentStatusService](../app/Services/OrderPaymentStatusService.php) 共用 webhook 的 `handle()` 与主动查询的 `queryAndApply()`，负责网关事实、接收审计、重复/乱序保护、首次 `paid_at`/`failed_at`、可靠记账及首次支付通知。[OrderLifecycleService](../app/Services/OrderLifecycleService.php) 根据网关、真实结算、有效物流、退款/拒付及活动审核事件推导本地主状态；后台入口不自行拼装状态机。

当前网关尝试的 webhook 被状态机拦截（保护、冲突、过期等）时，在状态事务释放行锁后主动调用一次 `queryAndApply()`，按查询结果走相同的状态、账务与通知流程。查询结果仍保留时间、版本和网关尝试引用校验，不递归补查；旧尝试回调和正常重复回调不触发补查。查询失败向上传播，webhook 返回失败以便插件重试。

`PendingOrderStatusSyncService` 每分钟扫描全平台最近 48 小时创建、`status = pending` 且 `paid_at` 为空的订单，按创建满 30 分钟、90 分钟两个时点逐笔调用 `queryAndApply()`，每单最多自动补查两次。次数与最近领取时间持久化到订单，查询前用符合到期条件与原次数的原子更新领取；缺凭证、远端失败或未知状态也消耗一次，单轮每单最多一次。第一次已离开待支付状态时不再二查；停机错过时点则在 48 小时内分轮补查，实际执行顺延到下一次扫描，不承诺秒级触发。

法币补偿查询显式排除链上订单，后者由区块链扫描与核验任务负责。查询窗口包含 48 小时及 30/90 分钟边界，排除未来创建数据与软删除订单；分批按 ID 遍历，沿用订单锁定渠道（含系统共享、已停用或软删除渠道）。单笔失败继续，命令最终返回非零并记录调度失败日志；手工查询不占用自动补查次数，网关客户端内部连接重试沿用原配置。日志归档仍由 `OrderEventSyncService` 单独负责。

| 行为 | 当前实现 |
|---|---|
| 支付成功 | 首次确认支付事实时，商户通知及广告转化首次尝试与支付事实、记账待办同事务保存，提交后派发；指定渠道付款提醒按首次支付事件触发。通知 `status` 固定为 `paid`，不依赖当前主状态是否已变待结算或完成。新订单通过可靠待办幂等计入总余额和待结算；历史 `settlement_mode=NULL` 保留旧入账方式，仅本次首次确认收款保存收入待办，不从既有已支付状态补造历史收入 |
| 正常主状态 | 支付后起算：`pending → pending_settlement → completed`；发货后起算：`pending → paid → shipped → completed`。`completed` 仅表示实际结算成功；0 天周期可以在入账或首次发货事务内完成，不等待下一轮扫描 |
| 重复/乱序状态 | 保留当前网关引用匹配，记录标准化接收审计。依据网关 `updated_at` 及本地版本识别过期或冲突结果；不能仅因到达较晚就覆盖。已收款不回退为待支付/失败/取消/过期，首次支付副作用不重复 |
| 主动查询 | 网关 `paid` 确认支付事实，再按实际结算和履约事实推导；已结算不降回 `paid/shipped`，已记账退款/拒付、活动审核不被抹掉。查询期间到达的新回调不能被旧查询结果覆盖；冲突接收记录需由有权限的人员使用后台“查询最新状态”核对，不自动发起全平台补查；商户 `/api/order/query` 始终只读本地 |
| 网关退款与拒付 | 成功的 `payment_refund` 逐笔记账；旧 `refunded` 状态进入明细补查。订单 `confused` 仍映射为拒付并尝试扣款，已存在部分退款时转财务核对。 |
| 网关 `disputing` | 已完成也可进入争议中，暂停本单结算及循环保证金释放；不等同人工冻结审核，不自动重复冻结。胜诉恢复时按最新结算/物流事实恢复正常阶段 |
| 人工 `dispute_review` | 允许待发货、待结算、已发货、已完成、部分退款和网关争议中的合理来源；权限及 TOTP 不变。关闭审核释放该事件冻结并重新推导主状态；仍有网关争议则保持争议，不固定回 `paid`。最终网关退款/拒付不能被活动审核永久吞掉 |
| 物流 | 首次有效物流启动发货模式的周期，使用首次录入时间与支付时间中较晚者；改运单/补发不重启周期。支付后起算保持待结算或完成；已完成仍可补录物流，部分退款/争议等售后状态优先保留 |
| 订单结算 | `OrderSettlement` 保存模式、周期及保证金快照；真实余额划转、结算记录 `settled` 与正常主状态 `completed` 在同一事务落地。仅到期但记账未成功不能显示完成；部分退款主状态不被结算覆盖 |
| 争议暂停 | 结算和保证金释放直接检查活动审核、网关争议和未结清反向待办，不只看主状态。暂停保留原起算/到期时间；解除时已到期可立即或由下轮调度处理 |
| 保证金 | 固定保证金只能从可提现额人工冻结；循环保证金按实际结算剩余净额提取，锁定期从结算时起算，0 天不锁定。订单完成时保证金仍可能未释放，之后继续按独立期限和售后保护处理 |
| 提现 | 新申请占用独立待出款，后台确认放款扣总额与占用，驳回恢复可提现；负可提现时禁止新增提现和确认放款，仍可驳回。旧提现保持原冻结占用方式 |
| 订单事件日志 | `OrderEventSyncService` 拉取插件 `/order-logs` 归档，不驱动支付状态；与 `order_gateway_status_events` 接收审计分开 |

余额写操作集中在 [BalanceService](../app/Services/BalanceService.php)。锁顺序先商户行、再相关订单/业务单据。当前状态事务与退款/拒付账务事务分开，避免反向加锁造成死锁；不可描述为远端状态和本地资金全程原子提交。人工资金动作使用 `FinanceSecurity` 做 TOTP 二次验证。

新单资金反向扣减依次使用本单待结算、本单未释放循环保证金，再由可提现承担；额外手续费直接扣可提现。原交易手续费不返还，不自动挪用固定保证金、其他订单专属资金或待出款。未结算金额耗尽后取消结算；循环保证金抵扣后只释放剩余额。新分类划转写总额为 0 的台账及分类变化，历史流水不回填。

已全额完成退款记账的订单可在详情页使用“退款转拒付（补扣手续费）”，仍需拒付权限与 TOTP。`BalanceService::chargeback()` 在商户→订单锁内重查累计退款，只补扣订单快照中的拒付费，保留退款本金、退款费及结算审计；追加金额为 0 的 `chargeback` 凭证作为防重和待办结清证据。手续费为 0 也保留凭证。网关后续确认拒付时复用同一流程；单独收到退款不会自动转拒付，仅标记全额退款但未完成扣款的订单不放行。统计保留原退款，转换计一笔拒付、拒付新增本金为 0，见 [D-62](decisions.md#d-62-全额退款后转拒付仅补扣拒付费)。

部分退款订单使用“部分退款转拒付”。系统核对真实入账流水、原币退款累计和已扣退款本金；经权限及 TOTP 核验后扣除剩余入账本金和拒付费。已记录的退款和费用保留，参见 [D-78](decisions.md#d-78-逐笔退款按实际入账封顶)。

`OrderAccountingService` 以商户→订单→待办顺序处理可靠记账，失败由 `orders:settle-due` 补偿。新单保留 paid/refund/chargeback 待办；旧单新收到的退款/拒付也保存反向待办，但不补建结算周期或重做历史收入。待办 `merchant_id` 有意无外键，避免在持有订单锁的状态事务内反向请求商户锁；执行前核对商户归属。新结算订单首次直接收到退款/拒付时，在同一账务事务先记录原收入再反向扣减。物流与结算更新在订单锁内重新推导，避免覆盖并发退款；争议回复同样先锁商户，避免外键检查产生反向锁。

反向待办的本金尚未扣足时，暂停该商户的提现申请/确认放款及本单循环保证金释放，避免按旧余额出款；人工补录后按实际本金记录解除限制，调度再核销待办状态。候选扫描先排除暂停项，避免限量扫描被早期暂停记录占满。

[订单列表](../app/Filament/Resources/OrderResource.php)的「退款/拒付记账 → 待处理（阻止提现或放款）」通过 [`Order::blockingWithdrawals()`](../app/Models/Order.php) 复用[出款检查](../app/Services/BalanceService.php)的两项条件。商户有未结清的退款或拒付记账任务，或有待处理、待核对的网关退款凭证，都会暂停出款。筛选不依赖订单主状态，仍显示「待发货」的订单也可能出现在结果中。列表只显示当前账号可见且未删除的订单，软删除不会解除账务限制。

商户自助提现、平台代申请和确认放款被拦截时，[提现提示](../app/Filament/Resources/MerchantWithdrawalResource.php)根据[记账异常](../app/Exceptions/UnsettledReversalException.php)携带的商户 ID 生成「查看相关订单」按钮。仅有权查看该商户订单的账号能看到按钮。点击后在当前面板打开上述筛选，平台人员同时选中目标商户，商户账号沿用 `MerchantScope`。

[订单详情](../app/Filament/Resources/OrderResource/Pages/ViewOrder.php)的「待处理网关退款凭证」栏提供一个核对入口。已全额退款且有匹配记录时，有订单查看和退款权限的平台管理员可点「确认已退款并解除拦截」，核对网关退款号和本地退款记录后输入动态码。[退款凭证服务](../app/Services/GatewayRefundService.php)只关联选中的记录，其他凭证及记账任务仍参与出款检查。部分退款继续使用「核对网关退款」。见 [D-147](decisions.md#d-147-全额退款后核对网关凭证)。

正常阶段和售后事实独立保存：已结算后退款/拒付不撤销原结算审计，部分退款可能耗尽本单净待结算额而使结算记录 `cancelled`，不能据此判定全额退款。人工“直接设为完成”被移除，完成必须来自真实结算；仍可对未支付订单人工标失败。新规则替代 [D-18](decisions.md#d-18-主动查询已支付结果优先于本地状态) 中“查询 `paid` 无条件改主状态”的行为，详见 [D-29](decisions.md#d-29-订单主状态由结算与售后事实统一推导)。

API 创建、查询及上传物流统一保留兼容 `status`（待结算映射为 `paid`），新增 `order_status`、`settlement_status`、`shipping_status`。后台分别展示主状态、真实结算和物流。物流导入与未发货提醒共用 `paidUnshipped()` 判断订单状态和有效物流。Telegram 每日提醒排除软删除订单和[支付后起算的订单](decisions.md#d-96-未发货提醒排除支付后起算的订单)。组合子单通过 `withCompletedCombinedPayment()` 核对[父单已付清](decisions.md#d-97-未发货提醒排除已删除订单并核对组合付款进度)。

部署只增加字段与网关审计表，不批量回填状态、不全量查询网关、不重记历史资金。`settlement_mode=NULL` 的历史单继续原规则，旧人工完成阶段可在收到新事件时保存到 `normal_status` 供争议往返恢复；有真实结算记录的存量单随后续事件或到期结算逐步按新规则收敛。历史被忽略的退款/拒付需单独核对，不凭主状态推断或自动补账。

漏配历史汇损可使用 `orders:recalculate-surcharge`，由 `OrderSurchargeRecalculationService` 明确按商户纠正订单快照，保留历史市场汇率及手续费金额，默认预览，仅 `--apply` 写入。只处理已入账且无反向资金/争议历史的订单，保存新旧快照报告，不修改余额或台账；人工调账差额与统计补算步骤见[操作手册](../doc/order-surcharge-recalculation.md)。

订单管理下的“退款订单”和“拒付订单”是平台、商户共用的只读列表，使用原 `orders.view` 权限及 MerchantScope，详情链接回现有 `ViewOrder`。退款包含部分和全额退款；订单主状态、网关事实或实际拒付凭证任一确认拒付时，优先归入拒付列表，保留退款历史。`OrderAfterSaleService` 统一分类、时间和费用查询，`OrderAfterSaleTable` 复用两种列表配置；退款时间取最后一次成功退款，普通拒付取首次本金凭证时间，退款转拒付按退款时间展示、排序和筛选。详情保留逐次退款及实际拒付手续费，无凭证时显示待记账金额；缺少本地时间时只回退当前网关引用的有效接收审计。统计仍按实际流水时间归日，见 [D-66](decisions.md#d-66-售后订单独立列表与退款转拒付展示时间)。

两个售后列表均提供系统订单号、商户订单号、三方交易号、客户邮箱的独立包含匹配筛选，以及按首次 `orders.paid_at` 的付款成功时间范围。退款列表沿用原退款时间范围；拒付列表同时提供独立退款时间范围和原拒付时间范围，可与文字、商户、应用及支付方式条件叠加。各时间范围按系统时区、精确到秒并包含起止时刻；没有付款时间的历史订单不以创建时间代替。

## 5. 队列和调度

| 队列 | 执行者 | 重试来源 |
|---|---|---|
| `notifications` | `SendOrderNotificationJob` | Job `tries=1`，重试由尝试记录与到期扫描驱动；行锁领取并清空旧重试时间，提交后入队 |
| `payment-links` | `SendPaymentLinkJob` | Job `tries=3`、backoff |
| `default` | `SendTelegramNotification` 队列监听器（含支付链接创建失败提醒） | Worker 配置 |
| `low` | 商品同步、物流导入、支付插件物流同步、商户网站物流回传、17TRACK 注册、广告转化 | 按 Job 定义；商户网站物流回传的 Job `tries=1`，由持久化快照与调度驱动重试；广告转化也由尝试表驱动重试 |

`config/queue.php` 的 Redis `retry_after` 必须大于长任务 Worker timeout。现有 `composer dev` 的默认 `queue:listen` 不能代替订阅全部业务队列的 Worker；启动方式参考部署文档。队列配置的 `after_commit` 当前为 false，新增事务内派发时要明确提交时机。

以下按 [routes/console.php](../routes/console.php) 核对：

| 命令 | 频率 |
|---|---|
| `exchange:fetch` | 每小时 |
| `db:backup:upload` | 每 6 小时 |
| `wallet:sync` | 每十分钟按节点复核本地签名包，配置公钥后启用 |
| `wallet:prune-uploads`（调度回调） | 每小时清理超过两小时无写入的上传临时文件，跳过正在写入的目录 |
| `wallet:preflight --deployed` | 主网功能或授权范围启用时每十五分钟执行部署预检 |
| `order-events:sync` | 每分钟，防重叠 |
| `orders:sync-pending-status` | 每分钟扫描，防重叠；最近 48 小时待支付订单在创建满 30/90 分钟各补查一次，最多两次 |
| `combined-orders:expire` | 每分钟，防重叠；停止到期父单的新付款，不取消或释放未决远端支付 |
| `order-notifications:process-due` | 每分钟，防重叠 |
| `crypto:prepare-checkouts --limit=5` | 每十秒后台处理付款准备、重开和显式重新报价，默认关闭，按订单加锁。首次失败后最多重试 3 次，耗尽后停止该单的付款准备。见 [D-89](decisions.md#d-89-每单链上付款准备最多重试三次) |
| `crypto:maintain-subscriptions --limit=5` | 每分钟、后台、防重叠／多调度节点互斥；默认关闭，订阅代次锁和接管条件仍独立校验 |
| `crypto:verify-receipts --limit=25` | 默认关闭。每分钟按网络链头唤醒达到目标高度的交易，并消费到期收件。同请求同交易合并核验，正常等确认可跨天，无法核实的线索按预算转审核 |
| `crypto:check-addresses --limit=1000` | 每 3 小时派发退订 +72／+168 小时的订单地址补查；default 队列分页执行，失败最多 3 次；`--initialize` 仅补旧数据计划 |
| `crypto:scan-history {network} --merchant=ID --request=ID --limit=100` | 仅供定点排障，按地址查询；不再自动调度，必须指定商户和付款请求 |
| `crypto:settle-payments --limit=100` | 每分钟后台处理入账待办；完整覆盖＋核验后原子提交余额／订单／通知，默认关闭 |
| `merchant-shipments:process-due` | 每分钟，后台执行、防重叠；投递到期商户物流回传、回收两分钟处理超时任务、合并失败 Telegram 提醒 |
| `ad-conversions:process-due` | 每分钟，防重叠 |
| `order-disputes:close-due`、`order-disputes:send-reminders` | 各每 5 分钟，防重叠；提醒提前小时数和开关由 Telegram 通知配置读取（默认 24 小时） |
| `chargeback-alerts:process` | 每分钟，后台及单节点，处理到期匹配、Ethoca 反馈与商户提醒 |
| `chargeback-alerts:sync` | 每分钟检查到期账户，后台及单节点，按持久分页进度补查预警及注册状态 |
| `fund-freezes:release-due` | 每 10 秒，后台执行、防重叠；默认每次最多 500 条 |
| `orders:settle-due` | 每 10 秒，后台执行、防重叠；补偿记账、启动发货周期、到期结算，每类默认最多 500 条 |
| `order-stats:aggregate --days=8` | 每天 02:00，防重叠 |
| `order-stats:aggregate --days=2` | 每 3 小时，防重叠 |
| `checkout:check-cloudflare-ips` | 每周一 09:00 |
| `checkout:sync-domains` | 每 15 分钟，防重叠 |
| `logistics-imports:prune` | 每天 03:10，防重叠 |
| `logistics-tracking:reflag-anomalies` | 每天 06:00，防重叠；按供应商状态和系统配置天数重算物流异常，含已有异常以支持阈值放宽后恢复；仅 false→true 且启用门闩通过时主动查一次，确认异常后排队 Telegram 提醒 |
| `orders:notify-unshipped-overdue` | 每分钟读取通知配置，按系统时区在指定时刻执行，防重叠且单节点。默认每天 10:00 汇总支付满 10 天仍未发货的订单，排除软删除、支付后起算及组合父单未付清的订单。时间、天数和开关可配置，物流跟踪开关不影响提醒 |

## 6. 按任务定位

钱包接入回归覆盖[配置包校验](../tests/Feature/CryptoWalletPackageTest.php)、[导入和原绑定保护](../tests/Feature/Filament/CryptoWalletImportTest.php)、[权限与设备撤销](../tests/Feature/Filament/CryptoWalletAccessActionTest.php)、[平台渠道分配与下单](../tests/Feature/CryptoOrderCreationTest.php)、[收款与归集预检](../tests/Feature/WalletPreflightTest.php)、[多商户隔离、设备签名与归集核查](../tests/Feature/CryptoWalletSyncTest.php)。桌面归集见[归属与重启恢复](../wallet/test/manual-sweeps.test.ts)、[交易签名](../wallet/test/utxo-sign.test.ts)、[模拟节点](../wallet/test/utxo-node.test.ts)和[独立签名进程](../wallet/test/sweep.e2e.ts)。

内置更新回归见[正式版与开发版隔离](../tests/Feature/SyncWalletReleaseTest.php)、[设备鉴权与下载](../tests/Feature/CryptoWalletSyncTest.php)、[客户端验签](../wallet/test/update-download.test.ts)、[确认与等待](../wallet/test/updates.test.ts)和[安装交接](../wallet/test/update-installer.test.ts)。

物流异常统一在 `LogisticsTrackingSyncService` 判定：`Exception` / `DeliveryFailure` / `Expired` 立即标异常；未签收超时与轨迹无更新分别读取系统配置 `logistics_tracking.no_delivery_days` / `logistics_tracking.stale_days`（默认 15 / 5 天，按连续 24 小时计算）。无事件时从发货时间计算轨迹陈旧；当前 `Delivered` 清除异常。保存时锁定当前商户的运单，避免重复回调重复提醒，并拒绝换号后的旧查询结果。换号清空旧 Provider 轨迹、签收、查询及异常字段，同号编辑保留。

异常从 false→true 时提交后派发 `LogisticsAnomalyDetected`，由独立队列监听器向订单商户的 Telegram Bot 提醒，消息包含订单号、商户单号、运单号、状态及原因。正常恢复后再次异常可重新通知；同一异常持续期间不重复派发。消息使用触发时的阈值快照，动态内容截断并 HTML 转义；缺失/禁用 Bot 跳过，限流或发送失败每 60 秒重试，最长 24 小时，不影响物流落库。规则见 [D-26](decisions.md#d-26-物流异常统一判定可配置阈值与商户提醒)。

仪表盘 `AdminDashboard` 使用当天、昨天、近 7 天、近 30 天、本月、上月快捷页签，自定义区间通过弹窗确认后应用。统计按系统时区包含首尾日期，近 7/30 天含当天，本月截至当天。超级管理员可按代理（商户当前所属管理员）、商户、应用、支付方式筛选，商户级管理员从商户开始，普通商户从应用开始。下级选项随上级收窄，变更上级清空下级，切换周期或报表页签保留已选筛选。`DashboardService` 在登录账号的商户范围内读取 `order_daily_stats`，订单卡片、成功率、趋势、排名和明细共用筛选。

首页默认打开“数据统计”页签展示总览和图表，其后依次显示当前账号有权查看的代理统计、商户统计、应用统计和支付统计。具备 `orders.view` 的账号可查看应用与支付统计，平台账号另可查看商户统计，超级管理员还可查看按商户当前归属分组的代理统计。页面只挂载当前页签的组件。旧订单统计页地址保留。见 [D-69](decisions.md#d-69-仪表盘统一筛选与统计明细)。

超级管理员首页默认近 30 天，重置时清除维度筛选并恢复近 30 天。超级管理员的总览和分组报表只读当前统计版本已完成汇总的日期，真实零值与待汇总在趋势图中分开显示。指标对比使用紧邻的等长上期，按位置匹配日期，成对排除当天和任一侧未汇总的日期。

超级管理员和商户级管理员首页都展示商户成交额排行和支付方式排行。商户级管理员默认看当天，排行与其余统计组件共用筛选和名下商户范围，共用渠道也只汇总名下商户的订单。普通商户首页展示支付方式使用占比。支付方式排行按渠道 ID 分组，可切换成功笔数、成交额和失败笔数。失败率使用失败订单除以已支付与未支付终态订单之和。支付方式排行优先显示展示名称，留空时使用后台名称。商户级管理员固定看到入榜渠道的标识，超级管理员在后台名称重复时看到标识。具备 `orders.view` 的平台账号可保留当前筛选进入对应统计页签。

商户级管理员的四张首页指标卡使用与超级管理员相同的展示和上期对比口径，数值与对比均受当前筛选和名下商户范围限制。具备 `orders.view` 时，可查看相应订单明细，明细按当前筛选查实时订单。超级管理员和商户级管理员的「支付统计」按渠道配置展示所属商户或归属管理员，渠道归属通过当前账号可见的支付方式读取。

新统计列和执行记录版本见 [数据库口径](database.md#6-汇率与统计派生数据)。`OrderStatsRun::CURRENT_METRICS_VERSION` 区分新版完整统计与旧版执行记录；缺失或旧版日期在仪表盘和订单统计页提示需重算，零交易但已按新版统计的日期不误报。定时聚合仍每 3 小时重算近两天；具有 `orders.view` 的账号在首页所选区间仅为系统时区今天时，可点击「实时更新数据」重算当天所有维度的订单汇总。重算后保留筛选和报表页签，数据仍按账号权限展示；不写订单或账务。手动和定时重算共用按日锁。历史范围通过现有 `order-stats:aggregate --date=...` / `--days=...` 或订单统计页刷新动作重算，页面切换不写统计表。

商户登录且具有 `finance.view` 时，`MerchantBalanceOverview` 展示当前商户总余额、可提现、待结算、待出款、保证金/冻结；余额不受交易时间条件影响。组件每次请求重新鉴权并按登录账号的商户查询，不能由 `pageFilters` 指定其他商户；复用 `Merchant` 的余额分类方法，保留旧提现占用的读时分类。平台账号不展示此单商户余额组件，无权限的直接 Livewire 请求也会拒绝。

以下完整路径以仓库根目录为基准；同一表格单元内的后续文件省略相同目录前缀。

| 任务 | 首先阅读 | 现有测试入口 |
|---|---|---|
| 下单、幂等、原渠道重试、邮件补发 | `app/Http/Controllers/Api/OrderController.php`、`app/Services/OrderCreationService.php`、`app/Services/ManualOrderService.php` | `tests/Feature/OrderCreationFailoverTest.php`、`OrderCreateRetryMailTest.php`、`DesignatedOrderTelegramNotificationTest.php` |
| 路由与限额 | `app/Services/PaymentService.php`、`app/Models/PaymentMethod.php`、`app/Models/PaymentGroup.php` | `tests/Feature/PaymentRoutingTest.php`、`PaymentRiskPaidAtTest.php` |
| 连续建单失败与自动停用 | `app/Services/PaymentMethodFailureService.php`、`OrderCreationService.php`、`app/Models/PaymentMethod.php`、`database/seeders/PaymentFailureSettingsSeeder.php` | `tests/Feature/PaymentMethodCreationFailureTest.php`、`PaymentFailureSettingsTest.php` |
| 退款、拒付、账务 | `app/Services/OrderPaymentStatusService.php`、`app/Services/BalanceService.php` | `tests/Feature/GatewayRefundChargebackTest.php`、`OrderLifecycleTest.php`、`OrderStatusApiCompatibilityTest.php`、`tests/Feature/Filament/OrderLifecycleActionsTest.php` |
| 退款/拒付列表、售后时间与费用展示 | `app/Services/OrderAfterSaleService.php`、`app/Filament/Support/OrderAfterSaleTable.php`、`app/Filament/Resources/OrderResource/Pages/ViewOrder.php` | `tests/Feature/OrderAfterSaleDisplayTest.php` |
| 商户费率、结算和保证金 | `MerchantPaymentSettingsService`、`OrderAccountingService`、`OrderLifecycleService`、`BalanceService`、`OrderSettlement` | `MerchantPaymentSettingsTest`、`OrderSettlementBalanceTest`、`OrderAccountingRecoveryTest`、`Filament/OrderSettlementResourceTest` |
| 商户支付渠道授权 | `MerchantResource/Pages/EditMerchant`、`MerchantPaymentMethodAssignmentService`、`MerchantPaymentMethod` | `Filament/MerchantPaymentMethodAssignmentTest`、`MerchantPaymentDefaultsAssignmentTest` |
| 支付组成员和权重 | `PaymentGroupResource`、`PaymentGroupResource/RelationManagers/PaymentMethodsRelationManager`、`PaymentGroupMethodService` | `Filament/PaymentGroupMethodManagementTest`、`Filament/PaymentGroupLoadSnapshotTest`、`PaymentRoutingTest` |
| 历史订单漏配汇损补算 | `app/Console/Commands/RecalculateOrderSurcharge.php`、`app/Services/OrderSurchargeRecalculationService.php`、[操作手册](../doc/order-surcharge-recalculation.md) | `tests/Feature/RecalculateOrderSurchargeTest.php` |
| 统计 | `app/Services/OrderStatsAggregator.php`、`OrderStatsQueryService.php`、`DashboardService.php` | `tests/Feature/OrderStatsAggregatorTest.php`、`DashboardOrderStatsAlignmentTest.php`、`tests/Feature/Filament/OrderStatsPageTest.php` |
| 收款链接和域名 | `app/Services/Checkout/`、`app/Http/Controllers/CheckoutLinkController.php`、`app/Models/CheckoutLink.php` | `tests/Feature/CheckoutLinkTest.php`、`tests/Feature/Filament/CheckoutLinkFormTest.php`、`MerchantDomainResourceTest.php` |
| 物流与争议附件 | `app/Services/OrderShippingService.php`、`OrderDisputeService.php`、`app/Observers/OrderShippingObserver.php` | `tests/Feature/OrderShippingRecordTest.php`、`LogisticsTemplateTest.php`、`DisputeAttachmentTest.php` |
| 商户网站物流回传 | `app/Services/MerchantShipmentSyncService.php`、`app/Jobs/SyncMerchantShipmentJob.php`、`app/Models/OrderShipmentSync.php`、`OrderShipmentSyncAttempt.php`、`app/Console/Commands/ProcessMerchantShipmentSyncs.php`；应用配置和订单详情 | `tests/Feature/MerchantShipmentSyncTest.php`、`tests/Feature/Filament/MerchantShipmentSyncSettingsTest.php` |
| 物流轨迹跟踪 / 异常 / 未发货 TG | `app/Services/LogisticsTracking/`、`LogisticsTrackingWebhookController`、`RegisterLogisticsTrackingJob`、`MerchantLogisticsTrackingSetting`、`ServiceSettings`、`logistics-tracking:reflag-anomalies` / `orders:notify-unshipped-overdue`；系统 `available_drivers` 枚举；商户自选驱动+base_url+密钥；Webhook `POST /api/webhooks/logistics-tracking/{driver}/{webhookToken}`；无历史回填 | `tests/Feature/SeventeenTrackWebhookTest.php`、`SeventeenTrackAnomalyAndUnshippedTest.php`、`tests/Feature/Filament/ServiceSettingsTest.php`、`LogisticsTrackingSettingsAccessTest.php` |
| 权限、面板和用户 | `app/Models/User.php`、`app/Models/Observer.php`、`app/Models/Scopes/MerchantScope.php`、`app/Support/Permissions.php`、相关 Resource | 按功能选择 `tests/Feature/Filament/`，补充真实越权边界的断言 |
| 支付方式进货单 | `app/Services/PurchaseOrderService.php`、`app/Filament/Support/GeneratePurchaseOrderAction.php`、`app/Filament/Resources/PaymentMethodResource/RelationManagers/PurchaseOrdersRelationManager.php`、`app/Http/Controllers/PurchaseOrderController.php`、`resources/views/purchase-orders/show.blade.php`、`resources/views/purchase-orders/details/show.blade.php` | `tests/Feature/PurchaseOrderTest.php`、`tests/Feature/PurchaseOrderDocumentTest.php`、`tests/Feature/PurchaseOrderDetailsTest.php`、`tests/Feature/PurchaseOrderPerksTest.php`、`tests/Feature/Filament/PaymentMethodPurchaseOrdersTest.php` |

这些是现有测试入口，不代表对应模块已完整覆盖或本次已运行测试。

## 付款链接有效期

[付款链接期限](../app/Support/PaymentLinkExpiry.php)按 `payment_link.expire_days` 计算，默认 7 天，0 表示不按时间失效。普通法币和链上订单访问时读取当前配置，已删除订单无法通过原链接访问。组合父单保存建单时的截止时间。虚拟币报价、组合付款报价和外部网关会话保留各自期限。详见 [D-141](decisions.md#d-141-付款链接允许永不过期)。

## 组合付款链路（2026-11-13，当前工作区）

组合付款启用权限独立于普通支付组管理权限：只有启用的超级管理员，或具有支付组管理权限且等于商户当前 `owner_id` 的商户级管理员可以开启。表单复用 `PaymentGroupMethodService::canEnableCombinedPayments()`；创建服务及编辑保存入口在商户行锁内核对归属，普通商户伪造开关、使用旧表单重新开启都被拒绝。普通商户仍可维护已有配置或关闭组合付款，关闭后不能自行重开。此处不增加数据库字段，见 [D-52](decisions.md#d-52-组合付款仅允许超管或直属管理员开启)。

支付组 `is_combine_payment_enabled` 启用、各渠道单笔限额都不足且整笔折算 USD 应付金额不超过组内 `max_combined_amount` 时，`OrderCreationService` 返回 `CombinedOrder` 父单；普通单仍返回 `Order`。API、手工下单与收款链接均使用此入口。保存父单前按商户→支付组加锁，复查组启用状态、组合开关和金额上限；超限返回 422 / `COMBINE_AMOUNT_LIMIT_EXCEEDED`，不落单或调用网关。父单只保存总额、原始资料、汇率和当前进度，不预建远端支付或未来子单。组合开关关闭或上限降低不阻止已有父单续付，见 [D-50](decisions.md#d-50-支付组控制组合付款开关与最高金额)。应用不再有组合开关或通知协议设置：建单时支付组开启组合，则新普通单使用 V2，否则 V1；`orders.webhook_version` 保存版本，通知服务只读该快照。组合父单固定 V2，子单沿用父单版本，见 [D-51](decisions.md#d-51-通知协议随支付组自动确定并按订单保存)。

链上支付保留独立 `Order`、原始法币汇率与 `CryptoCheckout` 流程，开启组合功能不改变它的币种账本。组合子单只使用法币渠道，不能把链上金额累计到法币父单；混合支付组的普通单额度判断对 crypto 使用原始汇率 USD 金额，关闭链上收款时排除 crypto 候选。独立链上订单及法币子单均通过 `PaymentCapacityService` 按已成交订单核对渠道限额。链上核验入账后，该单的 USD 参考成交额及一笔交易计入支付时间所属窗口。边界见 [D-47](decisions.md#d-47-链上支付与法币组合付款的合并边界)。

两个付款页的路由及 Vite 入口同时保留。组合页面、状态、报价和付款分别按 IP 限制每分钟 60／60／20／10 次，使用独立命名限流器，轮询不占用付款次数；链上页面继续使用原有 Host 校验、补查／恢复订阅、显式重新报价及专用限流器。

组合付款候选仅允许 `MATCH` / `VIRTUAL`（空配置沿用 `MATCH`），`COPY` / `CREATE` 从随机拆分和余额一次付清候选中排除；普通单路由不受此限制。报价复用、锁内建子单及远端补建/继续付款复用 `CombinedPaymentRouter::supportsProductMode()` 校验，模式变更不能沿用旧报价绕过。已有未决子单沿用原订单和远端引用，支付成功的回调按原链路登记。详见 [D-44](decisions.md#d-44-组合付款排除-copycreate-商品模式)。

`CombinedPaymentRouter` 优先沿用当前报价渠道，没有报价时按子单序号取最近已付子单的渠道。该渠道可以收清余额就收清，否则仍按其上限的 70%～90% 随机拆付；其他渠道能收清或限额更高不会触发切换。只有首次未选渠道或原渠道不可用时，才按原规则先找一次付清渠道，否则从完整上限可被日/月余额容纳的最高三个渠道随机选一。报价过期仍记住已选渠道，切换后不会仅因旧渠道恢复而回切，见 [D-45](decisions.md#d-45-组合付款优先沿用已选支付渠道)。`CombinedOrderService` 保存五分钟报价，发起支付时按商户→父单→渠道锁序复查并创建一个真实 `Order`；提交后使用原下单服务远端建单。当前子单未决时只复用此单，失败不切渠道或换远端引用。商品准备沿用合格渠道模式；回跳固定回组合收银台。

组合收银台由 `CombinedPaymentController` 固定使用英文，包括报价和付款错误，旧 `lang` 参数及 `combined_locale` 偏好不再切换语言。最后一笔确认后显示订单已全部付清，隐藏后续付款提示和操作，不提供返回商户链接或自动回跳。收银台状态不再下发父单 `return_url`；父单仍保留原建单快照，子单网关回跳地址仍为组合收银台。见 [D-48](decisions.md#d-48-组合收银台仅英文且完成后不返回商户)。

[`PaymentCapacityService`](../app/Services/PaymentCapacityService.php) 按渠道 ID 跨商户累计已成交订单的 USD 金额及笔数。普通下单和组合付款均校验单笔金额、日/月剩余金额及当日剩余笔数，真实建单在渠道行锁下复查。多笔订单可在付款前取得链接，随后集中支付时成交额或笔数可能超过建单时的累计上限。详见 [D-85](decisions.md#d-85-渠道累计额度和笔数仅统计已成交订单)。

`CombinedPaymentStatusService` 在状态事务内校验已付金额/币种并原子累计；`OrderApiPayload` 统一父单查询、收银台与 webhook 结构。每笔首次成功创建原通知尝试，业务快照与付款同事务提交；投递独立重试，pending/processing 丢失任务由原通知扫描恢复。V1 通知保持；开启组合使用 V2 完整 JSON 验签、event_id 去重及 version 防乱序。详细协议仅维护在 [商户 API](../doc/api.md#组合付款与-v2-通知) 与中英文网页文案。

账务仍只有子单经过 `BalanceService`；父单未付清阻止子单结算释放，广告转化只在付清时按父单总额触发。物流仍按实际子单保存并同步其原渠道，父单原号上传拒绝，未付清拒绝；商户网站物流回传的 `merchant_order_no` 使用父级原商户号，另带 `child_merchant_order_no` 和原有父子系统号引用，详见 [D-49](decisions.md#d-49-组合物流回传用父级原商户号定位订单)。插件同运单跨订单能力不在本仓库实现。

后台组合订单列表的「查看」进入独立详情页。付款记录按笔次展示商户订单号、支付方式、本笔金额、状态和支付成功时间。列表和详情使用独立的 `combined_orders.view` 权限与 MerchantScope，不注册到观察者面板。有普通订单查看权限时，点击父单或付款记录的商户订单号，会进入已限定对应组合或子单的订单列表。到期/核对记录保留已付与未决数据，不自动退款。核心回归见 `CombinedPaymentTest`、`CombinedPaymentRoutingTest`、`CombinedPaymentAdminTest`。

[组合订单详情](../app/Filament/Resources/CombinedOrders/Pages/ViewCombinedOrder.php)为具备查看和确认权限的商户财务人员、超级管理员提供「确认收齐尾款」。[确认服务](../app/Services/CombinedReceiptService.php)与收银台共用付款锁，查询已发起的原付款，锁内按商户复核当前权限、实付明细、金额、版本和售后。由 `OrderCreationService` 创建一笔无远端渠道的收款子单，沿用父单汇率和剩余金额。由 `OrderPaymentStatusService` 提交付款进度、V2 通知与父单广告转化，正常开放原子单结算与物流。人工子单接收商城物流，跳过付款站同步，不计入渠道成交或再次触发网关资金动作。原尝试随后报告成功只登记异常并在列表提示。

三种来源共用[本地关单流程](decisions.md#d-100-确认组合尾款时只关闭本地待付款子单)。确认弹窗记录父单版本与当前子单 ID。已有原尾款单时，先用现有接口查单，已付按真实收款处理，查单失败或证据冲突时停止。核实未付后，在同一事务内复核当前子单与网关版本、取消本地待付款子单、清除旧付款链接并登记尾款。收银台停止返回旧链接，补建流程也不能回填。付款站会话可能继续有效。

[平台代收对账](../app/Services/CombinedReceiptReconciliationService.php)将可信账单与商户申报按商户、流水号、币种及实收金额匹配，经 `BalanceService` 写入一次美元净额。到账前只确认履约。关联独立订单与商户自收不会新增平台余额。权限与对账入口见[部署说明](../doc/deployment.md)与 [D-99](decisions.md#d-99-商户财务直接确认组合尾款)。

## 平台监控与通知

「平台管理 → 监控与通知」仅向启用的超级管理员开放。监控总览汇总外部探测与应用采集。队列页按任务类查看等待、预留执行和到期重试，最长等待按最老样本计算。通知中心保留告警、负责人和恢复时间线。右上角铃铛的数字汇总未读平台告警与有未读回复的争议。点击可预览告警、最近的未读争议及三类侧栏待办，并带筛选进入对应列表。有未恢复的平台告警或侧栏待办时，铃铛会变色并轻摆，遵循系统的减少动态效果设置。后台每 30 秒刷新提醒并检查新出现的严重告警。

主导航包含监控总览、告警处理、队列任务和 Telegram 通知管理。业务待办和运维通知从告警处理进入。总览顶部显示监控开关、最近成功采集时间和未恢复告警数。异常监控项集中在前面，其余监控项按基础设施、队列消费和业务处理分组。外部监控和 SSCPay 采集分别显示状态与时间，未接入的可选外部监控默认收起，网站可用性保留配置入口。任一来源报严重时，该监控项计入严重筛选。总览可直接进入指定监控项的告警，异常队列可跳到对应队列任务。队列可按名称、异常和数据不可用状态筛选。告警时间线展示 SSCPay 运维群的送达时间，外部通知投递由对应平台查询。站内投递记录分页，支持筛选已耗尽重试次数的失败记录。

总览和通知中心的「快速定位」打开告警详情。顶部显示接手人、影响范围和最近证据，支持直达受影响订单、相关队列、日志和投递记录。影响范围优先显示当前查询结果，沿用告警快照时标明来源。诊断先检查采集时效，再结合外部状态、Worker 探针、队列卡点或业务阶段提示排查。多个周期监控项在相近时间停止更新时，优先提示检查调度和采集。已恢复告警显示其历史时间线。站内 Telegram 按消息显示投递状态、最近失败原因、重试次数和送达或可重试时间。外部告警按回传记录标明服务商，并链接到服务商的查询入口。

告警详情的「查看日志」按告警首次发生时间前后各 15 分钟筛选，优先显示任务匹配。没有任务匹配时显示该时间段的候选日志。受影响订单行按系统订单号查询当前可见的日志，不受告警时间窗限制。外部告警应优先追查来源平台的事件记录。

支付状态不一致监控默认暂停，历史告警可在通知中心「全部」查看。启用后使用同一渠道尝试的主动查单审计。同步处理后仍存在收款事实矛盾才记录严重告警。渠道待支付、未知状态、过期响应和查询失败不作为确认依据。采集按渠道合并，超管可查看逐笔平台状态、渠道状态和订单日志。复查仅覆盖未恢复记录，复用现有查单和状态保护。全部恢复后，通知中心生成新的未读状态，运维 Telegram 配置负责发送恢复消息。原尝试不能复查时保留待核对记录。[监控服务](../app/Services/PlatformMonitoring/PaymentStatusDiscrepancies.php) · [部署说明](../doc/deployment.md#平台监控与通知上线)


商户订单回调、订单记账、订单结算和保证金释放的告警详情可查看「受影响订单」。明细按查询时点读取当前待办，并分别统计任务记录和去重订单。记账、结算和保证金明细沿用采集器的资格条件。回调从队列快照提取通知尝试 ID，再关联当前通知记录和订单，全程不实例化队列任务。组合回调按组合订单归并，已结束的通知尝试仍可反映在队列任务数中。到期但无订单的保证金流水保留在任务列表中。采样截断时，队列计数为下限。告警恢复后保留原汇总及时间线。

告警详情支持手动 OpenAI 分析。服务器从当前告警和已有监控读数提取字段白名单，调用 Responses API 并校验证据引用后保存最近一次成功结果。分析在受限时的后台请求内执行，独立于调度器和业务队列。失败时继续展示规则初判。已恢复或升级前的 AI 结果标为历史快照。

监控开关、调度器心跳地址、外部回传令牌，以及监控采集、运维投递及四个队列的 Ping URL 由超管在「系统配置 → 监控与通知」编辑。超管可选择已有的超级管理员 Telegram 群绑定，复用机器人与群。系统配置只记录绑定 ID 和选定的群 ID，投递时重新核对绑定、群及账号状态。绑定被停用、解绑或改绑时暂停投递。未选绑定时沿用该分组原有的手动 Bot Token 和群 ID。回传令牌和手动 Bot Token 加密保存，心跳 URL 和群 ID 以文本保存。

网站可用性、调度器、监控采集和运维投递分别选择 Healthchecks.io 或 HetrixTools。Healthchecks.io 与 HetrixTools 分别读取 `platform_monitoring.healthchecks_token` 和 `platform_monitoring.hetrixtools_token`。开发库升级时将旧 Healthchecks.io 令牌移到新键，保留密文和回传地址。HetrixTools 使用独立加密令牌和监控 ID，将原生 Webhook 归一到相同的告警状态机。心跳发送限定服务商 URL，拒绝重定向。告警按原始观测时间去重并忽略过期事件。同一监控项同一秒的故障和恢复归为一条事件，保留故障与恢复历史，最终状态为恢复。外部事件由服务商直发运维群，后台只同步故障与恢复。[心跳适配](../app/Services/PlatformMonitoring/ExternalMonitorProvider.php) · [回传入口](../app/Http/Controllers/PlatformMonitorWebhookController.php)

后台监控开关联动 Healthchecks.io 管理 API。关闭前暂停三个已配置的 Healthchecks 心跳，记录 SSCPay 发起的暂停供恢复和重试使用。开关切换与心跳发送共用缓存锁，避免切换期间的心跳意外恢复检查。已人工暂停的检查由运维人员在服务商侧恢复。项目读写 Key 和暂停记录在系统配置中加密。HetrixTools 的网站探测独立运行。[开关联动](../app/Services/PlatformMonitoring/HealthchecksMonitorSwitch.php)

两条外部监控回传在[独立路由文件](../routes/platform-monitoring.php)注册，由应用统一加上 `/api` 前缀并应用 API 中间件。商户 API 的插件协议指纹继续校验其原有登记文件。

汇率监控区分拉取结果与币种更新时效。小时任务和手动同步在汇率表写入后记录结果，趋势快照独立处理。每分钟读取各币种最近一次写入时间，全量失败期间暂缓币种超时的运维群推送。

数据库备份继续每 6 小时执行 SQL 导出、压缩和上传 OSS。平台已停用备份监控和告警。历史备份告警在通知中心「全部」保留，未送达的历史消息停止投递。

监控采集和运维投递各自以成功完成为条件向所选外部服务商发送心跳，与调度器心跳独立。Telegram 消息投递失败后停止发送运维投递心跳，直至相应失败消息送达。重试耗尽的未送达记录也会阻止心跳恢复。队列读取失败时，任务表保留「数据不可用」，队列探针生成单独的严重告警。配置外部队列心跳仍保留 SSCPay 站内告警和运维群投递。

现有 Telegram 通知管理及争议、拒付、链上待审核入口在页面中继续沿用。平台业务积压由本地采集，严重及恢复消息使用独立的运维投递箱。网站不可达和调度器停摆由外部监控直接通知运维群，外部事件通过已鉴权回调同步到后台。监控读取业务状态以及队列元数据，队列探针只写自身心跳状态。[部署和验收](../doc/deployment.md#平台监控与通知上线)
