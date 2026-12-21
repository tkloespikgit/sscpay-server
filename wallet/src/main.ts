import { app, BrowserWindow, dialog, ipcMain, Menu, Notification, powerMonitor, protocol, safeStorage, session, utilityProcess } from 'electron';
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { readFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { paymentConfigFilename } from './core/payment-config.js';
import { LinuxSession } from './linux-session.js';
import { WalletSession, type FilePicker } from './core/session.js';
import { assertScopeAllowed, mainnetGrant } from './core/mainnet.js';
import { WalletSync, type SecretStorage } from './core/sync.js';
import { ManualSweeps } from './core/manual-sweeps.js';
import { EvmSweeps } from './core/evm-sweeps.js';
import type { EvmSigned, EvmSignRequest } from './core/evm.js';
import { TronSweeps } from './core/tron-sweeps.js';
import type { TronSigned, TronSignRequest } from './core/tron.js';
import type { SignRequest } from './core/sign-request.js';
import type { Signed } from './core/utxo.js';
import { InputError } from './core/wallet.js';
import { journalPath } from './core/local-file.js';
import { createWindowsProfile, windowsLaunchAllowed } from './core/windows.js';
import { SyncStore } from './core/sync-store.js';
import type { Action, Result } from './contracts.js';
import { AutoRunner } from './core/auto-runner.js';
import type { AutoGrant, AutoGrantRequest, AutoSignRequest, AutoTrial, ChainRequest, ChainSigned } from './core/auto-types.js';

const desktop = process.platform === 'linux' ? new LinuxSession(process.getuid!()) : undefined;
const unavailable = '无法确认本机图形会话已解锁，请检查登录用户、桌面锁屏支持和 logind。';
const home = 'sscpay://wallet/';
const icon = fileURLToPath(new URL('../../ui/logo.png', import.meta.url));
const assets = new Map<string, [URL, string]>([
    [home, [new URL('../../ui/index.html', import.meta.url), 'text/html; charset=utf-8']],
    [home + 'styles.css', [new URL('../../ui/styles.css', import.meta.url), 'text/css']],
    [home + 'logo.png', [new URL('../../ui/logo.png', import.meta.url), 'image/png']],
    [home + 'renderer.js', [new URL('./renderer.js', import.meta.url), 'text/javascript']],
]);
const contentPolicy = [
    "default-src 'none'", "script-src 'self'", "style-src 'self'", "img-src 'self'",
    "connect-src 'none'", "frame-ancestors 'none'", "form-action 'none'", "base-uri 'none'",
].join('; ');

// The packaged metadata, never an environment variable or renderer state, identifies a dev build.
const installed = app.isPackaged ? JSON.parse(readFileSync(join(app.getAppPath(), 'package.json'), 'utf8')) : null;
const dev = installed?.releaseChannel === 'dev';
const productName = dev ? 'SSCPay Wallet Dev' : 'SSCPay Wallet';
app.setName(productName);
const selfTest = app.commandLine.hasSwitch('self-test');
const mainnetEligible = installed?.releaseChannel === 'main' && installed.mainnetEligible === true &&
    installed.name === 'sscpay-wallet' && !selfTest && process.env.SSCPAY_WALLET_MAINNET === '1';
const windows = app.isPackaged && process.platform === 'win32';
const unsafeLaunch = app.isPackaged && (['no-sandbox', 'disable-web-security', 'user-data-dir',
    'remote-debugging-port', 'remote-debugging-pipe', 'inspect', 'inspect-brk', 'ignore-certificate-errors']
    .some(flag => app.commandLine.hasSwitch(flag)) ||
    (windows && !windowsLaunchAllowed(process.execPath, process.argv.slice(1), selfTest)));
app.enableSandbox();
app.commandLine.appendSwitch('disable-background-networking');
let probeStage: ((stage: 'profile' | 'ready' | 'page' | 'storage' | 'passed') => void) | undefined;
if (!unsafeLaunch && selfTest) {
    // An unattended self-test must fail instead of waiting on Electron's exception dialog.
    process.on('uncaughtException', () => app.exit(2));
    process.on('unhandledRejection', () => app.exit(2));
    const managed = app.isPackaged && process.env.SSCPAY_WALLET_SELF_TEST_PARENT === '1';
    const profile = mkdtempSync(join(managed ? tmpdir() : app.getPath('temp'), 'sscpay-self-test-'));
    if (managed) {
        // Chromium can still hold Windows file locks during quit. The parent owns cleanup after exit.
        probeStage = stage => writeFileSync(join(profile, 'self-test.stage'), stage);
        probeStage('profile');
    } else {
        app.once('quit', () => rmSync(profile, { recursive: true, force: true, maxRetries: 3 }));
    }
    for (const name of ['userData', 'sessionData', 'crashDumps']) app.setPath(name, profile);
} else if (!unsafeLaunch && windows) {
    try {
        const profile = createWindowsProfile(app.getPath('home'), process.env.LOCALAPPDATA, dev);
        app.setPath('userData', profile);
        app.setPath('sessionData', profile);
        app.setAppUserModelId(dev ? 'com.sscpay.wallet.dev' : 'com.sscpay.wallet');
    } catch {
        dialog.showErrorBox(productName, '无法使用本机用户数据目录，请检查 Windows 本地账户、目录权限与重定向设置。');
        app.exit(1);
    }
}
protocol.registerSchemesAsPrivileged([
    { scheme: 'sscpay', privileges: { standard: true, secure: true } },
]);

function signIsolated(request: SignRequest, signal: AbortSignal): Promise<Signed>;
function signIsolated(request: EvmSignRequest, signal: AbortSignal): Promise<EvmSigned>;
function signIsolated(request: TronSignRequest, signal: AbortSignal): Promise<TronSigned>;
function signIsolated(request: AutoGrantRequest, signal: AbortSignal): Promise<AutoGrant>;
function signIsolated(request: AutoSignRequest, signal: AbortSignal): Promise<ChainSigned>;
function signIsolated(request: ChainRequest | AutoGrantRequest | AutoSignRequest, signal: AbortSignal): Promise<ChainSigned | AutoGrant> {
    signal.throwIfAborted();
    if (desktop && !desktop.active()) {
        if ('backup' in request) request.backup.fill(0);
        if ('key' in request) request.key.fill(0);
        throw new InputError(unavailable);
    }
    const child = utilityProcess.fork(fileURLToPath(new URL('./sign-process.cjs', import.meta.url)), [], {
        stdio: 'ignore', serviceName: productName + ' · 本次签名', env: {}, execArgv: [],
    });
    return new Promise<ChainSigned | AutoGrant>((resolve, reject) => {
        let done = false;
        const finish = (signed?: ChainSigned | AutoGrant) => {
            if (done) return;
            done = true;
            clearTimeout(timeout);
            signal.removeEventListener('abort', abort);
            child.kill();
            if ('backup' in request) request.backup.fill(0);
            if ('key' in request) request.key.fill(0);
            if (signed && !signal.aborted) resolve(signed);
            else reject(new InputError('签名未通过，请检查备份密码、附加口令、输入和实际费率上限。'));
        };
        const abort = () => finish();
        const timeout = setTimeout(abort, 30000);
        signal.addEventListener('abort', abort, { once: true });
        child.once('exit', abort);
        child.once('error', abort);
        child.once('message', message => finish(message?.signed));
        child.once('spawn', () => {
            if (done) return;
            try {
                const scope = 'policy' in request ? request.policy.scope : 'intent' in request ? request.intent.scope : request.scope;
                if (scope.binding.environment === 'mainnet' && !mainnetEligible) return abort();
                assertScopeAllowed(scope, 'policy' in request ? 'auto' : 'sweep');
                child.postMessage({ request, grant: mainnetEligible ? mainnetGrant(scope) : null });
            } catch { abort(); }
        });
    });
}

function approvalDetails({ policy: p, feeAddress, message }: AutoTrial): string {
    const b = p.scope.binding;
    const fee = b.network.startsWith('tron-') ? 'TRX' : b.network.startsWith('ethereum-') ? 'ETH' : b.asset;
    const format = (units: string, asset: string) => {
        const digits = asset === 'ETH' ? 18 : asset === 'TRX' || asset === 'USDT' ? 6 : 8;
        const n = units.padStart(digits + 1, '0');
        return n.slice(0, -digits) + ('.' + n.slice(-digits)).replace(/0+$/, '').replace(/\.$/, '') + ' ' + asset;
    };
    return [
        p.scope.origin, '保管方 ' + b.owner + ' · 渠道 #' + b.method_id + ' · 订单商户 #' + b.merchant_id,
        b.network + ' · ' + b.asset + ' · 来源 ' + b.source_fingerprint.slice(0, 16),
        '总钱包 ' + p.target, ...(b.contract_address ? ['登记合约 ' + b.contract_address] : []),
        ...(feeAddress ? ['手续费账户 ' + feeAddress, '补款上限（单笔 / 每日）' + format(p.maxFunding, fee) + ' / ' +
            format(p.dailyFunding, fee), '每 ' + fee + ' 折算 ' + format(p.nativePrice, 'USDT')] : []),
        ...(fee === 'TRX' ? ['委托上限 ' + format(p.maxDelegate, fee)] : []),
        '最少 ' + format(p.minimum, b.asset) + ' · 单笔最多 ' + format(p.maxAmount, b.asset) + ' · 每日 ' + format(p.dailyAmount, b.asset),
        '手续费上限（单笔 / 每日）' + format(p.maxCost, fee) + ' / ' + format(p.dailyCost, fee),
        '费用占比上限 ' + p.maxFeeBps + ' 基点' + (p.maxRate ? ' · 最高费率 ' + p.maxRate + ' 最小单位/vB' : ''),
        '节点 ' + p.nodeUrl, '至少 ' + p.confirmations + ' 次确认 · 每 ' + p.intervalMinutes + ' 分钟核对一次',
        '有效至 ' + new Date(p.expires).toLocaleString() + ' · 版本 ' + p.version.slice(0, 12),
        message,
        '授权期间无需逐笔确认，闲置或最小化后继续运行。手动锁定、系统锁屏或退出将停止，已广播交易无法撤回。',
    ].join('\n');
}

function createSync(window: BrowserWindow, checkSession: () => void) {
    const store = new SyncStore(journalPath(app.getPath('userData')));
    window.once('closed', () => store.close());
    const secrets: SecretStorage = {
        async available() {
            if (!await safeStorage.isAsyncEncryptionAvailable()) return false;
            return process.platform !== 'linux' || !['unknown', 'basic_text'].includes(safeStorage.getSelectedStorageBackend());
        },
        seal: value => safeStorage.encryptStringAsync(value),
        unseal: async value => (await safeStorage.decryptStringAsync(value)).result,
    };
    const sync = new WalletSync(store, secrets, async () => {
        const result = await dialog.showOpenDialog(window, {
            title: '导入只读地址清单', filters: [{ name: 'SSCPay 地址清单', extensions: ['json'] }],
            properties: ['openFile', 'noResolveAliases', 'dontAddToRecent'],
        });
        return result.canceled ? undefined : result.filePaths[0];
    }, undefined, undefined, false, checkSession);
    const sweeps = new ManualSweeps(store, secrets, sync, async (plan, replay) => {
        const b = plan.scope.binding;
        const unit = b.asset === 'BTC' ? 'sat' : 'litoshi';
        const { response } = await dialog.showMessageBox(window, {
            type: 'warning', title: productName + ' · ' + b.network,
            message: (b.environment === 'mainnet' ? '主网真实资金 · ' : '测试网 · ') +
                (replay ? '确认重播原交易？' : '确认签名并广播这笔交易？'),
            detail: [
                plan.scope.origin, b.network + '  ·  ' + (b.owner.startsWith('user:') ? '管理员 #' : '商户 #') + b.owner.split(':')[1],
                '渠道 #' + b.method_id + '  ·  订单商户 #' + b.merchant_id,
                plan.inputs.length + ' 个输入合计 ' + plan.total + ' ' + unit,
                '矿工费 ' + plan.fee + ' ' + unit + '  ·  最高费率 ' + plan.maxRate + ' ' + unit + '/vB',
                '目标实收 ' + plan.output + ' ' + unit,
                plan.previous === plan.target ? '总钱包' : '首次使用或变更目标，请在独立设备核对',
                plan.target,
                '交易广播后无法撤回。'
            ].join('\n'),
            buttons: ['取消', replay ? '重播原交易' : '签名并广播'], defaultId: 0, cancelId: 0,
        });
        return response === 1;
    }, signIsolated);
    const evm = new EvmSweeps(store, secrets, sync, async plan => {
        const b = plan.scope.binding;
        const transfer = { eth: '归集 ETH', fund: '补充 ETH', token: '转出 USDT', refund: '回收剩余 ETH' }[plan.step];
        const recipient = plan.step === 'fund' ? plan.source : plan.step === 'refund' ? plan.feeAddress : plan.target;
        const { response } = await dialog.showMessageBox(window, {
            type: 'warning', title: productName + ' · ' + (b.environment === 'mainnet' ? 'Ethereum 主网真实资金' : 'Sepolia 测试网'),
            message: (plan.replay ? '重播原交易 · ' : '签名并广播 · ') + transfer,
            detail: [
                plan.scope.origin, '保管方 ' + b.owner + '  ·  渠道 #' + b.method_id + '  ·  订单商户 #' + b.merchant_id,
                '来源 ' + plan.from + '  ·  nonce ' + plan.nonce, '本笔接收 ' + recipient,
                '数量 ' + plan.units + (plan.step === 'token' ? ' USDT 最小单位（6 位）' : ' wei'),
                '本笔 Gas 上限 ' + (BigInt(plan.gasLimit) * BigInt(plan.maxFeePerGas)) + ' wei',
                '全程 Gas 预算 ' + plan.maxCost + ' wei  ·  补费上限 ' + plan.maxFunding + ' wei',
                ...(plan.contract ? ['登记合约 ' + plan.contract] : []),
                '原定总钱包 ' + plan.target, ...(plan.replay ? ['原交易 ' + plan.replay] : []),
                '请在独立设备核实接收地址，广播后无法撤回。'
            ].join('\n'),
            buttons: ['取消', plan.replay ? '重播原交易' : '签名并广播'], defaultId: 0, cancelId: 0,
        });
        return response === 1;
    }, signIsolated);
    const tron = new TronSweeps(store, secrets, sync, async plan => {
        const b = plan.scope.binding;
        const operation = { activate: '激活收款地址', delegate: '委托能量', fund: '补充 TRX', token: '归集 USDT',
            reclaim: '撤回能量委托', refund: '回收剩余 TRX' }[plan.step];
        const decimal = (units: string) => (BigInt(units) / 1000000n) + '.' + units.padStart(6, '0').slice(-6);
        const { response } = await dialog.showMessageBox(window, {
            type: 'warning', title: productName + ' · ' + (b.environment === 'mainnet' ? 'TRON 主网真实资金' : 'Shasta 测试网'),
            message: (plan.replay ? '重播原交易 · ' : '签名并广播 · ') + operation,
            detail: [
                plan.scope.origin, '保管方 ' + b.owner + '  ·  渠道 #' + b.method_id + '  ·  订单商户 #' + b.merchant_id,
                '发送 ' + plan.from, '本笔对象 ' + plan.to,
                '数量 ' + decimal(plan.units) + (plan.step === 'token' ? ' USDT' :
                    ['delegate', 'reclaim'].includes(plan.step) ? ' TRX 对应的能量' : ' TRX'),
                '预计费用 ' + decimal(plan.cost) + ' TRX  ·  已花费 ' + decimal(plan.spent) + ' TRX',
                '全程预算 ' + decimal(plan.maxCost) + ' TRX  ·  补入上限 ' + decimal(plan.maxFunding) + ' TRX',
                '委托上限 ' + decimal(plan.maxDelegate) + ' TRX  ·  预计带宽 ' + plan.bandwidthRequired,
                ...(plan.step === 'token' ? ['能量预算 ' + plan.energyBudget + '  ·  fee_limit ' + decimal(plan.feeLimit) + ' TRX'] : []),
                '登记合约 ' + plan.contract, '原定总钱包 ' + plan.target,
                ...(plan.replay ? ['原交易 ' + plan.replay] : []),
                ...(plan.replaces ? ['已过期的交易 ' + plan.replaces] : []),
                '请用独立设备核实地址，广播后无法撤回。'
            ].join('\n'),
            buttons: ['取消', plan.replay ? '重播原交易' : '签名并广播'], defaultId: 0, cancelId: 0,
        });
        return response === 1;
    }, signIsolated);
    const auto = new AutoRunner(store, secrets, sync, {
        async approve(trial) {
            const { response } = await dialog.showMessageBox(window, {
                type: 'warning', title: productName + ' · 限时授权', message: trial.policy.scope.binding.environment === 'mainnet'
                    ? '允许这个来源在主网自动签名并转出真实资金？' : '允许这个来源在测试网自动签名和广播？',
                detail: approvalDetails(trial), buttons: ['取消', '开启自动归集'], defaultId: 0, cancelId: 0,
            });
            return response === 1;
        },
        grant: signIsolated, sign: signIsolated,
        async exportPath() {
            const result = await dialog.showSaveDialog(window, {
                title: '导出脱敏告警', defaultPath: 'sscpay-auto-alerts.json',
                filters: [{ name: '自动归集告警', extensions: ['json'] }], properties: ['dontAddToRecent'],
            });
            if (!result.canceled && result.filePath) {
                return result.filePath.toLowerCase().endsWith('.json') ? result.filePath : result.filePath + '.json';
            }
        },
        alert(message) {
            try {
                if (Notification.isSupported()) new Notification({ title: productName + ' · 自动归集', body: message }).show();
            } catch { /* The local audit record is available even if the OS blocks notifications. */ }
        },
    });
    return { sync, sweeps, evm, tron, auto };
}

function createWindow(): void {
    const isolated = session.fromPartition('wallet-offline', { cache: false });
    isolated.setPermissionRequestHandler((_contents, _permission, respond) => respond(false));
    isolated.setPermissionCheckHandler(() => false);
    isolated.on('will-download', event => event.preventDefault());
    isolated.webRequest.onBeforeRequest((details, callback) => callback({ cancel: !assets.has(details.url) }));
    isolated.protocol.handle('sscpay', async request => {
        const asset = assets.get(request.url);
        if (!asset || request.method !== 'GET') return new Response(null, { status: 403 });
        return new Response(new Uint8Array(await readFile(asset[0])), {
            headers: {
                'Content-Type': asset[1],
                'Content-Security-Policy': contentPolicy,
                'Cache-Control': 'no-store',
                'X-Content-Type-Options': 'nosniff',
            },
        });
    });

    const window = new BrowserWindow({
        title: productName, icon, width: 1100, height: 800, minWidth: 820, minHeight: 650,
        show: false, backgroundColor: '#f6f8fc',
        webPreferences: {
            session: isolated, contextIsolation: true, sandbox: true, webSecurity: true,
            nodeIntegration: false, devTools: false, webviewTag: false, spellcheck: false,
            preload: fileURLToPath(new URL('./preload.cjs', import.meta.url)),
        },
    });
    window.setContentProtection(true);
    const contents = window.webContents;
    contents.setWindowOpenHandler(() => ({ action: 'deny' }));
    contents.on('will-navigate', event => event.preventDefault());
    contents.on('will-attach-webview', event => event.preventDefault());
    // A packaged smoke test renders the real local page without registering wallet IPC or opening a database.
    if (selfTest) {
        const timeout = setTimeout(() => app.exit(1), 15000);
        probeStage?.('page');
        void window.loadURL(home).then(async () => {
            if (!app.isPackaged || contents.getURL() !== home || !await contents.executeJavaScript(`
                !!document.querySelector('#new') && !document.querySelector('#networks').hidden &&
                typeof window.wallet?.request === 'function' && !('process' in window) && !('require' in window)
            `)) return app.exit(1);
            if (dev && !await contents.executeJavaScript(`
                document.querySelector('#new').click();
                document.title === 'SSCPay Wallet Dev' &&
                document.querySelector('input[name=env][value=mainnet]').disabled &&
                document.querySelector('input[name=env][value=testnet]').checked
            `)) return app.exit(1);
            if (windows) {
                probeStage?.('storage');
                if (!await safeStorage.isAsyncEncryptionAvailable()) return app.exit(1);
                const probe = 'SSCPay Wallet self-test';
                const encrypted = await safeStorage.encryptStringAsync(probe);
                if ((await safeStorage.decryptStringAsync(encrypted)).result !== probe) return app.exit(1);
            }
            probeStage?.('passed');
            clearTimeout(timeout);
            if (!windows) console.log('SSCPAY_WALLET_SELF_TEST_OK');
            if (probeStage) return app.exit(0);
            app.quit();
        }).catch(() => app.exit(1));
        return;
    }
    const filters = [{ name: 'SSCPay Wallet 加密备份', extensions: ['backup'] }];
    let services: ReturnType<typeof createSync> | undefined;
    function checkSession(): void {
        if (desktop && !desktop.active()) {
            lock();
            throw new InputError(unavailable);
        }
    }
    try { services = createSync(window, checkSession); } catch { /* Local wallet recovery must remain available. */ }
    const approveMainnet: NonNullable<FilePicker['approveMainnet']> = async (scope, permissions, walletId, payer) => {
        checkSession();
        const b = scope.binding;
        const { response } = await dialog.showMessageBox(window, {
            type: 'warning', title: 'SSCPay Wallet · 主网真实资金',
            message: '是否允许本次解锁期间为此来源办理主网交易？',
            detail: [
                '请确认主网助记词从未用于测试或其他保管方。', scope.origin, '钱包 ' + walletId,
                '保管方 ' + b.owner + ' · 渠道 #' + b.method_id + ' · 订单商户 #' + b.merchant_id,
                b.network + ' · ' + b.asset, '来源 ' + b.source_fingerprint,
                ...(b.contract_address ? ['正式合约 ' + b.contract_address] : []),
                ...(payer ? ['手续费账户 ' + payer, '补费 ' + (permissions.fund ? '允许' : '禁止')] : []),
                ...(b.network === 'tron-mainnet' ? ['能量委托 ' + (permissions.delegate ? '允许' : '禁止')] : []),
                '手动签名和广播 · 每次确认', permissions.auto ? '允许另外申请限时自动归集授权' : '禁止自动归集',
                '授权仅本次解锁有效，最迟在配对失效时结束。请核实真实资金风险和所有归属信息。',
            ].join('\n'),
            buttons: ['取消', '允许此主网来源'], defaultId: 0, cancelId: 0,
        });
        checkSession();
        return response === 1;
    };
    const wallet = new WalletSession({
        testnetOnly: dev,
        ...(mainnetEligible ? { approveMainnet } : {}),
        async open() {
            const result = await dialog.showOpenDialog(window, {
                title: '打开本地加密备份', filters, properties: ['openFile', 'noResolveAliases', 'dontAddToRecent'],
            });
            return result.canceled ? undefined : result.filePaths[0];
        },
        async save(id) {
            const result = await dialog.showSaveDialog(window, {
                title: '另存为新的加密备份', defaultPath: 'sscpay-' + id + '.backup',
                filters, properties: ['createDirectory', 'dontAddToRecent'],
            });
            if (result.canceled || !result.filePath) return undefined;
            return result.filePath.toLowerCase().endsWith('.backup') ? result.filePath : result.filePath + '.backup';
        },
        async saveConfig() {
            const result = await dialog.showSaveDialog(window, {
                title: '导出 SSCPay 只读支付配置', defaultPath: paymentConfigFilename,
                filters: [{ name: 'SSCPay 支付配置', extensions: ['json'] }],
                properties: ['createDirectory', 'dontAddToRecent'],
            });
            if (result.canceled || !result.filePath) return undefined;
            return result.filePath.toLowerCase().endsWith('.json') ? result.filePath : result.filePath + '.json';
        },
    }, services?.sync, services?.sweeps, services?.evm, services?.tron, services?.auto);
    let timeout: ReturnType<typeof setTimeout> | undefined;
    function lock(): void {
        clearTimeout(timeout);
        wallet.lock();
        if (!contents.isDestroyed()) contents.send('wallet:locked');
    }
    function hide(): void {
        clearTimeout(timeout);
        if (wallet.hide()) contents.send('wallet:guarded');
        else lock();
    }
    function armTimeout(): void {
        clearTimeout(timeout);
        timeout = setTimeout(hide, 5 * 60 * 1000);
    }
    // Electron has no Linux lock-screen event. Check logind while sensitive
    // content is open, and again on signing and the final authorization path.
    const watchdog = desktop && setInterval(() => {
        if (wallet.unlocked && !desktop.active()) lock();
    }, 2000);
    const ticker = setInterval(() => {
        void wallet.tick().then(() => { if (wallet.finished) lock(); }).catch(lock);
    }, 5000);
    ipcMain.handle('wallet:request', (event, action: Action): Promise<Result> | Result => {
        if (event.sender !== contents || !event.senderFrame || event.senderFrame !== contents.mainFrame ||
            event.senderFrame.url !== home) return { kind: 'error', message: '拒绝访问。' };
        if (action?.kind !== 'lock' && action?.kind !== 'autoStop' && desktop && !desktop.active()) {
            lock();
            return { kind: 'error', message: unavailable };
        }
        if (action?.kind !== 'autoStatus') armTimeout();
        return wallet.request(action);
    });

    contents.on('before-input-event', (_event, input) => {
        if (input.type === 'keyDown') armTimeout();
    });
    contents.on('before-mouse-event', (_event, input) => {
        if (input.type === 'mouseDown') armTimeout();
    });
    contents.on('render-process-gone', () => wallet.lock());
    contents.on('did-start-navigation', () => wallet.lock());
    window.on('minimize', hide);
    if (process.platform === 'win32') window.on('query-session-end', lock);
    powerMonitor.on('lock-screen', lock);
    powerMonitor.on('suspend', lock);
    window.on('closed', () => {
        clearInterval(ticker);
        clearInterval(watchdog);
        clearTimeout(timeout);
        wallet.lock();
        ipcMain.removeHandler('wallet:request');
        powerMonitor.off('lock-screen', lock);
        powerMonitor.off('suspend', lock);
        app.quit();
    });
    window.once('ready-to-show', () => window.show());
    void window.loadURL(home);
}

if (unsafeLaunch && windows) {
    app.exit(1);
} else if (unsafeLaunch) {
    app.quit();
} else if (!app.requestSingleInstanceLock()) {
    if (selfTest) app.exit(1);
    else app.quit();
} else {
    app.on('second-instance', () => {
        const window = BrowserWindow.getAllWindows()[0];
        if (window?.isMinimized()) window.restore();
        window?.focus();
    });
    void app.whenReady().then(launch);
}

function launch(): void {
    probeStage?.('ready');
    Menu.setApplicationMenu(process.platform === 'darwin' ? Menu.buildFromTemplate([
        { label: productName, submenu: [{ role: 'quit' }] },
        { label: '编辑', submenu: [{ role: 'selectAll' }, { role: 'paste' }] },
    ]) : null);
    createWindow();
}
