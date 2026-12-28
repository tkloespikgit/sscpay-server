import type { Action, Dashboard, FeeSnapshot, Result, Scope, Summary, WalletProfile } from './contracts.js';
import { coin, icon, type IconName } from './icons.js';
import { networkPreset } from './core/network-presets.js';

type Branch = Summary['branches'][number];
type Panel = 'networkSettings' | 'manageFees' | 'targets';
type Commands = {
    page: (markup: string, state: 'open') => void;
    send: (action: Action) => Promise<Result | undefined>;
    current: () => boolean;
    busy: () => boolean;
    manual: (index: number) => void;
    notify: (message: string, success?: boolean) => void;
    history: (index: number) => void;
    scan: (index: number) => void;
    network: (index: number) => void;
    connection: (network: string) => string | undefined;
    connectionName: (network: string, url?: string) => string;
    sync: () => void;
    permissions: () => void;
    tron: () => void;
    export: () => void;
    backup: () => void;
    migrate: () => void;
    lock: () => void;
    stop: () => void;
    label: (network: string, asset: string) => string;
    amount: (units: string, asset: string) => string;
    decimal: (units: string, precision: number) => string;
    localTime: (time: number) => string;
};

declare function qrcode(version: number, correction: string): {
    addData(data: string): void;
    make(): void;
    getModuleCount(): number;
    isDark(row: number, col: number): boolean;
};

const get = <T extends HTMLElement = HTMLElement>(id: string) => document.getElementById(id) as T;
const field = (id: string) => get<HTMLInputElement>(id);
const text = <K extends keyof HTMLElementTagNameMap>(tag: K, value: string, className = '') => {
    const el = document.createElement(tag);
    el.textContent = value;
    el.className = className;
    return el;
};
function button(title: string, click: () => void, className = 'link', id = '') {
    const el = text('button', title, className);
    el.type = 'button';
    el.onclick = click;
    if (id) el.id = id;
    return el;
}
function metric(title: string, value: string) {
    const cell = document.createElement('div');
    const [amount, unit] = value.split(' ');
    const number = text('strong', amount!);
    if (unit && amount !== '—') number.append(text('span', unit));
    cell.append(text('small', title), number);
    return cell;
}
function short(value: string) {
    return value.length > 25 ? value.slice(0, 10) + '…' + value.slice(-8) : value;
}
function units(value: string, scale: number): string | null {
    const [integer, fraction = ''] = value.split('.');
    if (!integer || !/^\d+(\.\d+)?$/.test(value) || fraction.length > scale || integer.length + scale > 36) return null;
    return String(BigInt(integer + fraction.padEnd(scale, '0')));
}
function feeAsset(b: Branch) {
    return b.network.startsWith('tron-') ? 'TRX' : b.network.startsWith('ethereum-') ? 'ETH' : b.asset;
}
function time(at: number, withToday = true) {
    const date = new Date(at);
    if (date.toDateString() !== new Date().toDateString()) return date.toLocaleString('zh-CN', { hour12: false });
    return (withToday ? '今天 ' : '') + date.toLocaleTimeString('zh-CN', { hour12: false });
}

function indices(list: number[]) {
    return list.length > 1 ? '#' + list[0] + ' 等 ' + list.length + ' 个' : '#' + list[0];
}

function table(labels: string[], className: string) {
    const el = text('table', '', className);
    const head = el.createTHead().insertRow();
    for (const label of labels) head.append(text('th', label));
    return el;
}

function action(title: string, image: IconName, handle: () => void, style: string, id: string) {
    const item = button(title, handle, style, id);
    item.prepend(icon(image));
    return item;
}

function addressCard(address: string, copy: () => void) {
    const box = text('div', '', 'address-card');
    const canvas = document.createElement('canvas');
    canvas.hidden = true;
    canvas.setAttribute('aria-label', '当前地址二维码');
    const qr = button('二维码', () => {
        if (!canvas.width || canvas.hidden) {
            const code = qrcode(0, 'M');
            code.addData(address);
            code.make();
            const size = code.getModuleCount();
            canvas.width = canvas.height = (size + 8) * 5;
            const dc = canvas.getContext('2d')!;
            dc.fillStyle = 'white';
            dc.fillRect(0, 0, canvas.width, canvas.height);
            dc.fillStyle = 'black';
            for (let y = 0; y < size; y++) for (let x = 0; x < size; x++) {
                if (code.isDark(y, x)) dc.fillRect((x + 4) * 5, (y + 4) * 5, 5, 5);
            }
        }
        canvas.hidden = !canvas.hidden;
        qr.textContent = canvas.hidden ? '二维码' : '收起二维码';
    });
    box.append(text('code', address), button('复制', copy), qr, canvas);
    return box;
}

export class Workspace {
    private profile: WalletProfile;
    private stats = new Map<string, Dashboard>();
    private prices = new Map<string, { at: number; data: FeeSnapshot }>();
    private failures = new Map<string, string>();
    private area: 'wallet' | 'reports' | 'settings' = 'wallet';
    private panel: Panel | undefined;
    private selected = -1;
    private timer?: ReturnType<typeof setTimeout>;
    private scanAfter = 0;
    private fetching = false;
    private loaded = false;

    constructor(private readonly summary: Summary, private readonly ui: Commands) {
        this.profile = { name: summary.name, targets: [], lowEth: '0', lowTrx: '0', lowCapacity: 10, scanMinutes: 0 };
    }

    private title(b: Branch) { return this.ui.label(b.network, b.asset); }
    private get index() { return Math.max(this.selected, 0); }
    private get branch() { return this.summary.branches[this.index]!; }

    target(scope: Scope) {
        return this.destination(scope.binding.source_fingerprint, scope.id)?.address;
    }

    connectionChanged(network: string) {
        this.prices.delete(network);
        this.updateConfiguration();
        for (const b of this.summary.branches) {
            if (b.network === network) this.failures.delete(b.fingerprint);
        }
    }

    private destination(fingerprint: string, scope = '') {
        const rows = this.profile.targets.filter(row => row.fingerprint === fingerprint);
        return rows.find(row => row.scope === scope) ?? rows.find(row => !row.scope);
    }

