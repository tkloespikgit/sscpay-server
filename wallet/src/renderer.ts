import type { Action, AddressPage, Desktop, Result, Scope, Setup, Summary, SweepPreview, SweepRecord, SweepView, SyncAction } from './contracts.js';
import type { EvmPreview, EvmRecord, EvmView } from './contracts.js';
import type { TronPreview, TronView } from './contracts.js';
import type { AutoResult, AutoSettings, AutoTrial } from './core/auto-types.js';
import type { MainnetStatus, MigrationInfo, UpdateCommand, UpdateStatus } from './contracts.js';
import type { MainnetPermissions } from './core/mainnet.js';
import type { Assignment } from './core/sync-protocol.js';

declare global {
    interface Window { wallet: Desktop }
}

const node = <T extends HTMLElement = HTMLElement>(id: string) => document.getElementById(id) as T;
const view = node('view');
const testnetOnly = document.documentElement.dataset.channel === 'dev';
const banner = node('notice');
const lockButton = node<HTMLButtonElement>('lock');
const value = (id: string) => node<HTMLInputElement>(id).value;
let epoch = 0;
let busy = false;
let hidePhrase: (() => void) | undefined;
let notification: ReturnType<typeof setTimeout> | undefined;
let statusTimer: ReturnType<typeof setTimeout> | undefined;
let activeSources = 0;
let unattendedActive = false;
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
    state.textContent = testnetOnly ? '测试发布版 · 仅测试网' :
        mainnetAccess.size ? '主网已授权 · ' + mainnetAccess.size + ' 个来源' : '主网只读';
    state.classList.toggle('live', mainnetAccess.size > 0);
}

function mayContinue(scope: Scope): boolean {
    const grant = mainnetAccess.get(scope.id);
    return !activeSources && (scope.binding.environment === 'testnet' ||
        Boolean(grant && (grant.expires === null || grant.expires > Date.now())));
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
    notification = setTimeout(() => { banner.hidden = true; }, 7500);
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
    lockButton.hidden = state === 'home';
    lockButton.innerHTML = glyph('lock') + (activeSources ? '停止自动归集并锁定' : state === 'open' ? '锁定钱包' : '退出并清除');
    document.body.classList.toggle('automated', activeSources > 0);
    view.className = state;
    view.innerHTML = markup;
    view.querySelector('h1')?.focus({ preventScroll: true });
    window.scrollTo(0, 0);
}

async function send(action: Action): Promise<Result | undefined> {
    if (busy && action.kind !== 'lock') return;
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
        else if (result.kind === 'guarded') guarded(result.unattended, result.recovering);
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
    mainnetAccess.clear();
    activeSources = 0;
    unattendedActive = false;
    clearBusy();
    home();
    if (message) notify(message, true);
}

