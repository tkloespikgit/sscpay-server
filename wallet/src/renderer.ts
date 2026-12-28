import { Workspace } from './workspace.js';
import { label, networkNames } from './icons.js';
import { pairingGroups, pairingReview, syncPaired, type PairingResult } from './pairing.js';
import type { Action, AddressPage, Desktop, Result, Scope, Setup, Summary, SweepPreview, SweepRecord, SweepView, SyncAction } from './contracts.js';
import type { EvmPreview, EvmRecord, EvmView } from './contracts.js';
import type { TronPreview, TronView } from './contracts.js';
import type { StakePreview, StakeResources } from './core/tron-stake.js';
import { networkPreset } from './core/network-presets.js';
import { tronMaxCost, tronMaxDelegate } from './core/tron-defaults.js';
import type { MainnetStatus, MigrationInfo, UpdateCommand, UpdateStatus } from './contracts.js';
import type { MainnetPermissions } from './core/mainnet.js';
import type { Assignment } from './core/sync-protocol.js';

declare global {
    interface Window { wallet: Desktop }
}

const node = <T extends HTMLElement = HTMLElement>(id: string) => document.getElementById(id) as T;
const view = node('view');
const channel = document.documentElement.dataset.channel;
const testnetOnly = channel === 'dev';
const mainnetOnly = channel === 'main';
const connections = new Map<string, string>();
let currentEnvironment: Summary['environment'] | undefined;
const banner = node('notice');
const lockButton = node<HTMLButtonElement>('lock');
const value = (id: string) => node<HTMLInputElement>(id).value;
let epoch = 0;
let busy = false;
let hidePhrase: (() => void) | undefined;
let sensitiveSession: symbol | undefined;
let notification: ReturnType<typeof setTimeout> | undefined;
let statusTimer: ReturnType<typeof setTimeout> | undefined;
let desk: Workspace | undefined;
// Display state only. Every authorization, signature and publication is guarded outside the renderer.
const mainnetAccess = new Map<string, MainnetPermissions & { expires: number | null }>();

function permanentPairing(scope: Scope): boolean {
    const { binding: b } = scope;
    return scope.origin !== 'local' && scope.timestamp === null && !scope.offline && b.environment === 'mainnet' &&
        (b.merchant_id === 'channel' ? b.owner.startsWith('user:') : b.owner === 'merchant:' + b.merchant_id);
}

function paired(scope: Scope): boolean {
    if (scope.origin === 'local') return true;
    return permanentPairing(scope) || (!scope.offline && scope.timestamp !== null && Date.parse(scope.timestamp) > Date.now());
}

function scopeTiming(scope: Scope): string {
    if (scope.origin === 'local') return '本机独立扫描 · 签名前再次查链';
    if (permanentPairing(scope)) return '设备配对 · 永久有效，撤销或换机后失效';
    if (!scope.offline && scope.timestamp === new Date(0).toISOString()) return '迁移记录 · 请在原站点重新配对新设备';
    return (scope.offline ? '离线清单 · 导出于 ' : readOnlyMainnet(scope) ? '仅供核对 · 到期于 ' : '在线授权 · 到期于 ') + scope.timestamp;
}

function mainnetLabel(): void {
    for (const [id, p] of mainnetAccess) if (p.expires !== null && p.expires <= Date.now()) mainnetAccess.delete(id);
    const state = node('mainnetState');
    state.textContent = currentEnvironment === 'testnet' ? '测试网 · 仅限测试币' : testnetOnly ? '仅限测试币' :
        !mainnetOnly && !currentEnvironment ? '本地开发' :
        mainnetAccess.size ? '主网已授权 · ' + mainnetAccess.size + ' 个来源' : '主网只读';
    state.classList.toggle('live', mainnetAccess.size > 0);
}

function mayContinue(scope: Scope): boolean {
    const grant = mainnetAccess.get(scope.id);
    return scope.binding.environment === 'testnet' ||
        Boolean(grant && (grant.expires === null || grant.expires > Date.now()));
}

const icons = {
    plus: '<path d="M12 5v14M5 12h14"/>',
    folder: '<path d="M3 8V5a1 1 0 0 1 1-1h6l2 3h7a2 2 0 0 1 2 2v1M3 8v10a2 2 0 0 0 2 2h14l3-10H6L3 19"/>',
    key: '<circle cx="8" cy="9" r="5"/><path d="M12 12l9 9m-5-5 3-3m0 6 2-2"/>',
    shield: '<path d="M12 2 3.5 5.5V11c0 5.5 4 9 8.5 11 4.5-2 8.5-5.5 8.5-11V5.5Z"/><path d="m8.5 11 2.5 2.5 4.5-5"/>',
    next: '<path d="m9 6 6 6-6 6"/>',
    prev: '<path d="m15 6-6 6 6 6"/>',
    check: '<path d="m5 12 4 4 10-10"/>',
    lock: '<rect x="4" y="10" width="16" height="11" rx="3"/><path d="M8 10V7a4 4 0 0 1 8 0v3m-4 4v3"/>',
    download: '<path d="M12 3v12m-5-5 5 5 5-5M4 16v3a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-3"/>',
};

function glyph(icon: keyof typeof icons): string {
    return '<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        + icons[icon] + '</svg>';
}

function notify(message: string, success = false): void {
    clearTimeout(notification);
    banner.textContent = message;
    banner.classList.toggle('success', success);
    banner.hidden = false;
    notification = setTimeout(() => { banner.hidden = true; }, success ? 3000 : 7500);
}

// Only static templates are inserted as markup. Wallet data, including words, is rendered as text.
function page(markup: string, state: 'home' | 'form' | 'open' = 'form'): void {
    clearTimeout(statusTimer);
    hidePhrase?.();
    hidePhrase = undefined;
    for (const input of view.querySelectorAll<HTMLInputElement | HTMLTextAreaElement>('input[type=password], textarea')) {
        input.value = '';
    }
    banner.hidden = true;
    banner.textContent = '';
    node('networks').hidden = true;
    mainnetLabel();
    if (desk) desk.header();
    else {
        node('commands').replaceChildren();
        node('identity').textContent = state === 'home' ? '本地钱包' : '钱包';
    }
    lockButton.hidden = state === 'home' || !!desk;
    lockButton.innerHTML = glyph('lock') + '退出并清除';
    view.className = state;
    if (desk) desk.mount(view, markup);
    else view.innerHTML = markup;
    view.querySelector('h1')?.focus({ preventScroll: true });
    window.scrollTo(0, 0);
}

async function send(action: Action): Promise<Result | undefined> {
    if (busy && action.kind !== 'lock' && action.kind !== 'lockView') return;
    const request = epoch;
    busy = true;
    view.setAttribute('inert', '');
    document.body.classList.add('busy');
    banner.hidden = true;
    try {
        const result = await window.wallet.request(action);
        if (request !== epoch) return;
        if (result.kind === 'error') notify(result.message);
        else if (result.kind === 'locked') reset('钱包会话已清除，请重新打开。');
        else if (result.kind === 'guarded') guarded(result.unattended, result.recovering, result.cleanupOnly, result.running, result.needsBackup);
        else if (result.kind !== 'cancelled') return result;
    } catch {
        if (request === epoch) notify('本地钱包服务未响应，请重新打开应用。');
    } finally {
        if (request === epoch) clearBusy();
    }
}

function clearBusy(): void {
    busy = false;
    view.removeAttribute('inert');
    document.body.classList.remove('busy');
}

function reset(message?: string): void {
    epoch++;
    desk?.destroy();
    desk = undefined;
    connections.clear();
    currentEnvironment = undefined;
    mainnetAccess.clear();
    clearBusy();
    home();
    if (message) notify(message, true);
}

async function lock(): Promise<void> {
    hidePhrase?.();
    const generation = epoch;
    const stop = node<HTMLButtonElement>('stopAndLock');
    if (stop) stop.disabled = true;
    try {
        const result = await window.wallet.request({ kind: 'lock' });
        if (generation !== epoch) return;
        if (result.kind === 'locked') return reset('已关闭当前钱包。');
    } catch { /* The main process must confirm that signing has stopped. */ }
    if (generation === epoch) {
        if (stop) stop.disabled = false;
        notify('尚未确认钱包已关闭，请重试。');
    }
}

function form(handler: () => Promise<void>): void {
    const pass = view.querySelector<HTMLInputElement>('#passphrase');
    if (pass) {
        pass.oninput = () => {
            node('extra').querySelector('summary')!.textContent = pass.value
                ? 'BIP39 附加口令（已填写，收起后仍生效）'
                : 'BIP39 附加口令（可选）';
        };
    }
    node('form').onsubmit = event => {
        event.preventDefault();
        void handler();
    };
}

// Leave window protection enabled until Chromium has painted the replacement page.
function finishSensitive(): void {
    const session = sensitiveSession;
    if (!session) return;
    requestAnimationFrame(() => requestAnimationFrame(async () => {
        if (session !== sensitiveSession) return;
        try {
            const result = await window.wallet.request({ kind: 'finishSensitive' });
            if (result.kind === 'protectionRestored' && session === sensitiveSession) sensitiveSession = undefined;
        } catch { /* Keep protection enabled if the main process is unavailable. */ }
    }));
}

function home(): void {
    connections.clear();
    currentEnvironment = undefined;
    page(`<section class="welcome">
        <div class="feature">
            <div class="wallet-art" aria-hidden="true">
                <div class="mint"></div><div class="blue"></div>
                <div class="leather"><img src="/logo.png" alt=""><div class="clasp"></div></div>
            </div>
            <div class="feature-copy">
                <strong>${testnetOnly ? '五种测试资产，一个钱包' : '五种资产，一个钱包'}</strong>
                <p>在这台设备上创建与恢复收款地址。<br>助记词和备份密码只在本地处理。</p>
                <div class="chips"><span>BTC</span><span>LTC</span><span>ETH</span><span>USDT · ERC20</span><span>USDT · TRC20</span></div>
            </div>
        </div>
        <div class="actions">
            <h1 tabindex="-1">本地钱包</h1>
            <p>${testnetOnly ? '仅使用测试币和测试钱包。' : '首次使用请创建钱包，已有钱包可从备份恢复。'}</p>
            <button id="new" class="choice main-choice"><i>` + glyph('plus') + `</i><span>创建新钱包<small>生成 24 个英文助记词并加密备份</small></span>` + glyph('next') + `</button>
            <button id="open" class="choice"><i>` + glyph('folder') + `</i><span>打开加密备份<small>从本地 .backup 文件恢复</small></span>` + glyph('next') + `</button>
            <button id="recover" class="choice"><i>` + glyph('key') + `</i><span>用助记词恢复<small>用本钱包生成的 24 个英文单词恢复</small></span>` + glyph('next') + `</button>
            <button id="moveIn" class="choice"><i>` + glyph('download') + `</i><span>恢复迁移备份<small>从旧电脑恢复钱包、归集设置和交易记录</small></span>` + glyph('next') + `</button>
            <div class="safety">` + glyph('shield') + `请在可信设备上操作，避免录屏与远程共享。</div>
        </div>
    </section>`, 'home');
    node('networks').hidden = false;
    node('networks').onclick = networkStatus;
    node('new').onclick = () => setup(false);
    node('open').onclick = openBackup;
    node('recover').onclick = () => setup(true);
    node('moveIn').onclick = () => migrationForm();
    finishSensitive();
}

function networkStatus(): void {
    page(`<section class="network-sheet">
        <div class="sheet-top"><button type="button" class="link" id="home">` + glyph('prev') + `钱包首页</button>
            <small>验收候选版</small></div>
        <h1 tabindex="-1">${mainnetOnly ? '主网支持的币种' : '支持的测试币'}</h1>
        <p>${mainnetOnly ? '主网涉及真实资金。默认只读，转出前需在本机授权。' : '仅使用测试币。测试币没有实际价值。'}</p>
        <table>
            <thead><tr><th>币种</th><th>网络</th><th>手续费从哪里扣</th></tr></thead>
            <tbody>
                <tr><th>BTC</th><td>${mainnetOnly ? '比特币主网' : 'Bitcoin Testnet3'}</td><td>从收款中扣除</td></tr>
                <tr><th>LTC</th><td>${mainnetOnly ? '莱特币主网' : 'Litecoin Testnet'}</td><td>从收款中扣除</td></tr>
                <tr><th>ETH</th><td>${mainnetOnly ? '以太坊主网' : 'Sepolia'}</td><td>从收到的 ETH 中扣除</td></tr>
                <tr><th>USDT · ERC20</th><td>${mainnetOnly ? '以太坊主网' : 'Sepolia'}</td>
                    <td>${mainnetOnly ? '收款地址支付 ETH，可授权专户补足' : '可由专户直接支付测试 ETH'}</td></tr>
                <tr><th>USDT · TRC20</th><td>${mainnetOnly ? '波场主网' : 'Shasta'}</td><td>专户负责激活地址和提供转账资源</td></tr>
            </tbody>
        </table>
        <div class="network-help">${glyph('shield')}<div><h3>打开钱包后，先选择币种</h3>
            在币种名称下方选择节点。请先小额试转，确认总钱包实际到账。
            需要停签时，在操作菜单点击「紧急停止签名」。已提交的交易请先查记录，避免重复转账。</div>
        </div>
    </section>`, 'home');
    node('home').onclick = () => { home(); node('networks').focus(); };
}

function sheet(title: string, intro: string, fields: string, submit: string, step = ''): void {
    page(`<section class="sheet">
        <div class="sheet-top"><button id="back" type="button" class="link">` + glyph('prev') + `钱包首页</button><small>` + step + `</small></div>
        <h1 tabindex="-1">` + title + `</h1><p>` + intro + `</p>
        <form id="form" autocomplete="off" spellcheck="false">` + fields +
        `<button class="primary" id="submit">` + submit + `</button></form></section>`);
    node('back').onclick = lock;
}

function passphrase(confirm: boolean): string {
    return `<details id="extra"><summary>BIP39 附加口令（可选）</summary>
        <p>附加口令会改变所有地址。它不会存进备份，请另行离线保存，注意大小写与空格。</p>
        <label>附加口令<input type="password" id="passphrase" maxlength="512" autocomplete="off"></label>`
        + (confirm ? '<label>确认附加口令<input type="password" id="confirmPassphrase" maxlength="512" autocomplete="off"></label>' : '')
        + '</details>';
}

function migrationForm(summary?: Summary): void {
    const exporting = !!summary;
    const title = exporting ? '导出加密迁移包' : '恢复迁移备份';
    const intro = exporting ? '导出包包含原加密备份、收款地址、总钱包设置、归集和补费记录。导出成功后本机会锁定。'
        : '用旧机导出的 .sscmove 文件恢复到新电脑。仅支持未保存该钱包记录的本机账户，旧设备的配对和签名权限不会迁入。';
    sheet(title, intro,
        `<div class="move-note" id="moveNote"></div>
        <label>原钱包备份密码<input type="password" id="backupPassword" required maxlength="512"></label>`
        + passphrase(false) +
        `<label>${exporting ? '设置独立迁移密码' : '迁移密码'}<input type="password" id="movePassword" required minlength="12" maxlength="512"
            placeholder="12 至 256 个字符"></label>`
        + (exporting ? `<label>再次输入迁移密码<input type="password" id="moveAgain" required maxlength="512"></label>` : '')
        + `<p class="note">迁移包只能在可信设备间离线传递。请分开保管文件与密码，不要上传后台或发送给他人。</p>`,
        exporting ? '选择位置并导出' : '选择迁移包并核对', exporting ? '换机 · 旧电脑' : '换机 · 新电脑');
    node('moveNote').textContent = summary
        ? '钱包 ' + summary.id + ' · ' + (summary.environment === 'mainnet' ? '正式网络' : '测试网络')
        : testnetOnly ? '测试发布版只支持测试钱包。' : '先停止旧机签名。长期配对的主网钱包需在后台「钱包管理 → 更换设备」作废旧机授权。';
    if (summary) {
        node('back').textContent = '返回钱包';
        node('back').onclick = () => wallet(summary);
    }
    form(async () => {
        const password = value('backupPassword');
        const migrationPassword = value('movePassword');
        const extra = value('passphrase');
        const mismatch = exporting && migrationPassword !== value('moveAgain');
        for (const input of view.querySelectorAll<HTMLInputElement>('input[type=password]')) input.value = '';
        node('extra').querySelector('summary')!.textContent = 'BIP39 附加口令（可选）';
        if (mismatch) return notify('两次迁移密码不一致，请重新输入。');
        const result = await send({ kind: exporting ? 'migrationExport' : 'migrationPreview',
            password, passphrase: extra, migrationPassword });
        if (result?.kind === 'migrationPreview') migrationDetails(result.info, 'preview', result.id);
        if (result?.kind === 'migrationSaved') migrationDetails(result.info, 'saved');
    });
}