    private copy(value: string) {
        const input = document.createElement('textarea');
        input.value = value;
        input.className = 'copy-buffer';
        input.readOnly = true;
        const focus = document.activeElement;
        document.body.append(input);
        input.select();
        const ok = document.execCommand('copy');
        input.remove();
        if (focus instanceof HTMLElement) focus.focus({ preventScroll: true });
        this.ui.notify(ok ? '已复制，请在粘贴后核对完整内容。' : '无法复制，请手动选择。', ok);
    }

    async initialize() {
        const profile = await this.ui.send({ kind: 'walletProfile' });
        if (!this.ui.current()) return;
        if (profile?.kind === 'walletProfile') {
            this.profile = profile.profile;
            this.loaded = true;
        }
        this.scanAfter = Date.now() + this.profile.scanMinutes * 60000;
    }

    destroy() {
        clearTimeout(this.timer);
        get('identity').replaceChildren();
        get('commands').replaceChildren();
    }

    header() {
        const name = text('strong', this.profile.name);
        name.title = this.profile.name;
        name.id = 'title';
        const walletId = text('code', this.summary.id);
        walletId.id = 'id';
        const identity = button('ID  ', () => this.copy(this.summary.id), 'wallet-id');
        identity.title = '复制钱包 ID';
        identity.append(walletId, icon('copy', 13));
        get('identity').replaceChildren(name, identity);
        const menu = document.createElement('details');
        menu.id = 'actionsMenu';
        const trigger = text('summary', '操作');
        const list = text('div', '', 'menu-items');
        const item = (title: string, image: IconName, handler: () => void, id: string, style = '') =>
            list.append(action(title, image, () => {
                menu.open = false;
                if (!this.ui.busy() || id === 'lockView' || id === 'emergency') handler();
            }, style, id));
        item('导出支付配置', 'export', this.ui.export, 'exportConfig');
        item('保存加密副本', 'download', this.ui.backup, 'copy');
        item('导出迁移备份', 'target', this.ui.migrate, 'moveOut');
        list.append(document.createElement('hr'));
        item('锁定钱包', 'lock', this.ui.lock, 'lockView');
        item('紧急停止签名', 'stop', this.ui.stop, 'emergency', 'danger');
        list.append(document.createElement('hr'));
        item('退出钱包', 'exit', () => void this.ui.send({ kind: 'quit' }), 'quitWallet');
        menu.append(trigger, list);
        menu.onkeydown = event => {
            if (event.key === 'Escape') { menu.open = false; trigger.focus(); }
        };
        menu.addEventListener('focusout', event => {
            if (event.relatedTarget instanceof Node && !menu.contains(event.relatedTarget)) menu.open = false;
        });
        const alerts = button('', () => this.alerts(), 'bell', 'bell');
        alerts.setAttribute('aria-label', '查看运行提醒');
        alerts.append(icon('bell', 21));
        get('commands').replaceChildren(alerts, menu);
        this.markAlerts();
    }

    private markAlerts() {
        const bell = get('bell');
        if (!bell) return;
        const count = this.messages().length;
        bell.title = count ? count + ' 条运行提醒' : '暂无运行提醒';
        bell.classList.toggle('has-alert', count > 0);
    }

    private low(b: Branch) {
        if (b.asset !== 'USDT') return false;
        const price = this.prices.get(b.network)?.data;
        const minimum = feeAsset(b) === 'ETH' ? this.profile.lowEth : this.profile.lowTrx;
        return price && ((price.balance !== undefined && BigInt(price.balance) < BigInt(minimum)) ||
            (price.capacity != null && price.capacity < this.profile.lowCapacity));
    }

    private messages() {
        const items: { message: string; action: () => void }[] = [];
        for (const [i, b] of this.summary.branches.entries()) {
            const d = this.stats.get(b.fingerprint);
            const add = (message: string, action = () => this.show(i)) => items.push({ message: this.title(b) + ' · ' + message, action });
            const failure = this.failures.get(b.fingerprint);
            if (failure) add(failure);
            if (d?.warning && !failure) add(d.warning);
            if (d?.reviewCount) add(d.reviewCount + ' 个地址需要复核', () => this.detail(i));
            if (d?.revocations.some(r => r.state === 'conflict')) add('委托撤销异常，请核对链上状态', () => this.ui.history(i));
            if (this.low(b)) add('专户余额或可归集笔数低于预警值', () => this.show(i, 'manageFees'));
        }
        return items;
    }

    private section(title: string, content: string, back = () => this.show()) {
        this.ui.page('<section class="sheet sync desk-sheet"><div class="sheet-top"><button type="button" class="link" id="back">‹ 返回</button>' +
            '<small id="sectionContext"></small></div><h1 tabindex="-1"></h1>' + content + '</section>', 'open');
        get('view').querySelector('h1')!.textContent = title;
        get('sectionContext').textContent = this.profile.name;
        get('back').onclick = back;
    }

    private alerts() {
        this.section('运行提醒', '<div id="alerts"></div>');
        const alerts = this.messages();
        if (!alerts.length) get('alerts').append(text('p', '暂无提醒。余额和资源预警根据最近查询结果判断。'));
        for (const item of alerts) get('alerts').append(button(item.message + '　›', item.action, 'settings-row'));
    }

    // All wallet views share one shell. Only the right-hand content scrolls.
    mount(view: HTMLElement, markup: string) {
        clearTimeout(this.timer);
        if (!get('deskContent')) {
            view.innerHTML = '<div class="panel workbench"><nav aria-label="资产导航"><div id="assetNav"></div>' +
                '<small class="nav-heading">币种</small><div id="branches"></div><div class="nav-more"></div></nav>' +
                '<div id="deskContent"></div></div>';
            get('assetNav').append(action('总览', 'grid', () => this.show(-1), 'rail', 'allAssets'));
            for (const [i, b] of this.summary.branches.entries()) {
                const entry = button(this.title(b), () => this.show(i), 'asset-tab');
                entry.prepend(coin(b));
                get('branches').append(entry);
            }
            view.querySelector('.nav-more')!.append(
                action('归集报告', 'report', () => void this.reports(), 'rail', 'runReports'),
                action('钱包设置', 'settings', () => void this.settings(), 'rail', 'preferences'));
        }
        const active = this.area === 'wallet';
        get('allAssets').setAttribute('aria-pressed', String(active && this.selected < 0));
        get('runReports').setAttribute('aria-pressed', String(this.area === 'reports'));
        get('preferences').setAttribute('aria-pressed', String(this.area === 'settings'));
        get('branches').querySelectorAll('button').forEach((entry, i) =>
            entry.setAttribute('aria-pressed', String(active && this.selected === i)));
        const content = get('deskContent');
        content.innerHTML = markup;
        content.scrollTop = 0;
    }