async function lock(): Promise<void> {
    const stopping = activeSources > 0 || !!node('stopAndLock');
    if (!stopping) {
        reset();
        await window.wallet.request({ kind: 'lock' });
        return;
    }
    if (!node('stopAndLock')) guarded(unattendedActive);
    const generation = epoch;
    node<HTMLButtonElement>('stopAndLock').disabled = true;
    try {
        const result = await window.wallet.request({ kind: 'lock' });
        if (generation !== epoch) return;
        if (result.kind === 'locked') return reset(unattendedActive
            ? '已停止自动归集并清除本机自动恢复授权。' : '已停止自动归集并锁定钱包。');
    } catch { /* An unavailable main process cannot confirm the stop. */ }
    if (generation === epoch) {
        node<HTMLButtonElement>('stopAndLock').disabled = false;
        notify('尚未确认自动归集已停止，请重试或在后台紧急暂停归集。');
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

function home(): void {
    page(`<section class="welcome">
        <div class="feature">
            <div class="wallet-art" aria-hidden="true">
                <div class="mint"></div><div class="blue"></div>
                <div class="leather"><img src="/logo.png" alt=""><div class="clasp"></div></div>
            </div>
            <div class="feature-copy">
                <strong>五种资产，一个钱包</strong>
                <p>在这台设备上创建与恢复收款地址。<br>助记词和备份密码只在本地处理。</p>
                <div class="chips"><span>BTC</span><span>LTC</span><span>ETH</span><span>USDT · ERC20</span><span>USDT · TRC20</span></div>
            </div>
        </div>
        <div class="actions">
            <h1 tabindex="-1">本地钱包</h1>
            <p>${testnetOnly ? '仅供测试，请勿使用正式钱包的助记词或备份。' : '首次使用请创建钱包，已有钱包可从备份恢复。'}</p>
            <button id="new" class="choice main-choice"><i>` + glyph('plus') + `</i><span>创建新钱包<small>生成 24 个英文助记词并加密备份</small></span>` + glyph('next') + `</button>
            <button id="open" class="choice"><i>` + glyph('folder') + `</i><span>打开加密备份<small>从本地 .backup 文件恢复</small></span>` + glyph('next') + `</button>
            <button id="recover" class="choice"><i>` + glyph('key') + `</i><span>用助记词恢复<small>使用本工具的 24 词和原派生方案</small></span>` + glyph('next') + `</button>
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
}

function networkStatus(): void {
    page(`<section class="network-sheet">
        <div class="sheet-top"><button type="button" class="link" id="home">` + glyph('prev') + `钱包首页</button>
            <small>验收候选版</small></div>
        <h1 tabindex="-1">网络与验收状态</h1>
        <p>${testnetOnly ? '测试发布版只支持以下测试网络。请勿使用正式资金或正式钱包。' :
            '主网交易默认关闭。验收包仅供联调，请勿使用正式资金。正式包需平台放行和本机逐来源授权。'}</p>
        <table>
            <thead><tr><th>资产</th><th>可测试网络</th><th>归集与费用</th><th>主网默认</th></tr></thead>
            <tbody>
                <tr><th>BTC</th><td>Bitcoin Testnet3</td><td>P2WPKH · 输入扣除矿工费</td><td>未开放</td></tr>
                <tr><th>LTC</th><td>Litecoin Testnet</td><td>透明 P2PKH · 输入扣费</td><td>未开放</td></tr>
                <tr><th>ETH</th><td>Sepolia</td><td>收款地址预留 Gas</td><td>未开放</td></tr>
                <tr><th>USDT · ERC20</th><td>Sepolia 测试代币</td><td>专用 ETH 账户补 Gas</td><td>未开放</td></tr>
                <tr><th>USDT · TRC20</th><td>Shasta 测试代币</td><td>专用 TRX 账户补费或委托能量</td><td>未开放</td></tr>
            </tbody>
        </table>
        <div class="network-help">` + glyph('shield') + `<div><h3>由原保管方操作</h3>
            每个保管方使用独立钱包。创建后即可扫描收款地址，后台配对可选。先手动试转并查链确认，再按需开启自动归集。
            需要停签时，点击「停止自动归集并锁定」。已提交的交易请按原哈希查链，切勿重复补费。</div>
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
    const intro = exporting ? '请先停止自动归集。导出包包含原加密备份、收款地址、总钱包设置、归集和补费记录。导出成功后本机会锁定。'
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
        activeSources = 0;
        unattendedActive = false;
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
        : '请用原密码打开刚保存的 .backup 文件。归集仍然关闭，需重新扫描或配对后授权。';
    node('moveIdentity').append(textElement('strong', (info.environment === 'mainnet' ? '正式网络' : '测试网络') + ' · ' + info.walletId),
        textElement('small', '导出时间 ' + info.createdAt), textElement('small', '文件 SHA-256'), textElement('code', info.digest));
    for (const [name, count] of [['来源', info.sources], ['收款地址', info.addresses], ['归集记录', info.transactions], ['自动策略', info.policies]]) {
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
        card.append(textElement('strong', item.asset + ' · ' + item.network + (item.automatic ? ' · 自动策略' : ' · 历史目标')),
            textElement('span', item.origin + ' · ' + item.owner + ' · 渠道 #' + item.methodId
                + (item.merchantId === 'channel' ? ' · 所有已分配商户' : ' · 商户 #' + item.merchantId)),
            textElement('code', item.target));
        node('moveTargets').append(card);
    }
    const replacement = info.pairedMethods.length ? '由归属人逐个渠道选择「钱包管理 → 更换设备」。' : '';
    node('moveNext').textContent = replacement + (saved
        ? '新电脑选择「恢复迁移备份」，随后重新配对。确认恢复完成前保留旧机及备份。'
        : '在新机重新扫描或配对并同步。先核对历史和在途交易，再在本机小额试转，最后按需授权自动归集。');
    node('moveCheck').hidden = !review;
    node<HTMLInputElement>('confirmed').disabled = !review;
    node('moveFinish').textContent = review ? '确认并另存钱包备份' : saved ? '返回首页' : '打开已恢复的备份';
    form(async () => {
        if (!review) return saved ? home() : openBackup();
        const result = await send({ kind: 'migrationRestore', id, confirmed: node<HTMLInputElement>('confirmed').checked });
        if (result?.kind === 'migrationRestored') migrationDetails(result.info, 'restored');
    });
}

function setup(recover: boolean): void {
    sheet(recover ? '用助记词恢复' : '创建新钱包',
        testnetOnly ? '仅限测试网络，严禁输入正式钱包的助记词或附加口令。'
            : recover ? '仅适用于 SSCPay Wallet 的英文 24 词钱包。必须选择原来的网络，并填写原附加口令（如有）。'
            : '一次生成五个接收分支。测试钱包和正式钱包应使用不同的助记词。',
        `<label>钱包名称<input id="name" required maxlength="48" placeholder="例如　工作室收款" autocomplete="off"></label>
        <fieldset><legend>钱包网络</legend>
        <div class="radio"><label><input type="radio" name="env" value="testnet" checked>测试网络</label>
        <label><input type="radio" name="env" value="mainnet"${testnetOnly ? ' disabled' : ''}>正式网络</label></div>
        <p id="envHint">测试地址仅用于联调，不能接收正式资产。</p></fieldset>` +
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
    const mainnet = () => document.querySelector<HTMLInputElement>('input[value="mainnet"]')!.checked;
    node('form').onchange = () => {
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
            wallet(result.summary);
            notify('已加密保存，文件回读验证通过。请另在可信设备完成恢复演练。', true);
        }
    });
}

function openBackup(): void {
    sheet('打开加密备份', testnetOnly ? '只可打开测试网络的 .backup 文件。请勿输入正式钱包密码。' :
        '输入保存文件时设置的备份密码，再选择本地 .backup 文件。若原钱包启用了附加口令，也请在下方填写。',
        passwordField('password', '备份密码') + passphrase(false), '选择备份并打开');
    form(async () => {
        const result = await send({ kind: 'open', password: value('password'), passphrase: value('passphrase') });
        if (result?.kind === 'opened') {
            wallet(result.summary);
            notify('备份已解密，五个接收分支均已重新核对。', true);
        }
    });
}

function label(network: string, asset: string): string {
    return asset === 'USDT' ? (network.startsWith('tron-') ? 'USDT-TRC20' : 'USDT-ERC20') : asset;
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
            <p class="note">请勿填写主网合约、密码或私钥。钱包离线检查地址格式，后台会核对测试合约白名单。</p>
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
            textElement('span', '独立钱包　·　收款索引 ' + b.method_id));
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

function scanForm(summary: Summary, scope?: Scope, initial = 0): void {
    page(`<section class="sheet sync">
        <div class="sheet-top"><button id="back" class="link">返回地址与余额</button><small id="walletRef"></small></div>
        <h1 tabindex="-1">扫描收款地址</h1>
        <p>钱包在本机派生地址，再向你指定的节点查询到账情况。无需配对后台。节点可以关联本次查询的地址，请仅使用可信节点。</p>
        <form id="form" autocomplete="off" spellcheck="false">
            <label>币种与网络<select id="scanAsset"></select></label>
            <div class="fee-fields">
                <label>起始索引<input type="number" id="first" required min="2" max="2147483647"></label>
                <label>结束索引（含）<input type="number" id="last" required min="2" max="2147483647"></label>
            </div>
            <p class="note">收款从索引 2 开始。每个范围最多 1000 个地址。建议先扫描 20 个，之后可在地址列表中重新扫描或添加其他范围。自动归集只检查授权范围。</p>
            <label id="scanToken">USDT 测试合约地址<input id="contract" maxlength="128"></label>
            <label><span id="nodeType"></span><input id="endpoint" type="url" required maxlength="2048" placeholder="https://node.example.com"></label>
            <p id="requirements" class="note"></p>
            <button class="primary" id="startScan">开始扫描</button>
        </form>
    </section>`, 'open');
    node('back').onclick = () => sync(summary);
    node('walletRef').textContent = summary.environment + ' · ' + summary.id;
    const asset = node<HTMLSelectElement>('scanAsset');
    for (const b of summary.branches) asset.add(new Option(label(b.network, b.asset) + ' · ' + b.network, b.fingerprint));
    asset.value = scope?.binding.source_fingerprint ?? summary.branches[initial]!.fingerprint;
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
        const evm = b.network.startsWith('ethereum-');
        const tron = b.network.startsWith('tron-');
        token.required = b.asset === 'USDT' && summary.environment === 'testnet';
        node('scanToken').hidden = !token.required;
        token.readOnly = !!scope;
        token.value = token.required ? scope?.binding.contract_address ?? '' : '';
        node('nodeType').textContent = evm ? 'Ethereum JSON-RPC 节点' : tron ? 'TRON 节点' : 'Esplora 地址索引节点';
        node('requirements').textContent = evm ? '需支持历史状态和最终确认区块。ETH 仅支持普通转账。'
            : tron ? '同一节点需支持 TronGrid TRC20 交易索引和固化区块查询。'
                : '需支持查询未花费输出、原始交易及 Merkle 证明。';
    };
    asset.onchange = () => { node<HTMLInputElement>('endpoint').value = ''; configure(); };
    configure();
    form(async () => {
        node('startScan').textContent = '正在查链…';
        const result = await send({ kind: 'scanLocal', fingerprint: asset.value, first: Number(value('first')),
            last: Number(value('last')), nodeUrl: value('endpoint').trim(), contractAddress: token.value.trim() });
        if (result?.kind === 'addresses') addressPage(summary, result.data);
        else if (node('startScan')) node('startScan').textContent = '重新扫描';
    });
}

function sources(summary: Summary, scopes: Scope[]): void {
    for (const id of mainnetAccess.keys()) if (!scopes.some(s => s.id === id && !s.offline)) mainnetAccess.delete(id);
    page(`<section class="sheet sync">
        <div class="sheet-top"><button id="back" class="link">` + glyph('prev') + `返回钱包</button>
        <small id="walletRef"></small></div>
        <div class="sheet-top"><h1 tabindex="-1">地址与余额</h1><div class="sync-actions">
            <button class="secondary" id="journal">BTC / LTC 记录</button>
            <button class="secondary" id="evmLog">Sepolia 记录</button>
            <button class="secondary" id="tronLog">Shasta 记录</button></div></div>
        <button class="secondary" id="localScan">扫描收款地址</button>
        <p>选择本机扫描范围即可独立归集。已签名交易和在途交易请在各网络记录中核对。</p>
        <div id="sources"></div>
        <h3>绑定后台或导入离线清单（可选）</h3>
        <p>完成配对并同步地址后，钱包会向该站点补传匹配订单的已确认归集记录。归集不会更改订单状态或商户余额。</p>
        <form id="form" autocomplete="off" spellcheck="false">
            <label>手动输入可信站点<input id="origin" required type="url" maxlength="255" placeholder="https://pay.example.com"></label>
            <label>后台的一次性配对内容<textarea class="masked" id="pairData" maxlength="4096" placeholder="仅在线配对需要。不要填写助记词、私钥或备份密码。"></textarea></label>
            <div class="sync-actions"><button class="secondary" id="pair">核对在线配对</button>
                <button class="secondary" id="manifest" type="button">导入离线清单</button></div>
        </form><p class="note">离线清单仅反映导出时的线索，不能验证当前授权或实时入账。移除本地记录后，仍需在后台撤销设备。</p>
    </section>`, 'open');
    node('walletRef').textContent = summary.environment + ' · ' + summary.id;
    node('back').onclick = () => wallet(summary);
    node('journal').onclick = () => sweepHistory(summary);
    node('localScan').onclick = () => scanForm(summary);
    node('evmLog').textContent = accountNetwork(summary, false) + ' 记录';
    node('evmLog').onclick = () => evmHistory(summary);
    node('tronLog').textContent = accountNetwork(summary, true) + ' 记录';
    node('tronLog').onclick = () => tronHistory(summary);
    for (const scope of scopes) {
        const card = scopeInfo(scope);
        const migrated = !scope.offline && scope.timestamp === new Date(0).toISOString();
        card.append(textElement('small', scopeTiming(scope)));
        const buttons = document.createElement('div');
        buttons.className = 'sync-actions';
        const open = textElement('button', scope.origin === 'local' ? '查看扫描结果' : scope.offline ? '查看清单' : '继续同步');
        open.className = 'secondary';
        open.onclick = () => showPage(summary, { kind: 'syncPage', id: scope.id, page: 0, refresh: !scope.offline && scope.origin !== 'local' });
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
            pair.onclick = () => node('origin').focus();
            buttons.append(pair);
        } else {
            buttons.append(open);
            if (scope.origin === 'local') {
                const rescan = textElement('button', '重新扫描');
                rescan.className = 'link';
                rescan.onclick = () => scanForm(summary, scope);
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
        node('sources').append(card);
    }
    async function preview(offline: boolean) {
        const origin = value('origin');
        const action: SyncAction = offline ? { kind: 'manifestPreview', origin } :
            { kind: 'pairPreview', origin, package: value('pairData') };
        node<HTMLTextAreaElement>('pairData').value = '';
        const result = await send(action);
        if (result?.kind !== 'scopePreview') return;
        const { scope } = result;
        page(`<section class="sheet"><button class="link" id="back">取消并返回</button>
            <h1 tabindex="-1">核对授权范围</h1>
            <p id="scopeText"></p><div id="scopeInfo"></div>
            <button class="primary" id="confirmScope"></button></section>`, 'open');
        node('back').onclick = () => sync(summary);
        node('scopeText').textContent = offline
            ? '已在本地核对 ' + result.count + ' 个地址。请核对清单来源、范围和导出时间 ' + scope.timestamp + '。'
            : '核对下列站点及归属。确认后会向该站点发送一次性配对码和独立设备公钥，并在系统密钥库的保护下保存设备凭证。';
        const card = scopeInfo(scope);
        const b = scope.binding;
        if (b.merchant_id === 'channel') card.append(textElement('strong',
            '本渠道设备配对永久有效，新配对将替换原归集设备。新增商户的地址自动纳入同步。归集须另行在本机确认。'));
        if (!offline && b.environment === 'mainnet' && b.owner.startsWith('merchant:')) card.append(textElement('strong',
            '仅配对此商户的自有渠道。归集设备配对长期有效，重新配对将替换原设备。临时配对只供核对。归集须另行在本机确认。'));
        if (!offline && b.environment === 'mainnet') card.append(textElement('small',
            '本机首次主网配对将固定站点和保管方。移除来源后仍保留设备身份。其他保管方请创建独立钱包。'));
        card.append(textElement('code', '接收分支 ' + b.path + ' · ' + b.script),
            textElement('code', '公钥指纹 ' + b.source_fingerprint));
        if (b.contract_address) card.append(textElement('code', '请独立核对合约 ' + b.contract_address));
        node('scopeInfo').append(card);
        node('confirmScope').textContent = offline ? '已核对，保存离线清单' :
            b.merchant_id === 'channel' ? '已核对，配对整个渠道' : '已核对，确认配对';
        node('confirmScope').onclick = async () => {
            const response = await send({ kind: 'confirmScope', id: scope.id });
            mainnetAccess.delete(scope.id);
            if (response?.kind === 'sources') {
                sources(summary, response.sources);
                const saved = response.sources.find(source => source.id === scope.id);
                notify(offline ? '已保存离线清单。' : b.merchant_id === 'channel'
                    ? '已配对整个渠道。请先同步地址，主网签名还需在本机单独授权。'
                    : saved && permanentPairing(saved) ? '已长期配对商户自有钱包。请先同步地址，再在本机授权主网交易。'
                    : '只读设备已配对。', true);
            }
        };
    }
    form(() => preview(false));
    node('manifest').onclick = () => preview(true);
}

async function showPage(summary: Summary, action: SyncAction): Promise<void> {
    // Never leave old rows visible after a failed authorization or a switch of scope.
    page(`<section class="sheet"><button class="link" id="back">返回来源列表</button><h1 tabindex="-1">核对来源与地址</h1></section>`, 'open');
    node('back').onclick = () => sync(summary);
    const response = await send(action);
    if (response?.kind === 'addresses') addressPage(summary, response.data);
}

function addressPage(summary: Summary, data: AddressPage): void {
    const { scope, page: position } = data;
    const local = scope.origin === 'local';
    const { id, binding: b } = scope;
    page(`<section class="sheet sync">
        <div class="sheet-top"><button id="back" class="link">返回来源列表</button><small id="walletRef"></small></div>
        <h1 tabindex="-1">地址核对</h1><div id="scopeInfo"></div>
        <p id="subtotal"></p>
        <div class="sync-actions"><button id="refresh" class="secondary"></button>
            <small id="coverage"></small></div>
        <details id="history"><summary>从独立节点补查余额</summary>
            <p id="guide"></p><form id="form" autocomplete="off" spellcheck="false">
            <label>可信节点网址<input id="endpoint" type="url" required maxlength="2048" placeholder="https://node.example.com"></label>
            <label id="genesisLabel">创世块哈希<input id="genesis" maxlength="64" placeholder="64 位十六进制，不含 0x"></label>
            <label id="tokenLabel">独立核对的合约地址<input id="token" maxlength="128"></label>
            <button id="check" class="secondary">检查下一批地址</button></form>
        </details>
        <p id="balanceNote" class="note">平台线索来自收款记录，余额来自独立节点。数量差异仅提示复核。余额超过 15 分钟标为过期。</p>
        <div id="selection" hidden>
            <div><strong>手动归集</strong><small id="selectionHint">在下方选择本页已确认收款的地址，每批最多 5 个地址、20 个输入。</small></div>
            <button class="secondary" id="prepare" disabled>准备归集</button>
        </div>
        <div id="records"></div>
        <div class="sync-actions"><button class="secondary" id="prev">上一页</button>
            <small id="position"></small><button class="secondary" id="next">下一页</button></div>
    </section>`, 'open');
    node('walletRef').textContent = summary.environment + ' · ' + summary.id;
    node('back').onclick = () => sync(summary);
    const card = scopeInfo(scope);
    card.append(textElement('small', scopeTiming(scope)));
    if (b.contract_address) card.append(textElement('code', '合约 ' + b.contract_address));
    node('scopeInfo').append(card);
    const load = (page: number, refresh = false) => showPage(summary, { kind: 'syncPage', id, page, refresh });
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
        node('refresh').onclick = () => scanForm(summary, scope);
        node('refresh').hidden = !!activeSources;
        node('history').hidden = true;
        const available = data.rows.filter(r => r.eligible && !r.reserved);
        const sum = available.flatMap(r => r.item.evidence).reduce((n, e) => n + BigInt(e.units), 0n);
        node('subtotal').textContent = '本页已确认且未签名　' + amount(String(sum), b.asset) + '　·　' + available.length + ' 个地址';
        node('coverage').textContent = '本范围共 ' + data.total + ' 个地址';
        node('balanceNote').textContent = '这里显示上次完整扫描的结果。上一笔归集确认后，新到账的补款可再次归集。后台暂停或撤销配对无法停止本机独立归集。';
    }
    if (!scope.offline && summary.environment === 'mainnet' && !mainnetAccess.has(id) && !activeSources) {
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
    const evm = b.network.startsWith('ethereum-');
    node('genesisLabel').hidden = evm;
    node('tokenLabel').hidden = !b.contract_address;
    node('guide').textContent = (evm ? '使用 Ethereum JSON-RPC。' : b.network.startsWith('tron-')
        ? '使用 TRON 固化节点。' : '使用兼容 Esplora 的地址索引器。') +
        '每次将最多 5 个地址及对应的交易哈希发送给所填节点，优先核对新线索并轮查历史地址。请独立确认网络参数，勿填钱包密钥。';
    form(async () => showPage(summary, { kind: 'checkBalances', id, page: position,
        nodeUrl: value('endpoint'), genesisHash: value('genesis'), contractAddress: value('token') }));
    const mainnet = summary.environment === 'mainnet';
    const authorized = !activeSources && !scope.offline && !data.next && summary.environment === b.environment &&
        (!mainnet || mainnetAccess.has(scope.id)) && paired(scope);
    const enabled = authorized && (mainnet ? ['bitcoin-mainnet', 'litecoin-mainnet'] : ['bitcoin-testnet', 'litecoin-testnet']).includes(b.network);
    const ethereum = authorized && b.network === (mainnet ? 'ethereum-mainnet' : 'ethereum-sepolia');
    const tron = authorized && b.network === (mainnet ? 'tron-mainnet' : 'tron-shasta') && b.asset === 'USDT' && !!b.contract_address;
    const selected = new Set<string>();
    const prepare = node<HTMLButtonElement>('prepare');
    node('selection').hidden = !enabled;
    if (b.merchant_id === 'channel') node('selectionHint').textContent = '同一批仅可选择同一商户、同一次分配的地址，最多 5 个地址、20 个输入。';
    prepare.onclick = () => sweepSetup(summary, data, [...selected]);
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
            collect.onclick = () => tron ? tronSetup(summary, data, item) : evmSetup(summary, data, item);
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
            update.onclick = () => showPage(summary, { kind: 'syncItem', id, page: position, ref: item.ref });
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
        <h1 tabindex="-1">主网授权与手续费账户</h1>
        <p id="mainnetHint" class="risk"></p>
        <p>本机钱包 <code id="walletRef"></code>。独立扫描无需配对。每个保管方使用独立助记词。锁定钱包即清除本次授权。</p>
        <h3>专用手续费账户</h3>
        <div id="mainnetFees"></div>
        <p class="note">专户由备份恢复，不随支付配置导出。请勿用作收款或总钱包。ETH 归集由收款地址支付 Gas，BTC 和 LTC 从输入中扣除矿工费。</p>
        <div class="sheet-top"><h3>本次解锁的交易权限</h3><button id="pairSource" class="link">管理扫描与配对</button></div>
        <p>请核对收款索引或后台授权范围。手动交易需另行确认。自动归集需先成功手动转出、查链确认，再单独设置额度和期限。</p>
        <div id="mainnetRows"></div>
    </section>`, 'open');
    node('walletRef').textContent = summary.id;
    node('back').onclick = () => wallet(summary);
    node('pairSource').onclick = () => sync(summary);
    node('mainnetHint').textContent = !status.available ? '本次启动仅供核对。主网签名、广播、补费和自动归集均关闭。请勿充值。'
        : activeSources ? '正在运行自动归集。新增权限前请先停止自动归集。' : '主网使用真实资金。请通过独立设备核对地址和合约，切勿复用测试助记词。';
    for (const { asset, address, path } of status.fees) {
        const card = document.createElement('div');
        card.className = 'scope';
        card.append(textElement('strong', asset === 'ETH' ? 'Ethereum 主网 · ETH 用于 USDT-ERC20 补费' :
            'TRON 主网 · TRX 用于 USDT-TRC20 激活、补费与能量委托'), textElement('code', address), textElement('small', path));
        node('mainnetFees').append(card);
    }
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
        const values = { auto: false, fund: false, delegate: false };
        const option = (key: keyof MainnetPermissions, name: string) => {
            const label = document.createElement('label');
            label.className = 'agree';
            const input = document.createElement('input');
            input.type = 'checkbox';
            input.checked = permissions?.[key] ?? false;
            input.disabled = !allowed || !!permissions || !!activeSources;
            input.onchange = () => { values[key] = input.checked; };
            label.append(input, name);
            options.append(label);
        };
        if (b.asset === 'USDT') option('fund', b.network === 'tron-mainnet' ? '允许激活和补 TRX' : '允许补 ETH');
        if (b.network === 'tron-mainnet') option('delegate', '允许委托能量');
        option('auto', '允许申请自动归集');
        const button = autoSwitch(permissions ? '已授权 · 点击关闭' : '授权此来源', !!permissions, '主网交易 ' + b.network + ' ' + b.asset);
        button.disabled = !permissions && (!allowed || !!activeSources);
        button.onclick = async () => {
            const result = await send(permissions ? { kind: 'mainnetDisable', id } : { kind: 'mainnetAuthorize', id, permissions: values });
            if (result?.kind !== 'mainnetStatus') return;
            if (activeSources) {
                const report = await send({ kind: 'autoStatus' });
                if (report?.kind !== 'autoStatus') return;
                updateAutoState(report.rows);
            }
            renderMainnet(summary, result);
        };
        card.append(options, button);
        node('mainnetRows').append(card);
    }
}

function wallet(summary: Summary): void {
    page(`<div class="overview"><div><div id="env" class="tag"></div><h1 tabindex="-1" id="title"></h1>
        <div class="identifier">钱包 ID　<code id="id"></code></div></div>
        <div class="wallet-actions"><button class="secondary" id="sync">地址与余额</button><button class="secondary" id="copy">保存加密副本</button>
        <button class="secondary" id="exportConfig">` + glyph('download') + `导出支付配置</button></div></div>
        <div class="panel"><div id="branches"></div>
        <section id="details"><h2 id="asset"></h2>
        <div class="meta"><small>网络</small><code id="network"></code><small>接收分支</small><code id="path"></code>
        <small>来源指纹</small><code id="fingerprint"></code></div>
        <h3>核对地址</h3><div id="addresses"></div>
        <form class="lookup" id="form" autocomplete="off">
        <input type="number" id="index" min="0" max="2147483647" value="2" required aria-label="派生索引">
        <button class="secondary">核对指定索引</button></form>
        <code id="result" aria-live="polite"></code></section></div>
        <div class="sync-actions"><button class="secondary" id="scanWallet">扫描收款地址</button>
        <button class="secondary" id="mainnetSettings">主网授权与手续费账户</button>
        <button class="secondary" id="sweepStart">手动归集</button>
        <button class="secondary" id="autoCenter">自动归集</button>
        <button class="link" id="sweepLog">BTC / LTC 记录</button>
        <button class="link" id="evmLog">Sepolia 记录与手续费账户</button>
        <button class="link" id="tronLog">Shasta 记录与手续费账户</button>
        <button class="link" id="moveOut">换机 · 导出迁移备份</button><small id="sweepHint"></small></div>
        <p class="note">索引 0 和 1 用于恢复核对。订单从索引 2 开始。此处仅供比对，不会分配订单地址。</p>
        <p class="note" id="exportHint"></p>`, 'open');
    node('title').textContent = summary.name;
    const mainnet = summary.environment === 'mainnet';
    const readonly = mainnet && !mainnetAccess.size;
    node('env').textContent = (mainnet ? (readonly ? '正式网络 · 仅供核对' : '正式网络 · 真实资金') : '测试网络')
        + (summary.usesPassphrase ? '　已启用附加口令' : '');
    node('id').textContent = summary.id;
    node('exportHint').textContent = (summary.environment === 'mainnet' ? '导出包含全部五项主网配置。' : '导出测试配置时可选填 USDT 测试合约。')
        + '配置文件含扩展公钥，可关联收款地址，请仅交给可信后台。';
    node('exportConfig').onclick = () => exportConfig(summary);
    node('sync').onclick = () => sync(summary);
    node('moveOut').onclick = () => activeSources ? notify('请先停止自动归集并重新打开钱包。') : migrationForm(summary);
    node('mainnetSettings').hidden = !mainnet;
    node('mainnetSettings').onclick = () => mainnetSettings(summary);
    node('sweepStart').hidden = readonly;
    node('autoCenter').hidden = mainnet && ![...mainnetAccess.values()].some(p => p.auto);
    if (activeSources) node('autoCenter').textContent = '管理自动归集';
    node('autoCenter').onclick = () => autoCenter(summary);
    node('sweepHint').textContent = activeSources ? '手动转出或更换在线配对前，请先关闭全部自动归集。' : readonly
        ? '先扫描本机收款地址，再为需要归集的范围开启主网授权。后台绑定可选。' : '扫描收款地址后，可手动归集已确认的资金，或完成首笔试转后开启自动归集。';
    node('evmLog').textContent = accountNetwork(summary, false) + ' 记录与手续费账户';
    node('evmLog').onclick = () => evmHistory(summary);
    node('tronLog').textContent = accountNetwork(summary, true) + ' 记录与手续费账户';
    node('tronLog').onclick = () => tronHistory(summary);
    node('sweepStart').onclick = () => sync(summary);
    node('sweepLog').onclick = () => sweepHistory(summary);
    node('copy').onclick = async () => {
        const result = await send({ kind: 'copyBackup' });
        if (result?.kind === 'copied') notify('已校验加密副本，副本与原备份密码一致。', true);
    };
    const menu = node('branches');
    let current = 0;
    node('scanWallet').hidden = !!activeSources;
    node('scanWallet').onclick = () => scanForm(summary, undefined, current);
    for (const [index, branch] of summary.branches.entries()) {
        const button = document.createElement('button');
        const title = label(branch.network, branch.asset);
        const symbol = document.createElement('i');
        symbol.className = 'coin ' + branch.asset;
        symbol.textContent = ({ BTC: '₿', ETH: '♦', LTC: 'Ł', USDT: '₮' })[branch.asset];
        button.append(symbol, title);
        menu.append(button);
        button.onclick = () => {
            current = index;
            menu.querySelectorAll('button').forEach(b => b.setAttribute('aria-pressed', String(button === b)));
            node('asset').textContent = title;
            node('network').textContent = branch.network;
            node('path').textContent = branch.path + ' · ' + branch.script;
            node('fingerprint').textContent = branch.fingerprint;
            node('addresses').replaceChildren();
            for (const [i, address] of branch.addresses.entries()) {
                const row = document.createElement('div');
                const key = document.createElement('small');
                key.textContent = '/' + i;
                row.append(key, address);
                node('addresses').append(row);
            }
            node('result').textContent = '';
        };
        if (!index) button.click();
    }
    node('index').oninput = () => { node('result').textContent = ''; };
    form(async () => {
        const index = Number(value('index'));
        const result = await send({ kind: 'address', branch: current, index });
        if (result?.kind === 'address') node('result').textContent = '/' + index + '　' + result.address;
    });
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
            '确认安装后将重启钱包。原设备配对保留，无人值守任务复核后恢复。'],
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
window.addEventListener('blur', () => hidePhrase?.());
document.addEventListener('copy', event => {
    if (!view.classList.contains('open')) event.preventDefault();
});
document.addEventListener('cut', event => event.preventDefault());
document.addEventListener('dragstart', event => event.preventDefault());
document.addEventListener('drop', event => event.preventDefault());
home();

function sweepSetup(summary: Summary, data: AddressPage, refs: string[]): void {
    const { scope } = data;
    const btc = scope.binding.asset === 'BTC';
    const unit = btc ? 'sat' : 'litoshi';
    page(`<section class="sheet sync">
        <div class="sheet-top"><button id="back" class="link">返回地址核对</button><span class="tag">${summary.environment === 'mainnet' ? '主网' : '测试网'} · 1 / 2</span></div>
        <h1 tabindex="-1">设置手动归集</h1><div id="scopeInfo"></div>
        <p id="quantity"></p>
        <form id="form" autocomplete="off" spellcheck="false">
            <label>独立总钱包地址<input id="target" required maxlength="90"></label>
            <label>可信 Esplora 节点<input id="nodeUrl" type="url" required maxlength="2048" placeholder="https://node.example.com/api"></label>
            <div class="fee-fields">
                <label>最高费率<input id="rate" inputmode="numeric" required maxlength="6" pattern="[1-9][0-9]*"><small id="rateHelp"></small></label>
                <label>矿工费上限<input id="fee" inputmode="numeric" required maxlength="9" pattern="[1-9][0-9]*"><small id="feeHelp"></small></label>
            </div>
            <p class="note">矿工费从本批资金中扣除，最高占 5%。平台仅接收目标地址摘要，节点将收到来源地址和相关交易哈希。请核实节点和总钱包的归属。</p>
            <button class="primary" id="preview">查询手续费并预览</button>
        </form></section>`, 'open');
    node('scopeInfo').append(scopeInfo(scope, data.rows.find(r => r.item.ref === refs[0])?.item));
    node('quantity').textContent = '本批选择 ' + refs.length + ' 个地址，全额归集到一个目标，不产生找零。';
    node<HTMLInputElement>('target').placeholder = summary.environment === 'mainnet'
        ? (btc ? 'Bitcoin 主网 · bc1q…' : 'Litecoin 主网 · L…') : (btc ? 'Bitcoin Testnet3 · tb1q…' : 'Litecoin Testnet · m… 或 n…');
    node('rateHelp').textContent = unit + '/vB · 按签名后体积复核';
    node('feeHelp').textContent = unit + ' · 1 枚币等于 100,000,000 ' + unit;
    node('back').onclick = () => addressPage(summary, data);
    form(async () => {
        const result = await send({ kind: 'planSweep', id: scope.id, refs, target: value('target'), nodeUrl: value('nodeUrl'),
            maxRate: value('rate'), maxFee: value('fee') });
        if (result?.kind === 'sweepPreview') sweepConfirm(summary, result.plan);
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

function sweepConfirm(summary: Summary, plan: SweepPreview | SweepRecord, endpoint?: string): void {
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
        if (generation === epoch) await (retry ? sweepHistory(summary) : sync(summary));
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

function renderHistory(summary: Summary, result: Extract<Result, { kind: 'sweepRecords' }>): void {
    page(`<section class="sheet sync">
        <div class="sheet-top"><button id="back" class="link">返回钱包</button><small>仅本机记录</small></div>
        <h1 tabindex="-1">归集记录</h1>
        <p>按原交易 ID 核对到账。${summary.environment === 'mainnet' ? '主网 BTC 至少 6 个确认，LTC 至少 12 个确认。' : '测试网至少 3 个确认。'}结果未知时保留输入占用。冲突或重组请人工复核。</p>
        <label>复查使用的可信 Esplora 节点<input id="nodeUrl" maxlength="2048" type="url" autocomplete="off" placeholder="https://node.example.com/api"></label>
        <div id="records"></div></section>`, 'open');
    node('back').onclick = () => wallet(summary);
    const labels = { unknown: '结果未知', pending: '等待确认', confirmed: '已确认', conflict: '冲突 · 待复核' };
    for (const record of result.records) {
        const row = document.createElement('article');
        row.append(textElement('strong', labels[record.state] + '　·　' + (record.confirmations ?? 0) + ' 个确认'),
            textElement('small', '创建 ' + record.created + '　更新 ' + record.updated),
            textElement('code', '交易 ID　' + record.txid), sweepDetails(record));
        if (record.blockHash) row.append(textElement('code', '区块 ' + record.height + ' · ' + record.blockHash));
        const check = textElement('button', '重新查链');
        check.className = 'secondary';
        check.onclick = async () => {
            const nodeUrl = value('nodeUrl');
            const update = await send({ kind: 'checkSweep', id: record.id, nodeUrl });
            if (update?.kind === 'sweepRecords') {
                renderHistory(summary, update);
                node<HTMLInputElement>('nodeUrl').value = nodeUrl;
            }
        };
        row.append(check);
        if (record.state === 'unknown' && mayContinue(record.scope)) {
            const retry = textElement('button', '核对并重播原交易');
            retry.className = 'link';
            retry.onclick = () => {
                if (!value('nodeUrl')) return notify('请先填写对应网络的可信节点。');
                sweepConfirm(summary, record, value('nodeUrl'));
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

async function evmSetup(summary: Summary, data: AddressPage, item: AddressPage['rows'][number]['item']): Promise<void> {
    const fee = await send({ kind: 'evmFeeAddress' });
    if (fee?.kind !== 'evmFeeAddress') return;
    const { scope } = data;
    const token = scope.binding.asset === 'USDT';
    page(`<section class="sheet sync">
        <div class="sheet-top"><button id="back" class="link">返回地址核对</button><span class="tag">${accountNetwork(summary, false)}</span></div>
        <h1 id="evmTitle" tabindex="-1"></h1><div id="scopeInfo"></div>
        <form id="form" autocomplete="off" spellcheck="false">
            <label>独立总钱包地址<input id="target" required minlength="42" maxlength="42" placeholder="0x…  使用 EIP-55 校验大小写"></label>
            <label>可信 Ethereum JSON-RPC 节点<input id="nodeUrl" type="url" required maxlength="2048" placeholder="https://node.example.com"></label>
            <div class="fee-fields">
              <label>全程 Gas 上限（ETH）<input id="gasBudget" required inputmode="decimal" maxlength="20" placeholder="最多 0.1"></label>
              <label id="fundField">单次补费上限（ETH）<input id="fundBudget" required inputmode="decimal" maxlength="20" value="0">
                  <small>最多 0.05，填 0 禁止补费</small></label>
            </div>
            <p class="note" id="gasHelp"></p>
            <p class="note">节点将收到相关地址和交易哈希，平台收到目标地址摘要。只使用独立核对过的节点。</p>
            <button class="primary" id="preview">核实来款并估算 Gas</button>
        </form></section>`, 'open');
    node('evmTitle').textContent = token ? '归集 USDT-ERC20' : '归集 ETH';
    node<HTMLInputElement>('fundBudget').disabled = summary.environment === 'mainnet' && !mainnetAccess.get(scope.id)?.fund;
    const info = scopeInfo(scope, item);
    info.append(textElement('small', '订单收款地址　/' + item.index), textElement('code', item.address));
    if (token) info.append(textElement('small', '本钱包专用 ETH 手续费账户'), textElement('code', fee.address),
        textElement('small', '登记代币合约'), textElement('code', scope.binding.contract_address!));
    node('scopeInfo').append(info);
    node('fundField').hidden = !token;
    node('gasHelp').textContent = token
        ? '模拟通过后仅补一次缺口。补费、代币转出和可选余费回收逐笔确认，三步共用本次 Gas 预算。'
        : '预留最高 Gas 费用后转出 ETH，手续费不超过来款的 5%。不为 ETH 订单补费。';
    node('back').onclick = () => addressPage(summary, data);
    form(async () => {
        const maxCost = ethInput(value('gasBudget'), 100000000000000000n);
        const maxFunding = token ? ethInput(value('fundBudget'), 50000000000000000n) : '0';
        if (!maxCost || maxCost === '0' || !maxFunding) return notify('请按 ETH 输入有效额度，最多 18 位小数。');
        const result = await send({ kind: 'evmPlan', id: scope.id, ref: item.ref, target: value('target'),
            nodeUrl: value('nodeUrl'), maxCost, maxFunding });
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
    card.append(textElement('small', '本笔发送地址　·　nonce ' + plan.nonce), textElement('code', plan.from),
        textElement('small', '本笔接收地址'), textElement('code', receiver));
    if (receiver !== plan.target) card.append(textElement('small', '原定总钱包'), textElement('code', plan.target));
    if (plan.contract) card.append(textElement('small', '登记代币合约'), textElement('code', plan.contract));
    const totals = sweepTotals([
        ['本笔转出', amount(plan.units, plan.step === 'token' ? 'USDT' : 'ETH')],
        ['本笔 Gas 上限', amount(maximum, 'ETH')], ['全程 Gas 上限', amount(plan.maxCost, 'ETH')],
    ]);
    card.append(totals, textElement('small', 'Gas 限额 ' + plan.gasLimit + '　·　最高单价 ' + plan.maxFeePerGas +
        ' wei　·　优先费 ' + plan.maxPriorityFeePerGas + ' wei'),
        textElement('small', '此前已用 Gas ' + amount(plan.spent, 'ETH') + '　·　收款地址 ETH 余额 ' + amount(plan.sourceWei, 'ETH')));
    if (plan.scope.binding.asset === 'USDT') {
        card.append(textElement('small', '本轮代币金额 ' + amount(plan.tokenUnits, 'USDT') + '　·　已补 ' + amount(plan.funded, 'ETH')
            + '　·　补费上限 ' + amount(plan.maxFunding, 'ETH')));
        if (plan.step === 'fund') card.append(textElement('small', '手续费账户余额 ' + amount(plan.feeWei, 'ETH')));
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
        (tron ? tronSteps[plan.step] : evmSteps[plan.step]);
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
        <button class="secondary" id="feeAddress">查看专用 ETH 手续费账户</button><div id="feeInfo"></div>
        <p class="note">请先查链。确认后可继续下一步，交易失败仍可能消耗 Gas。冲突请保留记录并人工复核。</p>
        <label>可信 Ethereum JSON-RPC 节点<input type="url" id="nodeUrl" maxlength="2048" autocomplete="off"></label>
        <div id="records"></div></section>`, 'open');
    node('back').onclick = () => wallet(summary);
    node<HTMLInputElement>('nodeUrl').value = nodeUrl;
    node('feeAddress').onclick = async () => {
        const address = await send({ kind: 'evmFeeAddress' });
        if (address?.kind !== 'evmFeeAddress') return;
        node('feeInfo').replaceChildren(textElement('code', address.address),
            textElement('small', summary.environment === 'mainnet' ? 'Ethereum 主网专户，仅限本保管方补费。' :
                "m/44'/60'/4'/0/0　·　仅向此地址存入本保管方少量 Sepolia 测试 ETH，勿用作收款或总钱包。"));
        node('feeInfo').className = 'scope';
    };
    const labels = { unknown: '结果未知', pending: '等待最终确认', confirmed: '已确认', failed: '执行失败', conflict: '冲突 · 待复核' };
    for (const record of data.records) {
        const row = document.createElement('article');
        row.append(textElement('strong', evmSteps[record.step] + '　·　' + labels[record.state]),
            textElement('small', record.created + '　·　' + (record.confirmations ?? 0) + ' 个确认' +
                (record.fee ? '　·　实际 Gas ' + amount(record.fee, 'ETH') : '')), textElement('code', record.txid));
        if (record.blockHash) row.append(textElement('code', '区块 ' + record.height + '　' + record.blockHash));
        const details = document.createElement('details');
        details.append(textElement('summary', '查看来源、目标和 Gas 预算'), evmDetails(record));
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
                if (!url) return notify('请先填入可信 Ethereum 节点。');
                const result = await send({ kind, id: record.id, nodeUrl: url });
                if (result?.kind === 'evmPreview') accountConfirm(summary, result.plan);
                if (result?.kind === 'evmRecords') renderEvm(summary, result, url);
            };
            controls.append(action);
        };
        button('evmCheck', '重新查链');
        if (record.state === 'unknown') button('evmRetry', '核对并重播原交易');
        if (record.next) button('evmNext', record.next === 'token' ? '继续转出代币' : '核对可回收余费');
        row.append(controls);
        node('records').append(row);
    }
    if (data.warning) node('records').prepend(textElement('p', data.warning));
    else if (!data.records.length) node('records').append(textElement('p', '当前钱包还没有 ' + accountNetwork(summary, false) + ' 归集记录。'));
}