function migrationDetails(info: MigrationInfo, phase: 'saved' | 'preview' | 'restored', id = ''): void {
    const review = phase === 'preview';
    const saved = phase === 'saved';
    if (!review) {
        desk?.destroy();
        desk = undefined;
        currentEnvironment = undefined;
        connections.clear();
        mainnetAccess.clear();
    }
    page(`<section class="sheet migration">
        <div class="sheet-top"><button type="button" id="back" class="link">钱包首页</button><small>设备迁移</small></div>
        <h1 tabindex="-1" id="moveTitle"></h1>
        <p id="moveStatus"></p><div class="scope" id="moveIdentity"></div>
        <div class="move-stats" id="moveStats"></div><p class="move-note" id="movePending"></p>
        <p class="move-note" id="moveMethods" hidden></p>
        <h3>归集目标核对</h3><div id="moveTargets"></div>
        <p class="note" id="moveNext"></p>
        <form id="form" autocomplete="off">
            <label class="agree" id="moveCheck"><input id="confirmed" type="checkbox" required>我已核实钱包、文件摘要和目标地址，旧机已停止签名。</label>
            <button class="primary" id="moveFinish"></button>
        </form></section>`, review ? 'form' : 'home');
    node('back').onclick = review ? lock : home;
    node('moveTitle').textContent = review ? '核对迁移内容' : saved ? '迁移包已导出，旧机已锁定' : '已恢复钱包和记录';
    node('moveStatus').textContent = review ? '请与旧机逐项比对。确认后会另存原加密钱包备份并导入记录。'
        : saved ? '保存好下方摘要，供新机比对。导出不会撤销后台授权，请勿再次在旧机签名。'
        : '请用原密码打开刚保存的 .backup 文件。重新扫描或配对后再核对归集权限。';
    node('moveIdentity').append(textElement('strong', (info.environment === 'mainnet' ? '正式网络' : '测试网络') + ' · ' + info.walletId),
        textElement('small', '导出时间 ' + info.createdAt), textElement('small', '文件 SHA-256'), textElement('code', info.digest));
    for (const [name, count] of [['来源', info.sources], ['收款地址', info.addresses], ['归集记录', info.transactions], ['归集目标', info.targets.length]]) {
        const stat = document.createElement('div');
        stat.append(textElement('strong', String(count)), textElement('small', String(name)));
        node('moveStats').append(stat);
    }
    node('movePending').textContent = info.pending + ' 条待核对。请按原交易哈希核实转账、补费和委托状态，未确认前切勿重复操作。';
    node('movePending').classList.toggle('attention', info.pending > 0);
    if (info.pairedMethods.length) {
        node('moveMethods').hidden = false;
        node('moveMethods').textContent = '本机记录涉及主网渠道 #' + info.pairedMethods.join('、#')
            + '。请对照后台「授权设备」，逐个渠道更换设备，检查是否还有未列出的旧机授权。';
    }
    if (!info.targets.length) node('moveTargets').append(textElement('p', '未记录归集目标。授权前请在可信设备核对完整地址。'));
    for (const item of info.targets) {
        const card = document.createElement('div');
        card.className = 'scope';
        card.append(textElement('strong', item.asset + ' · ' + item.network + (item.automatic ? ' · 历史设置' : ' · 历史交易')),
            textElement('span', item.origin + ' · ' + item.owner + ' · 渠道 #' + item.methodId
                + (item.merchantId === 'channel' ? ' · 所有已分配商户' : ' · 商户 #' + item.merchantId)),
            textElement('code', item.target));
        node('moveTargets').append(card);
    }
    const replacement = info.pairedMethods.length ? '由归属人逐个渠道选择「钱包管理 → 更换设备」。' : '';
    node('moveNext').textContent = replacement + (saved
        ? '新电脑选择「恢复迁移备份」，随后重新配对。确认恢复完成前保留旧机及备份。'
        : '在新机重新扫描或配对并同步。先核对历史和在途交易，再在本机小额试转。');
    node('moveCheck').hidden = !review;
    node<HTMLInputElement>('confirmed').disabled = !review;
    node('moveFinish').textContent = review ? '确认并另存钱包备份' : saved ? '返回首页' : '打开已恢复的备份';
    form(async () => {
        if (!review) return saved ? home() : openBackup();
        const result = await send({ kind: 'migrationRestore', id, confirmed: node<HTMLInputElement>('confirmed').checked });
        if (result?.kind === 'migrationRestored') migrationDetails(result.info, 'restored');
    });
}

async function setup(recover: boolean): Promise<void> {
    if (busy) return;
    const session = sensitiveSession = Symbol();
    const result = await send({ kind: 'protectSensitive' });
    if (session !== sensitiveSession || result?.kind !== 'protected') {
        if (session === sensitiveSession && node('new')) {
            notify('未能开启窗口保护，请重试。');
            finishSensitive();
        }
        return;
    }
    sheet(recover ? '用助记词恢复' : '创建新钱包',
        testnetOnly ? '只使用测试钱包的助记词和附加口令。'
            : mainnetOnly ? '本钱包只用于主网。请为每个保管方使用独立的助记词。'
            : recover ? '仅适用于 SSCPay Wallet 的英文 24 词钱包。必须选择原来的网络，并填写原附加口令（如有）。'
            : '请为每个网络使用独立的助记词。',
        `<label>钱包名称<input id="name" required maxlength="48" placeholder="例如　工作室收款" autocomplete="off"></label>
        ` + (testnetOnly || mainnetOnly
            ? `<p class="move-note">${testnetOnly ? '测试网络 · 仅限测试币' : '主网 · 使用真实资金'}</p>`
            : `<fieldset><legend>钱包网络</legend>
            <div class="radio"><label><input type="radio" name="env" value="testnet" checked>测试网络</label>
            <label><input type="radio" name="env" value="mainnet">正式网络</label></div>
            <p id="envHint">测试地址仅用于测试币。</p></fieldset>`) +
        (recover ? `<label>助记词<textarea id="phrase" class="masked" rows="3" maxlength="1024" required placeholder="按原顺序输入，用空格分隔"></textarea></label>
        <button type="button" id="showPhrase" class="link">显示助记词</button>
        <label>原钱包 ID（建议填写）<input id="expected" maxlength="64" placeholder="输入后自动核对网络与附加口令"></label>` : '')
        + passphrase(!recover), recover ? '恢复并核对地址' : '生成助记词', recover ? '恢复钱包' : '第 1 步，共 3 步');
    if (recover) {
        const phrase = node('phrase');
        const toggle = node('showPhrase');
        let timeout: ReturnType<typeof setTimeout>;
        const hide = () => {
            clearTimeout(timeout);
            phrase.classList.add('masked');
            toggle.textContent = '显示助记词';
        };
        hidePhrase = hide;
        toggle.onclick = () => {
            if (!phrase.classList.contains('masked')) return hide();
            phrase.classList.remove('masked');
            toggle.textContent = '隐藏助记词';
            timeout = setTimeout(hide, 30000);
        };
    }
    const mainnet = () => mainnetOnly || (!testnetOnly && document.querySelector<HTMLInputElement>('input[value="mainnet"]')!.checked);
    if (node('envHint')) node('form').onchange = () => {
        node('envHint').textContent = mainnet() ? '请为每个主网保管方创建独立钱包。严禁复用测试助记词或其他保管方的助记词。' : '测试地址仅用于联调，不能接收正式资产。';
    };
    form(async () => {
        const setup: Setup = { name: value('name'), environment: mainnet() ? 'mainnet' : 'testnet', passphrase: value('passphrase') };
        if (!recover && setup.passphrase !== value('confirmPassphrase')) return notify('两次输入的附加口令不一致。');
        hidePhrase?.();
        const result = await send(recover
            ? { kind: 'recover', setup, phrase: value('phrase'), expectedId: value('expected') }
            : { kind: 'create', setup });
        if (result?.kind !== 'draft') return;
        if (recover) save(result.summary, true);
        else words(result.summary, result.positions);
    });
}

function words(summary: Summary, positions: number[]): void {
    sheet('离线记录助记词', '按顺序抄写全部 24 个单词。持有助记词及附加口令的人可以控制钱包，请勿截屏、拍照或发送给他人。',
        `<section id="grid" class="words" aria-label="助记词列表"></section>
        <button type="button" id="show" class="link">显示助记词</button>
        <label class="agree"><input type="checkbox" required id="written">我已离线记录助记词和已设置的附加口令</label>`,
        '核对助记词', '第 2 步，共 3 步');
    const grid = node('grid');
    const toggle = node('show');
    const proceed = node<HTMLButtonElement>('submit');
    proceed.disabled = true;
    let hideTimer: ReturnType<typeof setTimeout>;
    let visible = false;
    function paint(words?: string[]): void {
        visible = Boolean(words);
        clearTimeout(hideTimer);
        grid.replaceChildren();
        for (let index = 0; index < 24; index++) {
            const cell = document.createElement('div');
            const count = document.createElement('small');
            count.textContent = String(index + 1);
            cell.append(count, words?.[index] ?? '••••••');
            grid.append(cell);
        }
        toggle.textContent = visible ? '隐藏助记词' : '显示助记词';
    }
    paint();
    hidePhrase = () => paint();
    toggle.onclick = async () => {
        if (visible) return paint();
        const result = await send({ kind: 'reveal' });
        if (result?.kind === 'words' && document.hasFocus()) {
            paint(result.words);
            proceed.disabled = false;
            hideTimer = setTimeout(() => paint(), 60000);
        }
    };
    form(async () => {
        sheet('核对你的记录', '填写下列位置的单词，确认备份可读。', '<div class="answers">' +
            positions.map((index, i) => '<label>第 ' + (index + 1) + ' 个单词<input maxlength="32" required type="password" autocomplete="off" id="answer' + i + '"></label>').join('')
            + '</div><button type="button" id="again" class="link">重新查看助记词</button>',
            '确认并设置备份密码', '第 2 步，共 3 步');
        node('again').onclick = () => words(summary, positions);
        form(async () => {
            const result = await send({ kind: 'verify', answers: positions.map((_, i) => value('answer' + i)) });
            if (result?.kind === 'verified') save(summary, false);
        });
    });
}

function passwordField(id: string, text: string): string {
    return '<label>' + text + '<input type="password" autocomplete="off" required maxlength="512" id="' + id + '"></label>';
}

function save(summary: Summary, recovered: boolean): void {
    sheet(recovered ? '核对恢复的钱包' : '加密并备份钱包',
        recovered ? '附加口令输错也能派生有效地址。请对照原钱包 ID 和地址，确认一致后再保存。'
            : '用独立密码加密本地文件。每次打开都需要这个密码，请将文件和密码分开保管。',
        `<div class="identity"><small>钱包 ID</small><code id="walletId"></code><small id="networkCheck"></small></div>`
        + (recovered ? '<div id="checks" class="checks"></div><label class="agree"><input id="checked" required type="checkbox">我已核对钱包身份和地址</label>' : '')
        + passwordField('password', '备份密码（12 至 256 个字符）') + passwordField('confirm', '确认备份密码')
        + '<p class="note">仅保存到本地新文件，不覆盖旧备份。' +
        (summary.usesPassphrase ? '此钱包还需要另行保存的 BIP39 附加口令。' : '') + '</p>',
        '选择位置并保存', recovered ? '保存恢复结果' : '第 3 步，共 3 步');
    node('walletId').textContent = summary.id;
    node('networkCheck').textContent = summary.environment === 'mainnet' ? '正式网络' : '测试网络';
    if (recovered) {
        for (const branch of summary.branches) {
            const line = document.createElement('code');
            line.textContent = label(branch.network, branch.asset) + ' /0　' + branch.addresses[0];
            node('checks').append(line);
        }
    }
    form(async () => {
        if (value('password') !== value('confirm')) return notify('两次输入的备份密码不一致。');
        const result = await send({ kind: 'save', password: value('password') });
        if (result?.kind === 'opened') {
            if (await showOpened(result.summary)) notify('已加密保存，文件回读验证通过。请另在可信设备完成恢复演练。', true);
        }
    });
}

function openBackup(): void {
    sheet('打开加密备份', testnetOnly ? '选择测试钱包的 .backup 文件，输入保存时的备份密码。' :
        '输入保存文件时设置的备份密码，再选择本地 .backup 文件。若原钱包启用了附加口令，也请在下方填写。',
        passwordField('password', '备份密码') + passphrase(false), '选择备份并打开');
    form(async () => {
        const result = await send({ kind: 'open', password: value('password'), passphrase: value('passphrase') });
        if (result?.kind === 'opened') {
            if (await showOpened(result.summary)) notify('已打开钱包，收款地址核对通过。', true);
        }
    });
}

function exportConfig(summary: Summary): void {
    const success = (count: number) => notify('已导出 ' + count + ' 项只读支付配置。请仅导入可信的 SSCPay 后台。', true);
    if (summary.environment === 'mainnet') {
        void send({ kind: 'exportConfig' }).then(result => {
            if (result?.kind === 'exported') success(result.count);
        });
        return;
    }
    page(`<section class="sheet">
        <div class="sheet-top"><button id="back" type="button" class="link">` + glyph('prev') + `返回钱包</button>
        <span class="tag">测试网络</span></div>
        <h1 tabindex="-1">导出支付配置</h1>
        <p>已包含 BTC、LTC 和 ETH。需要测试 USDT 时，请从 SSCPay 后台的测试合约配置中复制相应地址。留空即可跳过该网络的 USDT。</p>
        <form id="form" autocomplete="off" spellcheck="false">
            <label>USDT-ERC20 · Sepolia 测试合约（可选）
                <input id="sepolia" maxlength="128" placeholder="0x 开头的 42 位地址" autocapitalize="off"></label>
            <label>USDT-TRC20 · Shasta 测试合约（可选）
                <input id="shasta" maxlength="128" placeholder="T 开头的 34 位地址" autocapitalize="off"></label>
            <p class="note">只填写测试合约，切勿输入密码或私钥。钱包离线检查地址格式，后台会核对测试合约白名单。</p>
            <button type="submit" class="primary" id="submit"></button>
        </form>
        <p class="note">JSON 含可关联收款地址的扩展公钥，仅交给可信后台。请另行妥善保管加密备份。</p>
    </section>`, 'open');
    node('back').onclick = () => wallet(summary);
    const update = () => {
        const count = 3 + Number(!!value('sepolia')) + Number(!!value('shasta'));
        node('submit').textContent = '选择位置并导出 ' + count + ' 项配置';
    };
    node('form').oninput = update;
    update();
    form(async () => {
        const result = await send({ kind: 'exportConfig', testContracts: { sepolia: value('sepolia'), shasta: value('shasta') } });
        if (result?.kind === 'exported') {
            wallet(summary);
            success(result.count);
        }
    });
}

function textElement(tag: string, text: string): HTMLElement {
    const element = document.createElement(tag);
    element.textContent = text;
    return element;
}

function precisionFor(asset: string): number {
    return asset === 'USDT' || asset === 'TRX' ? 6 : asset === 'ETH' ? 18 : 8;
}

function decimalAmount(units: string, precision: number): string {
    if (!precision) return units;
    const digits = units.padStart(precision + 1, '0');
    const fraction = digits.slice(-precision).replace(/0+$/, '');
    return digits.slice(0, -precision) + (fraction ? '.' + fraction : '');
}

function amount(units: string, asset: string): string {
    return decimalAmount(units, precisionFor(asset)) + ' ' + asset;
}

function merchantLabel(scope: Scope, item?: Assignment): string {
    if (scope.origin === 'local') return '独立钱包';
    const merchant = item?.merchant_id ?? scope.binding.merchant_id;
    if (merchant === 'channel') return '当前和今后新增的所有已分配商户';
    return '订单商户 #' + merchant + (item?.assignment_id ? ' · 分配 #' + item.assignment_id : '');
}