    show(index = this.selected, panel?: Panel) {
        const ui = this.ui;
        if (!ui.current()) return;
        this.area = 'wallet';
        this.selected = index;
        const overview = index < 0;
        const b = this.branch;
        this.panel = overview || (panel === 'manageFees' && b.asset !== 'USDT') ? undefined : panel;
        ui.page(`<section id="assetPage">
            <div class="desk-head"><div><h1 id="asset" tabindex="-1"></h1><small id="subtitle"></small></div>
                <button id="refreshStats" class="secondary">刷新</button></div>
            <div id="configuration"></div>
            <div id="assetScroll"><div id="snapshot" aria-live="polite"></div><div id="addressTools"></div></div>
            <div id="assetActions"></div></section>`, 'open');
        get('asset').textContent = overview ? '钱包总览' : this.title(b);
        if (!overview) {
            const chain = b.network.startsWith('ethereum') ? 'Ethereum' : b.network.startsWith('tron') ? 'TRON' :
                b.asset === 'BTC' ? 'Bitcoin' : 'Litecoin';
            get('subtitle').textContent = chain + ' · ' + (networkPreset(b.network)?.title ?? b.network).replace(/^.*? · /, '');
            this.configuration(b);
        }
        const refresh = get<HTMLButtonElement>('refreshStats');
        refresh.prepend(icon('refresh', 16));
        const anchor = get('snapshot');
        refresh.onclick = () => {
            if (!window.confirm('使用已设置的节点和已配对的渠道更新当前范围？查询会向服务商发送相关地址，可能消耗节点额度。')) return;
            void this.load(anchor, true);
        };
        if (this.panel) {
            get('assetScroll').innerHTML = '<div id="sheetBody"></div>';
            get('assetActions').append(button('取消', () => this.show(), 'secondary', 'back'));
            refresh.disabled = true;
            if (this.panel === 'networkSettings') ui.network(index);
            if (this.panel === 'manageFees') void this.fees();
            if (this.panel === 'targets') void this.targets();
            return;
        }
        get('assetActions').append(
            action('扫描收款地址', 'scan', () => ui.scan(index), 'primary', 'scanWallet'),
            action('手动归集', 'send', () => ui.manual(index), 'secondary', 'sweepStart'));
        if (!overview) this.addresses(b, index);
        this.paint();
        const tick = async () => {
            if (!anchor.isConnected || !ui.current()) return;
            if (!document.hidden && !ui.busy()) {
                const due = this.profile.scanMinutes > 0 && Date.now() >= this.scanAfter;
                if (due) this.scanAfter = Date.now() + this.profile.scanMinutes * 60000;
                await this.load(anchor, due);
            }
            if (anchor.isConnected) this.timer = setTimeout(tick, 30000);
        };
        void tick();
    }

    private configuration(b: Branch) {
        const tile = (label: string, image: IconName, id: Panel) => {
            const expanded = this.panel === id;
            const item = button('', () => this.show(this.index, expanded ? undefined : id), 'config-tile', id);
            const name = text('span', label, 'config-title');
            name.prepend(icon(image, 17));
            name.append(icon(expanded ? 'up' : 'arrow', 15));
            item.append(name, text('strong', '', 'config-value'));
            item.setAttribute('aria-expanded', String(expanded));
            item.setAttribute('aria-controls', 'assetScroll');
            get('configuration').append(item);
        };
        tile('节点设置', 'node', 'networkSettings');
        if (b.asset === 'USDT') tile('手续费账户', 'wallet', 'manageFees');
        tile('归集地址', 'target', 'targets');
        this.updateConfiguration();
    }

    private updateConfiguration() {
        if (this.selected < 0 || !get('configuration')) return;
        const b = this.branch;
        const url = this.ui.connection(b.network);
        const provider = this.ui.connectionName(b.network, url).replace(/ · (公共节点|密钥已加密保存)$/, '');
        const node = get('networkSettings').querySelector('strong')!;
        node.textContent = url ? provider : '尚未设置';
        node.title = node.textContent;
        const price = this.prices.get(b.network);
        if (b.asset === 'USDT') {
            const fee = get('manageFees').querySelector('strong')!;
            fee.textContent = price?.data.balance != null ? this.ui.amount(price.data.balance, feeAsset(b)) :
                feeAsset(b) + ' 专户 · 未查询';
            fee.title = price ? '查询于 ' + this.ui.localTime(price.at) : '查看专户地址和余额';
        }
        const targets = this.profile.targets.filter(t => t.fingerprint === b.fingerprint);
        const target = this.destination(b.fingerprint);
        get('targets').querySelector('strong')!.textContent = !this.loaded ? '未能读取设置' :
            targets.length > 1 || (targets.length && !target) ? '按来源设置 · ' + targets.length + ' 项' :
            target ? short(target.address) : '尚未设置';
    }

    private addresses(b: Branch, index: number) {
        get('addressTools').innerHTML = `<details id="branchDetails"><summary>收款地址与索引核对</summary>
            <div id="addresses"></div>
            <form class="lookup" id="form" autocomplete="off">
                <input type="number" id="index" min="0" max="2147483647" value="2" required aria-label="派生索引">
                <button class="secondary">按编号核对地址</button></form>
            <code id="result" aria-live="polite"></code>
            <small>编号 0、1 供恢复时核对，订单地址从 2 开始。</small>
            <details><summary>地址生成信息</summary>
            <div class="meta"><small>接收分支</small><code id="path"></code>
            <small>来源指纹</small><code id="fingerprint"></code></div></details></details>`;
        get('path').textContent = b.path + ' · ' + b.script;
        get('fingerprint').textContent = b.fingerprint;
        for (const [i, address] of b.addresses.entries()) {
            const row = document.createElement('div');
            row.append(text('small', '/' + i), address);
            get('addresses').append(row);
        }
        get('index').oninput = () => { get('result').textContent = ''; };
        get('form').onsubmit = async event => {
            event.preventDefault();
            const child = Number(field('index').value);
            const result = await this.ui.send({ kind: 'address', branch: index, index: child });
            if (result?.kind === 'address') get('result').textContent = '/' + child + '　' + result.address;
        };
    }

