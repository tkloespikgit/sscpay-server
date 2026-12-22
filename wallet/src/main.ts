import { app, BrowserWindow, dialog, ipcMain, Menu, nativeImage, Notification, powerMonitor, protocol, safeStorage, session, Tray, utilityProcess } from 'electron';
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { readFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { paymentConfigFilename } from './core/payment-config.js';
import { LinuxSession } from './linux-session.js';
import { restartAfterCrash, setUnattendedStartup } from './startup.js';
import { prepareInstallation } from './update-installer.js';
import { UpdateDownload } from './core/update-download.js';
import { WalletUpdates } from './core/updates.js';
import { WalletSession, type FilePicker } from './core/session.js';
import { WalletMigration } from './core/migration.js';
import { assertScopeAllowed, mainnetGrant } from './core/mainnet.js';
import { WalletSync, type SecretStorage } from './core/sync.js';
import type { Binding, Assignment } from './core/sync-protocol.js';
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
import type { Action, Result, UpdateCommand, UpdateStatus } from './contracts.js';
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
    installed.name === 'sscpay-wallet' && !selfTest;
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
    const unattended = 'kind' in request && request.kind === 'autoSign' && request.policy.durationMinutes === 'unattended';
    if (desktop && !desktop.active(unattended)) {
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

function approvalScope(b: Binding, order?: Assignment): string {
    if (b.merchant_id === 'local') return '独立钱包 · 收款索引 ' + b.method_id;
    const channel = '渠道 #' + b.method_id + ' · ';
    if (b.merchant_id !== 'channel') return channel + '订单商户 #' + b.merchant_id;
    if (!order) return channel + '覆盖当前和今后新增的所有已分配商户';
    if (!order.merchant_id || !order.assignment_id) throw new InputError('缺少商户或渠道分配信息，已停止确认。');
    return channel + '订单商户 #' + order.merchant_id + ' · 分配 #' + order.assignment_id;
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
        p.scope.origin, '保管方 ' + b.owner + ' · ' + approvalScope(b),
        ...(b.merchant_id === 'channel' ? ['授权期内新增商户自动纳入，全渠道共用下列总钱包和每日额度。'] : []),
        b.network + ' · ' + b.asset + ' · 来源 ' + b.source_fingerprint.slice(0, 16),
        '总钱包 ' + p.target, ...(b.contract_address ? ['登记合约 ' + b.contract_address] : []),
        ...(feeAddress ? ['手续费账户 ' + feeAddress, '补款上限（单笔 / 每日）' + format(p.maxFunding, fee) + ' / ' +
            format(p.dailyFunding, fee), '每 ' + fee + ' 折算 ' + format(p.nativePrice, 'USDT')] : []),
        ...(fee === 'TRX' ? ['委托上限 ' + format(p.maxDelegate, fee)] : []),
        '最少 ' + format(p.minimum, b.asset) + ' · 单笔最多 ' + format(p.maxAmount, b.asset) + ' · 每日 ' + format(p.dailyAmount, b.asset),
        '手续费上限（单笔 / 每日）' + format(p.maxCost, fee) + ' / ' + format(p.dailyCost, fee),
        '费用占比上限 ' + p.maxFeeBps + ' 基点' + (p.maxRate ? ' · 最高费率 ' + p.maxRate + ' 最小单位/vB' : ''),
        '节点 ' + p.nodeUrl, '至少 ' + p.confirmations + ' 次确认 · 每 ' + p.intervalMinutes + ' 分钟核对一次',
        (p.durationMinutes === 'unattended' ? '无人值守，持续有效' : p.expires === null ?
            '持续运行，不设到期时间' : '有效至 ' + new Date(p.expires).toLocaleString()) + ' · 版本 ' + p.version.slice(0, 12),
        message,
        p.durationMinutes === 'unattended'
            ? '将用系统密钥库保存本机自动签名授权，注册登录启动。锁屏、关窗后继续，唤醒或登录后无需钱包密码即可恢复。请使用专用电脑，设备失陷可能造成资金损失。手动锁定或停止将清除授权。已广播交易无法撤回。'
            : '授权期间无需逐笔确认，闲置或最小化后继续运行。手动锁定、系统锁屏、休眠或退出将停止。重启后需重新开启，已广播交易无法撤回。',
    ].join('\n');
}

function createSync(window: BrowserWindow, checkSession: (automaticScope?: string) => void) {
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
                plan.scope.origin, b.merchant_id === 'local' ? b.network : b.network + '  ·  ' + (b.owner.startsWith('user:') ? '管理员 #' : '商户 #') + b.owner.split(':')[1],
                approvalScope(b, plan),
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
                plan.scope.origin, '保管方 ' + b.owner + '  ·  ' + approvalScope(b, plan),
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
                plan.scope.origin, '保管方 ' + b.owner + '  ·  ' + approvalScope(b, plan),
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
        ...(mainnetEligible ? { startup: setUnattendedStartup } : {}),
        async approve(trial) {
            const unattended = trial.policy.durationMinutes === 'unattended';
            const continuous = trial.policy.expires === null;
            const { response } = await dialog.showMessageBox(window, {
                type: 'warning', title: productName + (unattended ? ' · 无人值守' : continuous ? ' · 持续运行' : ' · 限时授权'),
                message: trial.policy.scope.binding.environment === 'mainnet'
                    ? '允许这个来源在主网自动签名并转出真实资金？' : '允许这个来源在测试网自动签名和广播？',
                detail: approvalDetails(trial), buttons: ['取消', unattended ? '允许无人值守并登录启动' :
                    continuous ? '确认持续运行' : '开启自动归集'], defaultId: 0, cancelId: 0,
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
    return { store, secrets, sync, sweeps, evm, tron, auto, migration: new WalletMigration(store, secrets) };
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
                document.querySelector('#checkUpdate').hidden && document.querySelector('#updatePanel').hidden &&
                document.querySelector('#notice').hidden &&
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
    const migrationFilters = [{ name: 'SSCPay Wallet 加密迁移包', extensions: ['sscmove'] }];
    let services: ReturnType<typeof createSync> | undefined;
    function checkSession(automaticScope?: string): void {
        if (desktop && !desktop.active(!!automaticScope && services?.auto.allowsLocked(automaticScope))) {
            protect();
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
                '保管方 ' + b.owner + ' · ' + approvalScope(b),
                b.network + ' · ' + b.asset, '来源 ' + b.source_fingerprint,
                ...(b.contract_address ? ['正式合约 ' + b.contract_address] : []),
                ...(payer ? ['手续费账户 ' + payer, '补费 ' + (permissions.fund ? '允许' : '禁止')] : []),
                ...(b.network === 'tron-mainnet' ? ['能量委托 ' + (permissions.delegate ? '允许' : '禁止')] : []),
                '手动签名和广播 · 每次确认', permissions.auto ? '允许另外申请自动归集授权' : '禁止自动归集',
                scope.origin === 'local' ? '独立钱包仅授权所选范围。锁定后权限失效。自动归集须另行确认。'
                    : scope.timestamp === null ? '设备配对长期有效。手动权限限本次解锁。无人值守须另行确认，撤销或换机后停止。'
                    : '授权仅本次解锁有效，最迟在配对失效时结束。请核实真实资金风险和所有归属信息。',
            ].join('\n'),
            buttons: ['取消', '允许此主网来源'], defaultId: 0, cancelId: 0,
        });
        checkSession();
        return response === 1;
    };
    const wallet = new WalletSession({
        testnetOnly: dev,
        ...(mainnetEligible ? { approveMainnet } : {}),
        async openMigration() {
            const result = await dialog.showOpenDialog(window, {
                title: '选择原设备导出的加密迁移包', filters: migrationFilters,
                properties: ['openFile', 'noResolveAliases', 'dontAddToRecent'],
            });
            return result.canceled ? undefined : result.filePaths[0];
        },
        async saveMigration(id) {
            const result = await dialog.showSaveDialog(window, {
                title: '在本地保存加密迁移包', defaultPath: 'sscpay-' + id + '.sscmove',
                filters: migrationFilters, properties: ['createDirectory', 'dontAddToRecent'],
            });
            if (result.canceled || !result.filePath) return undefined;
            return result.filePath.toLowerCase().endsWith('.sscmove') ? result.filePath : result.filePath + '.sscmove';
        },
        async confirmMigration(info) {
            checkSession();
            const targets = info.targets.filter(item => item.automatic);
            const { response } = await dialog.showMessageBox(window, {
                type: 'warning', title: 'SSCPay Wallet · 更换设备',
                message: '已核实旧机停止签名、迁移包摘要和归集目标？',
                detail: [
                    '钱包 ' + info.walletId + ' · ' + info.environment, '导出于 ' + info.createdAt,
                    '文件 SHA-256 ' + info.digest,
                    '归集记录 ' + info.transactions + ' 条，待核对 ' + info.pending + ' 条。',
                    ...targets.slice(0, 5).map(t => '策略 #' + t.methodId + ' · ' + t.network + ' · ' + t.asset + ' → ' + t.target),
                    ...(targets.length > 5 ? ['另有 ' + (targets.length - 5) + ' 个策略目标，请在迁移预览中逐项核对。'] : []),
                    '将另存原加密备份并恢复本机记录。不会沿用旧设备授权或启动自动归集。',
                    '如有在途交易，请先核对原交易哈希和补费，再试转。',
                ].join('\n'),
                buttons: ['取消', '已核对，选择新的备份位置'], defaultId: 0, cancelId: 0,
            });
            checkSession();
            return response === 1;
        },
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
    }, services?.sync, services?.sweeps, services?.evm, services?.tron, services?.auto, services?.migration);
    let timeout: ReturnType<typeof setTimeout> | undefined;
    let tray: Tray | undefined;
    let quitting = false;
    let sleeping = false;
    let restoring = false;
    let loaded = false;
    let retry = false;
    let updates: WalletUpdates | undefined;
    let feed: UpdateDownload | undefined;
    if (mainnetEligible && services) {
        try {
            feed = new UpdateDownload({
                directory: join(app.getPath('userData'), 'updates-v1'), publicKey: installed.updatePublicKey,
                version: installed.version, platform: process.platform + '-' + process.arch,
            });
        } catch { /* An unusable release pin must not prevent local wallet recovery. */ }
    }
    if (feed && services) {
        const { store, secrets, auto } = services;
        updates = new WalletUpdates(feed, {
            devices: signal => store.updateDevices(secrets, signal),
            publish(status) {
                auto.setUpdating(['confirming', 'waiting', 'preparing', 'installing'].includes(status.phase));
                if (!quitting && !contents.isDestroyed()) contents.send('wallet:update-status', status);
                if (status.phase === 'ready' && !status.reason && !window.isVisible() && Notification.isSupported()) {
                    try {
                        const note = new Notification({ title: productName, body: '新版已下载并验签。打开钱包确认安装。' });
                        note.on('click', () => show());
                        note.show();
                    } catch { /* The update remains available in the wallet. */ }
                }
            },
            canInstall: () => !quitting && !sleeping && !restoring && !retry && wallet.canPrepareUpdate && window.isVisible() &&
                !window.isMinimized() && (!desktop || desktop.active()),
            pending: () => wallet.working || auto.unsettled || store.waitingForSettlement(),
            async confirm(update, signal) {
                const { response } = await dialog.showMessageBox(window, {
                    signal, type: 'question', title: productName + ' · 安装更新',
                    message: '安装已验签的正式版 v' + update.version + ' 并重启钱包？',
                    detail: [
                        '当前版本 v' + installed.version + ' · ' + update.platform,
                        '安装包 SHA-256  ' + update.sha256,
                        '确认后将暂停新归集，等待在途交易核清。请先保存未完成的操作。',
                        '原配对和本机记录保留。重启后无人值守任务重新核查授权。手动权限、限时和持续运行需重新开启。',
                    ].join('\n'),
                    buttons: ['取消', '确认安装并重启'], defaultId: 0, cancelId: 0,
                });
                return response === 1;
            },
            prepare: prepareInstallation,
            mark: version => store.markUpdate(version),
            clear: () => { if (!quitting) store.takeUpdate(); },
            quit: () => app.quit(),
        });
    }
    const updateClock = updates && setInterval(() => {
        if (!sleeping && !quitting && loaded) updates?.poll();
    }, 60000);
    function interruptInstall(): void {
        if (updates?.confirming || updates?.draining || updates?.installing) updates.cancel();
    }
    const show = () => {
        if (window.isDestroyed()) return;
        window.show();
        if (window.isMinimized()) window.restore();
        window.focus();
    };
    function releaseTray(): void {
        if (!tray) return;
        tray.destroy();
        tray = undefined;
        if (!quitting) show();
    }
    function lock(): void {
        interruptInstall();
        clearTimeout(timeout);
        retry = false;
        wallet.lock();
        if (!contents.isDestroyed()) contents.send('wallet:locked');
        releaseTray();
    }
    function protectedView(): void {
        if (!contents.isDestroyed()) contents.send('wallet:guarded', wallet.unattended);
    }
    function protect(): void {
        interruptInstall();
        clearTimeout(timeout);
        if (restoring || retry) return;
        if (wallet.screenLock()) protectedView();
        else if (!contents.isDestroyed()) contents.send('wallet:locked');
    }
    function hide(): void {
        clearTimeout(timeout);
        if (restoring || retry) return;
        if (wallet.hide()) protectedView();
        else if (wallet.unattended) protect();
        else lock();
    }
    function armTimeout(): void {
        clearTimeout(timeout);
        timeout = setTimeout(hide, 5 * 60 * 1000);
    }
    function suspend(): void {
        updates?.cancel();
        clearTimeout(timeout);
        retry = false;
        wallet.suspend();
        if (!contents.isDestroyed()) contents.send('wallet:locked');
    }
    function sleep(): void {
        sleeping = true;
        suspend();
    }
    async function recover(): Promise<void> {
        if (!mainnetEligible || !loaded || sleeping || quitting || restoring || wallet.unattended) return;
        if (!services?.auto.recoverable) { retry = false; return; }
        if (!retry) contents.send('wallet:guarded', true, true);
        retry = true;
        if (wallet.unlocked || (desktop && !desktop.active(true))) return;
        restoring = true;
        try {
            if (await wallet.resume()) protectedView();
            if (quitting || sleeping) return;
            retry = !wallet.unattended && services.auto.recoverable;
            if (!retry && !wallet.unattended) {
                contents.send('wallet:locked');
                releaseTray();
            }
        } catch {
            if (!quitting && !sleeping) retry = services.auto.recoverable;
        } finally {
            restoring = false;
        }
    }
    function wake(): void {
        sleeping = false;
        void recover();
        updates?.poll();
    }
    function restart(): void {
        if (quitting || !wallet.unattended) return;
        quitting = true;
        wallet.suspend();
        restartAfterCrash();
    }
    // Linux reports the user session separately from the screen lock. A missing, remote
    // or switched session suspends even unattended signing until a valid login is observed.
    const watchdog = desktop && setInterval(() => {
        if ((updates?.confirming || updates?.draining || updates?.installing) && !desktop.active()) interruptInstall();
        if (!sleeping && !restoring && wallet.unlocked && !desktop.active()) {
            if (wallet.unattended && !desktop.active(true)) {
                suspend();
                void recover();
            } else if (wallet.needsScreenLock) protect();
        }
    }, 2000);
    const ticker = setInterval(() => {
        if (sleeping || quitting || restoring || updates?.installing || updates?.confirming) return;
        if (retry) { void recover(); return; }
        void wallet.tick().then(() => { if (wallet.finished) lock(); }).catch(lock);
    }, 5000);
    ipcMain.handle('wallet:update', (event, command: UpdateCommand): UpdateStatus | Promise<UpdateStatus> => {
        if (event.sender !== contents || !event.senderFrame || event.senderFrame !== contents.mainFrame ||
            event.senderFrame.url !== home || quitting || sleeping) return { phase: 'disabled' };
        if (!updates) return mainnetEligible && services ? { phase: 'failed', reason: 'check' } : { phase: 'disabled' };
        if (['check', 'install', 'cancel', 'later', 'show'].includes(command)) return updates.command(command);
        return updates.status;
    });
    ipcMain.handle('wallet:request', (event, action: Action): Promise<Result> | Result => {
        if (event.sender !== contents || !event.senderFrame || event.senderFrame !== contents.mainFrame ||
            event.senderFrame.url !== home) return { kind: 'error', message: '拒绝访问。' };
        const stopping = ['lock', 'autoStop', 'mainnetDisable'].includes(action?.kind);
        if (stopping) interruptInstall();
        else if (updates?.confirming || updates?.installing || (updates?.draining &&
            !['autoStatus', 'sweepHistory', 'evmHistory', 'tronHistory', 'checkSweep', 'evmCheck', 'tronCheck'].includes(action?.kind))) {
            return { kind: 'error', message: '正在准备更新。如需办理其他操作，请先取消更新。' };
        }
        if (action?.kind === 'lock') {
            retry = false;
            releaseTray();
        } else if (action?.kind !== 'autoStop' && (restoring || retry)) {
            return { kind: 'guarded', unattended: true, recovering: true };
        }
        if (action?.kind !== 'lock' && action?.kind !== 'autoStop' && desktop && !desktop.active()) {
            protect();
            return { kind: 'error', message: unavailable };
        }
        if (action?.kind !== 'autoStatus') armTimeout();
        return wallet.request(action).then(result => {
            if (action?.kind === 'confirmScope' && result.kind === 'sources' && !quitting) void updates?.command('check');
            return result;
        });
    });

    contents.on('before-input-event', (_event, input) => {
        if (input.type === 'keyDown') armTimeout();
    });
    contents.on('before-mouse-event', (_event, input) => {
        if (input.type === 'mouseDown') armTimeout();
    });
    contents.on('render-process-gone', (_event, details) => {
        if (details.reason !== 'clean-exit') restart();
        if (!quitting) suspend();
    });
    contents.on('did-start-navigation', () => { if (loaded) suspend(); });
    contents.on('did-finish-load', () => {
        loaded = true;
        void recover();
        if (updates) {
            contents.send('wallet:update-status', updates.status);
            updates.start(installed.version, services?.store.takeUpdate());
        } else if (mainnetEligible && services) {
            contents.send('wallet:update-status', { phase: 'failed', reason: 'check' });
        }
    });
    window.on('minimize', hide);
    if (process.platform === 'win32') window.on('query-session-end', () => { quitting = true; suspend(); });
    powerMonitor.on('lock-screen', protect);
    powerMonitor.on('suspend', sleep);
    powerMonitor.on('resume', wake);
    app.on('activate', show);
    app.on('before-quit', () => { quitting = true; updates?.cancel(); wallet.suspend(); });
    if (mainnetEligible) process.on('uncaughtExceptionMonitor', restart);
    window.on('close', event => {
        if (quitting || !(wallet.unattended || retry || restoring)) return;
        event.preventDefault();
        protect();
        try {
            if (!tray) {
                tray = new Tray(nativeImage.createFromPath(icon).resize({ width: 20, height: 20 }));
                tray.setToolTip(productName + ' · 无人值守归集');
                tray.on('click', show);
                tray.setContextMenu(Menu.buildFromTemplate([
                    { label: '显示钱包', click: show },
                    { label: '停止归集并清除自动恢复授权', click: lock },
                ]));
            }
            window.hide();
        } catch { window.minimize(); }
    });
    window.on('closed', () => {
        quitting = true;
        updates?.cancel();
        clearInterval(updateClock);
        tray?.destroy();
        clearInterval(ticker);
        clearInterval(watchdog);
        clearTimeout(timeout);
        wallet.suspend();
        ipcMain.removeHandler('wallet:request');
        ipcMain.removeHandler('wallet:update');
        powerMonitor.off('lock-screen', protect);
        powerMonitor.off('suspend', sleep);
        powerMonitor.off('resume', wake);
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
        window?.show();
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