function readOnlyMainnet(scope: Scope): boolean {
    return scope.binding.environment === 'mainnet' && scope.origin !== 'local' && !permanentPairing(scope);
}

function scopeInfo(scope: Scope, item?: Assignment): HTMLElement {
    const { binding: b } = scope;
    const card = document.createElement('div');
    card.className = 'scope';
    if (scope.origin === 'local') {
        card.append(textElement('strong', label(b.network, b.asset) + ' · ' + b.network),
            textElement('span', '独立钱包　·　收款地址编号 ' + b.method_id));
        return card;
    }
    card.append(textElement('strong', label(b.network, b.asset) + ' · ' + b.network + ' · ' + scope.origin),
        textElement('span', '钱包归属 ' + (b.owner.startsWith('merchant:') ? '商户 #' : '渠道管理员 #') + b.owner.split(':')[1]
            + '　支付渠道 #' + b.method_id + '　' + merchantLabel(scope, item) + '　绑定 v' + b.version));
    if (b.environment === 'mainnet' && b.owner.startsWith('user:') && b.merchant_id !== 'channel')
        card.append(textElement('small', '此来源仅供核对。归集请向支付方式归属人获取渠道配对码。'));
    return card;
}

async function sync(summary: Summary): Promise<void> {
    const result = await send({ kind: 'sources' });
    if (result?.kind === 'sources') sources(summary, result.sources);
}

async function showOpened(summary: Summary): Promise<boolean> {
    const generation = epoch;
    const result = await send({ kind: 'networkSettings' });
    if (generation !== epoch) return false;
    currentEnvironment = summary.environment;
    connections.clear();
    if (result?.kind === 'networkSettings') {
        for (const { network } of summary.branches) {
            const url = result.nodes[network];
            if (url) connections.set(network, url);
        }
    }
    desk = new Workspace(summary, {
        page, send, current: () => generation === epoch, busy: () => busy, notify,
        manual: i => manualSweep(summary, i),
        history: i => {
            const network = summary.branches[i]!.network;
            if (network.startsWith('tron-')) void tronHistory(summary);
            else if (network.startsWith('ethereum-')) void evmHistory(summary);
            else void sweepHistory(summary);
        },
        scan: i => scanForm(summary, undefined, i), network: i => networkSettings(summary, i),
        connection: network => connections.get(network), connectionName, sync: () => sync(summary),
        permissions: () => mainnetSettings(summary), tron: () => openTron(summary),
        export: () => exportConfig(summary), backup: async () => {
            const copied = await send({ kind: 'copyBackup' });
            if (copied?.kind === 'copied') notify('已校验加密副本，副本与原备份密码一致。', true);
        },
        migrate: () => migrationForm(summary),
        lock: () => void send({ kind: 'lockView' }), stop: lock, label, amount, decimal: decimalAmount, localTime,
    });
    await desk.initialize();
    if (generation !== epoch) return false;
    wallet(summary);
    finishSensitive();
    return true;
}

function connectionName(network: string, url?: string): string {
    if (!url) return '未设置连接';
    const preset = networkPreset(network);
    if (preset?.url === url) return preset.provider + ' · 公共节点';
    if (preset?.tatumUrl === url) return connections.get(network) === url ? 'Tatum · 密钥已加密保存' : 'Tatum · 请先配置密钥';
    try { return '自定义 · ' + new URL(url).host; }
    catch { return '请检查连接网址'; }
}

async function saveConnection(network: string, nodeUrl: string, apiKey?: string): Promise<boolean> {
    const result = await send({ kind: 'saveNetwork', network, nodeUrl, ...(apiKey ? { apiKey } : {}) });
    if (result?.kind !== 'networkSettings' || (result.nodes[network] ?? '') !== nodeUrl) return false;
    if (nodeUrl) connections.set(network, nodeUrl);
    else connections.delete(network);
    desk?.connectionChanged(network);
    notify(apiKey ? '网络匹配，Tatum 密钥已加密保存到本机。' :
        nodeUrl ? '已保存，下次使用这个网络时会自动带入。' : '已清除本机设置。', true);
    return true;
}

function networkSettings(summary: Summary, selected: number): void {
    const network = summary.branches[selected]!.network;
    const preset = networkPreset(network);
    if (!preset) return notify('此网络暂不支持设置节点。');
    const body = node('sheetBody');
    body.innerHTML = `<section class="network-settings">
        <input id="connectionNetwork" type="hidden">
        <div class="connection-line"><h2>节点设置</h2><span id="currentNode" role="status"></span>
            <button type="button" class="link" id="testNetwork">测试连接</button>
            <button type="button" class="link danger" id="clearNetwork">清除设置</button></div>
        <div class="node-choices" role="group" aria-label="选择节点">
            <button id="publicChoice">公共节点</button><button id="tatumChoice">Tatum</button>
            <button id="customChoice">自定义节点</button></div>
        <div id="publicNetwork">
            <strong id="provider"></strong><code id="publicUrl"></code>
            <small>服务商能看到所查询的地址和交易。公共节点可能限流，钱包不会自动切换服务商。</small>
        </div>
        <form id="tatumForm" autocomplete="off" spellcheck="false" hidden>
            <label>Tatum ${summary.environment === 'mainnet' ? '主网' : '测试网'} API Key
                <input id="tatumKey" type="password" autocomplete="off" maxlength="512"
                    aria-describedby="tatumInfo tatumStorage" required></label>
            <small id="tatumInfo"></small>
            <small id="tatumStorage">仅填写 Tatum API Key，请勿输入助记词、私钥或钱包密码。密钥由系统密钥库加密保存在本机，仅发送至 Tatum。换机后需重新填写。</small>
        </form>
        <form id="form" autocomplete="off" spellcheck="false" hidden>
            <label>节点网址<input id="connectionUrl" type="url" placeholder="https://" maxlength="2048" required></label>
            <small id="protocolHint"></small>
            <small>使用 HTTPS 或本机 HTTP，不要填入密码、密钥或助记词。</small>
        </form>
        <p class="note" id="connectionFeedback" role="status"></p>
        <p class="note" id="tatumRemoval" hidden>切换服务商或清除设置会删除本机保存的 Tatum 密钥。</p>
    </section>`;
    node('assetActions').insertAdjacentHTML('beforeend', `
        <button class="primary" id="usePublicNode">使用公共节点</button>
        <button class="primary" id="saveTatum" form="tatumForm">测试并保存</button>
        <button class="primary" id="saveNetwork" form="form">保存自定义节点</button>`);
    node<HTMLInputElement>('connectionNetwork').value = network;
    node('provider').textContent = preset.provider;
    node('publicUrl').textContent = preset.url;
    node('tatumChoice').hidden = !preset.tatumUrl;
    if (network.startsWith('bitcoin-') || network.startsWith('litecoin-')) {
        const chain = network === 'bitcoin-testnet' ? 'BTC 测试网仅支持 Testnet3，不支持 Testnet4。' : preset.title + '。';
        node('tatumInfo').textContent = chain + '保存前会核对 Tatum 的 RPC 网络和数据接口权限。扫描时会向 Tatum 发送收款地址并消耗额度。';
    } else {
        node('tatumInfo').textContent = network.startsWith('tron-') ? '代币历史索引和节点请求均由 Tatum 提供。' :
            'ETH 和 USDT-ERC20 共用连接。' + (summary.environment === 'mainnet' ? '' : '待撤销委托确认前仅可替换密钥。');
    }
    node('protocolHint').textContent = network.startsWith('ethereum-') ? '需要支持历史查询的 Ethereum JSON-RPC。'
        : network.startsWith('tron-') ? '需要支持 TronGrid 的交易记录与确认查询。' : '需要兼容 Esplora 的地址查询服务。';
    const custom = node<HTMLInputElement>('connectionUrl');
    const key = node<HTMLInputElement>('tatumKey');
    const choices = [
        ['publicChoice', 'publicNetwork', 'usePublicNode'],
        ['tatumChoice', 'tatumForm', 'saveTatum'],
        ['customChoice', 'form', 'saveNetwork'],
    ] as const;
    const select = (id: string) => {
        key.value = '';
        for (const [choice, panel, action] of choices) {
            node(choice).setAttribute('aria-pressed', String(id === choice));
            node(panel).hidden = node(action).hidden = id !== choice;
        }
    };
    for (const [id] of choices) node(id).onclick = () => select(id);
    const refresh = () => {
        const saved = connections.get(network);
        const use = node<HTMLButtonElement>('usePublicNode');
        use.disabled = saved === preset.url;
        use.textContent = use.disabled ? '已选用' : '使用公共节点';
        node('currentNode').textContent = connectionName(network, saved);
        node('clearNetwork').hidden = node('testNetwork').hidden = !saved;
        node('connectionFeedback').textContent = saved ? '测试连接不发送钱包地址。' : '节点设置仅保存在本机。';
        const tatum = !!preset.tatumUrl && saved === preset.tatumUrl;
        node('tatumRemoval').hidden = !tatum;
        node('saveTatum').textContent = tatum ? '测试并替换' : '测试并保存';
        key.placeholder = tatum ? '请粘贴新的 API Key' : '请粘贴自己的 API Key';
        custom.value = saved && saved !== preset.url && !tatum ? saved : '';
        select(tatum ? 'tatumChoice' : custom.value ? 'customChoice' : 'publicChoice');
    };
    refresh();
    const change = async (url: string) => {
        if (await saveConnection(network, url) && body.isConnected) refresh();
    };
    node('usePublicNode').onclick = () => change(preset.url);
    node('clearNetwork').onclick = () => change('');
    node('tatumForm').onsubmit = async event => {
        event.preventDefault();
        const apiKey = key.value.trim();
        key.value = '';
        if (!preset.tatumUrl || !apiKey) return notify('请填写当前网络的 Tatum API Key。');
        node('connectionFeedback').textContent = '正在核对节点和密钥…';
        const saved = await saveConnection(network, preset.tatumUrl, apiKey);
        if (!body.isConnected) return;
        if (saved) {
            refresh();
            node('tatumChoice').focus();
        } else {
            node('connectionFeedback').textContent = '没有保存，原设置已保留。';
            key.focus();
        }
    };
    node('testNetwork').onclick = async () => {
        const url = connections.get(network);
        if (!url) return;
        const feedback = node('connectionFeedback');
        feedback.textContent = '正在核对网络…';
        const start = performance.now();
        const result = await send({ kind: 'testNetwork', network, nodeUrl: url });
        if (!feedback.isConnected) return;
        if (result?.kind === 'networkChecked') {
            feedback.textContent = '网络匹配 · ' + Math.round(performance.now() - start) + ' ms · ' + localTime(Date.now()) + '。余额和交易将在操作时另行核对。';
            notify('连接成功，网络匹配。', true);
        } else feedback.textContent = '未能核对网络。请稍后再试，或使用自己的节点。';
    };
    form(async () => {
        if (custom.value.trim()) await change(custom.value.trim());
    });
}

// A one-off endpoint stays in the current operation. Only the asset page can save a node.
function connectionField(network: string, id = 'nodeUrl', preferred = ''): void {
    const input = node<HTMLInputElement>(id);
    input.value = connections.get(network) || preferred;
    input.closest('label')!.hidden = !!connections.get(network);
}

function scanForm(summary: Summary, scope?: Scope, initial = 0, back: () => void = () => wallet(summary, initial)): void {
    page(`<section class="sheet sync">
        <div class="sheet-top"><button id="back" class="link">返回</button><small id="walletRef"></small></div>
        <h1 tabindex="-1">扫描收款地址</h1>
        <p>选好币种，直接点「开始扫描」查询所选地址的收款。无需连接后台。</p>
        <form id="form" autocomplete="off" spellcheck="false">
            <label>币种与网络<select id="scanAsset"></select></label>
            <div class="fee-fields">
                <label>起始编号<input type="number" id="first" required min="2" max="2147483647"></label>
                <label>结束编号（含）<input type="number" id="last" required min="2" max="2147483647"></label>
            </div>
            <p class="note">默认检查前 20 个收款地址，编号从 2 开始。每次最多检查 1000 个。</p>
            <label id="scanToken">USDT 测试合约地址<input id="contract" maxlength="128"></label>
            <label><span id="nodeType"></span><input id="endpoint" type="url" required maxlength="2048" placeholder="https://node.example.com"></label>
            <p id="requirements" class="note"></p>
            <button class="primary" id="startScan">开始扫描</button>
        </form>
    </section>`, 'open');
    node('back').onclick = back;
    node('walletRef').textContent = (summary.environment === 'mainnet' ? '主网' : '测试网') + ' · ' + summary.id;
    const asset = node<HTMLSelectElement>('scanAsset');
    for (const b of summary.branches) asset.add(new Option(label(b.network, b.asset) + ' · ' + networkNames[b.network], b.fingerprint));
    asset.value = scope?.binding.source_fingerprint ?? summary.branches[Math.max(0, initial)]!.fingerprint;
    asset.disabled = !!scope;
    const limits = scope?.binding.method_id.split('-');
    for (const [i, id] of ['first', 'last'].entries()) {
        const input = node<HTMLInputElement>(id);
        input.value = limits?.[i] ?? (i ? '21' : '2');
        input.readOnly = !!scope;
    }
    const token = node<HTMLInputElement>('contract');
    const configure = () => {
        const b = summary.branches[asset.selectedIndex]!;
        token.required = b.asset === 'USDT' && summary.environment === 'testnet';
        node('scanToken').hidden = !token.required;
        token.readOnly = !!scope;
        token.value = token.required ? scope?.binding.contract_address ?? '' : '';
        node('nodeType').textContent = '本次操作的节点网址（不保存）';
        connectionField(b.network, 'endpoint');
        node('requirements').textContent = b.asset === 'ETH' ? '仅查询普通 ETH 转账。' : '扫描只查询到账情况，不会转账。';
    };
    asset.onchange = configure;
    configure();
    form(async () => {
        node('startScan').textContent = '正在查链…';
        const result = await send({ kind: 'scanLocal', fingerprint: asset.value, first: Number(value('first')),
            last: Number(value('last')), nodeUrl: value('endpoint').trim(), contractAddress: token.value.trim() });
        if (result?.kind === 'addresses') addressPage(summary, result.data, back);
        else if (node('startScan')) node('startScan').textContent = '重新扫描';
    });
}

function openSource(summary: Summary, scope: Scope, back: () => void): HTMLElement {
    const open = textElement('button', scope.origin === 'local' ? '查看扫描结果' : scope.offline ? '查看清单' : '继续同步');
    open.className = 'secondary';
    open.onclick = () => showPage(summary, {
        kind: 'syncPage', id: scope.id, page: 0, refresh: !scope.offline && scope.origin !== 'local',
    }, back);
    return open;
}

async function manualSweep(summary: Summary, selected: number): Promise<void> {
    const branch = summary.branches[selected];
    if (selected !== -1 && !branch) return;
    const result = await send({ kind: 'sources' });
    if (result?.kind !== 'sources') return;
    const scopes = result.sources.filter(scope => !scope.offline && paired(scope) && !readOnlyMainnet(scope) &&
        (!branch || scope.binding.source_fingerprint === branch.fingerprint));
    page(`<section class="sheet sync" id="manualSweep">
        <div class="sheet-top"><button id="back" class="link">返回钱包</button><small id="walletRef"></small></div>
        <h1 tabindex="-1">手动归集</h1>
        <p id="manualHint"></p><div id="sources"></div>
        <button class="secondary" id="localScan">扫描收款地址</button>
    </section>`, 'open');
    node('walletRef').textContent = branch ? label(branch.network, branch.asset) + ' · ' + networkNames[branch.network] :
        summary.environment === 'mainnet' ? '主网' : '测试网';
    node('manualHint').textContent = scopes.length ? '选择收款来源，核对已确认的来款后再归集。' :
        '暂无可用于归集的收款来源。请先扫描收款地址，或在「钱包设置 → 地址与配对」中完成配对并同步。';
    node('back').onclick = () => wallet(summary, selected);
    const back = () => manualSweep(summary, selected);
    node('localScan').onclick = () => scanForm(summary, undefined, selected, back);
    for (const scope of scopes) {
        const card = scopeInfo(scope);
        card.append(textElement('small', scopeTiming(scope)), openSource(summary, scope, back));
        node('sources').append(card);
    }
}