    private async load(anchor: HTMLElement, refresh: boolean) {
        const ui = this.ui;
        if (this.fetching) return;
        this.fetching = true;
        const button = get<HTMLButtonElement>('refreshStats');
        button.disabled = true;
        if (refresh) button.textContent = '更新中…';
        const alive = () => anchor.isConnected && ui.current();
        const query = async (action: Action) => {
            if (!alive() || ui.busy()) return;
            const response = await window.wallet.request(action);
            if (alive()) return response;
        };
        try {
            const list = this.selected === -1 ? this.summary.branches : [this.branch];
            const checked = new Set<string>();
            for (const b of list) {
                if (!alive()) break;
                const { fingerprint, network } = b;
                const next = await query({ kind: 'dashboard', fingerprint, refresh });
                if (next?.kind === 'dashboard') {
                    this.stats.set(fingerprint, next.data);
                    if (refresh) this.failures.delete(fingerprint);
                } else if (next?.kind === 'error') this.failures.set(fingerprint, next.message);
                const nodeUrl = ui.connection(network);
                if (refresh && nodeUrl && !checked.has(network)) {
                    const fee = await query({ kind: 'feeSnapshot', network, nodeUrl });
                    checked.add(network);
                    if (fee?.kind === 'feeSnapshot') this.prices.set(network, { data: fee.data, at: Date.now() });
                    if (fee?.kind === 'error') {
                        this.failures.set(fingerprint, fee.message);
                        this.prices.delete(network);
                    }
                }
            }
            if (alive()) this.paint();
        } catch {
            if (alive()) ui.notify('读取状态失败，保留上次结果。');
        } finally {
            this.fetching = false;
            if (alive()) {
                button.disabled = false;
                button.replaceChildren(icon('refresh', 16), '刷新');
            } else if (ui.current() && get('snapshot')) void this.load(get('snapshot'), false);
        }
    }


    private paint() {
        const area = get('snapshot');
        area.replaceChildren();
        this.markAlerts();
        this.updateConfiguration();
        if (!this.loaded) area.append(text('p', '本机设置未载入，请检查系统密钥库。', 'warm'));
        if (this.selected < 0) this.overview(area);
        else this.asset(area, this.branch);
    }

    private overview(area: HTMLElement) {
        const list = this.summary.branches;
        const known = [...this.stats.values()];
        const upToDate = known.filter(d => d.updated && d.complete);
        const oldest = upToDate.length ? Math.min(...upToDate.map(d => d.updated)) : 0;
        const complete = known.length === list.length && known.every(d => d.complete || !d.scopes.length);
        const total = (value: (d: Dashboard) => number, available: boolean) =>
            available ? String(known.reduce((n, d) => n + value(d), 0)) : '—';
        const scanned = complete && upToDate.length > 0;
        get('subtitle').replaceChildren(icon('clock', 14), oldest ?
            '已扫描范围更新于 ' + time(oldest) : '尚无完整的扫描结果');
        const bar = text('div', '', 'metrics');
        bar.append(metric('待归集地址', total(d => d.pendingCount, scanned) + ' 个'),
            metric('待确认地址', total(d => d.unconfirmedCount, scanned) + ' 个'),
            metric('今日已归集', total(d => d.reports.today.success, known.length === list.length && known.every(d => d.historyComplete)) + ' 笔'));
        const intro = text('div', '', 'table-heading');
        intro.append(text('h2', '币种明细'), text('small', '待归集按已确认来款统计，未扣手续费'));
        const el = table(['币种', '待归集', '今日已归集', '上次归集', '地址索引', '记录'], 'asset-table');
        const body = el.createTBody();
        for (const [i, b] of list.entries()) {
            const d = this.stats.get(b.fingerprint);
            const show = (value?: string | null) => value == null ? '—' : this.ui.amount(value, b.asset).split(' ')[0]!;
            const row = body.insertRow();
            const name = button(this.title(b), () => this.show(i), 'asset-name');
            name.prepend(coin(b));
            row.insertCell().append(name);
            row.insertCell().textContent = show(d?.pendingUnits) + (d && !d.complete && d.pendingUnits !== null ? ' *' : '');
            row.insertCell().textContent = d?.historyComplete ? show(d.reports.today.units) : '—';
            row.insertCell().textContent = d?.last ? time(d.last.at, false) : '—';
            row.insertCell().textContent = d?.last ? indices(d.last.indices) : '—';
            const history = button('', () => this.ui.history(i), 'view-history');
            history.append(icon('arrow', 16));
            history.setAttribute('aria-label', this.title(b) + ' 归集记录');
            history.id = ['sweepLog', 'litecoinLog', 'ethLog', 'evmLog', 'tronLog'][i]!;
            row.insertCell().append(history);
        }
        area.append(bar, intro, el);
        if (known.some(d => d.pendingUnits !== null && !d.complete)) {
            area.append(text('small', '* 只包含已完成扫描的部分结果，请核对更新时间。', 'warm'));
        }
    }

