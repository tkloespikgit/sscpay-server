# 用 Sparrow 创建 BTC 收款钱包、接入后台并归集

本教程适用于本系统的 **BTC 主网和 BTC 测试网**，使用 Sparrow 桌面版的单签原生隔离见证钱包（Native Segwit / P2WPKH）、账户 0。上线前先确认站点已部署服务端本地派生版本。整个流程分三个角色：付款测试用的发送钱包、专供订单使用的收款钱包，以及由你控制的归集目标钱包。正式收款和测试收款分别建钱包。

## 1. 在 Sparrow 创建专用收款钱包

1. 从 Sparrow 官网下载安装包，按下载页说明验证签名。首次启动时选择连接方式。正式使用建议连接自己或可信的 Bitcoin Core 节点或 Electrum 服务器；查看地址和导出公钥可以离线完成。[官方下载与验证](https://sparrowwallet.com/download/) · [官方入门图解](https://sparrowwallet.com/docs/quick-start.html)
2. 选择网络。正式钱包用 **Mainnet**。本系统测试渠道叫 `bitcoin-testnet`；让管理员先确认当前 RPC 和创世区块对应的具体测试网。若为 Testnet3，在 Sparrow 的 `Tools → Restart In` 中选 Testnet3，或退出后用 `-n testnet` 启动。Testnet3、Testnet4、Signet 的地址都可能以 `tb1` 开头，须按实际节点选网。[Sparrow 网络选项](https://github.com/sparrowwallet/sparrow#readme) · [本站测试网核验](deployment.md#321-btc-测试网络钱包和平台凭证)
3. 选 `File → New Wallet`，命名，例如 `BTC-Orders-Test` 或 `BTC-Orders-Main`。在 `Settings` 选 `Single Signature` 和 `Native Segwit (P2WPKH)`。
4. **测试用软件钱包**：选 `New or Imported Software Wallet → Mnemonic Words (BIP39)`，选择词数，点 `Generate New`。离线按顺序备份助记词，按 `Confirm Backup → Re-enter Words` 完成回填校验，再点 `Create Keystore → Import Keystore → Apply`，设置钱包文件密码。若启用了 BIP39 附加口令，单独备份它；恢复时还需要它。钱包文件密码用于解锁本机文件。[Sparrow 建钱包图解](https://sparrowwallet.com/docs/quick-start.html#creating-your-first-wallet)
5. **正式收款使用硬件钱包时**，在硬件上创建并备份种子。在 Sparrow 的第 4 步选 `Connected Hardware Wallet`（USB）或 `Airgapped Hardware Wallet`（二维码或 SD 卡），按设备提示导入公开账户并保存。签名时再用该硬件。助记词和私钥只由持有人在钱包端保管。[USB 硬件钱包示例](https://sparrowwallet.com/docs/connected-wallet.html) · [隔离硬件钱包示例](https://sparrowwallet.com/docs/airgapped-wallet-sdcard.html)
6. 正式启用前，用硬件自带的备份校验功能，或在可信的离线设备上做一次备份恢复演练。确认恢复后的账户路径和前两个接收地址与原钱包一致，再保管好备份。

## 2. 取出本系统需要的接收分支公钥

Sparrow 的 `Settings → Keystore` 显示**账户公钥**。本系统从收到的扩展公钥直接派生订单索引，因此后台要填这个账户下面的 **`/0` 接收分支公钥**。主网和测试网使用的路径如下。[BIP84 规范及公开示例](https://bips.dev/84/)

| 用途 | BTC 主网 | BTC 测试网 |
| --- | --- | --- |
| Sparrow 账户 0 | `m/84'/0'/0'` | `m/84'/1'/0'` |
| 交给后台的接收分支 | `m/84'/0'/0'/0` | `m/84'/1'/0'/0` |
| Sparrow 用于校验的两个地址 | 上述分支下的 `/0`、`/1` | 同左 |
| 全新分支的第一个订单地址 | `m/84'/0'/0'/0/2` | `m/84'/1'/0'/0/2` |

1. 在原收款钱包的 `Settings → Keystore` 核对 `Derivation` 与表中账户路径一致，复制账户扩展公钥。主网通常显示 `xpub` 或 `zpub`，测试网显示 `tpub` 或 `vpub`。Sparrow 的格式切换按钮只改变编码；下面的小工具会派生实际的 `/0` 分支。
2. 打开 `Addresses` 页的 **Receive Addresses**，找到接收索引 `0` 和 `1`，即路径末尾为 `/0/0` 和 `/0/1` 的两行。分别复制完整地址。旁边的 `Change Addresses` 是找零地址。可以同时记下接收索引 `2`，供首单核对。
3. 在可信的管理电脑上把随文的 [sparrow-receive.py](sparrow-receive.py) 保存到一个空目录，打开该目录的终端。电脑需要 Python 3。先联网为这个目录安装指定版本的公共派生库。以下两组命令按操作系统二选一。[embit 0.8.0 发布页](https://pypi.org/project/embit/0.8.0/)

   **macOS / Linux**

   ```sh
   python3 -m venv .venv
   .venv/bin/python -m pip install "embit==0.8.0"
   ```

   **Windows PowerShell**

   ```powershell
   py -3 -m venv .venv
   .\.venv\Scripts\python.exe -m pip install "embit==0.8.0"
   ```

4. 安装好后可以断网。在同一目录运行 `.venv/bin/python sparrow-receive.py`（macOS / Linux）或 `.\.venv\Scripts\python.exe .\sparrow-receive.py`（Windows）。依提示粘贴 **账户公钥**，然后依次粘贴第 2 步**从 Sparrow 独立抄出的**两个地址。公钥输入时屏幕隐藏字符，粘贴一次按回车即可。整个步骤只用公开资料，账户公钥也应保密，因为它能关联整组地址。
5. 看到「两个接收地址均与 Sparrow 一致」后，复制输出的 `extended_public_key`、`recovery_address_0`、`recovery_address_1` 三个值。最后一行是索引 2 的预期地址，用于验收。若校验失败，先核对网络、账户、脚本类型及两个地址的顺序。日后查看和归集资金，仍打开**最初创建的 Sparrow 钱包**。

## 3. 在后台创建 BTC 支付方式

进入 **支付配置 → 支付方式 → 创建**。为目标商户新建方式，或由管理员将共享渠道授权给目标商户。支付类型选「区块链支付」，配置模板选 `Crypto / Bitcoin`。测试渠道手动选择测试网，模板默认主网。可为每个独立商户设置专用收款账户，便于分清资金归属。[后台配置及模板说明](deployment.md#322-支付方式配置填写表)

| 字段 | 填什么 |
| --- | --- |
| 名称和代码 | 例如「BTC 测试收款」和唯一代码 `btc_sparrow_test` |
| 配置版本、资产 | `1`、`BTC` |
| 网络 | 正式 `bitcoin-mainnet`，测试 `bitcoin-testnet` |
| 只读扩展公钥 `extended_public_key` | 工具输出的接收分支 `xpub…` 或 `tpub…` |
| 恢复地址 `recovery_address_0`、`recovery_address_1` | 已与 Sparrow 核对的索引 0、1 地址，保持顺序 |
| 派生兼容方案 | `tatum-v3-bitcoin-v1` 是既有配置标识，本地派生版本继续使用 |
| 确认策略 | `bitcoin-configured-v1` |
| 代币合约 | BTC 留空 |

按商户约定填写手续费、限额并启用渠道。将渠道加入启用的支付组，将应用绑定到该组。验收时使用只含这一个 BTC 渠道的测试组，确保订单走到刚配置的钱包。

管理员还应在 **系统配置 → 区块链收款** 核对本环境的确认数、创世哈希、Tatum 行情和链上读取凭证、回调域名与 HMAC、订阅／核验／补查／入账开关及新下单开关，并确认调度器和队列正在运行。派生地址在本地完成，付款页进入可支付状态还需要报价和监听就绪。[平台前置配置](deployment.md#32-区块链系统配置与升级)

## 4. 用第一笔订单验证能收款

1. 在相同的测试网络准备独立发送钱包，先给发送钱包准备测试 BTC。用刚绑定的应用创建一笔满足渠道限额的小额法币订单，打开返回的付款链接，等待页面显示 BTC 金额、地址和到期时间。
2. **转账前比地址。** 全新且专用的分支首次预留索引 2，页面应与 Sparrow 的第三个接收地址 `/0/2` 逐字相同。已经用过的分支会继续计数，包含失败或过期订单占用的索引；按这笔报价实际分配的索引核对。需要查索引时，请管理员按商户、订单及当前收款地址查看 `crypto_address_allocations.derivation_index`。若不一致，停在这里。索引 0、1 只用于校验。
3. 在报价有效期内，用独立发送钱包向**付款页显示的订单地址**支付精确 BTC 数量，矿工费由发送钱包另付。记录订单号、地址、BTC 数量和交易 ID（txid）。等达到配置的确认数，同时检查 Sparrow 已收到对应输出、后台订单已支付、加密资产流水已入账。Sparrow 的链上实收与平台扣除服务费后的净额可分别核对。[系统端到端验收步骤](deployment.md#323-从下单到到账的测试顺序)
4. 完成下面的一笔小额测试归集，确认目标钱包能收到。切到主网时，用正式专用钱包重做公钥和两地址核对，再用一笔小额主网订单验证实际链上收付。

## 5. 用 Sparrow 把多笔收款归集到金库

1. **准备目标地址。** 打开自己控制的独立金库钱包，在 BTC 同一网络的 `Receive` 页面取一个新地址。若金库使用硬件钱包，在设备屏幕上核对完整地址。目标应独立于平台分配给顾客的订单地址。
2. **选择本次归集的款项。** 打开原 Sparrow 收款钱包并同步。进入 `UTXOs`，每一行是一笔可花费交易输出。按已确认的订单核对收款地址、数量及 `txid:vout`（交易 ID 和输出序号）。按住 Ctrl 或 macOS 的 Cmd 多选属于同一资金归属的输出，点 **Send Selected**。第一次只选一笔小额输出。
3. **填收款人和费用。** 在 `Pay to` 粘贴金库地址，在 `Label` 填归集日期或批次。如要归集全部选中款项，点 **Max**，按当前网络状况选择费率（单位 `sat/vB`）。在交易预览中检查实际所选输入。全额归集且只有一个目标输出时，**目标到账 = 所选输入总额 − 矿工费**；指定固定金额时还要核对找零回到了自己的钱包。
4. **复核后签名。** 点 `Create Transaction`，核对网络、每个输入、目标地址、目标金额、矿工费总额及所有找零输出。点 `Finalize Transaction for Signing`。软件钱包点 `Sign` 并在本机解锁；USB 硬件钱包在设备屏幕确认后签名；隔离硬件钱包用 `Save PSBT` 导出待签交易，在离线设备签名，再回 Sparrow 用 `Load PSBT` 载入已签文件。设备支持时也可用二维码交换 PSBT。[Sparrow USB 签名](https://sparrowwallet.com/docs/connected-wallet.html#sending-bitcoin) · [Sparrow 离线签名](https://sparrowwallet.com/docs/airgapped-wallet-sdcard.html#sending-bitcoin)
5. **广播并对账。** 最终核对金额与地址后点 `Broadcast Transaction`。保存本批次的输入清单、目标地址、实际矿工费和新的归集 txid。在金库钱包确认到账后再做下一批。若广播提示超时，先按这笔 txid 查询原交易状态，再决定是否重试。
6. **平台账务单独处理。** 自有收款钱包转到自有金库属于内部归集，平台的订单入账和商户账面余额不会因此扣减。若这笔转账实际是履行商户取款，另按「加密资产取款」的审核与核销流程关联凭证。多输入合并也会在链上关联这些订单地址，按商户和资金归属分批。

### Sparrow 同步后仍缺少部分订单收款

普通钱包默认向前扫描连续 20 个未使用地址。大量未付款或过期订单可能已经占用了这些索引，使后面确实收到款的地址落在扫描范围之外。先核对网络和分支，再到 `Settings → Advanced → Gap Limit` 增大扫描范围，点 `Close → Apply` 并等待同步。例如新恢复的钱包需要看到索引 80，而此前的地址都未使用，可把范围调到至少 81，再核对订单地址和原始 txid。[Sparrow 官方恢复说明](https://sparrowwallet.com/docs/faq.html#ive-restored-my-wallet-but-some-of-my-funds-are-missing)