function sources(summary: Summary, scopes: Scope[], results: PairingResult[] = []): void {
    for (const id of mainnetAccess.keys()) if (!scopes.some(s => s.id === id && !s.offline)) mainnetAccess.delete(id);
    page(`<section class="sheet sync">
        <div class="sheet-top"><button id="back" class="link">` + glyph('prev') + `返回钱包</button>
        <small id="walletRef"></small></div>
        <div class="sheet-top"><h1 tabindex="-1">地址与配对</h1>
            <button class="secondary" id="localScan">扫描收款地址</button></div>
        <details id="pairForm" open>
            <summary>添加后台配对</summary>
            <small>在后台「钱包管理」中选择同一钱包的渠道。一次可配对 1 至 5 个币种，配对内容 5 分钟内有效。</small>
            <form id="form" autocomplete="off" spellcheck="false">
                <label>可信站点<input id="origin" required type="url" maxlength="255" placeholder="请核对后台显示的 HTTPS 站点"></label>
                <label>一次性配对内容<textarea class="masked" id="pairData" maxlength="8192" required rows="2"
                    placeholder="粘贴后自动在本机核对。请勿填写助记词、私钥或密码。"></textarea></label>
                <div class="sync-actions"><button class="primary" id="pair">核对在线配对</button>
                    <button class="link" id="manifest" type="button">导入离线清单</button></div>
            </form>
        </details>
        <h2 class="section-label">币种与地址来源</h2>
        <div id="sources" class="pair-groups"></div>
        <p class="note">配对状态以本机记录为准，展开可核对渠道和有效期。离线清单仅供查账。移除本地记录后，仍需在后台撤销设备。</p>
        <div class="sync-actions"><button class="secondary" id="journal">BTC / LTC 记录</button>
            <button class="secondary" id="evmLog">Sepolia 记录</button>
            <button class="secondary" id="tronLog">Shasta 记录</button></div>
    </section>`, 'open');
    node('walletRef').textContent = (summary.environment === 'mainnet' ? '主网' : '测试网') + ' · ' + summary.id;
    node('back').onclick = () => wallet(summary);
    node('journal').onclick = () => sweepHistory(summary);
    const back = () => sync(summary);
    node('localScan').onclick = () => scanForm(summary, undefined, 0, back);
    node('evmLog').textContent = accountNetwork(summary, false) + ' 记录';
    node('evmLog').onclick = () => evmHistory(summary);
    node('tronLog').textContent = accountNetwork(summary, true) + ' 记录';
    node('tronLog').onclick = () => tronHistory(summary);
    const groups = pairingGroups(node('sources'), summary, scopes, paired, results);
    for (const scope of scopes) {
        const card = scopeInfo(scope);
        const migrated = !scope.offline && scope.timestamp === new Date(0).toISOString();
        card.append(textElement('small', scopeTiming(scope)));
        const buttons = document.createElement('div');
        buttons.className = 'sync-actions';
        const forget = textElement('button', '移除本地记录');
        forget.className = 'link';
        forget.onclick = async () => {
            if (!window.confirm('移除此来源的本地地址和余额记录？如已配对，还会移除本地凭证，请另在后台撤销授权。')) return;
            const result = await send({ kind: 'forgetScope', id: scope.id });
            mainnetAccess.delete(scope.id);
            if (result?.kind === 'sources') sources(summary, result.sources);
        };
        if (migrated) {
            const pair = textElement('button', '重新配对');
            pair.className = 'secondary';
            pair.onclick = () => {
                node<HTMLDetailsElement>('pairForm').open = true;
                node('origin').focus();
            };
            buttons.append(pair);
        } else {
            buttons.append(openSource(summary, scope, back));
            if (scope.origin === 'local') {
                const rescan = textElement('button', '重新扫描');
                rescan.className = 'link';
                rescan.onclick = () => scanForm(summary, scope, 0, back);
                buttons.append(rescan);
            } else if (!scope.offline && scope.binding.environment === 'mainnet') {
                const check = textElement('button', '查看本机设备指纹');
                check.className = 'link';
                check.onclick = async () => {
                    const result = await send({ kind: 'deviceFingerprint', id: scope.id });
                    if (result?.kind === 'deviceFingerprint') {
                        check.remove();
                        card.append(textElement('small', '请与后台「授权设备」中的公钥指纹核对'), textElement('code', result.fingerprint));
                    }
                };
                buttons.append(check);
            }
        }
        buttons.append(forget);
        card.append(buttons);
        groups.get(scope.binding.source_fingerprint)!.append(card);
    }
    const data = node<HTMLTextAreaElement>('pairData');
    const site = node<HTMLInputElement>('origin');
    async function preview(offline: boolean) {
        const origin = site.value.trim();
        const action: SyncAction = offline ? { kind: 'manifestPreview', origin } :
            { kind: 'pairPreview', origin, package: data.value.trim() };
        data.value = '';
        const result = await send(action);
        if (result?.kind !== 'scopePreview' && result?.kind !== 'batchPreview') return;
        page(`<section class="sheet" id="reviewPair">
            <div class="sheet-top"><button class="link" id="back">取消并返回</button><span class="tag">本机核对</span></div>
            <h1 tabindex="-1">核对授权范围</h1>
            <p id="scopeText"></p><div id="scopeInfo"></div>
            <button class="primary" id="confirmScope"></button><p role="status" id="pairProgress" class="note"></p>
        </section>`, 'open');
        const { scopes: selected, id } = pairingReview(summary, result, scopes);
        node('back').onclick = back;
        node('scopeText').textContent = result.kind === 'scopePreview' && result.scope.offline
            ? '已在本地核对 ' + result.count + ' 个地址。请核对来源和导出时间 ' + result.scope.timestamp + '。'
            : '请核对站点、币种和公钥指纹。确认后向该站点发送配对码与设备公钥，凭证由系统密钥库保护。同步后会补传匹配订单的已确认归集记录。';
        const confirm = node<HTMLButtonElement>('confirmScope');
        const progress = node('pairProgress');
        confirm.onclick = async () => {
            confirm.disabled = true;
            progress.textContent = offline ? '正在保存清单…' : '正在配对 ' + selected.length + ' 个币种…';
            progress.scrollIntoView({ block: 'nearest' });
            const response = await send({ kind: 'confirmScope', id });
            if (!progress.isConnected) return;
            if (response?.kind !== 'sources' && response?.kind !== 'batchPaired') {
                progress.textContent = offline ? '请返回并重新导入。' : '请核对后台设备状态，返回后重新粘贴有效配对内容。';
                return;
            }
            if (offline) {
                sources(summary, response.sources);
                notify('已保存离线清单。', true);
                return;
            }
            node('back').textContent = '暂停同步并返回';
            const registered = response.kind === 'batchPaired' ? response.pairedIds : [id];
            for (const key of registered) mainnetAccess.delete(key);
            const completed = await syncPaired(selected, response, progress, send);
            if (!completed || !progress.isConnected) return;
            // The server may revoke a device during its first address fetch.
            const latest = completed.some(r => r.warning) ? await send({ kind: 'sources' }) : response;
            if (!progress.isConnected) return;
            if (latest?.kind === 'sources' || latest?.kind === 'batchPaired') {
                for (const result of completed) {
                    if (registered.includes(result.id) && !latest.sources.some(s => s.id === result.id)) {
                        result.message = '授权已失效或范围已变更，请重新核对并配对该渠道。';
                    }
                }
                sources(summary, latest.sources, completed);
            } else progress.textContent = '无法读取本地来源，请返回并检查配对状态。';
        };
    }
    form(() => preview(false));
    data.oninput = event => {
        if ((event as InputEvent).inputType !== 'insertFromPaste') return;
        if (site.value && site.validity.valid) node<HTMLFormElement>('form').requestSubmit();
        else {
            site.focus();
            notify('请独立填写后台的可信 HTTPS 站点，再点「核对在线配对」。');
        }
    };
    node('manifest').onclick = () => preview(true);
}

async function showPage(summary: Summary, action: SyncAction, back: () => void): Promise<void> {
    // Never leave old rows visible after a failed authorization or a switch of scope.
    page(`<section class="sheet"><button class="link" id="back">返回来源列表</button><h1 tabindex="-1">核对来源与地址</h1></section>`, 'open');
    node('back').onclick = back;
    const response = await send(action);
    if (response?.kind === 'addresses') addressPage(summary, response.data, back);
}

function addressPage(summary: Summary, data: AddressPage, back: () => void): void {
    const { scope, page: position } = data;
    const local = scope.origin === 'local';
    const { id, binding: b } = scope;
    page(`<section class="sheet sync">
        <div class="sheet-top"><button id="back" class="link">返回来源列表</button><small id="walletRef"></small></div>
        <h1 tabindex="-1">地址核对</h1><div id="scopeInfo"></div>
        <p id="subtotal"></p>
        <div class="sync-actions"><button id="refresh" class="secondary"></button>
            <small id="coverage"></small></div>
        <details id="history"><summary>查询链上余额</summary>
            <p id="guide"></p><form id="form" autocomplete="off" spellcheck="false">
            <label>本次操作的节点网址（不保存）<input id="endpoint" type="url" required maxlength="2048" placeholder="https://node.example.com"></label>
            <label id="tokenLabel">核对 USDT 测试合约地址<input id="token" maxlength="128"></label>
            <button id="check" class="secondary">检查下一批地址</button></form>
        </details>
        <p id="balanceNote" class="note">这里同时显示后台收款记录和链上余额。余额超过 15 分钟后请重新查询。</p>
        <div id="selection" hidden>
            <div><strong>手动归集</strong><small id="selectionHint">在下方选择本页已确认收款的地址，每批最多 5 个地址、20 个输入。</small></div>
            <button class="secondary" id="prepare" disabled>准备归集</button>
        </div>
        <div id="records"></div>
        <div class="sync-actions"><button class="secondary" id="prev">上一页</button>
            <small id="position"></small><button class="secondary" id="next">下一页</button></div>
    </section>`, 'open');
    node('walletRef').textContent = (summary.environment === 'mainnet' ? '主网' : '测试网') + ' · ' + summary.id;
    node('back').onclick = back;
    const card = scopeInfo(scope);
    card.append(textElement('small', scopeTiming(scope)));
    if (b.contract_address) card.append(textElement('code', '合约 ' + b.contract_address));
    node('scopeInfo').append(card);
    const load = (page: number, refresh = false) => showPage(summary, { kind: 'syncPage', id, page, refresh }, back);
    node('refresh').hidden = scope.offline;
    node('refresh').textContent = data.next ? '继续同步下一批' : '同步最新变更';
    node('refresh').onclick = () => load(position, true);
    node('subtotal').textContent = data.fresh ? '近 15 分钟余额小计　' + amount(data.subtotal, b.asset) +
        '　·　覆盖' + (b.merchant_id === 'channel' ? '本渠道 ' : '本商户 ') + data.fresh + '/' + data.total +
        ' 个本地地址，按各自查询时间汇总' : '暂无近 15 分钟内核实的余额';
    node('coverage').textContent = (data.next ? '同步未完成 · ' : '') + '本地 ' + data.total + ' 个地址，曾核对余额 ' + data.checked + ' 个' +
        (data.oldest ? ' · 最早检查 ' + data.oldest : '');
    if (local) {
        node('refresh').textContent = '重新扫描';
        node('refresh').onclick = () => scanForm(summary, scope, 0, back);
        node('history').hidden = true;
        const available = data.rows.filter(r => r.eligible && !r.reserved);
        const sum = available.flatMap(r => r.item.evidence).reduce((n, e) => n + BigInt(e.units), 0n);
        node('subtotal').textContent = '本页已确认且未签名　' + amount(String(sum), b.asset) + '　·　' + available.length + ' 个地址';
        node('coverage').textContent = '本范围共 ' + data.total + ' 个地址';
        node('balanceNote').textContent = '这里显示上次完整扫描的结果。上一笔归集确认后，新到账的补款可再次归集。后台暂停或撤销配对无法停止本机独立归集。';
    }
    if (!scope.offline && summary.environment === 'mainnet' && !mainnetAccess.has(id)) {
        const settings = textElement('button', '前往主网授权');
        settings.className = 'secondary';
        settings.onclick = () => mainnetSettings(summary);
        card.append(settings);
    }
    node('position').textContent = '第 ' + (position + 1) + ' 页，共 ' + Math.max(1, Math.ceil(data.total / 20)) + ' 页';
    node<HTMLButtonElement>('prev').disabled = position === 0;
    node<HTMLButtonElement>('next').disabled = (position + 1) * 20 >= data.total;
    node('prev').onclick = () => load(position - 1);
    node('next').onclick = () => load(position + 1);
    connectionField(b.network, 'endpoint');
    node('tokenLabel').hidden = !b.contract_address || summary.environment === 'mainnet';
    node('guide').textContent = '钱包会自动核对网络。每次最多向服务商查询 5 个地址和对应交易。';
    form(async () => showPage(summary, { kind: 'checkBalances', id, page: position,
        nodeUrl: value('endpoint').trim(),
        contractAddress: summary.environment === 'mainnet' ? b.contract_address ?? '' : value('token').trim() }, back));
    const mainnet = summary.environment === 'mainnet';
    const authorized = !scope.offline && !data.next && summary.environment === b.environment &&
        (!mainnet || mainnetAccess.has(scope.id)) && paired(scope);
    const enabled = authorized && (mainnet ? ['bitcoin-mainnet', 'litecoin-mainnet'] : ['bitcoin-testnet', 'litecoin-testnet']).includes(b.network);
    const ethereum = authorized && b.network === (mainnet ? 'ethereum-mainnet' : 'ethereum-sepolia');
    const tron = authorized && b.network === (mainnet ? 'tron-mainnet' : 'tron-shasta') && b.asset === 'USDT' && !!b.contract_address;
    const selected = new Set<string>();
    const prepare = node<HTMLButtonElement>('prepare');
    node('selection').hidden = !enabled;
    if (b.merchant_id === 'channel') node('selectionHint').textContent = '同一批仅可选择同一商户、同一次分配的地址，最多 5 个地址、20 个输入。';
    prepare.onclick = () => sweepSetup(summary, data, [...selected], back);
    for (const { item, balance, stale, reserved, eligible, repeat } of data.rows) {
        const row = document.createElement('article');
        if (repeat && !reserved) row.append(textElement('strong', '新增来款 · 本次仅归集尚未转出的金额'));
        if (item.merchant_id) row.append(textElement('strong', merchantLabel(scope, item)));
        const sum = item.evidence.reduce((total, event) => total + BigInt(event.units), 0n);
        const expired = !balance || stale || Date.now() - Date.parse(balance.observedAt) > 900_000;
        const status = local ? (item.status === 'confirmed' ? '链上已确认' : item.status === 'empty' ? '无可用余额'
            : item.status === 'pending' ? '等待链上确认' : '需单独核对交易')
            : item.status === 'sweep_pending' ? '平台线索　等待链上确认，暂不可归集'
            : '平台线索　' + (item.credited ? item.status === 'confirmed' ? '原单已入账，补款待核对' : '已入账' : '未入账') + (item.review ? ' · 待复核' : '')
                + ' · ' + (item.status === 'confirmed' ? '链上已确认' : item.status);
        if (reserved && (ethereum || tron)) {
            const show = textElement('button', '已签名 · 查看 ' + accountNetwork(summary, tron) + ' 记录');
            show.className = 'link';
            show.onclick = () => tron ? tronHistory(summary) : evmHistory(summary);
            row.append(show);
        } else if (reserved) {
            row.append(textElement('strong', '本机已签名占用，请在「归集记录」核对到账状态。确认后可归集新增来款。'));
        } else if (tron && item.evidence.length > 20) {
            row.append(textElement('small', '单次归集最多核对 20 笔转入记录，请人工复核。'));
        } else if ((ethereum || tron) && eligible) {
            const collect = textElement('button', tron ? '归集 USDT-TRC20' : b.asset === 'ETH' ? '归集 ETH' : '归集 USDT-ERC20');
            collect.className = 'secondary';
            collect.onclick = () => tron ? tronSetup(summary, data, item, back) : evmSetup(summary, data, item, back);
            row.append(collect);
        } else if (enabled && eligible) {
            const choice = document.createElement('label');
            const box = document.createElement('input');
            box.type = 'checkbox';
            choice.className = 'agree choose';
            choice.append(box, '选择归集　/' + item.index);
            box.onchange = () => {
                if (box.checked && data.rows.some(r => selected.has(r.item.ref) &&
                    (r.item.merchant_id !== item.merchant_id || r.item.assignment_id !== item.assignment_id))) {
                    box.checked = false;
                    return notify('请按订单商户和渠道分配分批归集。');
                }
                if (box.checked) selected.add(item.ref);
                else selected.delete(item.ref);
                const count = data.rows.reduce((n, r) => n + (selected.has(r.item.ref) ? r.item.evidence.length : 0), 0);
                prepare.disabled = !count || count > 20 || selected.size > 5;
                node('selectionHint').textContent = '已选 ' + selected.size + '/5 个地址，' + count + '/20 个输入';
            };
            row.append(choice);
        }
        row.append(textElement('code', '/' + item.index + '　' + item.address),
            textElement('span', status + (item.evidence.length ? ' · ' + amount(String(sum), b.asset) : '')));
        if (!local) row.append(textElement('span', '链上余额　' + (!balance ? '尚未核实' : amount(balance.units, b.asset)
                + (expired ? ' · 已过期' : BigInt(balance.units) !== sum ? ' · 差异待核对' : ''))));
        if (balance) row.append(textElement('small', '区块 ' + balance.height + ' · ' + balance.observedAt));
        const evidence = document.createElement('details');
        evidence.append(textElement('summary', '核对明细 · ' + item.evidence.length + ' 笔'));
        if (!local) evidence.append(textElement('code', '请求 ' + item.request_ref));
        if (balance) evidence.append(textElement('code', '区块哈希 ' + balance.blockHash));
        for (const event of item.evidence) {
            evidence.append(textElement('code', event.tx_hash + ' · ' + event.position + ' · ' + amount(event.units, b.asset)));
        }
        if (!scope.offline && !local) {
            const update = textElement('button', '刷新单个地址');
            update.className = 'link';
            update.onclick = () => showPage(summary, { kind: 'syncItem', id, page: position, ref: item.ref }, back);
            evidence.append(update);
        }
        row.append(evidence);
        node('records').append(row);
    }
    if (!data.rows.length) node('records').append(textElement('p', '此范围暂无地址。'));
    if (data.warning) notify(data.warning);
}