    private asset(area: HTMLElement, b: Branch) {
        const ui = this.ui;
        const d = this.stats.get(b.fingerprint);
        const amount = (n?: string | null) => n == null ? '—' : ui.amount(n, b.asset);
        const bar = text('div', '', 'metrics asset-metrics');
        const pending = metric('待归集金额', amount(d?.pendingUnits));
        const progress = metric('归集中', amount(d?.inFlightUnits));
        const paid = metric('今日已归集', amount(d?.historyComplete ? d.reports.today.units : null));
        const details = text('div', '', 'extra');
        details.append(text('small', d?.pendingUnits != null ? d.pendingCount + ' 个地址' : '未完成扫描'),
            button('查看明细 ›', () => this.detail(this.index), 'link', 'assetDetail'));
        pending.append(details);
        progress.append(text('small', d?.inFlightCount ? d.inFlightCount + ' 个地址待确认' : '暂无在途交易'));
        paid.append(text('small', d?.historyComplete ? d.reports.today.success + ' 笔已确认' : '待核实'));
        bar.append(pending, progress, paid);
        const intro = text('div', '', 'table-heading');
        intro.append(text('h2', '最近归集'), button('查看全部 ›', () => ui.history(this.index)));
        const warning = this.failures.get(b.fingerprint) || d?.warning;
        area.append(bar);
        if (warning || (d && !d.complete && d.scopes.length)) area.append(text('p', warning || '本轮未完成，部分地址的金额可能缺失。', 'warm'));
        area.append(intro);
        const el = table(['归集时间', '地址索引', '归集金额', '状态'], 'recent');
        const body = el.createTBody();
        for (const item of d?.recent ?? []) {
            const row = body.insertRow();
            row.insertCell().textContent = time(item.at);
            row.insertCell().textContent = indices(item.indices);
            row.insertCell().textContent = amount(item.units);
            const confirmed = text('span', '已确认', 'confirmed');
            confirmed.prepend(icon('check', 15));
            row.insertCell().append(confirmed);
        }
        if (!body.rows.length) {
            const empty = body.insertRow().insertCell();
            empty.colSpan = 4;
            empty.textContent = !d ? '正在读取本机记录…' : d.historyComplete ? '暂无本机已确认的归集记录' : '本机记录尚未核实';
            empty.className = 'empty';
        }
        area.append(el);
        const lines = text('div', '', 'facts');
        const line = (label: string, value: string, action?: HTMLButtonElement) => {
            const row = text('div', '');
            row.append(text('small', label), text('span', value));
            if (action) row.append(action);
            lines.append(row);
        };
        if (d?.reviewCount || d?.unconfirmedCount) {
            line('地址状态', d.unconfirmedCount + ' 个待确认 · ' + d.reviewCount + ' 个需复核',
                button('查看', () => this.detail(this.index)));
        }
        const snapshot = this.prices.get(b.network);
        if (snapshot && b.asset !== 'USDT') {
            const price = snapshot.data;
            if (price.rate) {
                const eth = feeAsset(b) === 'ETH';
                line(eth ? 'Gas 参考上限' : '矿工费率', eth ? ui.decimal(price.rate, 9) + ' Gwei' :
                    price.rate + (b.asset === 'BTC' ? ' sat/vB' : ' litoshi/vB'));
                if (d?.pendingUnits && d.pendingCount > 0) {
                    const cost = d.rows.filter(r => r.state === 'pending').reduce((n, r) => n + BigInt(price.rate!) *
                        BigInt(eth ? 21000 : b.asset === 'BTC' ? 42 + 68 * (r.inputCount ?? 1) : 44 + 148 * (r.inputCount ?? 1)), 0n);
                    const net = BigInt(d.pendingUnits) - cost;
                    line('逐址估算', '费用 ' + amount(String(cost)) + (net > 0n ? ' · 净到账 ' + amount(String(net)) : ' · 暂不足以覆盖费用'));
                }
            }
            line('费用查询', ui.localTime(snapshot.at) + ' · 仅供参考，签名前重新核实');
        }
        const revokes = d?.revocations ?? [];
        if (b.network.startsWith('ethereum-') && b.asset === 'USDT' && revokes.length) {
            const count = (state: string) => revokes.filter(r => r.state === state).length;
            const waiting = revokes.filter(r => r.state === 'waiting' && r.readyAt);
            const delay = waiting.length ? Math.max(0, Math.ceil((Math.min(...waiting.map(r => r.readyAt!)) + 600000 - Date.now()) / 60000)) : null;
            line('委托撤销', '待确认 ' + count('watching') + ' · 待撤销 ' + count('waiting') + ' · 处理中 ' + count('pending') +
                ' · 异常 ' + count('conflict') + (delay == null ? '' : ' · 最早约 ' + delay + ' 分钟后到时'), button('详情', () => ui.history(this.index)));
        }
        area.append(lines);
    }

    private detail(index: number) {
        const b = this.summary.branches[index]!;
        const d = this.stats.get(b.fingerprint);
        if (!d) return this.ui.notify('还没有可用的扫描结果。');
        this.section(this.title(b) + ' · 归集明细', `<div id="latest"></div><div id="coverage"></div>
            <label>地址状态<select id="filter"><option value="">所有状态</option><option value="pending">待归集</option>
            <option value="unconfirmed">待确认</option><option value="inFlight">归集中</option>
            <option value="review">需复核</option></select></label><div id="items"></div>
            <div class="desk-actions"><button class="secondary" id="more">显示更多</button>
</div>`, () => this.show(index));
        if (d.last) {
            const last = d.last;
            const box = text('div', '', 'scope');
            box.append(text('strong', '最近归集 · ' + this.ui.localTime(last.at)),
                text('span', this.ui.amount(last.units, b.asset) + '　转出手续费 ' + this.ui.amount(last.fee, feeAsset(b))),
                text('span', '地址索引 ' + last.indices.map(n => '#' + n).join('、')),
                text('code', '总钱包 ' + last.target), text('code', '交易 ' + last.txid),
                button('查看归集记录', () => this.ui.history(index)));
            get('latest').append(box);
        }
        for (const s of d.scopes) get('coverage').append(text('div', s.label + ' · ' + s.total + ' 个地址 · ' +
            this.ui.localTime(s.updated) + (s.complete ? '' : ' · 同步未完成'), 'desk-note'));
        const filter = get<HTMLSelectElement>('filter');
        let limit = 30;
        const render = () => {
            const list = d.rows.filter(r => !filter.value || filter.value === r.state);
            get('items').replaceChildren();
            if (!list.length) get('items').append(text('p', '当前扫描范围内暂无对应记录。'));
            for (const row of list.slice(0, limit)) {
                const item = text('div', '', 'scope');
                item.append(text('strong', '#' + row.index + '　' + (row.units == null ? '金额待核实' : this.ui.amount(row.units, b.asset))),
                    text('span', row.reason), text('code', row.address),
                    text('small', (row.merchant ? '商户 #' + row.merchant + ' · ' : '') + '同步 ' + this.ui.localTime(row.updated)));
                if (row.contract) item.append(text('small', '合约 ' + row.contract));
                if (row.reference) item.append(text('small', '订单引用 ' + row.reference));
                get('items').append(item);
            }
            get('more').hidden = limit >= list.length;
        };
        filter.onchange = () => { limit = 30; render(); };
        get('more').onclick = () => { limit += 30; render(); };
        render();
    }

