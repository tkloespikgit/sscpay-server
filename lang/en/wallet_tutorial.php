<?php

return [
    'title' => 'Wallet walkthrough',
    'back' => 'Payment methods',
    'download' => 'Download and verify',
    'install' => 'How do I install a verified package?',
    'platforms' => [
        'Windows x64' => 'Quit any older version. Check the installer and certificate fingerprints, run the EXE and open the wallet from Start.',
        'macOS 13+' => 'Apple Silicon only. Unzip and drag SSCPay Wallet.app to Applications. The app is not notarized by Apple and macOS may block it.',
        'Linux x64' => 'As a regular user, unpack into a fresh ~/.local/opt/sscpay-wallet folder. Launch sscpay-wallet from a local desktop with a sandbox and keyring.',
    ],
    'navigation' => 'Chapters',
    'step' => 'Jump to step',
    'web' => 'SSCPay panel',
    'desktop' => 'Desktop wallet',
    'checkout' => 'Checkout',
    'zoom' => 'Enlarge image',
    'close' => 'Close image',
    'previous' => 'Previous',
    'next' => 'Next',
    'reset' => 'Start again',
    'scope' => 'Your access',
    'test' => 'Testnet only',
    'notice' => 'To run independently, choose 扫描收款地址 on the wallet home screen and enter a range and trusted node. Pair and sync to send sweep reports. Screenshots show paired examples using simulated orders. Mainnet is read-only by default. Never copy sample addresses, contracts or amounts.',
    'sample' => 'Demo screenshot',
    'actual' => 'Actual size',
    'fit' => 'Fit to window',
    'asset' => 'Asset',
    'compare' => 'Compare fees for all five assets',
    'cost' => 'How fees are paid',
    'method' => 'How to sweep',
    'jump' => 'Skip to manual sweep',
    'shared' => 'Shared step, use your own channel',
    'btc_sample' => 'BTC example for both BTC and LTC',
    'budget' => 'Fees and limits',
    'budget_hint' => 'The figures are examples. Check the maximum fee in the preview and the final fee on chain. Daily automation limits use UTC.',
    'fees' => [
        'trc20' => [
            'cost' => 'Use available energy and bandwidth. If needed, authorize TRX funding or delegation from existing stake.',
            'method' => 'Check activation and resources per address. Wait for finality between steps, then verify the USDT transfer and any resource or fee recovery.',
        ],
        'erc20' => [
            'cost' => 'Gas is paid in ETH. The fee account can cover a shortfall once. The full USDT amount goes to the treasury.',
            'method' => 'Simulate each transfer. Confirm any funding before sending USDT. Recover leftover ETH only when eligible.',
        ],
        'eth' => [
            'cost' => 'Reserve the maximum gas cost from the receipt and send the remaining ETH. No top-up is needed.',
            'method' => 'Check the amount and gas limit per address and sign once. Lower actual fees can leave some ETH behind.',
        ],
        'btc' => [
            'cost' => 'Fees come from the BTC batch. Use sat/vB for the rate cap and sat for the fee cap.',
            'method' => 'Batch addresses from one source into a native P2WPKH treasury (tb1q…). Automation processes one address at a time.',
        ],
        'ltc' => [
            'cost' => 'Fees come from the LTC batch. Use litoshi/vB for the rate cap and litoshi for the fee cap.',
            'method' => 'Batch addresses from one source into a transparent P2PKH treasury (m… or n…). Automation handles one address at a time.',
        ],
    ],
    'chapters' => [
        'setup' => 'Get started',
        'import' => 'Import settings',
        'pairing' => 'Pair and receive',
        'manual' => 'Manual sweep',
        'auto' => 'Auto sweep',
    ],
    'steps' => [
        'download' => [
            'title' => 'Download and verify',
            'instructions' => [
                'Check the version' => 'Open Download and verify, or use the sweep guide in Payment methods. Wait if no release is available.',
                'Select your platform' => 'The example shows Apple Silicon on macOS 13+. Windows and Linux each have their own x64 package.',
                'Get the manifest and signature' => 'Keep all three files from the same row together. Verify with a trusted key and expected version using the guide before installing.',
            ],
            'tip' => 'The version and hashes shown are examples. First verify and manually install an official release (0.9.6 or later). Paired wallets check at startup, after online pairing and every six hours. You can also select 检查更新 at the bottom of the wallet. An offline list alone cannot enable updates. After download and verification, choose 稍后提醒 to defer or 立即安装 to install. Confirm in the system dialog. The wallet waits for pending transfers to clear before restarting. Stop if verification fails or your system blocks installation.',
        ],
        'home' => [
            'title' => 'Open SSCPay Wallet',
            'instructions' => [
                'First time here' => 'On your own computer, choose Create a new wallet (创建新钱包). The next steps use a test wallet.',
                'Have a backup?' => 'Choose 打开加密备份 and select your original .backup file. Check the wallet ID and addresses.',
                'Recover from words' => 'Use 用助记词恢复 with the original 24 words, network and any passphrase. Verify the result before proceeding.',
            ],
            'tip' => 'Choose one route. Each custodian must use a separate wallet.',
        ],
        'create' => [
            'title' => 'Create a test wallet',
            'instructions' => [
                'Name the wallet' => 'Choose a name that identifies the custodian and purpose.',
                'Select 测试网络' => 'Use test assets. If you set a BIP39 passphrase, store it separately offline. Recovery requires the exact passphrase.',
                'Generate and verify' => 'Click 生成助记词. Write down the 24 words in order offline, then complete the check in the app.',
            ],
            'tip' => 'The recovery screen is deliberately omitted. Never photograph, share or upload your words.',
        ],
        'backup' => [
            'title' => 'Encrypt and test your backup',
            'instructions' => [
                'Choose a unique password' => 'Protect the local backup with a dedicated password of 12 to 256 characters.',
                'Confirm the password' => 'The password decrypts the file. Keep any BIP39 passphrase as well.',
                'Save and test' => 'Keep the .backup file and password separate. Test recovery on a trusted device and compare wallet ID, fingerprints and addresses.',
            ],
            'tip' => 'Keep the backup private. Only the public payment configuration JSON goes to the panel.',
        ],
        'overview' => [
            'title' => 'Check the receiving branch',
            'instructions' => [
                'Choose the asset' => 'Select your asset on the left. The example shows USDT on Shasta. Check your own network.',
                'Compare identifiers' => 'Match the fingerprint and addresses /0 and /1 with the panel during import. Order addresses start at index 2.',
                'Export payment settings' => 'Use 导出支付配置 at the top right. 保存加密副本 saves a private backup instead.',
            ],
            'tip' => 'Screens use several demo wallets. Always compare against the wallet you restored and verified.',
        ],
        'export' => [
            'title' => 'Export the public configuration',
            'instructions' => [
                'Optional ERC20 contract' => 'BTC, LTC and ETH are included. For USDT-ERC20, confirm the Sepolia test contract with your administrator.',
                'Set the TRC20 test contract' => 'Use the Shasta test contract registered on your site. A blank field skips USDT on that network.',
                'Save the JSON' => 'Check the asset count and save sscpay-payment-config.json without modifying its name or contents.',
            ],
            'tip' => 'Never copy example contracts. The file contains extended public keys. Only share it with your trusted SSCPay site.',
        ],
        'list' => [
            'title' => 'Find the import action',
            'instructions' => [
                'Open Payment methods' => 'Under payment settings, open Payment methods. Check which account is signed in.',
                'Open the import window' => 'Select 导入钱包配置. Have the public JSON file you exported ready on your device.',
                'Check custody' => 'The example shows merchant-owned channels after import. A shared system channel remains with its original custodian.',
            ],
            'tip' => 'If the button is missing, ask your administrator to check payment and import permissions and two-factor authentication.',
        ],
        'upload' => [
            'title' => 'Select only the public JSON',
            'instructions' => [
                'Choose the file' => 'Select the original sscpay-payment-config.json. Keep the filename, extension and contents unchanged.',
                'Wait for the preview' => 'The import button is disabled at first. Once validation succeeds, review each available channel.',
            ],
            'tip' => 'Never upload a .backup file, private key, recovery phrase or pairing code. Cancel if you picked the wrong file.',
        ],
        'confirm' => [
            'title' => 'Review and import',
            'instructions' => [
                'Verify each selection' => 'Compare the network, full fingerprint, two addresses and token contract. This is the lower part of the preview.',
                'Review ownership and limits' => 'Confirm the merchant, channel name, transaction limit and applicable fees. System channels belong to the original custodian.',
                'Authenticate' => 'Enter the current six-digit code from your authenticator in the panel.',
                'Confirm the import' => 'Review new and reused channels. New ones start disabled. Existing settings are preserved.',
            ],
            'tip' => 'Cancel and check the source wallet if addresses or ownership differ.',
        ],
        'enable-on' => [
            'title' => 'Enable the test channel',
            'instructions' => [
                'Edit the correct channel' => 'Check the backup, merchant assignment, fees, transaction limits and risk thresholds.',
                'Enable the channel' => 'Switch on 启用 only after the channel is ready. An administrator must also assign shared channels to each merchant.',
                'Save and check' => 'Click 保存 and check the status in the list. Crypto checkout, nodes and notifications must also be configured on the test site.',
            ],
            'tip' => 'Contact the channel manager if you cannot edit. Enabling payments leaves automatic sweeps off.',
        ],
        'menu' => [
            'title' => 'Find device pairing',
            'instructions' => [
                'Find the channel' => 'Match the asset and network in Payment methods. The screenshot shows TRC20. Scroll right for row actions.',
                'Open Manage wallet' => 'Check that you own the channel. The image shows a testnet example.',
                'Choose a scope' => 'For mainnet system methods, choose Authorize channel sweeps. To change computers, stop signing, check pending transactions and save an encrypted migration backup. Then choose Replace device for each channel. Pairing for one merchant on mainnet system methods is read-only. Testnet and merchant-owned methods still pair per merchant.',
            ],
            'tip' => 'Using a payment channel does not grant wallet access. Check custody and pairing permissions if the menu is missing.',
        ],
        'web-pair' => [
            'title' => 'Generate a pairing code',
            'instructions' => [
                'Confirm the scope' => 'Mainnet system channel authorization covers current and future assignments. Enter an optional device name to help identify it later. Manual sweeps are the default. Allow automatic sweeps separately and confirm the treasury and limits locally. Confirming replacement invalidates all old devices and unused codes for that channel immediately. For a single merchant, check the order merchant.',
                'Verify your identity' => 'Enter your own authenticator code. Never share it.',
                'Copy the full pairing code' => 'Click 生成一次性配对码. Copy the complete value and switch to the wallet within five minutes.',
            ],
            'tip' => 'Mainnet system sweep devices have no fixed expiry. Single-merchant devices expire after 30 days. A new pairing for the same scope revokes the previous device. Clear your clipboard afterwards.',
        ],
        'pair' => [
            'title' => 'Pair in the desktop wallet',
            'instructions' => [
                'Open 地址与余额' => 'Open Addresses and balances. Verify and manually enter the HTTPS wallet site shown in the pairing dialog. It may differ from the panel login domain.',
                'Paste the pairing value' => 'Paste only the one-time value. Never enter a recovery phrase, password or private key here.',
                'Verify online pairing' => 'Click 核对在线配对. Check the channel, custodian, merchant, fingerprint and network before syncing. For existing sources use 继续同步.',
            ],
            'tip' => 'Read-only pairing lets this device read records. No wallet signing keys are sent to the site.',
        ],
        'paid' => [
            'title' => 'Run a test order',
            'instructions' => [
                'Match the order' => 'Place a test order on the enabled channel. Opening checkout requests an address and quote.',
                'Check price and token amount' => 'USD 100.00 is the order price. The payer checks the network, address and token amount on the active quote.',
                'Check the receipt' => 'This example shows a paid checkout. Check the order and credit in the panel. Resolve discrepancies before proceeding.',
            ],
            'tip' => 'Use the verified order in the panel. Never fulfil or pay twice based on a screenshot.',
        ],
        'check' => [
            'title' => 'Sync and reconcile a receipt',
            'instructions' => [
                'Check the source' => 'In 地址与余额 select the online source and continue syncing. Check the site, merchant, channel, network and contract.',
                'Sync and check independently' => 'Sync changes. For balance checks use Esplora and the genesis hash for BTC or LTC, and JSON-RPC for ETH. Verify the token contract for USDT.',
                'Compare both records' => 'This example shows 100 USDT credited and 100 USDT on chain. Underpayments, overpayments and late deposits are eligible once confirmed. Stop if the chain evidence conflicts or is incomplete.',
                'Prepare a manual sweep' => 'Select the asset above. For BTC or LTC tick 选择归集. For ETH or either USDT channel use the sweep button on the address.',
            ],
            'tip' => 'Stop automation and reconcile pending transactions before manual work. Sweeps do not credit an order again or settle a withdrawal.',
        ],
        'trx' => [
            'title' => 'Prepare the TRX fee account',
            'instructions' => [
                'Open the Shasta records' => 'Choose Shasta 记录与手续费账户 in the overview. Select 查看专用 TRX 手续费及能量账户.',
                'Check the dedicated address' => 'Prepare test TRX or staked resources for this custodian only. Return to the confirmed receipt and start its sweep.',
            ],
            'tip' => 'Receiving, fee and treasury addresses have different purposes. Never send funds to addresses in a screenshot.',
        ],
        'manual' => [
            'title' => 'Set the destination and costs',
            'skip' => 'Already at 转出 USDT-TRC20? Review the transfer',
            'instructions' => [
                'Enter the treasury address' => 'Check the merchant, channel and order address. Enter a separate Shasta treasury address for this custodian.',
                'Use a trusted node' => 'Enter a Shasta node you verified independently. The .test URL is a placeholder.',
                'Set the three limits' => 'Limit total fees, top-ups and energy delegation. A zero top-up or delegation limit disables that action.',
                'Preview resource needs' => 'The wallet checks the receipt, energy and bandwidth. It previews activation, delegation, funding or transfer as needed.',
            ],
            'tip' => 'Previewing does not sign a transaction. Investigate any cost overrun before continuing.',
        ],
        'top-up' => [
            'title' => 'Review a TRX top-up',
            'instructions' => [
                'Check the action' => '补充 TRX funds the order address from the fee account. This step may be skipped when resources are sufficient.',
                'Check costs separately' => 'The sample 7.2 TRX is a top-up. The estimated fee is shown separately. Check the current estimate on your own device.',
                'Recheck locally' => 'Verify the immediate recipient and the final destination. Re-enter the full treasury address, backup password and any passphrase.',
                'Confirm the signature' => 'Read the system prompt before signing. The USDT transfer still needs a separate confirmation.',
            ],
            'tip' => 'This example only funds fees. If the result is unknown, retain the record and check the chain first.',
        ],
        'history' => [
            'title' => 'Check the chain before continuing',
            'instructions' => [
                'Recheck the original transaction' => 'Open Shasta 归集记录, confirm the node and click 重新查链.',
                'Wait for confirmation' => 'Check the hash, fees, merchant and channel. Wait for finality and enough confirmations.',
                'Continue the sweep' => 'Click 继续归集 to see the next action. To stop, use 停止归集并核对回收 to review delegated resources and remaining fees.',
            ],
            'tip' => 'Do not delete records, repeat a top-up or sign again on a second device.',
        ],
        'transfer' => [
            'title' => 'Confirm the USDT transfer',
            'instructions' => [
                'Check the transfer type' => 'Look for 转出 USDT-TRC20. Verify the custodian, channel, merchant and test contract again.',
                'Check both addresses' => 'Funds move from the order address to the approved treasury. Compare the full addresses.',
                'Check tokens and fees' => 'The example transfers 100 test USDT to the treasury. The actual TRX fee comes from the receipt.',
                'Sign and verify' => 'Confirm locally, then check the transaction record, receipt at the treasury and remaining resources.',
            ],
            'tip' => 'Automation requires a confirmed manual transfer for this source, merchant and treasury.',
        ],
        'utxo-select' => [
            'title' => 'Select addresses from one source',
            'instructions' => [
                'Verify the synced source' => 'Open 地址与余额 and choose BTC or LTC. Match the site, custodian, channel and order merchant. Finish online sync first.',
                'Tick 选择归集' => 'Check the actual deposit amount. Only select confirmed deposits with complete evidence.',
                'Add more on this page' => 'Each batch allows up to 5 addresses and 20 inputs. A single address may have several unspent payments.',
                'Choose 准备归集' => 'The wallet combines this batch into one transaction. Split larger batches. Keep merchants separate.',
            ],
            'tip' => 'BTC is shown. For LTC repeat these actions within your LTC source.',
        ],
        'utxo-setup' => [
            'title' => 'Set both mining fee limits',
            'instructions' => [
                'Choose a separate treasury' => 'Use native P2WPKH (tb1q…) on Bitcoin Testnet3 or transparent P2PKH (m… or n…) on Litecoin testnet.',
                'Use the correct Esplora node' => 'Verify that the indexer serves the selected network. Litecoin needs a Litecoin testnet endpoint.',
                'Cap the rate per virtual byte' => 'Enter sat/vB for BTC or litoshi/vB for LTC.',
                'Cap the fee for the entire batch' => 'Enter sat or litoshi respectively. Both fields take positive integers. One coin equals 100 million base units.',
                'Click 查询手续费并预览' => 'Review the estimate. The fee can use up to 5% of inputs. All remaining funds go to one address with no change.',
            ],
            'tip' => 'If a limit is exceeded or an input costs more than it contributes, review the selection or wait for fees to change.',
        ],
        'btc-preview' => [
            'title' => 'Verify BTC fees and net amount',
            'instructions' => [
                'Check the Bitcoin treasury' => 'Match Bitcoin Testnet3, the merchant and the complete tb1q… destination.',
                'Reconcile the output' => 'The example spends 0.003 BTC. Deducting 356 sat (0.00000356 BTC) leaves 0.00299644 BTC.',
                'Check the rate and inputs' => 'Here 178 vB × 2 sat/vB = 356 sat. Check both limits and expand 查看 2 个输入 to verify each payment.',
                'Verify locally' => 'Before expiry, re-enter the treasury address, backup password and any original passphrase.',
                'Approve the signature' => 'Check the destination and amount in the system prompt. After broadcast look up the original transaction ID.',
            ],
            'tip' => 'Sizes and rates vary. If the preview expires or inputs change, get a new estimate.',
        ],
        'ltc-preview' => [
            'title' => 'Verify LTC fees and net amount',
            'instructions' => [
                'Check the Litecoin treasury' => 'Match Litecoin Testnet, the channel and the complete transparent P2PKH address. This example starts with m.',
                'Reconcile the output' => 'From 0.3 LTC, subtract 3,400 litoshi (0.000034 LTC) to receive 0.299966 LTC.',
                'Check Litecoin units' => 'Here 340 vB × 10 litoshi/vB = 3,400 litoshi. Expand the inputs. Use a Litecoin estimate.',
                'Verify locally' => 'Re-enter the LTC treasury address, backup password and any original passphrase. Refresh an expired preview.',
                'Approve the signature' => 'Check the system prompt and sign. After broadcast look up the transaction by its original ID in the same wallet.',
            ],
            'tip' => 'This version supports only transparent P2PKH targets on Litecoin testnet. Stop if the address type differs.',
        ],
        'utxo-history' => [
            'title' => 'Check the BTC or LTC result',
            'instructions' => [
                'Open BTC / LTC 记录' => 'From the wallet overview enter a trusted Esplora endpoint for the chosen coin. BTC is shown.',
                'Click 重新查链' => 'Refresh the original transaction. Keep inputs reserved while the outcome is unknown. Avoid signing twice.',
                'Check the ID and confirmations' => 'Match the original ID. The wallet shows 已确认 after 3 confirmations of the sweep.',
                'Verify the net receipt' => 'Check that the treasury received the input total less the mining fee. Review the actual size and fee.',
            ],
            'tip' => 'Review conflicts or reorganizations manually. Automation requires a verified transfer for this merchant, source and destination.',
        ],
        'eth-setup' => [
            'title' => 'Reserve gas for an ETH sweep',
            'instructions' => [
                'Select an ETH address with a confirmed deposit' => 'Click 归集 ETH. Check Sepolia, the custodian, merchant and order address. Process one address at a time.',
                'Enter a separate treasury' => 'Use a regular address of this custodian with its EIP-55 capitalization. Avoid contract and order addresses.',
                'Use a trusted JSON-RPC node' => 'Check that the node serves Sepolia.',
                'Set the gas budget in ETH' => 'Enter a positive amount up to 0.1 ETH. The wallet reserves the maximum fee from the receipt, capped at 5%.',
                'Click 核实来款并估算 Gas' => 'ETH orders do not need top-ups. If gas costs too much, wait for rates to fall.',
            ],
            'tip' => 'This flow covers ordinary ETH receipts. For token payments select USDT-ERC20 above.',
        ],
        'eth-preview' => [
            'title' => 'Deduct the maximum gas cost',
            'instructions' => [
                'Check the direction' => 'The order address sends to the approved treasury.',
                'Distinguish reserve from budget' => 'Here 0.1 ETH less the transaction reserve of 0.000042 ETH leaves 0.099958 ETH to send. The overall cap is 0.001 ETH.',
                'Verify locally' => 'Re-enter the full treasury address, backup password and any original passphrase.',
                'Sign and check the chain' => 'After signing open Sepolia 记录与手续费账户. Enter the trusted node and click 重新查链. Check final status, net receipt and gas paid.',
            ],
            'tip' => 'A lower actual gas cost can leave ETH at the order address. Check the original transaction if unsure.',
        ],
        'erc20-fee' => [
            'title' => 'Prepare ETH for USDT-ERC20',
            'instructions' => [
                'Find the dedicated fee account' => 'Open Sepolia 记录与手续费账户 from the overview. Click 查看专用 ETH 手续费账户.',
                'Verify the address' => 'If funding is needed, prepare this custodian’s test ETH only. Cover the shortfall and the gas for the funding transaction.',
                'Return to the order' => 'In 地址与余额 choose USDT on Sepolia and click 归集 USDT-ERC20 on the address with a confirmed deposit.',
            ],
            'tip' => 'Order, fee and treasury addresses serve different purposes. Never send to sample addresses.',
        ],
        'erc20-setup' => [
            'title' => 'Set gas and top-up limits separately',
            'skip' => 'Enough ETH already? Review the USDT transfer',
            'instructions' => [
                'Verify three items' => 'Check the order address, ETH fee account and registered Sepolia contract from the exported configuration.',
                'Enter the treasury and node' => 'Use this custodian’s independent EIP-55 treasury account and a trusted Sepolia JSON-RPC node.',
                'Set the gas budget' => 'Funding, token transfer and optional recovery share this budget. Enter more than zero and at most 0.1 ETH.',
                'Cap the one-time top-up' => 'Allow up to 0.05 ETH. Zero disables funding. The amount sent to the order address is separate from gas spent.',
                'Estimate gas' => 'The wallet simulates the contract. If ETH is sufficient, skip ahead to the USDT-ERC20 transfer. Otherwise review the top-up.',
            ],
            'tip' => 'Process one address at a time. Stop on a network, contract or amount mismatch.',
        ],
        'erc20-fund' => [
            'title' => 'Cover an ETH shortfall once',
            'instructions' => [
                'Check the action' => '为代币地址补 ETH funds gas. The USDT is still at the order address.',
                'Check the direction' => 'The fee account sends ETH to the order address. Also check the original treasury below.',
                'Separate funding and gas' => 'This example sends 0.00018 ETH. The funding transaction reserves another 0.000042 ETH for its own gas.',
                'Re-enter the original treasury' => 'Even when funding an order address, enter the approved treasury, backup password and any original passphrase.',
                'Approve this step' => 'Check the system prompt before signing this top-up. Continue from the record.',
            ],
            'tip' => 'Funding covers the shortfall once. If gas is still insufficient, wait for rates to fall. Avoid another top-up.',
        ],
        'erc20-history' => [
            'title' => 'Continue after funding is final',
            'instructions' => [
                'Open the Sepolia records' => 'Use the trusted Sepolia JSON-RPC node for this sweep.',
                'Click 重新查链' => 'Refresh the original funding transaction by hash. Keep the record if the outcome is unknown.',
                'Verify confirmation' => 'Look for 为代币地址补 ETH · 已确认. The actual funding gas cost here was 0.0000315 ETH.',
                'Choose 继续转出代币' => 'Continue from the confirmed funding entry. The wallet rechecks balances, contract and remaining budget.',
            ],
            'tip' => 'Funding covers gas. You still need to confirm USDT delivery to the treasury.',
        ],
        'erc20-transfer' => [
            'title' => 'Transfer USDT-ERC20',
            'instructions' => [
                'Verify the action' => 'Look for 转出 USDT-ERC20. The wallet starts here if the order address already has enough ETH.',
                'Match destination and contract' => 'The order address sends to the original treasury. Verify the registered test token contract separately.',
                'Check both currencies' => 'The example sends all 100 USDT with up to 0.00018 ETH for gas. Earlier gas counts toward the overall cap.',
                'Sign the token transfer' => 'Re-enter the treasury, backup password and any passphrase locally. Review the system prompt, sign and check the Sepolia record.',
            ],
            'tip' => 'Failed execution can still cost gas. Check the receipt, token transfer event and net amount received.',
        ],
        'erc20-recover' => [
            'title' => 'Check if ETH can be recovered',
            'skip' => 'Nothing to recover? Read about automation',
            'instructions' => [
                'Refresh the token transfer' => 'Click 重新查链 on the 转出 USDT-ERC20 entry.',
                'Verify USDT delivery' => 'The example sent 100 USDT and spent 0.00009 ETH on gas. The earlier funding appears separately below.',
                'Choose 核对可回收余费 if available' => 'Recovery requires a zero starting ETH balance and proven leftover funds from this top-up. Skip if the button is absent.',
            ],
            'tip' => 'The balance must exceed twice the maximum recovery cost. Enough gas budget must remain.',
        ],
        'erc20-refund' => [
            'title' => 'Return excess ETH to the fee account',
            'instructions' => [
                'Verify the immediate recipient' => 'The original ETH fee account receives the recovery. The approved treasury appears separately below.',
                'Calculate the return' => 'Here 0.00009 ETH remains. Reserving 0.000042 ETH for gas leaves 0.000048 ETH to recover.',
                'Re-enter the original treasury' => 'Verify that same treasury address. Enter the backup password and any original passphrase only on the device.',
                'Sign separately and verify' => 'Approve the recovery, refresh the Sepolia record and check the fee account receipt and costs of each transaction.',
            ],
            'tip' => 'Recovery handles leftover funding only. The completed USDT transfer remains final.',
        ],
        'auto' => [
            'title' => 'Choose a source for automation',
            'instructions' => [
                'Check status' => 'Click 自动归集 in the wallet overview. Automation starts off and only the custodian can enable it.',
                'Check the scope' => 'Check the site, custodian, channel and network. Mainnet system channels need one trial per channel. Future assignments share the treasury and daily budget. Other sources still require a trial per merchant.',
                'Click the off switch' => 'Open the policy for this source. It starts only after a dry run and local approval.',
            ],
            'tip' => 'First confirm a manual transfer of a confirmed deposit for the same scope and treasury. Funding alone does not count.',
        ],
        'policy' => [
            'title' => 'Configure a dry run',
            'instructions' => [
                'Check the destination' => 'Use the manually verified treasury and a trusted node.',
                'Set transfer limits' => 'Enter the minimum and per-transfer and daily caps.',
                'Cap costs' => 'Enter fees and funding in TRX and the USDT value per TRX for the fee ratio. Set a delegation cap for existing stake or use zero to disable it.',
                'Set timing and mode' => 'Review confirmations, interval and run mode. Timed access is the default. Only permanently paired mainnet system channels offer continuous (持续运行) or unattended (无人值守) operation.',
                'Click 仅试运行' => 'Check candidates and estimated costs. A dry run does not sign, broadcast or reserve funds.',
            ],
            'tip' => 'Figures are examples only. Daily limits use UTC.',
        ],
        'trial' => [
            'title' => 'Confirm auto-sweep on this device',
            'instructions' => [
                'Check the unique destination' => 'Verify treasury, site, merchant, node and limits. Edit the policy if anything is wrong.',
                'Review the dry run' => 'Check the run duration, candidate count, amount and possible first top-up.',
                'Re-enter the destination' => 'Enter the full address, backup password and any passphrase on the desktop before the preview expires.',
                'Enable on this device' => 'Click 开启自动归集. For unattended mode, consent to operation while locked and automatic recovery without a wallet password, then click 授权并开启无人值守归集. Review the system prompt. Authorized actions can then run without per-transfer prompts.',
            ],
            'tip' => 'Timed and continuous tasks stop on screen lock or restart. Use unattended mode only on a dedicated computer. It stores an encrypted signing grant for this source, keeps working while the screen is locked and rechecks access after wake or the original user signs in. No wallet password is needed to resume. Stopping the task or locking the wallet cancels automatic recovery.',
        ],
        'stop' => [
            'title' => 'Monitor or stop signing',
            'instructions' => [
                'Review activity' => 'Inspect the destination, pending amount, usage and alerts. Check unclear results on chain.',
                'Stop one source' => 'Switch off the source, or choose 关闭此网络 to stop all sources on that network.',
                'Turn everything off' => 'Before changing devices, pairing or taking over manually, stop automation and reconcile pending transactions.',
                'Lock in an emergency' => 'Click 停止自动归集并锁定 at the top right. In Manage wallet, pause mainnet system channel sweeps or revoke access.',
            ],
            'tip' => 'Pausing keeps the paired device and cancels unused sweep codes. Only the owner can resume with an authenticator code. Verify the fingerprint and pending transfers first. Stop the task locally to prevent it from sending funds after you resume. Revoking requires new pairing. Broadcast transactions cannot be recalled. Check the original hash.',
        ],
        'utxo-policy' => [
            'title' => 'Automatic BTC and LTC limits',
            'instructions' => [
                'Bind each approved destination' => 'Use the treasury verified by a manual transfer and the corresponding Esplora node. Configure each source separately.',
                'Set sweep amounts in BTC or LTC' => 'Set the minimum, per-transfer and daily amounts. Automation tests each order address separately. Small balances are not combined.',
                'Set fees in base units' => 'Use whole sat for BTC or whole litoshi for LTC for both fee caps. The fee ratio uses the full per-transfer fee cap.',
                'Set the rate cap' => 'Use sat/vB for BTC or litoshi/vB for LTC. Both coins pay from the receipt without a funding grant.',
                'Review timing and run a preview' => 'Confirmations default to 3. Check the interval and duration, then click 仅试运行 to review candidates and costs.',
            ],
            'tip' => 'The allowed fee ratio is 0.01% to 5%. A dry run never signs or broadcasts.',
        ],
        'eth-policy' => [
            'title' => 'Automatic ETH limits',
            'instructions' => [
                'Verify the Sepolia source' => 'Use your manually verified treasury and trusted JSON-RPC node.',
                'Enter sweep amounts in ETH' => 'Set the minimum, per-transfer and daily caps in ETH.',
                'Limit gas in ETH' => 'Set per-transfer and daily fees and the fee ratio. Here 0.001 ETH is 1% of 0.1 ETH.',
                'Check timing and authorization' => 'Verify confirmations, interval and grant duration. Confirmations default to 20.',
                'Click 仅试运行' => 'Check the amount after reserving gas. ETH needs neither top-up authority nor a token conversion price.',
            ],
            'tip' => 'The fee ratio uses the per-transfer fee cap and ranges from 0.01% to 5%. A dry run does not sign.',
        ],
        'erc20-policy' => [
            'title' => 'Automate USDT and cap ETH funding',
            'instructions' => [
                'Bind the Sepolia source' => 'Verify merchant, test contract, approved treasury and trusted node.',
                'Set sweep amounts in USDT' => 'Enter the minimum, per-transfer and daily amounts.',
                'Set ETH fees and a conversion price' => 'Set fee caps and the ratio. At the sample price of 2,000 USDT per ETH, a 0.001 ETH cap is worth 2 USDT.',
                'Authorize ETH funding separately' => 'Enter one-time and daily caps in ETH. Zero disables top-ups. Each address can be funded once. There is no energy delegation.',
                'Review timing and run a preview' => 'Verify confirmations, interval and expiry, then click 仅试运行 to check funding and costs.',
            ],
            'tip' => 'The custodian supplies the price. Disable and reconfigure if it changes. The fee ratio uses the full fee cap and must be 0.01% to 5%.',
        ],
    ],
];