function accountNetwork(summary: Summary, tron: boolean): string {
    return summary.environment === 'mainnet' ? (tron ? 'TRON 主网' : 'Ethereum 主网') : (tron ? 'Shasta' : 'Sepolia');
}

async function mainnetSettings(summary: Summary): Promise<void> {
    const result = await send({ kind: 'mainnetStatus' });
    if (result?.kind === 'mainnetStatus') renderMainnet(summary, result);
}

function renderMainnet(summary: Summary, status: MainnetStatus): void {
    mainnetAccess.clear();
    for (const { scope, permissions } of status.rows) {
        if (permissions) mainnetAccess.set(scope.id, { ...permissions, expires: scope.timestamp === null ? null : Date.parse(scope.timestamp) });
    }
    page(`<section class="sheet sync mainnet">
        <div class="sheet-top"><button id="back" class="link">返回钱包</button><span class="tag">正式网络</span></div>
        <h1 tabindex="-1">主网授权</h1>
        <p id="mainnetHint" class="risk"></p>
        <p>本机钱包 <code id="walletRef"></code>。独立扫描无需配对。每个保管方使用独立助记词。界面锁定后清除手动权限。</p>
        <h3>本次解锁的交易权限</h3>
        <p>请核对收款索引或后台授权范围。每笔交易均需另行确认。</p>
        <div id="mainnetRows"></div>
    </section>`, 'open');
    node('walletRef').textContent = summary.id;
    node('back').onclick = () => wallet(summary);
    node('mainnetHint').textContent = !status.available ? '本次启动仅供核对。主网签名、广播和补费均关闭。请勿充值。'
        : '主网使用真实资金。请通过独立设备核对地址和合约。';
    if (!status.rows.length) node('mainnetRows').append(textElement('p', '请先扫描本机地址，或配对后台并同步地址。离线清单只能用于核对。'));
    for (const { scope, permissions } of status.rows) {
        const card = scopeInfo(scope);
        const b = scope.binding;
        const id = scope.id;
        card.append(textElement('code', b.source_fingerprint));
        if (b.contract_address) card.append(textElement('code', 'USDT 合约 ' + b.contract_address));
        card.append(textElement('small', scopeTiming(scope)));
        const allowed = !readOnlyMainnet(scope) && status.available && paired(scope);
        const options = document.createElement('div');
        options.className = 'sync-actions';
        const values: MainnetPermissions = { auto: false, fund: false, delegate: false };
        const option = (key: keyof MainnetPermissions, name: string, together: (keyof MainnetPermissions)[] = []) => {
            const label = document.createElement('label');
            label.className = 'agree';
            const input = document.createElement('input');
            input.type = 'checkbox';
            input.checked = !!permissions?.[key] && together.every(k => permissions[k]);
            input.disabled = !allowed || !!permissions;
            input.onchange = () => { for (const k of [key, ...together]) values[k] = input.checked; };
            label.append(input, name);
            options.append(label);
        };
        if (b.asset === 'USDT' && b.network !== 'tron-mainnet') option('fund', '允许补 ETH');
        if (b.network === 'tron-mainnet') {
            option('fund', '允许专户激活地址、委托和收回资源', ['delegate', 'bandwidth']);
            option('stake', '允许手动管理专户质押');
        }
        const button = permissionSwitch(permissions ? '已授权 · 点击关闭' : '授权此来源', !!permissions, '主网交易 ' + b.network + ' ' + b.asset);
        button.disabled = !permissions && !allowed;
        button.onclick = async () => {
            const result = await send(permissions ? { kind: 'mainnetDisable', id } : { kind: 'mainnetAuthorize', id, permissions: values });
            if (result?.kind !== 'mainnetStatus') return;
            renderMainnet(summary, result);
        };
        card.append(options, button);
        node('mainnetRows').append(card);
    }
}

function wallet(summary: Summary, selected?: number): void {
    if (currentEnvironment === summary.environment) desk?.show(selected);
}

function renderUpdate(status: UpdateStatus): void {
    const { phase, reason, version, percent } = status;
    const check = node<HTMLButtonElement>('checkUpdate');
    check.hidden = phase === 'disabled';
    check.disabled = ['checking', 'downloading', 'confirming', 'preparing', 'waiting', 'installing'].includes(phase);
    check.textContent = phase === 'later' ? '查看更新 v' + version : phase === 'checking' ? '正在检查更新…' : '检查更新';
    check.onclick = () => { void updateCommand(phase === 'later' ? 'show' : 'check'); };
    const panel = node('updatePanel');
    panel.hidden = ['disabled', 'idle', 'later', 'checking', 'unpaired', 'current'].includes(phase);
    if (panel.hidden) return;
    const text: Partial<Record<UpdateStatus['phase'], [string, string]>> = {
        downloading: ['正在下载 v' + version + ' · ' + percent + '%', '下载完成后将自动核对发布签名和文件摘要。'],
        ready: ['新版 v' + version + ' 已通过验签', reason === 'busy' ? '请先完成当前操作并保存钱包，再安装更新。' :
            reason === 'pending' ? '仍有待确认交易。此次更新已取消，请查链核清后再安装。' :
            '确认安装后将重启钱包。原设备配对和本机记录保留。'],
        confirming: ['等待安装确认', '请在系统弹窗核对版本和安装包信息。'],
        waiting: ['等待在途交易核清', '已暂停新归集。请核查未确认交易，等待超过 15 分钟将取消本次更新。'],
        preparing: ['正在复核 v' + version + ' 安装包', '暂时停止签名。请保持钱包开启。'],
        installing: ['正在重启钱包', '请等待安装完成。'],
        updated: ['已升级至 v' + version, '原设备和本机记录已保留。请核对归集状态。'],
        incomplete: ['上次更新未完成', '当前运行 v' + version + '。请检查安装目录权限、系统防护和剩余空间。'],
        failed: ['钱包更新未完成', reason === 'changed' ? '发布版本或设备状态有变化，请重新检查更新。' :
            reason === 'install' ? '安装准备或验签失败，当前版本仍在运行。请检查正式安装路径和系统权限。' :
                '请检查网络、设备配对和系统密钥库。未通过验签的文件不会安装。'],
    };
    const content = text[phase];
    if (!content) return;
    node('updateTitle').textContent = content[0];
    node('updateDetail').textContent = content[1];
    const progress = node<HTMLProgressElement>('updateProgress');
    progress.hidden = phase !== 'downloading';
    progress.value = percent ?? 0;
    node('installUpdate').hidden = node('postponeUpdate').hidden = phase !== 'ready';
    node('cancelUpdate').hidden = !['downloading', 'waiting', 'preparing'].includes(phase);
}

async function updateCommand(command: UpdateCommand): Promise<void> {
    try {
        const state = await window.wallet.update(command);
        renderUpdate(state);
        if (command === 'check' && state.phase === 'unpaired') notify('请先在线配对钱包。离线清单无法检查更新。');
        if (command === 'check' && state.phase === 'current') notify('暂无可用更新。', true);
    } catch { notify('无法读取更新状态，请稍后重试。'); }
}

window.wallet.onUpdate(renderUpdate);
node('installUpdate').onclick = () => { void updateCommand('install'); };
node('postponeUpdate').onclick = () => { void updateCommand('later'); };
node('cancelUpdate').onclick = () => { void updateCommand('cancel'); };
window.wallet.onLock(() => reset('会话已锁定，未保存的内容已清除。'));
window.wallet.onGuarded?.(guarded);
lockButton.onclick = lock;
document.addEventListener('pointerdown', event => {
    const menu = node<HTMLDetailsElement>('actionsMenu');
    if (menu && !menu.contains(event.target as Node)) menu.open = false;
});
window.addEventListener('blur', () => hidePhrase?.());
document.addEventListener('copy', event => {
    if (!view.classList.contains('open')) event.preventDefault();
});
document.addEventListener('cut', event => event.preventDefault());
document.addEventListener('dragstart', event => event.preventDefault());
document.addEventListener('drop', event => event.preventDefault());
home();

function sweepSetup(summary: Summary, data: AddressPage, refs: string[], back: () => void): void {
    const { scope } = data;
    const btc = scope.binding.asset === 'BTC';
    const unit = btc ? 'sat' : 'litoshi';
    page(`<section class="sheet sync">
        <div class="sheet-top"><button id="back" class="link">返回地址核对</button><span class="tag">${summary.environment === 'mainnet' ? '主网' : '测试网'} · 1 / 2</span></div>
        <h1 tabindex="-1">设置手动归集</h1><div id="scopeInfo"></div>
        <p id="quantity"></p>
        <form id="form" autocomplete="off" spellcheck="false">
            <label>独立总钱包地址<input id="target" required maxlength="90"></label>
            <label>本次操作的节点网址（不保存）<input id="nodeUrl" type="url" required maxlength="2048" placeholder="https://node.example.com/api"></label>
            <div class="fee-fields">
                <label>最高费率<input id="rate" inputmode="numeric" required maxlength="6" pattern="[1-9][0-9]*"><small id="rateHelp"></small></label>
                <label>矿工费上限<input id="fee" inputmode="numeric" required maxlength="9" pattern="[1-9][0-9]*"><small id="feeHelp"></small></label>
            </div>
            <p class="note">矿工费从本批资金中扣除，最高占 5%。平台仅接收目标地址摘要，节点将收到来源地址和相关交易哈希。请核实节点和总钱包的归属。</p>
            <button class="primary" id="preview">查询手续费并预览</button>
        </form></section>`, 'open');
    node('scopeInfo').append(scopeInfo(scope, data.rows.find(r => r.item.ref === refs[0])?.item));
    connectionField(scope.binding.network);
    node<HTMLInputElement>('target').value = desk?.target(scope) ?? '';
    node('quantity').textContent = '本批选择 ' + refs.length + ' 个地址，全额归集到一个目标，不产生找零。';
    node<HTMLInputElement>('target').placeholder = summary.environment === 'mainnet'
        ? (btc ? 'Bitcoin 主网 · bc1q…' : 'Litecoin 主网 · L…') : (btc ? 'Bitcoin Testnet3 · tb1q…' : 'Litecoin Testnet · m… 或 n…');
    node('rateHelp').textContent = unit + '/vB · 按签名后体积复核';
    node('feeHelp').textContent = unit + ' · 1 枚币等于 100,000,000 ' + unit;
    node('back').onclick = () => addressPage(summary, data, back);
    form(async () => {
        const result = await send({ kind: 'planSweep', id: scope.id, refs, target: value('target'), nodeUrl: value('nodeUrl'),
            maxRate: value('rate'), maxFee: value('fee') });
        if (result?.kind === 'sweepPreview') sweepConfirm(summary, result.plan, undefined, back);
    });
}

function sweepDetails(plan: SweepView): HTMLElement {
    const asset = plan.scope.binding.asset;
    const unit = asset === 'BTC' ? 'sat' : 'litoshi';
    const card = scopeInfo(plan.scope, plan);
    card.append(textElement('small', '总钱包地址'), textElement('code', plan.target));
    const summary = document.createElement('div');
    summary.className = 'sweep-amounts';
    for (const [title, units] of [['输入合计', plan.total], ['矿工费', plan.fee], ['目标实收', plan.output]] as const) {
        const cell = document.createElement('div');
        cell.append(textElement('small', title), textElement('strong', amount(units, asset)));
        summary.append(cell);
    }
    const inputs = document.createElement('details');
    inputs.append(textElement('summary', '查看 ' + plan.inputs.length + ' 个输入'));
    for (const input of plan.inputs) {
        inputs.append(textElement('code', '/' + input.index + '　' + input.address + '　' + amount(input.units, asset)),
            textElement('code', input.txid + ':' + input.vout));
    }
    card.append(summary, textElement('small', ('txid' in plan ? '实际体积 ' : '预计体积上限 ') + plan.vsize +
        ' vB · 估算费率 ' + plan.rate + ' ' + unit + '/vB · 最高 ' + plan.maxRate + ' ' + unit + '/vB · 费用上限 ' +
        plan.maxFee + ' ' + unit), inputs);
    return card;
}

function sweepConfirm(summary: Summary, plan: SweepPreview | SweepRecord, endpoint?: string, back?: () => void): void {
    const retry = 'txid' in plan;
    page(`<section class="sheet sync">
        <div class="sheet-top"><button id="back" class="link">取消并返回</button><span class="tag">${summary.environment === 'mainnet' ? '主网' : '测试网'} · 2 / 2</span></div>
        <h1 tabindex="-1" id="actionTitle"></h1><div id="preview"></div>
        <p id="caution"></p>
        <form id="form" autocomplete="off" spellcheck="false">
            <label>再次输入完整总钱包地址<input id="target" required maxlength="90"></label>
            <label>备份密码<input type="password" id="backupKey" required maxlength="512"></label>
            <label id="phraseLabel">BIP39 附加口令<input type="password" id="extraKey" maxlength="512"></label>
            <button class="primary" id="confirm"></button>
        </form><p class="note">请在独立设备核对完整目标地址。归集交易不可撤销，不改变 SSCPay 商户余额或提现记录。</p>
    </section>`, 'open');
    node('actionTitle').textContent = retry ? '核对原交易' : '确认归集计划';
    node('preview').append(sweepDetails(plan));
    if (retry) node('preview').append(textElement('code', '原交易 ID　' + plan.txid));
    node('caution').textContent = retry ? '只重播同一笔签名交易。若节点发现已花费或状态冲突，将停止重播。' :
        (plan.previous && plan.previous !== plan.target ? '本次目标与上次不同，原地址为 ' + plan.previous + '。' : '') +
        '节点 ' + plan.nodeUrl + ' · 预览有效至 ' + new Date(plan.expires).toLocaleTimeString();
    node('phraseLabel').hidden = !summary.usesPassphrase;
    node<HTMLInputElement>('extraKey').required = summary.usesPassphrase;
    node('confirm').textContent = retry ? '复查并重播原交易' : '复查并确认签名';
    node('back').onclick = async () => {
        const generation = epoch;
        await send({ kind: 'cancelSweep' });
        if (generation === epoch) await (back ? back() : sweepHistory(summary));
    };
    form(async () => {
        const credentials = { target: value('target'), password: value('backupKey'), passphrase: value('extraKey') };
        for (const key of ['backupKey','extraKey']) node<HTMLInputElement>(key).value = '';
        if (credentials.target !== plan.target) return notify('两次填写的目标不一致，请核对完整地址。');
        node<HTMLButtonElement>('confirm').disabled = true;
        const generation = epoch;
        const response = await send(retry
            ? { kind: 'retrySweep', id: plan.id, nodeUrl: endpoint!, ...credentials }
            : { kind: 'confirmSweep', id: plan.id, ...credentials });
        if (response?.kind === 'sweepRecords') renderHistory(summary, response);
        else if (generation === epoch) node('caution').textContent = '本次确认已结束，请返回重新核对计划或查看归集记录。';
    });
}