    private async reports() {
        this.area = 'reports';
        this.section('归集记录与报告', `<label>统计期间<select id="period">
            <option value="today">今日</option><option value="day">最近 24 小时</option><option value="week">最近 7 天</option>
            <option value="month">最近 30 天</option><option value="all">本机全部记录</option></select></label>
            <p>按本机首次查到转出确认的时间统计。金额为已确认净到账，成本包括本机记录中的辅助交易费用。</p>
            <div id="reportRows"></div>`);
        const rows = get('reportRows');
        const period = get<HTMLSelectElement>('period');
        const render = () => {
            rows.replaceChildren();
            for (const [i,b] of this.summary.branches.entries()) {
                const d = this.stats.get(b.fingerprint);
                const report = d?.reports[period.value as keyof Dashboard['reports']];
                const card = text('div', '', 'scope');
                card.append(button(this.title(b) + ' · 查看记录　›', () => this.ui.history(i)));
                if (report && d?.historyComplete) {
                    const avg = report.success ? this.ui.amount(String(BigInt(report.fee) / BigInt(report.success)), feeAsset(b)) : '—';
                    card.append(text('span', '成功 ' + report.success + ' 笔 · 失败或过期 ' + report.failed + ' 笔 · 净到账 ' +
                        this.ui.amount(report.units, b.asset)), text('small', '总费用 ' + this.ui.amount(report.fee, feeAsset(b)) + ' · 每笔成功归集平均成本 ' + avg));
                }
                if (!d?.historyComplete) card.append(text('small', '记录尚未完整核实。'));
                rows.append(card);
            }
        };
        period.onchange = render;
        render();
        for (const { fingerprint } of this.summary.branches) {
            if (!rows.isConnected) return;
            const result = await this.ui.send({ kind: 'dashboard', fingerprint, refresh: false });
            if (result?.kind === 'dashboard' && rows.isConnected) this.stats.set(fingerprint, result.data);
        }
        if (rows.isConnected) render();
    }

    private async settings() {
        this.area = 'settings';
        this.ui.page(`<section class="sheet desk-sheet">
            <div class="desk-head"><div><h1 tabindex="-1">钱包设置</h1><small>管理当前钱包的显示、安全和本机偏好</small></div></div>
            <h2 class="section-label">通用</h2><div class="settings-list" id="choices"></div>
            <h2 class="section-label">连接与版本</h2><div class="settings-list" id="connections"></div>
        </section>`, 'open');
        const choices = get('choices');
        const option = (list: HTMLElement, id: string, image: IconName, title: string, description: string, handler: () => void) => {
            const entry = button('', handler, 'settings-row', id);
            const symbol = text('span', '', 'setting-icon');
            symbol.append(icon(image, 20));
            const label = text('span', title);
            label.append(text('small', description));
            const value = text('small', '');
            entry.append(symbol, label, value, icon('arrow', 17));
            list.append(entry);
            return value;
        };
        option(choices, 'basicSettings', 'sliders', '基本设置', '钱包名称和页面刷新频率',
            () => this.basic()).textContent = this.profile.name;
        const security = option(choices, 'securitySettings', 'lock', '安全与锁定', '闲置锁定、远程显示和系统托盘', () => this.security());
        const alerts = option(choices, 'warningSettings', 'bell', '通知与提醒', '桌面通知、余额和资源预警', () => this.basic(true));
        const connections = get('connections');
        option(connections, 'pairSettings', 'link', '地址与配对', '一次配对多个币种，查看渠道与同步状态', this.ui.sync);
        if (this.summary.environment === 'mainnet') {
            option(connections, 'mainnetSettings', 'shield', '主网授权', '核对本次解锁的交易权限', this.ui.permissions);
        }
        option(connections, 'about', 'info', '关于钱包', '版本信息和更新说明', () => {
            this.section('关于钱包', '<p id="version"></p><p>版本更新需要在线配对。备份密码与附加口令请分开保管。</p>', () => this.settings());
            get('version').textContent = document.querySelector('footer span')!.textContent;
        });
        const pref = await this.ui.send({ kind: 'preferences' });
        if (pref?.kind === 'preferences' && choices.isConnected) {
            security.textContent = pref.idleMinutes ? '闲置 ' + pref.idleMinutes + ' 分钟后锁定' : '手动锁定';
            alerts.textContent = !pref.notificationsAvailable ? '' : pref.notifications ? '已开启' : '已关闭';
        }
    }