const tronSteps = {
    activate: '激活收款地址', fund: '补充 TRX', delegate: '委托能量', token: '转出 USDT-TRC20',
    reclaim: '收回能量委托', refund: '回收剩余 TRX',
};

function trxInput(text: string, cap: bigint, whole = false): string | undefined {
    if (!/^(0|[1-9]\d{0,4})(\.\d{1,6})?$/.test(text) || (whole && text.includes('.'))) return;
    const [integer, fraction = ''] = text.split('.');
    const sun = BigInt(integer! + fraction.padEnd(6, '0'));
    if (sun <= cap * 1000000n) return sun.toString();
}

async function tronSetup(summary: Summary, data: AddressPage, item: AddressPage['rows'][number]['item']): Promise<void> {
    const fee = await send({ kind: 'tronFeeAddress' });
    if (fee?.kind !== 'tronFeeAddress') return;
    const { scope } = data;
    page(`<section class="sheet sync">
        <div class="sheet-top"><button id="back" class="link">返回地址核对</button><span class="tag">${accountNetwork(summary, true)}</span></div>
        <h1 tabindex="-1">归集 USDT-TRC20</h1><div id="scopeInfo"></div>
        <form id="form" autocomplete="off" spellcheck="false">
            <label>独立总钱包地址<input id="target" required maxlength="64" placeholder="T 开头的 TRON 地址"></label>
            <label>可信 TRON 节点<input id="nodeUrl" type="url" required maxlength="2048" placeholder="https://node.example.com"></label>
            <div class="fee-fields tron-budgets">
                <label>全程手续费上限（TRX）<input id="costBudget" required inputmode="decimal" maxlength="24" placeholder="最多 200">
                    <small>含激活、带宽和能量消耗</small></label>
                <label>补款上限（TRX）<input id="fundBudget" required inputmode="decimal" maxlength="24" value="0">
                    <small>最多 100，含激活转账</small></label>
                <label>能量委托上限（TRX）<input id="delegateBudget" required inputmode="numeric" maxlength="24" value="0">
                    <small>按质押额计算，整数至多 10000</small></label>
            </div>
            <p class="note">补款和委托填 0 即禁用。核实来款后按需激活，优先使用可用能量及已有质押，再补一次 TRX 缺口。每笔需单独确认，不会新增质押。</p>
            <p class="note">节点会收到地址与交易哈希，平台收到目标地址摘要。仅使用本保管方在当前网络的手续费账户。</p>
            <button class="primary" id="preview">核实来款并估算资源</button>
        </form></section>`, 'open');
    const info = scopeInfo(scope, item);
    info.append(textElement('small', '订单收款地址　/' + item.index), textElement('code', item.address),
        textElement('small', '本钱包专用 TRX 手续费及能量账户'), textElement('code', fee.address),
        textElement('small', '登记代币合约'), textElement('code', scope.binding.contract_address!));
    node('scopeInfo').append(info);
    node<HTMLInputElement>('fundBudget').disabled = summary.environment === 'mainnet' && !mainnetAccess.get(scope.id)?.fund;
    node<HTMLInputElement>('delegateBudget').disabled = summary.environment === 'mainnet' && !mainnetAccess.get(scope.id)?.delegate;
    node('back').onclick = () => addressPage(summary, data);
    form(async () => {
        const target = value('target');
        if (!/^T[1-9A-HJ-NP-Za-km-z]{33}$/.test(target)) return notify('请填写完整的 TRON 总钱包地址。');
        const maxCost = trxInput(value('costBudget'), 200n);
        const maxFunding = trxInput(value('fundBudget'), 100n);
        const maxDelegate = trxInput(value('delegateBudget'), 10000n, true);
        if (!maxCost || maxCost === '0') return notify('手续费上限须大于 0 且不超过 200 TRX，最多 6 位小数。');
        if (!maxFunding) return notify('补款上限为 0 至 100 TRX，最多 6 位小数。');
        if (!maxDelegate) return notify('委托上限须为 0 至 10000 的整数 TRX。');
        const result = await send({ kind: 'tronPlan', id: scope.id, ref: item.ref, target,
            nodeUrl: value('nodeUrl'), maxCost, maxFunding, maxDelegate });
        if (result?.kind === 'tronPreview') accountConfirm(summary, result.plan);
    });
}