async function sweepHistory(summary: Summary): Promise<void> {
    const response = await send({ kind: 'sweepHistory' });
    if (response?.kind === 'sweepRecords') renderHistory(summary, response);
}

function renderHistory(summary: Summary, result: Extract<Result, { kind: 'sweepRecords' }>, previous = new Map<string, string>()): void {
    page(`<section class="sheet sync">
        <div class="sheet-top"><button id="back" class="link">返回钱包</button><small>仅本机记录</small></div>
        <h1 tabindex="-1">归集记录</h1>
        <p>按原交易 ID 核对到账。${summary.environment === 'mainnet' ? '主网 BTC 至少 6 个确认，LTC 至少 12 个确认。' : '测试网至少 3 个确认。'}结果未知时保留输入占用。冲突或重组请人工复核。</p>
        <div id="historyNetworks"></div>
        <div id="records"></div></section>`, 'open');
    node('back').onclick = () => wallet(summary);
    const fields = new Map<string, string>();
    for (const network of new Set(result.records.map(record => record.scope.binding.network))) {
        const field = textElement('label', networkNames[network] + ' · 本次操作的节点网址（不保存）');
        const input = document.createElement('input');
        input.id = fields.size === 0 ? 'nodeUrl' : 'ltcNodeUrl';
        input.type = 'url';
        input.maxLength = 2048;
        input.autocomplete = 'off';
        input.placeholder = 'https://';
        field.append(input);
        node('historyNetworks').append(field);
        fields.set(network, input.id);
        connectionField(network, input.id, previous.get(network));
    }
    const labels = { unknown: '结果未知', pending: '等待确认', confirmed: '已确认', conflict: '冲突 · 待复核' };
    for (const record of result.records) {
        const row = document.createElement('article');
        row.append(textElement('strong', labels[record.state] + '　·　' + (record.confirmations ?? 0) + ' 个确认'),
            textElement('small', '创建 ' + record.created + '　更新 ' + record.updated),
            textElement('code', '交易 ID　' + record.txid), sweepDetails(record));
        if (record.blockHash) row.append(textElement('code', '区块 ' + record.height + ' · ' + record.blockHash));
        const endpoint = fields.get(record.scope.binding.network)!;
        const check = textElement('button', '重新查链');
        check.className = 'secondary';
        check.onclick = async () => {
            const nodeUrl = value(endpoint).trim();
            if (!nodeUrl) return notify('请先选择当前币种的节点。');
            const update = await send({ kind: 'checkSweep', id: record.id, nodeUrl });
            if (update?.kind === 'sweepRecords') {
                for (const [network, id] of fields) previous.set(network, value(id).trim());
                renderHistory(summary, update, previous);
            }
        };
        row.append(check);
        if (record.state === 'unknown' && mayContinue(record.scope)) {
            const retry = textElement('button', '核对并重播原交易');
            retry.className = 'link';
            retry.onclick = () => {
                if (!value(endpoint).trim()) return notify('请先选择当前币种的节点。');
                sweepConfirm(summary, record, value(endpoint).trim());
            };
            row.append(retry);
        }
        node('records').append(row);
    }
    if (result.warning) node('records').prepend(textElement('p', result.warning));
    else if (!result.records.length) node('records').append(textElement('p', '当前钱包还没有手动归集记录。'));
}
const evmSteps = { eth: '归集 ETH', fund: '为代币地址补 ETH', token: '转出 USDT-ERC20', refund: '回收剩余 ETH' };

function ethInput(text: string, cap: bigint): string | undefined {
    if (!/^0(?:\.\d{1,18})?$/.test(text)) return;
    const digits = BigInt((text.split('.')[1] ?? '').padEnd(18, '0'));
    if (digits <= cap) return digits.toString();
}

const sponsorNotice = '专户直接支付手续费，订单地址不收 ETH。转账指令有效 15 分钟。归集最终确认后自动撤销 EIP-7702 委托，同组满 10 个地址或首笔等待 10 分钟即发起。转账失败也会检查残留委托。每单预留 46,000 Gas，已计入全程预算。锁定钱包界面后继续撤销。系统锁屏、休眠或退出后，下次打开原备份时恢复。';

function sponsorFields(scope: Scope): string {
    if (scope.binding.environment !== 'testnet' || scope.binding.network !== 'ethereum-sepolia' || scope.binding.asset !== 'USDT') return '';
    return `<label class="agree"><input type="checkbox" id="directGas" checked>用专户直接支付手续费</label>
        <div id="sponsorFields">
            <label>受限归集合约地址<input id="sponsorDelegate" required minlength="42" maxlength="42" placeholder="粘贴完整的 0x 地址，保留大小写">
            <small>仅接受已部署且代码与钱包内置版本一致的合约。请与 USDT 合约地址区分。</small></label>
            <p class="note risk-note">${sponsorNotice}</p>
        </div>`;
}

function setupSponsor(changed: (enabled: boolean) => void): () => boolean {
    const toggle = document.querySelector<HTMLInputElement>('#directGas');
    if (!toggle) {
        changed(false);
        return () => false;
    }
    const input = node<HTMLInputElement>('sponsorDelegate');
    const update = () => {
        node('sponsorFields').hidden = input.disabled = !toggle.checked;
        changed(toggle.checked);
    };
    toggle.onchange = update;
    update();
    return () => toggle.checked;
}

async function evmSetup(summary: Summary, data: AddressPage, item: AddressPage['rows'][number]['item'], back: () => void): Promise<void> {
    const fee = await send({ kind: 'evmFeeAddress' });
    if (fee?.kind !== 'evmFeeAddress') return;
    const { scope } = data;
    const token = scope.binding.asset === 'USDT';
    page(`<section class="sheet sync">
        <div class="sheet-top"><button id="back" class="link">返回地址核对</button><span class="tag">${accountNetwork(summary, false)}</span></div>
        <h1 id="evmTitle" tabindex="-1"></h1><div id="scopeInfo"></div>
        <form id="form" autocomplete="off" spellcheck="false">
            <label>独立总钱包地址<input id="target" required minlength="42" maxlength="42" placeholder="粘贴完整的 0x 地址，保留大小写"></label>
            <label>本次操作的节点网址（不保存）<input id="nodeUrl" type="url" required maxlength="2048" placeholder="https://node.example.com"></label>
            ${sponsorFields(scope)}
            <div class="fee-fields">
              <label>全程手续费上限（ETH）<input id="gasBudget" required inputmode="decimal" maxlength="20" placeholder="最多 0.1"></label>
              <label id="fundField">累计补费上限（ETH）<input id="fundBudget" required inputmode="decimal" maxlength="20" value="0">
                  <small>最多 0.05，填 0 禁止补费</small></label>
            </div>
            <label class="agree" id="topUpField"><input id="allowTopUp" type="checkbox">首次补费确认满 60 分钟后，允许在累计限额内再补一次差额</label>
            <p class="note" id="gasHelp"></p>
            <p class="note">查询会向服务商发送相关地址和交易编号。</p>
            <button class="primary" id="preview">预览转账和手续费</button>
        </form></section>`, 'open');
    connectionField(scope.binding.network);
    node<HTMLInputElement>('target').value = desk?.target(scope) ?? '';
    node('evmTitle').textContent = token ? '归集 USDT-ERC20' : '归集 ETH';
    const canFund = token && (summary.environment === 'testnet' || !!mainnetAccess.get(scope.id)?.fund);
    const info = scopeInfo(scope, item);
    info.append(textElement('small', '订单收款地址　/' + item.index), textElement('code', item.address));
    if (token) info.append(textElement('small', '本钱包专用 ETH 手续费账户'), textElement('code', fee.address),
        textElement('small', '登记代币合约'), textElement('code', scope.binding.contract_address!));
    node('scopeInfo').append(info);
    const direct = setupSponsor(enabled => {
        node('fundField').hidden = !token || enabled;
        node('topUpField').hidden = node<HTMLInputElement>('fundBudget').disabled = !canFund || enabled;
        node('gasHelp').hidden = enabled;
    });
    node('gasHelp').textContent = token
        ? '补费确认后重新模拟，在原费率上限和可用余额内转出。费用过高时等待回落。补费、转出及余款回收共用全程预算，每笔分别确认。'
        : '手续费从收到的 ETH 中扣除，最多占本次收款的 5%。';
    node('back').onclick = () => addressPage(summary, data, back);
    form(async () => {
        const maxCost = ethInput(value('gasBudget'), 100000000000000000n);
        const maxFunding = canFund && !direct() ? ethInput(value('fundBudget'), 50000000000000000n) : '0';
        if (!maxCost || maxCost === '0' || !maxFunding) return notify('请按 ETH 输入有效额度，最多 18 位小数。');
        const extra = canFund && !direct() && node<HTMLInputElement>('allowTopUp').checked;
        if (extra && maxFunding === '0') return notify('允许二次补差时需设置累计补费上限。');
        const result = await send({ kind: 'evmPlan', id: scope.id, ref: item.ref, target: value('target'),
            nodeUrl: value('nodeUrl'), maxCost, maxFunding, ...(direct() ? { sponsorDelegate: value('sponsorDelegate') } : {}),
            ...(extra ? { allowTopUp: true } : {}) });
        if (result?.kind === 'evmPreview') accountConfirm(summary, result.plan);
    });
}

function sweepTotals(cells: [string, string][]): HTMLElement {
    const totals = document.createElement('div');
    totals.className = 'sweep-amounts';
    for (const [label, value] of cells) {
        const cell = document.createElement('div');
        cell.append(textElement('small', label), textElement('strong', value));
        totals.append(cell);
    }
    return totals;
}

function evmDetails(plan: EvmView): HTMLElement {
    const card = scopeInfo(plan.scope, plan);
    const receiver = plan.step === 'fund' ? plan.source : plan.step === 'refund' ? plan.feeAddress : plan.target;
    const maximum = String(BigInt(plan.maxFeePerGas) * BigInt(plan.gasLimit));
    if (plan.sponsor) {
        card.append(textElement('strong', sponsorNotice), textElement('small', '订单地址'), textElement('code', plan.source),
            textElement('small', '受限归集合约'), textElement('code', plan.sponsor.delegate),
            textElement('small', '转账指令截止 ' + localTime(plan.sponsor.deadline * 1000)),
            textElement('small', '手续费专户余额 ' + amount(plan.feeWei, 'ETH')));
        if (plan.revokeReserve) card.append(textElement('small', '撤销预留 ' + amount(plan.revokeReserve, 'ETH')));
    }
    card.append(textElement('small', (plan.sponsor ? '手续费专户' : '本笔发送地址') + '　·　交易序号 ' + plan.nonce), textElement('code', plan.from),
        textElement('small', '本笔接收地址'), textElement('code', receiver));
    if (receiver !== plan.target) card.append(textElement('small', '原定总钱包'), textElement('code', plan.target));
    if (plan.contract) card.append(textElement('small', '登记代币合约'), textElement('code', plan.contract));
    const totals = sweepTotals([
        ['本笔转出', amount(plan.units, plan.step === 'token' ? 'USDT' : 'ETH')],
        ['本笔手续费上限', amount(maximum, 'ETH')], ['全程手续费上限', amount(plan.maxCost, 'ETH')],
    ]);
    const pricing = document.createElement('details');
    pricing.append(textElement('summary', '查看手续费计算方式'), textElement('small', 'Gas 限额 ' + plan.gasLimit +
        '　·　最高单价 ' + plan.maxFeePerGas + ' wei　·　优先费 ' + plan.maxPriorityFeePerGas + ' wei'));
    card.append(totals, textElement('small', '此前已付手续费 ' + amount(plan.spent, 'ETH') + '　·　收款地址 ETH 余额 ' +
        amount(plan.sourceWei, 'ETH')), pricing);
    if (plan.scope.binding.asset === 'USDT' && !plan.sponsor) {
        card.append(textElement('small', '本轮代币金额 ' + amount(plan.tokenUnits, 'USDT') + '　·　已补 ' + amount(plan.funded, 'ETH')
            + '　·　补费上限 ' + amount(plan.maxFunding, 'ETH')));
        if (plan.step === 'fund') card.append(textElement('small', '手续费账户余额 ' + amount(plan.feeWei, 'ETH')));
        if (plan.allowTopUp) card.append(textElement('strong', plan.step === 'fund' && plan.funded !== '0'
            ? '最后一次补差，补后累计 ' + amount(String(BigInt(plan.funded) + BigInt(plan.units)), 'ETH')
            : '首次补费确认满 60 分钟后允许在原累计上限内再补一次。'));
    }
    return card;
}

function accountConfirm(summary: Summary, plan: EvmPreview | TronPreview): void {
    const tron = 'heightRef' in plan;
    page(`<section class="sheet sync">
        <div class="sheet-top"><button id="back" class="link">取消并查看记录</button><span id="networkTag" class="tag"></span></div>
        <h1 tabindex="-1" id="confirmationTitle"></h1><div id="preview"></div><p id="caution"></p>
        <form id="form" autocomplete="off" spellcheck="false">
            <label>再次输入完整总钱包地址<input id="target" required maxlength="42"></label>
            <label>备份密码<input type="password" id="backupKey" required maxlength="512"></label>
            <label id="phraseLabel">BIP39 附加口令<input type="password" id="extraKey" maxlength="512"></label>
            <button class="primary" id="confirm"></button>
        </form></section>`, 'open');
    node('networkTag').textContent = accountNetwork(summary, tron);
    node('confirmationTitle').textContent = (plan.replay ? '重播原交易 · ' : '确认 · ') +
        (tron ? tronSteps[plan.step] : plan.sponsor ? '专户代付转出 USDT' : evmSteps[plan.step]);
    node('preview').append(tron ? tronDetails(plan) : evmDetails(plan));
    if (plan.replay) node('preview').append(textElement('code', '原交易 ' + plan.replay));
    if (tron && plan.replaces) node('preview').append(textElement('code', '已过期交易 ' + plan.replaces));
    node('caution').textContent = '节点 ' + plan.nodeUrl + '　·　有效至 ' + new Date(plan.expires).toLocaleTimeString() +
        (tron ? '。' + tronCaution(plan) : plan.step === 'fund' ? '。本笔只补 ETH，最终确认后从记录继续转出代币。'
            : '。请独立核对完整地址，交易广播后无法撤回。');
    node('phraseLabel').hidden = !summary.usesPassphrase;
    node<HTMLInputElement>('extraKey').required = summary.usesPassphrase;
    node('confirm').textContent = plan.replay ? '核对并重播原交易' : '复查并确认签名';
    node('back').onclick = async () => {
        const generation = epoch;
        await send({ kind: tron ? 'tronCancel' : 'evmCancel' });
        if (generation === epoch) await (tron ? tronHistory(summary, plan.nodeUrl) : evmHistory(summary, plan.nodeUrl));
    };
    form(async () => {
        const generation = epoch;
        const password = value('backupKey');
        const passphrase = value('extraKey');
        node<HTMLInputElement>('backupKey').value = '';
        node<HTMLInputElement>('extraKey').value = '';
        if (value('target') !== plan.target) return notify('两次填写的总钱包地址不一致。');
        node<HTMLButtonElement>('confirm').disabled = true;
        const result = await send({ kind: tron ? 'tronConfirm' : 'evmConfirm', id: plan.id, target: plan.target, password, passphrase });
        if (tron && result?.kind === 'tronRecords') renderTron(summary, result, plan.nodeUrl);
        else if (!tron && result?.kind === 'evmRecords') renderEvm(summary, result, plan.nodeUrl);
        else if (generation === epoch) node('caution').textContent = '预览已结束，请返回查看记录或重新核对。';
    });
}