    private async basic(alerts = false) {
        const preferences = alerts ? await this.ui.send({ kind: 'preferences' }) : null;
        if (alerts && preferences?.kind !== 'preferences') return;
        this.section(alerts ? '通知与提醒' : '基本设置', `<form id="profileForm" autocomplete="off">
            <div id="identityFields">
            <label>钱包名称<input id="alias" required maxlength="48"></label>
            <small>名称仅在此电脑显示，不修改原加密备份或钱包 ID。</small>
            <label>总览和币种页刷新频率<select id="scanMinutes"><option value="0">仅手动查链</option>
              <option value="5">5 分钟</option><option value="15">15 分钟</option><option value="30">30 分钟</option><option value="60">60 分钟</option></select></label>
            <p class="note">定时刷新会查询已设置的节点及配对渠道，可能消耗服务额度。</p></div>
            <div id="alertFields">
            <label class="agree"><input type="checkbox" id="notifications">允许常规桌面通知（紧急告警始终保留）</label>
            <h3>低于以下数值时提醒</h3>
            <div class="fee-fields"><label>ETH 余额<input id="lowEth" required maxlength="36" inputmode="decimal"></label>
                <label>TRX 余额<input id="lowTrx" required maxlength="36" inputmode="decimal"></label></div>
            <label>预计可归集笔数<input id="lowCapacity" type="number" min="0" max="1000000" required></label>
            <small>设为 0 可关闭该项。查询专户后检查，估算不能保证实际可归集笔数。</small></div>
            <button id="saveProfile" class="primary">保存设置</button></form>`, () => this.settings());
        get('identityFields').hidden = alerts;
        get('alertFields').hidden = !alerts;
        if (preferences?.kind === 'preferences') {
            field('notifications').checked = preferences.notifications;
            field('notifications').disabled = !preferences.notificationsAvailable;
        }
        field('alias').value = this.profile.name;
        field('lowEth').value = this.ui.decimal(this.profile.lowEth, 18);
        field('lowTrx').value = this.ui.decimal(this.profile.lowTrx, 6);
        field('lowCapacity').value = String(this.profile.lowCapacity);
        field('scanMinutes').value = String(this.profile.scanMinutes);
        get('profileForm').onsubmit = async event => {
            event.preventDefault();
            const lowEth = units(field('lowEth').value, 18);
            const lowTrx = units(field('lowTrx').value, 6);
            if (!lowEth || !lowTrx) return this.ui.notify('请使用非负数字，ETH 最多 18 位小数，TRX 最多 6 位。');
            const result = await this.ui.send({ kind: 'saveProfile', name: field('alias').value, lowEth, lowTrx,
                lowCapacity: Number(field('lowCapacity').value), scanMinutes: Number(field('scanMinutes').value) });
            if (result?.kind === 'walletProfile') {
                this.loaded = true;
                this.profile = result.profile;
                this.scanAfter = Date.now() + this.profile.scanMinutes * 60000;
                if (preferences?.kind === 'preferences' && preferences.notifications !== field('notifications').checked) {
                    const { idleMinutes, lockOnMinimize, closeToTray, allowRemoteDisplay, startup, startHidden } = preferences;
                    const saved = await this.ui.send({ kind: 'savePreferences', idleMinutes, lockOnMinimize, closeToTray,
                        allowRemoteDisplay, startup, startHidden, notifications: field('notifications').checked });
                    if (saved?.kind !== 'preferences') return;
                }
                void this.settings();
                this.ui.notify('已保存本机设置。', true);
            }
        };
    }

    private async security() {
        const pref = await this.ui.send({ kind: 'preferences' });
        if (pref?.kind !== 'preferences') return;
        this.section('安全与锁定', `<form id="securityForm">
            <label>闲置后自动锁定<select id="idleMinutes"></select></label>
            <div id="personal"></div>
            <p>界面锁定后，已授权的 ERC20 委托撤销会继续。系统锁屏、休眠或退出会暂停处理。</p>
            <p id="startupNote" class="note"></p><button class="primary" id="savePreferences">保存设置</button></form>`, () => this.settings());
        const idle = get<HTMLSelectElement>('idleMinutes');
        for (const n of [1, 5, 10, 15, 30, 0]) idle.add(new Option(n ? n + ' 分钟' : '关闭自动锁定', String(n)));
        idle.value = String(pref.idleMinutes);
        for (const [name, title] of [['lockOnMinimize', '最小化时锁定'], ['closeToTray', '关闭窗口时锁定并收到系统托盘'],
            ['allowRemoteDisplay', '允许远程显示'], ['startup', '登录系统时启动钱包'], ['startHidden', '启动后收起到系统托盘']] as const) {
            const label = text('label', '', 'agree');
            const box = document.createElement('input');
            box.id = name;
            box.type = 'checkbox';
            box.checked = pref[name];
            label.append(box, title);
            get('personal').append(label);
            if (name === 'allowRemoteDisplay') {
                const note = text('small', '保存后对本机所有钱包生效。远程软件和录屏工具可看到余额、地址及操作。助记词页面仍会请求系统保护，部分系统无法阻止截屏。请勿在共享时查看或输入助记词。', 'remote-note');
                note.id = 'remoteNote';
                box.setAttribute('aria-describedby', note.id);
                get('personal').append(note);
            }
        }
        const startup = field('startup');
        startup.disabled = !pref.startupAvailable || pref.startupRequired;
        const change = () => {
            field('startHidden').disabled = !pref.startupAvailable || !startup.checked;
            if (!startup.checked) field('startHidden').checked = false;
        };
        startup.onchange = change;
        change();
        get('startupNote').textContent = !pref.startupAvailable ? '当前安装环境不支持登录启动。' : '以上选项作用于本机应用。';
        get('securityForm').onsubmit = async event => {
            event.preventDefault();
            const result = await this.ui.send({ kind: 'savePreferences', idleMinutes: Number(idle.value),
                closeToTray: field('closeToTray').checked, lockOnMinimize: field('lockOnMinimize').checked,
                allowRemoteDisplay: field('allowRemoteDisplay').checked, notifications: pref.notifications, startup: startup.checked, startHidden: field('startHidden').checked });
            if (result?.kind === 'preferences') {
                void this.settings();
                this.ui.notify('已更新锁定和运行设置。', true);
            }
        };
    }