function tronCaution(plan: TronPreview): string {
    if (plan.replay) return '只重播原签名交易，不再签名。请核对交易 ID 和有效期。';
    if (plan.replaces) return '原交易已核实过期，本次会使用新引用区块重新签名。请重新核对金额、地址和预算。';
    switch (plan.step) {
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
    const resource = plan.step === 'delegate' || plan.step === 'reclaim';
    card.append(textElement('small', resource ? '资源账户' : '本笔发送地址'), textElement('code', plan.from),
        textElement('small', resource ? '能量使用地址' : '本笔接收地址'), textElement('code', plan.to));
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
    metric('已委托质押额 / 上限', amount(plan.delegated, 'TRX') + ' / ' + amount(plan.maxDelegate, 'TRX'));
    metric('收款地址可用能量', String(plan.energy));
    if (plan.energyBudget) metric('转币预计能量 / 预留', plan.energyRequired + ' / ' + plan.energyBudget);
    if (plan.step === 'token') metric('合约 fee_limit', amount(plan.feeLimit, 'TRX'));
    metric('收款地址质押 / 免费带宽', plan.bandwidth + ' / ' + plan.freeBandwidth);
    metric('本笔预计带宽', String(plan.bandwidthRequired));
    card.append(resources, textElement('small', '能量单价 ' + plan.energyPrice + ' sun　·　带宽单价 ' + plan.bandwidthPrice +
        ' sun　·　引用区块 #' + plan.heightRef + '　·　交易有效至 ' + new Date(plan.expiration).toLocaleString()));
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
        <button class="secondary" id="feeAddress">查看专用 TRX 手续费及能量账户</button><div id="feeInfo"></div>
        <p class="note">请先查链。等待固化后再继续，结果未知时只重播仍有效的原交易。停止后请依次核对能量委托和剩余补款，冲突需人工复核。</p>
        <label>可信 TRON 节点<input type="url" id="nodeUrl" maxlength="2048" autocomplete="off" spellcheck="false"></label>
        <div id="records"></div></section>`, 'open');
    node('back').onclick = () => wallet(summary);
    node<HTMLInputElement>('nodeUrl').value = nodeUrl;
    node('feeAddress').onclick = async () => {
        const address = await send({ kind: 'tronFeeAddress' });
        if (address?.kind !== 'tronFeeAddress') return;
        node('feeInfo').replaceChildren(textElement('code', address.address),
            textElement('small', summary.environment === 'mainnet' ? 'TRON 主网专户，仅限本保管方补费与委托能量。' :
                "m/44'/195'/2'/0/0　·　仅用于本保管方的 Shasta 测试 TRX 和质押资源。勿用作收款或总钱包。"));
        node('feeInfo').className = 'scope';
    };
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
                if (!url) return notify('请先填入可信 TRON 节点。');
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

type AutoStatus = Extract<AutoResult, { kind: 'autoStatus' }>;

function guarded(unattended = false, recovering = false): void {
    epoch++;
    activeSources = 0;
    unattendedActive = unattended || recovering;
    clearBusy();
    const tag = recovering ? '主网 · 等待恢复' : unattended ? '主网 · 无人值守已开启' :
        (mainnetAccess.size ? '主网' : '测试网') + ' · 自动归集运行中';
    const message = recovering ? '正在等待原用户登录本机并解锁系统密钥库。设备和归集授权复核通过后，才会恢复自动归集。' :
        unattended ? '已授权的无人值守归集在锁屏、关闭窗口后仍可运行。唤醒或登录原系统账户后，复核通过即自动恢复。' :
        '本机仍在执行已授权的策略。授权结束、锁屏、休眠或退出时停止。';
    page(`<section class="sheet">
        <span class="tag">${tag}</span>
        <h1 tabindex="-1">${recovering ? '等待恢复无人值守归集' : '钱包界面已锁定'}</h1>
        <p>${message}已广播交易仍可能在链上确认。</p>
        <button class="primary" id="stopAndLock">${unattendedActive ? '停止全部归集并清除自动恢复授权' : '停止自动归集并返回首页'}</button>
    </section>`, 'home');
    if (unattendedActive) {
        const state = node('mainnetState');
        state.textContent = recovering ? '主网 · 复核前暂停归集' : '主网 · 自动归集已授权';
        state.classList.add('live');
    }
    node('stopAndLock').onclick = lock;
}

function feeAsset(scope: Scope): string {
    const { network, asset } = scope.binding;
    return network.startsWith('tron-') ? 'TRX' : network.startsWith('ethereum-') ? 'ETH' : asset;
}

function autoEligible(scope: Scope): boolean {
    return !scope.offline && (scope.binding.environment === 'testnet' || mainnetAccess.get(scope.id)?.auto === true)
        && Object.hasOwn(autoNetworks, scope.binding.network);
}

const autoNetworks: Record<string, string> = {
    'bitcoin-mainnet': 'Bitcoin 主网', 'litecoin-mainnet': 'Litecoin 主网',
    'ethereum-mainnet': 'Ethereum 主网', 'tron-mainnet': 'TRON 主网',
    'bitcoin-testnet': 'Bitcoin Testnet3', 'litecoin-testnet': 'Litecoin Testnet',
    'ethereum-sepolia': 'Ethereum Sepolia', 'tron-shasta': 'TRON Shasta',
};

async function autoCenter(summary: Summary): Promise<void> {
    if (summary.environment === 'mainnet' && ![...mainnetAccess.values()].some(p => p.auto)) return;
    const data = await send({ kind: 'autoStatus' });
    if (data?.kind === 'autoStatus') renderAuto(summary, data);
}

function autoSwitch(text: string, checked: boolean, name: string): HTMLButtonElement {
    const control = document.createElement('button');
    control.type = 'button';
    control.className = 'auto-switch';
    control.setAttribute('role', 'switch');
    control.setAttribute('aria-label', name);
    control.setAttribute('aria-checked', String(checked));
    control.textContent = text;
    return control;
}

function localTime(time: number): string {
    return time > 0 ? new Date(time).toLocaleString('zh-CN', { hour12: false }) : '—';
}

function autoDetails(scope: Scope, settings: AutoSettings): HTMLElement {
    const { asset, contract_address } = scope.binding;
    const fee = feeAsset(scope);
    const details = document.createElement('dl');
    details.className = 'tron-resources';
    const show = (label: string, value: string, full = false) => {
        const cell = document.createElement('div');
        if (full) cell.className = 'full';
        cell.append(textElement('dt', label), textElement('dd', value));
        details.append(cell);
    };
    show('授权总钱包', settings.target, true);
    show('可信节点', settings.nodeUrl, true);
    if (contract_address) show('登记合约', contract_address, true);
    show('最低归集额', amount(settings.minimum, asset));
    show('单笔 / 每日限额', amount(settings.maxAmount, asset) + ' / ' + amount(settings.dailyAmount, asset));
    show('单笔 / 每日费用', amount(settings.maxCost, fee) + ' / ' + amount(settings.dailyCost, fee));
    show('费用占比上限', decimalAmount(String(settings.maxFeeBps), 2) + '%（' + settings.maxFeeBps + ' 基点）');
    if (asset === 'USDT') {
        show('单次 / 每日补款', amount(settings.maxFunding, fee) + ' / ' + amount(settings.dailyFunding, fee));
        show('每 ' + fee + ' 费用折算价', amount(settings.nativePrice, 'USDT'));
        if (fee === 'TRX') show('可委托质押额', amount(settings.maxDelegate, fee));
    }
    if (settings.maxRate) show('最高费率', settings.maxRate + (asset === 'BTC' ? ' sat/vB' : ' litoshi/vB'));
    show('确认数下限', String(settings.confirmations));
    const mode = settings.durationMinutes === 'unattended' ? '无人值守' :
        settings.durationMinutes === 'continuous' ? '持续运行' : '限时 ' + settings.durationMinutes + ' 分钟';
    show('检查间隔 / 运行模式', settings.intervalMinutes + ' 分钟 / ' + mode);
    return details;
}

function updateAutoState(rows: AutoStatus['rows']): void {
    activeSources = rows.filter(row => row.enabled).length;
    unattendedActive = rows.some(row => row.enabled && row.settings?.durationMinutes === 'unattended');
}

function renderAuto(summary: Summary, data: AutoStatus): void {
    const rows = data.rows.filter(row => autoEligible(row.scope));
    updateAutoState(rows);
    page(`<section class="sheet sync auto" id="autoDashboard">
        <div class="sheet-top"><button id="back" class="link">返回钱包</button><span class="tag">${summary.environment === 'mainnet' ? '主网真实资金' : '仅测试网'}</span></div>
        <div class="sheet-top"><h1 tabindex="-1">自动归集</h1><button class="secondary stop" id="stopAll">全部关闭</button></div>
        <strong id="autoSummary" role="status"></strong>
        <p>每个来源默认关闭。独立钱包只扫描授权范围，后台无法停止独立归集。代理与商户的主网钱包长期配对后，还需在后台允许自动归集。先向同一总钱包成功手动归集，再试运行并授权。手动转出或更换配对前请全部关闭，已广播的交易无法撤回。</p>
        <div class="sync-actions"><button id="refreshAuto" class="secondary">刷新状态</button>
            <button id="autoSources" class="link">管理地址来源</button><button id="exportAuto" class="link">导出脱敏异常清单</button>
        </div>
        <div id="autoAlerts" role="status"></div>
        <div id="autoRows"></div>
    </section>`, 'open');
    node('back').onclick = () => wallet(summary);
    node('autoSources').onclick = () => sync(summary);
    node('refreshAuto').onclick = () => autoCenter(summary);
    node('exportAuto').onclick = async () => {
        const result = await send({ kind: 'autoExport' });
        if (result?.kind === 'autoExported') notify('已导出 ' + result.count + ' 条脱敏记录。', true);
    };
    async function stop(level: 'scope' | 'network' | 'all', id: string) {
        const generation = epoch;
        const result = await send({ kind: 'autoStop', level, id });
        if (generation !== epoch) return;
        if (result?.kind === 'autoStatus') renderAuto(summary, result);
        else await autoCenter(summary);
    }
    const stopAll = node<HTMLButtonElement>('stopAll');
    stopAll.disabled = !activeSources;
    stopAll.onclick = () => stop('all', '');
    node('autoSummary').textContent = activeSources ? activeSources + ' 个来源已开启 · 每日额度按 UTC 统计' : '自动归集已关闭';
    if (unattendedActive) {
        node('autoAlerts').append(textElement('p', '无人值守归集在锁屏和关闭窗口后继续运行。关闭对应来源会同时清除该来源的自动恢复授权。'));
    }
    if (data.warnings.length) {
        const alerts = document.createElement('details');
        alerts.id = 'warningList';
        alerts.append(textElement('summary', '最近运行提醒 · ' + data.warnings.length + ' 条'));
        const entries = document.createElement('ul');
        for (const message of data.warnings) entries.append(textElement('li', message));
        alerts.append(entries);
        node('autoAlerts').append(alerts);
    }
    const list = node('autoRows');
    if (!rows.length) list.append(textElement('p', '请先扫描本机地址或同步后台地址，再为来源设置自动归集。'));
    const networks = new Set(rows.map(row => row.scope.binding.network));
    for (const network of networks) {
        const scopes = rows.filter(row => row.scope.binding.network === network);
        const header = document.createElement('div');
        header.className = 'sheet-top group';
        header.append(textElement('h2', autoNetworks[network]!));
        if (scopes.some(row => row.enabled)) {
            const disable = textElement('button', '关闭此网络');
            disable.className = 'link stop';
            disable.setAttribute('aria-label', '关闭 ' + network + ' 网络的自动归集');
            disable.onclick = () => stop('network', network);
            header.append(disable);
        }
        list.append(header);
        for (const row of scopes) {
            const { scope, enabled, settings } = row;
            const { asset, method_id } = scope.binding;
            const fee = feeAsset(scope);
            const card = scopeInfo(scope);
            card.append(textElement('small', '告警引用 #' + scope.id.slice(0, 10)));
            const title = label(network, asset) + (scope.origin === 'local' ? ' 索引 ' : ' 渠道 #') + method_id + ' ' + merchantLabel(scope) + ' 自动归集';
            const toggle = autoSwitch(enabled ? '已开启' : '已关闭', enabled, title);
            toggle.disabled = !enabled && readOnlyMainnet(scope);
            toggle.onclick = () => enabled ? stop('scope', scope.id) : autoSetup(summary, scope, settings);
            const status = document.createElement('div');
            status.className = 'sheet-top';
            const runtime = settings?.durationMinutes === 'unattended' ? '无人值守已开启 · 登录后自动恢复' :
                row.expires === null ? '持续运行中 · 每日额度按 UTC 统计' : '授权至 ' + localTime(row.expires);
            status.append(textElement('strong', enabled ? runtime : '设置策略并试运行后开启'), toggle);
            card.append(status);
            if (row.message && row.message !== '自动归集已关闭。') card.append(textElement('span', row.message));
            if (settings) {
                card.append(textElement('small', '总钱包'), textElement('code', settings.target),
                    sweepTotals([['待处理 · ' + row.pending + ' 笔', amount(row.pendingUnits, asset)],
                        ['今日预占', amount(row.usedAmount, asset)], ['今日预占费用', amount(row.usedCost, fee)]]));
                if (asset === 'USDT') {
                    card.append(textElement('span', '今日预占补款 ' + amount(row.usedFunding, fee) + ' · 已补费待转出 ' + row.funded + ' 笔'));
                }
                const details = document.createElement('details');
                details.id = 'policy-' + scope.id;
                details.append(textElement('summary', '查看策略与检查记录'), autoDetails(scope, settings),
                    textElement('small', '上次同步 ' + localTime(row.checked) + '　下次检查 ' + localTime(row.next)),
                    textElement('small', '在途任务开始 ' + localTime(row.oldest) + '　上次转出确认 ' + localTime(row.lastConfirmed) +
                        '　连续失败 ' + row.failures + ' 次'));
                card.append(details);
            }
            list.append(card);
        }
    }
    if (activeSources) {
        const current = node('autoDashboard');
        async function refresh() {
            if (!current.isConnected) return;
            if (!busy && !document.hidden) {
                try {
                    const result = await window.wallet.request({ kind: 'autoStatus' });
                    if (!current.isConnected) return;
                    if (busy) {
                        statusTimer = setTimeout(refresh, 15000);
                        return;
                    }
                    if (result.kind === 'guarded') return guarded(result.unattended, result.recovering);
                    if (result.kind === 'locked') return reset();
                    if (result.kind === 'autoStatus' && JSON.stringify(data) !== JSON.stringify(result)) {
                        const open = [...current.querySelectorAll('details[open]')].map(item => item.id);
                        const focused = document.activeElement;
                        const buttons = [...current.querySelectorAll('button')];
                        const index = buttons.findIndex(button => button === focused);
                        const top = window.scrollY;
                        renderAuto(summary, result);
                        for (const id of open) node(id)?.setAttribute('open', '');
                        const replacement = view.querySelectorAll('button')[index];
                        if (replacement && replacement.getAttribute('aria-label') === focused?.getAttribute('aria-label')) {
                            replacement.focus({ preventScroll: true });
                        }
                        window.scrollTo(0, top);
                        return;
                    }
                } catch {
                    if (current.isConnected) notify('无法刷新运行状态。需要立即停止时，请锁定钱包。');
                }
            }
            if (current.isConnected) statusTimer = setTimeout(refresh, 15000);
        }
        statusTimer = setTimeout(refresh, 15000);
    }
}

function autoSetup(summary: Summary, scope: Scope, saved: AutoSettings | null): void {
    if (!autoEligible(scope)) return;
    const { asset, contract_address } = scope.binding;
    const token = asset === 'USDT';
    const fee = feeAsset(scope);
    const utxo = asset === 'BTC' || asset === 'LTC';
    const feeUnit = utxo ? (asset === 'BTC' ? 'sat' : 'litoshi') : fee;
    const feePrecision = utxo ? 0 : precisionFor(fee);
    page(`<section class="sheet sync auto">
        <div class="sheet-top"><button id="back" class="link">返回自动归集</button><span class="tag">设置策略 · 1 / 2</span></div>
        <h1 tabindex="-1">设置自动归集策略</h1>
        <div id="scopeInfo"></div>
        <form id="form" autocomplete="off" spellcheck="false">
            <label>独立总钱包地址<input id="target" required maxlength="90" placeholder="请输入此来源已完成手动归集的总钱包"></label>
            <label><span id="nodeLabel"></span><input id="nodeUrl" type="url" required maxlength="2048" placeholder="https://node.example.com"></label>
            <fieldset><legend>归集金额</legend><div id="limits" class="fee-fields"></div></fieldset>
            <fieldset><legend>费用限制</legend><div id="costs" class="fee-fields"></div>
                <p class="note" id="costHint"></p></fieldset>
            <fieldset id="funding"><legend>手续费账户授权</legend><div id="funds" class="fee-fields"></div>
                <p class="note" id="fundHint"></p></fieldset>
            <fieldset id="runModes" hidden>
                <legend>运行模式</legend>
                <div class="radio">
                    <label><input type="radio" name="mode" id="timed" aria-describedby="modeHint" checked>限时运行</label>
                    <label><input type="radio" name="mode" id="continuous" aria-describedby="modeHint">持续运行</label>
                    <label><input type="radio" name="mode" id="unattended" aria-describedby="modeHint">无人值守</label>
                </div>
                <p id="modeHint" class="note" role="status"></p>
            </fieldset>
            <fieldset><legend>检查与授权</legend><div id="timing" class="fee-fields"></div></fieldset>
            <p class="note">每日限额按 UTC 预占。试运行会发送核查请求，不签名、不广播、不占用额度。</p>
            <button class="primary" id="trial">仅试运行</button>
        </form>
    </section>`, 'open');
    node('back').onclick = () => autoCenter(summary);
    const info = scopeInfo(scope);
    if (permanentPairing(scope)) info.append(textElement('small', scopeTiming(scope)));
    if (scope.binding.merchant_id === 'channel') info.append(textElement('strong', '全渠道共用一个总钱包和每日额度。授权期内新增商户自动纳入。'));
    if (contract_address) info.append(textElement('small', '登记代币合约'), textElement('code', contract_address));
    node('scopeInfo').append(info);
    node('nodeLabel').textContent = utxo ? '可信 Esplora 节点' : fee === 'TRX' ? '可信 TRON 节点' : '可信 Ethereum JSON-RPC 节点';
    node<HTMLInputElement>('target').value = saved?.target ?? '';
    node<HTMLInputElement>('nodeUrl').value = saved?.nodeUrl ?? '';
    const inputs = new Map<keyof AutoSettings, { title: string; precision: number; min: bigint; max?: bigint }>();
    const field = (group: string, key: keyof AutoSettings, title: string, precision: number,
        fallback = '', min = 1n, max?: bigint) => {
        const label = document.createElement('label');
        const input = document.createElement('input');
        input.id = key;
        input.required = true;
        input.inputMode = precision ? 'decimal' : 'numeric';
        input.maxLength = 80;
        if (max && fallback === '') input.placeholder = '最多 ' + decimalAmount(String(max), precision);
        input.value = saved && (key !== 'durationMinutes' || typeof saved.durationMinutes === 'number')
            ? decimalAmount(String(saved[key]), precision) : fallback;
        if (summary.environment === 'mainnet' && (key === 'maxDelegate' ? !mainnetAccess.get(scope.id)?.delegate :
            ['maxFunding', 'dailyFunding'].includes(key) && !mainnetAccess.get(scope.id)?.fund)) {
            input.disabled = true;
            input.value = '0';
        }
        label.append(title, input);
        node(group).append(label);
        inputs.set(key, { title, precision, min, ...(max ? { max } : {}) });
    };
    field('limits', 'minimum', '最低归集额（' + asset + '）', precisionFor(asset));
    field('limits', 'maxAmount', '单笔上限（' + asset + '）', precisionFor(asset));
    field('limits', 'dailyAmount', '每日上限（' + asset + '）', precisionFor(asset));
    field('costs', 'maxCost', '单笔费用上限（' + feeUnit + '）', feePrecision, '', 1n,
        utxo ? 100000000n : fee === 'ETH' ? 100000000000000000n : 200000000n);
    field('costs', 'dailyCost', '每日费用上限（' + feeUnit + '）', feePrecision);
    field('costs', 'maxFeeBps', '费用占比上限（%）', 2, '1', 1n, 500n);
    if (utxo) field('costs', 'maxRate', '最高费率（' + feeUnit + '/vB）', 0, '', 1n, 100000n);
    if (token) field('costs', 'nativePrice', '每 ' + fee + ' 折算价（USDT）', 6);
    node('costHint').textContent = '按单笔费用上限计算占比，范围 0.01% 至 5%。' +
        (token ? '费用按填写的单价折算，价格变动时请关闭并重设。' : '从来款中扣除网络费。');
    node('funding').hidden = !token;
    if (token) {
        field('funds', 'maxFunding', '单次补款上限（' + fee + '）', feePrecision, '0', 0n,
            fee === 'ETH' ? 50000000000000000n : 100000000n);
        field('funds', 'dailyFunding', '每日补款上限（' + fee + '）', feePrecision, '0', 0n);
        if (fee === 'TRX') field('funds', 'maxDelegate', '委托质押额上限（TRX）', 6, '0', 0n, 10000000000n);
        node('fundHint').textContent = '每个地址最多补一次缺口，填 0 禁用。' + (fee === 'TRX'
            ? '补款包含激活转账。委托按已有质押的整数 TRX 计算，最高 10,000，填 0 不委托。' : '');
    }
    const depth = summary.environment === 'testnet' ? 1 : asset === 'BTC' ? 6 : fee === 'TRX' ? 20 : 12;
    field('timing', 'confirmations', '最少确认数', 0, String(Math.max(depth, utxo ? 3 : 20)), BigInt(depth), 100000n);
    field('timing', 'intervalMinutes', '检查间隔（1 至 60 分钟）', 0, '5', 1n, 60n);
    field('timing', 'durationMinutes', '授权时长（5 至 1440 分钟）', 0, '60', 5n, 1440n);
    const modes = node<HTMLFieldSetElement>('runModes');
    const continuous = node<HTMLInputElement>('continuous');
    const unattended = node<HTMLInputElement>('unattended');
    const duration = node<HTMLInputElement>('durationMinutes');
    const eligible = permanentPairing(scope) || (scope.origin === 'local' && summary.environment === 'mainnet');
    unattended.parentElement!.hidden = unattended.disabled = !permanentPairing(scope);
    modes.hidden = modes.disabled = !eligible;
    if (eligible && saved?.durationMinutes === 'continuous') continuous.checked = true;
    if (permanentPairing(scope) && saved?.durationMinutes === 'unattended') unattended.checked = true;
    function updateDuration(): void {
        duration.disabled = eligible && (continuous.checked || unattended.checked);
        duration.parentElement!.hidden = duration.disabled;
        const hint = node('modeHint');
        hint.classList.toggle('risk-note', unattended.checked);
        hint.textContent = unattended.checked
            ? '仅建议在专用电脑开启。锁屏或关闭窗口后继续归集。登录原系统账户后自动启动，复核通过即恢复，无需再输入钱包密码。'
            : (continuous.checked ? '不设 24 小时上限。' : '在下方设置时长，到期自动停止。') +
                '最小化时继续运行。系统锁屏、休眠或退出后需手动重新开启。';
    }
    modes.onchange = updateDuration;
    updateDuration();

    form(async () => {
        const values = new Map<keyof AutoSettings, string>();
        const reject = (id: string, message: string) => {
            node(id).focus();
            notify(message);
        };
        const mode = !eligible ? null : unattended.checked ? 'unattended' : continuous.checked ? 'continuous' : null;
        for (const [key, { title, precision, min, max }] of inputs) {
            if (mode && key === 'durationMinutes') continue;
            const text = value(key);
            const [whole, part = ''] = text.split('.');
            if (!/^(0|[1-9]\d*)(?:\.\d+)?$/.test(text) || part.length > precision) {
                return reject(key, title + (precision ? '最多可填 ' + precision + ' 位小数。' : '需填写整数。'));
            }
            const units = BigInt(whole! + part.padEnd(precision, '0'));
            if (units < min || (max && units > max)) return reject(key, title + '应' + (max
                ? '在 ' + decimalAmount(String(min), precision) + ' 至 ' + decimalAmount(String(max), precision) + ' 之间。'
                : '大于零。'));
            if (key === 'maxDelegate' && units % 1000000n !== 0n) return reject(key, '委托质押额需填写整数 TRX。');
            values.set(key, String(units));
        }
        const units = (key: keyof AutoSettings) => values.get(key) ?? '0';
        for (const [low, high] of [['minimum', 'maxAmount'], ['maxAmount', 'dailyAmount'],
            ['maxCost', 'dailyCost'], ['maxFunding', 'dailyFunding']] as const) {
            if (BigInt(units(low)) > BigInt(units(high))) {
                return reject(high, inputs.get(high)!.title + '不能低于' + inputs.get(low)!.title + '。');
            }
        }
        const settings: AutoSettings = {
            target: value('target'), nodeUrl: value('nodeUrl'), minimum: units('minimum'), maxAmount: units('maxAmount'),
            dailyAmount: units('dailyAmount'), maxCost: units('maxCost'), dailyCost: units('dailyCost'),
            maxFunding: units('maxFunding'), dailyFunding: units('dailyFunding'), maxDelegate: units('maxDelegate'),
            nativePrice: units('nativePrice'), maxFeeBps: Number(units('maxFeeBps')), maxRate: Number(units('maxRate')),
            confirmations: Number(units('confirmations')), intervalMinutes: Number(units('intervalMinutes')),
            durationMinutes: mode ?? Number(units('durationMinutes')),
        };
        const result = await send({ kind: 'autoTrial', id: scope.id, settings });
        if (result?.kind === 'autoTrial' && result.trial.policy.scope.id === scope.id) autoConfirm(summary, result.trial);
    });
}

function autoConfirm(summary: Summary, trial: AutoTrial): void {
    const { policy, example } = trial;
    const { scope } = policy;
    const unattended = policy.durationMinutes === 'unattended';
    const fee = feeAsset(scope);
    const steps: Record<string, string> = { ...tronSteps, token: '转出', fund: '补充', refund: '回收' };
    page(`<section class="sheet sync auto">
        <div class="sheet-top"><button id="back" class="link">修改策略</button><span class="tag">试运行 · 2 / 2</span></div>
        <h1 tabindex="-1">核对自动归集授权</h1>
        <p>仅试运行，尚未开启。请核对来源、唯一总钱包、费用和授权期限。</p>
        <div id="preview"></div>
        <p id="trialMessage" role="status"></p>
        <button id="cancelAuto" class="link">取消并返回自动归集</button>
        <form id="form" autocomplete="off" spellcheck="false" hidden>
            <label>再次输入完整总钱包地址<input id="target" required maxlength="90"></label>
            <label>备份密码<input type="password" id="backupKey" required maxlength="512"></label>
            <label id="phraseLabel">BIP39 附加口令<input type="password" id="extraKey" maxlength="512"></label>
            ${unattended ? `<p class="note risk-note" id="storageRisk">系统密钥库将保护本机保存的归集签名密钥。设备或系统账户被入侵可能导致资金损失，请使用专用电脑。手动停止将清除自动恢复授权。</p>
            <label class="agree"><input type="checkbox" id="allowRecovery" aria-describedby="storageRisk" required>允许锁屏后继续归集，并在登录原系统账户后免钱包密码恢复归集。</label>` :
            '<p class="note">开启后无需逐笔确认。最小化或界面闲置锁定时仍会执行。手动锁定钱包、系统锁屏、休眠、退出或到期即停止，重启后需重新授权。</p>'}
        </form>
    </section>`, 'open');
    node('back').onclick = () => autoSetup(summary, scope, policy);
    node('cancelAuto').onclick = () => autoCenter(summary);
    const card = scopeInfo(scope);
    card.append(textElement('small', '来源指纹 ' + scope.binding.source_fingerprint.slice(0, 16) + '　策略版本 ' + policy.version.slice(0, 12)));
    if (trial.feeAddress) card.append(textElement('small', fee + ' 手续费账户'), textElement('code', trial.feeAddress));
    card.append(autoDetails(scope, policy), textElement('strong', unattended ?
        '无人值守 · 后台常驻，锁屏后继续归集，登录系统后自动复核并恢复' :
        policy.expires === null ? '持续运行 · 不设到期时间，锁定或退出后需重新开启' : '授权最晚至 ' + localTime(policy.expires)),
        sweepTotals([['待归集', trial.count + ' 笔'], ['合计', amount(trial.units, scope.binding.asset)],
            ['手动归集核验', trial.verified ? '通过' : '未通过']]));
    if (example) {
        if (example.merchant_id) card.append(textElement('span', merchantLabel(scope, example)));
        const unit = ['fund', 'activate', 'delegate', 'reclaim', 'refund'].includes(example.step) ? fee : scope.binding.asset;
        card.append(textElement('span', '样例首步 · ' + (steps[example.step] ?? '归集') + ' ' +
            amount(example.units, unit) + '　费用 ' + amount(example.cost, fee)));
    }
    node('preview').append(card);
    node('trialMessage').textContent = trial.message || (trial.verified ? '' : '请先完成本来源到同一总钱包的手动归集并查链确认。');
    if (!trial.verified) return;
    const fields = node<HTMLFormElement>('form');
    fields.hidden = false;
    fields.onsubmit = event => event.preventDefault();
    node('phraseLabel').hidden = !summary.usesPassphrase;
    node<HTMLInputElement>('extraKey').required = summary.usesPassphrase;
    const action = unattended ? '授权并开启无人值守归集' : '开启自动归集';
    const enable = autoSwitch(action, false, action);
    enable.id = 'enableAuto';
    const previewExpiry = policy.issuedAt + 180000;
    const deadline = policy.expires === null ? previewExpiry : Math.min(policy.expires, previewExpiry);
    fields.append(textElement('small', '本次试运行可在 ' + localTime(deadline) + ' 前授权。'), enable);
    enable.onclick = async () => {
        if (!fields.reportValidity()) return;
        const target = value('target');
        const password = value('backupKey');
        const passphrase = value('extraKey');
        node<HTMLInputElement>('backupKey').value = node<HTMLInputElement>('extraKey').value = '';
        node<HTMLInputElement>('target').value = '';
        if (target !== policy.target) return notify('总钱包地址与本次试运行不一致。');
        if (Date.now() >= deadline) return notify('授权窗口已过期，请返回策略重新试运行。');
        const result = await send({ kind: 'autoEnable', id: trial.id, target, password, passphrase });
        if (result?.kind === 'autoStatus') renderAuto(summary, result);
        else if (fields.isConnected) {
            fields.hidden = true;
            node('trialMessage').textContent = '未收到开启确认，请先返回查看运行状态。再次授权前需重新试运行。';
        }
    };
}