async function evmHistory(summary: Summary, nodeUrl = ''): Promise<void> {
    const result = await send({ kind: 'evmHistory' });
    if (result?.kind === 'evmRecords') renderEvm(summary, result, nodeUrl);
}

function renderEvm(summary: Summary, data: Extract<Result, {kind:'evmRecords'}>, nodeUrl: string): void {
    page(`<section class="sheet sync">
        <div class="sheet-top"><button id="back" class="link">返回钱包</button><span class="tag">${accountNetwork(summary, false)}</span></div>
        <h1 tabindex="-1">${accountNetwork(summary, false)} 归集记录</h1>
        <p class="note">请先查链。确认后可继续下一步，交易失败仍可能收取手续费。冲突请保留记录并人工复核。</p>
        <label>本次操作的节点网址（不保存）<input type="url" id="nodeUrl" maxlength="2048" autocomplete="off"></label>
        <div id="records"></div></section>`, 'open');
    node('back').onclick = () => wallet(summary);
    connectionField(summary.environment === 'mainnet' ? 'ethereum-mainnet' : 'ethereum-sepolia', 'nodeUrl', nodeUrl);
    const labels = { unknown: '结果未知', pending: '等待最终确认', confirmed: '已确认', failed: '执行失败', conflict: '冲突 · 待复核' };
    const cleanupLabels = { watching: '等待归集最终确认', waiting: '等待批量撤销', pending: '撤销中，等待链上核实',
        cleared: '已撤销，后续到账可重新委托', conflict: '撤销状态异常，请复核' };
    if (data.records.some(record => record.revocation)) {
        const refresh = textElement('button', '刷新委托状态');
        refresh.className = 'secondary';
        refresh.onclick = () => evmHistory(summary, value('nodeUrl'));
        node('records').before(refresh);
    }
    for (const record of data.records) {
        const row = document.createElement('article');
        row.append(textElement('strong', (record.sponsor ? '专户代付转出 USDT' : evmSteps[record.step]) + '　·　' + labels[record.state]),
            textElement('small', record.created + '　·　' + (record.confirmations ?? 0) + ' 个确认' +
                (record.fee ? '　·　实际手续费 ' + amount(record.fee, 'ETH') : '')), textElement('code', record.txid));
        if (record.blockHash) row.append(textElement('code', '区块 ' + record.height + '　' + record.blockHash));
        const cleanup = record.revocation;
        if (cleanup) {
            row.append(textElement('strong', 'EIP-7702 委托 · ' + cleanupLabels[cleanup.state]));
            if (cleanup.state === 'waiting' && cleanup.readyAt) {
                row.append(textElement('small', '自 ' + localTime(cleanup.readyAt) + ' 起等待，同组满 10 个或首笔等待 10 分钟自动发起。'));
            }
            if (cleanup.txid) row.append(textElement('code', '撤销交易 ' + cleanup.txid));
            if (cleanup.fee) row.append(textElement('small', '整批撤销费用 ' + amount(cleanup.fee, 'ETH')));
        }
        const details = document.createElement('details');
        details.append(textElement('summary', '查看地址和手续费'), evmDetails(record));
        row.append(textElement('span', merchantLabel(record.scope, record) + (record.scope.origin === 'local' ? '　·　索引 ' : '　·　渠道 #') +
            record.scope.binding.method_id + '　·　' + amount(record.units, record.step === 'token' ? 'USDT' : 'ETH')), details);
        const controls = document.createElement('div');
        controls.className = 'sync-actions';
        const button = (kind: 'evmCheck' | 'evmNext' | 'evmRetry', label: string) => {
            if (kind !== 'evmCheck' && !mayContinue(record.scope)) return;
            const action = textElement('button', label);
            action.className = 'secondary';
            action.onclick = async () => {
                const url = value('nodeUrl');
                if (!url) return notify('请先选择以太坊节点。');
                const result = await send({ kind, id: record.id, nodeUrl: url });
                if (result?.kind === 'evmPreview') accountConfirm(summary, result.plan);
                if (result?.kind === 'evmRecords') renderEvm(summary, result, url);
            };
            controls.append(action);
        };
        button('evmCheck', '重新查链');
        if (record.state === 'unknown') {
            if (record.sponsor && record.sponsor.deadline * 1000 <= Date.now()) {
                row.append(textElement('strong', '转账指令已过期。请按原哈希查链，禁止重播。'));
            } else button('evmRetry', '核对并重播原交易');
        }
        if (record.next) button('evmNext', record.next === 'token' ? '继续转出代币' : '核对可回收余费');
        row.append(controls);
        node('records').append(row);
    }
    if (data.warning) node('records').prepend(textElement('p', data.warning));
    else if (!data.records.length) node('records').append(textElement('p', '当前钱包还没有 ' + accountNetwork(summary, false) + ' 归集记录。'));
}

const tronSteps = {
    create: '专户激活收款地址', delegateBandwidth: '委托带宽', reclaimBandwidth: '收回带宽委托',
    activate: '激活收款地址', fund: '补充 TRX', delegate: '委托能量', token: '转出 USDT-TRC20',
    reclaim: '收回能量委托', refund: '回收剩余 TRX',
};

function trxInput(text: string, cap: bigint, whole = false): string | undefined {
    if (!/^(0|[1-9]\d{0,4})(\.\d{1,6})?$/.test(text) || (whole && text.includes('.'))) return;
    const [integer, fraction = ''] = text.split('.');
    const sun = BigInt(integer! + fraction.padEnd(6, '0'));
    if (sun <= cap * 1000000n) return sun.toString();
}

function stakeLabel(action: Pick<StakePreview, 'step' | 'resource'>): string {
    if (action.step === 'withdraw') return '提取全部到期款';
    return (action.step === 'stake' ? '质押' : '解除质押') + ' · ' + (action.resource === 'energy' ? '能量' : '带宽');
}

function resourcePolicy(scope: Scope) {
    const grant = mainnetAccess.get(scope.id);
    const test = scope.binding.environment === 'testnet';
    return { allowCreate: test || !!grant?.fund, waitForResources: true, maxFunding: '0',
        maxDelegate: test || grant?.delegate ? tronMaxDelegate : '0',
        maxBandwidth: test || grant?.bandwidth ? tronMaxDelegate : '0' };
}

async function openTron(summary: Summary, id?: string, url?: string, snapshot?: StakeResources): Promise<void> {
    const result = await send({ kind: 'sources' });
    if (result?.kind !== 'sources') return;
    const scopes = result.sources.filter(s => !s.offline && s.binding.network.startsWith('tron-') &&
        s.binding.asset === 'USDT' && s.timestamp !== new Date(0).toISOString());
    const scope = id ? scopes.find(s => s.id === id) : scopes[0];
    if (!scope) return notify('请先扫描 TRC20 收款地址，或在「钱包设置 → 地址与配对」中完成配对。');
    resourceAccount(summary, scope, scopes, connections.get(scope.binding.network) ?? url ?? '', snapshot);
}

function resourceAccount(summary: Summary, scope: Scope, scopes: Scope[], url: string, data?: StakeResources): void {
    page(`<section class="sheet sync" id="tronDashboard">
        <div class="sheet-top"><button class="link" id="back">返回钱包</button><span class="tag">${accountNetwork(summary, true)}</span></div>
        <div class="sheet-top"><h1 tabindex="-1">质押与资源管理</h1><button class="secondary" id="reloadTron">刷新</button></div>
        <div id="tronScope"></div>
        <div class="resource-summary" role="status">
            <div><small>专户可用余额</small><strong id="trxBalance">—</strong></div>
            <div><small>预计还能归集</small><strong id="trxCapacity">—</strong></div>
        </div>
        <p class="note" id="trxEstimate"></p>
        <div class="sync-actions"><button id="tronAccess" class="link" hidden>主网授权</button>
            <button class="link" id="tronOrders">查看收款地址</button><button class="link" id="tronRecords">归集记录</button></div>
        <details id="connection"><summary>核对来源与查询专户</summary>
        <div id="scopeInfo"></div>
        <form id="form" autocomplete="off" spellcheck="false">
            <label>本次操作的节点网址（不保存）<input id="nodeUrl" required type="url" maxlength="2048" placeholder="https://node.example.com"></label>
            <p class="note">查询会向节点发送专户地址和最近的交易 ID。专户由同一保管方的 TRC20 来源共用。</p>
            <button class="secondary" id="refreshResources">查询专户余额</button>
        </form></details>
        <div id="resourceStatus" role="status"></div>
        <details id="resourceAdmin" hidden><summary>质押管理与资源明细</summary>
        <div id="resourceDetail"></div>
        <form id="stakeForm" autocomplete="off" hidden>
            <div class="fee-fields">
                <label>专户操作<select id="operation"><option value="stake">质押</option><option value="unstake">解除质押</option><option value="withdraw">提取全部到期款</option></select></label>
                <label id="resourceField">资源<select id="resource"><option value="energy">能量</option><option value="bandwidth">带宽</option></select></label>
                <label id="stakeField">数量（整数 TRX）<input id="stakeUnits" required inputmode="numeric" maxlength="15"></label>
                <label>交易费用上限（TRX）<input id="stakeCost" required inputmode="decimal" maxlength="15" placeholder="最多 200"></label>
            </div>
            <p class="note" id="stakeNote"></p>
            <button class="primary" id="stakePreview">核对专户操作</button>
        </form></details>
    </section>`, 'open');
    const root = node('tronDashboard');
    const name = (s: Scope) => (s.origin === 'local' ? '收款索引 ' : '渠道 #') + s.binding.method_id + ' · ' +
        merchantLabel(s) + (s.origin === 'local' ? '' : ' · ' + s.origin);
    if (scopes.length === 1) node('tronScope').textContent = name(scope);
    else {
        const select = document.createElement('select');
        select.setAttribute('aria-label', '归集来源');
        for (const source of scopes) select.add(new Option(name(source), source.id));
        select.value = scope.id;
        select.onchange = () => openTron(summary, select.value);
        node('tronScope').append(select);
    }
    node('back').onclick = () => wallet(summary);
    node('tronOrders').onclick = () => showPage(summary, { kind: 'syncPage', id: scope.id, page: 0, refresh: scope.origin !== 'local' },
        () => openTron(summary, scope.id, url));
    node('tronRecords').onclick = () => tronHistory(summary, url);
    node('tronAccess').hidden = summary.environment !== 'mainnet';
    node('tronAccess').onclick = () => mainnetSettings(summary);
    node('scopeInfo').append(scopeInfo(scope));
    const endpoint = node<HTMLInputElement>('nodeUrl');
    connectionField(scope.binding.network, 'nodeUrl', url);
    const connection = node<HTMLDetailsElement>('connection');
    connection.open = !url;
    const admin = node<HTMLDetailsElement>('resourceAdmin');
    const status = node('resourceStatus');
    const editor = node<HTMLFormElement>('stakeForm');
    const estimate = node('trxEstimate');
    endpoint.oninput = () => {
        admin.hidden = editor.hidden = true;
        node('trxCapacity').textContent = node('trxBalance').textContent = '—';
        estimate.textContent = '请刷新专户余额。';
        status.replaceChildren();
    };
    const query = async () => {
        if (!endpoint.reportValidity()) return;
        const nodeUrl = endpoint.value.trim();
        estimate.textContent = '正在核实链上余额和可用资源…';
        const result = await send({ kind: 'tronResources', id: scope.id, nodeUrl });
        if (!root.isConnected) return;
        if (result?.kind === 'tronResources') {
            resourceAccount(summary, scope, scopes, nodeUrl, result.resources);
        } else {
            node('trxCapacity').textContent = node('trxBalance').textContent = '—';
            estimate.textContent = '未获取到最新余额和可用笔数，请稍后刷新。';
            connection.open = true;
            admin.hidden = true;
        }
    };
    form(query);
    node('reloadTron').onclick = () => url && !connection.open ? openTron(summary, scope.id, url) : query();
    if (url && (data?.latest?.state === 'pending' || data?.latest?.state === 'unknown')) {
        const poll = async () => {
            if (!root.isConnected) return;
            if (!busy && !document.hidden && !connection.open && !admin.open && endpoint.value === url) await query();
            if (root.isConnected) statusTimer = setTimeout(poll, 60000);
        };
        statusTimer = setTimeout(poll, 60000);
    }
    if (url && !data) void query();
    if (!data) return;
    const trx = (value: string) => amount(value, 'TRX');
    const { latest, capacity } = data;
    node('trxBalance').textContent = trx(data.sun);
    node('trxCapacity').textContent = capacity?.count == null ? '暂不可估' : capacity.count + ' 笔';
    estimate.textContent = capacity ? capacity.reason : '暂时无法估算，请刷新链上状态。';
    status.append(textElement('small', 'TRX 专户地址'), textElement('code', data.feeAddress));
    if (latest) {
        const states = { pending: '等待固化', unknown: '结果未知', conflict: '冲突，需人工核对', expired: '已过期',
            confirmed: '已确认', failed: '执行失败' };
        status.append(textElement('p', stakeLabel(latest) + ' · ' + trx(latest.units) + ' · ' + states[latest.state]),
            textElement('code', latest.txid));
        if (['pending', 'unknown', 'conflict'].includes(latest.state)) {
            node('trxCapacity').textContent = '待确认';
            estimate.textContent = '专户交易待核实，暂不估算。';
            status.append(textElement('p', '请稍后重新查链。交易核实前不重复提交，余额可能尚未更新。'));
            return;
        }
    }
    if (!data.active) {
        status.append(textElement('p', '专户尚未激活，请先独立核实专户地址和网络。'));
        return;
    }
    admin.hidden = false;
    const detail = node('resourceDetail');
    if (capacity) detail.append(textElement('p', '按每个新地址 ' + capacity.energyPerOrder.toLocaleString('zh-CN') +
        ' 能量估算，含激活、委托及收回预留。多来源共用专户，未计入在途交易与资源恢复，执行前逐笔复核。'));
    detail.append(sweepTotals([['可用余额', trx(data.sun)], ['可用能量', String(data.energy)],
        ['质押或委托带宽 / 免费带宽', data.bandwidth + ' / ' + data.freeBandwidth]]));
    const table = document.createElement('dl');
    table.className = 'tron-resources';
    for (const [name, units] of [['能量未委托质押', data.energyStaked], ['带宽未委托质押', data.bandwidthStaked],
        ['可委托能量对应质押额', data.energyAvailable], ['可委托带宽对应质押额', data.bandwidthAvailable],
        ['解质押等待中', data.withdrawing], ['已到期可提取', data.withdrawable]] as const) {
        const row = document.createElement('div');
        row.append(textElement('dt', name), textElement('dd', trx(units)));
        table.append(row);
    }
    detail.append(table);
    if (!mayContinue(scope) || (summary.environment === 'mainnet' && !mainnetAccess.get(scope.id)?.stake)) {
        detail.append(textElement('p', '仅供查看。请先在主网授权中允许手动管理专户质押。'));
        return;
    }
    const operation = node<HTMLSelectElement>('operation');
    const resource = node<HTMLSelectElement>('resource');
    const units = node<HTMLInputElement>('stakeUnits');
    operation.onchange = () => {
        const withdraw = operation.value === 'withdraw';
        node('resourceField').hidden = node('stakeField').hidden = units.disabled = resource.disabled = withdraw;
        node('stakeNote').textContent = withdraw ? '到期款将全部提回此专户，不能指定其他接收地址。'
            : '解除质押后需等待 ' + data.delayDays + ' 天才可提取，可能影响投票。解质押时会同时提取已到期款。';
    };
    operation.dispatchEvent(new Event('change'));
    editor.hidden = false;
    editor.onsubmit = async event => {
        event.preventDefault();
        if (editor.hidden || endpoint.value !== url) return;
        const step = operation.value;
        if (step !== 'stake' && step !== 'unstake' && step !== 'withdraw') return;
        if (step !== 'withdraw' && !/^[1-9]\d{0,14}$/.test(units.value)) return notify('数量请填写正整数 TRX。');
        const maxCost = trxInput(value('stakeCost'), 200n);
        if (!maxCost || maxCost === '0') return notify('费用上限须大于 0 且不超过 200 TRX。');
        const result = await send({ kind: 'tronStakePlan', id: scope.id, nodeUrl: url, step, maxCost,
            resource: step !== 'withdraw' && resource.value === 'bandwidth' ? 'bandwidth' : 'energy',
            units: step === 'withdraw' ? '0' : String(BigInt(units.value) * 1000000n) });
        if (result?.kind === 'tronStakePreview') confirmStake(summary, result.plan);
    };
}