    private async targets() {
        const sources = await this.ui.send({ kind: 'sources' });
        if (sources?.kind !== 'sources') return;
        const branch = this.branch;
        const body = get('sheetBody');
        body.innerHTML = `<form id="targetForm" autocomplete="off" spellcheck="false">
            <h2>归集地址</h2>
            <div class="fee-fields"><label>适用范围<select id="targetSource"></select></label>
                <label>地址备注（可选）<input id="targetNote" maxlength="48"></label></div>
            <div id="storedTarget" class="scope"></div>
            <fieldset id="editTarget"><label>新的独立归集地址<input id="newTarget" maxlength="90" required></label>
            <button type="button" id="sameEth" class="link">使用 ETH 默认地址</button>
            <label>再次输入完整地址<input id="repeatTarget" maxlength="90" required></label>
            <label>备份密码<input id="targetPassword" type="password" required maxlength="512"></label>
            <label id="targetExtra">原附加口令<input id="targetPhrase" type="password" maxlength="512"></label>
            <p class="note">手动归集时预填此地址。单独设置过的收款来源优先使用自己的地址。修改时需验证钱包密码。</p>
            <button type="button" id="forgetTarget" class="link danger">删除本机设置</button></fieldset></form>`;
        const saveButton = button('核对并保存', () => get<HTMLFormElement>('targetForm').requestSubmit(), 'primary', 'saveTarget');
        get('assetActions').append(saveButton);
        const source = get<HTMLSelectElement>('targetSource');
        const show = () => {
            const { fingerprint } = branch;
            const exact = this.profile.targets.find(t => t.fingerprint === fingerprint && t.scope === source.value);
            const target = this.destination(fingerprint, source.value);
            const card = get('storedTarget');
            const last = this.stats.get(fingerprint)?.last;
            card.replaceChildren(text('strong', target ? (exact ? '当前归集地址' : '沿用币种默认地址') : '尚未设置'));
            if (target) {
                card.append(addressCard(target.address, () => this.copy(target.address)));
                if (target.note) card.append(text('small', target.note));
                card.append(text('small', last?.target === target.address ? '与最近已确认的归集目标一致。' : '转账前请核对完整地址和网络。'));
            }
            const edit = get<HTMLFieldSetElement>('editTarget');
            edit.hidden = edit.disabled = !!exact;
            field('targetNote').readOnly = !!exact;
            saveButton.textContent = exact ? '更换地址' : '核对并保存';
            saveButton.onclick = () => {
                if (edit.hidden) {
                    edit.hidden = edit.disabled = false;
                    field('targetNote').readOnly = false;
                    saveButton.textContent = '核对并保存';
                    field('newTarget').focus();
                } else get<HTMLFormElement>('targetForm').requestSubmit();
            };
            get('targetExtra').hidden = !this.summary.usesPassphrase;
            get('forgetTarget').hidden = !exact;
            for (const id of ['newTarget', 'repeatTarget', 'targetPassword', 'targetPhrase']) field(id).value = '';
            field('targetNote').value = exact?.note ?? '';
            const eth = this.destination(this.summary.branches.find(b => b.asset === 'ETH')!.fingerprint);
            get('sameEth').hidden = !eth || this.title(branch) !== 'USDT-ERC20';
            get('sameEth').onclick = () => { field('newTarget').value = eth?.address ?? ''; };
        };
        const choose = () => {
            source.replaceChildren(new Option('币种默认地址', ''));
            for (const s of sources.sources) {
                if (s.offline || s.binding.source_fingerprint !== branch.fingerprint) continue;
                source.add(new Option(s.origin === 'local' ? '本机索引 ' + s.binding.method_id :
                    s.origin + ' · 渠道 #' + s.binding.method_id + ' · ' + s.binding.owner, s.id));
            }
            show();
        };
        source.onchange = show;
        choose();
        const save = async (remove: boolean) => {
            const password = field('targetPassword').value;
            const passphrase = field('targetPhrase').value;
            const address = remove ? '' : field('newTarget').value.trim();
            const confirm = remove ? '' : field('repeatTarget').value.trim();
            if (!remove && (!address || address !== confirm)) return this.ui.notify('请再次核对两次输入的完整地址。');
            if (!password) return this.ui.notify('请输入备份密码。');
            if (remove && !window.confirm('删除该范围的地址预填设置？历史归集记录将保留。')) return;
            field('targetPassword').value = field('targetPhrase').value = '';
            const result = await this.ui.send({ kind: 'saveTarget', fingerprint: branch.fingerprint, scope: source.value,
                address, confirm, password, passphrase, note: field('targetNote').value });
            if (result?.kind === 'walletProfile') {
                this.profile = result.profile;
                this.updateConfiguration();
                show();
                this.ui.notify(remove ? '已删除此项设置。' : '归集地址已加密保存在本机。', true);
            }
        };
        get('targetForm').onsubmit = event => { event.preventDefault(); void save(false); };
        get('forgetTarget').onclick = () => save(true);
    }

    private async fees() {
        const b = this.branch;
        if (b.asset !== 'USDT') return;
        const asset = feeAsset(b);
        const tron = asset === 'TRX';
        const list = get('sheetBody');
        const reply = await this.ui.send({ kind: tron ? 'tronFeeAddress' : 'evmFeeAddress' });
        if (!list.isConnected || (reply?.kind !== 'evmFeeAddress' && reply?.kind !== 'tronFeeAddress')) return;
        list.innerHTML = '<section id="fees"><div class="table-heading"></div><div class="account-data"></div>' +
            '<h3>专户充值地址</h3></section>';
        const fees = get('fees');
        const title = fees.querySelector('.table-heading')!;
        title.append(text('h2', asset + ' 手续费专户'), button('费用记录 ›', () => this.ui.history(this.index)));
        const account = fees.querySelector('.account-data')!;
        const paint = () => {
            const price = this.prices.get(b.network);
            const d = price?.data;
            const values = text('div', '', 'metrics');
            values.append(metric('可用余额', d?.balance != null ? this.ui.amount(d.balance, asset) : '—'),
                metric('预计可归集', d?.capacity != null ? d.capacity + ' 笔' : '—'),
                tron ? metric('能量 / 带宽', d ? d.energy + '/' + d.bandwidth : '—') :
                    metric('Gas 参考上限', d?.rate ? this.ui.decimal(d.rate, 9) + ' Gwei' : '—'));
            account.replaceChildren(values);
            if (this.low(b)) account.append(text('p', '低于预警值，请核对余额和资源。', 'warm'));
            if (price) account.append(text('small', this.ui.localTime(price.at) + ' · ' + (d?.reason ?? '以签名前核验为准。')));
        };
        paint();
        fees.append(addressCard(reply.address, () => this.copy(reply.address)));
        fees.append(text('p', '仅接收当前网络的 ' + asset + '，用于 ' + this.title(b) + ' 归集。查询专户余额会把此地址发送给所选节点。'));
        if (tron) fees.append(button('质押与资源管理 ›', this.ui.tron, 'link', 'tronCenter'));
        const nodeUrl = this.ui.connection(b.network);
        get('assetActions').append(button(nodeUrl ? '查询余额' : '设置节点', async () => {
            if (!nodeUrl) return this.show(this.index, 'networkSettings');
            const result = await this.ui.send({ kind: 'feeSnapshot', network: b.network, nodeUrl });
            if (result?.kind !== 'feeSnapshot' || !list.isConnected) return;
            this.prices.set(b.network, { data: result.data, at: Date.now() });
            this.updateConfiguration();
            this.markAlerts();
            paint();
        }, 'primary', 'queryFee'));
    }
}
