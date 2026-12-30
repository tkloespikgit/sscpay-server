# 重要修改与开发交接记录

仅记录影响后续开发判断的重要变化，最新记录放在前面。历史提交的简短标题不足以证明具体业务决策，本文不反推未核实的历史。

## 2026-12-30 单笔自动折扣与 USD 订单使用 USDT 免报价上浮（工作区未提交、未发布）

- [商户下单](../app/Http/Requests/Api/CreateOrderRequest.php)支持签名字段 `auto_discount`。未传、空值继承应用开关，明确关闭按本单处理。[建单服务](../app/Services/OrderCreationService.php)保留首次折扣，重试和组合子单不重复减免。[建单、查询与通知](../app/Services/OrderApiPayload.php)按实际减免提供金额快照，见 [D-148](decisions.md#d-148-商户下单按笔覆盖自动折扣)。
- [链上报价](../app/Services/CryptoPaymentRequestService.php)仅对 USD 原币订单使用 USDT 的新报价免客户上浮，行情、商户比例费与固定费保持原规则，见 [D-149](decisions.md#d-149-美元订单用-usdt-付款免报价上浮)。无数据库迁移。
- WordPress PayPal、信用卡 1.4.0 和 OpenCart 3、4 1.3.0 均默认沿用应用设置，核对折扣后应付金额。修正 WordPress 对旧普通单建单响应缺少原币金额的处理。OpenCart 主动查单收到已发货或已完成的单笔订单时，需要明确的已付状态才确认付款。[更新顺序与兼容说明](../doc/deployment.md#插件开发与-api-同步规范)。
- PHP 8.3 下验证 702 项。SQLite 内存库及非数据库回归通过 701 项，跳过的 OpenCart 并发回调测试在独立临时 MySQL 8.0 实例通过。Pint、PHP 语法、协议指纹、相对 HEAD 版本递增、四包构建和 SHA-256 校验通过。未执行真实支付、链上转账、真实商城安装升级或生产发布。

## 2026-12-29 收款链接后台与客户结账页（工作区未提交、未发布）

- [创建与编辑表单](../app/Filament/Resources/CheckoutLinkResource.php)将金额与商品放在一起，支付组支持弹窗搜索与多选，国家选择显示少量选中或排除项。添加商品后固定金额只读，[浏览器按分计算](../resources/views/filament/resources/checkout-link-resource/amount-check.blade.php)商品小计加运费、税费再减折扣。[保存前重算](../app/Filament/Resources/CheckoutLinkResource/Concerns/ValidatesCheckoutLinkAmounts.php)使用 BCMath，忽略客户端传来的固定金额，防止错误合计和超出字段范围的数据写入。无商品时保留原手填方式和费用校验。
- [客户收款页](../resources/views/checkout/show.blade.php)在宽屏分栏展示，手机端可展开商品摘要。支付方式保留可聚焦的单选输入，图片选项去掉内边距，选中时显示绿色细边框和右上角对勾。操作说明见[收款链接手册](../doc/checkout-link.md)。
- [提交前校验](../resources/js/checkout-validation.js)检查区间金额、联系信息、地址和支付方式，错误在字段旁提示。Google 核对地址期间若客户修改表单，需重新提交。原有服务端校验、支付组预选、建单和网关流程不变。
- 后台按钮沿用系统主题。客户输入模式将上下限并排展示，隐藏商品和费用。有商品或非零费用时仅显示固定金额。[表单回归](../tests/Feature/Filament/CheckoutLinkFormTest.php)覆盖删除最后一项、费用归零、切换模式后一次保存和重新打开。
- 既有边界情况，无商品时 [CheckoutLinkOrderService](../app/Services/Checkout/CheckoutLinkOrderService.php) 以固定金额生成兜底商品。若费用合计等于手填金额，后台校验可通过，下单时却可能因再次计入费用被拦截。表单改为提示风险，未改动建单口径。
- PHP 8.3、SQLite 内存库下，收款链接、地址、订单状态颜色与支付组相关测试 142 项通过，收款页 JavaScript 测试 48 项通过。Pint 和前端构建通过。在隔离数据渲染的页面上检查了手机、平板及桌面布局、支付组添加、金额联动、按洲选择、支付方式选中样式和表单错误定位，未发起真实支付。

## 2026-12-29 收款链接按七大洲选择国家和地区（工作区未提交、未发布）

- [创建与编辑表单](../app/Filament/Resources/CheckoutLinkResource.php)共用[按洲选择控件](../resources/views/filament/resources/checkout-link-resource/country-picker.blade.php)，分组展示[完整的 249 项](../app/Support/Countries.php)，解决原下拉框默认只显示 50 项的问题。支持整洲全选、逐项取消、跨洲选择和搜索。各洲选中数由两位代码列表计算，原有选择不变，留空支持全部。
- [收款链接](../app/Models/CheckoutLink.php)分开计算收货地区和可用电话地区。[收款页](../resources/views/checkout/show.blade.php)和[提交校验](../app/Http/Requests/CreateCheckoutOrderRequest.php)共用电话限制。仅选无电话选项地区时的规则见[收款链接手册](../doc/checkout-link.md)。
- PHP 8.3、SQLite 内存库下，收款链接表单、收款页和地址测试 78 项通过，相关 JavaScript 测试 30 项通过。Pint 和前端构建通过。浏览器在隔离预览中验证整洲选择、半选、搜索、跨洲保留和清空。网关使用模拟响应。

## 2026-12-29 支付组可选系统 Logo 或自定义上传（工作区未提交、未发布）

- [创建与编辑表单](../app/Filament/Resources/PaymentGroupResource.php)共用[图片选项](../resources/views/filament/resources/payment-group-resource/logo-choice.blade.php)。[支付组](../app/Models/PaymentGroup.php)从项目静态目录读取七款预设，已有上传图沿用媒体盘，无需迁移。创建时渠道校验失败后可复用本次已上传的文件。
- [收款链接手册](../doc/checkout-link.md)补充 Logo 显示顺序，按[当前校验](../app/Http/Requests/CreateCheckoutOrderRequest.php)更正原文中“多个组没选时回落到默认组”的描述。未改变选组或下单行为。
- PHP 8.3、SQLite 内存库下支付组、收款链接和组合付款后台回归共 138 项通过。Pint、前端构建和差异检查通过。浏览器核对了测试渲染的控件布局，未在登录后的真实后台写入记录。

## 2026-12-28 全额退款后关联网关凭证并解除对应拦截（工作区未提交、未发布）

- [订单详情](../app/Filament/Resources/OrderResource/Pages/ViewOrder.php)把原核对操作移至「待处理网关退款凭证」栏。全退时仅可关联已有退款，唯一匹配时预选，同额多笔时明确选择。保留部分退款核对、授权范围和动态码检查。见 [D-147](decisions.md#d-147-全额退款后核对网关凭证)。
- [凭证服务](../app/Services/GatewayRefundService.php)兼容历史全退报错，并复用[账务服务](../app/Services/BalanceService.php)核对实际扣款。关联不新增扣款，不改变其他出款拦截。独立扣账失败时回滚核对操作。
- PHP 8.3 下 SQLite 内存库和独立 MySQL 8.0 测试库各通过 252 项回归、2,546 个断言，含[订单详情](../tests/Feature/Filament/OrderLifecycleActionsTest.php)及[退款凭证](../tests/Feature/GatewayRefundReceiptTest.php)。Pint、PHP 语法、商城插件协议及差异检查通过。未操作线上订单。

## 2026-12-28 钱包 1.2.0 五币种批量配对和地址自动同步（工作区未提交、未发布）

- [钱包管理](../app/Filament/Support/WalletAccessAction.php)支持一次动态码签发、整包复制和到期清除。[桌面配对](../wallet/src/pairing.ts)显示五种资产及渠道，粘贴后本机核对，确认一次分别配对并同步地址。保留单项、离线清单和原有归集授权要求。更新[中英文图文教程](../app/Filament/Resources/PaymentMethodResource/Pages/WalletTutorial.php)、[操作手册](../doc/blockchain-local-sweep-guide.md#接入后台收款和配对)和[部署说明](../doc/deployment.md#325-钱包只读同步与离线清单)，见 [D-146](decisions.md#d-146-多币种一次确认与逐渠道配对)。
- PHP 8.3 隔离 SQLite 内存库的设备同步、后台授权及教程回归共 219 项、9,905 个断言通过，含 32 组[钱包联调](../wallet/test/laravel-interop.mjs)。新增平台主网归集与商户只读两组，均一次确认 BTC、LTC、ETH、USDT-ERC20、USDT-TRC20，核对各自的收款地址和入账记录。钱包 583 项回归、26 项 Electron 桌面测试、Windows x64 候选包构建和解包检查、后台资源构建、Pint 及商城插件检查通过。未在实际 Windows、生产站点或真实资金上操作，未生成主网签名包。

## 2026-12-28 Windows 钱包 1.1.3 按系统代理连接配对站点（工作区未提交、未发布）

- 浏览器能打开查账接口，Windows 直连测试在 TLS 握手时被重置，旧版钱包仅提示只读同步失败。[钱包站点请求](../wallet/src/core/sync-protocol.ts)和[更新下载](../wallet/src/core/update-download.ts)现按 [D-145](decisions.md#d-145-windows-钱包站点使用系统代理) 解析代理，分别提示代理、连接重置、证书与响应异常。见[代理排查](../doc/deployment.md#325-钱包只读同步与离线清单)。
- 钱包构建、576 项钱包测试、25 项 Electron 桌面回归、30 组 PHP 8.3 SQLite 内存库联调（5,755 个断言）及 Windows x64 候选包构建和解包检查通过。另用 Electron 内置 Node 运行 [6 项本机代理回归](../wallet/test/site-proxy.test.ts)，覆盖直连、HTTP/HTTPS 隧道、证书拒绝、取消及连接重置。尚未在目标 Windows 代理环境或真实配对上验证，未生成或上传主网签名包。

## 2026-12-28 提现和放款受阻时直达相关订单（工作区未提交）

- 商户提现、平台代申请和确认放款遇到未结清的退款或拒付时，[提示](../app/Filament/Resources/MerchantWithdrawalResource.php)为有订单查看权限的操作人保留「查看相关订单」按钮。[订单列表链接](../app/Filament/Resources/OrderResource.php)按本次被拦截的商户和记账条件筛选，沿用当前面板及商户权限。其他资金错误提示不变。
- [提现回归](../tests/Feature/Filament/MerchantWithdrawalRequestTest.php)核对三个入口渲染的按钮、链接参数对应的订单结果、权限和动态码。PHP 8.3 隔离 SQLite 回归共 172 项、1681 个断言通过，合并运行时仅将测试进程内存上限从 128 MB 调至 256 MB。Pint、PHP 语法、插件协议及差异检查通过。未部署。

## 2026-12-28 订单列表恢复「退款/拒付记账」筛选（工作区未提交）

- 恢复 `724e71e` 移除的[订单列表筛选](../app/Filament/Resources/OrderResource.php)，同步中英文选项。[订单查询](../app/Models/Order.php)按出款检查使用的记账任务和网关退款凭证筛选，排除仅有售后状态的历史订单。保留原有商户范围、软删除限制和资金处理逻辑。
- PHP 8.3 下，[订单列表](../tests/Feature/Filament/OrderListFiltersTest.php)、订单操作、退款拒付、网关退款凭证和记账补偿回归在独立 MySQL 8.0.33 和 SQLite 内存库各通过 113 项、1008 个断言。Pint、PHP 语法、插件协议和差异检查通过。未部署。

## 2026-12-28 虚拟币订单停发源网站建单提醒（工作区未提交）

- [建单和队列处理](decisions.md#d-144-源网站建单提醒仅限指定法币渠道)均跳过虚拟币建单提醒，同步中英文后台说明。指定法币渠道建单和指定渠道首次付款成功提醒保持原有行为。
- PHP 8.3 隔离 SQLite 内存库的[虚拟币建单](../tests/Feature/CryptoOrderCreationTest.php)、[指定渠道通知](../tests/Feature/DesignatedOrderTelegramNotificationTest.php)、通知路由、后台通知管理及订单地址回归共 116 项、582 个断言通过。Pint、PHP 语法和插件协议检查通过。未向 Telegram 发送真实消息，未部署。

## 2026-12-25 后台钱包图文教程同步 1.1.2（工作区未提交）

- 管理后台和商户后台的[钱包图文教程](../app/Filament/Resources/PaymentMethodResource/Pages/WalletTutorial.php)共 6 章、61 个步骤，配有 [73 张演示截图](../public/images/wallet-tutorial)。[教程页面](../resources/views/filament/resources/payment-method-resource/pages/wallet-tutorial.blade.php)按币种切换设置截图和手动归集流程。移除旧版自动归集章节，保留 Sepolia 代付后的委托撤销说明。
- 同步[下载与归集指南](../resources/views/filament/resources/payment-method-resource/wallet-guide.blade.php)、[中文](../lang/zh_CN/wallet_tutorial.php)和[英文](../lang/en/wallet_tutorial.php)步骤、[手续费示例](assets/sscpay-wallet-tutorial.png)及[本地手册](../doc/blockchain-local-sweep-guide.md)。分开说明独立扫描、导入公开收款配置、设备配对与本机主网授权。未修改钱包程序、后台权限或交易流程。
- 在隔离的 SQLite 内存库运行 WalletReleaseDownloadTest 和 CryptoWalletAccessActionTest，55 项测试、2,025 个断言通过。前端构建、Pint 和差异检查通过。用本地渲染的教程验证五币种切换、快捷跳转、放大、中英文窄屏布局和 61 个步骤的标注。截图使用演示数据，未运行真实收款、配对或链上转账，未部署。

## 2026-12-25 桌面钱包 1.1.2 为 BTC 和 LTC 接入 Tatum（工作区未提交，未发布）

- 五个币种都可在[币种页](../wallet/src/renderer.ts)选择 Tatum。BTC 和 LTC 保留公共节点与自定义 Esplora 节点。客户按钱包和网络填写 API Key，沿用本机加密存储，无需迁移。部分 RPC 网关允许匿名查询，[保存前](../wallet/src/core/probe-connection.ts)增加 V4 区块哈希接口鉴权，两次创世块核对均通过后才替换原设置。见 [D-143](decisions.md#d-143-btc-和-ltc-支持-tatum-节点)。
- [扫描与余额核对](../wallet/src/core/balances.ts)结合 [V4 地址索引](../wallet/src/core/tatum-index.ts)和 [Core RPC](../wallet/src/core/tatum-rpc.ts)。[手动归集](../wallet/src/core/utxo-node.ts)复核输入、原始交易、[区块证明](../wallet/src/core/tatum-proof.ts)和费率后在本机签名。广播超时或限流后保留原交易待查，不自动重发。自动归集继续暂停。同步[操作指南](../doc/blockchain-local-sweep-guide.md#使用自己的-tatum-api-key)、[部署手册](../doc/deployment.md)和中英文教程。
- 钱包测试 570 项、Electron 桌面测试 25 项、隔离 SQLite 内存库的 WalletReleaseDownloadTest 24 项（1,384 个断言）均通过。两份教程语言文件通过 PHP 语法与 Pint 检查。测试网候选包通过 macOS ARM64 隔离启动和本地签名校验、Linux x64 归档与 Windows x64 安装包内容检查。未在 Linux 和 Windows 实机安装，未正式签发或上传。
- 用公开 RPC 只读核对 BTC 主网、Testnet3、LTC 主网和测试网的创世块与费率，并在 BTC Testnet3 和 LTC 主网验证公开交易原文与包含证明。未带密钥的 V4 查询返回 401，部分后续 RPC 请求遇到 429。[四个网络的归集回归](../wallet/test/tatum-utxo.test.ts)使用模拟节点和临时钱包，未使用客户密钥联调受保护的接口，未广播真实交易。

## 2026-12-25 桌面钱包 1.1.1 统一界面、暂停自动归集和远程显示开关（工作区未提交，未发布）

- [工作区](../wallet/src/workspace.ts)和[样式](../wallet/ui/styles.css)沿用总览的外框与侧栏，固定扫描和手动归集入口。节点、归集地址在币种页展开，手续费账户只在两种 USDT 下展示。地址与配对移入左下角的钱包设置。[最近归集](../wallet/src/core/dashboard.ts)显示最多三笔已确认记录的时间、索引和金额。
- [应用偏好](../wallet/src/preferences.ts)新增「允许远程显示」，本机默认关闭，旧版偏好继续生效。[主进程](../wallet/src/main.ts)与[界面](../wallet/src/renderer.ts)在助记词流程期间请求窗口保护。暂停自动归集与旧授权恢复，保留手动归集和已授权的 Sepolia 委托撤销。旧程序可能仍识别旧授权。见 [D-142](decisions.md#d-142-钱包暂停自动归集与远程显示)。
- 更新[操作指南](../doc/blockchain-local-sweep-guide.md)、[部署手册](../doc/deployment.md)和中英文钱包教程。标明旧图差异。钱包测试 539 项、Electron 桌面测试 25 项、隔离 SQLite 内存库的 WalletReleaseDownloadTest 24 项（1,384 个断言）均通过。两份教程语言文件通过 PHP 语法与 Pint 检查。
- 本地测试网候选包通过 macOS ARM64 隔离启动、Linux x64 归档和 Windows x64 安装包内容检查。用临时钱包验证 macOS 原生窗口保护标志、保存、重启、创建、恢复和关闭开关。未连接真实远程软件、使用客户密钥或广播交易，未在 Windows 和 Linux 桌面实装，未正式签发或上传。

## 2026-12-25 付款链接有效期支持 0 天（工作区未提交，未发布）

- [后台配置](../app/Filament/Resources/SystemConfigResource.php)接受非负整数。0 表示链接永不过期，正数按建单时间计算。[普通订单](../app/Models/Order.php)的旧链接随当前配置生效，保留状态、软删除和[链上付款条件](../app/Support/CryptoCheckoutGuard.php)。虚拟币报价和地址订阅期限不变。默认邮件在无期限时省略截止日期。
- [组合父单](../app/Models/CombinedOrder.php)在建单时保存可空截止时间，已有父单未改写。迁移及回退条件见[部署说明](../doc/deployment.md#9-日常自动部署)和 [D-141](decisions.md#d-141-付款链接允许永不过期)。查询和通知字段未变。WordPress 两包 1.3.3、OpenCart 3 和 4 两包 1.2.3 已在本地构建，沿用原状态映射。
- PHP 8.3 隔离 SQLite 回归 484 项、6,937 个断言通过。MySQL 8.0 回归 239 项、4,151 个断言及独立组合订单并发测试 1 项、13 个断言通过。补齐后台查单测试缺少的结算金额，修正测试加载器覆盖 WordPress 渠道变量的问题。验证了迁移、回滚、重跑及索引，Pint、插件协议与版本、ZIP 和差异检查通过。未改运行配置，未在真实商城安装、发布或实际收款。

## 2026-12-25 钱包 1.1.0 界面锁定、节点密钥与归集总览（工作区未提交，未发布）

- [主进程](../wallet/src/main.ts)及[会话](../wallet/src/core/session.ts)分开处理界面锁定、暂停自动归集、紧急停签和退出。锁定后同次打开用原备份密码重新进入，手动主网权限需重新批准。已授权的自动归集和 Sepolia 直接代付的委托撤销可继续。系统锁屏只保留明确授权的无人值守归集。行为边界见 [D-138](decisions.md#d-138-钱包界面锁定与后台签名授权分离)。
- [钱包界面](../wallet/src/workspace.ts)按本机显示名、钱包 ID 和网络标识当前钱包。增加归集地址、手续费账户、节点、安全与预警设置，以及归集报告。[节点密钥](../wallet/src/core/node-credentials.ts)按方案 A 由客户提供并在本机加密。更换前验证网络和密文回读，打包不带平台凭证。见 [D-139](decisions.md#d-139-钱包使用客户自有的-tatum-api-key)。
- [币种统计](../wallet/src/core/dashboard.ts)使用本机已有扫描范围和有效配对，显示最近归集时间与地址索引，分列已确认待归集、在途、待确认和复核项。缺失或不完整的数据有明确标记。费用和笔数为估算。新增的 [SQLite 数据](database.md#桌面钱包待归集与运行报告)由钱包本机初始化，不需要平台迁移。保留原授权、交易与账务边界，见 [D-140](decisions.md#d-140-钱包待归集金额和归集地址设置)。
- 同步[归集教程](../doc/blockchain-local-sweep-guide.md)、[部署手册](../doc/deployment.md#无人值守自动归集)和中英文后台文案。部分图示沿用 1.0.0 并已注明。钱包目录执行 `npm test` 通过 534 项，`npm run test:desktop` 通过 27 项。后台 `WalletReleaseDownloadTest` 使用隔离的 SQLite 内存库通过 24 项、1,384 个断言。两份语言文件通过 PHP 语法和 Pint 检查。
- 本地生成三个测试网候选包。`npm run test:package` 通过 macOS ARM64 隔离启动和 Linux x64 内容检查，`npm run test:windows` 通过 Windows x64 安装包内容检查。未在 Windows 和 Linux 桌面实装，未用真实 Tatum 密钥或连接真实链，未执行正式签发、上传或主网交易。

## 2026-12-24 钱包 1.0.0 网络设置与打包隔离（工作区未提交，未发布）

- [钱包界面](../wallet/src/renderer.ts)增加「网络设置」，用户点选公共节点或保存自己的网址。扫描、余额、手续费专户、手动归集、记录和新自动归集共用本机选择。地址生成信息、费率细节和检查间隔按需展开。更新[图文教程](../app/Filament/Resources/PaymentMethodResource/Pages/WalletTutorial.php)的 51 张桌面截图及[操作说明](../doc/blockchain-local-sweep-guide.md)。
- [打包流程](../wallet/scripts/release.mjs)只写入对应网络的预设。[钱包会话](../wallet/src/core/session.ts)校验备份和迁移环境。三个打包渠道使用独立本机目录。主网更新查询跳过旧测试设备。见 [D-137](decisions.md#d-137-按安装包隔离钱包网络)。
- 钱包 500 项、Electron 23 项、隔离 SQLite 教程与下载 24 项通过。中英文 244 个页面状态和 61 页离线教程通过桌面及窄屏验证。临时 macOS Apple Silicon 三渠道包启动自检通过。Linux 三渠道和 Windows 候选包检验了归档，未在 Linux 或 Windows 上原生运行。
- 实测 8 个预设的公开标识及相关只读接口。BTC 两网、ETH 两网、LTC 主网及 TRON Shasta 可读。Litecoin Space 主网估费采用同站推荐费率。LTC 测试网返回 502 或 503，TRON 主网部分请求返回 429。TronGrid 仅对指定只读接口限次重试，广播不重试。未发送钱包地址和交易，未验证实际资金转出，未发布安装包。

## 2026-12-24 SSCPay Wallet 源码版本升至 1.0.0（工作区未提交，未发布）

- 按用户要求同步[应用版本](../wallet/package.json)、[锁文件](../wallet/package-lock.json)和[桌面页脚](../wallet/ui/index.html)。更新[操作教程](../doc/blockchain-local-sweep-guide.md)、中英文图文教程和 47 张桌面演示图。保留[主网配对最低版本](../app/Support/CryptoMainnetRollout.php)、主网开关与旧签名包。
- 构建通过，实测 Electron 运行版本和界面均为 1.0.0。版本比较接受从 0.11.0 升级。钱包测试 473 项、桌面测试 19 项、隔离 SQLite 教程及下载测试 24 项通过。中英文教程 240 个页面状态与离线版 60 页通过桌面及窄屏检查。未生成或发布正式安装包。

## 2026-12-24 归集后批量清除 Sepolia 委托并重做钱包教程（工作区未提交，未发布）

- [撤销调度](../wallet/src/core/evm-revocations.ts)在原代付交易最终确认后按组等待，满 10 个地址或首笔等满 10 分钟时尝试撤销。回滚时核实残留。[签名器](../wallet/src/core/evm-revoke-sign.ts)只为原订单的下一序号签署清除授权，专户支付手续费。[本地账本](../wallet/src/core/evm-revoke-journal.ts)与归集共用专户序号保护，按地址记录核验结果。未清除时锁定同址再次归集、迁移和内置更新。详见 [D-136](decisions.md#d-136-归集后批量撤销-sepolia-代码委托)。
- [中英文图文教程](../app/Filament/Resources/PaymentMethodResource/Pages/WalletTutorial.php)按当前 0.11.0 桌面界面更新 33 张、新增 14 张演示图，沿用 13 张后台、收款和主网演示图，共 60 个步骤。[手续费对照与专户示例](assets/sscpay-wallet-tutorial.png)可从支付方式页打开。分开说明独立扫描、配对和主网授权，增加 TRC20 专户与 ERC20 撤销快捷入口。同步[本地操作教程](../doc/blockchain-local-sweep-guide.md)。
- 钱包构建、核心测试 473 项、Electron 测试 19 项、[本机 Anvil Prague 测试](../wallet/test/sponsor-chain.local.mjs) 1 项通过。覆盖最终确认前等待、超时、满批、费率超限、回滚、部分授权被跳过、签名中断、重启及原交易重播。同一订单地址在本地链完成两轮收款、代付和清除，最终代码为空，两笔归集仍可核实。
- PHP 8.3 与隔离 SQLite 内存库运行[教程和下载回归](../tests/Feature/Filament/WalletReleaseDownloadTest.php)，24 项、1,369 个断言通过。Pint、前端构建、文档相对链接和差异空白检查通过。本机无头 Chrome 检查中英文 1,336 和 390 像素视口共 240 个页面状态，含明暗主题、快捷跳转、刷新定位和放大。未连接公链，未使用真实资产或生产数据库，未发布安装包或部署合约。

## 2026-12-24 桌面钱包简化 TRC20 操作并增加 ERC20 专户直接代付（工作区未提交，未发布）

- [TRC20 面板](../wallet/src/renderer.ts)汇总可用 TRX、[预计可归集笔数](../wallet/src/core/tron-capacity.ts)和[自动运行状态](../wallet/src/core/auto-runner.ts)。新建策略使用原生账户激活、资源委托及回收，资源不足时等待。质押类操作保留独立确认。未接入智能合约激活。
- [Sepolia 代付](../wallet/src/core/evm-sweeps.ts)接入手动和自动流程。订单地址签署代码委托和限时指令，[专户签名](../wallet/src/core/evm-sponsor.ts)支付交易费用。[节点](../wallet/src/core/evm-node.ts)核对固定代码、来款、回执和后续追加来款。[授权](../wallet/src/core/auto-grant.ts)及[迁移](../wallet/src/core/migration-records.ts)核对同一受限合约与任务。见 [D-135](decisions.md#d-135-资源专户简化与-sepolia-直接代付) 和[操作说明](../doc/blockchain-local-sweep-guide.md#代币手续费与资源专户)。
- 在 `wallet/` 运行 `npm test` 459 项、`npm run test:desktop` 19 项均通过。离线 Solidity 0.8.30 [重编译比对](../wallet/scripts/compile-sponsor.mjs)通过。[隔离 Anvil 1.7.1 Prague 测试](../wallet/test/sponsor-chain.local.mjs)用临时测试账户和六位精度模拟代币验证零 ETH 订单地址、专户实际扣费、全额转账、最终回执、回滚、过期及重放拒绝。TRON 使用节点夹具测试。无公链联调、真实资金操作、打包或部署。未改平台数据库、商户协议和部署流程。

## 2026-12-24 桌面钱包 TRC20 专户资源与 ERC20 补费优化（工作区未提交，未发布）

- [TRX 资源专户](../wallet/src/core/tron-stake.ts)复用原手续费分支，支持查询、手动质押、解质押及提取到期款。[TRON 归集](../wallet/src/core/tron-policy.ts)支持专户直接激活地址、按独立限额委托和收回能量及带宽。新策略默认等待资源，取消等待才可按授权补转币缺口。主网质押须单独授权。未决操作占用专户，已结束的质押管理记录不随换机包迁移。
- [ERC20](../wallet/src/core/evm-sweeps.ts)补费后按原上限和剩余预算重新模拟。首次确认满一小时后须有原授权才允许再补一次差额，原生 ETH 流程不变。[自动归集](../wallet/src/core/auto-runner.ts)在确认上一步后允许等待费率或资源的订单让其他订单先执行，保留原预算和历史。沿用旧授权摘要，更新[本机记录和迁移规则](database.md#钱包手动归集记录)、[操作说明](../doc/blockchain-local-sweep-guide.md#代币手续费与资源专户)与 [D-134](decisions.md#d-134-代币归集的资源委托和补费限额)。无服务端接口、账务或部署步骤变化。
- 在 `wallet/` 运行 `npm test` 435 项和 `npm run test:desktop` 19 项均通过，包含 TypeScript 构建、[跨订单和换机恢复](../wallet/test/auto-engine.test.ts)、[专户未决保护](../wallet/test/tron-stake.test.ts)、[界面操作](../wallet/test/desktop.e2e.ts)及[独立签名进程](../wallet/test/sweep.e2e.ts)。文档新增相对链接和 `git diff --check` 已核对。本轮未联调真实节点、未广播交易、未打包或部署。上线前需验证目标节点能否以未激活地址模拟 USDT 转出，并在测试链核实实际资源扣费与回收。

## 2026-12-23 钱包兼容 Sepolia 新地址补费和原生 ETH 回执（本地提交，未部署）

- [节点估算](../wallet/src/core/evm-node.ts)按目标地址动态计算 ERC20 补费交易的 Gas，单笔补费 Gas 单位有独立校验上限。[签名与预览](../wallet/src/core/evm-sign.ts)继续按原全程手续费和单次补款额度校验，补费账户须同时覆盖转账额与该笔 Gas，签名前重新核对额度。旧记录没有单独的补费 Gas 字段时沿用原 21,000 Gas。
- [回执校验](../wallet/src/core/evm-node.ts)接受与原交易地址、金额和区块位置完全一致的 EIP-7708 系统日志。手动点「重新查链」时，已最终确认且匹配系统日志的原生 ETH 交易可以恢复此前未记录区块证据的冲突；[归集日志](../wallet/src/core/evm-journal.ts)保留既有冲突事件。带有区块证据的冲突继续保留。
- 在真实 Sepolia 节点只读验证。USDT-ERC20 新地址补费估算为 207,391 Gas，按原参数复核通过；原 ETH 归集交易 `0x6e5d8209…316a1` 的回执与系统日志匹配，可将冲突状态归约为「已确认」。钱包测试 403 项通过，覆盖超额阻断、错误日志拒绝和旧记录恢复。未签名或广播真实交易，未修改用户本机钱包记录，未打包或部署。

## 2026-12-23 商户 API 取消美加邮编格式校验（工作区未提交，未部署）

- [商户建单](../app/Http/Requests/Api/CreateOrderRequest.php)、组合子单和旧单补建允许非标准邮编，避免因邮编写法阻断支付。[地址规则](../app/Support/ShippingAddress.php)保留州省校验、常规邮编的自动整理及收款页和手工下单的原有要求。见 [D-133](decisions.md#d-133-商户-api-取消美加邮编格式校验)。
- 同步[接口手册](../doc/api.md#美加收货地址校验)、中英文在线文档及[部署说明](../doc/deployment.md#插件开发与-api-同步规范)。WordPress PayPal 和信用卡 1.3.2、OpenCart 3 和 4 各 1.2.2 沿用原有字段传输，更新旧版服务端返回邮编错误时的纠错提示。无需迁移。四包已在本地构建，未发布。
- PHP 8.3 下 SQLite 内存库相关回归 392 项通过，独立 MySQL 8.0.33 实例的[地址](../tests/Feature/OrderShippingAddressTest.php)、插件契约和存储回归 86 项通过。Pint、PHP 语法、插件 PHP 7.4 目标语法解析、协议与 HEAD 基线检查、ZIP 版本和校验值均通过。未运行全仓测试或真实商城、支付渠道联调。

## 2026-12-22 钱包 0.11.0 后台授权与虚拟币支付方式（工作区未提交，未部署）

- 商户和代理按原保管范围自行授权，取消五项主网部署配置。后台分别控制收款、主网归集与自动权限，签名和无人值守由本机决定。[设备服务](../app/Services/CryptoWalletDeviceService.php)区分临时查账和长期归集，角色失权、暂停、撤销与换机均复查范围。商户自有配对归集需 0.11.0 及以上签名正式版，原平台归集保留 0.9.5 下限。详见 [D-132](decisions.md#d-132-钱包后台授权和商户长期配对)。
- [升级迁移](../database/migrations/2026_12_22_234342_create_crypto_btc_xpub_authorizations_table.php)由既有 `deploy.sh` 执行。首次部署时保留原收款限制和有效的手填 BTC 授权，核对后再移除旧配置。原部署报告不创建归集设备。参见[上线说明](../doc/deployment.md#3212-钱包主网准入与停签)。本次不改变账务，[正常收款入账](../app/Services/CryptoBalanceService.php)未按钱包归属排除商户自管渠道。
- [支付方式列表](../app/Filament/Resources/PaymentMethodResource/Pages/ListPaymentMethods.php)默认法币，[虚拟币列表](../app/Filament/Support/CryptoPaymentMethodTable.php)按资产、归属和商户显示收款、授权与操作。[图文教程](assets/sscpay-wallet-tutorial.png)中英文同步，更新 3 张并新增 5 张演示截图，共 46 张，补充代理与商户的操作分支、试运行、恢复和停签。
- 隔离 SQLite 及钱包互通相关回归 1,353 项、20,977 个断言通过。批量查询与标注调整后复跑 190 项，最后对迁移、预检、教程定向复跑 45 项均通过。钱包核心与发布测试 399 项，Electron 17 项通过。Pint、前端构建、插件协议检查与差异空白检查通过。用模拟数据在桌面和 390 像素视口验证教程导航、标注和大图。未使用 MySQL 业务库、真实链上签名或广播，未制作和发布正式安装包，仍须在各目标系统验证密钥库及登录恢复。

## 2026-12-22 原地址补款可再次归集（工作区未提交，未部署）

- 钱包 0.10.1 按 [D-131](decisions.md#d-131-同一地址的补款归集) 支持[原地址补款](../doc/blockchain-local-sweep-guide.md#客户向原地址补款)。[归集记录](../wallet/src/core/sweep-journal.ts)保留每次签名的来款和转出信息。[地址清单](../wallet/src/core/sync-store.ts)从累计证据中排除已归集部分，手动和自动归集只计算新款。五种资产均覆盖手动、连续两次自动、再次手动四轮转出。
- [后台同步](../app/Services/CryptoWalletAddressService.php)支持少付后补款、过期补款和入账后追加，保留原账务及人工审核约束。正常等待链上确认时仍禁止签名，[自动任务](../wallet/src/core/auto-runner.ts)保留有效授权并复查。冲突或异常证据继续停签。每个转出哈希独立上报，订单按地址分笔展示，无需另加后台迁移。
- [换机迁移](../wallet/src/core/migration-records.ts)核对前后轮次和交易位置。旧账户链记录缺少来款元数据时保留占用，需通过已核验的归集档案迁移重建。仅恢复助记词不会恢复原设备的归集记录或自动权限。
- 钱包测试 395 项、Electron 桌面测试 15 项、容量测试 2 项通过。PHP 相关回归 660 项、15091 个断言通过。补充等待确认逻辑后，再次运行相关 303 项、9910 个断言全部通过。后台构建、上传脚本 4 项、Pint、插件协议检查、新增相对链接和 `git diff --check` 通过。使用 SQLite 内存库、模拟链和本地联调，未执行生产 MySQL 迁移、真实转账、正式签名打包或部署。

## 2026-12-22 钱包独立归集及订单归集记录（工作区未提交，未部署）

- 按 [D-130](decisions.md#d-130-独立钱包与订单归集记录) 将桌面钱包版本升至 0.10.0。新增[本机扫描](../wallet/src/core/local-scan.ts)、本机范围授权及[归集回传](../wallet/src/core/sweep-reports.ts)。BTC、LTC、ETH、USDT-ERC20 和 USDT-TRC20 可独立查链，手动首笔确认后可在授权范围内自动归集。换机后须重扫并重新授权。节点要求与操作边界见[独立运行说明](../doc/blockchain-local-sweep-guide.md#独立运行和可选配对)。
- [地址投影](../app/Services/CryptoWalletAddressService.php)和[凭证核查](../app/Services/CryptoWalletSweepCheckService.php)允许证据完整的少付、多付和迟到款归集。迟到款尚未达到确认数时继续在原轮询上限内核验。订单审核、商户入账和取款保持独立。本阶段对已签名地址的限制由 [D-131](decisions.md#d-131-同一地址的补款归集) 取代。
- 通过现有部署迁移建立[归集记录表](database.md#钱包归集回传记录)。[设备回传接口](../app/Services/CryptoWalletSweepService.php)验证签名设备的渠道、商户与订单地址关系，按地址和哈希去重。[订单区块链信息](../resources/views/filament/resources/order-resource/crypto-blockchain.blade.php)显示钱包上报的净额、首次确认时间和可复制的交易哈希。独立运行的记录在配对并匹配地址后补传。
- 验证通过。钱包 375 项测试，Electron 桌面 15 项，PHP 相关回归 652 项、14846 个断言（含 30 项编译钱包与 Laravel 本地联调），后台上传脚本 4 项。前端构建、Pint、插件协议检查、钱包 8 条路由、文档新增相对链接和 `git diff --check` 通过。使用 SQLite 内存库、模拟节点及本地管道，未在生产 MySQL 上迁移，未进行真实资金转账、三平台正式签名发布或线上部署。

## 2026-12-22 钱包支持独立 API 站点（工作区未提交，未部署）

- 按 [D-129](decisions.md#d-129-钱包独立站点) 增加可选的 `WALLET_BASE_URL`。[配对弹窗](../resources/views/filament/resources/payment-method-resource/wallet-pairing.blade.php)显示钱包 HTTPS 地址，[钱包访问服务](../app/Services/CryptoWalletAccessService.php)统一用于配对、导出与设备校验。原 `APP_URL`、收款链接、手填 BTC xpub 和主网验收范围保持不变。既有部署在留空时沿用原站点。
- [部署预检](../app/Console/Commands/WalletPreflight.php)检查显式配置，并已由 `deploy.sh` 调用。已配对主网钱包不能靠撤销和重新配对切换域名，详见[部署手册](../doc/deployment.md#325-钱包只读同步与离线清单)。
- SQLite 内存库启用编译版钱包联调，PHPUnit 390 项通过，桌面主网测试 6 项通过。隔离配置缓存核实两个域名独立，Pint、PHP 语法、前端构建与差异检查通过。未修改生产环境或验证线上 Nginx 转发。

## 2026-12-22 钱包改为 Mac 本机签名与后台上传（工作区未提交，未部署）

- 按 [D-128](decisions.md#d-128-钱包本机打包签名与后台上传) 移除钱包的两份 GitHub 工作流和服务器下载、补建逻辑，保留商城插件工作流。双击 [打包钱包.command](../wallet/打包钱包.command) 或使用[本机命令](../wallet/scripts/local-release.mjs)按已提交的分支源码生成一份三平台签名 ZIP。复用原渠道发布密钥与 Windows 证书。桌面功能和版本保持 0.9.6，已发布的正式版本不可覆盖。
- 「平台管理 → [钱包版本发布](../app/Filament/Pages/WalletRelease.php)」仅启用的超级管理员可用。[分片上传](../app/Services/WalletReleaseUpload.php)绑定操作者、上传 ID、大小与版本，临时文件私有存放并定期清理。[发布服务](../app/Services/WalletReleaseService.php)核对站点版本、三个平台的清单签名及文件摘要，完成后整版切换。部署和调度继续复核本地版本。使用和升级见[部署手册](../doc/deployment.md#3211-钱包本机打包与后台发布)。
- 隔离环境使用临时签名材料，在 Apple Silicon Mac 上跑通 main 与 dev，每渠道通过钱包测试 351 项、Electron 测试 15 项、Mac 与 Linux 归档检查 2 项和 Windows 安装包静态检查 1 项。另用双击脚本生成约 406 MiB 的正式格式测试包，分 464 片交给真实 PHP 发布服务，在临时目录验证三个平台。PHP 8.3 / SQLite 内存库相关回归 405 项、9,548 个断言通过，含编译客户端联测。前端 76 项通过，Chrome 隔离检查两种宽度及模拟上传。前端构建、Pint、Shell 语法和差异检查通过。
- 未使用正式私钥，未上传或部署生产版本。Windows 原生安装和 Linux 桌面启动尚未验证。Windows 独立验收使用 [PowerShell 脚本](../wallet/scripts/test-windows.ps1) 和单独保存的检查文件。

## 2026-12-22 商户 API 邮编选填（工作区未提交，未部署）

- 为支持未采集邮编的商城，[建单请求](../app/Http/Requests/Api/CreateOrderRequest.php)允许省略邮编或提交空值。[地址校验](../app/Support/ShippingAddress.php)继续检查美加州省代码及非空邮编格式。[下单服务](../app/Services/OrderCreationService.php)按原来源复核组合子单和补建地址，不修改历史快照。公开收款页和手工表单保留原有规则。见 [D-127](decisions.md#d-127-商户-api-邮编选填)。
- 同步[接口手册](../doc/api.md#美加收货地址校验)、双语在线文档和[部署说明](../doc/deployment.md#插件开发与-api-同步规范)。WordPress PayPal 和信用卡 1.3.1、OpenCart 3 和 4 各 1.2.1 均省略空邮编，保留旧版 422 地址提示。无需迁移。四包已在本地构建，未发布。
- PHP 8.3 下，SQLite 内存库相关回归通过 457 项，跳过的 OpenCart 存储测试已在独立 MySQL 8.0.33 实例补跑。MySQL 的存储、[地址](../tests/Feature/OrderShippingAddressTest.php)和商城契约测试共 72 项通过。Pint、变更文件 PHP 语法、插件 PHP 7.4 目标语法解析、协议与 HEAD 基线检查、ZIP 结构及校验值均通过。未运行全仓测试或真实商城、支付渠道联调。

## 2026-12-22 正式版钱包内置更新与升级后恢复归集（工作区未提交，未部署）

- 按 [D-126](decisions.md#d-126-正式版钱包内置更新) 发布设计将钱包版本提升至 0.9.6，平台归集最低版本保留 0.9.5。正式构建内置已有发布公钥及 Windows 证书指纹。[设备接口](../routes/wallet.php)复用配对身份，在原站提供当前正式版清单、签名及本平台归档。首次手动安装、定时检查、用户确认和三端验收见[部署手册](../doc/deployment.md#钱包内置更新)。
- [下载器](../wallet/src/core/update-download.ts)检查签名、递增版本、平台、长度及摘要。[更新流程](../wallet/src/core/updates.ts)仅在本机确认后准备安装。[自动归集](../wallet/src/core/auto-runner.ts)等待在途交易核清，停止发起新交易，超过 15 分钟取消本次安装。[替换程序](../wallet/src/update-installer.ts)保留用户目录和系统密钥库。重启后按原有无人值守流程复核设备、权限、交易记录和额度，手动钱包保持锁定。
- 隔离 SQLite 钱包回归 317 项和[编译钱包联测](../wallet/test/laravel-interop.mjs) 30 项通过，包含设备签名下载、客户端验签及撤销拒绝。钱包 351 项、Electron 15 项、浏览器配置包 6 项通过。初次候选包自检出现更新 IPC 未注册提示，改由主进程推送初始状态，重新构建后 macOS 启动和 Linux 归档两项通过。TypeScript 构建、Pint、相对链接和差异检查通过。
- 当前环境缺少 makensis 和 Windows 运行环境。[Windows 预检](../wallet/test/windows-update.e2e.mjs)已接入正式版发布作业，本机仅核对脚本语法。macOS 候选包使用 Ad Hoc 签名，未公证。未执行全仓 PHP 回归、正式发布、真实资金操作或两版正式包在三种系统上的升级与重启验收。

## 2026-12-22 平台主网钱包无人值守自动归集（工作区未提交，未部署）

- 按 [D-125](decisions.md#d-125-平台钱包无人值守自动归集) 将最低正式版提高至 0.9.5。只有永久配对、归属人已允许自动归集的平台主网渠道可在本机选择无人值守。默认仍限时。首次试运行和本机确认后由[系统密钥库封存受限授权](../wallet/src/core/unattended.ts)，通过[登录启动](../wallet/src/startup.ts)在原用户登录后恢复，锁屏和关窗保留后台任务。手动钱包不自动解锁。停签、锁定钱包或更换配对会清除对应授权，迁移包不携带该授权。
- [钱包接口](../app/Services/CryptoWalletDeviceService.php)增加签名请求 `GET /wallet/v1/bindings?automatic=1`。[调度器](../wallet/src/core/auto-runner.ts)在试运行、启用及每轮执行前复核，保留每笔归集凭证、交易占用和 UTC 预算。修正有交易待确认时撤权后未立即释放内存授权的问题，覆盖状态核查后紧急暂停、密钥库暂不可用、恢复期间手动停签和重新配对。见[操作手册](../doc/deployment.md#无人值守自动归集)。
- 隔离 SQLite 的 250 项服务端回归及 30 项编译钱包联测通过。钱包 327 项、Electron 14 项、浏览器配置包 6 项通过。Electron 测试使用隔离用户目录，系统登录注册用模拟接口。TypeScript 构建、Pint、链接和差异检查通过。未执行全仓 PHP 回归、正式发布、真实资金操作或三平台实机重启验收。当前 macOS 构建未公证，须在目标机核对登录项和密钥库授权。当前环境缺少 makensis，未打包 Windows 安装程序。

## 2026-12-22 平台主网设备永久配对和本机持续运行（工作区未提交，未部署）

- 按 [D-124](decisions.md#d-124-平台归集设备永久配对和本机持续运行) 调整[设备服务](../app/Services/CryptoWalletDeviceService.php)和[后台授权](../app/Services/CryptoWalletAccessService.php)。[迁移](../database/migrations/2026_12_22_122254_allow_non_expiring_channel_devices_on_crypto_wallet_devices_table.php)允许平台主网归集设备无到期日，新增可选设备名，撤销旧临时渠道授权和待用码。单商户与测试网仍为 30 天。暂停保留配对，仅原归属人可用动态码恢复，撤销和换机立即使旧设备失效。
- 正式版最低 0.9.4。[自动策略](../wallet/src/core/auto-policy.ts)新增本机可选持续运行，保留限时默认值、试运行确认、UTC 每日预算和单笔限额。锁屏、休眠、锁定钱包及退出会停止执行。复用既有部署脚本的增量迁移和发行预检，见[操作手册](../doc/deployment.md#绑定钱包的主网归集)。
- PHP 8.3 隔离 SQLite 及编译钱包互操作首轮测试进程在设备名称参数更新前加载服务，3 项报参数不符。更新完成后分组复跑 1,396 项通过。独立 MySQL 8.0.33 验证空库迁移、回滚及重迁，290 项通过。钱包 312 项、Electron 13 项和浏览器配置包 6 项通过。Pint、PHP 语法、链接及差异检查通过。未执行全仓测试、正式构建发布或真实资金交易。

## 2026-12-22 平台钱包直接授权归集与加密换机（工作区未提交，未部署）

- 按 [D-123](decisions.md#d-123-平台归集后台授权与钱包换机) 取代上期的平台渠道部署核准。[主网策略](../app/Support/CryptoNetworkPolicy.php)和[预检](../app/Console/Commands/WalletPreflight.php)只对商户自有钱包使用归集部署名单和验收摘要。平台归集核对当前正式签名发行、总开关及币种。[自动开关](../database/migrations/2026_12_22_120428_add_crypto_mainnet_platform_automatic_to_system_configs.php)默认关闭。保留手填 BTC 和测试网行为。
- [钱包管理](../app/Filament/Support/WalletAccessAction.php)由原归属人使用动态验证码选择手动或另允许自动，查看设备指纹和办理换机。[模式迁移](../database/migrations/2026_12_22_120413_add_sweep_mode_to_crypto_wallet_devices_table.php)撤销此前无模式的渠道授权。换机签发立即撤销本渠道归集和查账设备及待用码。常规部署已包含增量迁移、正式包同步和预检。
- 桌面 0.9.3 正式包取消主网启动变量，保留本机授权、目标核对和试转。[迁移包](../wallet/src/core/migration.ts)保护原加密备份和[本机记录](../wallet/src/core/migration-records.ts)。恢复时重新封存历史，保留补费、待核对记录和预算，不恢复设备授权。逻辑记录最大 60 MiB，超限拒绝导出。详见[上线和换机操作](../doc/deployment.md#绑定钱包的主网归集)。
- PHP 8.3 隔离 SQLite 及编译钱包互操作首轮发现设置总数断言未更新，修正后扩大回归 1,389 项、19,383 个断言通过。双语提示复测 38 项通过。独立 MySQL 8.0.33 空库迁移、最新三项回滚再迁移通过，回归 369 项，更新后重点复测 146 项通过。钱包 308 项、Electron 12 项、浏览器配置包 6 项通过，含两套隔离桌面配置间离线迁移。Pint、PHP 语法、相对链接及差异检查通过。
- 未执行仓库全量测试、三平台正式构建发布或真实链上操作。正式站仍须有可用的 0.9.3 或更新签名发行，现场核实旧机停签、在途交易和新机小额到账。旧快照不能反映导出后发生的交易，后台撤销不改变已签名交易。

## 2026-12-22 平台主网钱包按渠道授权归集（工作区未提交，未部署）

- 按 [D-122](decisions.md#d-122-平台主网钱包由支付方式归属人按渠道授权归集) 改造[钱包管理](../app/Filament/Support/WalletAccessAction.php)、[设备授权](../app/Services/CryptoWalletAccessService.php)和[主网核准](../app/Support/CryptoMainnetRollout.php)。仅原归属人可确认现有及后续分配并用动态码授权。超级管理员可暂停和撤销他人渠道，恢复须原归属人重新授权。单商户对账、商户自有钱包和测试网独立。
- [迁移](../database/migrations/2026_12_22_113958_enable_channel_pairing_for_crypto_wallet_devices.php)增加渠道暂停时间、可空设备商户和同步分配标识。复用部署脚本的增量迁移和钱包预检。[渠道同步](../app/Services/CryptoWalletChannelService.php)逐次核对有效分配，逐笔按订单商户对账，重新分配后作废旧引用。[桌面钱包](../wallet/package.json)升至 0.9.2，渠道共享试转、目标及自动额度，禁止跨商户批量签名。上线前按[操作手册](../doc/deployment.md#绑定钱包的主网归集)复核现有分配、验收渠道和新签名包，新增商户无需修改部署配置。
- PHP 8.3 的 SQLite 内存库扩大回归 1,352 项通过，补充模板变更检查后的重点复测 203 项通过，含 30 项编译钱包互操作。隔离 MySQL 8.0.33 验证迁移、外键、空库回滚重迁和 402 项回归。首次发布切换测试受固定测试缓存路径干扰，取消该路径后通过。钱包 301 项、Electron 11 项及浏览器钱包包校验 6 项通过。Electron 自动试运行提示曾等待超时，单项与整套重跑通过。Pint、PHP 语法和差异检查通过。未做仓库全量测试、正式发布、真实节点或资金交易。

## 2026-12-22 平台钱包按商户分配收款（工作区未提交）

- 按 [D-121](decisions.md#d-121-平台钱包按后台分配收款) 调整[主网收款筛选](../app/Support/CryptoNetworkPolicy.php)。平台绑定钱包通过后台启用和分配，新增商户不再需要部署授权。保留主网开关、商户与保管方校验、来源冲突检查和全部归集授权。无新增迁移或切换操作。
- [支付方式列表](../app/Filament/Support/WalletCheckoutStatus.php)显示平台收款配置与归集登记情况，按商户筛选可核对实际授权。[预检](../app/Console/Commands/WalletPreflight.php)分开报告收款和归集，只有归集需要发行包和验收记录。同步中英文说明、环境示例和[操作手册](../doc/deployment.md#平台钱包后台分配收款)。
- 最终版使用 PHP 8.3。SQLite 内存库及编译客户端互操作等相关测试 331 项、7,567 个断言通过。独立 MySQL 8.0 测试库 187 项、2,314 个断言通过，其中排除限定 SQLite 的客户端互操作组。Pint、PHP 语法和差异检查通过。未执行仓库全量测试、生产部署或真实链上交易。

## 2026-12-21 商户自有钱包默认仅收款（工作区未提交）

- 按 [D-120](decisions.md#d-120-商户自有钱包收款与归集分开验收) 调整[主网收款筛选](../app/Support/CryptoNetworkPolicy.php)。商户自有钱包在收款条件满足后可直接使用原绑定，无需重新导入、安装包或归集验收报告。无数据迁移，保留原启用状态和地址序号。系统级渠道、手填 BTC xpub 和归集各自的授权规则保持有效。
- [预检](../app/Console/Commands/WalletPreflight.php)区分收款与归集，并在[部署及定时检查](../routes/console.php)中核对已启用的商户钱包资产。同步中英文提示、[环境配置](../config/crypto-mainnet.php)和[部署说明](../doc/deployment.md#商户自有钱包仅收款)。升级前检查已启用渠道，收款名单为空时商户自有钱包按后台开关收款。
- PHP 8.3、隔离 SQLite 内存库。首轮链上、钱包、路由及部署回归 1,167 项通过。补充混合渠道检查后，最终复测 204 项、6,878 个断言通过，含编译钱包本地互操作。Pint、PHP 语法、插件协议和差异检查通过。未运行全量测试、MySQL 专项、生产部署或真实链上交易。

## 2026-12-21 钱包从 GitHub 直接发布到本机（工作区未提交）

- 按 [D-119](decisions.md#d-119-钱包从-github-直接发布到本机) 移除钱包专用 OSS 配置、上传、回读和超时重试。[站点同步](../app/Services/WalletReleaseService.php)从 GitHub 拉取签名 ZIP，在本机暂存、校验三平台后整版发布。原渠道公钥、补建、正式版防降级和下载权限继续生效。业务 OSS 与远端历史对象保持不变。
- 每个渠道保留最近 4 个完整版本，实际发布或复核当前版本后清理。同步调整[部署说明](../doc/deployment.md#3211-钱包本机打包与后台发布)、示例配置、[签名配置模板](../wallet/scripts/init-signing.mjs)及跨语言回归。既有部署的 OSS 发布方式在重新部署后自动切换，私有仓库需配置 Actions 读取凭据。
- PHP 8.3、隔离 SQLite 内存库，发布、部署、后台下载和预检回归共 204 项、2,111 个断言通过。钱包构建及 295 项测试、Pint、PHP 与部署脚本语法、插件协议、文档相对链接和差异检查通过。使用模拟 GitHub 响应和临时签名包，未执行全量 PHP 测试、真实远端下载、生产部署或线上文件清理。

## 2026-12-21 恢复手填 BTC xpub 渠道收款（工作区未提交）

- 部署日志显示主网名单为空，原手填渠道也没有桌面钱包绑定。按 [D-118](decisions.md#d-118-手填-btc-xpub-仅收款) 增加[按商户和渠道授权](../app/Support/BitcoinXpubCheckout.php)，让原支付组和指定渠道继续使用旧收款分支。保留主网开关、商户分配、链参数、历史来源与限额校验。授权不提供归集能力。
- [部署预检](../app/Console/Commands/WalletPreflight.php)与[定时复查](../routes/console.php)分别处理手填和钱包模式，复用[地址分配服务](../app/Services/CryptoAddressAllocationService.php)校验恢复地址。更新配置示例及中英文后台提示。上线需按[部署手册](../doc/deployment.md#3213-手填-btc-xpub-仅收款)核准指定范围，不增加数据迁移或商户 API 字段。
- PHP 8.3、SQLite 内存库。首次合并回归触及 128 MB 限制，分组调整测试进程上限后，链上收款与路由 391 项、后台和派生 55 项、部署脚本 74 项、编译钱包隔离联调 30 项均通过。钱包构建、PHP 语法、Pint、插件协议和差异检查通过。未执行全量测试、MySQL 专项、生产部署或真实主网收款。

## 2026-12-21 Windows 钱包安装后自检超时（工作区未提交）

- [dev #3](https://github.com/tkloespikgit/sscpay-server/actions/runs/50725563610) 的安装后自检等待程序退出超过 120 秒。原日志无法区分正常启动和拒绝指定数据目录两个用例。原实现在应用退出期间同步删除 Chromium 仍可能占用的目录，存在文件锁和未处理异常风险，实际阻塞位置尚未在 Windows 复现。
- [主进程](../wallet/src/main.ts)在受测试进程管理的自检中记录阶段，失败时退出，避免异常弹窗。[Windows 测试](../wallet/scripts/test-windows.ps1)在子进程结束后清理各自的临时目录，同时核对退出码、完成标记及临时目录和用户目录下的嵌套数据库文件。保持 120 秒限制和原有验签、沙箱、系统加密检查。排查见[部署手册](../doc/deployment.md#3211-钱包本机打包与后台发布)。
- [打包回归](../wallet/test/packaged.e2e.mjs)在旧包上因缺少父进程可核对的标记失败，新 dev 包通过 macOS 隔离启动和 Linux 归档检查。钱包测试 295 项、桌面测试 11 项通过。Windows 交叉打包、静态解包及临时证书验签通过。macOS PowerShell 使用模拟子进程验证 11 种情况，含缩短测试计时的超时清理。原生 Windows 安装和系统加密仍须用新提交验证。

## 2026-12-21 Windows 签名工作流显式传递环境凭据（提交 caf3bad）

- 按授权更新 GitHub 的两个 dev 环境中已有的 Windows 证书、密码和发布私钥，重跑 [dev #2 的失败任务](https://github.com/tkloespikgit/sscpay-server/actions/runs/50722856292/attempts/2)。原提交 `fc8d7dd` 的签名步骤仍收到空值，未产出可发布的签名包。未更改正式环境或 OSS 凭据。
- 发布工作流在程序和安装包签名时分别按名称传入证书和密码。签名工作流声明两项必填，保留分支对应的环境限制。[签名脚本](../wallet/scripts/sign-windows.mjs)单独报告空值。[部署手册](../doc/deployment.md#3211-钱包本机打包与后台发布)补充首次升级时识别旧版脚本的办法。
- 部署与钱包发布 PHP 回归通过 181 项、996 个断言，钱包测试通过 295 项。使用临时证书交叉打包，验证 Windows 主程序、卸载程序、安装程序签名和发布清单。Pint 和 actionlint 通过。修复须随新提交在 dev 验证 GitHub 环境凭据传递、Windows 原生安装及站点同步。

## 2026-12-21 钱包由站点拉取签名包并写入现有 OSS（提交 fc8d7dd，测试站部署状态待核实）

- 发布工作流保留双渠道、三平台签名和安装测试，改为保存完整签名 ZIP。移除 CI 的 OSS 直传脚本及存储凭据依赖。[签名初始化工具](../wallet/scripts/init-signing.mjs)只生成签名配置和不含访问密钥的模板。
- [站点同步](../app/Services/WalletReleaseService.php)发现缺包时，由服务器核对 GitHub 仓库、工作流、渠道和摘要，验签后上传、回读并拒绝同版覆盖。两站使用站点原有 OSS 连接和各自的桶根目录，不更改业务前缀。共享访问凭据不提供目录级权限隔离。旧专用连接保留读取方式。遇到 OSS 连接超时时，对单次请求做有限重试。上传响应超时先查是否已写入，再决定补传或只做回读。
- 见[部署手册](../doc/deployment.md#3211-钱包本机打包与后台发布)。常规发布在服务器添加只读 `WALLET_ARTIFACT_TOKEN` 即可。补建仍须另行启用。首次部署前清理冲突的旧设置，确认当前分支、PHP 扩展及调度器。
- PHP 8.3、隔离 SQLite 内存库、启用编译客户端互操作，钱包、后台下载和部署回归共 382 项、7,989 个断言通过。钱包单元与集成测试 294 项、Electron 桌面测试 11 项通过。Pint、actionlint、部署脚本语法、插件协议和差异检查通过。GitHub HTTP 使用模拟响应，未推送代码、运行远端构建或发布正式安装包。
- 本机使用临时签名、小型测试文件与真实站点 OSS，在两个渠道各完成 9 个对象的上传、回读、隔离目录发布和重复同步。连接有间歇性超时，整轮重试曾失败，改用测试端逐请求重试后通过。测试对象包括中断时写入的对象均已按内容核对并清理。生产代码对超时的重试次数、读取中断、上传响应丢失和禁止覆盖另有模拟回归。正式网络、大文件和完整远端流水线仍需在首次部署时验证。

## 2026-12-20 钱包 0.9.1 分渠道自动发布（工作区未提交，未部署）

- 测试站原先只会等待正式版。按 [D-117](decisions.md#d-117-钱包分渠道构建与部署补建) 接入 dev / main 流水线、[签名初始化](../wallet/scripts/init-signing.mjs)、按提交补建 和后台下载状态。开发版独立安装、独立存储、仅限测试网。正式版保留主网默认关闭和原有审批。
- PHP 8.3 隔离 SQLite 内存回归 375 项、7965 个断言通过，开启编译版跨语言测试。钱包单元及集成测试 293 项、Electron 桌面测试 11 项通过。使用临时密钥验证双渠道的 macOS 启动与 Ad Hoc 签名、Linux 归档、Windows 交叉打包与验签。前端构建、插件协议检查、钱包依赖审计、工作流语法和 Pint 通过。
- 未执行真实 GitHub 或 OSS 发布、Windows / Linux 原生安装或主网转账。首次上线按[部署手册](../doc/deployment.md#3211-钱包本机打包与后台发布)配置分支保护、四个环境、签名材料与存储权限。留足空间存放测试版历史文件。

## 2026-12-19 美加收货地址建单前校验（当前工作区，未部署）

- 原请求只读取可选的 `zip`，单传 `postal_code` 时可能把空邮编保存并发送到付款站。[建单请求](../app/Http/Requests/Api/CreateOrderRequest.php)、收款链接和手工表单接入[共用校验](../app/Support/ShippingAddress.php)。保留美国 ZIP+4，分别检查美加邮编格式和两位州省代码。已按用户要求移除邮区匹配，`IL` 和 `99504-0932` 可以一起提交。签名和其他国家的必填规则保持原样。见 [D-116](decisions.md#d-116-美加收货地址在建单前校验)。
- 首次请求被拒返回 HTTP 422 及字段提示，不落库、不请求支付站、不影响渠道失败次数，修正后可重新签名并使用原商户单号。[下单服务](../app/Services/OrderCreationService.php)在旧单补建和组合单生成子单时复核已存地址，异常时保留原快照，须核对旧单与支付站记录。未回填历史地址，未调整手工入口的启用状态。
- 更新中英文 API 1.0 / 2.0 文档及四个商城插件。WordPress PayPal、信用卡均为 1.3.0，OpenCart 3、4 均为 1.2.0。旧 OpenCart 如发送州省全称需同步升级。见[部署说明](../doc/deployment.md#插件开发与-api-同步规范)和[接口示例](../doc/api.md#美加收货地址校验)。
- 移除邮区匹配后，PHP 8.3 / SQLite 内存库下的[地址回归](../tests/Feature/OrderShippingAddressTest.php)、下单、组合付款、收款页、商城契约、插件分发与 API 文档等相关测试共 637 项通过，8,498 个断言。收款页与组合付款 JavaScript 38 项、Pint、插件目标语法解析、协议及 HEAD 基线检查、四个 ZIP 重新构建与内容校验通过。此前已验证前端构建和部署脚本。未运行全量套件、MySQL 专项或真实商城及 PayPal 联调。未发布插件。

## 2026-12-19 SSCPay Wallet 0.9.0 主网开发与隔离验收（当前工作区）

- 按[第九至十四阶段](sscpay-wallet-development-plan.md#主网验收与运行)接入 BTC、LTC、ETH、USDT-ERC20、USDT-TRC20 的主网链参数和手动、自动执行路径。默认关闭。主网 ETH 和 TRX 专户使用独立硬化账户。每次解锁按站点、保管方、商户和来源授权，已归档交易撤权后仍能查链。上次版本的测试网截图只说明操作流程。
- [收款准入](../app/Support/CryptoNetworkPolicy.php)覆盖路由、指定渠道、快照、地址和新报价。保留已创建订单的监听、核验及幂等。主网整包禁止跨保管方复用，旧绑定冲突、原代理停用或商户改归属时阻断新收款。共享渠道核查设备冲突和逐商户验收范围。新增[运行开关及索引](database.md#钱包配置导入)并保留历史审计。
- [准入核对](../app/Console/Commands/WalletPreflight.php)接入发布后检查与每节点定时任务。按[运行手册](../doc/deployment.md#3212-钱包主网准入与停签)独立验签和复核后才配置逐范围记录。更换 APP_URL、保管人、商户、支付方式、来源或已发布版本后，原记录不再适用。部署人员对报告原件和范围负责。记录本身不证明真实交易或独立复核人身份。
- 钱包 286 项、桌面 11 项、候选打包和签名 4 项通过，网站前端构建与配置包浏览器校验 6 项通过。macOS Apple Silicon 本机启动通过，Windows x64 和 Linux x64 已核验制品，未在对应系统启动。三平台使用临时验收签名，未正式发布。PHP 与钱包的 30 组隔离管道测试覆盖五资产、两种环境和三类保管人，另用合成制品验证证据工具输出、签名和 PHP 放行规则。
- PHP 8.3、SQLite 内存库和编译后钱包的扩大回归共选中 1,444 项，1,441 项通过、18,649 个断言，3 项专属 MySQL 的测试已另在独立实例上通过。新增部署告警、安装包同大小篡改与预检定向复测 6 项、86 个断言通过。PHP 语法检查、Pint、部署脚本语法及相对链接检查通过。以上为相关用例，未执行无关的完整项目套件。
- MySQL 8.0.33 使用临时数据目录和禁网 socket，包含 15 项并发测试的首轮 100 项通过。指纹索引迁移、重跑、回滚、恢复通过，组合支付并发单测及最后一轮钱包同步和预检 83 项通过。各轮有重叠。未连接业务库。
- 尚无真实账户、充值通知、正式签名包、主网试收试转或外部独立验收证据。未操作实际资金。不能识别其他站点或其他设备曾否恢复同一助记词，不可由系统开关撤回已发往节点的交易。逐资产保持关闭。

## 2026-12-19 钱包图文教程覆盖五种资产（当前工作区）

- [教程](../app/Filament/Resources/PaymentMethodResource/Pages/WalletTutorial.php)沿用原来的双面板入口和授权。新增 BTC、LTC、ETH、USDT-ERC20 的手动归集和自动策略，和原 USDT-TRC20 共用前置步骤。新增 17 张本机桌面截图，共 41 张。BTC 与 LTC 共用勾选、设置、查链及策略图，分别演示矿工费和目标实收。
- [页面](../resources/views/filament/resources/payment-method-resource/pages/wallet-tutorial.blade.php)新增[手续费对照表](assets/sscpay-wallet-tutorial.png)、按资产和步骤定位、跳过无需补费或回收的分支。刷新保留当前步骤，原有单步骤链接仍可用。示例按钱包 0.8.1 的测试网界面编写，旧手册的通用验收场景与应用当前操作边界已在[手册开头](../doc/blockchain-local-sweep-guide.md)区分。
- PHP 8.3 配合 SQLite 内存库运行下载、权限与导入回归，46 项、1296 个断言通过。钱包侧归集、签名及自动执行相关测试 86 项通过。Chrome 在中英文、浅色和深色、两种电脑与两种手机宽度下核对 164 组截图与布局，另验证资产切换、定位、条件跳转、放大及下载弹窗。前端构建和 Pint 通过。全部使用隔离演示数据，未广播真实交易，未修改钱包执行逻辑或主网限制，未部署。

## 2026-12-19 支付方式增加钱包图文教程（当前工作区）

- 管理后台和商户后台在「支付方式」增加[钱包图文教程](../app/Filament/Resources/PaymentMethodResource/Pages/WalletTutorial.php)，复用归集指南的权限、保管人提示和下载入口。保留原归集指南，未调整收款、配对或签名权限。
- [教程页面](../resources/views/filament/resources/payment-method-resource/pages/wallet-tutorial.blade.php)分为安装与备份、配置收款、配对与收款、手动归集、自动归集五章。用本地后台、客户付款页和 SSCPay Wallet 0.8.1 截取 24 张演示图，叠加编号与红框，支持中英文说明、跳转和放大。[查看页面示例](assets/sscpay-wallet-tutorial.png)。
- PHP 8.3 在 SQLite 内存库运行钱包下载、权限和导入测试，45 项通过，共 1016 个断言。前端构建、Pint 和两端路由检查通过。本地浏览器核对了全部步骤、手机和电脑布局、深色模式、截图放大及下载弹窗。使用隔离数据模拟测试网订单及归集，未发送链上交易，未部署。

## 2026-12-19 macOS 取消 Apple 公证，三平台自有签名直发（当前工作区）

- [钱包版本](../wallet/package.json)和锁文件递增至 0.8.1。0.8.0 保持验收版本，不能直接提升为正式包。按 [D-114](decisions.md#d-114-macos-自有签名与三平台直发)，从发布流程删除单独的 Apple 凭据环境、公证任务和未签名 ZIP 中转。[打包程序](../wallet/scripts/package.mjs)为候选和正式 Mac 包调用同一[本地签名脚本](../wallet/scripts/sign-mac.sh)。三个最终文件仍由同一独立 Ed25519 密钥签署各自的清单，没有改变资金、租户权限或主网限制。
- 首次实测发现 Ad Hoc 签名缺少 Team ID，原强化运行时下虽然验签通过，应用无法加载 Electron Framework。保留运行时强化，仅对主应用和加载框架的助手程序配置库验证例外。[实包测试](../wallet/test/packaged.e2e.mjs)覆盖签名、授权项、隔离启动和篡改识别。[下载区](../resources/views/filament/resources/payment-method-resource/wallet-guide.blade.php)增加中英文系统要求、校验和升级提示。安装与首次配置见[部署手册](../doc/deployment.md#3211-钱包本机打包与后台发布)。
- 0.8.1 本机生成三平台候选包，用[临时私钥](../wallet/test/windows-signing.e2e.mjs)对三份清单签名并复核。临时副本另用一次性密钥构建正式格式，实测 Mac 启动、Linux 解包、Windows 内外签名与安装器内容，三包交给 PHP 隔离发布服务预检、同步和重复同步，结果依次为 `ready`、`published` 和 `unchanged`。重新验签全部通过。钱包 244 项、Electron 桌面 10 项、PHP 8.3 SQLite 内存库 146 项 1432 个断言通过。前端构建、Pint、actionlint、版本检查和 Shell 语法检查通过。
- 未提交或推送，未配置线上凭据、运行远端工作流或上传 OSS。本机站点缺少正式公钥，部署预检跳过。未在 Windows、Linux 原生桌面安装，也未在另一台 Mac 上验证下载后首次启动及升级时的钥匙串授权。自有签名不能保证系统放行。候选包只用于隔离验收，禁止用测试公钥配置生产站点。

## 2026-12-19 Windows 改用自有签名直接分发（当前工作区）

- 按用户要求从发布流程移除 Azure 登录、云签名和 OIDC 写权限。保留三平台一起发布及独立的 Ed25519 发行签名。Windows 使用[独立生成的自签证书](../wallet/scripts/create-windows-certificate.sh)，受保护任务加签主程序、卸载器和最终安装器，按证书指纹验证。详见 [D-113](decisions.md#d-113-windows-自有签名与后台直发) 与[首次设置](../doc/deployment.md#windows-证书与原生回归)。
- [后台下载区](../resources/views/filament/resources/payment-method-resource/wallet-guide.blade.php)中英文提示说明 Windows 信任限制，提供只读的文件摘要和证书指纹核对方式。未变更支付流程、资金权限和数据库。
- PHP 8.3、SQLite 内存库 45 项、567 个断言，钱包 244 项，另有[真实 Windows 文件自签回归](../wallet/test/windows-signing.e2e.mjs)通过。用临时证书签署 0.8.0 候选包内外三份程序，重组安装包、解包、比对、Ed25519 验签及篡改拒绝均通过。临时工作区另用 0.8.1 模拟流水线两个签名阶段，核对归档及版本。PowerShell 自签文件校验、前端构建、Pint、actionlint 通过。
- 自签证书可能触发 Windows 安全警告。未改变系统信任，未执行 Windows 原生安装及卸载。临时密钥已清理，验收包只保留公钥。没有生成或上传正式私钥、触发线上工作流、提交软件商店或生产发布。正式签名环境仍须一次性配置。

## 2026-12-19 Windows 钱包与三平台自动发布（当前工作区）

- 新增 [Windows x64 安装器](../wallet/scripts/windows.nsi)、[运行目录检查](../wallet/src/core/windows.ts)和两轮 Authenticode 签名。主程序与卸载器先签，安装器再签，独立 Windows 任务校验发布者和时间戳并运行安装测试。更新 Apple 证书申请说明（现已由 [macOS 自有签名](../doc/deployment.md#macos-自有签名与安装)替代）及 [Windows 发布配置](../doc/deployment.md#windows-证书与原生回归)。
- [后台](../resources/views/filament/resources/payment-method-resource/wallet-guide.blade.php)增加 Windows 下载及中英文验签提示。三份归档、三份清单、三份签名均通过才发布。旧双平台本地目录继续提供原版。新部署仍执行同一条 `wallet:sync`。见 [D-112](decisions.md#d-112-windows-钱包签名与三平台发布)。
- 本地验证通过。PHP 8.3、SQLite 内存库下 140 项、1232 个断言，钱包 244 项，macOS 桌面回归 6 项。已构建 0.8.0 三平台候选包。macOS 隔离启动，Linux 解包核对，Windows 使用 7-Zip 和 PowerShell 检查实际安装包中的 x64 主程序、卸载器和版本。另在临时副本模拟 0.8.1 两步打包及同版覆盖拒绝。前端构建、Pint、actionlint 和工作流脚本语法检查通过。
- 本机为 Apple Silicon，未运行原生 Windows 安装、重装、拒绝降级、启动和卸载，未使用 Azure 或 Apple 真实凭据。临时密钥及模拟 OSS 仅用于回归。未推送、上传或生产发布。候选包禁止商户分发。Windows 原生用例须在正式发布前由流水线通过。

## 2026-12-19 钱包版本检查与自动发布（当前工作区）

- 为消除每次手工发布的步骤，在受保护的主分支工作流接入递增版本检查、双平台构建、Apple 签名与公证、Ed25519 清单签名、私有 OSS 回读和同名冲突拒绝。服务端支持独立的只读存储配置，未增加数据库迁移或修改资金授权。
- [部署脚本](../deploy.sh)恢复服务后自动运行[预检与同步](../app/Console/Commands/SyncWalletRelease.php)，[计划任务](../routes/console.php)每十分钟补查。旧版继续服务到新包齐备。[支付方式归集指南](../resources/views/filament/resources/payment-method-resource/wallet-guide.blade.php)显示受权限保护的安装包、清单、签名和 SHA-256。见 [D-111](decisions.md#d-111-钱包随部署自动发布) 和[首次配置](../doc/deployment.md#3211-钱包本机打包与后台发布)。
- 验证通过。PHP 8.3、SQLite 内存库下的发布、部署、下载权限及既有插件回归共 130 项、1117 个断言。钱包测试 240 项，含临时 Ed25519 密钥、模拟 OSS 中断与冲突以及 Node 签名、PHP 发布、客户端下载验签互操作。候选包两项检查通过，macOS 已隔离启动，Linux 仅检查归档。临时副本递增到 0.8.1，实际完成两平台未签名构建并核对界面及版本。前端构建、两条下载路由、脚本语法及 Pint 均通过。
- 项目仍为 0.8.0 验收版，预检跳过。未执行线上工作流、Apple 正式签名公证、真实 OSS 上传、生产部署或主网转出。Windows 暂无分发包。使用真实证书和环境前须验证分支保护、凭据、存储授权及多节点切换。

## 2026-12-19 SSCPay Wallet 第八阶段本地安全验收与上线准备（当前工作区）

- [钱包 0.8.0](sscpay-wallet-development-plan.md#第八阶段验收)提供网络状态、[后台中英文归集指南](../resources/views/filament/resources/payment-method-resource/wallet-guide.blade.php)、[逐资产证据表及离线核对工具](sscpay-wallet-development-plan.md#124-逐链证据表)、[安装验签与回退](../doc/deployment.md#3210-钱包候选包与回退)。Linux 提供图形桌面用户服务。无需新依赖、平台迁移或在支付服务器常驻签名进程。见 [D-110](decisions.md#d-110-钱包候选包与逐链安全验收)。
- 修正历史配对可取得归集凭证、部分手动路径遗漏其他渠道恢复地址和 ERC20 补费账户检查的问题。五个分支在发送前复核，签后撤权保留原交易和占用。BTC/LTC 在应用入口外的底层签名函数也禁止主网。加固[本地 SQLite 文件和恢复文件](../wallet/src/core/local-file.ts)、来源读取、候选筛选、[Linux 会话检查](../wallet/src/linux-session.ts)和启动参数限制。
- PHP 8.3.35、SQLite 内存库相关回归 1,211 项、12,104 断言通过。随后保留[三种保管人 × 五资产跨端回归](../tests/Feature/CryptoWalletSyncTest.php)，打开 `SSCPAY_WALLET_INTEROP=1` 重跑钱包组 149 项、3,508 断言通过，包含 15 个跨端用例、396 次签名请求，和前述套件有重叠。进程管道连接真实 Laravel 路由和[编译客户端](../wallet/test/laravel-interop.mjs)，密钥库及入账为测试替身，核对越权、撤权、历史只读、另一商户正常和账本未变。独立临时 MySQL 8.0.33 的钱包与并发测试 136 项、1,328 断言通过，包含[三进程兑换配对码和跨商户并发导入](../tests/Feature/MySqlSettlementConcurrencyTest.php)。
- Node 26.13.1 钱包测试 237 项通过，含五资产[进程中断恢复](../wallet/test/crash-recovery.test.ts) 10 项，子进程分别在写入中及提交后被强制终止，使用模拟的签名密文验证真实 SQLite 事务与占用。Electron 10 项、根前端 69 项、分发包检查 2 项通过。根前端和桌面构建、Pint、5 条设备路由、部署脚本语法和空白检查通过。本次钱包 `npm audit` 未报告已知漏洞。
- [容量测试](../wallet/test/capacity.acceptance.ts)两项通过，单个 Sepolia 来源派生 366,000 个测试地址，写入 3,660 个批次，模拟 36,600 个已占用来源。一轮对比中空队列扫描从 19,979 ms 降至 78 ms，新增索引使测试库从约 346 MB 增至 437 MB。500 条后中断、限流、超时、重启续传共 2,000 条并筛选 200 笔候选耗时 2,932 ms。最终复跑空队列扫描 80 ms，断点追赶 2,591 ms。另用 4,000 个 BTC 地址核对同交易不同输出，最终复跑 8 ms。以上为本机样本，无法据此推算平台全链路峰值或全部历史地址积压时的吞吐。
- 本地 `wallet/release/` 的 macOS arm64 ZIP 摘要为 `5a215bb050950771311130da93f9a9f9fb458c8721d62077ff3a402d564e0184`，Linux x64 tar.gz 摘要为 `b4c3cb1a9d1eb4e730658f003fd1ff3a8888079c0042bd2b1f1421ff391fdcf8`。已比对两个包中的编译模块、界面和清单，macOS ad hoc 签名检查及临时目录真实启动通过，Linux 仅静态检查。两套五资产空证据表均按预期被拒绝。归档和空表仅为本机产物，重新构建后必须重新核对摘要。
- **未放行。** 未使用真实钱包或资金，未在生产安装、部署、启用自动归集。两包均无正式发布签名，尚缺 Apple 公证、独立安全复核、Linux 实机锁屏与系统密钥库、跨物理设备恢复、硬件断电、实际 TLS 与回调、逐链真实收款归集和取款、平台容量及逐链小额试运行证据。五种资产主网转出全部保持关闭。

## 2026-12-19 SSCPay Wallet 第七阶段五资产限时自动归集（当前工作区）

- [钱包 0.7.0](sscpay-wallet-development-plan.md#第七阶段试用)提供默认关闭的本地开关、试运行、来源与网络级停止、全局急停、脱敏告警及导出。按原保管方、订单商户、来源和资产分别授权。开启前复核同目标手动归集，授权到期或停止后须本人重新开启。最小化和闲置会隐藏钱包，保留限时任务。锁屏、休眠、手动锁定、重启不保留授权。
- [调度器](../wallet/src/core/auto-runner.ts)驱动[五资产执行器](../wallet/src/core/auto-engine.ts)，沿用原测试网交易检查和单设备防重。[限时密钥](../wallet/src/core/auto-grant.ts)仅在内存保存授权，按[本机快照及流水](database.md#钱包手动归集记录)预占原款、费用及补款上限。签名写入与尝试标记同事务，管理进程核对原哈希、手动接管的后继和预算回退。未新增依赖。
- [自动凭证查询](../app/Http/Controllers/CryptoWalletController.php)保留手动路径，自动路径加入设备签名覆盖的 `automatic=1`，按原网络权限增加[普通准确入账检查](../app/Services/CryptoWalletSweepCheckService.php)，拒绝人工核销、迟到和归属冲突。无新增平台迁移或常驻代签服务。见[部署说明](../doc/deployment.md#329-自动归集测试环境)与 [D-109](decisions.md#d-109-限时自动归集由钱包保管方逐来源开启)。
- 钱包核心 208 项、Electron 10 项、根前端 69 项通过。包括五资产本地签名、独立进程、模拟 IPC 开关、三层暂停、广播前撤权、断网恢复、补款不重复、策略和账本篡改、双写冲突及人工接管。两工程构建、Pint、脚本语法、路由、相对链接和空白检查通过。
- PHP 关联测试在内存 SQLite 通过 1,200 项、11,918 断言。钱包核查、回调、轮询及链上验证重点套件在内存 SQLite 与独立 MySQL 8.0.33 各通过 213 项、2,929 断言。编译后的 WalletSync 与 Laravel HTTP 内核通过临时进程管道联调五种资产，47 条请求、92 个断言，含双地址核对、迟到款拦截和账本不重复。
- 本轮测试使用临时密钥和模拟链节点，界面、真实签名进程及 Laravel 内核分开验证。没有公开测试网广播、真实 TLS 回调或生产部署。主网转出、无人值守开机、长期容量和独立安全审计仍待后续验收。请勿回退整个签名设备或在多台设备上并用同一助记词。

## 2026-12-19 SSCPay Wallet 第六阶段 Shasta 手动归集（当前工作区）

- [钱包 0.6.0](sscpay-wallet-development-plan.md#第六阶段试用)增加 USDT-TRC20 测试代币手动归集。原测试备份可恢复独立的 TRX 手续费及能量账户，公开收款配置不变。新增[本地策略](../wallet/src/core/tron-policy.ts)、[签名和验签](../wallet/src/core/tron-sign.ts)、[节点适配](../wallet/src/core/tron-node.ts)、[归集流程](../wallet/src/core/tron-sweeps.ts)和[本机归档](database.md#钱包手动归集记录)。按需激活、委托已有能量、补一次 TRX 差额、转出代币、撤回委托和回收可核实余费。全程保留独立确认与费用上限，委托时预留撤回成本。没有新增钱包运行时依赖。
- [后台凭证核查](../app/Services/CryptoWalletSweepCheckService.php)新增独立的 `crypto_wallet.tron_sweep_check`，按原绑定及订单商户核验已入账来款、创世块、合约及回执位置。钱包复查总钱包和手续费地址的用途，节点准备完成后再次核对权限。见[部署说明](../doc/deployment.md#328-shasta-测试网手动归集)和 [D-108](decisions.md#d-108-shasta-归集按保管方核算资源和补款)。沿用现有权限同步，无新增平台迁移或商户账务动作。
- 钱包核心 171 项通过，其中 TRON 30 项。覆盖完整六步、资源与预算不足、原文重播、过期重建、同范围重新配对、失败计费、篡改档案、签名后撤权和跨归属拒绝。用独立 TronWeb 6.5.2 离线比对六种操作的交易 ID、签名字节与恢复地址。Electron 8 项通过，包含模拟 IPC 的桌面交互与独立签名进程。根前端 69 项通过，两个工程构建、Pint、部署脚本语法、设备路由和空白检查通过。
- PHP 关联回归在内存 SQLite 通过 1,191 项、11,796 断言。重点套件在内存 SQLite 和隔离 MySQL 8.0.33 各通过 173 项、1,739 断言。编译后的 WalletSync 与 Laravel HTTP 内核经临时进程管道完成配对、同步和双地址核查联调，包括另一商户占用手续费地址、两次请求之间确认策略变化时拒绝。
- Shasta 通过模拟节点验证，未在公开测试链广播或验证真实通知。未动用真实资金、未部署。节点需支持区块详情和资源查询，过期逐块核验在限流节点上可能超时，保留原占用。系统密钥库换机恢复、正式环境签名与并发容量仍待验证。未开放主网转出、无人值守、质押本金操作或外部能量租赁。

## 2026-12-19 SSCPay Wallet 第五阶段 Sepolia 手动归集（当前工作区）

- [钱包 0.5.0](sscpay-wallet-development-plan.md#第五阶段试用)增加 ETH、USDT-ERC20 测试代币手动归集，保留原备份及五个接收分支。新手续费账户不进入收款配置。[交易编排](../wallet/src/core/evm-sweeps.ts)和[本机记录](database.md#钱包手动归集记录)按订单地址锁定目标、费用及交易序号。补费、转出、回收分别由[签名进程](../wallet/src/core/evm-sign.ts)核验，归档后才广播。[节点复核](../wallet/src/core/evm-node.ts)按锁定单价和最新区块模拟，防止补费缺口变化或重复补费。独立钱包依赖 ethers 6.17.0，单独锁定 ws 8.23.3 后 npm 审计告警归零。
- [后台归集核查](../app/Services/CryptoWalletSweepCheckService.php)沿用配对签名，增加独立权限 `crypto_wallet.evm_sweep_check`，按原保管方、渠道、实际订单商户重新核对来款、目标摘要、合约及确认策略。部署沿用现有权限同步，见[启用说明](../doc/deployment.md#327-sepolia-测试网手动归集)与 [D-107](decisions.md#d-107-sepolia-归集分步授权与补费隔离)。无新增服务器迁移、平台签名服务或商户账务动作。
- 钱包核心 141 项、Electron 6 项、根前端 69 项通过。PHP 关联回归 SQLite 1,180 项、11,690 断言。重点套件在 SQLite 和独立 MySQL 8.0.33 各通过 201 项、2,277 断言。临时进程管道连接桌面核查与 Laravel 真实路由，三类身份 × 两种资产共 6 组、60 个请求、96 条行为断言通过。钱包与根前端构建、Pint、部署脚本语法、路由和空白检查通过。
- 隔离 Anvil 1.7.1 测试链使用链 ID 11155111 和临时六位小数代币。[归集回归](../wallet/test/evm-sweeps.test.ts)之外，还在本机实际签名并挖块核对 ETH 转出、补费、代币转出和余费回收，覆盖跨块锁价、丢失广播响应、逐笔重启、原文重播、区块回退和合约回滚。一次联调中代币实收 100.000123，补入 1,313,256,000,000,000 wei，代币转账实际消耗 47,313,858,920,202 wei，回收 1,244,942,140,785,798 wei，回收本身另计 Gas。
- 平台路由、模拟 IPC 的界面、真实独立签名与本地链分开验证。本地链测试使用代用平台响应、安全存储和确认按钮。未接入真实 TLS、公网测试链或真实支付通知，未动用实际资金或部署。暂不支持内部转账归集、卡单加价替换、主网转出及无人值守执行。需继续验证独立安全审计、系统密钥库恢复和共用补费账户历史记录增长带来的性能影响。

## 2026-12-18 SSCPay Wallet 第四阶段 BTC 和 LTC 测试网手动归集（当前工作区）

- [钱包 0.4.0](sscpay-wallet-development-plan.md#第四阶段试用)在 BTC Testnet3 和 LTC 测试网支持手动选取已入账地址、估算费用、预览、独立进程签名、广播、查链和原文重播。引入独立钱包依赖 `@scure/btc-signer` 2.5.0。[节点核查](../wallet/src/core/utxo-node.ts)对照每笔核准来款及区块证据，[本地签名](../wallet/src/core/utxo-sign.ts)限定单目标、无找零，核对输入合计、实收、费用和签名后费率。[归集流程](../wallet/src/core/manual-sweeps.ts)在广播前先加密归档并锁定输入，重启或移除设备授权后保留[本地记录](database.md#钱包手动归集记录)。
- 按 [D-106](decisions.md#d-106-btc-和-ltc-手动归集按保管方和订单商户隔离)分别核查原保管方和实际订单商户。[核查服务](../app/Services/CryptoWalletSweepCheckService.php)复用设备签名和审计，新增权限 `crypto_wallet.sweep_check`。拒绝不同归属复用分支、待补查、证据变化或目标命中订单和预留地址。单项刷新在地址离开范围时不再返回旧缓存。平台不增加交易表，不改商户账务、支付协议或插件。[部署](../doc/deployment.md#326-btc-和-ltc-测试网手动归集)沿用既有权限同步。
- 本地回归通过。钱包核心 106 项，Electron 4 项（含模拟 IPC 界面及独立进程实际签名），根前端 69 项。PHP 关联回归 SQLite 内存 1,166 项、11,561 断言，其中重点套件另在 SQLite 和独立 MySQL 8.0.33 各通过 187 项、2,148 断言。临时进程管道连接桌面凭证核查与真实 Laravel 路由，BTC 和 LTC 主网、测试网四组只读联调共 20 断言。使用测试向量、代用密钥存储和本地数据库。钱包与根前端构建、运行依赖审计、Pint、部署脚本语法、设备路由和空白检查通过。
- 隔离 regtest 的 Bitcoin Core 32.1 与 Litecoin Core 0.21.5.8 均无外部对等连接。使用测试签名模块完成双输入交易入池、广播、出块、到账、区块回退与恢复。BTC 输入 3,000,000 sat，实收 2,998,220 sat，矿工费 1,780 sat。LTC 输入 3,000,000 litoshi，实收 2,996,600 litoshi，矿工费 3,400 litoshi。该项验证直接连接本地 Core，桌面、平台和 Esplora 分开测试。未在公开测试网或主网转账，未部署。真实 TLS、公开测试网全流程、系统密钥库迁移和独立安全审计仍待验收。主网、其他资产转出和自动模式保持关闭。

## 2026-12-18 SSCPay Wallet 第三阶段只读同步和分商户对账（当前工作区）

- [钱包 0.3.0](sscpay-wallet-development-plan.md#第三阶段试用)按原始渠道归属发放只读权限。商户自有渠道限本商户，代理与超管名下的系统渠道限原绑定账号，共享渠道按实际订单商户分开配对和撤销。后台提供[账号授权、设备配对和离线清单](../app/Filament/Support/WalletAccessAction.php)，沿用动态验证码。撤销不影响原订单和账务，无法收回离线副本。不同保管方需要独立钱包，详见 [D-104](decisions.md#d-104-钱包只读授权按原始归属和订单商户隔离)。
- 新增[设备、审计及地址版本表](database.md#钱包只读授权与地址版本)与四条[设备路由](../routes/wallet.php)。[同步服务](../app/Services/CryptoWalletSyncService.php)分批核对历史来源并保存变化，续页固定截止序号。钱包[本地复派地址](../wallet/src/core/sync.ts)，[独立查链](../wallet/src/core/balances.ts)核对交易、输出或日志和余额。凭证经操作系统加密，地址缓存和离线文件需单独保护。部署沿用增量迁移和权限同步，见[启用条件](../doc/deployment.md#325-钱包只读同步与离线清单)。
- [回调兼容](decisions.md#d-105-已入账订单收到新交易通知时独立核验)区分新交易待查和原入账证明丢失。待查时拦截取款，确认无关后不重开核准。人工调整和跨报价收款按最新核准和整单证据复核，再分地址展示。ETH 内部调用暂交人工复核。
- PHP 8.3 隔离 SQLite 内存库扩大回归 1,145 项、11,280 个断言通过。最后补充核准过的异常收件场景，调整 MySQL 原生 JSON 键顺序引起的测试基准差异后，SQLite 相关四组 102 项、1,386 个断言通过。独立 MySQL 8.0.33 五组复跑 112 项、1,515 个断言通过，另验证了钱包迁移、定向回滚和重建。Pint、部署脚本语法检查、前端构建和根项目 JavaScript 69 项通过。
- 钱包 Node 68 项、Electron 2 项通过。独立 Chrome 验证生成配对内容、选中及关闭清空。五种资产主网和测试网配置通过临时跨端联调，共 10 组、240 个断言，含跨商户隔离、101 地址分页、历史变更、单项刷新、撤权和离线导入。使用进程管道、内存凭证替身和模拟节点，未连接业务库或真实链。实际 TLS 代理、系统密钥库、跨设备、Windows 和大规模并发未验收。第三阶段不提供补费、签署链上交易或转账能力。

## 2026-12-18 SSCPay Wallet 第二阶段公开配置与批量导入（当前工作区）

- 桌面版 0.2.0 增加[公开配置导出](../wallet/src/core/payment-config.ts)。主网导出五项，测试网可按合约配置导出三至五项。复用本地新文件写入和锁定保护，备份格式及钱包依赖未变。见[操作步骤](sscpay-wallet-development-plan.md#第二阶段试用)。
- 支付方式列表新增[导入入口](../app/Filament/Support/ImportWalletAction.php)。浏览器先校验文件和扩展公钥指纹。[服务端](../app/Services/CryptoWalletPackageService.php)独立核对模板、链、脚本、指纹和两个恢复地址。[事务导入](../app/Services/CryptoWalletImportService.php)重验权限、商户、合约及动态验证码，创建停用渠道并保留[绑定和审计](database.md#钱包配置导入)。重复导入不改既有设置，冲突整批回滚。已绑定渠道不能直接换配置或转交。见 [D-103](decisions.md#d-103-钱包公开配置与渠道绑定)。
- [部署脚本](../deploy.sh)随现有迁移和权限同步补齐缺失模板，保留已有模板的名称、配置和停用状态。未自动授予商户导入权限。未更改商户接口、网关协议、已有订单、地址计数规则及账务路径。
- macOS 钱包核心与跨端测试 32 项、Electron 桌面流程 2 项、根项目 JavaScript 测试 69 项和 Vite 构建通过。独立 Chrome 结合临时 SQLite 实测错误 JSON 和备份未上传，主网样本可预览五项、切换勾选，验证码确认后新增五个停用渠道、五条绑定和一条成功审计。
- PHP 8.3 内存 SQLite 扩展回归 1,027 项、10,247 个断言通过。首次运行遇到 PHP 128 MiB 内存限制，重跑仅对测试命令使用 512 MiB。补充商户管理范围变更用例后，[导入](../tests/Feature/Filament/CryptoWalletImportTest.php)与[配置包校验](../tests/Feature/CryptoWalletPackageTest.php)定向 49 项、254 个断言在 SQLite 和独立 MySQL 8.0.33 上均通过。另在 MySQL 验证了迁移、回滚、重建及索引外键。未部署到业务库，未做真实资金、并发压测、跨设备及 Windows 验收。地址同步、签名及归集留待后续阶段。

## 2026-12-18 SSCPay Wallet 第一阶段离线钱包（当前工作区）

- 建立独立的 [wallet 工程](../wallet/package.json)，支持 24 词创建、四词抽查、可选附加口令、加密文件、恢复和五个接收分支核对。随附[首页截图](assets/sscpay-wallet-home.png)、[运行步骤](sscpay-wallet-development-plan.md#第一阶段试用)及 [D-102](decisions.md#d-102-钱包首版离线恢复与地址核对)。未变更 Laravel、根项目依赖、部署和数据库。
- Electron 45.8.2 内置 Node 24.24.0 不支持原生 Argon2 运算。已验证同参数便携实现与 Node 26.13.1 原生实现双向兼容。依赖按[独立锁文件](../wallet/package-lock.json)安装，npm 审计未报告已知漏洞。该结果不代表已完成独立安全审计。
- macOS Apple Silicon 下钱包核心与跨端测试 25 项、Electron 桌面流程 2 项通过。主网与测试网共 40 个地址及 10 个来源指纹与 PHP 一致，现有 PHP 单元测试 21 项、22 个断言通过。测试通过临时文件选择器和两个隔离配置目录验证，未在两台物理设备或 Windows 验收。未联网查链、签名、广播或使用真实资金。
- 下一阶段再开发公开配置包和后台批量导入。当前加密备份只能在本地钱包打开，绝不能上传 SSCPay。

## 2026-12-18 SSCPay Wallet 五种资产开发方案与标志（第一阶段开发前）

- 新增 [SSCPay Wallet 开发方案](sscpay-wallet-development-plan.md)和[透明背景标志](assets/sscpay-wallet-logo.png)。细化钱包恢复、公开配置导入、授权同步、本地签名和分阶段验收。[架构](architecture.md)、[链上收款方案](blockchain-payment-plan.md#10-本地归集工具)和[归集教程草案](../doc/blockchain-local-sweep-guide.md)已互相衔接。按现有代码更正原方案中确认策略尚未接入的旧描述。
- 实现前需验证[补费与归集回调的影响](sscpay-wallet-development-plan.md#82-回调和入账证明)，包括已入账请求收到新交易的未确认通知，以及人工处理后的订单出现已忽略收件。保留原交易失效时的复核保护。
- 已检查文档渲染、相对链接、五套模板、九个配置字段、标志透明度和缩小显示。现有公钥派生、地址分配、配置、核验、回调、入账、复核及取款测试在 SQLite 内存库和模拟链数据下通过，共 302 项、3,417 个断言。未改程序、依赖或数据库结构。钱包尚未实现，MySQL 并发、真实钱包、节点联调及资金归集均未验收。

## 2026-12-21 优化告警详情和投递排查

- [告警详情](../resources/views/filament/platform-monitoring/alert-detail.blade.php)顶部展示接手人、影响范围和最近证据。可直达受影响订单、对应队列、告警日志和通知投递。实时影响和告警快照按数据来源标注。
- [通知投递区](../resources/views/filament/platform-monitoring/alert-delivery.blade.php)按消息展示站内 Telegram 的送达状态、最近失败原因、重试次数与相关时间。外部告警使用回传记录中的服务商并提供查询入口，历史记录缺少来源时明确标明。
- 监控、Telegram 通知管理及日志查看回归通过 70 项测试、698 个断言，前端构建、Pint 和差异检查通过。未做浏览器视觉复核，未提交、未推送、未部署。

## 2026-12-21 调整监控总览和导航

- [监控总览](../resources/views/filament/platform-monitoring/overview.blade.php)顶部显示监控开关、最近成功采集时间和未恢复告警数。暂停时标明读数是历史记录。异常跨分组集中在前面，未接入的可选外部监控可展开查看，网站可用性保留配置入口。异常队列可直接跳到对应队列或任务，监控项可以打开已筛选的告警。
- [主导航](../resources/views/filament/platform-monitoring/tabs.blade.php)依次显示监控总览、告警处理、队列任务和 Telegram 通知管理。系统告警、业务待办、运维通知归入[告警处理的二级导航](../resources/views/filament/platform-monitoring/alert-tabs.blade.php)。
- Telegram 通知管理移至主导航后，监控和 Telegram 通知管理回归通过 56 项测试、628 个断言。前端构建、Pint 和差异检查通过。未做浏览器视觉复核，未提交、未推送、未部署。
- 精简监控总览文案，去掉数据不可用说明和异常排序说明。「刷新页面数据」按钮改用后台统一的黄色实底主色。监控回归通过 47 项测试、536 个断言，前端构建通过。

## 2026-12-21 区分队列探针时效和任务耗时

- [监控总览](../resources/views/filament/platform-monitoring/overview.blade.php)的四个队列探针显示「上次消费 X 秒前」。[采集读数](../app/Services/PlatformMonitoring/QueueReadings.php)标记是否已有真实消费，避免把首次等待时长显示为消费时间。
- [队列任务](../resources/views/filament/pages/platform-monitoring.blade.php)分别显示「最长等待」和「最长运行」，异常时只强调达到各自阈值的时长。监控回归通过 46 项测试、505 个断言，前端构建、Pint 和差异检查通过。未做浏览器视觉复核，未提交、未推送、未部署。

## 2026-12-18 修复监控上线时的插件协议校验

- 平台监控新增回传路由时改变了 `routes/api.php` 的全文指纹，部署在插件协议检查处停止。将 Healthchecks 和 HetrixTools 的两条路由迁到[独立文件](../routes/platform-monitoring.php)，保留原路径、限流和控制器。商户 API 文件恢复到原协议指纹，四个商城插件沿用原版本和清单。
- 插件协议检查、五个插件的发布预检、路由缓存、平台监控、部署脚本和商城契约回归均通过。网关插件分发测试初次缺少锁定依赖，安装后重跑全部 14 项通过。生产部署待验证。

## 2026-12-18 显示组合订单的跳转入口

- [组合订单](../app/Filament/Resources/CombinedOrders/CombinedOrderResource.php)列表、详情和付款记录的商户订单号采用用户确认的 A 方案，有订单查看权限时默认显示橙色文字和细下划线，悬停或键盘聚焦时加深颜色，移除箭头。父单和子单继续打开各自筛选后的订单列表。[链接样式](../resources/views/filament/components/combined-order-merchant-link.blade.php)
- 下划线随订单号文字直接渲染。回归验证列表、详情和付款记录的链接文字都带下划线，只有组合订单查看权限时仍显示普通文字。组合订单后台回归通过 37 项测试、239 个断言，前端构建和 Pint 通过。未做浏览器视觉复核，未推送、未部署。

## 2026-12-18 平台监控首次上线默认关闭

- 首次迁移将平台监控总开关写为关闭，开关由后台维护。暂停状态下跳过调度心跳、监控采集、运维投递和支付状态复查，外部回传接口返回 404。现有 Telegram 通知管理保留原入口，顶部监控铃铛在启用后显示。[默认配置](../database/migrations/2026_12_15_155712_add_platform_monitoring_settings.php) · [调度](../routes/console.php)
- 以暂存快照在隔离 SQLite 上验证首次安装、监控配置、外部回传、Telegram、订单回调、账务和结算，共 230 项测试、2,079 个断言通过。独立的 OSS 备份和汇率解析改动留在工作区。生产尚未部署，真实外部服务待联调。

## 2026-12-18 修复运维投递心跳和同秒告警回传

- Telegram 重试耗尽且消息仍未送达时，不发送运维投递心跳。即使最后一次尝试中断而未写入失败原因，也继续保留异常状态。失败消息送达后，投递心跳可随任务恢复。[运维投递](../app/Services/PlatformMonitoring/OpsDelivery.php)
- Healthchecks.io 和 HetrixTools 的同一监控项在同一秒报告故障和恢复时，后台保留一条已恢复告警及两段时间线。覆盖两种到达顺序和同秒重发，较旧事件仍不能覆盖新状态。[告警记录](../app/Services/PlatformMonitoring/MonitorStore.php)
- 新增回归先复现问题，再验证修复。平台监控、系统配置、日志查看和 Telegram 通知管理共通过 93 项测试、1,141 个断言。外部请求使用模拟响应。未部署、未提交、未推送。

## 2026-12-18 统一 Healthchecks 回传令牌配置键

- Healthchecks.io 回传令牌改用 `platform_monitoring.healthchecks_token`，系统配置列表直接显示实际配置键。新迁移会重命名现有开发库记录，保留令牌密文和回传地址。同步更新后台文案、部署和数据说明。[配置](../app/Support/PlatformMonitoringSettings.php) · [重命名迁移](../database/migrations/2026_12_18_172244_rename_healthchecks_webhook_token_setting.php)
- 平台监控和系统配置回归通过 65 项、914 个断言，覆盖配置键重命名、回滚后重跑及令牌密文保留。已在本地 MySQL 执行该迁移，批次 45。未部署、未提交、未推送。

## 2026-12-18 监控开关联动 Healthchecks 心跳（当前工作区）

- 后台关闭监控前暂停已配置的调度器、监控采集和运维投递三项 Healthchecks 检查。失败时保留开启状态，指出失败项并尝试恢复这次已暂停的检查。重新开启时仅恢复 SSCPay 发起的暂停，保留人工暂停。HetrixTools 网站检查独立运行。[开关联动](../app/Services/PlatformMonitoring/HealthchecksMonitorSwitch.php) · [配置与启用](../doc/deployment.md#平台监控与通知上线)
- Healthchecks 项目读写 API Key 放在「系统配置 → 监控与通知」，加密保存且不回显。暂停记录也加密保存，运维无需维护这项内部记录。[新增配置迁移](../database/migrations/2026_12_18_165915_add_healthchecks_monitor_switch_settings.php)
- 系统配置列表和编辑表单区分 Healthchecks.io 回传令牌、管理 API Key 和 HetrixTools 回传令牌。列表直接展示原配置键，在说明列标明服务商与用途。描述为空的配置也可显示对应说明。系统配置回归通过 26 项、502 个断言。[系统配置列表](../app/Filament/Resources/SystemConfigResource.php)
- 隔离 SQLite 的平台监控和系统配置回归通过 64 项、903 个断言，覆盖令牌保存、人工暂停、部分暂停失败与恢复重试。外部 API 使用模拟响应，真实项目尚未联调。未部署、未提交、未推送。

## 2026-12-17 付款站 PayPal JS 和 REST 禁用电子支票（当前工作区）

- 网关插件 `1.20.0` 在[共用建单请求](../plugins/merchant/sscpay-gateway-aggregator/src/Gateways/PayPalRestClient.php)中强制即时付款，保留原订单金额、回跳地址、收货地址限制和幂等键。建单与查单共用[授权链接校验](../plugins/merchant/sscpay-gateway-aggregator/src/Core/PayPalPaymentRecovery.php)，兼容 `payer-action` 和 `approve`。旧订单及在途扣款继续按原流程处理，商户 API 不变。见 [D-101](decisions.md#d-101-paypal-js-和-rest-强制即时付款) 和[升级说明](../plugins/merchant/sscpay-gateway-aggregator/UPGRADE.md)。
- PHP 8.3 下付款站 23 个测试脚本通过，[建单回归](../plugins/merchant/sscpay-gateway-aggregator/tests/gateway-session-state.php)和会话生命周期测试已加入[插件 CI](../.github/workflows/plugins.yml)。安装包分发、同步和后台下载回归通过 15 项、157 个断言。`plugins:check --base=HEAD`、PHP 语法与 ZIP 校验通过。仅本地构建，尚未发布或在 PayPal 沙箱核验买家可选的付款方式。

## 2026-12-17 外部监控按监控项选择服务商（当前工作区）

- 超级管理员可分别为网站 `/up`、调度器、监控采集和运维投递选择 Healthchecks.io 或 HetrixTools。升级保留既有 Healthchecks.io 的 URL、令牌和回传地址。HetrixTools 使用独立的加密令牌和监控 ID，沿用原有心跳字段及业务触发时机。[配置](../app/Support/PlatformMonitoringSettings.php) · [心跳适配](../app/Services/PlatformMonitoring/ExternalMonitorProvider.php)
- 两种回传进入相同的故障和恢复流程，沿用原始事件时间去重和拒绝过期回传。外部服务商直接通知运维 Telegram 群，SSCPay 保留站内记录。四个队列 Ping URL 按本次上线方案留空，数据库备份监控继续停用。[回传入口](../app/Http/Controllers/PlatformMonitorWebhookController.php) · [上线步骤](../doc/deployment.md#平台监控与通知上线)
- 隔离 SQLite 中的监控、系统配置、日志查看和 Telegram 通知管理回归通过 84 项测试、1,001 个断言。验证覆盖混用服务商、无效或已停用的来源、故障与恢复、重复或过期回传，以及外部事件不写入站内 Telegram 投递队列。未提交，未推送，未使用真实服务商账户联调或部署。

## 2026-12-17 调整资金列表编号列与支付方式说明布局（当前工作区）

- 虚拟币资金下的六个列表和「支付方式」列表在工具栏左侧显示说明，搜索和筛选位于右侧，窄屏可换行。支付方式说明随商户筛选切换渠道默认配置和该商户生效配置的文案。[工具栏](../app/Filament/Support/TableToolbar.php) · [说明模板](../resources/views/filament/tables/toolbar-description.blade.php)
- 「保证金流水」「提现管理」「加密资产取款」默认隐藏最左侧的编号列，可在「显示列」中勾选并按编号排序。三个列表沿用各自的默认排序。[保证金流水](../app/Filament/Resources/MerchantFundFreezeResource.php) · [提现管理](../app/Filament/Resources/MerchantWithdrawalResource.php) · [加密资产取款](../app/Filament/Resources/CryptoWithdrawalResource.php)
- Chrome 核对七个列表的桌面布局、窄屏说明换行和支付方式的商户筛选联动，并验证三个编号列默认隐藏、勾选后显示在首列且可升序和降序。合并回归通过 70 项、784 个断言，Pint、前端构建和 `git diff --check` 通过。

## 2026-12-17 普通商户仪表板增加上期对比与订单明细（当前工作区）

- 商户仪表板移除「支付方式使用占比」图，继续显示独立的支付成功率区块和原有支付统计页签。[仪表板](../app/Filament/Pages/AdminDashboard.php) · [明细弹窗](../resources/views/filament/pages/dashboard-order-details.blade.php)
- 总订单数、支付成功订单数、总交易金额（USD）和失败订单数增加「较上期」。当前期与上期共用本商户、应用及支付方式范围，沿用已有的可比日期规则，将当天和任一期待汇总日期成对排除。缺少可比日期时显示「较上期 —」。[指标卡](../app/Filament/Widgets/StatsOverview.php) · [统计服务](../app/Services/DashboardService.php)
- 有「查看订单」权限的商户账号可从四张卡片打开对应订单明细，沿用所选周期、应用和支付方式。明细和分页按当前账号限定为本商户，商户仍无权使用平台的按日及报表行明细入口。
- SQLite 仪表板、订单统计和客服权限回归通过 153 项、820 个断言。Chrome 使用隔离数据库验证商户对比文案、卡片点击打开订单明细及图表显示。Pint、前端构建与 `git diff --check` 通过。[仪表板回归](../tests/Feature/AdminDashboardTest.php) · [指标回归](../tests/Feature/DashboardWidgetsTest.php)

## 2026-12-17 统一订单相关侧栏徽标与悬停提示（当前工作区）

- 「组合订单」「订单列表」「争议审核」统一使用气泡图标和数字，分别用黄、红、蓝标识。数字依次统计部分已付的组合订单、待审核的链上订单和有未读回复的争议，沿用当前账号的可见范围。点击徽标直接打开对应筛选，点击菜单名称进入原列表。[徽标模板](../resources/views/filament/components/order-status-navigation.blade.php) · [订单筛选链接](../app/Filament/Support/HasOrderStatusBadgeLink.php) · [争议筛选链接](../app/Filament/Resources/OrderDisputeEventResource.php)
- 三个徽标悬停约 40 毫秒后在侧栏右侧显示提示，避开侧栏容器裁切。提示分别显示「N 笔部分已付的组合订单」「N 笔待审核的链上订单」和「N 个争议有未读回复」。争议提示移除「点击筛选」字样，未读数及提示随回复阅读状态更新，归零后隐藏徽标。[争议徽标模板](../resources/views/filament/resources/order-dispute-event/unread-navigation.blade.php) · [后台文案](../lang/zh_CN/admin.php) · [组合订单文案](../lang/zh_CN/combined.php)
- Chrome 使用隔离测试数据验证平台和商户后台的三类徽标、悬停提示、筛选链接和未读更新。SQLite 相关回归通过 88 项、719 个断言，Pint 和 `git diff --check` 通过。[组合订单回归](../tests/Feature/CombinedPaymentAdminTest.php) · [链上订单回归](../tests/Feature/Filament/CryptoOrderPresentationTest.php) · [争议回归](../tests/Feature/DisputeAttachmentTest.php)

## 2026-12-17 统一后台列表工具栏、表头筛选与排序（当前工作区）

- 平台、商户和观察者后台的 Filament 列表共用订单列表样式。关键词搜索、带数量的筛选按钮和显示列入口按页面能力排列，筛选面板在工具栏下方展开。订单与售后、应用和用户、支付配置、法币和虚拟币资金、平台管理及日志相关列表复用这一入口。[共享工具栏](../app/Filament/Support/TableToolbar.php) · [内联筛选面板](../resources/views/filament/tables/inline-filters.blade.php)
- 表头下拉可按选项名称搜索。选中后立即生效并同步到工具栏，同列的多选条件按任一匹配，跨列条件同时生效。「全部」清除当前列条件，保留其他未应用的筛选草稿。代理选项、代理名下商户以及观察者授权渠道沿用各页面的可见范围。支付方式的「商户」筛选同时查看该商户可用渠道和生效财务配置。[表头筛选](../app/Filament/Support/HasOrderHeaderFilters.php) · [下拉模板](../resources/views/filament/tables/order-header-filter.blade.php) · [支付方式财务筛选](../app/Filament/Resources/PaymentMethodResource/Pages/ListPaymentMethods.php)
- 系统配置的分组标签、表头和工具栏使用同一个分组条件。切换其中一个入口会同步其他入口，避免不同组条件叠加后显示空列表。已有分组链接可继续打开对应组。[系统配置分组](../app/Filament/Resources/SystemConfigResource/Pages/ListSystemConfigs.php)
- 系统配置移除「配置键」和「分组」表头排序，保留分组下拉及按分组、配置键的默认显示顺序。系统配置回归通过 23 项测试、438 个断言。[系统配置列表](../app/Filament/Resources/SystemConfigResource.php)
- 普通表头和带筛选下拉的表头统一使用双箭头。升序突出上箭头，降序突出下箭头，默认状态两支箭头同色。「所属商户」列保留下拉筛选，取消按商户排序。订单列表可按原始币种金额、净入账金额和创建时间排序。[排序图标](../resources/views/filament/tables/sort-icon.blade.php) · [订单列表](../app/Filament/Resources/OrderResource.php)
- 保证金流水的「剩余保证金」「计划解冻时间」、订单结算流水的「待结算净额」「结算周期」「周期开始时间」及加密资产余额的「更新时间」支持排序。历史保证金未保存剩余额时，排序按页面显示的原冻结金额计算。加密资产流水的「时间」移到「状态」后，默认按时间倒序。[保证金流水](../app/Filament/Resources/MerchantFundFreezeResource.php) · [订单结算流水](../app/Filament/Resources/OrderSettlementResource.php) · [加密资产余额](../app/Filament/Resources/CryptoAssetBalanceResource.php) · [加密资产流水](../app/Filament/Resources/CryptoAssetStatementResource.php)
- SQLite 内存库的 Filament 回归通过 684 项、5,977 个断言，4 项网关插件下载测试因本地缺少网关插件依赖未运行。后续财务排序专项通过 32 项、507 个断言，时间列移位后的加密资金回归通过 17 项、207 个断言。Chrome 在三个后台抽查 13 个排序表头并验证筛选与排序可同时生效，另核对了新增的财务排序和时间列位置。[订单筛选回归](../tests/Feature/Filament/OrderListFiltersTest.php) · [商户范围回归](../tests/Feature/Filament/FinanceOwnershipFiltersTest.php) · [加密资金回归](../tests/Feature/Filament/CryptoFinanceTest.php)

## 2026-12-16 监控与告警（系统平台级）

- 超级管理员后台新增监控总览、队列任务、通知中心和顶部告警提醒。总览并列显示 SSCPay 采集和外部回传的状态与时间，支持按状态筛选。通知中心的级别和未读筛选在列表右上方即时生效，系统告警和业务待办标签显示数量。页面支持手动刷新和显示结果总数。告警详情显示影响范围与恢复记录，滚动时保留关闭及处理入口，可直接定位异常任务。[监控后台](../app/Filament/Pages/PlatformMonitoring.php)
- 新版总览将未恢复告警与采集健康分开展示，监控清单按业务分组。可从总览直接查看和接手告警，按队列筛选任务，或从告警定位到具体任务。告警详情展示触发条件、处理与恢复时间线，以及 SSCPay 运维群的实际投递结果。继续使用现有 Healthchecks.io 心跳、外部回传和 Telegram 配置。[总览页面](../resources/views/filament/platform-monitoring/overview.blade.php)
- 总览和通知中心新增「快速定位」。告警详情根据已有的本地和外部状态、队列消费探针及任务卡点给出可能原因，并标注读数时间、数据过期和下一步排查入口。[诊断逻辑](../app/Services/PlatformMonitoring/AlertDiagnosis.php)
- 「查看日志」自动按告警任务和首次发生时间前后各 15 分钟筛选。任务未匹配时展示同时间段候选。受影响订单的入口按完整系统订单号匹配日志正文和嵌套上下文。监控和日志查看专项测试共 44 项通过，覆盖跳转、候选回退和订单号误匹配。[日志查看](../app/Filament/Pages/LogViewer.php)
- 新增支付状态不一致监控。只采集主动查单确认的法币支付事实差异，按渠道聚合并保留逐笔状态、复查和恢复证据。自动恢复后更新通知中心并复用运维 Telegram 投递，订单日志按系统订单号跳转。[监控服务](../app/Services/PlatformMonitoring/PaymentStatusDiscrepancies.php)
- 告警详情支持手动调用 OpenAI Responses API。模型和加密 Key 配在「系统配置 → 监控与通知」。调用和结果校验发生在限时后台请求内，只发送字段白名单内的监控证据，保存最近一次成功的分析和快照。没有自动触发分析的入口。已在本机 MySQL 应用新增迁移，已用模拟 API 验证浏览器操作和结果保存。[手动分析服务](../app/Services/PlatformMonitoring/ManualAiDiagnosis.php)
- 回调、记账、结算和保证金释放告警新增「受影响订单」。可按页查看当前关联订单及任务卡点，独立统计任务数和去重订单数。回调沿用队列采样上限，记账、结算和保证金沿用监控筛选口径。通过本机 MySQL 只读验证：回调 33 个任务关联 23 笔订单、到期结算 6 条、到期释放 10 条。[明细服务](../app/Services/PlatformMonitoring/AlertOrderImpact.php)
- 组合订单、订单列表和争议审核的侧栏徽标统一使用气泡图标，悬浮时说明数量含义。超级管理员的顶部铃铛可预览未读平台告警、争议及侧栏业务待办，有待处理事项时显示动效。[铃铛组件](../app/Livewire/PlatformMonitorBell.php)
- 监控覆盖网站可用性、调度器、4 个队列的 11 类任务、数据库备份、订单记账与结算、保证金释放、链上核验与记账及汇率。队列分别统计异常和数据不可用，可单独筛选，并显示卡点、积压量和最长等待时间。[监控架构](architecture.md#平台监控与通知)
- 数据库备份距上次成功满 12 小时触发严重告警。首次没有成功记录时从首轮采集计时。备份重新上传并校验成功后，关闭同一条告警并按配置发送恢复消息。[备份超时采集](../app/Services/PlatformMonitoring/MonitorStore.php)
- 汇率全部拉取失败立即告警。部分币种超过 2 小时 15 分钟未更新时预警，超过 4 小时 15 分钟升级为严重。汇率恢复写入后更新告警并按配置发送恢复消息。[汇率监控](../app/Services/PlatformMonitoring/ExchangeRateReadings.php)
- 系统配置集中管理监控开关、各监控项的 Ping URL、外部回传令牌及运维 Telegram 配置。回传令牌和 Bot Token 加密保存且不回显。Telegram 投递记录独立显示告警状态、送达结果、失败原因和重试次数，每页 20 条，支持「仅看失败」。原 Telegram 通知管理从监控页进入，沿用既有绑定。[投递服务](../app/Services/PlatformMonitoring/OpsDelivery.php) · [部署与验收](../doc/deployment.md#平台监控与通知上线)
- 代码已恢复到本地工作区，待提交。本地 MySQL 已应用相关迁移。监控、系统配置、通知、订单及资金相关的 SQLite 回归共 199 项测试、1,843 个断言通过，前端构建通过。真实 OpenAI 调用、OSS 备份、外部回传和运维群收件待联调。
- 12 月 17 日从暂存重新恢复监控代码，合入顶部铃铛的业务待办入口和告警日志定位，保留已提交的侧栏徽标与日志表头筛选。复验监控、日志、系统配置、Telegram 页面及订单徽标共 163 项、1,536 个断言通过，前端构建和 Pint 通过。此次验证使用隔离测试库，暂存备份仍保留。
- 12 月 17 日将总览的「汇率拉取结果」和「汇率更新时效」归入「业务处理」。监控回归通过 31 项、306 个断言。[监控分组](../app/Services/PlatformMonitoring/MonitorCatalog.php)
- 12 月 17 日默认暂停「支付状态不一致」监控。暂停期间停止采集、定时复查和相关 Telegram 投递，移出监控总览、当前告警和铃铛计数。历史记录仍可在通知中心「全部」查询，原订单查单和状态同步照常运行。相关回归通过 138 项、1,164 个断言。[监控服务](../app/Services/PlatformMonitoring/PaymentStatusDiscrepancies.php) · [恢复方式](../doc/deployment.md#平台监控与通知上线)
- 12 月 17 日平台告警可选用已有的超级管理员 Telegram 群绑定。配置只引用绑定和群 ID，投递时使用该绑定的凭证。解绑、停用或改绑后暂停投递，留空沿用原手动配置。投递记录和重试继续使用原运维投递箱。隔离库验证新增配置迁移，Chrome 核对页面入口和选择表单，相关回归通过 75 项、868 个断言。随后在本机 `order_system` 单独应用该配置迁移，通过 Telegram `getChat` 确认原手动绑定为普通群，并补记群类型和名称。该绑定已出现在可选列表，等待管理员选择。此次未发送 Telegram 消息。[绑定解析](../app/Support/PlatformMonitoringSettings.php) · [配置说明](../doc/deployment.md#平台监控与通知上线)
- 12 月 17 日在本机选定已核实的 Telegram 运维群并验证真实投递。16:32:46 发出一条标注「本地测试」的告警，Telegram 确认写入所选群，消息 ID 为 25。后台告警 #4 对应投递记录 #1，首次成功。测试告警已关闭，未发送第二条恢复消息。

- 12 月 17 日将商户订单回调的最大尝试次数、重试间隔和响应记录长度上限合并到系统配置「监控与通知」，说明统一加上「商户订单回调」前缀，新安装也使用该分组。已在本地 MySQL 应用迁移并核对三项原配置键和值，回调重试逻辑沿用原实现。系统配置和订单回调回归通过 26 项、429 个断言，Pint 通过。改动待提交。[配置迁移](../database/migrations/2026_12_17_163617_move_merchant_order_callback_settings_to_platform_monitoring.php)

- 12 月 17 日统一 Telegram 通知管理与其他监控标签的页头，使用「监控与通知」主标题和共用的顶部标签布局。列表卡片内显示「Telegram 通知管理」标题和说明，位置在搜索筛选栏上方。Telegram 页面与平台监控回归通过 41 项、407 个断言。[页面模板](../resources/views/filament/pages/telegram-notification-routes.blade.php) · [列表配置](../app/Filament/Pages/TelegramNotificationRoutes.php)

- 12 月 17 日新增监控采集和运维投递的独立 Healthchecks 心跳。对应命令正常完成后才上报，外部超时和恢复可回传通知中心。队列读取失败生成严重告警，任务数据仍标为不可用。消费探针超时保留本地运维投递，连续两次观测正常后关闭同一告警并排入恢复消息。本地 MySQL 已应用配置迁移，两个 Ping URL 待填写。隔离回归通过 81 项、916 个断言，真实外部超时及恢复待联调。[部署与验证](../doc/deployment.md#平台监控与通知上线)

- 12 月 17 日在右上角铃铛的告警预览中，用标题左侧的小圆点标记当前账号的未读告警。打开详情后清除已读版本的标记，告警恢复后可再次显示未读圆点。监控与 Telegram 页面回归通过 46 项、444 个断言，前端构建与 Pint 通过。[铃铛模板](../resources/views/filament/components/platform-monitor-bell.blade.php)
- 12 月 17 日采用选中的 B 款铃铛图标。正常时显示普通线框，有待办时显示带振铃线的线框。铃铛回归通过 1 项、20 个断言，前端构建通过。
- 12 月 17 日统一铃铛预览内平台告警、业务待办和争议明细的标题缩进。监控回归通过 37 项、358 个断言，前端构建通过。
- 12 月 17 日增强有待办时的铃铛摆动，缩短提醒间隔并在摆动时略微放大图标，继续遵循系统的减少动态效果设置。铃铛回归与前端构建通过。
- 12 月 17 日把平台监控配置的编辑区标题改为「平台监控开关」，开关旁显示所选状态及保存后生效的范围。系统配置回归通过 22 项、411 个断言，覆盖切换状态后保存前仍保留原值。
- 12 月 17 日在监控总览的四个队列消费探针名称下方，按监控任务清单展示各自负责的业务。监控回归通过 37 项、358 个断言，前端构建通过。
- 12 月 17 日停用数据库备份监控、外部心跳回传和运维告警，移除总览项目和配置入口。每 6 小时的 OSS 备份任务继续运行。历史告警可在「全部」查看，未送达的旧消息停止投递。相关回归通过 81 项、916 个断言，前端构建和 Pint 通过。

## 2026-12-15 订单详情的两类商品明细仅限系统超级管理员查看（当前工作区）

- [订单详情](../app/Filament/Resources/OrderResource/Pages/ViewOrder.php)原先直接返回全部关联表，跳过了 Filament 的权限筛选。现恢复筛选，原始商品和匹配商品[共用授权检查](../app/Filament/Resources/OrderResource/RelationManagers/OrderItemDetailsRelationManager.php)。商户管理员和代理仍可按原权限查看订单，直接加载商品表会收到 403。未改动下单、商品匹配或商户 API。
- [权限回归](../tests/Feature/Filament/OrderItemVisibilityTest.php)覆盖两类商品、空匹配记录、直接访问及撤权或停用后的刷新。SQLite 内存库相关回归 256 项、3,109 个断言通过，PHP 语法、Pint 和 `git diff --check` 通过。未部署。

## 2026-12-15 确认组合尾款时自动关闭本地待付款子单（当前工作区）

- [确认服务](../app/Services/CombinedReceiptService.php)对三种来源沿用[查单接口](../app/Services/OrderPaymentStatusService.php)。核实未付后，本地取消待付款子单、清除旧链接与登记收款一同提交。查到已付款时按原渠道处理，查询异常或订单信息冲突时阻止人工确认。[收银台](../app/Http/Controllers/CombinedPaymentController.php)和[补建流程](../app/Services/OrderCreationService.php)防止再次使用被替代子单的链接。
- [后台弹窗](../app/Filament/Resources/CombinedOrders/Pages/ViewCombinedOrder.php)核对打开时的当前子单并提示外部链接风险。此次无需升级或操作付款站插件，未增加表结构或部署步骤。付款站可能返回缓存状态，保存的外部链接仍可能收款。迟到款需人工核对，见 [D-100](decisions.md#d-100-确认组合尾款时只关闭本地待付款子单) 与[部署说明](../doc/deployment.md)。
- SQLite 相关回归 313 项、3,760 个断言通过。独立 MySQL 8 尾款及商城契约 86 项、1,383 个断言通过，另有[并发确认与对账](../tests/Feature/MySqlSettlementConcurrencyTest.php) 2 项、65 个断言通过。覆盖三种来源、失败回滚、原渠道抢先或迟到收款、过期弹窗及 WordPress 和 OpenCart 3 / 4 通知与物流。PHP 语法、Pint、`plugins:check --base=HEAD` 与 `git diff --check` 通过。外部支付请求均为模拟，未部署。

## 2026-12-15 商户财务确认通过其他方式收齐的组合尾款（`eb2ed74`）

- 客户补齐尾款后，商户财务管理员可在[组合订单详情](../app/Filament/Resources/CombinedOrders/Pages/ViewCombinedOrder.php)直接确认，凭证可选，须本人动态验证码。[权限初始化](../database/seeders/PermissionSeeder.php)首次为已有查看权限的财务管理员补充授权。支持关联本商户的独立已付订单、平台线下代收及商户自收，见 [D-99](decisions.md#d-99-商户财务直接确认组合尾款)。
- [确认服务](../app/Services/CombinedReceiptService.php)查验原渠道后按父单余额补记收款，保留失败记录，使用现有 V2 通知并开放履约。已关联付款和商户自收不增加余额。平台代收由[账单导入命令](../app/Console/Commands/ImportCombinedReceipts.php)按可信净额入账，尚未接入银行自动拉取。原渠道迟到款标记为异常。付款站升级至 [1.19.0](../plugins/merchant/sscpay-gateway-aggregator/UPGRADE.md) 后可核实未付会话，Antom 查单同时修正了把查询成功当成付款成功的问题。迁移、凭证存储和账单格式见[部署说明](../doc/deployment.md)。
- SQLite 全量回归当时发现 3,081 项，26,651 个断言，13 项依赖 MySQL 跳过，零失败。补充用例后，SQLite 专项 199 项、2,326 个断言通过。独立 MySQL 的尾款及商城契约 63 项、[资金并发](../tests/Feature/MySqlSettlementConcurrencyTest.php) 12 项及 OpenCart 存储 1 项均通过，覆盖上述跳过项和两人同时确认、重复导入账单。付款站 23 个测试脚本、PHP 语法、Pint、`plugins:check --base=HEAD` 和 `git diff --check` 通过。未部署或发起真实收付款。

## 2026-12-15 确认收款时自动查询链上交易并修复旧单补查（当前工作区）

- 平台重新核验旧订单时，超时或耗尽次数的旧收件可能把同笔交易的新补查也标为失败，导致查询显示完成却没有再次读取交易。[核验服务](../app/Services/CryptoReceiptVerificationService.php)现在只共享实际尝试核验的结果。迟到款重新核实且已确认时，可更新同笔交易先前耗尽次数的收件，订单仍待人工审核。
- [确认弹窗](../app/Filament/Resources/CryptoPaymentReviewResource.php)按订单查看权限自动发起整单地址查询，每 3 秒[读取任务状态](../app/Filament/Support/InteractsWithCryptoReceipt.php)，等待超过 2 分钟时停止轮询，后台任务继续。查询完成后更新实收和差额，[整单证据](../app/Services/CryptoPaymentEvidenceService.php)未就绪时隐藏提交和验证码。商户仍可确认已核实的少付款。[入账服务](../app/Services/CryptoBalanceService.php)在事务内复查查询状态和证据指纹，见 [D-98](decisions.md#d-98-首次人工确认收款时查询链上交易)。
- 回归覆盖[旧单补查及商户接受少付](../tests/Feature/CryptoReceiptPollingTest.php)、[人工入账](../tests/Feature/CryptoPaymentReconciliationTest.php)和[后台交互](../tests/Feature/Filament/CryptoOrderPresentationTest.php)。SQLite 内存库区块链相关 710 项测试、8,008 个断言通过。Pint、PHP 语法检查和 `git diff --check` 通过。未联调真实链节点，未核实线上具体订单。无需新增迁移。

## 2026-12-14 修正订单列表的待审核数字（当前工作区）

- 原筛选把已入账后又出现复核标记的订单计入「待审核」，会把已确认的待发货订单再次列入提醒。[订单列表](../app/Filament/Resources/OrderResource.php)的菜单数字、数字链接和「待审核」筛选现在只匹配主状态 `crypto_review`。需要查找已入账异常款时，在状态中选择「已入账待复核」。保留原履约状态、复核证据及账务处理。
- 浏览器后退恢复缓存页面时，[菜单脚本](../resources/views/filament/components/order-status-navigation.blade.php)重新加载有数字提醒的对应列表，其他带提醒的页面只刷新侧栏。Chrome 隔离测试复现并验证了确认收款后返回列表时旧数字与旧订单行一起消失。
- [链上订单展示测试](../tests/Feature/Filament/CryptoOrderPresentationTest.php)覆盖人工确认后转待发货、再次出现复核标记、单选和多选筛选及数字链接。SQLite 内存库相关回归 274 项、2,457 个断言通过。前端构建、Pint 和 `git diff --check` 通过。

## 2026-12-14 调整 Telegram 每日未发货提醒范围（当前工作区）

- 支付后起算的订单无需上传物流单。[每日提醒](../app/Console/Commands/NotifyUnshippedOverdueCommand.php)在统计笔数和生成明细前排除这些订单。没有符合条件的订单时跳过该商户，物流录入与结算规则不变。见 [D-96](decisions.md#d-96-未发货提醒排除支付后起算的订单)。
- 排除软删除订单。组合子单的父单须属于同一商户、未删除且已付清，超期仍按子单付款时间计算。见 [D-97](decisions.md#d-97-未发货提醒排除已删除订单并核对组合付款进度)。
- [通知回归](../tests/Feature/TelegramNotificationScheduleTest.php)覆盖混合订单、全部排除、软删除订单和父单、组合付款从部分支付到付清。SQLite 内存库相关测试 22 项、144 个断言通过，Pint 和 `git diff --check` 通过。测试模拟 Telegram 请求。

## 2026-12-14 订单菜单增加待处理数量提醒（初版，待审核口径已由上文修正）

- 平台和商户后台的[组合订单](../app/Filament/Resources/CombinedOrders/CombinedOrderResource.php)按「部分已付」父单计数。[订单列表](../app/Filament/Resources/OrderResource.php)沿用「待审核」筛选，包含已入账后仍需复核的链上订单，每单只计一次。两项均按当前账号可见范围统计，零笔时隐藏。客服订单查询、退款和拒付菜单不显示这两个数字。
- 点击[菜单数字](../resources/views/filament/components/order-status-navigation.blade.php)进入对应列表并[自动筛选状态](../app/Filament/Support/HasOrderStatusBadgeLink.php)。菜单文字仍打开完整列表，数字链接支持键盘和触屏操作。
- 查询组合子单状态、[确认收款、纠正账务或重新补查](../app/Filament/Resources/CryptoPaymentReviewResource.php)成功后刷新侧栏。其他来源的变更在下次加载侧栏时反映。
- SQLite 内存库相关回归 236 项、2,262 个断言通过，Pint、前端构建和 `git diff --check` 通过。Chrome 使用商户测试页面验证数字和菜单文字的跳转，并用模拟侧栏响应验证刷新后链接仍可用。

## 2026-12-14 优化后台日志搜索、筛选与大文件读取

- 「日志查看」的关键词框支持搜索正文，以及上下文各层级的 `order_no` 和 `merchant_order_no`。上下文订单号按完整值匹配，搜索沿用当前日期、日志级别和文件筛选。[日志页面](../app/Filament/Pages/LogViewer.php)
- 「日志查看」的日期范围包含结束日期当天。大文件从末尾按预算读取，合计最多读取 2 MiB，保留最新 1,000 条完整记录。截断处的日志片段不进入列表。[日志页面](../app/Filament/Pages/LogViewer.php) · [读取服务](../app/Filament/Support/RecentLogProvider.php)
- 后台日志清空沿用插件的 `LOG_ENABLE_DELETE` 开关和单文件大小限制。日志查看回归 13 项、63 个断言通过，Pint 和 `git diff --check` 通过。

## 2026-12-14 商户可确认本商户的链上待审核订单（当前工作区）

- 超级管理员可通过「角色权限分配」为已有商户角色勾选「确认收款」。具有「查看订单」的角色成员可在本商户待审核订单详情核对应收、已收和差额，用本人的动态验证码按实收确认履约。普通商户的内置角色默认不授予此权限。[角色模板](../app/Services/MerchantRoleProvisioningService.php) · [确认弹窗](../app/Filament/Resources/CryptoPaymentReviewResource.php)
- 入账事务重新核对账号权限、商户归属、订单状态和链上证据。重复提交只产生一份收入凭证，旧的首次确认请求不能触发账务纠正。已入账订单的纠正仍限平台人员。[授权](../app/Support/CryptoFinanceAccess.php) · [入账服务](../app/Services/CryptoBalanceService.php)
- 本地 SQLite 内存库的链上收款、角色及资源权限相关回归 891 项通过。线上按常规流程部署后，由超级管理员按需勾选并保存角色模板。

## 2026-12-14 已有商户角色的权限模板保存提速（当前工作区）

- 「角色权限分配」原先对每个商户的每个默认角色重新绑定全部权限，并反复重载全平台权限缓存。[角色模板同步服务](../app/Services/MerchantRoleProvisioningService.php)改为每 100 个商户核对一次实际授权，按差异批量增删关联。缺少的默认角色仍会补齐，模板修改与权限更新在同一事务提交。平台共享的「商户级管理员」继续由部署流程中的 `PermissionSeeder` 同步。
- 本机 SQLite 内存库使用同一组 50 个商户测试，原样保存从约 27.1 秒、1,755 条 SQL 降至约 18 毫秒、6 条查询。给一个模板新增一项权限并同步 50 个商户约 18 毫秒。角色权限、资源访问与链上收款相关 87 项回归、795 个断言通过。线上 MySQL 耗时待部署后验证。

## 2026-12-14 超级管理员仪表板调整（当前工作区）

- 商户级管理员首页复用四张对比指标卡和订单明细弹窗，按名下商户和当前筛选查询。支付统计增加「所属商户 / 管理员」，按可见渠道的配置展示归属。相关回归 167 项、833 个断言通过，前端构建通过。
- 商户级管理员首页增加商户成交额排行和支付方式排行，替换该视角的支付方式使用占比饼图。排行及报表仅统计名下商户，共用渠道按订单所属商户隔离。相关回归 163 项、798 个断言通过，前端构建通过。
- 趋势图和指标卡可在仪表板内打开对应订单明细，沿用当前筛选、指标事件日期和已汇总日期。点击商户或支付方式排行会保留现有筛选、追加排行项并打开对应统计页签。相关回归 113 项、568 个断言通过，前端构建和 Chrome 图表点击验证通过。
- 默认近 30 天，可单独清除维度筛选或重置。展示区间最近汇总时间，趋势图区分待汇总和真实零值。
- 四项核心指标按可比日期对比上一周期，成对排除当天及任一侧待汇总日期。支付方式排行可切换成功笔数、成交额和失败笔数，失败排行展示失败率和已终态样本量。筛选、排行和报表展示后台名称，同名渠道附标识。
- 涉及 `AdminDashboard`、`DashboardService`、仪表板小组件和报表视图。统计与仪表板相关测试 110 项、544 个断言通过，前端构建通过。

## 2026-12-11 移除后台静态配置演示（当前工作区）

- 移除商户入驻向导、商户创建与编辑、支付方式列表上的演示入口，以及 `/showcase` 路由、演示视图和专用权限检查。日常配置继续使用原后台页面。
- 本地路由列表已无 `/showcase`。商户创建、渠道授权、支付方式与应用权限等相关测试共 90 项、725 个断言通过。

## 2026-12-11 争议审核回复未读提醒（当前工作区）

- 侧栏「争议审核」用对话气泡和数字显示当前账号有未读回复的争议数，点击直达「仅看有新回复」。列表在事件编号旁显示该事件的未读回复数，并展示最近回复时间。
- 回复时间线按当前页加载的回复确认已读。确认令牌绑定账号、争议和本页回复，写入时重新检查可见范围；自己的回复和上线前的回复不计未读。现有回复、关闭事件及资金逻辑均不受影响。
- 本地 MySQL 已执行新增迁移并记录历史回复基线。争议附件、回复和售后回归 57 项、631 个断言通过，前端构建通过。

## 2026-12-14 链上异常款确认与订单履约状态（当前工作区）

- 订单详情在已收金额后显示占报价的比例，平台可在「区块链信息」内确认待审核订单的实收。首次人工确认按商户结算模式进入「待发货」或「待结算」；后续账务纠正保留付款时间和履约进度。规则和入口见 [D-94](decisions.md#d-94-链上异常款人工确认后的订单状态)。
- 订单列表显示履约状态，报价明细保留复核原因。「链上核验已满 24 小时」通过状态列提示查看。
- SQLite 内存库运行链上支付、Tatum、订单筛选、物流和结算等回归，1,007 项测试、9,592 个断言通过。另复测人工确认和纠正弹窗 3 项、83 个断言。Pint 和 `git diff --check` 通过。

## 2026-12-11 付款站用原绑定配置处理 PayPal 和 Stripe 旧订单通知（当前工作区，未部署）

- 网关插件 `1.18.6` 修复了部分 PayPal 和 Stripe 通知因订单凭证快照解密失败而中断的问题。付款站可以读取原交易绑定的当前配置并核验通知。成功付款仍按单向渠道核实实收。付款站升级和事件重发步骤见[升级说明](../plugins/merchant/sscpay-gateway-aggregator/UPGRADE.md)。
- 逐笔退款支持重发原退款通知，付款站核对原收款交易引用后按退款号处理。旧快照不可读时，平台主动查询退款明细仍可能返回补查未完成。
- PHP 8.3.35 下，付款站全部 23 个独立回归脚本通过，包括 PayPal 通知 104 项和 Stripe 通知可靠性 42 项。网关分发测试 3 项、62 个断言和 `plugins:check --base=HEAD` 通过。本地重建了网关 ZIP，已核对清单 SHA-256，包内本次改动的 5 个 PHP 源文件与工作区内容一致。渠道响应使用模拟数据，线上原事件仍需在实际付款站核对。

## 2026-12-10 订单后台优化与链上付款补查

这批改动已通过提交 `635cea2` 推送至 `origin/dev`。
## 2026-12-11 链上收款跨天核验与异常审核（当前工作区，未部署）

- 报价有效期按入块时间判断。按时足额的收款进入「核验中」，共享网络链头唤醒达到目标高度的交易，逐笔核实后由结算任务一次入账。健康收件可以等待超过 24 小时。详见 [D-93](decisions.md#d-93-区分报价入块期限和确认等待时间)。
- 少付、多付、迟到、多报价地址有款及重组证据冲突转「待审核」。已入账订单保留既有收入及付款事实。平台人员可从订单列表筛选后，在详情按实际证据和动态验证码入账或纠正账务。平台和商户订单列表均将客户邮箱放在订单编号旁，跨日核验的订单在状态下方显示「链上核验已满 24 小时」。
- 英文付款页在核验和审核期间仅显示进度。商户查询继续返回 `pending`，并在 `crypto_payment.state` 提供详细进度。WooCommerce 的两个发行包升至 1.2.3，OpenCart 3／4 升至 1.1.3。旧单升级和后台操作见[部署说明](../doc/deployment.md#32-区块链系统配置与升级)。
- 独立 MySQL 8.0.33 完成迁移，158 项入账、核验、历史回填和后台回归通过（3,108 个断言）。PHP 8.3 和 SQLite 全量回归共 2,988 项，2,975 项通过，13 项要求专用 MySQL 环境而跳过。模拟链响应覆盖等待超过 24 小时、链重组、更换报价和重复入账保护。四个商城安装包通过构建及协议检查，买家页 23 项前端测试和资源构建通过。

## 2026-12-11 使用原绑定 PayPal 配置核实旧订单收款（当前工作区，未部署）

- 付款站网关 `1.18.5` 支持 PayPal JS 和 REST 订单在凭证快照无法解密时逐单核实。平台主动查单或已验签的成功扣款事件可以触发恢复，付款站使用原绑定配置查询 PayPal 订单及实际扣款。见[升级说明](../plugins/merchant/sscpay-gateway-aggregator/UPGRADE.md)。
- PHP 8.3 下，付款站全部 23 个独立回归脚本通过，包括 PayPal／Stripe 通知 90 项、Stripe 可靠性 37 项。插件分发测试通过 3 项、62 个断言，`plugins:check --base=HEAD` 和网关安装包构建通过。渠道响应使用模拟数据，现场收款仍需升级后逐单核实。

## 2026-12-10 法币渠道支持 100% 交易手续费（当前工作区，未部署）

- 法币支付方式及其商户独立配置可保存 100% 费率。固定费为零时，顾客全额支付，商户收入流水记 0.00 USD；有正固定费时，该渠道无法承接该单。区块链渠道与商户通用默认费率上限均为 99.9999%。[D-92](decisions.md#d-92-法币渠道支持全额交易手续费)
- PHP 8.3.35、SQLite 内存库下，表单、商户配置、普通与组合下单、结算和链上报价等相关回归 265 项通过，共 2,397 个断言。网关使用模拟响应。Pint 和 `git diff --check` 通过。

## 2026-12-09 降低五类链上付款码首次展示的 Tatum 请求数（当前工作区，未部署）

- 初次创建订阅时按凭证复用成功同步的 HMAC，持久记录创建尝试。创建响应丢失时按原回调身份找回订阅。新派生地址在订阅核实后按冻结的起始区块完成一次历史补查，发布前再次核对订阅。TRC20 的历史起止都使用毫秒。[D-91](decisions.md#d-91-五类链上收款共用一次订阅交接补查)
- 在无来款、单页历史、请求一次成功且缓存命中时，[首次展示测试](../tests/Feature/CryptoCheckoutRequestCountTest.php) 记录 ERC20／TRC20 各 9–10 次，ETH 10–11 次，BTC／LTC 各 11–12 次。区间取决于准备期间链头是否推进。首次同步 HMAC、读取行情、查询适用的订阅能力会增加请求。
- PHP 8.3.35、SQLite 内存库的链上付款相关回归通过 813 项、7,366 个断言。
- 在隔离 MySQL 8.0.33 上从旧架构完成增量升级，核实旧监控默认走恢复流程、旧地址预留的新增毫秒字段为空。五类调用计数和订阅超时、索引延迟、重组故障[回归](../tests/Feature/CryptoAddressCheckTest.php)共 8 项、416 个断言通过。Tatum 响应由 HTTP 模拟，真实供应商延迟与账单仍待上线观测。

## 2026-12-09 所有链上收款地址改为服务端本地派生（未部署）

- Tatum Free 套餐的 v3 公钥派生接口返回 403，订单因此卡在地址分配。五类链上付款方式现均按支付方式的公钥、网络和恢复地址在服务器本地派生。历史配置标识、已预留的索引和已绑定的地址继续有效。[D-90](decisions.md#d-90-服务器本地派生链上收款地址)
- 后台中英文配置提示和[部署手册](../doc/deployment.md#321-btc-测试网络钱包和平台凭证)已更新。Tatum Key 的用途包括行情、订阅及链上读取。
- PHP 8.3.35、SQLite 内存库下，787 项链上付款相关测试、7106 个断言通过。五个主网模板均验证了零 HTTP 地址分配，另覆盖全部支持的测试网、旧预留续办和恢复地址不匹配。PHP 8.4.28 也通过了 20 项独立向量测试。尚未用商户实际钱包做链上收款验收。

## 2026-12-09 链上付款准备按订单限制为三次重试

- 首次准备失败后最多重试 3 次，累计第 4 次失败即停止。重开付款页或重新报价都沿用订单计数，等待锁、退避和正常分页不消耗次数。旧订单以库内可确认的历史失败回填。独立订阅维护遵守未发布报价的准备上限，已有地址继续核验来款。实现和旧数据口径见 [D-89](decisions.md#d-89-每单链上付款准备最多重试三次)。
- PHP 8.3.35、SQLite 内存库下，Crypto/Tatum 相关回归 763 项、7045 个断言通过；付款页 JavaScript 回归 21 项通过，前端构建和 Pint 通过。独立 MySQL 8.0.33 实例验证了本次迁移的字段定义、旧数据回填、重复执行和回滚。未部署。

## 2026-12-10 订单后台优化与链上付款补查（当前工作区，未提交）

- 组合订单、订单列表、争议审核、退款订单和拒付订单共用筛选与列管理工具栏。带数量提示的「筛选」和「显示列」同排，筛选表单默认收起，点击后在工具栏下方展开。订单列表排在争议审核前；五个模块的「代理」列都只对超级管理员显示，位置在「商户」前。各模块的行范围和可用选项沿用现有权限。[共享工具栏](../app/Filament/Support/OrderTableToolbar.php)
- 已有的代理、商户、应用、状态和支付方式列支持从表头多选。勾选后立即筛选，同列命中任一选项，跨列同时满足。长选项单行显示，菜单按内容加宽，必要时可横向滚动，已选文字和勾选图标用绿色。「全部」仅清除当前列的条件。[表头筛选逻辑](../app/Filament/Support/HasOrderHeaderFilters.php) · [下拉菜单](../resources/views/filament/tables/order-header-filter.blade.php)
- 普通订单列表把系统订单号、深青绿色商户订单号和蓝色三方交易号放在同一列，点击可复制对应编号。三方交易号有值时才出现。移除发货状态列及其表头下拉，发货状态仍可在筛选面板多选。净入账金额展示金额与币种，右侧依次显示支付方式、客户邮箱。「本次查询统计」移到工具栏左侧，按当前筛选和搜索统计全部匹配订单；展开时才计算，链上金额仍按网络和资产分别汇总。[订单列表](../app/Filament/Resources/OrderResource.php) · [统计按钮](../resources/views/filament/tables/order-list-summary-trigger.blade.php)
- 订单详情的订单信息、金额、结算、区块链、售后及付款人资料等区块均可独立收起。客户与物流默认收起，其余区块默认展开。底部商品、事件及通知等标签页归入可折叠的「记录与明细」。[订单详情](../app/Filament/Resources/OrderResource/Pages/ViewOrder.php)
- 链上订单详情在「区块链信息」顶部集中显示已收、账本净入账和平台可见的服务费。地址、报价金额和可复制的交易哈希按各自报价展示。单报价的确认笔数显示在报价标题；多报价额外汇总同网络、同资产的整单确认笔数。部分确认时显示已确认笔数和总笔数。复核原因按界面语言显示，展开可查原始代码。人工收款纠正和重新核验移至区块标题旁，沿用原权限、商户范围和动态验证码。链上详情隐藏法币退款、网关退款核对及拒付入口。客户与物流标题下显示发货和商户回传状态。[链上报价明细](../resources/views/filament/resources/order-resource/crypto-blockchain.blade.php)
- 组合订单的「查看」进入独立只读详情页，付款记录按笔次显示商户订单号、支付方式、金额、状态及支付成功时间。大屏显示表格，窄屏按笔堆叠。具备普通订单查看权限时，点击父单商户订单号进入筛出全部子单的订单列表，点击付款记录中的商户订单号只筛出该笔子单。两个跳转条件在筛选表单中隐藏，仍可通过「重置」清除。[组合订单资源](../app/Filament/Resources/CombinedOrders/CombinedOrderResource.php) · [独立详情页](../app/Filament/Resources/CombinedOrders/Pages/ViewCombinedOrder.php)
- 旧报价仍有效、订阅仍在线，但历史覆盖不满足要求时，重新打开付款页会重新排队补查。补查完成前页面显示准备中并隐藏地址。补查完成后继续使用原报价、地址和订阅，已有重试退避继续生效。[付款准备服务](../app/Services/CryptoCheckoutService.php) · [付款页回归](../tests/Feature/CryptoCheckoutTest.php)
- 筛选表单兼容本地 Filament 5.7.3 自带的重置按钮和锁定版本 5.9.0 的重置动作。本次在 PHP 8.3.35、SQLite 内存库下用锁定版依赖运行订单后台、组合付款、退款拒付和物流回归，298 项测试、3162 个断言通过。本地版的工具栏、统计、详情折叠和组合订单跳转抽测 8 项、214 个断言通过，前端构建通过。[内联筛选表单](../resources/views/filament/tables/order-list-filters.blade.php)
- 同一测试环境下使用模拟链上服务，付款页相关 28 项测试、1134 个断言通过。前期已在浏览器核对订单 179 和多报价演示单的金额摘要、操作位置、复制反馈与物流展开。本轮未部署，本地站点 HTTPS 端口暂时无法连接，最新布局、表头下拉定位、订单号复制和真实链上补查仍待实测。

## 2026-12-09 链上收款准备失败日志可按订单查询

- [准备命令](../app/Console/Commands/PrepareCryptoCheckouts.php) 对每笔失败记录系统订单号、商户及商户订单号。`phase_at_start` 是本轮开始时的阶段，`step` 保留实际出错的应用方法路径，`cause` 和可用的提供商 HTTP 状态码说明原因。凭证、请求参数和提供商响应正文不写入诊断。查询方式见[部署手册](../doc/deployment.md)。
- PHP 8.3.35、SQLite 内存库下，付款页和链上建单回归共 34 项、1120 个断言通过，覆盖历史查询和订阅查询分别返回 503、异常脱敏及后续重试。未部署。

## 2026-12-09 使用同一 Stripe 账户核实旧订单收款（当前工作区，未部署）

- 付款站网关 `1.18.4` 支持在历史凭证快照无法解密时，使用该订单原先绑定、当前仍启用的 Stripe 配置核实收款。平台主动查询与已验签的付款成功通知按原 Checkout Session 核对实收、金额、币种、交易引用及退款／争议情况，符合条件的订单沿用原付款通知与平台入账流程。操作见[升级说明](../plugins/merchant/sscpay-gateway-aggregator/UPGRADE.md)。
- PHP 8.3 下，付款站 22 个隔离测试脚本全部通过，包括 Stripe 网关适配 16 项、Webhook 与主动查单 37 项。`plugins:check --base=HEAD`、网关安装包构建和独立加载检查通过。未连接生产 Stripe 账号，现场订单仍需升级后逐单核实。

## 2026-12-09 商户列表可集中查看对接信息（当前工作区，未部署）

- [商户列表](../app/Filament/Resources/MerchantResource.php) 在所选商户行提供「对接信息」。具备商户、应用和支付组管理权限的平台账号可单独复制字段，或点击「复制全部对接信息」取得按应用和支付组分段的纯文本。批量复制复用当前弹窗的 API 根地址、应用凭证和支付组标识，保留停用标记。弹窗打开时核对商户归属，软删除项不显示。[商城插件安装指南](../doc/payment-plugin-installation.md) 已补充取值入口。
- PHP 8.3.35、SQLite 内存库下，[对接弹窗回归](../tests/Feature/Filament/MerchantIntegrationInfoTest.php)、相邻商户页面及插件安装指南共 29 项测试、235 个断言通过。

## 2026-12-09 PayPal 首次扣款回调可按原订单链接查单（当前工作区，未部署）

- 付款站网关 `1.18.2` 在扣款通知缺少 `related_ids.order_id` 时按 Capture ID 查交易，首次通知可能早于本地记录 Capture ID。`1.18.3` 在 JS 和 REST 两种模式下都识别资源 `rel=up` 的订单路径，并拒绝相互冲突的父订单号。查单失败日志增加事件类型、事件 ID 和资源 ID。见[升级说明](../plugins/merchant/sscpay-gateway-aggregator/UPGRADE.md)。
- PHP 8.3.35 下，Webhook 路由回归 78 项、支付过期与历史会话回归 60 项通过。退款、付款证据、插件协议和安装包加载检查通过。已复现旧版漏查分支；现场事件类型与该笔收款状态仍待核对。

## 2026-12-08 新 BTC 地址先订阅再补查（当前工作区，未部署）

- 预留索引时保存派生区块高度和哈希，报价失败后重试沿用原起点。订阅核实后，交接补查从该高度查到订阅后的链头，覆盖完成前隐藏地址。提前到达的足额付款等交接完成后再自动入账。恢复旧地址仍先补查监听空档，首次退订后的第 3、7 天按原计划执行。[D-88](decisions.md#d-88-新-btc-地址先订阅再按派生高度补查)
- 交接会作废激活前已开始的分页。派生锚或上轮结束锚发生重组时，带派生锚的新 BTC 请求扩大到从高度 0 开始查询，后续保留扩大后的范围。[地址历史服务](../app/Services/CryptoHistoryScanService.php)
- 模拟单地址、行情冷缓存、无重试的首开，请求数从 29 次降至 22 次。少 6 次标准 RPC 和 1 页地址历史，按公开单价每单省 32 credits。[首开回归](../tests/Feature/CryptoCheckoutTest.php)
- PHP 8.3.35、SQLite 内存库和模拟 Tatum 下，相关回归 715 项、6461 个断言通过。独立 MySQL 8.0.33 上验证了增量迁移的升级、回滚、再次升级，并通过 28 项付款页和恢复测试、1050 个断言。Pint 和 `git diff --check` 通过，真实提供商的索引时延与账单仍待上线核对。

## 2026-12-08 减少 BTC 付款准备期间的 Tatum 请求（当前工作区，未部署）

- [BTC 地址补查](../app/Services/CryptoHistoryScanService.php) 按区块高度查询，订阅前和交接时各省一次起始块的 `getblockhash` 和 `getblock`。仍核对创世块、链头、上轮结束块的哈希，完成每轮查询前再核对一次本轮结束块。第 3、7 天的迟到款补查沿用同一逻辑。
- [付款准备](../app/Services/CryptoCheckoutService.php) 复用本次激活订阅时按 ID 核验的结果。已激活的订阅仍需实时核验，交接补查完成后再查一次远端状态才展示地址。这项查询合并适用于共用该流程的链上渠道。
- 单地址、行情冷缓存、首次成功且无需重试的 BTC 付款准备，模拟 Tatum 的请求数从 34 次降至 29 次。其中 RPC 从 22 次降至 18 次，按每次 2 credits 可核算每单节省 8 credits。另少 1 次订阅状态 GET，公开通知定价未单列其单价。[Tatum RPC 定价](https://docs.tatum.io/docs/rpc-nodes) · [通知定价](https://docs.tatum.io/docs/notifications-pricing)
- PHP 8.3.35 和 SQLite 内存库下，付款准备、订阅维护、地址历史、迟到款补查、交易核验及入账等 14 个测试文件共 320 项、3955 个断言通过。Pint 和 `git diff --check` 通过。

## 2026-12-08 顾客首次打开付款页才准备链上收款（当前工作区，未部署）

- 统一建单冻结费率并返回本地付款链接。收到付款页首个有效的 `open` 后才安排派生地址、获取行情、生成报价和创建订阅。只读查单、链接预览及后台调度不会唤醒未打开的订单。商户仍应直接跳转到 `payment_url`。`crypto_payment.state=checking` 也包含等待首次打开的订单。见 [D-87](decisions.md#d-87-首次打开付款页时准备链上地址和报价)。
- [增量迁移](../database/migrations/2026_12_08_101500_defer_unopened_crypto_checkouts_until_first_visit.php) 只暂停无派生地址、无历史地址和报价的旧初始待办。已预留的索引可继续使用，已有地址的订阅和迟到款补查继续运行。
- PHP 8.3.35、SQLite 内存库、模拟 Tatum 下，15 个相关测试文件共 277 项、4045 个断言通过。独立 MySQL 8.0.33 实例上的旧待办迁移、付款页及建单回归共 30 项、1074 个断言通过。付款页 JavaScript 回归 19 项通过，Pint、`plugins:check` 和 `git diff --check` 通过。

## 2026-12-08 Tatum 订阅失败后复用已完成的地址补查（当前工作区，未部署）

- [付款准备](../app/Services/CryptoCheckoutService.php) 在首次补查完成后保存 `subscribing` 阶段。订阅创建或健康检查失败时，与维护任务共用监控退避时间。恢复后重新覆盖交接窗口再发布地址。等待期间报价到期，会补查此期间的付款再结束准备。
- [订阅维护](../app/Services/CryptoAddressMonitorService.php) 在报价不可付款时查回远端订阅。确认本代订阅不存在或成功退订后转入冷地址，并在同一事务中登记整单第 3、7 天补查。旧 `quote_not_payable` 记录到期后走同一流程。远端响应不完整或身份冲突时保留待核对状态。
- PHP 8.3.35、SQLite 内存库和模拟 Tatum 下，付款准备、订阅维护、地址历史、回调核验及入账等 11 个测试文件共 251 项、3623 个断言通过。Pint 和 `git diff --check` 通过。生产账单节省量待上线后核对。

## 2026-12-07 超级管理员可转交系统级支付方式（当前工作区，未部署）

- 支付方式编辑页在「归属管理员」旁提供转交操作，供超级管理员交接渠道维护职责。转交独立于主表单保存和网关配置同步。
- 归属服务在转交前检查所有已有商户授权，包括停用和软删除商户。出现冲突时，弹窗列出商户名称和 ID，保留原管理员、商户授权、支付组成员及独立费率。见 [D-86](decisions.md#d-86-超级管理员可转交系统级支付方式)。
- PHP 8.3.35 下，SQLite 内存库的渠道归属、商户授权、付款人资料权限等 9 个相关测试类共 158 项、1155 个断言全部通过。Pint 和 `git diff --check` 通过。

## 2026-12-02 渠道累计限额仅统计实际成交（当前工作区，未部署）

- [渠道额度服务](../app/Services/PaymentCapacityService.php) 按曾支付成功的订单计算日/月金额和当日笔数。普通下单、组合付款报价和建单均使用这一口径，未付款订单不再提前用掉额度。多笔订单在付款前取得链接时，后续实际成交可能超过建单时的累计上限。
- 建单时仍校验单笔金额。组合父单有未决子单时继续使用原单。新订单的两个预占字段留空，旧标记沿用原状态更新流程，无需迁移或回填。见 [D-85](decisions.md#d-85-渠道累计额度和笔数仅统计已成交订单)。
- [商户 API 手册](../doc/api.md) 已同步额度说明。WordPress PayPal 和信用卡插件升至 `1.2.2`，OpenCart 3、4 插件升至 `1.1.2`。四个包继续兼容现有请求、签名和通知，均已在本地构建并核对 ZIP 结构、版本和 SHA-256。
- PHP 8.3 下，SQLite 内存库的下单、渠道限额、支付状态、插件契约和分发回归共 387 项通过。另用独立 MySQL 8.0.33 实例验证了同一事务能读到其他连接刚提交的付款。合计 388 项、4484 个断言通过。`plugins:check --base=HEAD`、Pint 和 `git diff --check` 通过，真实商城安装升级待验证。

## 2026-12-03 订单列表底部增加代理和商户筛选（当前工作区，未部署）

- 后台订单列表筛选区末尾增加代理、商户。只对超级管理员和商户管理员显示。商户管理员的选项限于自己名下的商户；没有归属代理的商户归在「平台直管」。

## 2026-12-03 订单列表去掉五项筛选（当前工作区，未部署）

- 订单列表筛选去掉支付类型、结算状态、退款/拒付记账、物流同步状态和物流异常。结算状态列、订单详情里的物流信息仍保留。

## 2026-12-01 区块链转账表增加核验和确认时间（当前工作区，未部署）

- 订单「区块链信息」里每笔链上转账在链上状态后增加核验时间和确认时间。时间用后台时区，没有核验或尚未确认时留空。没有转账的报价，这两格同样为空。
- `CryptoOrderPresentationTest` 确认已确认转账会显示核验时间。尚未上线。

## 2026-12-01 订单详情的区块链信息改成一张表（当前工作区，未部署）

- 加密订单详情用「区块链信息」展示链上收款，不再单独展示「实际入账」，底部也不再放「历史报价与地址」和「链上转账记录」。法币订单没有这块。
- 顶部是收款地址、交易哈希、报价金额、已收金额和状态，后两项加粗。只有一条报价时，地址和报价金额取这一条。有多条报价时取实际入账的那条；还没入账则这两项留空。尚未入账时交易哈希留空，已收金额只加同一网络和资产上链上已确认的转账，状态为尚未入账。已入账后交易哈希和已收金额取原始实收，状态仍按待人工处理、已全部冲正、已人工确认／调整、已入账判断。
- 下方一张表列出全部报价和各自的转账。报价的收款地址、报价金额、有效期和报价状态跨行。任一报价待人工复核或已有复核原因时，报价状态后加「复核原因代码」。右边逐行写交易哈希、交易金额和链上状态；没有转账时这三格为空。不展示变动前后总余额和操作前后欠额。
- 已收金额、已入账、链上已确认为绿色。待人工复核、已过期、区块已失效为红色。待确认与订单页琥珀色按钮同一支黄（Amber 400）。顶部待人工处理为红色。尚未入账时，订单列表和详情的实际到账金额显示「—」。
- 「确认收款／纠正账务」和「重新补查／核验」仍在订单详情，走 `CryptoBalanceService`。订单列表不增加链上列。入账凭证仍从余额页进入，不回到左侧菜单。
- `CryptoOrderPresentationTest` 覆盖上述展示。尚未上线。

## 2026-12-01 加密资产流水展示余额变动（当前工作区，未部署）

- 流水列表的状态列改为「状态」。入账仍显示已入账，取款显示申请自己的进度。取款页的「取款状态」不变。
- 同一列表增加变动前余额、变动后余额。入账取原始凭证上的余额快照；取款取该申请最新一条操作记录上的总余额快照。申请占用余额时，总余额前后相同。
- 左侧「虚拟币资金」排在「资金管理」下面、「观察者账户」上面。
- `CryptoFinanceTest` 覆盖流水余额、状态文案和三个菜单的相对顺序。尚未上线。

## 2026-12-01 虚拟币资金三个列表增加筛选（当前工作区，未部署）

- 加密资产余额、加密资产流水、加密资产取款可按商户、网络、资产筛选。取款状态只加在取款列表。商户筛选项只对平台账号显示，选项限于该账号能管理的商户。
- `CryptoFinanceTest` 覆盖这四项筛选。尚未上线。

## 2026-12-01 虚拟币资金增加加密资产流水（当前工作区，未部署）

- 左侧「虚拟币资金」增加「加密资产流水」。同一列表按时间展示订单原始净入账和取款申请，数据仍来自现有入账凭证和取款表，不新增表或改历史金额。
- 入账行可打开对应订单。取款的审核、驳回和核销仍在「加密资产取款」。入账凭证列表继续从余额页进入，不回到左侧菜单。
- `CryptoFinanceTest` 与 `CryptoOrderPresentationTest` 共 30 项通过。Pint 通过。尚未上线。

## 2026-12-01 虚拟币资金菜单只留余额和取款（当前工作区，未部署）

- 「链上交易明细」和「区块链异常款处理」不再出现在左侧菜单。入账凭证菜单此前已隐藏。余额和取款菜单不变。原异常款页面仍保留相同操作，只是不在菜单中。

## 2026-11-30 普通支付组按最低成交负载选路（当前工作区，未部署）

- 普通新单按负载确定首选渠道。系统先从组内筛出本单可用且通过风控的支付方式，计算“当天已成交金额 ÷ 组内权重”，选择比值最低的一条。比值相同先选权重较大的渠道，再选 ID 较小的渠道。详见 [D-84](decisions.md#d-84-普通支付组按最低成交负载选取渠道) 和[选路实现](../app/Services/PaymentService.php)。
- 支付组后台展示候选排名和首选渠道；相同排名可连续命中同一条渠道。[支付组成员表](../app/Filament/Resources/PaymentGroupResource/RelationManagers/PaymentMethodsRelationManager.php) 和[商户 API 手册](../doc/api.md) 使用相同的排序说明。
- 商城客户端继续提交支付组和可选指定渠道，选路由服务端完成。按 API 手册指纹同步 WordPress PayPal、信用卡包至 `1.2.1`，OpenCart 3、4 至 `1.1.1`；四个安装包已在本地构建并核对版本、结构及 SHA-256。
- 在隔离的 SQLite 内存库运行路由、后台、下单、收款链接、组合付款和插件契约／分发相关测试，388 项、3898 个断言全部通过。`plugins:check --base=HEAD`、Pint 和 `git diff --check` 通过，尚未上线。

## 2026-11-30 修复 PayPal 付款资料补查缺少 Capture（当前工作区，未部署）

- 沙箱实测中，带 `fields=payment_source` 的查询仅返回订单 ID，默认查询返回同笔已完成的 Capture。[付款站网关](../plugins/merchant/sscpay-gateway-aggregator/src/Gateways/AbstractPayPalGateway.php) `1.18.1` 使用默认订单响应核对 Capture ID、金额和币种，并归档响应原文。已处于 `pending` 的任务在升级后到期重试。见[补查协议](../doc/wordpress/s-system-payment-status-notify.md#首次成功后的资料来源)。
- 付款站回归覆盖 PayPal JS 和 REST、响应缺少 Capture 时保留任务，以及重试后逐字节归档。PHP 8.3 隔离 SQLite 环境的收件、同步和订单详情测试共 30 项、253 条断言通过。插件协议检查和安装包校验通过。该笔沙箱订单升级后的归档结果待实际付款站确认。

## 2026-11-30 后台按渠道归属展示订单付款人资料（当前工作区，未部署）

- 平台与商户后台的[订单详情](../app/Filament/Resources/OrderResource/Pages/ViewOrder.php)新增「付款人资料」。按来源展示已归档的 PayPal 账户 ID、钱包邮箱、付款账户地址，以及 Stripe 客户 ID、结账邮箱、账单邮箱和渠道返回的账单地址。资料快照与渠道 webhook 可独立翻页，查看原文时读取选中投递的正文。
- [读取服务](../app/Services/OrderPayerDetails.php)在展示资料和打开原文时均核对当前订单范围、渠道归属及已核实的收件关系。系统超级管理员、商户自有渠道的本商户账号、系统渠道的归属管理员按 [D-83](decisions.md#d-83-订单付款人资料按渠道归属授权) 访问。页面使用已有归档数据，无需新增数据库迁移。
- PHP 8.3 的 SQLite 隔离环境运行订单详情、渠道归属、观察者、付款收件等 118 项回归，1,055 条断言通过。独立 MySQL 8.0 实例运行[付款人资料专项测试](../tests/Feature/Filament/OrderPayerDetailsTest.php)，17 项、114 条断言通过，覆盖渠道转移、大小写不同的交易引用、原文按需读取和分页。Pint 和差异检查通过。

## 2026-11-30 PayPal 和 Stripe 付款资料归档（当前工作区，未部署）

- 付款站插件 `1.18.0` 逐次加密暂存 webhook 原文。首次确认付款后独立排队补查 PayPal Order 或 Stripe Checkout Session、Charge。Stripe 支付事务提交并唤醒原通知队列后才登记补查。失败可退避重试，漏排可从已付交易恢复。见[付款站升级说明](../plugins/merchant/sscpay-gateway-aggregator/UPGRADE.md)。
- 平台每分钟认证领取并校验原文，写入 `gateway_webhook_receipts` 后确认。已核实归属的付款资料分来源写入 `payment_payer_snapshots`，字段保留实际提取路径。本次覆盖数据采集与持久化。见[字段及接收协议](../doc/wordpress/s-system-payment-status-notify.md#付款用户资料归档)、[表结构](database.md#付款网关原文与付款人快照)及 [D-82](decisions.md#d-82-paypal-和-stripe-的原文与付款人快照独立归档)。
- PHP 8.3 隔离 SQLite 环境运行 161 项相关平台回归，1,173 条断言通过。独立 MySQL 8.0.33 上通过 22 项收件、退款测试及一项三进程重复投递测试，验证两份原文、两份来源快照和一笔既有入账。WordPress 7.1.5 核心配合同一隔离实例验证了 DB 1.8.0 升级保留既有已付记录、原文逐字节还原及重复确认。付款站 22 个测试脚本、Pint 和插件协议检查通过。本地已构建并校验公开 ZIP，真实渠道联调待部署验收。

## 2026-11-30 付款侧网关延后注册更新检查（当前工作区，未部署）

- 网关 `1.17.1` 将更新器的启动从 `plugins_loaded` 移到 `init`。此前更新检查任务缺失时，更新器会提前枚举 WP-Cron 计划，网关和 WooCommerce 都会尝试翻译计划名称。网关仍在加载时注册五分钟回调间隔，从 `init` 开始翻译显示名称。见[插件升级说明](../plugins/merchant/sscpay-gateway-aggregator/UPGRADE.md)。
- 隔离环境用 WordPress 7.0 / WooCommerce 10.8.1 和 WordPress 7.1.5 / WooCommerce 10.9.1 的核心代码复现了旧版的两条提示。新版在相同条件下均为零条，更新检查、回调队列和日志清理均成功排程。更新器与回调队列回归、26 项插件分发与下载测试和插件协议检查通过，已构建本地 ZIP。

## 2026-11-27 付款侧网关统一为一个公开安装包（当前工作区，未部署）

- 付款侧网关 `1.17.0` 通过原 HTTPS 下载和更新入口分发，包内不含环境密钥，取消独立私有初始化包。新站通过 WordPress 设置页保存回调签名密钥，升级站点继续使用其已保存的密钥。配置和安装步骤见[安装指南](../doc/payment-plugin-installation.md#付款侧安装网关站插件)。
- 网关支持 WordPress 自动更新，已有安装沿用其原更新选择。需要从 `1.15.2` 以前版本迁移的站点，先使用公开包内的 WP-CLI 脚本封存历史凭证，再覆盖安装。[部署步骤](../doc/deployment.md#网关插件的后台下载)和 [D-81](decisions.md#d-81-付款侧网关使用单一公开包)说明升级顺序。
- PHP 8.3.35、SQLite 内存环境运行插件分发、后台下载、发布同步和部署脚本测试，共 91 项、677 条断言通过。WordPress 设置、更新器、旧凭证迁移和回调日志回归，以及 `plugins:check --base=HEAD` 和 Pint 均通过。已校验本地 `1.17.0` ZIP 及安装指南中的链接。真实网关站的定时更新待部署后验证。

## 2026-11-27 观察者订单发货状态与物流弹窗（当前工作区，未提交、未部署）

- 从普通订单 [OrderResource](../app/Filament/Resources/OrderResource.php) 抽出 `shippingInfoColumn()`，普通列表与观察者列表共用运单号、同步状态颜色和现有只读物流弹窗。观察者在订单状态后展示发货状态，没有有效物流记录时显示未发货并禁用点击，已发货可点击查看公司、单号、追踪链接、发货时间、同步信息、操作人及备注。
- 观察者预加载 `shipping.operator`，弹窗订单仍通过当前表查询解析，保留授权渠道和可见状态限制；原订单查看按钮继续隐藏。导出已有物流单号列，本次不改导出结构、不增加物流写入或真实外部请求。[架构说明](architecture.md)同步。
- 验证：SQLite 内存库下 `ObserverOrdersTest` 27 项、普通订单 `OrderShippingListColumnTest` 1 项通过，覆盖只读弹窗实际挂载、未发货禁用、同步颜色、按物流事实展示及伪造渠道／状态范围外订单无法挂载。未运行数据库迁移或线上部署。

## 2026-11-27 观察者订单列顺序与查询筛选（当前工作区，未提交、未部署）

- 观察者 `OrderResource` 按要求排列十一列，补齐商户单号、渠道单号及净入账金额，移除查看按钮；保留详情路由和商户、代理信息。十二项筛选按要求排列，桌面每行四项，代理及商户选项限定在观察者可见订单范围；日期拆为独立起止项，包含起止当天。
- 新增 [ObserverOrderQueryService](../app/Services/ObserverOrderQueryService.php)，用 bcmath 整数分反推金额区间，匹配账户折算、两位截断后的显示金额，覆盖零比例及非法金额输入。入账读取订单法币净额快照并按账户比例显示，缺失快照及链上订单留空，不改变资金数据。
- [导出服务](../app/Services/ObserverOrderExportService.php) 前十一列与列表一致，末尾保留客户邮箱、币种、物流单号；商户与代理取订单归属，继续重新检查授权渠道、可见状态并保留全部查询条件。中英文文案及[架构说明](architecture.md)同步。
- 验证：SQLite 内存库下 `ObserverOrdersTest`、`OrderStatusColorsTest` 共 25 项测试、413 条断言通过；覆盖筛选授权、日期、跨页导出、折算边界、净额与空值、Excel 文本及金额类型。Pint dirty agent、`git diff --check` 通过。没有表结构或前端资源变更，未运行迁移、真实外部接口或部署。

## 2026-11-25 修复升级后商户级管理员创建失败（未部署）

- 旧站升级时未登记新增的 `web` 权限，创建商户级管理员可能因缺少 `crypto_finance.view` 中断。[平台角色服务](../app/Services/PlatformRoleProvisioningService.php)在分配角色前补齐该角色需要的权限，后台创建和编辑管理员时，账号与角色绑定在同一事务内提交。
- [部署脚本](../deploy.sh)在增量迁移后运行 `PermissionSeeder`，同步权限目录和平台共享角色。旧版报错后已写入的账号，可由超级管理员编辑原记录并保存以补上角色。详见[部署说明](../doc/deployment.md#9-日常自动部署)。
- SQLite 内存库通过 56 项后台与权限测试，覆盖缺失权限、同名不同 guard、已有角色绑定和建号失败回滚。模拟部署通过 65 项测试，覆盖权限同步顺序及同步失败时保持维护模式。

## 2026-11-25 法币退款按渠道退款单逐笔记账（未部署）

- 付款侧聚合插件 1.16.0 在 Stripe、PayPal JS / REST、Airwallex、Antom 接收已验签退款，核对原支付后推送原币金额和渠道退款号。认证查单与投递重试复用同一组凭证。升级步骤见[部署说明](../doc/deployment.md#法币逐笔退款上线)。
- 平台新增逐笔凭证、冲突审计及实扣本金字段。扣款经商户和订单行锁，以实际收入流水封顶；剩余本金为零时仍按成功退款单收取约定手续费。旧整单状态触发补查，历史人工退款须明确关联或核实为独立退款。见 [D-78](decisions.md#d-78-逐笔退款按实际入账封顶)。
- 隔离 MySQL 回归已验证相同退款号并发重发、不同退款号并发、部分退款、结算与拒付竞争，以及付款和退款乱序恢复。付款站用 WordPress 核心和独立 MySQL 8.0.33 验证了升级、重复迁移、30＋70 两次部分退款以及投递表写入失败后的整笔回滚与重试。四类渠道的报文及补查使用离线样本和模拟接口，尚未对真实支付账号联调。
- 本次运行的全量 SQLite 套件共 2,758 项，12 项跳过，仅链上凭证轮换测试的 HTTP 请求次数失败（预期 4，实际 5）；在修改前 HEAD 的独立副本上复现相同结果。商城插件协议检查和付款站 1.16.0 发布预检通过。

## 2026-11-27 付款页不再打回仍在监听的报价

- 报价未过期且地址订阅仍为活跃时，再次 `open` 保持就绪，不再清掉交接时间。订阅已冷掉时仍按原路径恢复。付款页的核查、回到页面和倒计时结束只查询状态；只有准备中才继续发起 `open`。
- 付款状态增加 `network_label` 和 `asset_label`。页面显示「TRON 主网」这类现有翻译，USDT 标出 ERC20 或 TRC20。内部网络名仍在 `network`。
- 未部署。

## 2026-11-26 已删除的地址订阅不再占着名额（未部署）

- 按编号查询和取消现在带上主网或测试网。订阅已经不存在时，Tatum 返回 403 `subscription.not.exists` 或 `subscription.subscription.not.match`，正文以 `No such subscription` 开头。这两种和 404 一样视为已删除，本地监控可以退订并释放名额。其他 403，例如免费套餐已满，仍保持失败。见 [D-79](decisions.md#d-79-已删除的地址订阅按-403-释放)。
- 验证：订阅客户端、监控退订、凭证轮换、收款页、历史扫描和入账回归通过。未对生产订阅执行删除。

## 2026-11-26 ETH 新报价与显示改为 8 位（未部署）

- 新的 ETH 报价在向上取整到 1 wei 之后，再向上取整到 8 位 ETH。正好 1 ETH 显示为 `1.00000000`。账本仍保存 wei，`decimals` 仍是 18，到账仍须与应付 wei 完全一致。已有报价不改写；快照没有 `payment_decimals` 时继续按 1 wei 重算。见 [D-78](decisions.md#d-78-eth-报价与显示使用-8-位小数)。
- 不能被 10^10 wei 整除的数量仍显示 18 位，避免把 1 wei 显示成 `0.00000000`。BTC、LTC、USDT 的位数不变。
- 付款页进度条按应付和已收各自的小数位数对齐后再计算。应付 `0.04080000`、已收少 1 wei 时进度为 99。
- 验证：报价、收款页与后台展示回归 163 项通过。进度条用页面函数核对 9 组金额，少 1 wei 为 99；`npm run build` 通过。未在浏览器打开付款页。未部署。

## 2026-11-25 通知订阅改用 Tatum 的链名（未部署）

- Tatum 创建地址通知不接受内部名 `litecoin-testnet` 和 `tron-shasta`，返回 HTTP 400 `validation.failed`。允许值分别是 `litecoin-core-testnet` 和 `tron-testnet`；莱特币主网对应 `litecoin-core-mainnet`。订阅没有建成，付款页一直停在准备中。
- 只在创建、按地址回查、Shasta 的 `finality` 能力查询，以及订阅列表和回调的链名核对时转换。数据库、地址派生和创世块配置仍用内部网络名。主网和测试网不能互相认成同一条链。BTC／LTC 仍不发送 `finality`。
- 验证：`TatumSubscriptionClientTest`、`TatumWebhookTest`、`CryptoAddressMonitorTest` 共 81 项、294 个断言通过。未部署。监控表上的一小时退避只约束 `crypto:maintain-subscriptions`。付款准备会直接重建订阅，部署后执行 `crypto:prepare-checkouts` 即可，不必等到 2026-11-25 18:57（Asia/Shanghai）。

## 2026-11-25 波场创世块允许没有时间（未部署）

- Shasta 和主网高度 0 的区块头没有 `number` 和 `timestamp`。准备付款核对网络时必读这一块，空时间被当成整数后抛出 `Invalid history integer.`，付款请求不会创建。
- 高度仍从 `blockID` 前 16 位推断。仅高度 0 且时间缺失或小于 1 毫秒时，用 1 毫秒占位；后续区块仍必须带时间。创世块继续只用于核对 `blockID`。
- 验证：`CryptoBlockHistoryTest` 与 `CryptoTronVerificationTest` 共 67 项通过。未部署，也未对生产节点重跑准备。

## 2026-11-25 莱特币测试网派生改用 ttub（未部署）

- Tatum 的莱特币测试网地址接口只接受 `ttub`（版本字节 `0436f6e1`）。Electrum-LTC 导出的是比特币测试网 `tpub`（`043587cf`），直接提交会得到 HTTP 400：`xpub must be a valid testnet LTC xpub`。付款请求因此不会创建。
- 后台仍只保存 `xpub`／`tpub`。`litecoin-testnet` 在调用 `/v3/litecoin/address` 前，只替换版本字节并重算校验和，链码和公钥不变。比特币测试网仍发送原来的 `tpub`。
- 验证：`CryptoPublicKeyTest` 与 `TatumReadClientTest` 共 17 项通过。未对生产 Tatum 重新发起派生，也未处理报价接口 `code=0` 的连接失败。

## 2026-11-24 WeTech 预警服务独立管理（未部署）

- 在同一账号下分别启停 Ethoca 和 RDR，各自按 Descriptor 或 MID 多选绑定支付方式。共享凭证、webhook 和已有预警编号保持不变，无需迁移。配置入口、开关和补查范围见[部署说明](../doc/deployment.md#34-wetech-拒付预警配置)及 [D-77](decisions.md#d-77-拒付预警按产品启停按账号验签)。
- 服务停用后不接收新案件，不调度该服务的补查、自动匹配、提醒或待发送反馈；已绑定渠道和已有案件保留。预警列表可按服务筛选，详情保留候选订单和按商户授权检查。
- 验证：SQLite 内存库和隔离的 MySQL 8.0.33 各通过 15 项回归、143 个断言；前端构建、Pint 和差异检查通过。未对真实 WeTech 账号投递或执行生产变更。

## 2026-11-23 WeTech 拒付预警模块首期（未部署）

- 新增 [服务商驱动模块](../app/Services/ChargebackAlerts/ChargebackAlertDrivers.php) 和 [统一回调](../routes/chargeback-webhooks.php)。WeTech 接收 Ethoca/RDR 普通预警、Ethoca 反馈通知、两类注册状态，分别补查列表及注册结果。保留 RDR 收费级别更新和 Ethoca 人工反馈结果，原始推送报文与完整卡号不入库。
- 后台可选择驱动和服务、填写只写加密密钥，并通过现有授权面板点选多个支付方式。预警详情展示已关联订单或待核对候选，按验签账户、收单标识及历史渠道范围匹配，归属以订单商户为准。支持记录人工核对、ARN 和 Ethoca 反馈，提醒发给实际订单商户。
- 变更范围与上线步骤见 [D-76](decisions.md#d-76-拒付预警按服务商驱动接入) 和 [部署说明](../doc/deployment.md#34-wetech-拒付预警配置)。配置默认关闭。真实接口联调仍需供应商测试账户，实际退款、预警费入账和 RDR 自主决策继续按后续阶段验证。
- 验证：SQLite 相关回归 153 项、878 断言通过。独立 MySQL 8.0 测试库的新功能 13 项、111 断言通过，新迁移回滚与重跑通过。前端构建、路由缓存、调度注册、商城插件协议、Pint 和差异检查通过。

## 2026-11-23 后台首页按需刷新当天统计（未部署）

- 首页筛选区间仅为系统时区今天且账号有 `orders.view` 时，提供「实时更新数据」。复用 `OrderStatsAggregator` 重算当天所有维度，保留筛选和当前报表，不改历史统计、订单或账务。旧统计页、定时任务与首页共用按日锁，原调度不变。
- PHP 8.3 / SQLite 下首页、组件、统计聚合及相关报表回归共 120 项通过（623 条断言）；Pint、前端构建和差异检查通过。未验证 MySQL 并发。

## 2026-11-21 插件下载中心增加双端安装教程（本机验证）

- 从「插件下载」可免登录打开 `/plugins/guide`，按网关站和商城站分别核对所需安装包、凭证来源、沙箱验收及回调密钥排查步骤。目录和正文从[同一份操作手册](../doc/payment-plugin-installation.md)生成；网页不展示实际密钥，也不分发私有初始化包。
- `PluginDistributionTest`、`OpenCartDistributionTest` 共 16 项通过（377 条断言）；前端构建及本机网页访问通过，已在窄屏检查目录跳转与表格滚动。未部署生产或触发真实支付。

## 2026-11-21 付款侧网关匿名更新、私有初始化与日志（未部署到生产）

- 网关 `1.15.2` 的安装 ZIP 和更新清单通过独立 HTTPS 路由公开，不使用令牌；默认更新域名可在 WordPress 设置页修改。`plugins:sync` 仅发布主包；历史私有版本不给匿名下载，尚未保留旧解密密钥的旧客户端不会被自动覆盖。
- `plugins:gateway-setup` 仅在本地生成含指定默认值的私有初始化包，激活后密钥加密保存在本站，无须改 `wp-config.php`。已保存的自定义值优先，设置页不回显。旧网关凭证的解密密钥也不进公开包，独立测试覆盖旧密文在主包覆盖后仍可读。见 [D-75](decisions.md#d-75-网关公开更新与回调密钥只写) 与[部署步骤](../doc/deployment.md#网关插件的后台下载)。
- 移除设置页下方的 API 认证提示；日志支持分页、页码跳转与确认清空。网关数据库结构、支付签名算法及商城 API 协议均未改变。
- 本机验证：17 个插件脚本、91 项 Laravel 分发／后台下载／部署回归（786 条断言）、协议检查、Pint、ZIP 完整性及逐文件凭证检查通过。已发布到本机 `local` 磁盘，用无凭证请求读取清单和两条 ZIP 地址并核对 SHA-256；未部署生产或触发真实支付。

## 2026-11-20 部署打包网关插件与后台下载

- `deploy.sh` 安装网关的锁定运行依赖，`plugins:sync` 同步构建并发布网关 ZIP 和稳定版索引。创建及编辑支付方式页的页头增加「下载网关插件」，通过当前面板的登录和支付方式管理权限从私有磁盘下载。见 [D-74](decisions.md#d-74-网关插件随部署发布并在后台下载)。
- 本机私有存储已发布网关 `1.15.0`。五个插件的部署预检通过，164 项关联测试、1169 条断言通过，覆盖 ZIP 加载、重复发布、平台及商户后台下载和未授权访问。协议检查、配置及路由缓存验证与 ZIP 完整性校验通过。本次在本机和测试环境验证。

## 2026-11-20 商品 API 并入付款侧插件（本机验证）

- `sscpay-gateway-aggregator` 升至 `1.15.0`，接管原商品与变体接口及状态探测接口。原地址、响应结构和 WooCommerce 密钥继续用于 Laravel 同步，缓存命中也返回分页头。撤下独立商品插件源码与测试包，保留单一聚合插件的私有测试 ZIP。见 [D-73](decisions.md#d-73-商品-api-并入收款站聚合插件)。
- 本机 WordPress 已安装新版并移除旧商品插件，其余插件启用列表一致。管理员在插件设置页可查看预填的出站回调密钥并修改保存。站点默认值来自本机私有配置，保存值优先。Laravel 本地已有的验签值匹配。
- 本机目录共 75 件已发布商品，接口认证、分页和匿名拒绝检查通过。设置页表单和 WordPress 到 Laravel 的签名测试事件通过，测试事件未触发订单处理。插件的 15 个回归脚本、Laravel 的 35 项测试（373 条断言）、协议检查和测试 ZIP 完整性校验均通过。此次变更仅用于本机，未发布。

## 2026-11-20 商城客户 IP 透传与订单展示（当前工作区，未部署）

- WooCommerce 与 OpenCart 结账从商城服务器的 `REMOTE_ADDR` 获取客户 IPv4／IPv6，放入签名 JSON；Laravel 独立保存、组合子单继承，并在法币远程建单时传给收款站。客户 IP 仅在有值的后台订单详情中展示；WooCommerce 收款站用核心订单字段显示。旧请求继续下单，历史连接 IP 不补录为客户 IP，同号重试不改首次快照。代理部署、数据语义和升版见 [D-72](decisions.md#d-72-商城结账客户-ip-透传)。
- WordPress 商城插件为 `1.2.0`、OpenCart 3／4 为 `1.1.0`、收款站聚合插件为 `1.14.0`，均只构建本地安装包；商品 API 不变。增量迁移沿用 `deploy.sh`。SQLite 内存库关联 PHPUnit **349 项、2734 条断言**及网关独立回归 **304 项**通过；四个商城包通过协议与 ZIP 校验，收款站测试 ZIP 完整。未部署、未发布，真实商城和可信反代环境仍待联调。

## 2026-11-20 收款站插件源码与测试 ZIP（当前工作区，未部署）

- 在 `plugins/merchant/` 导入网关聚合插件 `v1.13.7` 和商品同步插件 `v2.0.0` 的标签源码，保留原收款站接口和更新器。分别打包到 `storage/app/private/plugin-test-builds/`，未接公开下载、更新接口或自动部署。基线和范围见 [D-71](decisions.md#d-71-收款站插件同仓与本地测试包)；重建步骤见[测试站安装说明](../doc/wordpress/wordpress-site-setup.md#41-按站点用途安装插件)。
- 两个 ZIP 的完整性、运行依赖加载及包内 PHP 语法检查通过；网关原有 14 个脚本共 303 项回归通过，Laravel 分发回归 18 项、207 条断言通过。`plugins:check` 确认四个公开插件协议不变。尚未在 WordPress 测试站实际激活或联调远程下单、回调及商品同步。

## 2026-11-19 标识字符集与订单导出支付方式列（当前工作区，未部署）

- [支付方式表单](../app/Filament/Resources/PaymentMethodResource.php)放宽标识为大小写英文字母、数字和下划线，仍限制最多 50 字符并保留全局唯一校验。手工输入保留大小写，名称自动生成时继续转小写／中文拼音并保留数字；同步中英文提示和格式回归。
- [订单列表](../app/Filament/Resources/OrderResource/Pages/ListOrders.php)向[导出服务](../app/Services/LogisticsImportService.php)传入当前账号，服务重新读取账号身份、启用状态及物流导出权限：商户文件省略支付方式表头和数据，商户级管理员／超级管理员输出支付方式名称，可见的软删除渠道继续显示名称，关联缺失留空。未传账号默认省略该列。表头、说明行和金额列索引同步调整，继续兼容模板填写回传。见 [D-70](decisions.md#d-70-订单导出按账号类型控制支付方式列)。
- SQLite 内存库六组相关回归通过，共 106 项测试、720 条断言，覆盖标识保存、三类账号真实下载、身份／权限变化、列对齐与物流导入。Pint、`plugins:check` 和 `git diff --check` 通过。没有新增迁移、依赖、商户 API 或商城插件协议变更，沿用现有部署流程。

## 2026-11-19 支付方式名称与标识联动（当前工作区，未部署）

- [支付方式表单](../app/Filament/Resources/PaymentMethodResource.php)将名称、标识、展示名称排为同一行，中英文界面同步调整“标识”文案。新增时名称自动生成小写英文字母／下划线标识，中文转拼音，最多 50 个字符；手动修改后保留自定义值。
- 新建或主动修改标识时校验格式，继续保留全局唯一和软删除复用约束。既有渠道改名称时保留原标识，历史格式未变更可继续保存；不改数据库字段、历史值或商户 API 协议。已有创建测试的输入样例同步为下划线格式。
- SQLite 内存库七组相关回归通过，共 132 项测试、732 条断言，含 [21 项标识联动与兼容回归](../tests/Feature/Filament/PaymentMethodIdentifierTest.php)。Pint、`plugins:check` 与 `git diff --check` 通过。本次只调整 PHP 表单配置及文案，没有修改 Vite 资源。

## 2026-11-19 法币渠道 WordPress 授权获取密钥（当前工作区，未部署）

- [支付方式表单](../app/Filament/Resources/PaymentMethodResource.php)新增 WooCommerce 官方授权入口：填写域名后，在 WordPress 管理端批准读写权限，自动生成并回填 CK / CS。创建、编辑页共用交互，不提交其他草稿；用户保存时仍走原有持久化和配置同步，手工填写继续兼容。
- [授权服务](../app/Services/WooCommerceAuthorizationService.php)使用 10 分钟随机令牌、独立请求标识、加密缓存及原子锁，绑定当前账号、商户身份和支付方式。回调和回填重新检查权限、账号状态及渠道归属；重复回调不能替换已接收密钥。修改网站、支付类型或手工密钥时取消本次回填。只新增独立 web 回调，不变更商户 API、商城插件协议、依赖或表结构。运行要求见[部署说明](../doc/deployment.md#33-法币渠道-wordpress-授权)。
- SQLite 内存库六组关联回归通过，共 92 项测试、714 条断言，含 [36 项授权回归](../tests/Feature/WooCommerceAuthorizationTest.php)。Pint、`plugins:check` 和 `git diff --check` 通过。`npm run build` 被本机 Node 20.1.0 缺失 ICU 72 动态库阻塞；浏览器预览工具超时，真实 WordPress 管理员授权及公网回调尚未联调。

## 2026-11-19 仪表板统计页签（当前工作区，未部署）

- 首页默认显示“数据统计”总览，其后依次是有权限查看的代理统计、商户统计、应用统计和支付统计。顶部筛选随页签切换保留，移除侧栏“数据报表”入口。[仪表板](../app/Filament/Pages/AdminDashboard.php)
- 代理统计仅供超级管理员访问，按商户当前归属汇总，没有商户级管理员归属的交易列为“平台直管”。[查询服务](../app/Services/OrderStatsQueryService.php)
- SQLite 内存库六组关联回归通过，共 147 项测试、642 条断言。Pint、Vite 构建和 `git diff --check` 通过。

## 2026-11-19 仪表板筛选与数据报表（当前工作区，未部署）

- [仪表板](../app/Filament/Pages/AdminDashboard.php)新增按账号角色显示的代理、商户、应用和支付方式筛选，逐级联动，并与统计周期一起作用于首页订单指标。[查询服务](../app/Services/DashboardService.php)在每次读取时限定当前账号的商户范围，校验选项与所属关系。
- 支付方式、应用和商户统计明细移到首页，仪表板下方的“数据报表”直达明细区。移除原订单统计菜单，旧地址保留订单查看权限及手动重算操作。见 [D-69](decisions.md#d-69-仪表盘统一筛选与统计明细)。
- SQLite 内存库验证六组相关测试，共 141 项测试、582 条断言。Pint、Vite 构建和 `git diff --check` 通过。

## 2026-11-19 区块链付款页单卡片（当前工作区，未部署）

- 付款页以商户订单号为标题，在同一卡片内展示原始订单金额、应付数量、币种标签和收款网络。到账用已收到／未收到进度条表示。地址和金额旁各有复制图标，支持打开钱包时与核查按钮并排展示。[页面模板](../resources/views/payment/crypto.blade.php)
- 等待报价时显示加载状态。倒计时归零后将已展示的旧金额和地址划线，撤下二维码、复制和钱包入口。仅在当前浏览器标签页为对应付款链接保留最后一次已见报价。重新报价就绪后切换到新数据。USDT、USDC 样式按返回的币种区分，实际币种支持由现有渠道决定。[付款页交互](../resources/js/crypto-payment.js)
- SQLite 内存库 PHPUnit 共 50 项、1194 断言通过，JavaScript 共 58 项通过。Pint、Vite 构建及 `git diff --check` 通过。比特币测试网模拟页验证了 360 像素下同排按钮、加载状态、部分到账、过期删除线及重新报价。

## 2026-11-18：付款二维码带金额与 TRC20 简化展示（当前工作区，未部署）

- 用户希望扫码自动带入付款金额，常用钱包为 TronLink／imToken。[付款展示](../app/Services/CryptoCheckoutPresenter.php)为 BTC／LTC 输出带金额 URI，为 ETH／ERC20 输出网络 ID、最小单位整数和冻结合约的 EIP-681；二维码缓存按完整内容隔离，避免沿用旧纯地址缓存。
- TRC20 按用户后续确认的简化要求，显示收款地址、纯地址二维码和精确应付数量，保留地址与金额分别复制。撤回本轮未提交的钱包连接／确认流程及签名、广播代码；二维码不再指向订单页，公开状态不再下发 TRON 转账参数。[付款前端](../resources/js/crypto-payment.js)在状态失联或过期时隐藏付款信息，到账继续由既有服务端核验。
- [Blade 页面](../resources/views/payment/crypto.blade.php)增加复制应付数量和中英文二维码说明；仅带金额 URI 的网络展示打开钱包入口，TRC20 直接扫码地址后在钱包填写金额。ERC20 缺少合约快照时保留地址二维码。更新架构、开发方案及 [D-68](decisions.md#d-68-带金额付款二维码与-trc20-地址展示)。无需新迁移、依赖或部署手工步骤，沿用 `deploy.sh` 的资源构建；商户 API 和插件协议无变化。
- 验证：二维码与关联收单／报价／下单／付款页 PHPUnit 共 **70 项、1124 断言通过**（SQLite 内存库）；前端地址／金额展示、复制、入口隐藏及失效回归 **11 项通过**，全部 JavaScript 回归 **51 项通过**。`vendor/bin/pint --dirty --format agent`、Vite 构建、文档本地链接及 `git diff --check` 通过。系统 Node 缺少 ICU 库，使用已安装 Cursor Node 24.22.1 完成前端验证，未改依赖。未做真机扫码、真实链或 MySQL 验收，未部署或提交 Git；保留原有 Tatum 请求量优化改动。

## 2026-11-18：减少 Tatum 重复核验并停止无上限重试（当前工作区，未部署）

- 用户追问收到 webhook 后仍持续请求的原因及优化方式。保留验签线索、链上真实金额核查和原付款请求最低确认数快照；[订阅客户端](../app/Services/TatumSubscriptionClient.php)为新 EVM／TRON 订阅查询官方链能力，按网络、主／测试网及事件类型选择 `finality=final`。能力结果按凭证指纹加锁缓存一天；失败／结构不符时短缓存一分钟，继续普通通知和本地核验。BTC／LTC 不增加能力请求或 finality 字段，已有远端订阅不批量改写。
- [核验服务](../app/Services/CryptoReceiptVerificationService.php)固定本轮 RPC 前已排队的同商户、同请求、同交易收件，共用一次观察并保留各份证据；[核验命令](../app/Console/Commands/VerifyCryptoReceipts.php)和[地址补查](../app/Services/CryptoAddressCheckService.php)重新检查状态，跳过已由同组处理的记录。RPC 过程中或之后到达的新回调仍重新观察，不用旧缓存跳过重组核查。
- 未完成核验以 BTC 600 秒、LTC 150 秒、其他网络 60 秒起步并指数退避，最多一小时，下一次不越过首次接收后 24 小时。到 48 次或 24 小时仍未完成时转 `verification_exhausted` 人工复核并停止自动重查；延迟消费的零次收件仍先查一次，第 48 次查实成功不转复核。新地址查询可以查实并更新预算耗尽收件的结果，请求保留复核，仍走原权限／TOTP 人工核账。其他复核原因、金额和账务凭证保持。
- 验证：[请求量与停止／恢复回归](../tests/Feature/CryptoReceiptPollingTest.php)、[订阅能力契约](../tests/Feature/TatumSubscriptionClientTest.php)、订阅维护、EVM／UTXO／TRON 核验、付款页、地址补查、历史线索、入账、人工核账及 webhook 共 **285 项、4531 断言通过**。显式 SQLite `:memory:`、空 `DB_URL`、独立配置缓存路径及测试进程 512 MiB；通过 `vendor/bin/phpunit --no-progress` 联跑上述 12 个文件。两项旧重组测试改按新的到期时间推进，保留撤销确认及重新入块恢复断言。`vendor/bin/pint --dirty --format agent`、文档本地链接及 `git diff --check` 通过。
- 同步架构、数据语义、[D-67](decisions.md#d-67-回调交易核验合并与有界重试)及[部署说明](../doc/deployment.md#32-区块链系统配置与升级)。没有新增迁移、配置项、依赖或商户 API／插件协议变化，沿用 `deploy.sh` 的代码更新、队列重启与调度中断；未调用真实 Tatum／钱包接口、未做 MySQL 并发验收、未部署或提交 Git。

## 2026-11-18：物流批量上传支持两种订单号与三列文件（当前工作区，未部署）

- 用户要求 `merchant_order_no` / `order_no` 二选一，文件只含一种订单号、`logistics_company`、`tracking_number` 三列也能上传。[导入服务](../app/Services/LogisticsImportService.php)新增商户订单号及中文、空格表头别名；逐行仍限定任务商户、可履约且没有有效物流的订单，两种订单号同时填写时须匹配同一订单，空值或冲突按行报错。发货时间留空继续取文件上传时间。说明行只在首列以 `#` 开头且其余列为空时跳过，避免 `#1001` 等商户订单号携带物流数据时被忽略。
- [增量迁移](../database/migrations/2026_11_18_171052_add_merchant_order_no_to_logistics_import_task_records_table.php)为导入明细新增可空 `merchant_order_no` 原文；同步阶段限制为 80 个字符，超长输入不截断匹配。模型、后台解析记录的展示/搜索、任务错误摘要及失败行 CSV 一并保留商户订单号，失败 CSV 在原列末尾追加字段，可修正后重传。中英文上传说明和模板说明明确最少三列，无需保留其余核对列；同步架构、数据及部署说明。
- 部署沿用 `deploy.sh` 已有的增量迁移与队列重启步骤，无需新手工命令、不回填历史明细、不修改商户 API 或商城插件物流协议。
- 验证：[订单号导入回归](../tests/Feature/LogisticsOrderIdentifierImportTest.php)、模板、Excel 解析、上传记录及 Filament 文件上传共 **69 项、544 断言通过**，覆盖 CSV / XLSX / XLS 两种订单号最小文件、文本与前导零、混合空值、冲突、商户隔离、状态限制、`#` 前缀和失败行重传。使用显式 SQLite `:memory:`、空 `DB_URL` 与独立配置缓存路径；`vendor/bin/pint --dirty --format agent`、`php artisan plugins:check`、新增文档相对链接及 `git diff --check` 通过。未验证 MySQL 实际升级、未迁移业务库、未触发真实物流/通知、未部署或提交 Git。

## 2026-11-18：补齐 Telegram 回调部署注册与只读诊断（当前工作区，未部署）

- 用户反馈线上通过链接添加群聊后没有绑定成功，且不确定是否执行过回调注册。核对发现 `deploy.sh` 未调用原有注册命令，生成链接只检查本地凭证格式，不能证明 Telegram 已登记或成功投递回调。这是已确认的部署漏项；未直接访问线上，不能将其当作已验证的线上唯一原因。
- [注册命令](../app/Console/Commands/RegisterTelegramWebhook.php) 增加 `--if-configured`，仅在全部平台 Telegram 配置为空时跳过；部分配置、机器人身份/群组能力校验失败或 Telegram 拒绝注册均返回失败。[部署脚本](../deploy.sh) 在配置缓存、迁移和路由缓存之后自动注册，失败沿用维护模式保护。新增可选 `TELEGRAM_WEBHOOK_URL` 持久保存独立入口；命令行 `--url` 仍可临时覆盖，不丢弃待处理消息。
- 同一命令增加 `--check`，只调用 `getMe` / `getWebhookInfo`，报告预期及已登记地址、消息订阅、积压数量与最近错误，隐藏已知凭证、URL 用户信息及查询参数；不调用 `setWebhook` 或发送消息。未登记、地址不符、漏订阅 `message` 或待投递消息伴随错误时返回失败；保留历史错误提示，明确不能据此验证 Secret 或实际绑定。同步中英文文案、环境示例、架构及[部署排障说明](../doc/deployment.md#31-telegram-快速绑定)。
- 验证：注册命令与部署脚本回归 **84 项、411 断言通过**；补充异常响应校验后，注册命令、商户绑定、管理员绑定和服务配置页回归 **96 项、520 断言通过**（两批含重复命令用例）。使用显式 SQLite `:memory:`、空 `DB_URL` 和独立配置缓存路径；`vendor/bin/pint --dirty --format agent`、`bash -n deploy.sh`、命令帮助和 `git diff --check` 通过。未新增迁移、变更商户 API/商城插件协议或前端资源；未调用真实 Telegram、发送消息、部署线上或提交 Git。线上须登记回调后重新生成链接，由群主/管理员实际绑定验收。

## 2026-11-18：补齐退款、拒付订单的文字与时间筛选（dev，当前工作区未提交）

- 基于 `dev` 的售后入口，在 [OrderAfterSaleTable](../app/Filament/Support/OrderAfterSaleTable.php) 为两张列表添加系统订单号、商户订单号、三方交易号和客户邮箱四个独立筛选，支持包含匹配、首尾空格清理、零值及清空。复用现有中英文标签和占位文案，不新增权限；文字、时间、商户、应用及渠道条件按交集应用，继续受 MerchantScope 限制。
- 两列表增加付款成功起止时间，直接使用首次 `orders.paid_at`，后续退款/拒付状态仍可命中，历史 NULL 不回退创建时间。退款列表保留原退款范围的 `after_sale_from/to`；拒付列表新增独立 `refunded_from/to`，并保留原拒付范围，继续按原规则展示退款转拒付的拒付时间。各范围按系统时区、包含精确到秒的起止时刻，支持单边筛选和清空；退款仍取最后一次成功退款时间，不改写快照、流水或余额。
- [售后展示回归](../tests/Feature/OrderAfterSaleDisplayTest.php) 新增 15 项，先在旧实现复现缺少筛选，再实现共享筛选组件。专项最终 **44 项、581 断言通过**；与普通订单列表、后台退款/拒付动作、网关退款拒付及付款主动查询联跑，最终 **143 项、1,479 断言通过**。使用显式 SQLite `:memory:`、空 `DB_URL` 与测试进程 512 MiB；`vendor/bin/pint --dirty --format agent`、PHP 语法、文档相对链接和 `git diff --check` 通过。
- 同步架构和数据口径。没有新增迁移、依赖、API 或插件协议，也没有额外部署步骤；未运行 MySQL 专项，未调用真实支付/网关、部署线上或提交 Git。

## 2026-11-18：退款与拒付订单独立入口、详情时间及实扣费用（当前工作区，未提交）

- 按用户确认方案，在平台和商户后台的订单管理分组增加“退款订单”“拒付订单”，复用 `orders.view`、MerchantScope 和原订单详情；列表只读，不要求财务或退款/拒付操作权限，观察者不增加入口。部分/全额退款进入退款列表，主状态、网关事实或实际拒付本金凭证确认拒付后优先进入拒付列表，零本金转换同样识别，保留原退款历史。
- 新增 `OrderAfterSaleService`、`OrderAfterSaleTable`、`OrderAfterSaleDisplay` 及两个 Resource/Page，统一查询、排序、日期筛选和展示。退款取最后一次成功退款时间，普通拒付取首次本金流水时间；退款转拒付按退款时间展示。缺少本地时间时只回退同商户、当前网关引用的已接受审计，仍无依据显示未记录。详情展示逐次退款、退款费及实际拒付费；未记账费用单独标明，显式零费率不回退，已记账零费用不受后续配置变化影响。沿用原资金权限和 TOTP，原流水、余额及统计归日不改写。
- 同步中英文 `admin.order.after_sale`、架构、数据口径及 [D-66](decisions.md#d-66-售后订单独立列表与退款转拒付展示时间)。没有新增数据库字段、迁移、权限、商户 API 或插件协议；沿用既有资源自动发现与部署流程，无新增手工上线步骤。
- 验证：新增展示专项 **29 项、269 断言通过**；与退款/拒付、生命周期、主动查询、可靠记账、结算、统计、API 状态兼容、后台动作、金额区块、列表筛选、物流汇总、观察者、客服及组合订单后台联跑，最终 **312 项、2,347 断言通过**。使用显式 SQLite `:memory:`、空 `DB_URL` 和测试进程 512 MiB；两面板路由发现、限定本次 PHP 的 Pint dirty agent、文档链接及 `git diff --check` 通过。Pint 使用临时 `notPath` 排除并行任务文件，未修改仓库格式配置；并行 Tatum PHP 修改哈希保持不变。未执行 MySQL 专项、真实资金/网关调用、线上部署或 Git 提交。

## 2026-11-18：兼容订阅旧币种字段并保留主／测试网绑定（当前工作区，未部署）

- 用户在限流修复后仍看到付款页等待和命令 `checking (backfill) / 0 failed`。线上只读记录确认地址预留已 `derived`、付款请求 3 已生成，监控为 `remote_identity_mismatch`。Tatum 返回订阅 ID／地址／回调均匹配，顶层 `chain=bitcoin-testnet`，但 `attr.chain=BTC`；原代码只按 `attr.chain` 严格比较规范网络名而误拒绝。信息来自用户执行的脱敏对比，本机未直接访问线上。
- `TatumSubscriptionClient::identifies()` 复用网络核对方法：保留 `attr.chain` 直接规范网络名的兼容路径；旧 BTC／LTC／ETH／TRON 代码必须同时带与监控完全相符的顶层规范网络。顶层与属性网络矛盾、缺少明确网络、其他资产别名仍拒绝；订阅 ID、地址、回调、暂停／状态和模板检查保持。列表查回、激活、健康核对及安全取消共用此判定，不修改原有地址、报价或订阅身份。
- 在未修复代码上复现八网络别名匹配失败；补充网络／回调／地址／健康状态拒绝用例、已有 BTC 错误订阅恢复与到期取消，以及 BTC 付款页实际发布同一地址的回归。BTC 用例同时覆盖提前 7019 秒链头、双轮历史补查、既有订阅恢复和最终公开状态 `ready`，没有新地址／新订阅或资金流水。订阅、付款页、历史／两轮补查、运行配置和加密密钥保护回归 **121 项、1543 断言通过**，显式 SQLite `:memory:`、空 `DB_URL` 和测试进程 512 MiB；限定本次 PHP 的 Pint、文档本地链接与 `git diff --check` 通过。同步[排障说明](../doc/deployment.md#323-从下单到到账的测试顺序)，无需新增迁移或部署步骤。尚未执行线上同步或 Git 提交，原订单显示地址待同步后验收。
- 格式化时工作区并行新增售后模块文件，Pint dirty 对其 `OrderAfterSaleDisplayTest.php` 执行了 `no_unused_imports`，并对 `RefundOrderResource.php` 执行了 `ordered_imports`；确认 `--dirty` 会覆盖显式路径后，最后改为不带 `--dirty`、只指定本次四个 PHP 文件。未修改售后业务或测试逻辑。

## 2026-11-18：修正 Tatum 429 冷却重试，继续排查付款页准备（当前工作区，未部署）

- 用户同步两小时区块时间修复后仍无法显示付款地址。线上诊断确认新代码常量为 7200，渠道配置、链头、两个本地恢复地址及行情单独检查均正常；订单 183 尚无付款请求或地址预留。进一步记录实际请求：前三次 RPC 为 HTTP 200，第四次 `getblock` 返回 429／`Retry-After: 1`，100 毫秒后的重试再次 429。这是用户提供的线上输出，本机未访问该测试环境。
- 新增 `TatumHttpRetry`，统一五类 Tatum 客户端的安全读取重试：保留最多两次尝试；429 遵守秒数或 GMT HTTP 日期，缺失／非法头至少一秒，最多在当前调用等待五秒；更长冷却不提前重试并交回既有持久任务机制。连接／5xx 仍为有界短重试，鉴权失败和重定向不重复请求。同值 HMAC PUT 可以幂等重试，订阅 POST 创建及 DELETE 不新增盲目重试，保留创建不确定时的查回路径。
- HTTP 失败只将状态码保存在脱敏 `DomainException` 的 code，继续移除原始外部异常和正文；`PrepareCryptoCheckouts` 额外显示异常类型、文件／行号和可用的 HTTP 状态，避免只见通用重试提示。同步[部署排障说明](../doc/deployment.md#323-从下单到到账的测试顺序)，无新增配置、依赖、迁移或部署必需步骤。
- 在未修复代码上复现等待一秒却仅等待 100 毫秒的失败；覆盖冷却秒数／日期／边界、长冷却不提前重试、用尽次数及脱敏、各客户端接入、HMAC 幂等与 POST 不重复。新增完整准备流程模拟每秒三次请求，限流后最终可展示地址，地址预留和订阅各一份、无账务变更。关联回归 **334 项、4417 断言通过**，显式 SQLite `:memory:`、空 `DB_URL` 和测试进程 512 MiB；Pint dirty agent、文档本地链接和 `git diff --check` 通过。尚未执行线上同步、真实 Tatum 请求或 Git 提交，实际订单恢复仍需同步后验收。

## 2026-11-18：修复 BTC 测试网合法未来区块时间导致付款页持续准备（当前工作区，未部署）

- 用户反馈线上测试环境付款页持续显示“正在核对历史付款并准备收款地址”。所提供的任务记录显示订单 181／182 均为 `checking / backfill / preparation_retry`，付款请求尚未创建；只读诊断确认网络身份和行情正常，RPC 链头读取最终在 `Invalid history timestamp` 失败。用户提供的服务器时间为 `2026-11-18T04:39:49Z`，区块时间为 `2026-11-18T06:36:48Z`，提前 7019 秒。诊断结果来自用户在测试环境执行的命令，本机未直接访问该环境或真实 Tatum。
- `CryptoVerificationPolicy::UTXO_MAX_FUTURE_BLOCK_SECONDS` 统一采用 BTC／LTC 协议的 7200 秒上限，`CryptoBlockHistoryService` 和 `CryptoUtxoVerificationService` 同步修正。EVM／TRON 仍限制 300 秒；零／非法时间、超限未来时间、链身份、规范块、确认数和金额校验保持。原始区块时间与报价期限判断保持，超出报价的已核验付款仍转审核，不因此自动入账。
- `PrepareCryptoCheckouts` 增加每条记录状态／阶段、处理数量和无到期待办时的下次计划输出；同步[测试与排障说明](../doc/deployment.md#323-从下单到到账的测试顺序)。无需新增迁移或上线数据修复，已有检查中订单沿原计划重试。
- 测试先在未修复代码上复现 16 项失败，再修正历史读取和核验；新增 23 项覆盖提前 7019／7200 秒、超过两小时拒绝、EVM／TRON 原五分钟边界，以及保留真实区块时间、重复核验与报价外审核。最终历史读取、UTXO／EVM／TRON 核验、付款页、历史补查、两轮地址查询和入账关联回归 **210 项、4020 断言通过**；显式使用 SQLite `:memory:`、空 `DB_URL` 和测试进程 512 MiB 上限。`vendor/bin/pint --dirty --format agent`、文档链接和 `git diff --check` 通过。未执行线上部署、业务库迁移、真实资金操作或 Git 提交，已有订单恢复和真实测试网付款仍待同步代码后验收。



## 2026-11-18：两轮地址补查替代持续扫块（当前工作区，未部署）

- 按用户确认的方案移除八网络每分钟 `crypto:scan-history` 调度，改为首次实际退订 +72／+168 小时两轮整单地址查询，每三小时派发到 default 队列。覆盖全部历史报价地址；重开订阅及手动查询不重置两轮，第 7 天可覆盖停机错过的第 3 天并留审计。
- 新增 `TatumAddressHistoryClient`、`CryptoAddressCheckService`、`QueryCryptoAddressCheck` 和 `crypto:check-addresses`。BTC／LTC 地址历史、ETH 普通／内部转账、ERC20 和 TRC20 以固定范围分页发现 txid；既有 RPC 核验真实金额、规范链与确认数。每轮从地址起始高度查询完整索引，已知交易重新核验；失败保留游标，最多三次后停止自动请求。关闭历史开关只暂停任务，不消耗失败次数；队列异常保留错误。
- 新迁移创建计划／审计表、增加 `history_query_state` 并允许本地查询收件无监控 ID；真实回调仍必须绑定监控。空表可回滚，存在审计时在改表前拒绝；`deploy.sh` 迁移后自动幂等补齐旧取消记录，已有完整计划不会逐单重复初始化。旧健康窗口配置只更新默认说明，不改管理员值。
- 订单列表／详情和虚拟币异常款页增加“查询链上到账”，按当前用户与商户范围检查权限，一分钟内重复普通查询复用结果；审核重新核查保留权限、TOTP 与审计。先读取整单全部地址再决定入账，避免旧／新报价同时有款时提前付款。回调入账取消持续历史新鲜度依赖，保留确认／金额／异常款门槛；账务只消费到期待办，并保留未派发通知恢复。
- 同步架构、数据库说明、[D-65](decisions.md#d-65-退订后两轮地址补查替代持续扫块)、方案及[部署与测试流程](../doc/deployment.md#324-两轮地址补查升级与验收)。第 7 天以后新款／深度重组不保证自动发现，需手动查询或合法付款链接重开；两轮不等于两次 API 请求，分页和核验另计。
- 验证结果：最终区块链／地址 API／法币查询／组合付款／网关退款拒付／待支付查询回归 **678 项、6802 断言通过**；部署顺序与失败停机回归 **8 项、74 断言通过**。使用显式 SQLite `:memory:` 和空 `DB_URL`；首次全量过滤运行触及 CLI 128 MiB 限制，后续仅为测试进程指定 512 MiB，未更改服务器配置。限定本次 34 个 PHP 文件的 Pint dirty、Shell 语法、文档本地链接与 `git diff --check` 通过，57 个无关 PHP 改动文件哈希保持不变。未执行业务库迁移、真实 Tatum 调用、线上部署或 Git 提交；MySQL DDL／并发与真实各测试链权限、索引延迟、Credits 需独立验收。


## 2026-11-17：OpenCart 3 / 4 支付插件与统一发布（当前工作区，未提交）

- 按用户要求新增 `sscpay-opencart3`、`sscpay-opencart4` v1.0.0，每代包内各注册 PayPal 与信用卡；保留 3.x 传统 MVC、4.x 命名空间及早期字符串 / 后期数组支付方式兼容。`plugins/opencart/shared/` 统一维护 HMAC 完整签名、无 BCMath 依赖的十进制计算、普通 / 组合付款状态、商城注册表适配、配置与物流。信息和地址先校验，通过后保存不可猜回跳 key 与固定商户号，再发出请求；请求超时重试沿用原号。
- 支付归约核对商户号、远端号、币种、原币金额、父子累计和版本，重复 / 乱序不重复完成；部分付款不确认已付款，过期部分付款保留金额且不再提供继续付款入口；退款 / 拒付保留历史付款事实，review 待人工处理并阻止自动发货。入站物流不改变付款状态；出站按真实已付款子单发送，重试跳过已成功子单。后台保存需 modify 权限、user_token 和 CSRF；密钥不回显，外部文本写历史前转义。
- 插件目录扩至 `plugins/`，四包均纳入协议 / 升版检查、CI、下载中心、既有 `plugins:sync` 与部署流程；新增 `archive_name` 并保持旧 WordPress 元数据兼容，4.x 下载和 Release 附件固定为 `sscpay.ocmod.zip`。本次商户 API 协议及 WordPress 源码未变，保留 WordPress 1.1.0。同步开发规范、架构、商城侧表说明、部署手册与 [D-64](decisions.md#d-64-opencart-两代独立安装包与共享协议客户端)。
- 验证：最终 OpenCart 协议 / 网关 / 打包后入口 / 服务端真实报文契约 **59 项、509 断言通过**；独立随机 MySQL 8.0.33 库专项 **1 项、20 断言通过**，覆盖建表可重复执行、事务回滚、nonce、店铺范围和四并发通知仅一次已付款历史，结束已删除并确认临时库不存在。关联 WordPress、发布、服务端组合付款与通知回归通过；既有部署脚本 **61 项、305 断言通过**。`plugins:check --base=HEAD`、发布预检、PHP 语法、限定变更文件 Pint dirty、工作流 YAML / Shell、文档新增链接与 `git diff --check` 通过；前端构建通过。
- 本机 OpenCart 3.0.3.8 的 Twig 运行时可编译三个共享模板并验证外部文本转义；旧 Twig 在 PHP 8.3 有自身弃用提示，没有修改该商城。完整商城安装、4.x 实际运行、升级、主题 / 第三方结账、库存 / 优惠券联动及真实收款尚需专用测试站验收。订阅 / 循环扣款和纯礼品券订单不支持；查询不执行真实退款。
- 两包已构建并发布到 **本机 local 私有插件存储**，校验大小与 SHA-256，供下载中心预览；未执行线上部署、OSS 写入、Git 提交 / tag / Release。线上同步代码后由既有 `deploy.sh` 自动发布；新版本通过对应平台安装 / 升级操作部署到商户商城，OpenCart 当前只检查新版本，不自动覆盖文件。

## 2026-11-17：部署选择站点可访问的 Node/npm 并隔离 npm 缓存

- 用户反馈部署日志使用 Node 18.19.1 且无法创建 `/var/www/.npm`；随后确认登录 root 的 Node 22.23.4 位于 `/root/.nvm`，而 `www-data` 找到的是 `/usr/bin/node` 18.x。22.23.4 本身满足要求，问题是执行账号下的工具路径与缓存权限。为 `deploy.sh` 增加站点工具目录选择：显式 `DEPLOY_NODE_BIN`、本站工具目录、`/opt/sscpay-node/bin`、原 PATH，成对选择 Node/npm 并打印真实路径；在维护模式前校验 Node 版本，错误时保留原访问/维护状态。
- `package.json` 与锁文件根节点声明 `^20.19.0 || >=22.12.0`，与已锁定的 Vite / Laravel Vite Plugin 一致；依赖版本、完整性及解析地址不变。npm 安装启用 `--engine-strict`。缓存改到 `storage/app/deploy-cache/npm`，覆盖大小写缓存环境变量，在维护模式前检查并准备；缓存内容文件可只读，索引与日志仍需可写。`--check` 不创建缓存或部署锁，旧 HOME 缓存不作修改。
- 部署说明补充一次性将既有 Node 22.23.4 与配套 npm 复制到 root 管理的共享目录的命令，后续部署自动选用，不依赖登录 shell 的 nvm 环境；同步架构与 D-61。脚本不安装系统软件、修改 root 家目录权限或自动解除前次失败留下的维护模式；整次部署成功后恢复访问。
- 验证：`DeploymentScriptTest` **61 项、305 断言通过**，包含 Node 版本边界与 22.23.4、缺失工具、站点工具优先于系统 Node 18、账号切换保留工具目录、Node/npm 同路选择、缓存重定向与旧缓存不变、缓存索引/日志权限、只读内容缓存及既有失败处理。测试使用临时真实文件系统和工具替身；另使用本机可用 Node 与真实 npm CLI 离线验证缓存配置解析。限定测试文件的 Pint dirty、Shell 语法、engines/锁文件一致性及 `git diff --check` 通过。
- 本次未访问线上服务器、复制线上 Node、执行真实依赖安装/迁移或发布插件。线上需由管理员按[部署说明](../doc/deployment.md#登录账号与部署账号使用不同的-node)首次准备可访问的运行时，再同步代码并执行 `--check` 和完整部署；商户 API 与商城插件协议未改动。

## 2026-11-17：部署账号自动识别与上线前权限预检

- 按用户要求移除 root 入口对固定 `www-data` 的依赖，按本站运行目录、项目目录/`.env`、PHP-FPM worker 的顺序收集非 root 属主。每级只接受唯一 UID，来源冲突、无候选及孤立 UID 均在切换前报错；`DEPLOY_USER` 保留为特殊环境覆盖，非 root 启动不能忽略显式账号不匹配。同步[部署说明](../doc/deployment.md#9-日常自动部署)、架构与 D-61，保留原有 Git、构建、迁移及插件发布流程。
- 以切换后的实际账号检查 `.env` 与自动加载文件可读、代码目录链/Git 公共目录可写、依赖嵌套目录可操作，以及缓存、日志、插件构建/本地发布和前端生成文件可写；已有锁、共享缓存软链接及缺失目录父级也纳入检查。具体路径报错发生在创建部署锁和维护模式前，预检不自动修改属主、模式或 ACL；只读 `.env`、Git 对象及运行目录中的 `.gitignore` 可保持原权限。
- 新增 `bash deploy.sh --check`，仅执行账号、命令存在性、权限及 Git 工作区/上游检查，不触发迁移、发布或维护模式。Git 状态检查关闭可选索引锁，读取错误直接阻止部署，避免把失败误当成干净工作区。账号识别优先使用本站目录证据，另站全局 PHP-FPM 进程不会覆盖已有项目归属证据。
- 验证：`DeploymentScriptTest` **39 项、199 断言通过**，包含账号来源与冲突、无证据/孤立 UID、实际不可写目录和只读缓存/锁、不可读 `.env`、共享缓存软链接、只读检查无部署动作及原有失败处理；身份/进程和部署命令使用替身，文件权限使用临时真实目录验证。限定部署测试文件的 Pint dirty 格式化、Shell 语法及 `git diff --check` 通过，BSD stat 回退在本机核对通过。
- 进行期间核心脚本及对应文档已进入仓库当前 HEAD，工作区继续补充软链接及只读控制文件回归与本条记录；本次未主动提交业务仓库或执行线上部署、真实迁移、Composer 安装及 OSS 写入。保留同时进行的退款/拒付等其他变更。实际站点账号与权限仍需在目标服务器执行 `--check` 核验。

## 2026-11-17：部分退款人工转拒付扣剩余本金及拒付费（当前工作区，未提交）

- 用户明确选择“剩余本金＋一次拒付费”：USD 100 已退 30、拒付费 15，本次再扣 85。订单详情新增“部分退款转拒付”，中英文弹窗列明已退本金、剩余本金、拒付费与本次合计，要求理由、拒付权限及 TOTP。`BalanceService::chargebackPrincipalAmount()` 复用实际退款单和本金台账核对并计算剩余 USD 本金，保留分次退款的换汇尾差，数据不一致时停止扣款。原退款与退款费记录保持不变。
- 网关自动拒付遇部分退款仍保留人工待办，人工确认后原子记剩余本金及拒付费。同步 `OrderAccountingService`、`OrderLifecycleService`、`Order` 与 `OrderAccountingTask` 对拒付结清凭证的识别：后续又收到退款通知时不再扣款，已由退款＋拒付扣清的本金不会因 `refunded_amount` 仍小于订单金额而错误阻塞出款。同步架构、数据说明与 [D-63](decisions.md#d-63-部分退款人工转拒付扣剩余本金及拒付费)，补充 D-62 的部分退款入口。
- 验证：SQLite 内存库关联回归 **184 项、1,432 断言通过**，覆盖本金、手续费、分次退款换汇尾差、凭证不一致拦截、中英文确认弹窗与必填理由、TOTP、权限、结算前后资金分类、统计、可靠待办及后续退款通知；独立随机 MySQL 库专项 **26 项、575 断言通过**，包含全额/部分退款同单四并发转换、零费用防重及追加退款与转换并发，结束后已删除并确认测试库不存在。本批 PHP 文件 Pint dirty 格式化、`plugins:check`、文档链接与 `git diff --check` 通过。
- 本次不新增表结构、商户 API 协议或部署步骤，未批量转换历史订单，未操作真实网关或执行部署；保留同期部署脚本及测试的其他工作区修改。

## 2026-11-17：全额退款转拒付仅补扣手续费（当前工作区，未提交）

- 针对拒付拦截先收到退款通知、全额退款后无法补扣拒付费的问题，扩展 `BalanceService::chargeback()`：锁内重读退款事实与拒付费快照，已全额退款只扣一次拒付费，保留原退款、本金及退款费记录；部分退款和仅标记退款但未完成扣款的订单继续拦截。零本金拒付凭证与扣费同事务提交，手续费为 0 也保留防重凭证，兼容可靠记账待办、主状态及待入账筛选。
- 订单详情复用原拒付动作，已全额退款时显示“退款转拒付（补扣手续费）”；中英文弹窗明确本次只收拒付费，显示金额与服务端均使用订单快照，沿用商户范围、拒付权限复查和 TOTP。普通退款通知不自动转拒付，网关后续确认拒付时复用同一扣费路径；后续查询或退款通知不抹掉拒付事实。同步架构、数据口径与 [D-62](decisions.md#d-62-全额退款后转拒付仅补扣拒付费)。
- 验证：SQLite 内存库相关 PHPUnit **159 项、1,211 断言通过**，覆盖网关退款与拒付、重复事件、零费用/订单快照、旧实例、权限与 TOTP、结算分类、统计、查询保护、可靠待办及既有 API 状态兼容；独立随机 MySQL 测试库专项 **23 项、488 断言通过**，含同单四并发转换及零费用防重，结束后已删除并确认临时库不存在。限定本批 PHP 文件的 Pint dirty 格式化、`plugins:check`、文档链接及 `git diff --check` 通过。
- 本次无表结构或商户 API 协议变更，不需要新部署步骤或插件升级；没有批量转换历史订单、真实网关操作或部署。保留本任务前及进行期间出现的部署脚本、部署测试与对应文档修改。

## 2026-11-17：部署脚本 root 入口切换站点账号（当前工作区，未提交）

- 用户反馈非交互 Composer 提示因 root 禁用插件。此前 `deploy.sh` 只在说明中要求以站点账号执行，未处理 root 直接启动；现统一在创建锁和进入维护模式前校验并切换到 `DEPLOY_USER`（默认 `www-data`），使用 `runuser` 或 `sudo -n -H` 重新执行全部步骤，保留参数、PATH 和所选 PHP/Composer。未知账号、UID 为 0 或缺少切换工具时提前停止。
- 更新部署帮助、[运行说明](../doc/deployment.md#9-日常自动部署)与 D-61 的执行身份说明。目标账号沿用项目运行身份约定，须具备代码访问、拉取与目录写权限；既有 root 产物的属主问题按部署文档处理。
- 验证：`DeploymentScriptTest` **16 项、101 断言通过**，包含默认/自定义站点账号、runuser/sudo 路径、拒绝 root 或不存在的账号、切换工具缺失及既有部署失败行为。测试使用身份和切换命令替身，Git 工作区检查使用临时真实仓库；未切换本机真实系统账号或执行线上 Composer、迁移及插件发布。Pint dirty 格式化、`bash -n deploy.sh` 与 `git diff --check` 通过。

## 2026-11-17：统一自动部署并同步插件安装包（当前工作区，未提交）

- 用户反馈上线后下载页显示“安装包尚未发布”：页面依赖当前磁盘中的 `stable.json`，仅部署源码不会同步 Git 忽略的本地发布文件。新增根目录 `deploy.sh`，在维护模式下统一执行快速前进拉取、生产依赖、前端构建、Filament 资源、插件预检、增量迁移、缓存、插件发布和队列重启，成功后恢复访问。保护未提交代码、串行化本机部署，失败返回非零并保留维护状态；既有环境和密钥不自动初始化。
- 新增 `plugins:sync` / `--dry-run`，通过 `PluginReleaseService::sync()` 发现并预检全部已接入插件，版本冲突或降级在上传前阻止发布；相同版本保留原发布时间，允许补齐缺失 ZIP 和稳定索引。插件继续逐个切换稳定入口，不提供跨插件存储事务；实际上传故障仍由发布阶段报错。当前 API 协议、两插件源码和 `1.1.0` 版本未改动。
- 修正部署文档缓存顺序：安装版本的 `filament:upgrade` 会清除配置、路由、视图缓存，最终缓存统一放在其后。更新架构、D-61 决策、部署说明、`AGENTS.md` 后续上线步骤接入要求，以及插件 CI 的部署/同步回归；本机部署锁加入框架目录忽略项，测试使用临时 Git 仓库确认干净工作区不会被锁文件误阻止。
- 验证：发行、同步及隔离部署流程共 **27 项、253 断言通过**，覆盖重复发布、补齐文件、预检不写存储、批量冲突、降级、协议遗漏、构建/预检/迁移/上传/队列失败停止及未提交代码保护。限定变更的 Pint dirty 格式化、Shell 语法、工作流 YAML 解析、文档相对链接、`git diff --check` 通过；实际 `plugins:check --base=HEAD` 与两个插件 `plugins:sync --dry-run` 通过。
- 未执行线上部署、真实数据库迁移或 OSS 写入；部署流程测试使用替身隔离 Git 拉取、Composer、npm、Artisan 和锁命令，仅 Git 工作区检查使用临时真实仓库。脚本需随代码提交并同步到服务器，以站点账号执行；多实例需统一调度并对齐共享插件存储，GitHub/旧仓库 Release 仍由 tag 工作流处理。保留本任务前已有的三份规范文档修改。

## 2026-11-17：明确插件开发规范与 API 同步交付约定（当前工作区，未提交）

- 按用户关于插件开发规范及接口更新同步维护的要求，扩充[现有插件操作手册](../doc/deployment.md#插件开发与-api-同步规范)，明确源码职责、运行环境、升级兼容、签名与金额、支付与物流、回归测试和版本规则，并将影响评估、同步适配、测试、版本与指纹、构建、发布记录纳入同一任务。
- `AGENTS.md` 的商城插件入口要求在 API 修改前阅读该规范，明确错误码也需评估、不能只改指纹代替适配；后续平台须接入目录发现、协议检查、契约测试及发布流程。说明当前 CI 的登记文件范围与能力边界，不将检查通过或下载页平台占位等同于业务适配完成。
- 本次仅修改规范与交接文档，核对相关路径、类、测试及命令存在性，并执行 `git diff --check`；未运行业务测试、构建安装包或发布版本，既有协议与插件版本保持不变。

## 2026-11-17：商城支付插件集中管理、v2 适配与独立发布（当前工作区，未提交）

- 将独立仓库的 WordPress PayPal / 信用卡插件复制到 `plugins/wordpress/`，记录原提交，准备版本 `1.1.0`；原仓库未修改。保留 slug、主文件、支付方式 ID、配置和订单 meta，原 GitHub 更新器改为 SSCPay 按插件元数据更新，下载前验证 ZIP 大小和 SHA-256。新流程使用独立 `plugins/{slug}/v{version}` tag，支持 OSS 版本包、GitHub Release 附件和可选旧仓库兼容镜像。
- 适配当前 API 2.0：完整通知体验签，V1 / V2 普通单兼容，组合父单保存累计进度、事件去重和版本保护；金额使用字符串整数分核对，只有父单付清才执行 WooCommerce 支付完成。通过 MySQL 连接级锁串行化插件订单更新；同单重试复用商户原号和父单收银台。网关提供 `sync_shipping()` 给商城物流集成，付清后按真实子单上传，不向父单上传。共享 `sscpay_shipment` WooCommerce API 入口按实际网关凭据接收普通单与组合单物流回传，按父商户号＋运单号去重，仅写配送记录和备注；原 `notify_processed` 钩子仍只在 paid 通知触发，进度使用新钩子。
- `PluginCatalog`、`PluginProtocol`、`PluginReleaseService` 和三个 `plugins:*` 命令负责目录、协议检查、构建与发布。主页新增 `/plugins`；更新接口 `/plugins/updates/v1/{slug}`、固定版本下载公开只读，实际文件保持磁盘私有。发布只在文件成功上传后切换稳定入口，同一版本不同文件或协议拒绝覆盖。`AGENTS.md` 和 CI 增加 API 协议变更时同步适配并递增两个插件版本的要求，Pint 排除保持 PHP 7.4 语法的插件源码。
- 验证：新增与关联 PHPUnit **78 项、698 断言通过**（新增发行测试无需数据库，服务端契约和既有组合付款测试使用 SQLite 内存库）。包含实际服务端建单、通知、查询、发货与物流回传报文交给两个插件处理的契约测试，以及临时 Git 仓库验证“双插件必须递增版本”。36 个插件 PHP 文件语法检查、限定本批文件的 Pint dirty 格式化、工作流 YAML 解析与 shell 语法、`git diff --check` 通过。系统 Node 缺少 ICU，使用已安装 Cursor Node 完成 Vite 构建，未改依赖。浏览器确认两个 `1.1.0` 下载入口和安装说明均显示；安装包已发布到本机 `local` 磁盘供预览。
- 未创建或推送 tag，未执行 GitHub Actions、OSS 或原仓库 Release 发布，未在真实 WordPress / WooCommerce 中安装升级，也未实跑 WordPress MySQL 锁和 PHP 7.4 解释器；CI 已配置 PHP 7.4 语法任务。生产需按[部署说明](../doc/deployment.md#电商插件发布与更新)设置插件 OSS 凭证、对齐运行时 bucket/prefix、先部署更新服务，再通过原仓库分发过渡包。保留用户既有工作区修改，不触发真实支付、邮件或业务库迁移。

## 2026-11-17：合并后全量回归与失败修复（当前工作区，未提交）

- 按用户确认恢复 `PaymentMethodResource` 的手续费、保证金和结算共 8 个财务可选列，全部默认隐藏。继续复用商户财务上下文、授权范围和一次预加载；切换商户不会自动展开结算列，未选商户时结算项显示缺省值。`OrderResource` 恢复法币净入账排序，链上订单统一放在末尾，保留链上币种和账本金额展示。新增默认隐藏／展开回归，并扩充混合支付类型的排序回归。
- 核对执行代码和提交历史后更新 `OrderFulfillmentSummaryTest`、`PurchaseOrderDetailsTest` 和 `LogisticsAnomalyTrackingTest`：物流链接以承运商为文字，采购详情使用拆分后的模板，通知摘要包含用于路由的渠道 ID；继续检查安全链接、物流状态、完整采购商品快照和异常通知去重。同步修正架构文档的采购详情模板路径。此前重点检查的 `PaymentService`、`SystemConfigResource` 仅清理导入，相关功能由本次全量回归覆盖。
- 修复管理员 Telegram 迁移 `down()` 中外键与唯一索引删除顺序；存在管理员配置（含软删除）或绑定请求时，在任何 DDL 前拒绝回滚，避免部分改表和归属丢失。升级 `up()` 不变，无新增业务库迁移。新增 `TelegramAdminOwnershipMigrationTest`；`CombinedPaymentMySqlTest` 改为按明确路径回滚组合付款迁移，避免“最后四条迁移”随合并变化而回滚无关功能。同步数据文档的回滚约束。
- 验证：PHPUnit 全量 **2,199 项，2,194 通过、5 跳过、零失败、零错误，19,441 断言**；5 项为 MySQL 专用测试，已另行通过。独立随机 MySQL 库专项 **26 项、489 断言全部通过**，覆盖账务并发、金融迁移、组合付款容量与定向回滚、Telegram 商户数据保留与管理员数据保护；临时库结束后均删除并确认不存在。JavaScript 全量 **40 项通过**。12 个本批 PHP 文件语法检查、限定本批文件的 Pint dirty 格式化、文档链接和 `git diff --check` 通过。
- 测试显式使用 `APP_ENV=testing`、SQLite `:memory:`、空 `DB_URL` 和不存在的专用配置缓存路径。机器 PHP 默认 128 MB 不足以执行整套测试，使用 `php -d memory_limit=1G vendor/bin/phpunit` 完成（实际峰值约 204 MB）；系统 Node 缺少 ICU 库，使用已安装的 Codex Node 运行时执行前端测试，未修改依赖。没有执行业务库迁移、真实支付／通知或部署；本批未改前端资源，未重复构建。

## 2026-11-17：Telegram 正文与订单信息合并为完整消息（当前工作区，未提交）

- 按用户要求将正文、订单信息合并到一个编辑框，默认完整内容直接回填；删除或重排字段后，发送不再隐式追加订单摘要。预览、真实发送共用 `TelegramMessageTemplate`，保留 HTML 转义、变量限长和完整消息限制。
- 未发货和物流回传失败在同一模板中以 `[orders]…[/orders]` 标明逐笔重复区；应用、运单号和失败原因也可编辑。订单使用 `:order.*` 变量，保持原币金额与事件金额区分。分条保留每笔订单及对应提醒 ID，物流回传每条仍最多 5 笔。
- 配置继续使用原 JSON，无迁移；旧 `template` 与 `order_template` 读取时自动合成，首次保存改用 `message_template`，其他通知配置不变。同步[架构](architecture.md)、[数据说明](database.md)、[D-59](decisions.md#d-59-telegram-完整消息统一编辑)，修正合并后仍指向旧 D-46 的 Telegram 统一管理引用为 D-58。
- 验证：16 个相关测试文件 **241 项、1,366 断言通过**，显式使用 SQLite 内存库，外部接口均模拟。覆盖旧模板兼容、编辑预览与请求正文一致、订单与物流汇总分条、特殊字符与长消息、收件人隔离、通知开关及重试；Pint 与 `git diff --check` 通过。已在本地后台确认单框完整内容及示例预览，没有保存实际通知配置或发送真实 Telegram 消息。本批无前端资源、数据库结构或资金逻辑变更，未执行部署。

## 2026-11-16：按系统配置方式整理 BTC 测试流程（文档）

- 扩充[部署说明 3.2](../doc/deployment.md#32-区块链系统配置与升级)：列全 BTC 首轮系统配置、支付方式模板字段、费用和支付组填写、Tatum 能力与创世标识核对、本地公钥分支／索引校验、调度命令、足额付款及异常款验收。核对当前源码和 Tatum 官方资料，明确默认模板须从主网切到 `bitcoin-testnet`、不直接切成 Testnet4、改策略后使用新订单、矿工费另付及真实回调与历史补查分别验收。
- 本批仅更新文档，检查相对链接、配置键、命令签名、JSON 示例及 `git diff --check`。没有修改后台实际值、执行迁移／Seeder、调用带凭证 Tatum API 或发送链上交易；代码回归结果见同日区块链配置条目，本文操作流程仍需真实测试环境执行。

## 2026-11-16：支付方式创建与编辑统一点选授权（当前工作区，未提交）

- [支付方式表单](../app/Filament/Resources/PaymentMethodResource.php)共用[商户授权双栏](../resources/views/filament/resources/payment-method-resource/merchant-authorization.blade.php)，移除中间一层面板，双栏固定同一行。创建页替换旧下拉多选，点选仅暂存，创建提交时生效；编辑页继续点击即时保存，主表单不覆盖授权结果。
- [创建页](../app/Filament/Resources/PaymentMethodResource/Pages/CreatePaymentMethod.php)在原创建事务内复用[授权服务](../app/Services/PaymentMethodMerchantAssignmentService.php)保存分配，沿用管理员范围及财务默认值初始化；切换所属商户清空暂存选择，提交时重新检查商户可用性。补充中英文创建说明及新建页的暂存、撤销、权限、归属变化回归。
- 验证：支付方式管理员边界、商户默认配置、归属、展示名称与链上支付方式相关 **77 项测试、411 断言通过**（SQLite 内存库）；Pint、PHP 语法与 `git diff --check` 通过。系统 Node 缺少 ICU 动态库，改用已安装 Cursor Node 执行 Vite 构建成功，未修改依赖。浏览器预览被后台登录页阻挡，尚未实测 Mac 全屏画面；未修改实际商户授权。

## 2026-11-16：区块链配置迁入系统配置并加密密钥（当前工作区，未提交）

- 按用户确认保留 `.env` 的 `APP_URL`，将 29 个区块链运行参数迁入 `system_configs`，覆盖五个开关、Tatum 主／测试网 API Key 与 HMAC、回调 origin、确认数、创世块哈希、测试代币合约、链头时效及地址／行情超时。原七项报价／订阅设置继续保留；商户公钥和网络／资产 JSON 仍属于支付方式模板。
- 新增 `CryptoRuntimeSettings` 统一读取及 `CryptoRuntimeSettingsService` 保存校验；服务、回调、命令不再读取 `services.tatum` 或旧环境变量。密钥使用独立 `secret_value` encrypted TEXT 列，普通值列置空、模型隐藏、后台不回显，输入留空保留、明确勾选才清除。缓存只存密文，保存和事务提交后失效，事务内不缓存未提交值；后台保存重新核对启用的超级管理员身份。
- 凭证编辑与监控创建使用配置行锁；相关非冷订阅存在时拒绝替换／清除凭证，安全退订后新代次同步新 HMAC。API Key／HMAC 未填齐时不创建新监控，避免缺配置的记录阻塞修复。确认策略及已注册回调地址保留快照；单独关闭新下单开关后，旧付款页、补查、核验和自动入账继续运行。
- 新增 `2026_11_16_163325_add_secret_value_to_system_configs_table` 与 `2026_11_16_163325_move_crypto_runtime_settings_to_system_configs`；首次升级导入旧有效配置缓存／环境，优先保留数据库已存在值，旧普通列中的密钥只加密迁移、不恢复明文。新安装开关关闭、凭证和确认策略留空。数据回滚保留配置，存在密文时列迁移拒绝删除。Seeder 只补默认项，不重复导入旧环境。
- 验证：最终 SQLite 全量 **2,085 项，2,075 通过、5 跳过、5 失败、零错误，18,761 断言**；其中 Crypto／Tatum／SystemConfig **574 项、6,313 断言全部通过**。五项失败为 `OrderFulfillmentSummaryTest` 两项物流文案、`OrderListFiltersTest` 一项净额排序、`PurchaseOrderDetailsTest` 两项旧详情断言；在 HEAD `24b1f8b` 的独立归档中复现相同五项失败（39 项、296 断言），没有放宽这些无关断言。五项跳过是原有 MySQL 并发专用测试。
- MySQL 8.0.33 独立随机临时库专项 **143 项、417 断言全部通过**，覆盖迁移初始化／重复导入／定向回滚、加密与缓存、后台编辑权限、凭证更换与订阅、链读取及基础账务；实际连接及配置缓存隔离已核对，结束后删除临时库并确认不存在。Pint、文档相对链接与 `git diff --check` 通过；本批无前端资源变更。
- 同步[架构](architecture.md)、[数据说明](database.md)、[D-55](decisions.md#d-55-区块链运行配置集中管理与密钥加密)、[开发方案](blockchain-payment-plan.md)及[部署／BTC 配置步骤](../doc/deployment.md#32-区块链系统配置与升级)。保留用户同时进行的支付模板页面及其测试修改。未执行业务库迁移、真实 Tatum 请求、真实链交易或部署；本次 MySQL 专项不代表跨进程资金并发或真实链验收完成。

## 2026-11-16：合并支付组组合付款、订单协议快照与 Telegram 绑定（当前工作区，未提交）

- 处理 `0e1ed44` 与 `dev`／`d3b8978` 的六个冲突文件。当前下单服务和 API 手册曾退回共同基线；按双方增量恢复链上准备、原始汇率、币种账本隔离、指定渠道授权与域名校验，同时接入支付组组合开关、整单上限锁内校验和订单通知协议快照。组合子单继续仅使用法币渠道。
- 同时保留 Tatum 与 Telegram 两个独立回调入口，沿用各自验签和限流。保留合入的组合付款英文页、分段进度、父级商户号物流回传、双版 API 文档及平台机器人绑定实现。
- 共存测试覆盖支付组开启／关闭时独立链上订单的原始汇率与 V1／V2 快照，切换组开关后的幂等重提、历史补查入账和通知版本保持。更新原测试中已删除的应用配置字段，保留单次入账、无组合父单及法币余额不变的断言。
- 保留双方文档记录，将新增决策顺延为 D-48～D-54 并修正引用，避免与既有区块链决策编号冲突；497 个相对文件链接及决策锚点检查通过。
- 验证：首轮下单／补查／组合付款及两类回调 102 项、1,689 断言通过；扩大相关回归后共 1,028 项，**1,027 通过、1 项 MySQL 专用测试跳过、零失败，10,289 断言**。覆盖全部 Crypto／Tatum／CombinedPayment，以及 API 文档、Telegram、服务配置、商户物流回传、公开收款链接、支付组、下单重试、通知重试、支付风控和退款拒付。显式使用 SQLite 内存库、隔离配置缓存路径和模拟外部接口；未运行全量测试或 MySQL 专用并发测试。
- 组合页 JavaScript 10 项测试、生产资源构建、Pint、付款页及回调路由检查、`git diff --check` 均通过；构建使用已安装的 Codex Node 运行时，未修改依赖。未执行业务库迁移、Seeder、真实 Tatum／Telegram／网关请求或部署。

## 2026-11-16：通知附加订单信息纳入内容编辑（当前工作区，未提交）

- 修复通知编辑页只显示正文、订单信息只能在预览里看到的问题。「消息内容」现在直接填入可编辑的默认订单信息，允许逐项调整系统订单号、商户订单号、三方交易号、支付方式名称、付款时间及原币金额的文案、字段和顺序，附带订单变量选择器。没有单笔订单信息的商品同步与导入完成通知不显示此编辑区。
- 复用 `telegram.notification_settings`，按通知新增 `order_template`；留空或未配置时沿用原默认模板，恢复默认同时重置此项。消息路由接收原始订单摘要数据，统一按保存模板渲染；未发货、商户物流回传失败汇总也对每笔订单使用相应模板。保留原币金额、系统时区、商户隔离、批次查询与分条行为，模板和数据均转义、限长，无新迁移或发送记录。
- 影响 `TelegramNotificationRoutes`、配置/模板/路由服务、`OrderTelegramSummary`、各订单通知入口、汇总命令与服务、中英文文案和相关回归；同步 [架构](architecture.md)、[配置数据说明](database.md)、[D-58](decisions.md#d-58-telegram-按业务归属统一管理)。
- 验证：SQLite 内存库下分两批执行 14 个相关测试文件，共 187 项、1,234 断言通过，覆盖编辑/预览/保存、恢复默认、历史配置、变量校验与转义、实际通知及批次分条。Pint 与 `git diff --check` 通过。在本地已登录后台确认六行默认订单信息可直接编辑，并显示对应完整预览；未保存业务配置或发送真实消息。本次未改前端资源，无需重新构建；未运行全量测试。

## 2026-11-16：Telegram 通知按业务归属统一管理（当前工作区，未提交）

- 原「通知接收人」升级为「Telegram 通知管理」，分为商户通知 13 项、支付通道通知 7 项，支持搜索、启用筛选、逐项编辑开关/正文/适用发送参数、白名单变量和示例预览、恢复默认及实际接收对象查询。页面与提交仅向启用的超级管理员开放，已打开页面也会重新检查权限；预览不暴露机器人凭证或 Chat ID。
- 订单、资金、物流、支付组无可用通道发送给事件所属商户。通道禁用、链接创建失败、源网站订单创建/付款成功、商品同步完成/失败统一按当前通道归属发送：商户专属通道给所属商户，系统级通道给所属管理员。系统通道无归属时跳过，不再广播其他管理员或已分配商户。源网站两项遵循同一规则，不通过商户反查管理员。
- 新增 `TelegramNotificationSettings` 和 `TelegramMessageTemplate`，配置复用 `system_configs.telegram.notification_settings`，首次保存才创建，无新增迁移。每次只合并当前项，保留其他通知的设置；旧配置仅继承 `none` 停发状态。统一正文变量转义和限长，保留订单摘要、批次明细及既有重试语义，不新增发送记录表或页面。源网站付款重复次数、两类冷却时间、争议提前小时数、未发货天数与每日发送时间改为读取配置；不修改下单、资金和物流判定规则。
- 影响通知页面/Blade、枚举、路由与模板服务、事件监听器、商品同步任务、支付/争议/物流服务、提醒命令和调度、中英文文案及对应测试。同步 [架构](architecture.md)、[配置数据说明](database.md) 和 [D-58](decisions.md#d-58-telegram-按业务归属统一管理)，D-44 的通知回退和 D-45 的任意接收人选择已标记替代。
- 验证：显式 `APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL='' CACHE_STORE=array QUEUE_CONNECTION=sync` 下，17 个相关测试文件共 237 项通过。首次运行剩一项仍断言系统通道失败通知下单商户，按新规则补齐管理员归属并更新断言后，该文件 22 项全部通过，其余 236 项此前已通过。`vendor/bin/pint --dirty --format agent`、生产资源构建及 `git diff --check` 通过。默认 Homebrew Node 缺 ICU，ChatGPT Node 受原生模块签名限制，改用现有 Cursor Node 24.22.1 构建成功，未改依赖或系统设置。
- 已在登录后台核对两类数量、编辑抽屉、中文变量替换和实际通道接收人/绑定状态；示例编辑已取消，未保存业务配置或发送真实消息。未运行全量测试，未操作业务库迁移。部署代码后需刷新常驻队列进程以载入新的通知逻辑。

## 2026-11-16：Telegram 通知接收人可配置（当前工作区，未提交）

- 超级管理员在平台管理的「通知接收人」按模板勾选接收人：事件所属商户、通道归属、使用该通道的商户、全部已启用超级管理员，或不发送。全平台一套规则。没保存过的模板保持原来的接收人。付款链接邮件和测试消息不在这个页面。
- 订单内容会发给每个被勾选的对象。没有可用机器人或选择不发送时跳过，不改变原来的订单、资金和物流结果。物流回传没有可用接收人仍标 `unavailable`；选择不发送则结束这批提醒。
- 配置存在 `system_configs.telegram.notification_routes`。通用系统配置列表不编辑这条 JSON。见 [D-45](decisions.md#d-45-telegram-通知接收人可配置)。
- 验证：通知接收人、管理员绑定、建单失败停用、支付链接失败、争议、无可用通道、支付路由、物流异常、指定渠道、超期未发货、商户物流回传和订单摘要相关回归 170 项、1006 断言通过。Pint 与 `git diff --check` 通过。未跑全量测试，未调用真实 Telegram，也未对本地业务库执行这条配置迁移。系统配置 JSON 列表编辑里「数值列表」这一项在撤掉本次页面和迁移后仍会把 `[30,300]` 存成 `[30,300,60,600]`，不是这次改动引入的。

## 2026-11-16：管理员 Telegram 与支付通道通知归属（当前工作区，未提交）

- 超级管理员和商户级管理员在账号设置页给自己保存 Telegram，可以平台快速绑定，也可以填写自建 Bot Token 和 Chat ID。不能替别人绑定，也不放在管理员编辑页。普通商户用户仍用服务配置。这块配置不随姓名和密码保存。
- 支付通道自动禁用通知改为按归属发送：商户通道发给该商户，系统通道发给归属管理员；没有归属管理员时发给所有启用的超级管理员。不再广播给所有使用该系统通道的商户。订单、物流和支付组无通道通知仍发给商户。
- 影响 Telegram 表结构、绑定回调、通道通知、管理员编辑页、中英文文案和回归。见 [D-44](decisions.md#d-44-管理员-telegram-与支付通道通知归属)。
- 验证：管理员绑定、自建机器人、通道通知、原商户绑定、订单 Telegram 和建单失败相关测试通过。未跑全量测试，未调用真实 Telegram。本地库 `order_system` 已执行这 3 个 Telegram 迁移。

## 2026-11-16：账号设置页（当前工作区，未提交）

- 平台后台和商户后台的个人资料改为面板内的「账号设置」页，分成个人信息、密码、两步验证。登录账号仍只读；改密码才要求当前密码；两步验证继续用现有的验证器应用和恢复码，不新增强制绑定。
- 入口在顶栏头像左侧，文案为「账号设置」，不进侧边栏。头像菜单里的资料项保留，文案同样是「账号设置」，并指向同一页。观察者面板不包含此页。资金操作未绑定验证器时的提示改为指向这个入口。
- 影响 `EditProfile`、共享面板配置、顶栏 Blade、中英文文案和回归测试。未改登录策略、用户表或两步验证存储。
- 验证：`AccountSettingsPageTest` 6 项、27 断言通过；Pint 已格式化改动的 PHP。未跑全量测试，未在浏览器里打开已登录后台。

## 2026-11-16：Telegram 平台机器人快速绑定（当前工作区，未提交）

- 服务配置页增加个人聊天与群聊的快速绑定入口：生成一次性链接，前往 Telegram 点 Start 或选择群组，后台自动显示接收对象；商户无需创建机器人或查询 Chat ID。每商户仍选择一个接收目标，新绑定成功才替换旧配置并开启通知；保留自建机器人模式、测试发送及通知开关，新增确认后解除绑定。状态刷新和 Telegram 保存不覆盖物流/时区的未提交修改。
- 新增 `TelegramBindingService`、回调控制器、平台 API 客户端和 `telegram:register-webhook` 命令。平台凭证只保留在部署配置；链接 10 分钟有效，数据库只存摘要，重新生成/保存设置/解绑会撤销旧链接。回调先验证 Secret Header，在商户行锁内复查发起账号及商户启用、权限和归属，目标与令牌消费同事务；群聊检查群主/管理员，查询失败返回 503 允许重试，重复回调不改绑。
- `telegram_bots` 新增平台模式和聊天展示字段，保留原生成列唯一约束、自建密钥加密及软删除行为；新增每商户一条当前请求的 `telegram_binding_requests`，不改写历史配置。通知发送仍共用 `TelegramNotificationService`，仅显式快速绑定使用平台 Token，自建模式不回退；HTTP 异常日志不再输出可能带 Token 的原始异常消息。
- 影响配置页/Blade、中英文文案、模型/迁移、通知与绑定服务、API 路由、环境变量示例和回归测试；同步 [架构](architecture.md)、[数据说明](database.md)、[D-54](decisions.md#d-54-telegram-平台机器人快速绑定) 及 [平台配置步骤](../doc/deployment.md#31-telegram-快速绑定)。
- 验证：显式 SQLite `:memory:`、空 `DB_URL` 和不存在的专用配置缓存路径下，Telegram、服务配置、物流提醒及商户物流回传相关回归共 187 项、1,169 断言通过。Pint、路由/命令发现和 `git diff --check` 通过；默认 Node 因缺少 ICU 库无法启动，改用现有 Codex 运行时 Node 构建成功，未修改依赖。
- 尚未执行真实数据库迁移或 Telegram 注册/消息发送，未运行全量测试；MySQL 迁移和真实个人/群聊绑定需在部署环境验证。平台上线需配置一次机器人 Token、用户名及 Secret，执行新增迁移、注册公网 HTTPS 回调并刷新缓存/队列进程；商户之后仅操作绑定链接。

## 2026-11-16：组合付款页隐藏商户信息并展示分段付款进度（当前工作区，未提交）

- 组合付款页加入已确认的英文分次支付说明，移除页面标题和页头的商户名称；订单参考改为系统订单号，付款历史仅显示付款序号，`Current payment` 不再展示支付方式。页面继续固定英文，中文语言文件同步维护对应文案。
- 进度条按原币金额占比分为绿色已确认到账、浅黑色本笔待付、灰色后续待付，顶部仅保留带币种的 `Total Due` 总额；三段金额通过进度条上方的 `Paid` / `Current` / `Remaining` 提示展示，不重复币种，不展示下方金额卡片。提示指向对应色段，窄屏或相邻提示过近时自动错行，零金额色段不显示提示。当前真实子单优先于报价，`Remaining` 为总额减去已付和本笔；不预建或推算未来子单。金额展示按整数分计算，百分比未付清时不会四舍五入到 100%。报价失效撤下本笔指示，已关闭订单保留未决金额但隐藏付款操作；全部付清显示全绿进度及完成提示。
- 影响 [付款模板](../resources/views/payment/combined.blade.php)、[前端状态渲染](../resources/js/combined-payment.js)、中英文 `combined.php` 和现有组合付款测试。未改下单、路由、资金记账、接口协议或数据库结构。
- 验证：收银台 PHP 回归 6 项、51 断言通过；前端状态回归 10 项通过；生产资源构建、Pint、`git diff --check` 通过。使用现有 Node 24.22.1 完成构建，未修改依赖。示例数据预览核对 1024px 桌面及 390px 手机布局、金额提示定位及错行、付清状态，无提示重叠或横向溢出；PHP 使用 SQLite 内存库，未发起真实支付或修改业务数据。未运行全量测试。

## 2026-11-14：API 文档拆分 1.0 / 2.0 并默认展示最新版本（当前工作区，未提交）

- 按用户要求，`/docs/api` 及原语言路径默认展示 2.0，右上角语言切换右侧增加版本菜单，使用 `?version=1.0|2.0` 定位。语言切换保留版本，版本切换保留语言，两者都保留当前章节；规范链接和 alternate 链接带版本，非法版本返回 404，不修改后台会话语言或支付设置。
- 中英文各拆出独立 `api_docs_v1.php` / `api_docs_v2.php`，原 `api_docs.php` 只保留共享签名、错误基础说明和参考附录。1.0 去除组合付款正文、父子单字段、进度通知示例及错误码；2.0 普通单示例也采用完整 V2 通知，保留组合付款权限、金额、物流和累计进度说明。两版仍使用当前通用 API 地址，公共配置附录按版本分别渲染，无表结构变更。
- 影响文档 Controller、Blade 页面、语言文件及文档回归；更新架构和 [D-53](decisions.md#d-53-api-文档按协议版本独立展示)。两种语言 × 两种版本的导航、JSON 示例、通知格式隔离、参考配置与非法输入测试共 55 项、1,000 断言通过；Pint、文档链接和 `git diff --check` 通过。
- 构建：本机默认 Node 缺少 ICU 库，内置运行时受原生模块签名限制；在临时目录使用通过 Node 官方 SHA-256 核验的 Node 22.14.0，运行 `npm run build` 成功，未更改项目依赖或系统运行时。浏览器工具连接超时后改用系统 Chrome 独立临时会话，实际验证默认 2.0、切换 1.0/2.0 与中英文、章节保留、Escape 关闭、按钮相对位置，以及 390px 布局无横向溢出；桌面及手机截图核对通过。测试未发送真实支付、通知或物流请求。

## 2026-11-14：组合付款仅允许超级管理员或商户直属管理员开启（当前工作区，未提交）

- 按用户要求收紧启用权限：只有启用的超级管理员，或具有支付组管理权限的商户当前直属管理员可以开启；普通商户即使拥有支付组管理权限，也不能创建已开启组合付款的组或将已有组从关闭改为开启。权限判断集中到 `PaymentGroupMethodService::canEnableCombinedPayments()`，创建及编辑保存入口在商户行锁内检查当前归属。
- 表单对无权限的启用入口禁用并显示中英文说明，后端拒绝伪造的开启提交。普通商户保留保存已启用状态及关闭的能力，关闭后立即禁用开关；旧页面也不能恢复已被关闭的设置。商户转交后，原直属管理员已打开页面的提交被拒绝。
- 影响支付组 Resource、编辑页、创建服务和权限测试；同步中英文 API 页面、接口手册、架构与 [D-52](decisions.md#d-52-组合付款仅允许超管或直属管理员开启)。无新增字段、迁移或权限项，未改变组合订单续付和通知版本规则。
- 验证：组合后台、支付组管理/负载、组合下单及中英文 API 文档共 144 项测试、1,221 断言通过。覆盖角色/状态/商户归属、创建和编辑伪造、服务直接调用、旧表单恢复以及商户正常维护。Pint、文档新增链接和 `git diff --check` 通过；测试使用 SQLite 内存库，未修改业务数据库或调用真实外部接口。

## 2026-11-14：通知协议由支付组自动确定并保存到订单（当前工作区，未提交）

- 按用户要求移除应用的 V1/V2 选项及 `applications.webhook_version`。支付组开启组合付款时，新普通单与组合单统一使用 V2；关闭时新普通单使用 V1。统一下单服务保存 `orders.webhook_version`，组合子单继承父单的 V2，后续切换开关不会改变已有订单首次通知、幂等重提或通知重试的格式。
- 通知服务读取订单版本，重试仍使用原业务快照与重新生成的签名。新增测试覆盖两个开关方向、先建单后切换、幂等复用、失败重试完整请求验签，以及关闭组开关后组合子单继续使用 V2。应用后台回归确认字段和配置入口均已移除。
- 新增 [结构迁移](../database/migrations/2026_11_14_172734_move_webhook_version_from_applications_to_orders.php)，仅增加订单版本列、删除应用版本列；按测试阶段要求不回填旧配置、不增加兼容读取。已预览 SQL 并定向应用到本机开发 MySQL，核验订单版本为 unsigned tinyint、默认 1，应用字段已删除；未重建开发库。独立临时 MySQL 测试库运行完迁移和回滚验证后已删除。
- 同步中英文 API 页面、[接口手册](../doc/api.md#组合付款与-v2-通知)、Postman、架构与数据库说明，追加 [D-51](decisions.md#d-51-通知协议随支付组自动确定并按订单保存)，标记 D-50 的应用通知配置规则已被替代。SQLite 内存库相关测试 202 项、2,180 断言通过；独立 MySQL 测试 1 项、9 断言通过；Pint、Postman JSON、文档新增链接和 `git diff --check` 通过。未运行全量测试，未发送真实支付或商户通知。

## 2026-11-14：组合付款开关移至支付组并限制整单最高金额（当前工作区，未提交）

- 按用户要求，应用表单及模型移除组合开关和保存时强制 V2 的逻辑；支付组新增 `is_combine_payment_enabled`、`max_combined_amount`，创建/编辑与列表均支持。开启时必须填写正数 USD 上限，最多两位小数，创建组服务也校验布尔、整数及字符串开关输入，避免绕过页面时漏填上限。
- 统一 `OrderCreationService` 在创建组合父单前按商户→支付组加锁，复查开关、启用状态和整笔实际应付金额折算后的 USD 总额（含汇损）；等于上限允许，超出返回 422 / `COMBINE_AMOUNT_LIMIT_EXCEEDED`，不保存父子单或创建远端支付。各支付组独立配置；已有父单幂等和续付保留，普通订单与指定渠道维持原规则。组合通知固定 V2，应用通知版本仅控制普通订单。
- 新增结构迁移删除应用旧开关、为支付组增加默认关闭的开关和可空 decimal(15,2) 上限。按测试阶段要求不搬迁旧配置、不回填、不加旧字段兼容。已预览 SQL 并仅执行本次迁移到当前 `local` MySQL，随后核对两张表字段；未重建数据库。支付组需按新规则配置开启与上限。
- 同步中英文 API 网页、接口手册、Postman、架构、数据库说明及 [D-50](decisions.md#d-50-支付组控制组合付款开关与最高金额)，标记 D-43 的开关归属及通知联动已被替代。验证：组合创建/路由/后台、收款链接、支付组管理、API 文档、原渠道失败重试与邮件共 237 项测试、2,347 断言通过；覆盖金额边界、外币折算、组隔离、配置校验和既有父单续付。测试使用 SQLite 内存库与模拟网关；Pint、Postman JSON 和 `git diff --check` 通过，未发真实支付请求。

## 2026-11-13：组合物流回传使用父级原商户号（当前工作区，未提交）

- 按用户要求，`MerchantShipmentSyncService` 生成组合单物流回传时，`merchant_order_no` 改为父级原商户号，新增 `child_merchant_order_no` 保存子商户号，原有父子系统号引用保留，完整请求体参与签名。子单继续分别回传，接收方按原商户号 + 实际运单号去重。
- 普通单回传格式、商户上传物流及支付站点同步不变，无数据库迁移。历史回传快照不重写；后台手动重推会生成新格式快照，并停止原子单待发或重试任务。同步 API 手册、中英文网页 API 文案、架构、数据库口径和 [D-49](decisions.md#d-49-组合物流回传用父级原商户号定位订单)。
- 验证：新增组合回传和组合重试断言先复现子商户号错误；修复后物流回传、组合付款、物流录入和中英文 API 文档共 95 项测试、994 断言通过，包含两笔子单共用运单、完整签名、重试快照及手动更新旧格式回传。测试使用 SQLite 内存库和模拟 HTTP，未向真实商户或支付站点发送请求。

## 2026-11-13：组合收银台仅英文，付清后只提示完成（当前工作区，未提交）

- 按用户要求移除组合收银台语言切换和返回商户入口。页面、报价和发起付款错误固定英文，旧 `lang=zh_CN` 或 `combined_locale` 会话偏好不再切换语言；完成提示为 “Your order has been paid in full.”。
- 收银台状态不再返回父单 `return_url`，页面和脚本移除返回链接及赋值逻辑；原父单地址快照仍保留，WordPress 子单回跳仍到组合收银台。付清时隐藏付款说明与操作，首次打开已付清订单直接渲染完成提示，最后一笔通过轮询确认时同样更新；已确认付清后的短暂网络失败不会覆盖完成文案。总额和付款记录继续展示。
- 同步商户 API 手册、中英文网页 API 文案、Postman、架构和 [D-48](decisions.md#d-48-组合收银台仅英文且完成后不返回商户)。无数据库结构变更，不改普通订单回跳或商户 webhook/查询协议。
- 验证：新增英文页面、完成页和错误提示 4 项用例先复现失败；实现后组合付款/路由/后台与 API 文档联跑 84 项、1,253 断言通过。Node 前端状态回归 3 项通过，覆盖直接付清、轮询完成和完成后网络错误；Pint、文档链接、`git diff --check` 通过。使用环境已有 Node 24 构建成功，未改系统依赖；PHP 测试使用 SQLite 内存库和模拟网关，未连接真实支付、修改业务数据或部署。

## 2026-11-13：区块链与拆单组合付款合并兼容（当前工作区，未提交）

- 处理 `03babc1` 与 `dev`／`8146dc6` 的八处未合并文件，保留两边业务实现及已有迁移。统一下单同时注入链上结算准备、组合路由、额度和财务快照服务；链上仍按原始法币汇率报价且不写法币净额，组合父子单继续冻结汇率并按真实子单记账。普通路由与锁内额度检查均保留未决占用，链上首次原子入账将占用改为 consumed。
- 恢复 API 缺失的依赖注入、父单查询、子单身份／物流错误码与链上公开状态；指定 crypto 渠道继续按应用域名校验回跳。消除 `payment.show` 重复注册，保留两套付款页、补查／续订／重新报价路由和 Vite 构建入口。原有“虚拟币资金”独立菜单保持。
- 混合支付组的普通单判断对 crypto 使用原始汇率 USD，链上开关关闭时排除该候选。组合付款只选法币渠道，应用启用组合后仍能创建独立链上订单；防止用币种净额填充两位法币父单。详情见 [D-47](decisions.md#d-47-链上支付与法币组合付款的合并边界)。修正合并文档中 D-43～D-46 的引用，保留双方记录。
- 新增共存回归发现组合页四种请求共享匿名限流计数，连续付款会因正常查询而返回 429。改为独立命名限流器，保持页面／状态／报价／付款每分钟 60／60／20／10 次；验证状态轮询不阻断付款、重复付款复用原子单、超限仍拒绝且到期恢复。
- 验证：下单与组合路由首轮 56 项／794 断言通过；扩展共存、组合后台与链上付款页回归 76 项通过、1 项 MySQL 跳过（1,840 断言）。最终全量 PHPUnit：**1,913 项，1,903 通过、5 失败、5 跳过，17,283 断言**；其中 Crypto／Tatum／CombinedPayment **573 通过、1 跳过，6,621 断言，无失败**。测试使用 SQLite 内存库和模拟外部接口；MySQL 并发／DDL 的五项专用测试因未配置隔离库跳过。
- 全量的五项失败已在独立临时目录的合并前 `03babc1` 快照中复现（39 项定向测试，34 通过、相同 5 项失败）：`OrderFulfillmentSummaryTest` 两项期望物流链接“查看”文案；`OrderListFiltersTest` 一项期望按净入账排序；`PurchaseOrderDetailsTest` 两项期望旧详情视图名／商品金额展示。本次未改这些既有行为或放宽断言；全量不能记为全部通过。
- `vendor/bin/pint --dirty --format agent`、路由检查及前端生产构建通过；构建使用已安装的 Codex Node 运行时绕过本机 Node 20 缺 ICU 的环境问题，未变更依赖。未执行迁移／Seeder、真实 Tatum 或网关支付、线上部署；两条链路的真实测试链／网关联调仍需按原验收流程完成。

## 2026-11-13：四项独立查看权限与只读入口（当前工作区，未提交）

- 按用户要求新增组合订单、收款链接、自有域名、关键词替换四项 `view` 权限，中英文「角色权限分配」均可单独勾选。组合订单从 `orders.view` 独立为 `combined_orders.view`，子单摘要可见但完整子单详情仍需普通订单查看权限；后三项原 `manage` 权限保留查看能力。
- 收款链接、自有域名与关键词替换增加只读详情；列表、详情、创建/编辑页和操作按钮分别授权。域名验证、关键词导入及删除动作明确检查管理权限，已打开删除弹窗后撤权也不能执行；商户用户、平台商户级管理员分别限定为本商户、名下商户，停用账号拒绝访问。收款链接详情使用只读信息展示，不加载可编辑的支付组点选面板。
- 复用现有权限表、Seeder 和角色模板保存流程，无数据库结构变更。内置订单、物流、财务管理员模板增加组合订单查看；已保存模板、存量自建角色不自动增加权限，需按需配置。存量平台商户级管理员通过 `PermissionSeeder` 同步；本次未在业务库运行 Seeder 或覆盖角色配置。依据见 [D-46](decisions.md#d-46-组合订单及商户配置的独立查看权限)。
- 验证：SQLite 内存库联跑只读权限、组合后台、角色模板、收款链接表单、自有域名、客服订单权限和新商户默认值，共 129 项、848 断言通过。覆盖只读/管理/无权/停用/超管、跨商户、已打开动作撤权和旧库缺少权限记录时保存补齐。旧域名隔离用例改为断言实际 404 响应，不依赖测试客户端抛出内部异常。Pint、文档相对链接和 `git diff --check` 通过；未运行前端构建（无前端资源变更），外部验证/Cloudflare 使用模拟调用，未连接真实支付或修改业务数据。

## 2026-11-13：组合付款优先固定已选渠道（当前工作区，未提交）

- 按用户要求，组合付款优先沿用当前报价的渠道，没有报价时取最近一笔已付款子单的渠道；原渠道能收清则一次收尾，否则仍按其单笔上限的 70%～90% 随机拆付。其他渠道限额更高或能一次收清，不构成切换理由。只有首次尚未选定，或原渠道停用、删除、授权/组关系失效、商品模式或额度/笔数/手续费不合格时，才执行原有渠道选择规则。
- 报价过期仍记住已选渠道；切换后继续沿用新渠道，不因旧渠道恢复而回切。沿用既有报价 JSON、已付子单与商户隔离查询，无新增字段或迁移。当前未决子单的渠道和远端引用仍锁定，网络异常不触发换号收款；金额、回调、查询和物流协议不变。
- 影响 `CombinedPaymentRouter`、组合路由及逐笔付款回归；同步应用开关说明、中英文网页 API 文档、API 手册、Postman、架构和数据库说明，决策见 [D-45](decisions.md#d-45-组合付款优先沿用已选支付渠道)。
- 验证：新增/扩展回归先复现 5 项渠道切换失败，实现后组合路由和付款 49 项、739 断言通过；补充报价过期后保持新渠道的用例，联跑组合路由/付款/后台、普通渠道路由、支付风控、建单失败和中英文 API 文档共 126 项、1,641 断言通过。Pint、文档相对链接、Postman JSON 和 `git diff --check` 通过。使用 SQLite 内存测试库及模拟网关，没有修改业务数据库或调用真实支付；本次无前端资源和迁移变更，未重新构建或执行 MySQL 迁移测试。

## 2026-11-13：组合付款排除创建和复制商品模式（当前工作区，未提交）

- 按用户要求，组合付款仅允许 MATCH/VIRTUAL 商品匹配模式，空配置沿用 MATCH；COPY/CREATE 不参加首笔、后续拆分或余额一次付清。普通订单继续使用原渠道规则，能普通全额支付时不因组合限制改成拆单。无合格组合候选返回 `COMBINE_PAYMENT_UNAVAILABLE`，创建请求不落父单或子单。
- `CombinedPaymentRouter::supportsProductMode()` 统一模式规则。尾款沿用普通渠道选择器时，明确排除全部不合格 ID，避免被重新选入；旧报价在复用和支付时重新验证。`OrderCreationService` 在锁内创建子单、续付入口及远端商品准备前再次拦截，现有未决子单即使已有付款链接也不能通过继续付款绕过。保留原子单、渠道引用和额度占用，不自动取消外部支付或换号；已发生付款的回调继续走原账务链路。
- 同步应用开关的中英文说明、中英文网页 API 文案、API 手册、Postman 和架构；决策见 [D-44](decisions.md#d-44-组合付款排除-copycreate-商品模式)。没有数据库变更。
- 验证：先运行新增/扩展路由回归，复现 7 项未拦截失败；实现后组合路由/支付 37 项、680 断言通过。联跑组合付款、后台开关、普通建单补单、渠道路由、建单失败与中英文 API 文档共 139 项、1,806 断言通过；Pint、文档链接、Postman JSON 和 `git diff --check` 通过。使用 SQLite 内存测试库和模拟网关，没有访问真实支付站点或修改业务数据库；本次未改前端资源或迁移，未重新构建或执行 MySQL 迁移测试。

## 2026-11-13：应用级组合付款、独立收银台与父子单协议（当前工作区，未提交）

- 按最新确认方案落地动态逐笔付款：仅新建 `combined_orders` 父表，不建子单草稿，不预建远端订单。应用开关默认关闭；启用后使用 V2 通知。超过组内全部可用渠道单笔限额时创建父单；收银台优先一次付清余额，否则从能容纳完整单笔上限的最高三个渠道随机选一个，在其上限的 70%～90% 内取原币整数分金额。上一笔确认后才开放下一笔，每笔重新选渠道。依据见 [D-43](decisions.md#d-43-应用级组合付款与动态逐笔收款)。
- 新增两份迁移：父单及快照、应用开关/协议版本、真实订单父单关联与序号、未决额度占用、通知事件 ID/版本。MySQL 的订单商户号及原有生成列同时扩为 80 字符，保留软删除唯一约束；API 原始商户号仍最多 64 字符，子单使用 `-S001` 后缀。父单只保存累计毛额，不重复记账；汇率在父单固定，累计折算差额分配保证原币和 USD 两组子单总额守恒，手续费仍按实际子单计算。
- `OrderCreationService` 保留统一建单入口、原渠道/引用补单与幂等。新增 `CombinedPaymentRouter` / `CombinedOrderService` / `PaymentCapacityService`，在商户、父单和渠道锁内复核报价；未决真实订单跨商户占用额度，MySQL 锁定读取避免沿用旧事务快照。创建失败或结果不明时继续同一真实子单，不换渠道重复扣款。既有 pending 单不回填占用。
- 独立 `/combine-payment/{token}` 收银台支持中英文、移动端、付款历史和累计进度，使用 Host/token、应用/商户启用与归属、收款链接域名校验、CSRF、限流和禁缓存。API、手工建单、收款链接和邮件入口接通父单；后台增加只读组合订单列表/详情，复用订单查看权限和商户隔离。应用关停新组合建单后，原父单仍可按原协议续付。
- 每笔首次收款在同一事务内更新父单并保存通知快照，提交后入队；父单部分付款返回 `status=pending` / `order_status=partially_paid`，全部付清才为 `paid`。V2 带 `order_type`、累计原币/USD、剩余金额、真实 `children`、`paid_order_no`、`event_id` 和递增付款 `version`；重试保留事件快照并刷新签名。原签名算法不变，所有新增嵌套字段参与签名，旧白名单验签的商户须先适配。V1 普通单通知体保持兼容。新增通知领取及中断恢复保护。
- 查询原订单返回父单及实际子单，查询子单返回父单引用和物流状态。父单付清后才能按真实子商户号逐笔调用原物流 API；父单号返回 `CHILD_ORDER_REQUIRED`，未付清返回 `COMBINE_ORDER_NOT_PAID`。各子单按自己的支付渠道同步，同一真实运单不伪造后缀。商户物流回传附父单引用。
- 部分付款的子单资金保留在待结算阶段，结算/保证金释放扫描排除未完成父单，避免阻塞其他到期订单；广告转化仅在父单全部付清时按原订单金额发送一次。金额/币种不一致、退款或争议转人工核对；到期命令停止新付款但保留资金和未决占用，晚到的真实成功仍登记并通知，不自动退款。
- 同步中英文网页 API 文档数据 `lang/{zh_CN,en}/api_docs.php`（由 `routes/web.php` 文档入口渲染）、[商户 API](../doc/api.md)、Postman、架构、数据库和决策文档。
- 升级兼容：部署前已经入队、没有 `orderType` 字段的付款邮件任务按普通订单处理。新增旧序列化任务回归，先复现未初始化属性异常，再验证修复；邮件、组合付款及建单重试联跑 32 项、279 断言通过。
- 验证：SQLite 主回归 399 项、3,790 断言通过；随后补充收款链接组合入口和结算扫描用例，相关两文件 62 项、425 断言通过；最终 API 文档 26 项、457 断言通过。MySQL 8.0.33 独立临时库的组合付款 28 项、595 断言通过，覆盖本次两份迁移创建/定向回滚与双连接 REPEATABLE READ 额度读取；补充入口/扫描 2 项、13 断言通过，临时库均已删除。测试组之间有重叠，未执行全量测试套件。
- 前端构建通过（系统 Node 缺 ICU，使用 Codex 已安装的 Node 24；未改系统依赖）。隔离浏览器以模拟接口验证移动端报价/待付款/确认后下一笔、英文切换、全部付清回跳，无浏览器异常或水平溢出；不代表真实网关端到端测试。Pint、文档相对链接、Postman JSON/19 段脚本语法及 `git diff --check` 通过。
- 尚未在业务库执行迁移、启用应用开关或部署；没有真实扣款、发邮件或调用外部物流。外部支付插件跨订单共用同一运单的支持需配套确认，该插件不在本仓库。历史迁移 `2026_09_21_000003` 的整批回滚存在外键依赖索引问题，本次未改旧迁移；本次两份新迁移已分别验证回滚，生产建议前向修复而非删除已有付款审计数据。

## 2026-11-12：区块链系统配置随部署迁移初始化（当前工作区，未提交）

- 用户要求提供上线数据迁移以初始化后台配置。新增 `2026_11_12_163459_add_crypto_defaults_to_system_configs.php`，普通 `php artisan migrate --force --no-interaction` 即可在事务内补齐七项 `crypto.*` 配置，并填充旧 Seeder 留下的 `NULL`／空字符串；非空值（包括 `0`）和已有元数据保留，完成后逐项清配置缓存。`down()` 保留配置数据，避免误删已有或部署后修改的值。
- 初始化基线：报价上浮 `0`、报价有效 `3600` 秒、行情最大年龄 `300` 秒、订阅 `7200` 秒、覆盖对象 `{}`、恢复订阅最多 `3` 次、历史扫描健康门槛 `300` 秒。恢复次数旧值 `0` 不自动改为 `3`；需要续订时由管理员调整。上浮 0 为本次实现选择，不自动采用此前联调举例的 2%，不改变交易服务费或已有报价快照。
- `CryptoSettingsSeeder` 同步初值并保留只补缺行为；不需为了这七项运行总 Seeder。权限及支付模板仍单独初始化，Tatum 凭证、链身份与确认参数仍通过部署配置提供。没有调用外部 API、修改环境变量、自动启用收款或重算账本。
- 新增 `CryptoSettingsMigrationTest`，覆盖无 Seeder 的迁移初始化、缺项与空值补齐、缓存失效、重复执行、已有零值／自定义值与元数据保留、回滚保留配置。更新配置 Seeder 测试；配置列表原有三项测试显式设置每页 50 条，避免新增默认行后的分页影响可见性断言，原断言保留。
- 验证：定向配置测试 **21 项／72 条断言通过**；配置与后台测试 **34 项／204 条断言通过**；`Crypto|Tatum|SystemConfigResourceTest` 回归 **523 项／5794 条断言通过**（22.360 秒、135 MB）。首次扩大回归遇到 PHP 默认 128 MB 内存上限；测试进程使用 `php -d memory_limit=512M vendor/bin/phpunit` 后完成。最终查询类型声明调整后再次通过 21 项配置测试。本次 PHP 文件 Pint、语法及 `git diff --check` 检查通过，三个更新业务文档的 290 个相对文件链接有效。
- 同步更新数据库说明、开发方案第 6.8 节与 D-42；D-35 的旧空初值策略注明替代关系。未执行业务库迁移或 Seeder，验证使用 SQLite 内存库，未完成 MySQL 实际迁移及真实 Tatum 联调。用户原有支付模板页面修改保留。

## 2026-11-12：订单币种展示、服务费汇总与异常款人工纠正（当前工作区，第九批，未提交）

- 按用户指定先完成订单展示及异常款处理，钱包自动化归集与教程网页留到真实交易测试完成后；未改业务环境凭证或开启收款开关。
- 订单列表／详情展示网络、入账币种、完整精度净币额、冻结报价汇率和服务费；法币成交额仍是原始汇率 USD 参考值。`CryptoOrderStatisticsService` 对当前筛选订单使用原收入或最新接受／调整后的累计数，按网络＋资产精确汇总，流式读取避免载入全部订单和 JSON 快照。商户隔离沿用列表查询，观察者不增加真实加密财务数据。
- 新增“区块链异常款处理”及 `crypto_payments.reconcile` 平台侧权限。重新补查保留审核状态；明确接受迟到／少付／多付或冲正重组时，核对整单全部历史地址的完整新鲜覆盖、确认状态和经济证据指纹。支持过期单明确确认；取消等终态不自动恢复。首次入账仍走同一付款状态与通知事务，后续变化追加调整，不重发首次支付通知。
- `crypto_payment_resolutions` 保存不可修改的操作、原因、费用／经济证据快照和账务前后值；一单一条原始收入约束不变。操作内重新查账号权限、商户归属，复用 TOTP；重复提交键幂等，过时弹窗拒绝。相同已核验线索的重复收件不反复触发经济变化；事件金额身份冲突单列为 `economic_event_changed`，不能用接受迟到款的动作绕过。
- 重组损失超过未占用余额时新增 `debt_units`，保留进行中取款的占用并暂停继续申请、批准或核销；后续收入或释放占用优先抵扣欠额。原收入与取款日志增加欠额前后值。当前人工费用采用冻结合同、累计实际收款及一次固定费，上限为实收，窗口展示拟确认费用／净额；完整口径见 D-41。没有自动出款、退款或任意金额调账。
- 关联文件：`CryptoBalanceService`、`CryptoPaymentEvidenceService`、`CryptoQuoteService`、`CryptoSettlementService`、`CryptoReceiptVerificationService`、订单展示／统计与新增 Resource、权限／双语文案，以及 `2026_11_12_001838_add_crypto_payment_reconciliation.php`。同步更新架构、数据库、D-41 和开发方案第 9.4 节的操作／验收流程。
- 验证：最终关联回归 **1031 项测试／9190 条断言通过**（74.456 秒，159 MB），范围含 Crypto／Tatum、下单／资金／权限、订单统计／看板／观察者。此前针对链核验、人工纠正和后台的 96 项测试／1041 条断言也已通过。`vendor/bin/pint --dirty --format agent`、前端生产构建、`git diff --check` 和文档相对链接检查通过，两个面板的新增异常款路由已确认。
- 仍未执行业务库迁移／权限 seeder，未使用真实 Tatum API 或链上资金；MySQL DDL、跨进程锁竞争、真实测试链与真实浏览器操作、长期地址规模未验收。当前只能称这两项的实现及隔离回归完成，不能据此直接开放生产收款。


## 2026-11-12：独立资产后台、链上明细与人工取款核销（当前工作区，第八批，未提交）

- 新增四个 Filament 入口：加密资产余额、加密入账凭证、链上交易明细、加密资产取款。展示网络／资产、总额／占用／可申请、实收／交易服务费／净额和报价快照、交易位置及区块确认／失效状态；数量以完整十进制字符串呈现。后台共用中英文文案，不显示 Tatum 凭证、公钥源或可签名资料。
- 新迁移 `2026_11_11_234945_create_crypto_withdrawals_and_events_tables.php` 只新增申请和不可修改的取款操作表；保留订单收入唯一约束。所有加密资金变动继续通过 `CryptoBalanceService`，采用商户锁、账户／申请行锁和事务，申请幂等，审计失败全部回滚。
- 申请占用本金＋申请人确认的同币种费用上限；审核通过继续占用；人工核销扣本金＋实际费用、释放未用费用。待审单仅申请人可撤销；平台驳回已审批单须明确确认未在线下支付。终态不可改写／删除或重复扣账。不存在自动签名、广播或实际出款调用，也不把 ETH／TRX 燃料费自动换算成 USDT。
- 新增独立查看／申请／审核／核销权限。审核和核销仅平台身份可操作，商户级管理员按当前商户归属限制；列表、详情与提交均服务端校验。提交重新读取账号和权限，复用 `FinanceSecurity` TOTP。默认财务角色新增查看／申请，已有自定义角色或配置模板不被静默覆盖。已入账收入待复核或链证据失效／未确认时，阻止该资产新申请、审批和核销，仍允许释放占用。
- 本期完成类型明确为“人工账务核销”，保存“线下凭证编号（未经链上验证）”和原因；不是系统验证的链上出款。链上凭证核验、批量输出分配、异常收入人工纠正及反向调整仍待后续实现。
- 新增 `CryptoWithdrawalTest`、`Filament/CryptoFinanceTest` 及共同夹具，合计 68 个用例；覆盖五类资产主／测试网最小单位、超额／精度／费用上限、完整状态流转、重复申请与核销、权限撤销／商户转交／Observer、TOTP、隔离、异常收入、日志失败回滚及 HTML 转义。TOTP 测试只替换第三方时间读取为测试时钟，保留真实验证码算法和重放保护。
- 验证：`vendor/bin/pint --dirty --format agent` 通过；关联 PHPUnit **863 项、8324 个断言全部通过**（63.650 秒、149 MB），覆盖 Crypto/Tatum、渠道／配置、下单／付款、网关退款拒付、账务／余额、租户、角色和现有提现。命令：

```bash
php -d memory_limit=512M vendor/bin/phpunit --no-progress --colors=never --filter='Crypto|Tatum|PaymentMethod|SystemConfigResourceTest|PaymentFailureSettingsTest|LogisticsAnomalySettingsTest|OrderStatusColorConfigTest|OrderCreateRetryMailTest|OrderCreationFailoverTest|PaymentRoutingTest|GatewayRefundChargebackTest|OrderSettlementBalanceTest|OrderAccountingRecoveryTest|OrderLifecycleTest|SyncPendingOrderStatusesTest|PaymentRiskPaidAtTest|CheckoutLinkTest|PaymentGatewayWebhookRoutingTest|MerchantRole|MerchantWithdrawal|Finance|BalanceService|MerchantScope|MerchantResource|PlatformRole'
```

- `php artisan route:list --path=crypto --no-interaction` 确认两个后台各有四个新入口；文档链接／代码块及 `git diff --check` 检查通过。未改前端构建资源，本批未重复构建。
- 未执行：业务库迁移／seed、真实链交易或外部 Tatum 调用、MySQL DDL／多进程锁竞争、真实浏览器测试、全仓测试、长期容量验收。部署须前向迁移、补齐权限并分配既有商户角色，详见[方案第 9.3 节](blockchain-payment-plan.md#93-当前后台实现第八批仅人工账务核销)。订单列表原法币列与统计的币种分流、本地归集工具／教程网页仍待完成；未把本批标为生产验收通过。

## 2026-11-11：统一链上下单、付款页与链接重开（当前工作区，第七批，未提交）

- 保留前六批及用户原有修改。API、手工下单、公开收款链接继续使用 `OrderCreationService`；开启全部链上开关后可选链上渠道，创建本地付款链接与持久准备任务，不调 WooCommerce 商品或 `/pay`。链上 USD 参考值按原始汇率，汇损为零；指定渠道回跳域名采用订单应用 website，商户授权与法币域名规则保留。
- 新迁移 `2026_11_11_232321_create_crypto_checkouts_table.php`：独立附表保存当前请求、不可变合同费率和重开进度；请求新增唯一可空后继关联。初次派生、重新报价与当前指针提交保持幂等，历史地址不回收。报价过期由客户显式 requote，旧标签页携带旧请求 ID 被拒绝；每单最多 50 个报价，普通重开 30 秒冷却。
- `CryptoCheckoutService` / `crypto:prepare-checkouts --limit=5` 每十秒有界后台执行：全部历史补查 → 健康订阅查回／恢复 → 再补交接窗口 → 重查远端与订单／全部请求 → 发布 ready。历史或订阅失败隐藏付款地址、持久重试；存在部分款、待核验或迟到／审核款时阻止新付款展示。重开不滑动延长已有订阅 TTL。
- `CryptoPaymentPageController`、`CryptoCheckoutPresenter`、Blade 与独立 JS 入口提供法币原价、网络、资产、精确币数量、二维码、有效期和已收／已确认／剩余状态。二维码仅地址。平台 Host、付款 token、CSRF、独立 token/IP 限流、no-store 与 no-referrer 控制公开面；异常或失联时隐藏付款信息。创建／查询 API 追加支付类型和公开链上报价字段，不暴露公钥源或提供商配置。公开收款链接来源沿用英文。
- webhook 收件持久化加入商户→订单→请求行锁，与报价、地址发布和入账共用并发边界；自动币账入账增加同单其他请求款项／补查检查，不合并不同报价的付款。
- 新增 `CryptoCheckoutTest`、`CryptoOrderCreationTest` 共 19 个用例及复用模拟链／订阅夹具，覆盖签名 API、手工与收款链接下单、原始汇率、合同费率冻结、共享渠道、完整派生到自动入账、退订空档付款、双阶段补查、显式重新报价、新旧地址竞争、订阅暂停／丢失、断点重试、旧标签页、商户隔离、CSRF 和独立限流。
- 验证：`vendor/bin/pint --dirty --format agent` 完成；关联 PHPUnit 运行 **774 项、7895 个断言全部通过**（53.423 秒、145 MB），覆盖 Crypto/Tatum、支付渠道／配置、下单重试、路由、网关退款拒付、账务恢复、生命周期、付款风控与收款链接。不是全仓测试。`npm run build` 通过；系统 Node 20 缺 `libicui18n.72.dylib`，改用本机现有 Codex runtime Node 24.22.1 构建，未安装依赖或改动系统。路由与调度列表、文档相对链接／代码块、`git diff --check` 通过。
- 未执行：业务库迁移／seed、真实 Tatum 调用、测试链转账、真实浏览器操作、MySQL 迁移及锁竞争、全量测试、全年规模容量或收费验证。未更改真实 `.env`，新增 `CRYPTO_CHECKOUT_ENABLED=false`。后台独立资产／净额展示、异常款处理、独立取款、本地归集工具和教程网页仍待后续开发；本批不视为生产验收完成。

## 2026-11-11：历史补查、冷地址扫描与订单原子入账（当前工作区，第六批，未提交）

- 保留之前全部修改。新增 `CryptoBlockHistoryService`、`CryptoHistoryScanService`、`CryptoSettlementService`、`CryptoEvmTrace` 与扫描／记账命令。BTC／LTC 读取完整 verbose 区块，TRON 读取整块交易收据，Ethereum 读取完整交易、日志和 callTracer；完整性／规范链／父哈希校验后，按网络与同一下一高度合并最多 500 个请求，逐请求事务保存线索及游标。已退订、已过期、已入账地址持续补查，不靠付款页触发。
- 新迁移 `2026_11_11_221155_add_history_tracking_to_crypto_payment_requests.php` 保存连续高度／哈希／时间、最近 64 块、健康检查、重试、审核原因及记账调度字段。追平新鲜链头才更新监控接管证明，关闭历史扫描时拒绝退订。重组退回共同祖先、撤销孤块确认并重新核验；超出窗口从起扫点补查并转审核，已入账后异常保留原流水、不自动冲正。
- 新 EVM 请求冻结 `internal_transfers=true`，消费通过独立交易 trace 识别成功的内部 CALL／CREATE／SELFDESTRUCT 转入，排除撤销子树和委托调用表面金额，保持 native:0／trace 路径身份；旧请求不静默改写报价。补查线索使用 `signature_mode=history_rpc`，与 HMAC 回调来源区分，不把历史发现当成最终资金证据。
- 自动记账在历史健康、全部有效事件已确认、没有待核验／审核收件、准确付足和报价时窗满足时，把独立净额余额、唯一流水、请求 credited 标记、订单付款事实和首次通知记录一并提交。通知及事件提交后派发，同一滞留通知记录可重投；通知创建失败会回滚全部资金和订单改变。部分付款等待，迟到／超额／到期不足额／已入账后变化进入审核。法币网关回调、主动查询及 30/90 分钟待支付补偿查询均排除链上订单，链上订单不进入法币结算流程。
- 端到端测试发现并修正链上 UTC 对象直接写入无时区字段导致后续按系统时区误读的问题；事件及历史区块时间落库前统一转系统时区，付款时间按最后付足交易保存。HTTP 始终位于资金事务外，商户／订单／请求绑定与唯一账本约束继续保留。
- 新环境示例 `CRYPTO_HISTORY_ENABLED=false`、`CRYPTO_SETTLEMENT_ENABLED=false`，`CRYPTO_HISTORY_MAX_HEAD_AGE_SECONDS` 留空，启用前须明确配置 1–86400 秒；原有核验开关、网络确认数、创世哈希和 System Config 扫描间隔仍必需。按八个网络分别每分钟调度，45 秒仅限制启动新批次，正在进行的有界请求仍允许完成。没有修改实际 `.env`、新增依赖、提交 Git、执行业务库迁移／Seeder或调用真实 Tatum／发送交易。
- 验证：新增整块历史、冷地址、ETH trace、自动入账与异常／恢复测试，覆盖缺回调到自动入账、实际扫描证明到退订后再转入原地址、重复处理、跨商户、缺失／错误数据、重组、分次付款、五种资产账本、通知存储失败回滚、通知重投及法币补偿隔离。执行 `vendor/bin/pint --dirty --format agent` 后，最终运行下述关联集合，SQLite 内存库 **755 项、6,966 断言通过**（52.628 秒，测试进程上限 512 MB）。`CACHE_STORE=array php artisan schedule:list --no-ansi` 确认调度；仅该只读命令使用进程级缓存覆盖。文档相对文件链接、代码围栏及 `git diff --check` 通过。

```bash
php -d memory_limit=512M vendor/bin/phpunit --no-progress --colors=never --filter='Crypto|Tatum|PaymentMethod|SystemConfigResourceTest|PaymentFailureSettingsTest|LogisticsAnomalySettingsTest|OrderStatusColorConfigTest|OrderCreateRetryMailTest|OrderCreationFailoverTest|PaymentRoutingTest|GatewayRefundChargebackTest|OrderSettlementBalanceTest|OrderAccountingRecoveryTest|OrderLifecycleTest|SyncPendingOrderStatusesTest|PaymentRiskPaidAtTest|CheckoutLinkTest|PaymentGatewayWebhookRoutingTest'
```

- 未跑完整测试集、前端构建或静态分析；本批无前端资源修改。未验证 MySQL DDL／锁竞争、实际测试链与 Tatum 套餐、钱包恢复、归档／trace 响应及 Credits。当前按请求游标合并仍有长期地址增长后的写入和重复读块成本，全年规模须压测，必要时演进共享网络游标。统一建单、付款页、重开报价、独立余额展示、异常款人工处理、取款、本地工具与教程网页尚未完成，整个收款功能不能据本批测试直接上线。更新[方案第 6.11 节](blockchain-payment-plan.md#611-历史补查冷地址与自动入账第六批未开放收款)、架构、数据库及 [D-38](decisions.md#d-38-连续历史覆盖与订单原子入账)。

## 2026-11-11：BTC／LTC 原始交易与 USDT TRC20 核验（当前工作区，未提交）

- 保留此前全部工作区修改。新增 `TatumChainReadClient`、UTXO／TRON 核验器、原始 UTXO 解码、TRON Base58Check 地址及三类冻结策略分派。只允许固定网络主机和查询方法，主测凭证分开、超时／重试有界、不跟随重定向；没有新增依赖或迁移。
- BTC／LTC 从 uint64 字节读取输出数量，解析 legacy／SegWit 并重算 txid；核对节点网络／同步、地址脚本、规范区块／成员和前后链高。检查历史输入 prevout 排除订单地址花出后回流的找零，每次最多十六个不同来源交易；coinbase、MWEB／未知编码、超预算或归档数据缺失不会自动放行。
- TRC20 核对 Base58Check、正式 USDT 合约、交易字节哈希、区块／时间／成员及执行结果，从白名单合约 Transfer 解析 uint256；同时满足确认深度、Solidity 固化区块／收据及末尾规范块复查才确认。TRX 燃料补充、转出、自转、零额和其他合约不算 USDT 入账。
- 请求创建时冻结 `utxo-canonical-v1`／`tron-solidified-v1`、确认数和创世区块标识。新增六网确认数与创世标识环境示例，全部留空；未修改实际 `.env`。消费沿用商户绑定、事务落库、去重、迟到／重组保护，锁期限改为十分钟以覆盖有界 prevout 请求；仍不更改订单付款事实或调用余额服务。
- 验证：新增三类测试 **82 项通过**；针对性集合逐步通过后，执行 `vendor/bin/pint --dirty --format agent`，再运行 `php -d memory_limit=512M vendor/bin/phpunit --no-progress --colors=never --filter='Crypto|Tatum|PaymentMethod|SystemConfigResourceTest|PaymentFailureSettingsTest|LogisticsAnomalySettingsTest|OrderStatusColorConfigTest|OrderCreateRetryMailTest|OrderCreationFailoverTest|PaymentRoutingTest|GatewayRefundChargebackTest|OrderSettlementBalanceTest|OrderAccountingRecoveryTest|OrderLifecycleTest|PaymentRiskPaidAtTest|CheckoutLinkTest|PaymentGatewayWebhookRoutingTest'`，SQLite 内存库 **667 项、4,766 断言通过**。仅测试进程使用 512 MB，不改变应用内存配置。覆盖四种 UTXO 网络、Tron 两网、SegWit、精确输出、找零、伪数据、固化不足、重组、归档缺失、查询预算及只读客户端边界。
- 更新架构、数据库、方案第 6.10 节与 [D-37](decisions.md#d-37-utxo-原始数量与-tron-固化收据)。未调用真实 Tatum／发送交易，未执行任何业务库迁移／Seeder，未跑完整测试集、MySQL DDL／并发测试、静态分析或前端构建。真实归档套餐权限、测试链数据格式、币种／钱包恢复与吞吐仍待验收；历史补查／冷扫描、ETH 内部转入、订单与自动入账编排、付款页、取款和本地归集／教程网页尚未完成，不能上线完整收款。

## 2026-11-11：以太坊交易核验、最终确认与可靠收件消费（当前工作区，未提交）

- 保留前三批修改。新增 `TatumEvmRpcClient`、`CryptoEvmVerificationService`、`CryptoReceiptVerificationService`、严格十六进制数量工具与 `crypto:verify-receipts --limit=25`。固定主网／Sepolia 网关，只读 RPC；核对网络、交易执行、规范区块和位置，ETH 仅顶层直接转入、ERC20 仅冻结合约的合规 Transfer 日志。使用 bcmath 保留大于浮点精度及 uint256 上限数量。
- 新增收件核验次数／时间／下次重试／错误码迁移及模型字段，事件和收件状态事务落库、请求级锁、远端 HTTP 不占金融事务。冻结请求配置与 `evm-finalized-v1` 阈值，同时要求确认数及 finalized 覆盖，最后复查规范区块；缺少策略不补写历史快照。规范链变化撤销事件确认，迟到／金额冲突／已记账重组转审核，不直接改订单付款事实或余额。
- 新增独立环境核验开关，默认关闭，两网确认数默认留空；调度按待办时间、批次和 45 秒启动预算处理，RPC 有界超时，等待确认／失败退避。最终确认收件不持续轮询；后续真实冷扫描仍需接管历史发现与最终确认后的规范链审计。此阶段尚无完整链上监控闭环。
- 强化 `CryptoBalanceService`：有待核验／确认／审核收件或未完成确认的有效事件时禁止入账，防止仅累计已确认部分而忽略其他转入；退订也拦截 confirming／review 收件。修复三个 Tatum 客户端在 HTTP 302 时 Laravel 重试回调可收到 null 而抛 TypeError 的问题，继续拒绝重定向、不泄露凭证。
- 验证：新增核验与客户端测试，覆盖两种确认门槛、重复投递、多日志／伪代币、执行失败、空收据、规范链变化／查询中切链／重新入块、迟到、冻结配置、租户、请求锁、退避及只读接口边界。`vendor/bin/pint --dirty --format agent` 完成；使用 `php -d memory_limit=512M vendor/bin/phpunit --no-progress --colors=never --filter='Crypto|Tatum|PaymentMethod|SystemConfigResourceTest|PaymentFailureSettingsTest|LogisticsAnomalySettingsTest|OrderStatusColorConfigTest|OrderCreateRetryMailTest|OrderCreationFailoverTest|PaymentRoutingTest|GatewayRefundChargebackTest|OrderSettlementBalanceTest|OrderAccountingRecoveryTest|OrderLifecycleTest|PaymentRiskPaidAtTest|CheckoutLinkTest|PaymentGatewayWebhookRoutingTest'`，SQLite 内存库 **585 项、3,840 断言通过**。仅测试进程提高内存限制，应用配置未改；`CACHE_STORE=array php artisan schedule:list --no-ansi` 成功列出新任务。
- 更新架构、数据库、方案第 6.9 节和 [D-36](decisions.md#d-36-以太坊规范链核验与冻结确认策略)。未执行真实 Tatum API／交易、业务库迁移／Seeder、完整测试集、MySQL DDL／并发测试、静态分析或前端构建；当前未安装项目 PHPStan 命令。BTC／LTC／TRC20 核验、ETH 内部转入、历史补查／冷扫描、订单／付款页／通知与可靠账务编排、取款及本地工具／教程网页仍待实现，不可上线完整收款。

## 2026-11-11：Tatum 订阅代次、验签收件与系统参数（当前工作区，未提交）

- 保留前两批修改。新增订阅／回调收件两表迁移、模型和工厂、`TatumSubscriptionClient`、`CryptoAddressMonitorService`、验签器、收件服务及独立 API 路由。创建前和超时后查回、不盲重试 POST；固定代次 UUID、凭证指纹和订阅 ID，远端操作不占金融事务，错误不回显凭证或原始响应。回调只保存摘要和白名单线索，不把验签等同到账。
- 新增 `crypto:maintain-subscriptions --limit=5` 每分钟后台调度、有界批次／重试；退订必须历史扫描接管、补查覆盖且无待核验记录，否则保留。默认环境开关关闭；尚无真实历史扫描器写入证明，也未接付款页恢复。旧代次迟到回调继续收件。修正内部监控、回调及精确入账的地址查询显式限定商户，避免被浏览器其他用户的全局 scope 干扰。
- `CryptoSettingsSeeder` 补缺七个系统配置，必要值留空、恢复次数默认 0；总配置 Seeder 接入两类区块链专用 Seeder。系统配置页面／弹窗新增参数范围和 JSON 对象校验，上浮百分比保留十进制字符串。新增中英文配置文案；未运行任何业务库 Seeder。
- 验证：`vendor/bin/pint --dirty --format agent` 完成；`php -d memory_limit=512M vendor/bin/phpunit --no-progress --colors=never --filter='Crypto|Tatum|PaymentMethod|SystemConfigResourceTest|PaymentFailureSettingsTest|LogisticsAnomalySettingsTest|OrderStatusColorConfigTest|OrderCreateRetryMailTest|OrderCreationFailoverTest|PaymentRoutingTest|GatewayRefundChargebackTest|OrderSettlementBalanceTest|OrderAccountingRecoveryTest|OrderLifecycleTest|PaymentRiskPaidAtTest|CheckoutLinkTest|PaymentGatewayWebhookRoutingTest'` 在 SQLite 内存库 **513 项、3,119 断言通过**。新增用例覆盖官方 HMAC 固定样例、格式／环境／租户边界、重复及迟到回调、超时查回、分页异常、到期保护、续代次和后台参数。
- 路由列表检查通过。调度列表直接执行遇本机 Redis 沙箱权限限制；仅对检查进程设置 `CACHE_STORE=array` 后成功列出任务，未改变应用配置。未执行业务库迁移、外部 Tatum 请求、真实交易、完整测试集、MySQL DDL／并发测试或前端构建。HTTP 均模拟，实际账号签名／订阅权限和五类测试链未验收。
- 更新架构、数据库、方案第 6.8 节与 [D-35](decisions.md#d-35-订阅代次回调线索与保守退订)。本批只接收 `pending` 线索，没有消费核验任务；RPC／Data 核验、确认／重组／历史补查、统一建单与付款页、订单状态／通知、取款审核及本地归集／教程网页仍待后续实现，当前不能作为完整收款功能上线。

## 2026-11-11：链上配置、只读地址分配与 Tatum 行情（当前工作区，未提交）

- 保留上一批全部工作区修改，继续实现后台支付类型 Radio、分类型模板筛选、文本／下拉字段及默认值。新增专用五类模板 Seeder，仅补缺；既有支付方式和模板禁止更换类型。链上保存不要求 WordPress 凭证，自动／手动配置同步和商品同步均有服务端类型保护，仍复用原商户／管理员管理边界。
- 新增 `CryptoPaymentConfigurationService` 和公钥解析器，校验 Base58Check `xpub/tpub`、受控兼容方案、本地恢复地址、正式 USDT 合约及平台测试合约白名单；拒绝私钥、助记词、API 凭证及未知配置键。Filament 会从提交状态中剔除无表单字段的伪造键；原始配置数组的服务端入口另外拒绝未知键，两种路径均验证不落库。
- 新增公钥技术源与地址分配两表、地址分配关联外键、模型及工厂。相同链族与公钥／chain code 共用原子计数器，预留后再请求，索引 0／1 核对本地恢复、订单从 2 开始；失败留预留，同键重试复用，复制渠道不重置索引。HTTP 不持有数据库事务；当前没有真实 MySQL 并发锁验证。
- 新增 `TatumReadClient`，只允许公钥地址及 USD 行情 GET；凭证主测分开、超时与安全重试有界、不跟随重定向、异常不附完整 URL／原始响应。公钥会发送给 Tatum，后台与 [D-34](decisions.md#d-34-链上配置隔离与只读公钥地址分配) 已说明。新增 `CryptoMarketPriceService` 共享最多十秒缓存，按供应商毫秒时间再查新鲜度，故障不退回旧价。修复毫秒行情与微秒当前时间比较造成的边界误拒绝。
- `CryptoPaymentRequestService::prepareAllocated()` 已接内部派生／行情／报价准备，冻结配置与来源，重试不再分配地址；仍保留 `preparing`，没有订阅就不发布支付要求。旧法币路由继续排除链上渠道。未接真实订阅、回调验签、核验／确认／补查、统一建单分支或订单付款通知；本地工具、独立取款及教程网页继续待实现，不能作为完整功能上线。
- 验证：最终使用 `php -d memory_limit=512M vendor/bin/phpunit --no-progress --colors=never --filter='Crypto|TatumReadClientTest|PaymentMethod|OrderCreateRetryMailTest|OrderCreationFailoverTest|PaymentRoutingTest|GatewayRefundChargebackTest|OrderSettlementBalanceTest|OrderAccountingRecoveryTest|OrderLifecycleTest|PaymentRiskPaidAtTest|CheckoutLinkTest'`，SQLite 内存库 **385 项、2,417 断言通过**。该集合较早一次在默认内存下也通过；最终复跑触及本机 128 MB 上限后，只将测试进程设为 512 MB 重跑通过，不修改应用内存配置。Pint dirty、文档相对链接及 `git diff --check` 通过。
- 未在业务库执行迁移或 Seeder，未改 `.env` 实际凭证，未增加依赖，未调用真实 Tatum 或发送交易，未跑全量测试／前端构建。当前只有 HTTP 模拟与 Livewire 服务端表单验证；尚无真实浏览器视觉验收、实际钱包恢复与 Tatum 账号权限验证。后续还必须检查专用分支及地址链上历史，不能把公钥格式或两个恢复地址比对当作全部链上能力验证。

## 2026-11-11：开始新版区块链收款基础开发（当前工作区，未提交）

- 用户已授权修改代码。新增两份前向迁移：为渠道／模板／订单增加默认 `fiat` 的支付类型，新增地址、请求、事件、资产余额与收入账本五表；数量采用 uint256 范围的规范整数字符串，不复用法币两位小数。
- 新增 `CryptoAmount`、资产精度注册表、`CryptoQuoteService`、`CryptoPaymentRequestService`、`CryptoBalanceService` 及模型／测试工厂。支持原始法币汇率、数量上浮、按同价折币的固定费、版本化取整、报价快照、永久地址与派生索引唯一、稳定事件身份、分笔累计与一次净额收入；异常、迟到、多付、未确认和重组转入不能自动入账。
- 当前为内部基础模块：不生成实际地址，不接原始 Tatum 回调，不发布可支付页面，不更新订单付款事实／通知。法币路由暂排除链上渠道，指定链上渠道及网关补建拒绝；法币资金服务在锁内拒绝链上订单，退款／拒付和争议同样保护，法币待办不为其创建。
- 更新架构、数据库、方案进度及 [D-33](decisions.md#d-33-新版区块链基础分阶段接入与精确账务)。保留上一轮未提交的测试流程文档。`crypto.quote_markup_percent`、报价时长及行情新鲜度必须显式配置，本次不写生产默认费率／时长，不创建或启用渠道。
- 验证：PHP 8.3.35，Laravel 12.69.3；SQLite `:memory:` 中新增测试及下单／退款／结算／账务恢复／路由／商户财务配置／生命周期／风控／公开收款页关联测试联跑 **232 项、1,505 断言通过**。命令：`php artisan test --compact --filter='CryptoQuoteTest|CryptoPaymentFoundationTest|OrderCreationFailoverTest|OrderCreateRetryMailTest|GatewayRefundChargebackTest|OrderSettlementBalanceTest|OrderAccountingRecoveryTest|PaymentRoutingTest|PaymentMethodFinancialContextTest|OrderLifecycleTest|PaymentRiskPaidAtTest|CheckoutLinkTest'`。`vendor/bin/pint --dirty --format agent` 和 `git diff --check` 通过。
- 未执行业务库迁移、真实 MySQL 并发／DDL 验证、全量测试、Tatum 订阅或真实转账；未改依赖或前端资源。后续必须完成公钥派生／计数器、Tatum 验签／核验／确认／补查／订阅生命周期、重新报价、可靠待办与订单编排、后台类型配置／付款页／统计／取款及本地工具，当前不能作为完整功能上线。

## 2026-11-11：补充开发完成后的分阶段测试与验收流程（仅文档）

- 在[区块链方案第 13.4 节](blockchain-payment-plan.md#134-开发完成后的测试与交付流程待执行)补充环境隔离、自动化／MySQL 回归、五类资产与三种法币报价、真实测试链收款、异常及订阅生命周期、人工取款、本地归集／后台教程、容量、主网小额及灰度流程。
- 明确各步骤的预期结果、脱敏验收记录模板和放行条件；实际测试类名、命令、阈值和结果在开发交付时补齐，未验证或环境阻塞不得标记通过。
- 本次仅更新方案及交接记录，未修改代码、配置、依赖或数据库，未执行业务测试、创建订阅或发送交易。验证文档相对链接、结构及 `git diff --check`。

## 2026-11-11：归集教程确定交付后台网页版本（仅需求文档）

- 在[方案第 10.5 节](blockchain-payment-plan.md)明确：管理后台提供独立“资金归集教程”网页，覆盖五类资产、测试／主网步骤、真实截图与版本、工具下载、授权范围内地址导出及异常恢复。
- [教程源文档](../doc/blockchain-local-sweep-guide.md)作为网页内容依据；页面只引导操作，钱包解锁、私钥使用和签名仍在本地工具完成。通用教程权限与地址导出权限分开，不能因能看教程而泄露共享钱包或其他商户资料。
- 保留现有未提交方案和教程。本次只更新需求与交接文档，未开发后台页面，未修改代码、依赖、配置或数据库；检查相对链接、文档结构和 `git diff --check`。

## 2026-11-11：明确即时订阅期限、退订与付款链接恢复（仅文档）

- 扩展[区块链方案第 6.6 节](blockchain-payment-plan.md)：分开定义报价、即时订阅和确认等待期，保存监控代次／到期快照；后台到期调用 Tatum 取消接口，失败重试且不取消地址永久绑定与后台发现。
- 付款链接重开先补查空档，再按状态复用订阅、恢复原有效报价的订阅，或明确生成新报价／新地址；付足、确认中、迟到款和已取消订单分别处理，不因访问自动复活过期报价。
- 补充 H0/H1/H2 检查点重叠补查、分页完整性、冷热交接、并发退订／恢复、防刷及重复入账保护。客户不重开页面时也通过后台发现迟到款；短期退订重建的实际计费仍待确认。
- 增加对应测试要求；保留已有未提交文档与教程。本次只修改方案和交接记录，未改代码、配置或数据库，未创建／取消真实订阅或执行转账。验证相对链接、表格、JSON、文档结构与 `git diff --check`。

## 2026-11-11：补充逐钱包测试与 Tatum 测试链监听矩阵（仅文档）

- 扩展[方案测试章节](blockchain-payment-plan.md)：区分 RPC、Notifications、Data 和 Wallet SDK，记录官方列出的 Bitcoin Testnet、Litecoin Testnet、Sepolia、Shasta 通知能力，说明 Sepolia 内部交易通知缺口以及 Testnet4／Signet RPC 不等于通知覆盖。
- 补充 `GET /v4/subscription/chains` 能力发现、账号实际订阅验证、真实测试币触发回调、HMAC、确认、补扫、冷热交接和测试证据要求。测试配置／账本独立，测试代币不视为真实 USDT。
- [本地归集教程](../doc/blockchain-local-sweep-guide.md) 分别增加五类资产的测试步骤与通过条件，包含补 Gas／TRX、失败、中断恢复及平台账务核对。
- 保留已有未提交文档修改；本次未改代码或数据库，未调用凭证 API、开通订阅或发送测试交易。仅核对官方资料并验证文档链接、结构、JSON 与格式；全部资金测试仍待实现后执行。

## 2026-11-11：区块链方案确定使用 Tatum，补齐本地归集教程（仅文档，待实施）

- 更新[收款方案](blockchain-payment-plan.md)：第一版由 Tatum 提供 RPC、通知、历史／内部交易及币价数据，不自建四链节点，不启用 Tatum 远程签名、KMS、MPC 钱包或 Gas Pump。业务账本、地址分配、报价上浮与人工取款审核仍由系统管理。
- 补充 Tatum HMAC 兼容规则、事件规范化、冷热监听交接、订阅 Credits 监控和平台／本地凭证隔离；不承诺固定月费，不以删除订阅代替迟到款识别。
- 新增[本地归集操作教程](../doc/blockchain-local-sweep-guide.md)，分别说明 BTC、LTC、ETH、USDT-ERC20、USDT-TRC20 的操作、手续费准备、结果核对及异常恢复。清楚标明工具尚未实现，菜单为设计名称，截图、版本和逐链实测仍是交付要求。
- 本次仅修改文档，未改业务代码、依赖、配置或数据库，未购买套餐、申请订阅或执行资金转账。验证文档相对链接、JSON 示例、公式示例与 `git diff --check`，不运行支付或业务测试。

## 2026-11-11：整理新版区块链收款设计（仅文档，待实施）

- 按讨论整理 [区块链收款与本地归集方案](blockchain-payment-plan.md)：五类资产、一单一地址、模板 JSON、原始法币汇率与虚拟币数量上浮、独立净额账本、服务费线下缴纳、人工取款审核／核销、本地签名归集与链上增量监听。
- 最终口径不按钱包模式区分入账；报价上浮归商户，仅扣约定交易服务费，法币资金隔离。保留支付方式原有归属／授权和地址永久绑定，不在服务器保存签名密钥或执行归集／出款。
- 文档区分已确认业务规则与未验证的供应商、派生兼容性、精度、确认策略及本地工具选型；登记数据库说明中残留的旧加密 `pay_url` 描述，未恢复已移除逻辑。
- 本次仅新增方案及交接记录，不修改业务代码、配置、依赖或数据库。验证范围为文档相对链接、代码引用与 `git diff --check`；不运行支付、邮件、迁移或业务测试。文档中的测试清单是未来验收要求，不代表已执行。

## 2026-11-12：订单详情按结算单状态显示结算时间或划转结果

- 结算单为待结算时，金额区显示计划结算时间 `due_at`，不再渲染结算信息表。已结算才显示划入可提现、保证金和实际结算时间；有保证金冻结记录才显示释放时间。等待发货、已取消或没有结算单时，这两处都不显示。
- 影响订单详情页和中英文结算信息文案。「可用余额」改为「结算到可提现」。
- 验证：`php artisan test --compact tests/Feature/Filament/OrderAmountInfoTest.php` 7 项通过（77 断言）。未在浏览器打开后台详情页。

## 2026-11-11：收款页按支付插件规则拦截邮箱

- 收款页邮箱改为与支付插件 WordPress `is_email()` 相同的格式校验。点付款时停在当前页；请求到达服务器后、写入订单前再查一次。不查域名能否收信。商户 API 下单仍用原来的邮箱格式规则。
- 影响收款页模板、`CheckoutEmail`、下单请求、英文收款文案和 [收款链接手册](../doc/checkout-link.md)。
- 验证：`node --test tests/JavaScript/checkout-email.test.mjs` 3 项通过；收款页拒绝插件不接受的邮箱的 PHPUnit 1 项通过。未在浏览器里对真实收款页点击付款。

## 2026-11-11：配了 Google Maps Key 的收款页在付款前核对地址

- 收款链接填了 Google Maps 浏览器 Key 时，客户仍可手填地址，也可点建议。点付款前由浏览器里的 Google 地理编码核对：结果须包含街道且国家与所选国家一致，模糊匹配或只有城市、国家时停在当前页。不新增服务器 Key，不保存 `place_id`。没配 Key 的链接仍用国家、省州、城市联动。绕过页面的请求仍只做必填和省州格式校验。
- 影响收款页模板、英文收款文案和 [收款链接手册](../doc/checkout-link.md)。手册写明这把浏览器 Key 的项目需启用 Maps JavaScript API、Places API 和 Geocoding API，Key 的 API 限制包含这三项。
- 验证：`node --test tests/JavaScript/checkout-autocomplete.test.mjs` 22 项通过；收款页 Google Key 相关 PHPUnit 2 项通过（15 断言）。未在浏览器对真实 Google 接口做端到端核对。

## 2026-11-11：收紧支付方式管理员边界与编辑授权（当前工作区，未提交）

- 按用户要求，商户级管理员仅可见自己系统渠道与名下商户自有渠道；已授权但归属他人的系统渠道不再出现在管理员列表，商户财务筛选也不能绕过。普通商户的已授权渠道使用语义保持，历史跨管理员关系不批量删除。
- 双向关联新增分配均经 `MerchantPaymentMethod` 校验管理员边界，超管代操作不能跨商户级管理员分配。支付方式编辑页移除更改归属入口，固定已有商户归属、忽略伪造归属字段，顶部显示归属管理员。旧内部转交服务拒绝会使现有授权跨管理员的转交。
- 编辑页新增“授权商户”双栏点选面板；按用户后续澄清，面板常驻于“所属商户”选择框下，不使用弹窗。仅未设置所属商户的系统级支付方式显示，商户自有支付方式隐藏。按名称/ID 搜索、逐项即时保存，不提交主表单。新授权沿用商户默认财务初始化、已有独立值不覆盖；明确撤销清理分配、该商户含软删除支付组引用及独立配置，重新授权按最新已保存默认值初始化。替代旧支付方式编辑页撤销后保留配置的行为。
- 新增备注（最多 5,000 字符）及迁移 `2026_11_11_120955_add_remark_to_payment_methods_table`。已仅对本机 MySQL `order_system` 执行此迁移并核验可空 `TEXT` 字段；没有执行其他待运行迁移，不改历史订单或账务。影响 Resource/编辑页、模型、分配/归属服务、中英文文案、新授权视图和相关测试。依据见 [D-32](decisions.md#d-32-支付方式管理员边界与点选授权)。
- 验证：相关 PHPUnit 200 项通过（1,475 断言），Pint、`git diff --check` 通过。默认 128 MB 全量进程在日志插件解析处内存不足；改用测试进程 512 MB 后运行到采购测试时主动停止，未完成全量。期间出现的 5 项失败（商户域名越权断言、两项物流详情展示、两项采购详情展示）均在 `/tmp` 隔离的原始 HEAD、相同 `zh_CN` 环境中复现，未在本次扩大修复。前端 `npm run build` 被本机 Node 20.1.0 缺失 `libicui18n.72.dylib` 阻塞，未改系统 Node 或依赖。

## 2026-11-10：移除区块链收款，回滚原方案（当前工作区，未提交）

- 按用户要求撤下现有 USDT / Tron / Tatum 工作流，等待重新设计。删除链适配器、报价及订阅服务、回调入口、付款页、过期命令、专用测试和配置；清除建单、模型、后台表单、配置同步及金额展示中的专用分支。普通支付继续复用原网关、账务和通知链路，折算金额模型与显示恢复两位小数。
- 在本机 MySQL `order_system` 核查：回滚前共 9,685 笔订单，无链上订单、无非零千分位金额，USDT 模板下无支付渠道。明确限定第 80 批及三个文件执行 `migrate:rollback`，依次回滚金额精度、稳定币配置、订单链上字段/索引及 USDT 模板；完成后删除这三个原迁移文件，后续安装不会重新启用。未回滚其他批次或执行全库重建，未修改余额或金融台账。
- 回滚后核验：订单仍为 9,685 笔，`converted_amount` 为 `decimal(15,2)`；链上字段、加密配置/模板、第 80 批迁移记录均无残留。本地 `.env` 没有相关环境变量。移除 `doc/crypto-payment.md` 并更新架构、数据库及入口文档；[D-31](decisions.md#d-31-crypto-payment-amount-mutex) 标记撤销，历史实现保留在 Git 历史中。
- 验证：SQLite 内存库的普通下单/幂等重试、手续费精度、付款页、收款链接、网关回调路由、退款拒付/生命周期、订单筛选和金额展示、支付渠道权限/分配、支付组和静态演示等 248 项测试通过（1,788 断言）。新增普通付款页回归、旧回调 404 检查，更新两位小数展示测试。Pint、21 个 PHP 文件语法、文档相对链接和 `git diff --check` 通过；路由与命令清单无旧链上入口。
- 遗留：`npm run build` 在启动阶段被本机 Node 20.1.0 缺少 `libicui18n.72.dylib` 阻塞，未进入编译；本次无 JS/CSS 源码改动。未调用真实外部 API、修改 Tatum 端订阅或部署到远端环境。其他环境若已应用旧迁移，需在部署删除迁移文件的代码前，先核查关联数据并定向回滚这三个旧迁移。

## 2026-11-10：支付回调被状态机拦截后主动补查（当前工作区，未提交）

- 修复先收到 `failed`、再收到 `paid` 回调时支付成功事实被终态保护拦截的问题。当前网关尝试的回调被保护、冲突或过期校验拒绝后，在事务释放行锁后主动查询一次，复用 `queryAndApply()` 落地查询结果及记账、通知。查询仍被拦截时不递归，查询失败向上传播，让插件重试回调。
- 保留旧网关尝试过滤、查询版本竞争校验、时间顺序保护和首次入账/通知幂等。正常重复回调不补查；不自动扫描修复历史已遗漏订单。
- 影响 `OrderPaymentStatusService`、`OrderPaymentStatusQueryTest`、`OrderLifecycleTest` 和 [architecture.md](architecture.md)。无需数据库迁移。
- 验证：SQLite 内存库联跑 `OrderPaymentStatusQueryTest`、`OrderLifecycleTest`、`GatewayOrderReferenceTest`、`GatewayRefundChargebackTest`、`PaymentGatewayWebhookRoutingTest`、`SyncPendingOrderStatusesTest`，86 项、709 断言通过；Pint 和 `git diff --check` 通过。外部请求使用 HTTP fake，未调用真实网关或修改业务库。

## 2026-11-10：收款链接表单改为双栏并锁定商户

- 创建/编辑页去掉展示型字段说明。宽屏左栏是基本信息，右栏是支付组点选、金额币种和商品明细。
- 支付组不再用两个下拉。双栏点选，已选组里指定一个默认组。只选默认组时 `payment_group_ids` 仍为空；选多个时默认写入 `payment_group_id`，其余写入 `payment_group_ids`。落地页选组规则不变。
- 编辑页不能改所属商户。保存丢掉提交的 `merchant_id`，模型更新时拒绝变更。
- 影响 `CheckoutLinkResource`、`CheckoutLinkGroupSelection`、中英文文案和收款链接手册。
- 已删除的支付组如果还在已选列表里，会显示在右侧并标成已删除，移出后才能保存。不再把这种组藏起来后报「不属于该商户」。
- 验证：SQLite 内存库 `CheckoutLinkFormTest` 21 项、120 断言通过。Pint 通过。未在业务库改数据。

## 2026-11-10：商户服务配置可修改时区

- 服务配置页增加独立时区区块。能打开该页的用户可保存当前所选商户的 `merchants.timezone`；留空回退系统时区。保存不改物流或 Telegram，切换商户重新加载时区。
- 影响 `ServiceSettings`、页面模板、中英文文案和 [architecture.md](architecture.md)。统计与风控仍用系统时区。
- 验证：SQLite 内存库 `ServiceSettingsTest` 22 项、144 断言通过。Pint 通过。未在业务库执行。

## 2026-11-10：超级管理员可查看并恢复已删除支付方式（当前工作区，未提交）

- 支付方式列表只给超级管理员增加「已删除记录」筛选，默认仍不显示软删除渠道。筛选为包含已删除或仅已删除时显示删除时间。已删除行只保留恢复，编辑、删除、复制和同步商品不可用。
- 恢复只清除 `deleted_at`，启用状态、商户分配和支付组引用保持原样。`method_code` 被其他未删除渠道占用时改为 `_recover`、`_recover2`……（最长 50，过长时保留后缀并从原代码前面截断），成功提示写出新代码。只出现在其他已删除记录上的代码可以继续使用。商户级管理员和商户用户没有该筛选，也不能恢复。
- 影响 `PaymentMethodResource`、中英文文案和 [architecture.md](architecture.md)。新增 `PaymentMethodRestoreTest`。
- 验证：SQLite 内存库 `PaymentMethodRestoreTest` 6 项、74 断言通过；与支付方式归属、财务上下文和失败阈值列表联跑共 58 项、487 断言通过。Pint 与 `git diff --check` 通过。未在业务库执行，未调用外部接口。

## 2026-11-09：订单详情金额信息按角色展示（当前工作区，未提交）

- 后台订单详情的结算模式、结算状态移入「金额信息」。详情页模式文案为「立即结算 / 发货结算」，商户设置页仍用「支付后起算 / 上传物流单结算」。没有模式快照时显示空占位。
- 商户只看结算模式、结算状态、加粗的原始交易金额和实际到账金额。超级管理员和系统级商户管理员额外看折算 USD、汇率、汇损和手续费；汇损不再仅限超级管理员。计划结算时间和实际结算时间仍留在「订单信息」。观察者详情未改。
- 影响 `ViewOrder` 与中英文文案。`OrderAmountInfoTest` 覆盖商户隐藏、两类平台账号可见，以及空结算模式。
- 金额信息内增加结算信息表，管理员和商户都能看到保证金、结算到可提现、结算时间和保证金释放时间。实际汇率只保留四位小数并用红色显示，原始汇率以灰色删除线跟在同一行；不再单独列出原始汇率字段。
- 订单详情的客户、地址和物流收在同一个「客户与物流」面板里，不再套子面板。三块用加粗标题和虚线分开。客户和地址用常规字段格，标签在上、内容在下。物流信息展示主题色运单号、承运商和「查看」链接，以及发货时间、同步状态、操作人。订单开启物流追踪时另显示驱动、状态、最新轨迹、异常和投递时间。商户网站回传只在这里显示状态、次数、时间和失败原因；逐次回传记录放在详情页最下方的新 tab。观察者详情未改。

## 2026-11-06：静态演示路由缺失时保护后台页面（当前工作区，未提交）

- 收到服务器 `Route [showcase.merchant-admin] not defined` 报错；当前源码 `routes/web.php` 与本地 `route:list` 均有该路由，推测服务器路由缓存滞后或部署文件不完整，尚未核验服务器实际状态。
- `StaticConfigShowcaseAction` 在路由缺失时隐藏演示按钮并跳过 URL 生成，避免可选演示入口使入驻、商户配置及支付方式页面报 500；路由存在时保留原权限与当前域名链接。恢复演示功能仍需在服务器确认代码完整后运行 `php artisan route:cache` 刷新路由缓存。
- 新增三个页面的缺路由回归测试，修改前均复现同类异常；修改后 `StaticConfigShowcaseTest` 共 13 项、73 断言通过。Pint 与 `git diff --check` 通过；未操作远端服务器。

## 2026-11-06：商品名称按进货单选品延迟翻译（当前工作区，未提交）

- 商品同步不再调用百度翻译，保留原名称不变的已有译名；原名称发生变化时清除旧译名，避免进货单复用过时名称。商品及变体的同步、清理规则不变。
- `PurchaseOrderService` 先选品，再通过新 `ProductNameTranslationService` 仅翻译本次选中的缺失译名并存入 `site_products.name_translated`，供后续生成复用；外部调用放在进货单写入事务外，不因写入重试重复选品或翻译。保留百度令牌缓存、失效刷新一次及调用间隔；缺少凭证或翻译失败时回退原名称，已有进货单快照不变。
- 影响两个原服务、新翻译服务、翻译回归测试及 [architecture.md](architecture.md)。无需新增数据库迁移。SQLite 内存库的翻译回归、`PurchaseOrderTest`、`PurchaseOrderPerksTest` 及支付方式进货单组件测试共 52 项通过（360 断言）；Pint 与 `git diff --check` 通过。外部请求使用 HTTP fake，未调用真实翻译或电商 API。

## 2026-11-06：支付方式展示名称（当前工作区，未提交）

- 新增 `payment_methods.display_name`，创建/编辑支付方式可单独填写，原 `method_name` 标签改为“名称”。商户交易列表及支付方式筛选优先显示展示名称，未填时回退原名称；平台管理员仍看到原名称，观察者页面沿用原逻辑。
- 影响 `PaymentMethod`、`PaymentMethodResource`、`OrderResource`、中英文文案及新增迁移；保留渠道代码、租户隔离与共享渠道授权，不修改订单快照。数据库口径见 [database.md](database.md)。
- 验证：SQLite 内存库联跑新增展示名称、订单列表筛选、支付方式归属权限及物流模板测试，61 项通过，1 项既有金额精度断言失败（预期 `107.80`、实际 `107.800`）；替换为 HEAD 的 `OrderResource` 单独复测仍复现该失败。本次未调整金额逻辑。Pint 与 `git diff --check` 通过；新增迁移尚未在业务库执行，未验证 MySQL 实际迁移。

## 2026-11-06：净入账保留两位小数

- 按用户要求，净额不再向下取整到整数美元。百分比手续费与净额保留两位小数，千分位直接舍去，不四舍五入。例如 100 美元、2.5% 加 0.30 美元手续费的净额为 97.20；1.235% 的百分比手续费由 1.235 记为 1.23。手续费超过成交额仍拒单，净额为 0.48 美元的订单可以创建。历史快照不重算。见 [D-30](decisions.md#d-30-净入账保留两位小数并舍去千分位)。
- 影响 `Money::truncate()`、`OrderCreationService::financialSnapshot()` 及原整数取整测试。架构与数据库口径已同步。SQLite 内存库 `SettlementAmountPrecisionTest` 4 项通过；既有 2.5123% 快照订单仍为手续费 251.23、净额 9748.47。未改历史订单。


## 2026-11-06：订单结算阶段、完成后售后与状态统一推导（当前工作区，未提交）

- 按用户确认的方案，将支付后起算改为“支付成功 → 待结算 → 实际结算完成”，发货后起算为“支付成功 → 待发货 → 首次有效物流起算/已发货 → 实际结算完成”；数据库模式值不变。结算余额划转、结算记录与正常订单完成在同一事务落地；0 天可以同次完成。保证金释放独立，部分退款主状态不被结算覆盖。
- 新增 `OrderLifecycleService` 统一推导主状态；已完成不阻止争议、退款或拒付。人工审核放宽合理来源，关闭后按结算/物流/售后事实恢复，活动审核及未结清反向资金独立阻止结算/释放。保留原周期、账务快照、唯一流水、部分退款后拒付人工核对及商户优先锁序；移除人工直接标记完成。
- 新增网关状态、时间、本地版本及正常阶段字段，以及 `order_gateway_status_events` 接收审计；只保存标准化白名单摘要。网关回调与主动查询保留当前尝试引用及重复/乱序保护，查询 `paid` 不再抹掉已结算、售后或人工审核事实。[D-29](decisions.md#d-29-订单主状态由结算与售后事实统一推导) 记录对 D-18 的替代关系。
- 后台拆分主状态/真实结算/物流及反向记账筛选，完成后可补录物流但不倒退；导入、未发货提醒、观察者、状态颜色和中英文文案同步。API 创建/查询/上传物流保留旧 `status` 的待结算→`paid` 映射，新增 `order_status/settlement_status/shipping_status`；首次支付通知固定 `paid`，付款提醒、广告转化不因完成或恢复重复触发。[架构](architecture.md)、[数据库](database.md)、[API 手册](../doc/api.md) 与在线中英文接口说明同步。
- 可靠性补充：首次商户通知和广告转化尝试与支付事实同事务保存，提交后派发，避免通知创建失败但支付状态已提交导致重试漏通知；历史待支付订单本次首次确认收款可经可靠待办补偿原即时入账，不补造既有历史收入。本地已标反向但无网关新字段/待办的旧单同样按本金证据阻止保证金释放。
- 历史保护：不在迁移中批量改状态、重建周期、全量查网关或重记资金；`settlement_mode=NULL` 继续旧账务，旧人工完成可通过后续事件正常阶段快照恢复。历史被吞的售后回调需独立对账，不能凭本地状态自动补扣。
- 基线核验：将 HEAD `4e9a9fd` 独立归档到临时目录，不复制 `.env`，复用依赖但重映射 Composer 优化 classmap/PSR-4，并用反射确认应用类来自归档。使用相同 SQLite `:memory:`、独立测试密钥及 `zh_CN` 环境，HEAD 与当前工作区的 `MerchantDomainResourceTest`、`PurchaseOrderDetailsTest`、`SettlementAmountFloorTest` 均为 31 项、167 断言，复现相同 1 错误/5 失败：跨商户域名未抛预期异常、采购详情模板名和价格输出断言不符、缺少 `App\Support\Money`、净额取整及最低金额异常不符。这六项已证实在 HEAD 存在，本次未修改这些无关业务。
- 验证：显式 SQLite `:memory:`、清空 `DB_URL`、使用独立配置缓存路径。全量联跑曾执行 1220 项（9700 断言），剩余 1 错误/5 失败均由上述 HEAD 基线复现；后续补齐通知事务及旧反向资金保护回归，最终仅排除这六个失败用例，执行 1219 项、9718 断言，其中 **1215 项通过、4 项跳过**（四项需 MySQL 的并发测试另跑）。独立随机 MySQL 测试库的并发专项 **4 项/132 断言**、迁移升级及审计回滚保护 **17 项/292 断言**全部通过，结束后测试库已删除。
- `vendor/bin/pint --dirty --format agent`、52 个改动 PHP 文件语法、相对链接和 `git diff --check` 通过；`npm run build` 成功，现有 Node 20.1.0 低于 Vite 声明版本但构建完成，未升级依赖。未调用真实支付/物流/Telegram API，未执行业务库迁移、提交或部署；上线须先执行新增迁移并重启队列进程。时间冲突及查询并发冲突保留接收审计，由后台“查询最新状态”核对，不会自动全量查网关。

## 2026-11-06：静态配置演示入口与权限（当前工作区，未提交）

- `/showcase` 改为受控路由，页面移出 `public/`。平台管理员（超管）和商户级管理员可看全部演示；商户管理员和支付通道管理员只看支付方式配置（账号与所属商户启用，且为该商户名下对应默认角色）。单独授予支付方式权限不放行。未登录或无权 403。页头入口挂在入驻向导、商户创建/编辑；支付方式演示入口只在支付方式列表页。
- 验证见 `tests/Feature/StaticConfigShowcaseTest.php`。

## 2026-11-05：加密收款文档收口

- 历史实现曾整理建单/付款页/webhook/过期调用链；2026-11-10 按用户要求移除实现与方案文档，见 [D-31](decisions.md#d-31-crypto-payment-amount-mutex)。
- Registry **仅挂载 Tron USDT**。`EthereumChainAdapter` / `BitcoinChainAdapter` 已入库未注册（`f553f47`）。

## 2026-11-04：订单 Telegram 通知统一摘要与审核开立提醒（当前工作区，未提交）

- 按用户要求，订单相关 Telegram 消息统一附系统订单号、商户订单号、三方交易号、支付方式名称、付款时间及原币实际交易金额。`OrderTelegramSummary` 读取 `transaction_id`、系统时区 `paid_at`、`currency`/`amount`，不混用 WordPress 订单号、折算金额或折扣前金额；支付方式名称限定商户可见范围，兼容软删除及无渠道 ID 的历史订单。空值和中英文文案统一处理，动态字段限长并 HTML 转义。
- 覆盖指定渠道建单/付款、网关争议/退款/拒付、记账失败/金额不符、审核期间状态提示、支付链接创建失败、物流异常、审核到期、未发货和商户物流回传失败等现有订单通知。`OrderDisputeService::open()` 成功后在提交时派发 `OrderDisputeOpened`，既有队列订阅器通知订单商户；回滚不发，通知异常不改变冻结结果。现有机器人启用、限流及调度去重规则保留；没有新增审核回复/关闭或普通订单付款通知触发条件。
- 共享渠道禁用广播只给触发订单商户附完整摘要，其他商户保留渠道级告警。下单前无可用渠道时透传可得的商户订单号和原币金额，不提前建单；文件导入等批次通知仍为汇总类型。未发货不再只列前 20 笔，而是按完整区块拆成最多 4000 字符消息；物流回传失败保持最多 5 笔并按长度进一步拆分。批量摘要每商户查询一次渠道名称，避免逐单查询。
- 影响公共摘要、事件/订阅器、支付/争议/物流 Service、未发货命令及中英文文案；退款/拒付旧提示“未自动扣款”同步改为已尝试记账并要求核对台账，符合当前自动记账行为。架构说明已同步。
- 验证：显式使用 SQLite `:memory:` 且清空 `DB_URL`，17 个相关测试文件 **247 项通过（1902 断言）**，覆盖通知字段、原币口径、时区、回滚/发送异常、商户隔离、汇总长度与批量查询、原下单/账务链路；`vendor/bin/pint --dirty --format agent`、事件订阅查询和 `git diff --check` 通过。未连接生产库、调用真实 Telegram 或部署；没有新增迁移。上线须重启队列 Worker 以加载新订阅器行为。

## 2026-11-04：支付组内渠道常驻双栏与权重直接编辑（当前工作区，未提交）

- 按用户要求，创建和编辑支付组共用未加入/已加入双栏面板。按后续排版反馈改为紧凑行：名称/编码、固定宽度权重、移出图标对齐，编辑权重仅在改变后失焦/回车自动保存，错误显示在对应行，去掉逐行保存按钮。支持搜索、数量及状态；编辑下方保留当天成交、笔数、负载率与候选序快照，已入组软删渠道仍可移出。
- 新增 `PaymentGroupMethodService`，以最新用户启用状态、支付组管理权限、组和商户归属校验独立组件及写入；候选复用 `forMerchant()` 包含商户自有及已授权系统渠道，不使用商户授权弹窗的管理员 owner 筛选。写入先锁商户、组和渠道，新增默认权重 100，重复加入不覆盖权重；权重校验 1–2,147,483,647 整数。仅修改组内 Pivot，不撤销商户授权、不删除独立财务配置或改变其他组。
- 编辑页不构建主表单的渠道 relationship 字段，避免保存基本信息重置即时结果与权重。创建页改用 `ViewField` 暂存 `[{id,priority}]`，选商户后加载其可用渠道，切商户由服务端清空旧选择和权重并重建面板。提交时 `createGroup()` 锁商户并重新验证操作者、商户范围、渠道授权/软删、列表形状、唯一 ID 和权重，组及所有成员在同一事务写入；未提交不创建任何组或 Pivot，非法选择整体拒绝。
- 按用户明确要求，支付组创建后禁止转移商户：编辑字段禁用，事务内校验篡改并拒绝整次保存，`PaymentGroup::updating` 拒绝模型实例更改 `merchant_id`，超管也不例外。移除中间实现的转移清组分支及初始商户追踪，原成员和权重保持。渠道操作和普通父保存仍刷新关系表及负载缓存。
- 影响支付组 Resource、创建/编辑页、模型、关系管理器、新 Service、共用面板模板及中英文文案，新增行为测试并同步架构、数据库生命周期和 [D-28](decisions.md#d-28-支付组内支付方式常驻双栏管理)。SQLite 内存库的创建候选/暂存/自定义权重/原子校验、组内管理、禁止转移、负载快照和支付路由共 **56 项通过（303 断言）**。补齐非法权重改回原值后的行内错误清除；成员变化按列表哈希重建 Alpine 计数，搜索状态保留在外层，避免空态/数量滞后。Pint dirty、PHP 语法、相对链接与 `git diff --check` 通过；`npm run build` 成功（Node 20.1.0 低于 Vite 声明要求，构建仍完成）。Chrome 独立创建页已验证未选商户提示、选择后加载、暂存加入/移出及紧凑权重行布局，没有提交创建或修改已有组；未新增迁移、调用真实外部 API 或改路由算法，MySQL 实际并发锁未压测。

## 2026-11-04：商户编辑页集中授权支付渠道（当前工作区，未提交）

- 按用户要求，在商户编辑页顶部新增“授权支付渠道”，弹窗按未授权/已授权双栏显示系统渠道，支持名称/编码搜索、数量和停用状态。逐项点击即时保存并移动，不提交主表单未保存的资料或财务默认值；授权变更后刷新独立财务配置表。
- 新增 `MerchantPaymentMethodAssignmentService`，每次重读操作者状态、商户/渠道管理权限及商户当前归属。按用户最终澄清，可调整的系统渠道归属以商户已保存的所属管理员为准，超管代管商户也读取该管理员渠道；平台直管商户沿用当前超管渠道。本商户自有支付方式无需 Pivot 授权，固定显示在右侧并禁止变更。范围外系统渠道、其他商户自有渠道隐藏，已有隐藏授权保留。此要求替代此前按当前登录管理员筛选的中间实现，支付方式 Resource 原有权限保持原样。直接伪造 Livewire 方法调用、打开页面后商户/渠道归属或权限变化均重新拦截。
- 授权在事务内先锁商户再锁渠道，复用 Pivot 的财务配置初始化。按用户后续反馈，在商户编辑弹窗取消时同时删除该商户与渠道的独立财务配置，并清理分配和当前商户支付组（含软删组）引用；重新授权复制商户最新已保存的默认值，不恢复旧组引用。保留其他商户及该商户其他渠道的配置，不调用网关或改变账务，无需新增迁移。该规则仅落在此弹窗 Service 的明确取消分支；旧支付方式编辑页和直接 Pivot 解除关系继续保留配置，避免系统转商户自有时误删有效费率，不批量清理历史残留。
- 影响商户编辑页、财务配置关系管理器、新 Service、弹窗模板、中英文文案和授权测试；同步架构、数据库配置生命周期与 [D-27](decisions.md#d-27-商户编辑页集中授权系统支付渠道)。按最终规则，SQLite 内存库的授权、分配默认财务配置及商户编辑权限测试共 **58 项通过（291 断言）**，其中授权测试 **22 项、142 断言**；覆盖超管代管商户渠道范围、自有渠道不可撤销、商户转交、取消删除配置并刷新表格、重新授权使用最新默认值、重复取消清理残留及其他配置隔离。Pint dirty、PHP 语法、相对链接与 `git diff --check` 通过；初版前端构建成功（提示 Node 20.1.0 低于 Vite 声明要求），本轮未改构建资源。未修改真实商户授权、执行实际数据库迁移或外部请求；MySQL 实际并发锁与真实浏览器点击未验证（浏览器访问宿主不可用）。

## 2026-11-04：物流异常状态、可配置时效、换号清理与 Telegram 提醒（当前工作区，未提交）

- 按用户要求，将 `Exception`、`DeliveryFailure`、`Expired` 统一纳入物流异常标记、红色和筛选。时间异常读取系统配置 `logistics_tracking.stale_days` / `logistics_tracking.no_delivery_days`（默认 5 / 15，限 1–3650 整数天）；无事件从发货时间计算，满阈值判异。扫描补扫供应商异常和已有异常，支持放宽阈值后恢复；保留原订单快照与状态范围、游标分批及首次异常边沿主动查询。
- 更换运单号清除旧 Provider 注册、承运商、状态、事件、签收、查询、错误和异常字段，同号保留。注册结果条件写回、轨迹更新在商户/原运单号限定的行锁内重验，避免旧号迟到注册使新号跳过注册，或旧查询污染新号。订单业务状态及资金不变。
- 正常→异常在提交后派发标量快照事件，独立 `SendLogisticsAnomalyNotification` 队列监听器向订单商户 Bot 提醒，同一持续异常不重复派发，恢复后再次异常可再提醒。消息使用触发时阈值并截断、HTML 转义；无可用 Bot 跳过，限流或发送失败每 60 秒重试，最长 24 小时，不影响物流保存。
- 新增配置数据迁移 `2026_11_04_094301_add_logistics_anomaly_thresholds_to_system_configs` 与专用 Seeder，仅补缺、不覆盖已保存值，回滚保留配置。影响轨迹 Service、扫描命令、物流模型、后台配置和原因展示、双语文案、事件/监听器与测试；同步架构、数据库说明和 [D-26](decisions.md#d-26-物流异常统一判定可配置阈值与商户提醒)。
- 验证：SQLite 内存库中，物流轨迹/异常/换号、配置授权/校验/缓存、Telegram 接线/商户隔离/限流重试、物流导入/录入、商户回传及相邻系统配置共 **192 项通过（1276 断言）**。初次 Artisan 联跑因默认 128 MB 内存上限在 XLSX 相关路径退出；改用 `php -d memory_limit=512M vendor/bin/phpunit` 单次进程执行后通过，未修改项目内存配置。Pint dirty、PHP 语法、文档本地链接和 `git diff --check` 通过。所有外呼均模拟，未执行业务库迁移、真实物流/Telegram 请求或部署；MySQL 实际并发锁未压测。部署需执行本次新增配置迁移。

## 2026-11-03：人工重新启用渠道时重置连续失败计数（当前工作区，未提交）

- 按用户补充要求，人工核验后通过 `PaymentMethod` 模型将 `is_active` 从 false 改为 true 时，同次保存自动将 `consecutive_failed_times` 清零，开始新一轮计数。普通编辑未改变启用状态及新建不误清；运行中的成功/失败记录仍通过 `PaymentMethodFailureService` 的 `saveQuietly()` 更新，不触发该模型事件。
- 影响渠道模型、支付方式编辑页和相关回归测试。编辑页记录初始启用状态，仅提交主动修改的状态；保存时在事务内锁定并重新读取渠道，保存后同步表单状态，避免旧页面误启用已自动停用的渠道，或另一管理员重复启用时清掉新失败。同步架构、数据库上线说明及 [D-25](decisions.md#d-25-渠道连续建单失败达到阈值自动停用)，不另增决策编号或迁移。首次上线仍执行 `2026_11_03_223806_add_failure_limits_to_payment_methods_table`，该迁移同时补缺默认配置；已执行的环境只需部署本次代码。`PaymentFailureSettingsSeeder` 可安全重跑但并非必需，不重跑完整配置 Seeder 或批量清空其他渠道计数。
- 验证：SQLite 内存库中，阈值配置、建单失败、人工重新启用、旧页面及重复启用保护、渠道归属权限、财务上下文与商户独立财务配置共 **99 项通过（759 断言）**。Pint（仅本轮修改的 PHP 文件）、文档本地链接和 `git diff --check` 通过。未验证 MySQL 实际并发锁，未执行业务库迁移、人工启用或真实外部请求。

## 2026-11-03：渠道连续建单失败达到阈值自动停用（当前工作区，未提交）

- 按用户要求新增 `payment.max_failed_times` 系统阈值，默认 5；渠道 `max_failed_times` 留空动态继承，可单独设置大于等于 1 的整数。新增持久化 `consecutive_failed_times`，按渠道 ID 跨商户累计，复制渠道从 0 开始；后台风控区支持阈值输入和动态默认值提示，列表提供默认隐藏的只读计数列。
- `OrderCreationService::createPayment()` 调用新 `PaymentMethodFailureService` 记录最终网关建单或明确的商品准备失败，每次调用最多计一次，内部 HTTP 连接重试不重复计数。有效 `pay_url` 成功保存才清零；幂等直接返回、金额/授权校验、风控拒绝不计也不清，客户后续支付失败及直接调用底层网关客户端的工具操作不计。事务内先锁原订单再锁渠道，限定原商户、渠道与远端引用；已收款、已有链接或已离开可建单状态的失败结果不增加次数。
- 达到有效阈值自动停用 `is_active`，保留失败立即返回及后续原渠道重试规则，不自动换通道或重新启用；成功清零也不启用。仅在启用转停用时，在事务后通过原 `TelegramNotificationService` 通知原订单商户和渠道全部关联商户（共享分配去重），未配置/未启用机器人及限流沿用原服务，通知异常不覆盖建单失败；原有逐次网关失败队列提醒保留。
- 影响渠道模型/后台/中英文文案、统一建单服务、新失败统计 Service、迁移 `2026_11_03_223806_add_failure_limits_to_payment_methods_table`、专用 `PaymentFailureSettingsSeeder` 及相关测试；同步架构、数据库说明和 [D-25](decisions.md#d-25-渠道连续建单失败达到阈值自动停用)。迁移及专用 Seeder 仅补缺系统配置，`SystemConfigSeeder` 调用该 Seeder，不覆盖已保存阈值；回滚删新增渠道列但保留配置。不回推历史失败，不改订单金融快照、余额或台账。
- 验证：SQLite 内存库中，新增计数/配置、原渠道重试、邮件、自动折扣、Telegram、支付路由、收款链接、指定渠道及商户财务配置共 **187 项通过（1436 断言）**。覆盖已有渠道迁移继承与配置保留、阈值/共享计数/成功清零、HTTP 重试与前置拒绝、旧引用及并发结果保护、通知异常隔离、计数上限和运行字段更新不改变渠道归属。Pint（仅本次修改的 PHP 文件）、159 个文档本地链接及 `git diff --check` 通过。未验证 MySQL 实际并发锁；部署需先执行新迁移，未执行业务库迁移或真实 Telegram 请求。

## 2026-11-03：网关建单失败立即返回，后续沿用原渠道重试（当前工作区，未提交）

- 按用户最终澄清，只移除“重试切换其他通道”，保留网关建单或明确的商品准备失败后立即返回“建单失败，请重试”。首次路由保持前三候选随机；后续同商户单号、币种及原始金额一致，无付款链接、未收款且状态为 `pending/failed` 的订单仍可沿用原渠道补建。
- 重试重新检查原渠道启用、商户授权及非软删；普通路由还检查原支付组有效、原渠道仍在组内且通过当前风控。不合格返回 `NO_AVAILABLE_PAYMENT_METHOD`，即使存在其他可用渠道也不另选。指定渠道按保存 ID 和三个回跳 URL 重新校验，失效返回不可用或域名错误；新请求的 key/group/URL 不能篡改原模式。
- 原本地订单、`order_no`、商户单号、付款 token、原渠道、远端引用、金融快照、原始商品、应付金额、汇率及首次自动折扣均保留，CREATE/COPY 复用已创建商品。历史空 `payment_method_id` 仅补同一渠道关联，不重算快照或生成新引用。建单前/失败后的收款、链接及状态保护和写链接时的行锁引用核对保持。
- 影响建单/路由 Service、网关配置、在线 API 文案及回归测试；同步架构、数据语义、API 手册和 [D-24](decisions.md#d-24-网关建单失败立即返回与原渠道重试)，替代 D-20 的故障切换。移除 `failover_max_attempts`，缓存锁预算为单渠道，同渠道 HTTP 连接重试保持。保留历史切换引用、旧尝试回调/日志兼容，不新增迁移、不批量改写历史订单或资金；原渠道恢复仍依赖插件的同引用幂等。
- 验证：SQLite 内存库中，原渠道重试、邮件、商户独立结算、指定渠道通知、支付路由、收款链接、API 文档、自动折扣及网关回调共 **132 项通过（1240 断言）**。覆盖多次失败仍只请求原渠道、有可用替代渠道也不切换、原渠道失效拒绝、指定渠道改名与代码复用、历史空渠道 ID 补齐、原编号/引用/财务/汇率/折扣及已建商品保留和并发收款/链接保护。Pint（仅本次修改的 PHP 文件）、文档本地链接及 `git diff --check` 通过；未执行业务库迁移或真实外部请求。

## 2026-11-03：仪表盘时间快捷按钮、每日统计及商户余额（当前工作区，未提交）

- `AdminDashboard` 移除支付方式筛选及时间下拉，默认当天，提供当天、昨天、近 7 天、近 30 天、本月、上月与自定义快捷页签。自定义弹窗验证起止日期和未来日期，确认才应用，取消保留原区间；筛选状态锁定，公开动作再次鉴权。所有交易卡片/图表响应同一 `pageFilters`，订单数量与成交金额拆为独立图表。
- `DashboardService` 改读 `order_daily_stats`，不在仪表盘请求中扫描订单/日志或自动聚合。新增 `created_orders` 按创建日计全部订单，`unpaid_terminal_orders` 支撑不含待支付的成功率分母；原支付、失败、退款、拒付事件归日保持。新增 `order_stats_runs.metrics_version` 保留旧版本 1 记录，新聚合版本 2 与每日数据同事务提交；缺失或旧版日期提示统计尚未更新，历史需按所需日期重新聚合。
- 新增 `MerchantBalanceOverview`，仅启用商户用户具有 `finance.view` 且所属商户启用时显示总余额、可提现、待结算、待出款、保证金/冻结。每次请求重新鉴权，按登录账号商户取实时数据，不接受筛选中的商户 ID；复用旧提现占用的余额读时分类，不受交易日期影响。
- 影响仪表盘页面、快捷日期 Blade、全部仪表盘 Widget、统计 Service/聚合器/模型、新迁移 `2026_11_03_214235`、中英文文案和相关测试；同步架构、数据库口径及 [D-23](decisions.md#d-23-仪表盘统一读取每日统计与时间快捷切换)。未更改依赖、余额写入或订单行为。
- 验证：SQLite 内存库的页面/弹窗、每日统计口径、聚合器、原订单统计页、客服权限和 Widget 共 **130 项通过（480 断言）**。覆盖日期边界、只读每日表、租户隔离、趋势分离、真实聚合数据及余额权限撤销；Pint、PHP 语法与 `git diff --check` 通过。`npm run build` 成功（环境 Node 20.1.0 低于 Vite 声明版本，构建仍完成）。MySQL 新迁移 `--pretend` 成功预览 3 条新增列 SQL，未执行实际业务库迁移、聚合重算或真实外部请求。
- 使用前需执行新迁移，并为需要查看的历史区间重算统计。`order-stats:aggregate --days=62` 可覆盖本月、上月及近 30 天；更早自定义区间通过指定日期或订单统计页刷新动作补算。原调度每天 02:00 重算近 8 天、每 3 小时重算近 2 天保持不变。

## 2026-11-03：补齐存量商户渠道配置与列表商户上下文（当前工作区，未提交）

- 用户反馈“新测试”的支付方式列表仍显示渠道费率。只读核对定位：商户默认配置已保存，但 PP-DG 已有分配关系，没有 `merchant_payment_settings` 记录。此前 Pivot 仅处理新增分配，因此商户端列表和实际下单都会回退渠道费率；平台总表原本也缺少指定商户的财务上下文。
- `MerchantPaymentSettingsService::initializeMissingForMerchant()` 只补齐指定商户的有效共享分配中缺失的记录，读取最新默认值；已有记录（含 NULL、0）、自有渠道及其他商户不改写。`EditMerchant::afterSave()` 在与商户保存相同的事务内调用，补齐失败整体回滚。扩展此前“存量分配不回填”的约定为“保存该商户时补齐缺失”，不后台扫描全平台。
- 平台支付方式列表新增“查看商户生效配置”筛选，未选择时说明显示渠道默认值，选择后按 `forMerchant()` 展示自有及共享渠道，费用、保证金及新增结算列读取该商户的独立配置。商户端固定当前商户；管理员越权或非法筛选为空表。关联预加载只限当前商户，筛选更新时清除请求内商户缓存，避免切换后仍显示上一商户费率。
- 验证：SQLite 内存库的商户创建/编辑、结算权限、分配复制、独立结算、费用、故障切换、账务、渠道归属及新列表上下文共 **135 项通过（1080 断言）**；Pint、PHP 语法与 `git diff --check` 通过。未执行真实外部请求或数据库迁移。
- 实际“新测试”配置补齐未执行：自动审批拒绝真实数据库写入，理由为当前请求聚焦展示，尚未明确授权影响后续新订单费用的持久化操作。已向用户请求确认，待确认后仅调用已测试的初始化 Service 补齐指定渠道，不改历史订单或账务；不能用 UI 保存、其他命令或修改显示值绕过该拒绝。

## 2026-11-03：商户默认财务配置与分配时复制（当前工作区，未提交）

- 创建/编辑商户、入驻向导共用 `MerchantPaymentSettingsForm`，支持默认交易/退款/拒付手续费、结算模式/周期和保证金比例/锁定天数。完成暂停前生成但尚未执行的 `2026_11_03_173100` 迁移，为商户添加六项默认金融字段，为 `merchant_payment_settings` 添加可空结算字段。
- 双向分配关系通过 `MerchantPaymentMethod` 在事务内先锁商户，再保存新分配并复制最新默认值；初始化失败同时回滚分配。已有独立配置、取消后重新分配均不覆盖，修改商户默认仅影响后续首次配置的新分配；历史分配不批量回填，自有渠道保留原有覆盖/渠道默认语义。Pivot 不自动重试同一模型的插入事务，避免 `created` 后回滚留下的 Eloquent `exists` 状态使重试变成空更新。
- 商户编辑页可单独调整渠道的结算模式/周期；金融空值继承渠道默认，结算空值继承商户默认。新单及未收款故障切换一并保存所选渠道的结算快照，已有链接的幂等请求不重算。未改余额、台账或历史订单，也未修改用户此前暂缓的重复渠道创建/重置语义。
- 影响商户 Resource、入驻向导、独立配置关系管理器、商户/渠道/配置模型、分配 Pivot、下单 Service、迁移及中英文文案；同步架构、数据库口径及 [D-22](decisions.md#d-22-商户默认财务配置按分配复制)。
- 验证：SQLite 内存库的创建默认值、商户结算权限、分配复制、独立结算编辑、商户手续费、下单故障切换及结算账务共 **107 项通过（806 断言）**；Pint 与 `git diff --check` 通过。MySQL `migrate --pretend --path=database/migrations/2026_11_03_173100_add_default_financial_settings_to_merchants.php` 成功预览 8 条新增列 SQL；没有执行实际业务库迁移、真实并发或外部请求。部署需先执行本次迁移。
- 扩展运行 `SettlementAmountFloorTest` 另有 **3 项失败**：测试引用的 `App\Support\Money` 在当前提交中不存在，并要求净结算额向下取整至整数 USD；当前提交和本次实现均按美分保留净额。该测试/实现差异与本次默认配置功能无关，未据此改变资金口径。

## 2026-11-03：商户编辑实时归属校验与联系方式缺省值（当前工作区，未提交）

- 修复商户转移后原管理员已打开的编辑页仍可保存的问题：`MerchantResource::canEdit()` 检查用户类型、启用状态、商户管理权限，并复用 `MerchantPaymentSettingsService::canManage()` 查询数据库当前归属；不依赖页面持有的旧模型。转移到平台或其他管理员后，原页面保存返回 403，商户资料和结算条款均不写入。
- 按用户要求不再收集商户联系方式。`Merchant` 模型为未提供的 `contact_person`、`contact_phone`、`contact_email` 设置空字符串缺省值，普通创建和入驻向导统一使用；向导不再生成伪联系方式。保留数据库字段和历史内容，编辑旧商户不清空既有值，无需迁移；当前工作区已移除的联系方式输入和列表列继续保留该调整。
- 影响 `MerchantResource`、`Merchant`、`OnboardMerchant`、结算权限测试和新增创建入口测试，同步架构与数据库语义说明。用户明确暂不修改重复渠道“创建”会覆盖既有财务配置的行为。
- 验证：SQLite 内存库 `MerchantSettlementSettingsTest`、`MerchantPaymentSettingsTest`、`MerchantCreationDefaultsTest` 合计 **33 项通过（221 断言）**，覆盖转移后旧页拒绝、当前归属管理员/超管保存、禁用账号拒绝、普通创建与向导缺省值及历史联系方式保留；原权限测试由异常预期改为真实 404 断言。Pint、PHP 语法检查及 `git diff --check` 通过；未执行业务库迁移或真实外部请求。

## 2026-11-03：合并商户物流跟踪与 Telegram 服务配置（当前工作区，未提交）

- 新增 `ServiceSettings` 及视图，将商户配置分组的物流跟踪、Telegram 菜单合并为“服务配置”，共用商户选择器，两个区块独立校验、保存，保留另一侧未提交内容。切换商户同步重载；旧页面隐藏导航并跳转新页。
- 各区块按原管理权限展示、加载凭证并执行动作；商户选项与保存、测试消息、回调令牌轮换均限定可管理商户。补齐原 Telegram 保存缺少的显式商户校验，令牌轮换改用确认弹窗动作；保留 Telegram 测试先保存该区块的行为。
- 影响新旧设置页、Blade 视图、中英文文案与设置页测试，同步架构与入驻向导注释；无数据库或业务通知协议变更。
- 验证：SQLite 内存库设置页测试 **21 项通过（146 断言）**，覆盖独立提交、权限与租户范围、商户切换、测试发送、令牌确认及旧地址跳转；Pint、`npm run build`、`git diff --check` 通过。构建提示当前 Node 20.1.0 低于 Vite 要求，但实际构建成功。Telegram 请求已模拟，未执行业务库迁移或真实测试消息发送。

## 2026-11-03：API 文档增加动态参考附录（当前工作区，未提交）

- 文档末尾集中展示附录 A 币种、附录 B platform、附录 C 全部 12 种订单状态；保留已有 `order-statuses` 锚点，新增 `reference-currencies` / `reference-platforms`。总览、建单、查询、物流上传和支付通知正文加入对应跳转，中英文结构一致。
- `ApiDocumentationReferenceService` 只读取公开配置 `exchange.supported_currencies` 和 `Order::supportedPlatforms()`，复用现有缓存清理机制，更新配置后附录同步变化。缺失配置沿用后台默认值，明确空列表展示空配置提示；未知代码保持原文并使用本地化通用名称，输出安全转义。币种为当前部署配置参考，不改变下单字段或汇率/渠道校验。
- 影响文档控制器、新增参考服务、中英文文案、Blade 链接块及文档测试；同步架构和 API 手册。公开页仍不查询商户/应用/订单，不暴露其他系统配置，无业务接口或数据结构变化。
- 验证：文档、附录与应用入口合计 **33 项通过（502 断言）**，包含配置刷新、空配置/默认值、全部状态、正文锚点、输出转义与配置查询边界；Pint、`npm run build`（环境已有 Node 24）、`git diff --check` 通过。Chrome 确认实际配置的 5 个币种、5 个 platform 与 12 状态均展示，正文链接可跳转币种附录；未改写业务数据、执行迁移或真实支付/物流请求。

## 2026-11-03：系统内中英文 API 文档页（当前工作区，未提交）

- 新增只读通用文档入口 `/docs/api/{locale?}`（`api.documentation`），支持 `zh_CN` / `en`；不查询应用记录或嵌入真实商户凭证。覆盖创建订单、查询订单、上传物流、商户网站物流回传，补齐签名、支付结果通知、状态与错误码，依据当前 Controller / FormRequest / Service 与 API 手册整理。
- `lang/zh_CN/api_docs.php` 与 `lang/en/api_docs.php` 保存双语内容，`ApiDocumentationController` 选择文案但不改变会话/后台语言；固定 9 个章节锚点。Blade 页面提供桌面固定目录、移动折叠目录、语言切换保留章节、示例代码复制、暗色模式和表格/代码横向滚动。应用列表、创建及编辑表单增加“API 文档”链接，新标签打开。
- 影响新控制器、`routes/web.php`、文档视图、双语文案、`ApplicationResource` 和文档测试；同步架构与 [API 手册](../doc/api.md)。未改动业务 API、依赖或数据库结构。
- 验证：网页/入口测试及应用配置、邮件设置、地址检测回归合计 **47 项通过（614 断言）**；28 个 JSON 示例可解析，双语章节/表格结构及 PHP 签名示例与 `SignatureCanonicalizer` 核对通过。`vendor/bin/pint --dirty --format agent`、`npm run build`、`git diff --check` 通过，构建使用环境现有 Node 24（默认 Node 20.1 低于 Vite 声明要求，未更改依赖）。Chrome 实机确认中文排版、物流章节锚点、切换英文保留锚点及代码复制成功；未执行真实支付、物流回传、邮件或数据库迁移，未部署。

## 2026-11-03：物流回传地址增加手动连通性检测（当前工作区，未提交）

- 应用创建/编辑表单在回传地址旁增加“检测地址”，直接检测当前尚未保存的完整 HTTPS URL，保留路径与 query。`ShipmentSyncProbeService` 复用 `ShipmentSyncEndpoint` 的公网 DNS 校验及固定 IP 连接，发送无应用凭证、无业务 body 的 HEAD，请求超时 10 秒、连接超时 3 秒，不自动重试或跟随跳转。
- 显示 HTTP 状态并区分可访问、鉴权/方法限制、404、重定向、服务端错误和连接失败；明确连通性检测不能验证带签名 POST 或实际发货处理。操作校验启用用户、应用管理权限及租户范围，不保存表单、不创建订单/物流/回传记录、不发送 Telegram。
- 影响 `ApplicationResource`、新增检测服务、中英文文案与两份测试；同步架构及 API 手册说明，无新增迁移。
- 验证：检测及相关应用配置、邮件设置、公网地址测试 **55 项通过（349 断言）**；`vendor/bin/pint --dirty --format agent`、`git diff --check` 通过。HTTP 与 DNS 均已模拟，未探测真实网站、发送物流或执行业务库迁移。

## 2026-11-03：按应用配置向商户网站回传物流（当前工作区，未提交）

- 按用户确认的附件 v1.1 接入商户网站物流回传。应用新增默认关闭的 `is_shipment_sync_enabled` 与完整 HTTPS `shipment_sync_url`，保留路径及 query；使用订单所属应用当前地址和 `app_id` / `api_key`，复用 `SignatureCanonicalizer`。首版发送商户单号、承运商、运单、已有查件链接及带时区发货时间，省略可选 `items`。
- 新增迁移 `2026_11_03_153030_add_merchant_shipment_sync_configuration`、`OrderShipmentSync` / `OrderShipmentSyncAttempt`、`MerchantShipmentSyncService`、`SyncMerchantShipmentJob` 和 `merchant-shipments:process-due`。物流统一入口在保存后创建独立快照并提交后进入 `low` 队列；本地改单继续覆盖，新版本停止旧待发、待重试或暂停批次。历史物流不自动补传，订单详情增加授权手推当前物流及回传状态、最近 10 批请求结果。
- 成功同时检查 HTTP 200 与 JSON `code = 0`；仅网络异常、429、5xx 自动重试，含首次最多 5 次，间隔 30/300/1800/3600 秒。每分钟扫描到期任务并回收两分钟 `processing` 超时；应用关闭时暂停待发。终败 Telegram 按商户每组最多 5 笔合并，每轮每商户最多处理 25 笔；发送失败或限流保留提醒待办并冷却 5 分钟，按提醒到期时间扫描避免其他商户被长期失败记录阻塞；无可用机器人时记录 `unavailable`，回传失败记录仍保留。现有 WP 插件同步和 Provider 轨迹字段继续独立使用。
- 出站仅允许完整 HTTPS 地址，校验全部 DNS A/AAAA 结果为公开地址并固定 cURL 连接 IP，保留原 Host/TLS 校验、禁止重定向及代理；失败响应中脱敏签名与应用密钥。物流写入和回传领取沿用商户优先的锁顺序，物流状态在锁内重验。
- 影响应用配置、物流服务、订单详情、中英文文案、队列调度、新增迁移与测试；同步本架构/数据库说明及 [API 手册](../doc/api.md#外部物流回传协议附件-v11)。
- 验证：新增回传、UI、公网地址测试及原物流录入、批量导入、模板、轨迹 Webhook、发货结算、应用邮件设置回归合计 **137 项通过（1030 断言）**；其中回传测试 34 项（229 断言）、UI 10 项（77 断言）、地址安全 13 项（27 断言）。`vendor/bin/pint --dirty --format agent`、`git diff --check` 与每分钟调度核对通过。MySQL 新迁移 `--pretend` SQL 生成核对通过，未执行真实 DDL；实际 MySQL 建表/回滚仍待独立测试库验证。测试均使用 SQLite 内存库及模拟 HTTP/DNS/队列，未发送真实商户或 Telegram 请求、未执行业务库迁移或部署。

## 2026-11-03：支付方式一并移除邮件正文配置（当前工作区，未提交）

- 按用户补充要求，`PaymentMethodResource` 移除邮件正文区块及专用中英文文案，`PaymentMethod` 不再批量赋值 `payment_link_mail_template`，复制渠道也不携带旧正文；历史列和值保留，无数据库迁移或批量清理。
- `Order::resolveMailTemplate()` 只采用应用正文，留空使用系统默认模板，支付方式旧正文不再参与选择；应用正文仍可编辑，客户姓名和付款链接变量继续替换。同步 `PaymentLinkMail` 注释、架构/数据库说明及 D-21。
- 验证：`SendPaymentLinkJobTest`、`OrderCreateRetryMailTest`、`Filament/ApplicationMailSettingsTest` 共 21 项通过（193 断言），覆盖实际正文渲染、系统默认、忽略渠道旧正文、应用保存正文和复制不携带旧正文；`vendor/bin/pint --dirty --format agent`、`git diff --check` 通过。测试使用 SQLite 内存库及模拟传输，未发送真实邮件或部署。

## 2026-11-03：付款链接邮件的发信账号统一放到应用（当前工作区，未提交）

- 按用户要求，`Order::resolveMailSender()` 仅采用订单所属商户的应用发件人、驱动与完整凭证，不再优先使用支付方式。应用缺配置或已删除时记录发送失败，不回退渠道历史账号或平台默认账号；应用邮件开关、API `send_mail` 意图、补单及重试队列行为沿用原规则。
- 应用编辑页顶部“邮件发送”继续配置账号；支付方式移除该动作和发件人/驱动列。支付方式旧四发信字段退出模型批量赋值，历史数据及解密 cast 保留，无数据库迁移；仅在渠道配置的账号需在对应应用重新配置，不自动跨应用复制。该轮曾保留支付方式正文覆盖，后续已按上条补充要求移除。
- 复制支付方式时排除旧四发信字段，并修复本次回归发现的 `assigned_merchants_count` 列表聚合值被误写入数据库问题。SMTP 应用账号临时覆盖时显式清除平台 `MAIL_URL`，避免 URL 解析反向覆盖应用主机和凭证，发送后仍恢复完整原配置。同步中英文提示、邮件相关代码注释、架构/数据说明、API 手册及 D-21。
- 验证：`SendPaymentLinkJobTest`、`OrderCreateRetryMailTest`、`Filament/ApplicationMailSettingsTest` 共 19 项通过（173 断言）；`MerchantPaymentSettingsTest`、`Filament/PaymentMethodOwnershipTest`、`Filament/PaymentMethodPurchaseOrdersTest` 共 46 项通过（298 断言），合计 65 项（471 断言）。`vendor/bin/pint --dirty --format agent`、`git diff --check` 通过。使用 SQLite 内存库与模拟邮件/HTTP，未发送真实邮件、执行生产迁移、迁移旧凭证或部署。

## 2026-11-03：争议恢复已支付时保留既有发货状态（当前工作区，未提交）

- 修复 `OrderPaymentStatusService` 将网关 `paid` 直接保存为待发货的问题：曾收款订单存在本商户未软删除的物流记录时，在订单行锁内恢复为 `shipped`，查询和允许落地的 webhook 共用；无有效物流仍为 `paid`。
- 按最终本地状态判重并派发状态事件，重复查询/回调不反复切换发货状态；已被旧逻辑改成待发货的订单可在更新代码后再次查询纠正。保留首次支付入账、通知、广告转化及预录物流流程，不因本次状态恢复额外启动结算或关闭人工审核、释放冻结。
- `OrderPaymentStatusQueryTest` 增补争议恢复、旧错误状态纠正、旧账务/发货结算、重复查询/回调、软删除/其他商户物流及人工审核冻结保留；同步架构说明与 D-18 补充说明。
- 验证：状态查询测试 32 项通过（370 断言）；`GatewayRefundChargebackTest`、`OrderAccountingRecoveryTest`、`DesignatedOrderTelegramNotificationTest`、`OrderShippingRecordTest` 共 46 项通过（171 断言），合计 78 项（541 断言）；`vendor/bin/pint --dirty --format agent`、`git diff --check` 通过。测试使用 SQLite 内存库，无表结构变更，未执行生产迁移、部署、真实外部请求或批量修改现有订单。

## 2026-11-03：超级管理员手动调整系统级支付方式归属（当前工作区，未提交）

- `PaymentMethodResource` 平台列表的“所属商户 / 管理员”列：系统级渠道展示管理员姓名，商户自有渠道展示商户名，系统级未指定管理员时回退“系统级”；预加载归属管理员，避免逐行查询。`EditPaymentMethod` 增加独立的“更改归属管理员”操作；目标限启用且未软删除的平台账号（含超管），不依赖保存配置，不触发网关同步。
- 新增 `PaymentMethodOwnershipService`：重新校验操作者为启用且未删除的超管，事务内锁定并核对渠道仍为系统级，仅更新 `owner_id`。保留商户分配、支付组及下单范围；新管理员仍需具备支付方式管理权限，旧管理员若有商户分配则继续只读可见。商户自有渠道仍按 `merchant_id` 管理。
- 同步中英文后台文案、模型归属注释及架构说明。新增 `PaymentMethodOwnershipTest` 覆盖转移、分配保留、权限变化、非法目标、操作者降权/停用/软删及渠道状态过期。
- 验证：新增测试 18 项通过（98 断言，含超管/系统管理员列表展示与预加载）；`MerchantPaymentSettingsTest`、`PaymentRoutingTest`、`PaymentMethodPurchaseOrdersTest` 共 36 项通过（227 断言），列表调整后再次运行 `MerchantPaymentSettingsTest` 15 项通过（95 断言）；`vendor/bin/pint --dirty --format agent`、`git diff --check` 通过。测试使用 SQLite 内存库，未执行生产迁移或真实外部请求；本次未修改表结构及下单服务。

## 2026-10-30：支付组关联表展示当天负载快照

- `PaymentService::routingLoadSnapshot()`：与组内路由同口径汇总当天成交额、笔数、负载率与候选序；启用且商户可用的通道参与排序，不做金额相关限额过滤，供后台对照。
- `PaymentMethodsRelationManager` 增加当天成交额/笔数、负载率、候选序列及中英文说明；前三候选标绿，停用通道显示未参与。
- 补充 `PaymentRoutingTest` 快照排序用例与 `PaymentGroupLoadSnapshotTest` 关联表展示用例。

## 2026-10-30：支付组/支付方式表单与邮件模版布局优化

- 支付组表单：描述 Section 使用 `compact()` + `rows(2)`；Logo、统计时区叠在描述下方。时区帮助文案改为「展示偏好，风控窗口跟系统时区」。
- 支付方式编辑页：邮件模版从右栏挪到两栏下方通栏，`compact` + 编辑器 `min-height: 8rem`；上半左右两栏布局未改。

## 2026-10-28：更新 Postman 建单、查询、物流与 webhook 文档（当前工作区，未提交）

- 更新 `postman/Order-System-API.postman_collection.json` 与环境文件，整理 11 个请求，覆盖普通建单、原单幂等/网关失败补建、POST JSON 查询、物流录入、金额校验、指定渠道及两个方向的支付 webhook。修正查询误用 GET、地址缺 `/api` 和商户单号未保存的问题；在发送前保存原建单请求，超时可复用，指定渠道重试保留原渠道值。
- 签名脚本先展开变量，再使用 Web Crypto 生成商户规范化签名或网关原始请求体签名；缺凭证、无效 JSON 和未展开变量时停止发送。Webhook 与外部物流示例默认跳过，手动联调时按请求说明开启；不自动将新建的待支付订单用于物流录入。
- 按用户附件《发货状态同步 API 接口规范》v1.1（2026-10-26）加入外部 `/api/fulfillment/shipment` 的首批/同号重试与不同运单追加批次示例，明确其凭证、字段、600 秒 nonce 和去重行为与本系统 `/order/ship` 不同。当前后端未自动接入该外部接口，原 WordPress 物流链路不变；附件对部署状态的表述矛盾，未宣称五站已实测。
- 同步 `doc/api.md` 的当前域名策略、查询本地只读及双编号 AND 匹配、错误响应、首次支付通知、重试次数与时间戳说明，并链接 Postman 和现有 WordPress 协议。本轮只更新文档及 Postman 文件，未修改业务代码。
- 验证：11 个请求的 14 段脚本可编译；14 组签名核对通过（商户/站点签名对照 PHP `SignatureCanonicalizer`，网关签名对照原始字节 HMAC），26 项模拟响应断言、8 项跳过/错误检查通过，另覆盖指定渠道原单重试、超时前保存、中文/空对象/列表及 Unicode 分隔符。路由、JSON 示例、变量引用、文档相对链接及 `git diff --check` 已核对。全部为离线验证，未运行数据库测试、迁移或真实支付/邮件/物流/webhook 请求，未在 Postman 桌面客户端导入实测。

## 2026-10-29：物流驱动改商户自选 + base_url 下沉商户（当前工作区，未提交）

- 系统配置改为 `logistics_tracking.available_drivers`（JSON 枚举）；删除 `logistics_tracking.driver` 单值与 `…seventeen_track.base_url`。
- 商户设置增加 `driver` / `base_url`；门闩：平台枚举非空 ∧ 商户选用可用驱动+凭证 ∧ 订单快照。未 commit/push。

## 2026-10-28：去掉商户物流跟踪「启用」开关（当前工作区，未提交）

- 删除 `merchant_logistics_tracking_settings.is_enabled` 与设置页 Toggle；`isUsable()` 仅看凭证齐全。
- 启用门闩改为：平台驱动已选 ∧ 订单快照；出站/回调仍需商户凭证。未 commit/push。

## 2026-10-28：物流跟踪配置分层（系统选驱动 + 商户自备密钥）+ 无回填（当前工作区，未提交）

- 初版系统选驱动 + base_url；同工作区已被 2026-10-29 商户自选驱动 / base_url 下沉取代。
- 商户表与 Webhook、无回填等骨架保留。未 commit/push。

## 2026-10-28：物流轨迹 Driver 抽象 + 应用开关快照 + 异常边沿主动查（已被上条替代，未提交）

- 初版仍用系统 `.env` 密钥与 backfill；同工作区已被配置分层与无回填拍板取代。

## 2026-10-28：17TRACK Webhook 轨迹 + 物流异常筛选 + 超期未发货 TG（已被上条替代，未提交）

- 初版 Webhook 路径与 `track17_*` 命名已在同工作区被 Driver/中性字段改造取代；保留此条作演进记录。

## 2026-10-28：支付组前三候选随机分配与网关失败自动切换（当前工作区，未提交）

- 按用户要求，`PaymentService` 保留原负载/权重排序，在通过商户可用范围、启用状态和限额校验的前三个渠道中等概率随机选择，不足三个时全部参与；排除已尝试渠道后允许后续候选递补。随机结果仍可能连续相同，待支付订单不计负载，不能将此描述为严格轮转或额度预占。
- `OrderCreationService` 的普通组内路由在同次请求内遇到网关失败自动重选，默认最多尝试三个不同渠道（`payment_gateway.failover_max_attempts`，包含首选），指定渠道不切换。切换沿用本地订单与原始金额/汇率/自动折扣，重算新渠道手续费、净入账、保证金及退款/拒付手续费快照，清除旧匹配商品；候选耗尽或达到上限时保留本地单并返回最后网关错误。
- 新增 `orders.gateway_order_no` 可空唯一字段，切换时生成新的远端引用，历史及未切换订单回退本地 `order_no`。`OrderPaymentStatusService`、`PaymentGatewayService`、`OrderEventSyncService`、`SyncOrderTrackingJob` 和 webhook 模拟命令统一采用当前引用，状态落地前防止旧尝试结果更新新渠道订单；商户 API 编号与付款 token 保持不变。
- `order_events` 新增网关尝试来源并扩展软删除生成列唯一约束，防止不同渠道相同外部日志 ID 覆盖。两项迁移均保护已使用的引用或日志来源，禁止破坏性回滚。普通路由还会跳过手续费超过金额的初选候选，并将明确的商品准备异常纳入切换；程序及数据库异常不作为渠道故障吞掉。网关响应的链接、引用、WordPress ID 与 data 类型经过校验。
- 更新架构、数据库语义、D-20、商户 API 下单/幂等说明及中英文权重帮助文案，修正 `PaymentGroup` 旧优先级注释。D-20 部分替代 D-03/D-04，不修改既有域名策略。锁租期按渠道及同步建品超时预算延长，链接落库继续保留邮件补发所需的模型变化标记。保留工作区其他任务的 Postman 文件删除。
- 验证：18 个相关测试文件联跑 **209 项、1363 个断言通过**，覆盖路由、自动切换、金额/商品快照、迟到成功/失败响应、支付回调/账务、收款页、邮件、物流、日志及两项迁移保护和往返。使用显式 SQLite 内存库、空 `DB_URL` 与独立无缓存配置路径，HTTP 模拟；Pint dirty 和新增文件格式化、文档相对链接及 `git diff --check` 通过。保留中文语言包既有对齐排版，未运行无关前端构建。
- 部署须先执行新增两项迁移；本轮未在业务库迁移或调用真实外部支付，未实跑 MySQL DDL/并发锁。新远端引用只隔离本地状态处理，未提供远端取消能力；网关超时仍可能已经在旧站点创建支付单，不能将切换描述为远端事务回滚。

## 2026-10-22：后台导出保留纯数字编号和前导零（当前工作区，未提交）

- 排查后台表格导出入口，物流模板和观察者订单列表原为 CSV，Excel 自动类型推断会改变数字编号的显示或精度。两处统一改为 XLSX，共用 `XlsxExport` 按行写出，全部非金额字段显式使用文本单元格和 `@` 格式，金额保留数值和两位小数；公式样式文本按原值保存。
- 修改 `LogisticsImportService`、普通订单 `ListOrders`、`ObserverOrderExportService`、中英文上传提示及相关测试；保留商户/观察者权限、筛选与搜索条件、观察者金额比例和旧 CSV/XLS 上传兼容。更新架构和 D-19，不修改表结构、订单值、依赖或资金逻辑。
- 物流模板限制在 Excel 单表容量内（最多 1,048,574 条订单加两行表头/说明），超限时提示缩小筛选范围且不提供下载，避免自动分表后上传仅读首表造成遗漏。
- 验证：`LogisticsTemplateTest`、`OrderListFiltersTest`、`ObserverOrdersTest`、`LogisticsSpreadsheetImportTest` 联跑 46 项、458 个断言通过。覆盖实际 XLSX 类型/格式、长数字/前导零/纯数字名称、公式样式文本、空物流号填写格、金额与观察者比例、导出填写后回传、旧 CSV/XLS/XLSX 导入、筛选及租户授权；容量边界使用小规模上限验证，并验证超限通知与无下载。使用 SQLite 内存库及伪造存储/队列，未访问业务库或真实外部服务。Pint dirty、语法、文档相对链接及 `git diff --check` 通过；保留中文语言包原有排版。未进行桌面 Excel 手工操作或超百万行文件实测。

## 2026-10-22：物流上传记录页（当前工作区，未提交）

- 用户确认：上传记录入口只放订单列表页头（不做导航菜单）；超管可只读查看全部商户；"解决记录"指逐行解析记录；本期只做失败行导出 CSV，重新解析/重试留二期；记录解析起止时间但页面不展示耗时；明细保留 90 天。
- `logistics_import_tasks` 新增 `original_file_name`（历史数据为 NULL，展示回退 `file_name`）、`started_at`、`finished_at` 及 `(merchant_id, created_at)` 索引。原来 `file_name` 存的是 Filament 随机保存名，与迁移注释"原始文件名"不符，现在把语义拆开：`file_name` = 保存名，`original_file_name` = 商户本地名。上传动作改用 `storeFileNamesIn()`；OSS 路径不再带 `logistics-imports-tmp/` 前缀（历史路径不回填）。Telegram 导入完成通知改用原始文件名。
- 新增只读资源 `LogisticsImportTaskResource`（权限沿用 `logistics_imports.manage`，超管经 `Gate::before` 可查看全部商户），列表展示上传时间、上传/保存文件名、解析状态、总/成功/失败条数与操作人；详情页含摘要、文件级错误、中断提示和逐行明细 RelationManager（分页 50，可搜订单号）。状态展示把 `completed + fail_count>0` 区分为"部分成功/全部失败"，`processing` 超 30 分钟标"解析中断"。
- 新增 `logistics-imports:prune --days=90 [--dry-run]`：按 `created_at` 每批 200 条物理删除任务与明细（含已软删任务），每日 03:10 调度。只用软删除无法清理明细表，不满足保留期目标。
- 失败行导出 `LogisticsImportService::failedRowsCsv()`：只导 `status=failed`，列为 `row_number/order_no/logistics_company/tracking_number/shipped_at/tracking_url/remark/error_message`，带 UTF-8 BOM，单次上限 5000 行；导入端按表头名映射，商户改完可直接重传。
- 验证：新增 `LogisticsImportTaskLogTest` **14 项 / 44 断言**，覆盖原名回退、起止时间、文件级失败收尾、卡死判定边界、失败行导出（只含失败行）、清理命令（含软删与 dry-run）、商户隔离与超管全量可见、后台列表/详情页及明细 RelationManager 真实渲染；全量 `php artisan test` **408 项通过、4 项 MySQL 专用跳过，3828 个断言**。Pint 已格式化，`git diff --check` 未发现空白问题。
- 已在本地开发库执行新增迁移（`order_system`），未在业务库或生产执行；队列与外部接口均以模拟方式验证。遗留：`sync_status` 语义混淆、CSV 导入仅支持首次发货、同步 Job 无自动重试等既有问题不在本期范围。

## 2026-10-22：限制后台日志查看器内存占用（当前工作区，未提交）

- 排查生产日志页在 PHP 128 MiB 限制下于 Redis 调用处内存耗尽。已安装日志插件 v2.5.0 会在分页前加载所有解析记录，并把整块结果永久缓存；读取旧缓存后才比较文件指纹。插件原配置只限制单个文件，未限制累计日志量。
- 新增 `RecentLogProvider` 并通过 `AdminPanelProvider` 接入，跳过插件全量缓存的读取和写入，保留请求内复用。优先选最近修改的合资格文件，累计最多 2 MiB，以有界堆保留其中最新 1000 条；按大小上限复制到临时快照再解析，避免活跃文件增长突破预算，解析后自动删除快照。原日志文件及插件清理操作语义保留。
- 新增 `LogViewer` 页面与中英文范围说明，明确筛选、统计只覆盖当前读取范围；大文件仍会被跳过，完整历史须查看服务器日志。页面仅在平台后台显式注册、保留超级管理员校验，关闭共享页面自动发现；同步架构说明。未修改物流导入、队列通知、依赖或 PHP 内存配置。
- 验证：`LogViewerTest` 在 `php -d memory_limit=128M vendor/bin/phpunit` 下 9 项、29 个断言通过，峰值 56.50 MB；覆盖缓存绕过、空目录、累计预算、日期乱序、刷新、并发追加/快照清理、单文件限制和面板/权限边界。使用合成临时日志，无数据库迁移、业务库、真实 Redis 或外部请求。执行 Pint dirty，移除其对中文语言包的无关格式化；语法、路由和 `git diff --check` 检查通过。未部署或使用生产日志实测；上线按现有发布流程更新路由缓存。

## 2026-10-21：修复合并后的客服查询与英文文案回退（当前工作区，未暂存）

- 移除 `CustomerServiceOrderResource` 合并后恢复的四处 `searchable()` 及未使用的筛选组件引用，关闭额外全局搜索，保留五项条件提交查询、默认隐藏和商户隔离。
- 补齐 `lang/en/admin.php` 的客服权限、订单分组及订单颜色配置提示，恢复观察者 `owner` 字段标签为 `Owner`，保留独立帮助说明。`OrderStatusColorConfigTest` 新增不使用 fallback 的中英文翻译完整性检查。
- 验证：客服查询、统一颜色及配置相关四个测试文件联跑，SQLite 内存库 63 项、367 个断言通过；此前客服两项失败均消除。已执行 Pint dirty，并回退其对未改动中文语言包产生的纯空格重排；`git diff --check` 通过。测试基于当前已安装的 Filament 5.7.3，锁文件为 5.9.0，本次未同步依赖、改动暂存区、执行业务库迁移或调用真实网关。

## 2026-10-21：订单状态颜色统一由系统配置管理（当前工作区，未提交）

- 新增 `OrderStatusColor`，统一读取 `system_configs` 中的 `order.status_colors` JSON 对象。普通订单列表与详情、客服查询、观察者列表与详情复用相同映射，默认沿用普通订单列表原配色；观察者文案仍按原有分组展示，颜色按原始状态读取。公开收款结果页的状态文字复用相同映射与调色板，不改回跳结果判断或支付状态。缺失或非法颜色回退默认，未知状态为灰色。
- 系统配置的“订单”分组增加该项，超级管理员通过格式化 JSON 文本框编辑；服务端拒绝非法 JSON、非对象、未知状态键及非允许颜色，允许部分覆盖或空对象。其他 JSON 数组继续用 Repeater 编辑；保存清除配置缓存，并补齐编辑入口的超管权限检查与中英文提示。
- 新增数据迁移 `2026_10_21_111021_add_order_status_colors_to_system_configs.php`，仅插入缺失配置；Seeder 同样保留该项已有值，迁移回滚也保留管理员配置。已确认应用为 `local`，预览 SQL 后仅执行本次迁移，并通过 Boost 只读查询确认本地 MySQL 的配置为有效 JSON、包含 12 个状态；未运行其他待执行迁移。
- 验证：`OrderStatusColorTest`、`OrderStatusColorConfigTest`、`OrderStatusColorsTest` 与客服查询、观察者订单、普通列表筛选及角色配置回归联跑，SQLite 内存库 89 项、611 个断言通过，覆盖默认回退、保存后缓存刷新、非法配置拒绝、权限、原数组配置兼容、重复初始化保留自定义，以及列表、详情和公开收款结果页统一取色。Pint dirty、`git diff --check` 与 `npm run build` 通过；构建提示现有 Node 20.1.0 低于 Vite 建议版本，构建实际成功，未更改运行时或依赖。未调用真实支付接口，未部署线上。

## 2026-10-20：采购订单权益词在首次打开时固定保存（当前工作区，未提交）

- 新增迁移 `2026_10_20_134740_add_perks_words_to_purchase_orders_table.php`，为 `purchase_orders` 增加可空 JSON `perks_words`，模型按数组转换。新单生成和历史订单升级后均未初始化；首次打开采购页或详情页时，从原有 10 个候选词中随机选取 4–8 个保存，保留用户当前数量规则，后续页面复用同一数组和顺序，已保存的空数组也不重选。
- 随机与持久化逻辑移入 `PurchaseOrderService::initializePerksWords()`，两页共享 Controller 通过注入 Service 调用。Service 再次检查启用且未删除的超级管理员，首次写入在事务中锁行并重查；旧实例不会覆盖已保存结果或将其脏金额字段写入数据库。仅保存权益词，不修改 `updated_at`、金额或商品明细。当前页面从完全只读改为首次读取时初始化权益词，后续仍不写入。
- 验证：`PurchaseOrderPerksTest`、两个页面测试、`PurchaseOrderTest` 和后台测试联跑，SQLite 内存库共 70 项、564 个断言通过，覆盖跨页首次打开、重复读取、空数组、旧实例、权限、时间戳不变和写后异常回滚。Pint dirty/定向格式化及 `git diff --check` 通过。已确认应用为 `local`，预览 SQL 后仅执行本次迁移，并用 Boost 确认 MySQL 中 JSON 字段存在；未批量生成历史订单权益词，未执行其他待运行迁移。SQLite 的旧实例测试不等于真实 MySQL 并发锁压测。

## 2026-10-20：新增采购订单详情页面（当前工作区，未提交）

- 新增 `resources/views/purchase-order-details.blade.php` 及独立详情局部模板，按提供截图实现 990px 居中布局、四步时间线、订单/物流/交易方式标签、收货与卖家资料、动态商品表格、运费与整单优惠汇总和打印区域；金额与人民币符号复用本地 `AlibabaSans102-Md.ttf`。
- 新增 `purchase-orders.details` 路由，原采购页面“订单详情”链接进入新页面，并移除原先展开已删除详情区域的脚本。`PurchaseOrderController` 两页共用鉴权和数据构造，在查询记录前校验启用且未删除的超级管理员；保留用户已调整的供货联系人/采购法人映射、供应商名称和随机权益文案。
- 商品与金额继续使用进货快照，供需方资料取支付方式当前档案。收货地址取首个非空库存地址字符串，再回退公司地址；缺失物流公司和运单号显示“未设置”。不分摊或虚构逐行优惠、不新增数据库结构、不触发支付、物流或评价操作。
- 验证：`PurchaseOrderDetailsTest`、`PurchaseOrderDocumentTest`、`PurchaseOrderTest`、`PaymentMethodPurchaseOrdersTest` 联跑，SQLite 内存库共 58 项、440 个断言通过，覆盖页面数据、角色边界、未知记录、地址回退、XSS、安全图片、费用刷新和只读行为。旧页面测试按当前用户模板调整，未恢复已移除展示字段。Blade 编译、Pint dirty/定向格式化、路由与中英文键检查、`git diff --check` 通过；Safari 使用合成测试响应检查布局、鼠标/键盘标签切换及打印预览/取消后状态恢复。未在业务库执行迁移或实际打印。

## 2026-10-19：进货单接入 1688 样式采购页面（当前工作区，未提交）

- 将 `resources/1688-order.html` 的版式拆为 `resources/views/purchase-orders/show.blade.php` 与局部模板，原 HTML 留作参考。订单号、商品名称/SKU、价格、数量、金额及模拟时间直接读取保存的进货快照；保留独立内联 SVG Logo、牛头像及去重后的侧栏，商品列表按实际明细数量渲染。
- 新增 `PurchaseOrderController` 与 `purchase-orders.show` 路由，在查询记录前校验启用且未删除的超级管理员。支付方式进货单列表新增“查看采购订单”，新标签页打开；匿名及其他角色返回 403，授权用户访问未知记录返回 404。页面动态文本转义，商品图片仅使用不含凭证的 HTTP(S) 地址，缺图或加载失败显示占位。
- 供需方资料取支付方式当前档案、图片取关联站点商品当前地址，未新增资料快照或数据库结构。后台修改运费与优惠后刷新页面显示最新金额；查看页面不会建单、修改数据或调用外部支付接口。
- 验证：`PurchaseOrderDocumentTest`、`PaymentMethodPurchaseOrdersTest`、`PurchaseOrderTest` 联跑，SQLite 内存库共 45 项测试、317 个断言通过；Blade 编译、Pint dirty/新文件定向格式化、路由检查及 `git diff --check` 通过。未执行业务库迁移，未完成真实浏览器视觉验收；未改动 Vite 入口或构建资源。

## 2026-10-19：支付方式详情支持生成与维护进货单（当前工作区，未提交）

- 新增 `GeneratePurchaseOrderAction`、`PurchaseOrdersRelationManager`、`PurchaseOrderService` 和进货单主表/明细模型；支付方式详情提供生成入口及历史查看，仅启用的超级管理员可访问，执行与后续 Livewire 请求再次校验权限。生成后按支付方式发送事件刷新历史表，支持手动编辑运费和优惠并锁单重算金额。
- 商品不足 30 种全选，否则随机选 30 至总数种，每种 10–20 件；采用已保存 `price_min`（视作 USD）× 7 × 0.3 四舍五入两位小数，人民币金额全程用 bcmath。名称、SKU 和价格独立保存快照；订单号为 `33` 加 17 位随机数字，模拟交易号为下单时间 `YmdHis` 加 20 位随机数字。付款时间在下单后 1 小时内，发货在付款后 1–2 天，签收在发货后 3–5 天。
- 默认运费按商品合计 3%–8%、优惠暂按商品合计 10%–20% 随机生成；用户原需求“10–20”未写百分号，已发起澄清，当前按百分比实现并在表单明示。两项可手动填写非负金额，优惠不超过商品合计。新单仅作本地进货留档，不创建支付订单或触发网关、资金、通知队列。
- 新增迁移 `2026_10_19_174222_create_purchase_orders_table.php`，包含两张表、编号唯一约束和快照外键删除策略；增加中英文 `purchase_order.php`，更新架构和数据库说明。原有 `CheckoutLinkResource.php` 的布局修改保持原样。
- 验证：新增核心测试 19 项/97 个断言，后台测试 12 项/98 个断言；与 `ObserverPaymentMethodsTest` 联跑，SQLite 内存库共 33 项、224 个断言通过，覆盖选品/租户边界、四舍五入、时间/编号格式、快照、金额校验、事务回滚、后台显示/执行/撤权及字段错误。Pint dirty、新增文件定向 Pint 与 `git diff --check` 通过。未调用真实外部接口，未在业务库执行迁移；尚未实跑 MySQL DDL/行锁或真实浏览器交互。部署需运行新增迁移。

## 2026-10-17：待支付订单在创建满 30/90 分钟各自动补查一次（当前工作区，未提交）

- 按用户要求，`PendingOrderStatusSyncService` 保留最近 48 小时、`pending`、`paid_at` 为空及软删除过滤，改为每单最多两次，分别在创建满 30/90 分钟后查询。调度改为每分钟扫描到期订单，避免整点/半点执行造成的延后；繁忙或停机时在窗口内分轮补查，每轮每单最多一次。
- 新迁移添加 `pending_status_query_count`、`pending_status_last_queried_at` 与到期扫描索引；查询前按原次数及当前状态/时间条件原子领取，失败、未知状态和缺凭证也计次。手工查询不占用自动次数，第一次离开待支付状态后停止二查，网关客户端内部连接重试策略沿用原配置。
- 更新 `Order` 字段/cast、命令说明、调度、架构/数据库文档、D-18、README 和部署清单。首次部署须运行新增迁移；此前未记录查询次数，历史订单从 0 开始计数并保留 48 小时窗口，不能把旧查询次数臆测为已恢复。
- 验证：`SyncPendingOrderStatusesTest` 11 项、106 个断言通过；覆盖 30/90 分钟秒级边界、延迟首查仍按创建时间计时、最多两次及积压每轮一次、失败计次/耗尽、重入旧快照领取、手工查询不计、跨商户与共享软删除渠道、201 笔分批及每分钟调度。与主动查询、退款/拒付、指定渠道通知、webhook 路由、日志同步联跑，SQLite 内存库共 66 项、460 个断言通过；独立临时 SQLite 库完成迁移升级、回滚及重新升级，Pint dirty 与 `git diff --check` 通过。
- MySQL 实跑未完成：本机 MySQL 8.0.33 在独立临时数据目录初始化时发生 signal 11，未启动服务器或执行迁移；因此未验证 MySQL DDL/并发行为。全部 HTTP 与队列均模拟，未在业务库执行迁移或自动查询，未调用真实插件。

## 2026-10-17：主动查询已支付结果覆盖任意本地状态（当前工作区，未提交）

- 按用户要求，`OrderPaymentStatusService::queryAndApply()` 返回 `paid` 时绕过终态及人工审核状态守卫；本地已为 `paid` 时仍幂等跳过，查询非 `paid` 结果及 webhook 继续使用原有守卫。状态无变化时也刷新模型，避免并发更新后仍返回旧状态。
- 从 `pending/failed/cancelled/expired` 首次转为 `paid` 时复用 `BalanceService` 按净入账金额幂等记账并通知；曾收款状态恢复 `paid` 仅纠正状态，`SendTelegramNotification` 同步避免重复付款提醒。首次支付/失败时间、退款累计额、资金台账及人工审核事件/冻结均保留，不自动撤销退款/拒付或关闭审核。
- `BalanceService` 根据已有拒付本金流水阻止再次退款或拒付，避免订单改回 `paid` 后重复扣款。更新模型注释、架构、数据库语义及 D-17；下单服务、商户查询 API 和定时扫描范围沿用现状。
- 验证：新增 `OrderPaymentStatusQueryTest` 23 项、261 个断言通过，覆盖未支付/曾支付各状态恢复、重复查询、支付时间和退款金额保留、审核冻结保留、其他状态及 webhook 守卫、旧模型查询返回最新状态；与待支付同步、退款/拒付、指定渠道 Telegram、webhook 路由联跑，SQLite 内存库共 56 项、382 个断言通过。执行 Pint dirty 格式化及 `git diff --check`；HTTP/队列均模拟，未改写历史订单、连接业务库或调用真实外部接口。未验证 MySQL 并发锁行为。

## 2026-10-17：每半小时补查最近 48 小时的待支付订单（当前工作区，未提交）

- 新增 `PendingOrderStatusSyncService` 与 `orders:sync-pending-status` 命令，每 30 分钟查询全平台最近 48 小时创建、`pending` 且 `paid_at` 为空的订单。窗口包含起止时刻，排除未来创建及软删除订单；仅移除商户 scope，按 ID 分批处理以免更新状态后分页漏单。
- 每笔沿用订单锁定的渠道与 query 凭证，支持共享、已停用和软删除渠道；调用 `OrderPaymentStatusService::queryAndApply()` 统一处理状态映射、支付时间、账务幂等和通知。`OrderEventSyncService` 继续归档日志，更新职责说明及架构、README、部署清单。
- 缺凭证、远端异常及未知状态计入失败并继续后续订单；命令返回非零，调度使用防重叠锁和失败日志。新增日志仅记录订单标识、异常类型与网关错误码，不输出可能包含 query 凭证的原始异常。
- 验证：新增 `SyncPendingOrderStatusesTest` 6 项、45 个断言通过，覆盖支付入账/通知幂等、48 小时边界和跨商户筛选、失败隔离、共享软删渠道、201 单分批不遗漏及半小时调度；与日志同步、网关退款/拒付回归联跑，SQLite 内存库共 20 项、85 个断言通过。HTTP 均模拟；命令帮助及调度清单已核对，Pint dirty 与 `git diff --check` 通过。未在业务库执行状态同步，未调用真实插件或部署线上。

## 2026-10-17：修复订单事件同步在首次运行后持续跳过（当前工作区，未提交）

- `SyncOrderEvents` 原先使用 `now()->diffInMinutes($lastRun)` 判断同步间隔；已安装的 Carbon 3 默认返回有符号差值，历史执行时间产生负数，导致后续每轮都输出 `Not due yet`。
- 改为直接比较当前时间与“上次执行时间 + 配置间隔”。调度器仍每分钟评估，实际同步频率沿用 `order_event.sync_interval`（默认 10 分钟），到达边界即可执行，未来执行时间继续等待。
- 新增 `SyncOrderEventsTest`，覆盖首次运行、自定义间隔未到期、恰好到期、超过间隔及未来时间。旧实现复现 3 项失败；修复后 SQLite 内存库 5 项、17 个断言通过，同步服务使用模拟。未在业务库执行同步或调用真实插件，线上调度器与缓存锁状态仍需按部署环境核对。

## 2026-10-16：修复匹配商品长名称导致收款链接建单失败（当前工作区，未提交）

- 收款链接日志中的 MySQL 1406 来自 `order_matched_items.product_name` 的旧 `VARCHAR(255)`；站点商品名允许 500 字符，MATCH/VIRTUAL 与 CREATE 命中商品时原样复制名称，远端创建响应的名称也可能更长。
- 新增迁移 `2026_10_16_153313`，仅将匹配商品名称快照改为非空 `TEXT`，保留注释及已有数据，不截断名称，不更改原始商品表、公开输入协议或下单/资金计算。回滚前按字符数检查全表（含软删除行），存在超过 255 字符的名称时拒绝缩列，避免静默丢失历史快照；更新模型注释与数据库说明。
- `CheckoutLinkTest` 新增长名称真实收款请求回归，检查完整落库与网关 payload；新增 `OrderMatchedItemProductNameMigrationTest`，覆盖扩容/安全回滚保留快照、255 多字节字符可回滚、256 多字节字符软删除记录阻止回滚。
- 验证：与 `OrderMatchDiscountTest` 联跑，SQLite 内存库 48 项、290 个断言通过；独立临时 MySQL 8.0.33 同样 48 项、290 个断言通过，包含实际升级/回滚 DDL。全部远端支付请求使用模拟，临时 MySQL 使用独立目录、库与 Unix socket，已关闭清理；未连接或修改业务库。Pint dirty 与 `git diff --check` 通过。
- 部署须执行新增迁移；单独更新 PHP 文件不会扩容现有数据库字段。未重试或改写日志中的历史订单。

## 2026-10-16：按澄清取消订单时间筛选的日期默认值（当前工作区，未提交）

- 根据用户澄清，`OrderResource` 开始、结束时间初始均为空，不自动限定当天；仅选择日期时默认使用 `00:00:00` / `23:59:59`，继续允许手动调整时分秒及清空筛选。
- 保留 `defaultFocusedDate`，移除两处 `default`。结束控件通过局部 Alpine 初始化补充清空后重选的日末默认时刻，避免 Filament 清空时将时间归零；已有日期时不覆盖用户选择的时间。
- 更新 `OrderListFiltersTest`，SQLite 内存库 17 项、116 个断言通过；新增 `order-date-time-filters.test.mjs`，执行实际发布的 Filament 脚本及页面初始化代码，5 项通过，覆盖初始空值、选日期默认时间、清空重选及手动时间（含零点）的保留。JavaScript 测试以 VM 替代 Alpine 调度和 DOM，未进行真实浏览器异步交互验证。

## 2026-10-16：订单列表增加原币金额精确筛选与秒级时间范围（当前工作区，未提交）

- 平台和商户共用的 `OrderResource` 新增“原始币种金额”筛选，对 `orders.amount` 等值查询；保留金额字符串，不换汇或使用自动折扣前的 `original_amount`，同数值不同币种均可命中。空值取消条件，零金额正常筛选，非法数字返回空结果。
- 开始、结束时间改用支持时分秒的日期时间控件，按系统时区默认填入当天 `00:00:00` 和 `23:59:59`，因此首次打开默认筛选当天；使用完整创建时间的包含边界比较，保留用户选择的具体时间，清空可取消单边或全部时间限制。物流导出继续沿用当前列表筛选。
- 扩展 `OrderListFiltersTest`，SQLite 内存库 17 项、110 个断言通过，覆盖原币金额口径、精确匹配、零值/非法值/清空、默认当天及跨日秒级边界；Pint dirty 格式检查通过。未修改表结构或前端资源，未连接业务库或调用真实外部服务。

## 2026-10-16：订单列表显示实际入账金额（当前工作区，未提交）

- 平台和商户共用的 `OrderResource` 新增默认可见、可排序的“入账金额（USD）”列，直接读取订单 `settlement_amount`，使用工作区已有中文键 `admin.order.columns.amount_settled` 并补齐英文标签；快照缺失时显示占位文本，不回退成交额或冒充零额。
- 汇损已包含在实际汇率和 `converted_amount` 中，`settlement_amount` 再扣除两项支付手续费，与 `BalanceService` 入账口径一致；展示时不能重复减 `surcharge_fee`。详情页本来已有净入账字段，本次不更改资金计算、历史订单、观察者比例或成交额统计。
- 验证：`php artisan test --compact tests/Feature/Filament/OrderListFiltersTest.php`，SQLite 内存库 13 项、74 个断言通过；新增覆盖平台净额显示、商户按净额排序、缺失快照与零净额区分。执行项目要求的 Pint dirty 格式化与 `git diff --check`；无数据库迁移、前端资源或真实外部请求。

## 2026-10-15：创建支付链接失败时向订单商户发送 Telegram 提醒（当前工作区，未提交）

- `PaymentGatewayService::createPayment()` 在一次调用最终失败时派发 `PaymentLinkCreationFailed`，覆盖业务错误、连接重试耗尽、非预期响应、异常 data 类型和缺少 `pay_url`。不在共享 `request()` 内告警，避免 HTTP 重试重复提醒或其他网关接口误报；成功不发，通知异常隔离后原样抛出支付异常。
- `OrderCreationService` 唯一实际调用点传入可信本地 Order 上下文，首次建单与幂等补建共用；可选参数保持原单参数调用兼容。缺少上下文或系统订单号不匹配时仅记录提醒跳过日志，不按全局订单号查商户，也不把共享渠道所有者当作接收商户。进入 `createPayment()` 前的渠道检查、商品准备异常不在本次事件范围。
- 现有 `SendTelegramNotification` 队列订阅新事件，发送系统/商户订单号、商户 ID、来源、原币金额/折算金额、渠道代码/ID、站点 host、HTTP/PGA 错误码和失败原因。沿用商户启用的 Bot、限流及 default 队列，不回退系统 Bot。新增中英文模板并更新 Facade 签名、README 与架构。
- 入队事件只含标量快照，原因先屏蔽站点认证凭证和内联网关配置中的敏感值（含 URL 编码），截断至 1200 字符；其他字段限制 200 字符，发送前 HTML 转义。不发送原始请求、完整响应、异常对象或配置凭证。
- 验证：`/opt/homebrew/bin/php artisan test --filter='PaymentLinkCreationFailureTelegramTest|OrderCreateRetryMailTest|DesignatedOrderTelegramNotificationTest'`，SQLite 内存库 17 项、152 个断言通过；变更 PHP Pint、`git diff --check` 通过。新增测试覆盖实际商户 Bot 的模拟发送、最终重试仅一条事件、共享渠道商户隔离、脱敏/转义、通知异常不覆盖支付异常、无上下文/禁用 Bot、中英文消息及实际建单失败保留本地订单。全部 HTTP 为模拟，未发送真实 Telegram，未执行迁移或线上部署。

## 2026-10-14：按商户补算历史订单漏配汇损（当前工作区，未提交）

- 新增 `orders:recalculate-surcharge {merchant}`，支持 ID 或完整商户名、创建日期范围、默认预览、`--apply` 写入、`--include-existing` 和逐单 JSON 审计报告；未传日期时核对该商户全部未软删订单。业务计算集中在 `OrderSurchargeRecalculationService`，读取数据库最新汇损配置，保留各单历史原始市场汇率、原币金额及手续费金额，重算订单实际汇率、汇损、折算字段和净入账。
- 范围为已入账且无反向资金/争议历史的 paid/shipped/completed 订单，校验流水商户、幂等键、原净入账公式和原入账金额。USD、未支付、复杂资金单、快照缺失或异常单列原因跳过；默认仅补零汇损订单。重复执行不累加汇损，本次汇总只包含实际有变化的订单。
- 商户余额、冻结额、不可变台账、退款/争议、商品及远端订单不变。输出“含汇损 - 无汇损”和“新净入账 - 原净入账”两个差额，正数增加、负数扣减，由用户通过现有入口另做一次人工调整。写入先锁商户、再分批锁订单，整批事务；报告创建/写入失败不留下订单修改。报告保存原币计算基数及新旧快照，默认私有目录、文件权限 0600；终端列出需重建统计的支付日期。
- 更新 [操作手册](../doc/order-surcharge-recalculation.md)、README 命令索引、架构、数据库口径及 D-16。新单原有计算逻辑未改；本命令只修复指定历史漏配，不把快照改写作为日常行为。
- 验证：`/opt/homebrew/bin/php artisan test --filter='RecalculateOrderSurchargeTest|GatewayRefundChargebackTest|ApplicationAutoDiscountTest'`，SQLite 内存库 30 项、256 个断言通过，其中新命令 17 项、161 个断言。覆盖正负/固定汇损、历史汇率、最新配置绕过旧缓存、手续费/原币/商品/余额/台账保留、日期边界、商户/软删隔离、复杂单跳过、关联商户异常、重复执行、报告失败后两笔 UPDATE 整批回滚。变更 PHP 语法、Pint、`git diff --check` 通过；命令帮助可发现。未连接业务库运行修复、未验证 MySQL 并发锁、未执行迁移或真实外部调用。

## 2026-10-13：支付网关 webhook 接受自定义域名回调（当前工作区，未提交）

- `routes/api.php` 将订单状态 webhook 移出 `API_DOMAIN` 域名组，修复收款链接通过客户域名建单后，WordPress 向同域 `callback_url` 回调时路由不匹配的 404。URL 路径、路由名称、原始 body 验签及状态/账务编排沿用原实现；商户 create/query/ship 接口保留域名限制与 `api.auth`。
- 新增 `PaymentGatewayWebhookRoutingTest`，在明确配置 API 域名的情况下加载实际路由，验证自定义/API 域名的有效签名回调能到达状态服务、缺失/无效/原始 body 不匹配签名被拒绝、商户接口仍限制域名并鉴权。更新架构、D-15、README 与部署变量说明。
- 验证：`/opt/homebrew/bin/php artisan test --filter='PaymentGatewayWebhookRoutingTest|GatewayRefundChargebackTest'` 在 SQLite 内存库 12 项、42 个断言通过；变更路由及测试 Pint、`git diff --check` 通过。未发起真实网关请求、未执行数据库迁移或线上部署；生产如有路由缓存，部署时需重建（`php artisan route:cache`）。已失败的历史通知是否仍有插件重试需按线上情况核对。

## 2026-10-13：收款链接 Google 检索限定国家，地址按 PayPal 国家规则整理（当前工作区，未提交）

- `resources/views/checkout/show.blade.php` 的 Google Places 检索跟随国家下拉框选择，未选择时限制到首个可选国家；避免旧版组件最多同时限制 5 个国家导致多国家配置失效。结果回填前检查国家白名单及当前检索国家。
- 按用户补充的 PayPal REST 要求修正最初“所有国家都取简称”的方案：新增 `CheckoutAddress` 与共享 JSON 省州表，按官方表处理 11 个国家，澳大利亚按澳邮规则补充。例如 Tokyo → `TOKYO-TO`、Maharashtra 保留全名、Quintana Roo → `Q ROO`；意大利取二级省而非一级 region，英国取 county。未列出规则的国家保留全称/手动输入，不声称具备全部国家地区白名单。
- `CreateCheckoutOrderRequest` 对手动省州输入也做归一化和校验；有映射表的国家必填有效省州，Service 再校验以覆盖直接调用。省州值沿用现有字段落库并发给 WordPress 的 billing/shipping `state`。商户 API 协议不变，没有数据库结构变更。
- 城市取 `locality` / `postal_town` 的城镇语义，英国优先邮政城镇；移除社区兜底。缺少城镇、省州、邮编时清空旧值，切换国家清空旧地区字段。Google 请求固定英文，减少名称语言差异。
- 更新 [收款链接手册](../doc/checkout-link.md)、架构及字段口径；新增 `CheckoutAddressTest` 与 JavaScript 行为测试，扩展 `CheckoutLinkTest` 检查省州归一化、落库及网关协议字段。
- 验证：`node --test tests/JavaScript/checkout-autocomplete.test.mjs` 19 项通过；`/opt/homebrew/bin/php artisan test --filter='CheckoutAddressTest|CheckoutLinkTest'` 在 SQLite 内存库 31 项、1319 个断言通过；Pint、`npm run build`、`git diff --check` 通过。构建提示 Node 20.1.0 低于 Vite 要求。未调用真实 Google / PayPal API，远端 WordPress 插件的 PayPal 请求构造不在此仓库，未进行线上验证。
- 后续核对无 Google Key 路径：新增无 Key 的 US/CA/IT 省州名称提交归一化测试，与无效省州拒绝测试联跑 2 项、24 个断言通过，Pint 和 diff 检查通过。已知限制：CountriesNow 下拉数据仍不等于 PayPal 地区表，层级/名称不匹配可能在本地拒绝；城市没有真实性校验。手册已说明，未将其描述为所有国家地址均可通过。

## 2026-10-13：浏览器语言头不再因订单字段过短导致建单失败（当前工作区，未提交）

- 线上收款链接日志显示正常浏览器 `Accept-Language` 多语言列表超过 `orders.accept_language` 的 VARCHAR(20)，而收款请求允许 255 字符，MySQL 因字段过长拒绝插入。
- 新增迁移 `2026_10_13_000002` 将字段扩大为 nullable VARCHAR(255)，保留字段注释和历史值；`OrderCreationService` 统一在写库前限制到 255 字符，覆盖 API、收款链接等建单入口。未修改原始建表迁移。
- `CheckoutLinkTest` 新增真实语言列表完整保存和直接调用建单 Service 的超长元数据截断测试；更新数据库说明。
- 验证：使用 `/opt/homebrew/bin/php`，SQLite 内存库联跑 `CheckoutLinkTest`、`OrderCreateRetryMailTest`，26 个测试、137 个断言通过；三个 PHP 文件 Pint 及 `git diff --check` 通过。未执行生产迁移或真实支付请求，未验证 MySQL DDL；SQLite 不强制 VARCHAR 长度，不能将测试通过视为 MySQL 字段容量验证。
- 部署必须执行新增迁移，单独更新 PHP 代码无法解决旧 VARCHAR(20) 的限制。回滚收窄字段前须检查是否已有超过 20 字符的数据，避免截断历史数据。

## 2026-10-13：收款链接可配置建单后的自动跳转（当前工作区，未提交）

- 新增迁移 `2026_10_13_000001`，`checkout_links.auto_redirect` 默认 true，保留已有链接自动跳转行为；模型增加可写字段与布尔转换，后台创建/编辑增加开关及中英文说明。
- `CheckoutLinkController` 根据服务端链接配置决定是否自动进入 `pay_url`。关闭时通过 GET `/c/{slug}/payment` 展示地址及付款按钮，避免刷新重复建单；展示页保留 Host、启用校验并按会话订单、商户和收款链接限定访问。无 `pay_url` 时沿用托管付款页兜底。
- 新增 `checkout/payment.blade.php`、英文客户文案和路由，更新架构、数据库和收款链接手册。测试覆盖默认跳转、开关保存/编辑、关闭展示、提交参数不能覆盖配置、刷新、会话/Host/链接隔离。
- 联跑发现旧测试固定断言匹配后的 subtotal，和已有“匹配超额转折扣”实现不一致；改为核对原始商品明细及 subtotal-discount 净额，没有改动下单匹配逻辑。
- 验证：使用 `/opt/homebrew/bin/php`，SQLite 内存库联跑 `CheckoutLinkTest`、`CheckoutLinkFormTest`，32 个测试、153 个断言通过；补充编辑开关断言后 `CheckoutLinkFormTest` 再跑 9 个测试、44 个断言通过。变更 PHP 文件 Pint、`git diff --check` 通过；`npm run build` 成功，但提示本机 Node 20.1 低于 Vite 要求（20.19+ / 22.12+）。
- 部署需执行新增迁移；未对业务库执行迁移，未验证生产 MySQL 迁移，没有真实外部支付请求。

## 2026-10-10：修复商户通知重试重复创建（当前工作区，未提交）

- 线上错误显示调度器重复插入同订单/通知类型的第 2 次尝试。核对代码发现 `createNextAttempt()` 没有清空上一条失败记录的 `next_retry_at`，导致每次扫描重复领取，并因唯一键冲突中断本轮扫描。
- `OrderNotificationAttempt` 在事务中锁定源记录，重新校验到期及次数，创建下一次尝试并清空旧重试时间；若下一次已存在，仅清理旧调度标记，不覆盖结果或重新发送。保留金融/通知审计记录与唯一约束。
- `OrderNotificationService` 提交后投递新尝试，重复领取返回 null；`ProcessDueOrderNotifications` 仅绕过商户 scope，保留软删除过滤，按实际新投递数量报告。下一轮扫描可自动清理旧标记并继续处理其他订单，不需要手工删除历史记录。
- 新增 `OrderNotificationRetryTest`：覆盖陈旧模型重复领取、历史重复调度标记、继续处理其他订单、软删除记录排除、到期限制及完整五次失败链。与 `OrderCreateRetryMailTest`、`GatewayRefundChargebackTest` 在 SQLite 内存库联跑，13 个测试、67 个断言通过；四个 PHP 文件 Pint 及 `git diff --check` 通过。未验证真实 MySQL 并发锁、未执行生产命令或外部回调。
- 部署需重启通知队列 worker 以载入新代码。事务提交和队列投递仍是两个步骤，不提供队列投递失败的自动补偿。

## 2026-10-10：观察者状态归并、日期筛选和订单导出（当前工作区，未提交）

- 新增 `ObserverOrderStatus`，观察者端仅展示支付成功、退款/部分退款、拒付、争议中四组状态；待发货（paid）、已发货、已完成归入支付成功，争议审核中与争议中归入争议中。其他状态在 Resource 查询入口排除，详情与列表共用展示口径。
- 观察者 `OrderResource` 增加创建日期范围，包含起止当天。`ListOrders` 增加 CSV 导出，`ObserverOrderExportService` 按当前筛选/搜索导出所有匹配记录（不受分页限制），重新校验渠道及状态范围，金额保持观察者显示比例，不输出未折算金额或额外客户字段；增加中英文文案。
- 更新架构说明，新增 `ObserverOrdersTest`，覆盖状态分组、其他状态隐藏、已删除授权渠道、日期边界、跨页搜索导出、渠道隔离和金额折算。
- 验证：使用 `/opt/homebrew/bin/php`，SQLite 内存库联跑 `ObserverOrdersTest` 与 `ObserverPaymentMethodsTest`，5 个测试、107 个断言通过；变更 PHP 文件 Pint、`git diff --check` 通过。没有迁移、前端资源或真实外部请求。

## 2026-10-08：观察者可分配已删除支付方式（当前工作区，未提交）

- `ObserverResource` 的支付方式分配选项包含软删除渠道，保留 `PaymentMethod` 的租户可见范围；`Observer::paymentMethods()` 包含软删除关联，编辑账户时回显并保留已有分配。
- 新增 `ObserverPaymentMethodsTest`，覆盖软删除渠道分配、编辑保留、商户级管理员越权提交被拒绝及管理范围内渠道可分配。
- 验证：`/opt/homebrew/bin/php artisan test --filter='ObserverPaymentMethodsTest|OrderListFiltersTest|LogisticsTemplateTest'` 在 SQLite 内存库通过 22 个测试、106 个断言；本次三个 PHP 文件 Pint 及 `git diff --check` 通过。未涉及数据库迁移或外部请求。

## 2026-10-08：订单导出按当前筛选范围，筛选包含已删除渠道（当前工作区，未提交）

- `ListOrders` 取消平台账号必须选定单个商户的导出限制，沿用列表筛选和搜索，并显式限定 `manageableMerchantIds()`。超管可跨商户导出，商户级管理员只可导出名下商户，普通商户只可导出自身订单；保留物流权限检查。
- `LogisticsImportService::generateTemplate()` 支持商户 ID 为 null，保留查询全局 scope；传入单商户 ID 时追加条件，不再绕过租户 scope。克隆查询避免改写列表查询。物流上传沿用原有规则。
- `OrderResource` 支付方式筛选加入 `withTrashed()`，包含软删除渠道并保留现有租户可见范围。同步架构说明及 `OrderListFiltersTest`。
- 验证：使用 `/opt/homebrew/bin/php`，SQLite 内存库运行 `OrderListFiltersTest`、`LogisticsTemplateTest`，20 个测试、77 个断言通过；四个变更 PHP 文件 Pint 检查及 `git diff --check` 通过。未涉及迁移或真实外部请求。

## 2026-09-30：应用级自动折扣（当前工作区，未提交）

- Application 后台增加默认关闭的自动折扣开关；统一建单入口在原始金额校验后、费用计算前按原币种随机减免。当前边界采用不超过 200 减 0.01～0.10、超过 200 减 0.01～0.50；极小金额保留至少 0.01，不足减免时跳过。
- 新增迁移、Application/Order 模型字段：`original_amount` 保存请求金额，`auto_discount` 保存减免快照。幂等比较原始金额，远端失败补单及开关变化不重复抽取。与现有未提交的商品匹配折扣变更兼容。
- 更新中英文应用表单文案、架构/数据库说明及 API 金额和重试说明。查询及通知继续发送实际付款金额，客户端重试使用原始请求金额。
- 验证：系统默认 PHP 7.4 不满足依赖，改用 `/opt/homebrew/bin/php`（8.2.6）；SQLite 内存库联跑 `ApplicationAutoDiscountTest`、`OrderMatchDiscountTest`、`OrderCreateRetryMailTest`，8 个测试、134 个断言通过。核心 PHP 文件 Pint、表单及翻译语法检查、`git diff --check` 通过。
- 未对业务库执行迁移，未验证 MySQL 迁移；部署需先运行新增迁移。所有支付请求均使用测试替身。

## 2026-09-30：自动匹配尾件按原价计入，超额转订单折扣

- 修改 `OrderItemService`、`OrderCreationService`：尾件不改价、不改名；超额累加到订单 `discount`，同步商品小计及折算金额，网关折扣只抵扣一次。
- 根据未修改的原始明细恢复补单目标，避免重试累计折扣；CREATE / COPY / 同站点直连仍使用原始明细金额。
- 新增 `OrderMatchDiscountTest`，覆盖尾件、小额、恰好匹配、换汇截断、商品容量、既有折扣和重试；联跑 `OrderCreateRetryMailTest`，SQLite 内存库通过 4 个测试。无表结构变更，未连接真实支付网关。

## 2026-09-28：建立 AI 开发交接文档

### 变更与范围

- 建立根目录 `AGENTS.md`，提供阅读顺序、文档入口、关键业务边界和验证约定。
- 建立 `docs/architecture.md`、`database.md`、`decisions.md` 及本记录；内容依据 Service、模型、路由、迁移、测试源码整理。
- 更新 README 文档索引，连接新的开发文档和实际存在的 `doc/` 文件。
- 本次为文档整理，不更改业务代码和数据库。既有 `doc/` 继续作为接口/部署操作手册。

### 核对基线

- 整理开始时 Git HEAD：`dd77cee`（2026-09-28，标题 `opt`）。该提交将 API 文档改名为 `doc/api.md`，并将两份插件协议移入 `doc/wordpress/`。
- 整理开始时工作区已有 `app/Services/OrderCreationService.php` 修改：注释普通下单的应用域名一致性校验。最终核对时 HEAD 已前进到 `2186c3e`，该修改已提交。此代码及提交均不是本次文档任务执行的操作；具体行为见 [D-05](decisions.md#d-05-下单域名策略)。
- 新文档中的“已实现”来源于代码核对，不代表生产环境部署状态，也不代表本次运行过对应测试。

### 已确认的旧资料差异

| 主题 | 旧资料叙述 | 当前依据 |
|---|---|---|
| 普通下单回跳域名 | 必须等于应用网站域名 | `2186c3e` 已注释该校验；指定渠道的域名校验仍存在。`OrderCreationService` |
| 网关退款/拒付 | 只改订单状态，人工扣款 | 自动尝试记账，业务失败告警并保留补录。`OrderPaymentStatusService`、`GatewayRefundChargebackTest` |
| 风控范围和时区 | 商户/支付组时区口径 | 按渠道 ID 跨商户、系统时区、首次付款时间统计。`PaymentService` |
| 网关请求认证 | 标准 Basic Auth 或明文 Authorization | 当前实际发送 query 凭证。`PaymentGatewayService::client()` |
| 商户通知签名 | 仅顶层排序等旧描述 | 与入站 API 共用递归规范化签名。`SignatureCanonicalizer` |
| 调度清单 | 部署文档列出 8 个任务 | 当前 12 个条目，包括两项统计及两项收款域名/Cloudflare 任务。`routes/console.php` |
| 文档路径 | README 引用多份已删除/移动文档 | 本次已修正 README 索引；正文和代码注释中的旧路径仍可能存在 |

以上差异已在新交接文档中说明；旧 README/接口/部署手册的相关正文尚未逐段改写。涉及这些模块时先核对代码，尤其不要按旧文档逆转已实现的账务行为。

### 验证与后续

- 文档验证：核对新文档相对链接、引用的源码路径、Markdown 围栏与 diff 空白问题。
- 未运行 PHPUnit、前端构建、迁移或外部集成：此次只修改文档，不能将“测试文件已阅读”记为“测试通过”。
- 测试环境注意：`phpunit.xml` 默认 SQLite 内存库，迁移包含 MySQL 特有表达式；具体兼容性及生产 MySQL 迁移需要在独立任务中验证。
- 后续同步对外接口文档中的域名策略描述；本记录保留整理时的基线变化。

## 后续记录模板

```markdown
## YYYY-MM-DD：变更名称

- 变更与原因：说明用户可观察的行为以及为何修改。
- 影响范围：入口、Service、模型/迁移、任务或外部协议。
- 决策关联：D-xx（如涉及新决策，在 decisions.md 追加）。
- 数据与部署：是否需迁移、回填、配置或队列重启。
- 验证：实际执行的命令、结果；未运行的检查及原因。
- 遗留事项：明确尚未解决的差异，不把计划写成已完成。
- 提交：已存在时填写真实提交号；未提交时注明工作区修改。
```