function confirmStake(summary: Summary, plan: StakePreview): void {
    page(`<section class="sheet sync">
        <div class="sheet-top"><button id="back" class="link">取消并返回专户</button><span class="tag">${accountNetwork(summary, true)}</span></div>
        <h1 tabindex="-1" id="stakeTitle"></h1><div id="stakeDetails"></div>
        <form id="form" autocomplete="off" spellcheck="false">
            <label>再次输入完整 TRX 专户地址<input id="payer" required maxlength="34"></label>
            <label>备份密码<input type="password" id="backupKey" required maxlength="512"></label>
            <label id="phraseLabel">BIP39 附加口令<input type="password" id="extraKey" maxlength="512"></label>
            <button class="primary" id="confirm">复查并确认签名</button>
        </form>
    </section>`, 'open');
    node('stakeTitle').textContent = stakeLabel(plan);
    node('stakeDetails').append(scopeInfo(plan.scope), textElement('code', plan.feeAddress),
        sweepTotals([['数量', amount(plan.units, 'TRX')], ['预留带宽费', amount(plan.cost, 'TRX')], ['费用上限', amount(plan.maxCost, 'TRX')]]),
        textElement('p', '可信节点 ' + plan.nodeUrl + ' · 有效至 ' + new Date(plan.expires).toLocaleTimeString()));
    if (plan.step !== 'withdraw') node('stakeDetails').append(textElement('p',
        '解质押将影响可用资源和投票，到期款会一并提取。新解质押款需等待 ' + plan.delayDays + ' 天。'));
    node('phraseLabel').hidden = !summary.usesPassphrase;
    node<HTMLInputElement>('extraKey').required = summary.usesPassphrase;
    node('back').onclick = async () => {
        const current = epoch;
        await send({ kind: 'tronStakeCancel' });
        if (current === epoch) await openTron(summary, plan.scope.id, plan.nodeUrl);
    };
    form(async () => {
        const password = value('backupKey');
        const passphrase = value('extraKey');
        node<HTMLInputElement>('backupKey').value = node<HTMLInputElement>('extraKey').value = '';
        if (value('payer') !== plan.feeAddress) return notify('专户地址不一致，请重新核对。');
        node<HTMLButtonElement>('confirm').disabled = true;
        const result = await send({ kind: 'tronStakeConfirm', id: plan.id, feeAddress: plan.feeAddress, password, passphrase });
        if (result?.kind === 'tronResources') await openTron(summary, plan.scope.id, plan.nodeUrl, result.resources);
    });
}

async function tronSetup(summary: Summary, data: AddressPage, item: AddressPage['rows'][number]['item'], back: () => void): Promise<void> {
    const fee = await send({ kind: 'tronFeeAddress' });
    if (fee?.kind !== 'tronFeeAddress') return;
    const { scope } = data;
    page(`<section class="sheet sync">
        <div class="sheet-top"><button id="back" class="link">返回地址核对</button><span class="tag">${accountNetwork(summary, true)}</span></div>
        <h1 tabindex="-1">归集 USDT-TRC20</h1><div id="scopeInfo"></div>
        <form id="form" autocomplete="off" spellcheck="false">
            <label>独立总钱包地址<input id="target" required maxlength="64" placeholder="T 开头的 TRON 地址"></label>
            <label>本次操作的节点网址（不保存）<input id="nodeUrl" type="url" required maxlength="2048" placeholder="https://node.example.com"></label>
            <label>全程手续费上限（TRX）<input id="costBudget" required inputmode="decimal" maxlength="24" placeholder="最多 200"></label>
            <p class="note">专户按需激活地址、委托和收回资源。资源不足时等待，不向订单地址补 TRX。手动试转每步确认。</p>
            <p class="note">节点会收到地址与交易哈希，平台收到目标地址摘要。仅使用本保管方在当前网络的手续费账户。</p>
            <button class="primary" id="preview">核实来款并估算资源</button>
        </form></section>`, 'open');
    const info = scopeInfo(scope, item);
    info.append(textElement('small', '订单收款地址　/' + item.index), textElement('code', item.address),
        textElement('small', '本钱包专用 TRX 手续费及能量账户'), textElement('code', fee.address),
        textElement('small', '登记代币合约'), textElement('code', scope.binding.contract_address!));
    node('scopeInfo').append(info);
    node<HTMLInputElement>('target').value = desk?.target(scope) ?? '';
    connectionField(scope.binding.network);
    node<HTMLInputElement>('costBudget').value = decimalAmount(tronMaxCost, 6);
    node('back').onclick = () => addressPage(summary, data, back);
    form(async () => {
        const target = value('target');
        if (!/^T[1-9A-HJ-NP-Za-km-z]{33}$/.test(target)) return notify('请填写完整的 TRON 总钱包地址。');
        const maxCost = trxInput(value('costBudget'), 200n);
        if (!maxCost || maxCost === '0') return notify('手续费上限须大于 0 且不超过 200 TRX，最多 6 位小数。');
        const nodeUrl = value('nodeUrl').trim();
        const result = await send({ kind: 'tronPlan', id: scope.id, ref: item.ref, target, nodeUrl, maxCost, ...resourcePolicy(scope) });
        if (result?.kind === 'tronPreview') accountConfirm(summary, result.plan);
    });
}

function tronCaution(plan: TronPreview): string {
    if (plan.replay) return '只重播原签名交易，不再签名。请核对交易 ID 和有效期。';
    if (plan.replaces) return '原交易已核实过期，本次会使用新引用区块重新签名。请重新核对金额、地址和预算。';
    switch (plan.step) {
        case 'create': return '专户支付网络激活费，不向收款地址转入 TRX。' + (plan.waitForResources && !plan.energyRequired
            ? '节点不支持未激活地址模拟，本步按保守估值预核，激活后必须通过实际模拟。' : '固化后从记录继续。');
        case 'delegateBandwidth': return '使用专户已有质押委托带宽。固化后继续归集，结束时收回委托。';
        case 'reclaimBandwidth': return '仅收回本任务的带宽委托。请继续核对剩余资源。';
        case 'activate': return '本笔仅转入 1 sun 激活地址，激活费用另计。固化后从记录继续。';
        case 'fund': return '只补本次预计的 TRX 缺口。交易固化后从记录继续转出代币。';
        case 'delegate': return '仅委托已有质押产生的能量。交易固化后继续归集，结束时请从记录收回委托。';
        case 'token': return '请核对总钱包及代币合约。即使转账失败也可能产生费用，结束后请检查可回收的委托和余额。';
        case 'reclaim': return '收回本次委托后将停止归集，后续可核对能否回收剩余补款。';
        case 'refund': return '只将可证明来自本次补款的剩余 TRX 回收到专用手续费账户。';
    }
}

function tronDetails(plan: TronView): HTMLElement {
    const card = scopeInfo(plan.scope, plan);
    const resource = ['delegate', 'reclaim', 'delegateBandwidth', 'reclaimBandwidth'].includes(plan.step);
    card.append(textElement('small', resource ? '资源账户' : '本笔发送地址'), textElement('code', plan.from),
        textElement('small', resource ? '资源使用地址' : '本笔接收地址'), textElement('code', plan.to));
    if (plan.target !== plan.to) card.append(textElement('small', '原定总钱包'), textElement('code', plan.target));
    if (plan.step === 'token') card.append(textElement('small', '专用 TRX 手续费账户'), textElement('code', plan.feeAddress));
    card.append(textElement('small', '登记代币合约'), textElement('code', plan.contract), sweepTotals([
        [resource ? '委托对应质押额' : '本笔转出', amount(plan.units, plan.step === 'token' ? 'USDT' : 'TRX')],
        ['本笔预计费用', amount(plan.cost, 'TRX')], ['全程手续费上限', amount(plan.maxCost, 'TRX')],
    ]));
    const resources = document.createElement('dl');
    resources.className = 'tron-resources';
    const metric = (label: string, value: string) => {
        const cell = document.createElement('div');
        cell.append(textElement('dt', label), textElement('dd', value));
        resources.append(cell);
    };
    metric('本轮代币与地址 TRX', amount(plan.tokenUnits, 'USDT') + ' · ' + amount(plan.sourceSun, 'TRX'));
    metric('手续费账户余额', amount(plan.payerSun, 'TRX'));
    metric('此前已用费用', amount(plan.spent, 'TRX'));
    metric('已补款 / 上限', amount(plan.funded, 'TRX') + ' / ' + amount(plan.maxFunding, 'TRX'));
    metric('能量委托 / 上限', amount(plan.delegated, 'TRX') + ' / ' + amount(plan.maxDelegate, 'TRX'));
    metric('带宽委托 / 上限', amount(plan.delegatedBandwidth ?? '0', 'TRX') + ' / ' + amount(plan.maxBandwidth ?? '0', 'TRX'));
    metric('转币资源不足时', plan.waitForResources ? '等待恢复' : '按授权使用 TRX');
    metric('收款地址可用能量', String(plan.energy));
    if (plan.energyBudget) metric('转币预计能量 / 预留', plan.energyRequired + ' / ' + plan.energyBudget);
    if (plan.step === 'token') metric('合约 fee_limit', amount(plan.feeLimit, 'TRX'));
    metric('收款地址质押 / 免费带宽', plan.bandwidth + ' / ' + plan.freeBandwidth);
    metric('本笔预计带宽', String(plan.bandwidthRequired));
    const details = document.createElement('details');
    details.append(textElement('summary', '查看资源估算和委托明细'), resources, textElement('small', '能量单价 ' + plan.energyPrice + ' sun　·　带宽单价 ' + plan.bandwidthPrice +
        ' sun　·　引用区块 #' + plan.heightRef + '　·　交易有效至 ' + new Date(plan.expiration).toLocaleString()));
    card.append(details);
    return card;
}

async function tronHistory(summary: Summary, nodeUrl = ''): Promise<void> {
    const result = await send({ kind: 'tronHistory' });
    if (result?.kind === 'tronRecords') renderTron(summary, result, nodeUrl);
}

function renderTron(summary: Summary, data: Extract<Result, { kind: 'tronRecords' }>, nodeUrl: string): void {
    page(`<section class="sheet sync">
        <div class="sheet-top"><button id="back" class="link">返回钱包</button><span class="tag">${accountNetwork(summary, true)}</span></div>
        <h1 tabindex="-1">${accountNetwork(summary, true)} 归集记录</h1>
        <p class="note">请先查链。等待固化后再继续，结果未知时只重播仍有效的原交易。停止后请依次核对能量委托和剩余补款，冲突需人工复核。</p>
        <label>本次操作的节点网址（不保存）<input type="url" id="nodeUrl" maxlength="2048" autocomplete="off" spellcheck="false"></label>
        <div id="records"></div></section>`, 'open');
    node('back').onclick = () => wallet(summary);
    connectionField(summary.environment === 'mainnet' ? 'tron-mainnet' : 'tron-shasta', 'nodeUrl', nodeUrl);
    const labels = { unknown: '结果未知', pending: '等待固化', confirmed: '已确认', failed: '执行失败',
        conflict: '冲突 · 待复核', expired: '已核实过期' };
    for (const record of data.records) {
        const row = document.createElement('article');
        row.append(textElement('strong', tronSteps[record.step] + '　·　' + labels[record.state]),
            textElement('small', new Date(record.timestamp).toLocaleString() + '　·　' + (record.confirmations ?? 0) + ' 个确认' +
                (record.fee ? '　·　实际费用 ' + amount(record.fee, 'TRX') : '')), textElement('code', record.txid));
        if (record.blockHash) row.append(textElement('code', '区块 ' + record.height + '　' + record.blockHash));
        if (record.energyUsed !== undefined || record.netUsed !== undefined) row.append(textElement('small',
            '已用能量 ' + (record.energyUsed ?? '—') + '　·　已用带宽 ' + (record.netUsed ?? '—')));
        const details = document.createElement('details');
        details.append(textElement('summary', '查看来源、目标和资源预算'), tronDetails(record));
        row.append(textElement('span', merchantLabel(record.scope, record) + (record.scope.origin === 'local' ? '　·　索引 ' : '　·　渠道 #') +
            record.scope.binding.method_id + '　·　' + amount(record.units, record.step === 'token' ? 'USDT' : 'TRX')), details);
        const controls = document.createElement('div');
        controls.className = 'sync-actions';
        const button = (kind: 'tronCheck' | 'tronNext' | 'tronCleanup' | 'tronRetry', label: string) => {
            if (kind !== 'tronCheck' && !mayContinue(record.scope)) return;
            const action = textElement('button', label);
            action.className = 'secondary';
            action.onclick = async () => {
                const url = value('nodeUrl');
                if (!url) return notify('请先选择波场节点。');
                const result = await send({ kind, id: record.id, nodeUrl: url });
                if (result?.kind === 'tronPreview') accountConfirm(summary, result.plan);
                if (result?.kind === 'tronRecords') renderTron(summary, result, url);
            };
            controls.append(action);
        };
        button('tronCheck', '重新查链');
        if (record.retry) button('tronRetry', '核对并重播原交易');
        if (record.next) button('tronNext', record.state === 'expired' ? '重新预览过期步骤' : '继续归集');
        if (record.cleanup) button('tronCleanup', record.next ? '停止归集并核对回收' : '核对可回收资源与余费');
        row.append(controls);
        node('records').append(row);
    }
    if (data.warning) node('records').prepend(textElement('p', data.warning));
    else if (!data.records.length) node('records').append(textElement('p', '当前钱包还没有 ' + accountNetwork(summary, true) + ' 归集记录。'));
}

function guarded(_unattended = false, recovering = false, cleanupOnly = false, running = false, needsBackup = false): void {
    epoch++;
    desk?.destroy();
    desk = undefined;
    connections.clear();
    mainnetAccess.clear();
    clearBusy();
    const tag = cleanupOnly ? '正在处理自动撤销' : '已保护';
    const message = recovering ? '正在复核本机授权，请稍候。' :
        needsBackup ? '请选择原钱包备份，输入备份密码和原附加口令。' :
        '使用钱包备份密码解锁。同次运行无需重新选择文件。';
    page(`<section class="sheet locked">
        <div class="keyhole">${glyph('lock')}</div>
        <h1 tabindex="-1">钱包界面已锁定</h1>
        <span class="tag">${tag}</span><p>${message}</p>
        ${recovering ? '' : '<form id="form" autocomplete="off">' + passwordField('unlockPassword', '钱包密码') +
            (needsBackup ? passphrase(false) : '') + '<button class="primary" id="unlockView">解锁钱包</button></form>'}
        <button class="link danger" id="stopAndLock">${running ? '紧急停止签名并返回首页' : '关闭当前钱包'}</button>
    </section>`, 'home');
    if (!recovering) {
        node('unlockPassword').focus();
        form(async () => {
            const password = value('unlockPassword');
            const extra = needsBackup ? value('passphrase') : '';
            for (const input of view.querySelectorAll<HTMLInputElement>('input[type=password]')) input.value = '';
            const result = await send({ kind: 'unlockView', password, ...(needsBackup ? { passphrase: extra } : {}) });
            if (result?.kind === 'opened') await showOpened(result.summary);
            else node('unlockPassword')?.focus();
        });
    }
    node('stopAndLock').onclick = lock;
    finishSensitive();
}

function permissionSwitch(text: string, checked: boolean, name: string): HTMLButtonElement {
    const control = document.createElement('button');
    control.type = 'button';
    control.className = 'secondary';
    control.setAttribute('role', 'switch');
    control.setAttribute('aria-label', name);
    control.setAttribute('aria-checked', String(checked));
    control.textContent = text;
    return control;
}

function localTime(time: number): string {
    return time > 0 ? new Date(time).toLocaleString('zh-CN', { hour12: false }) : '—';
}
