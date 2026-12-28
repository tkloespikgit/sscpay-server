import type { Result, Scope, Summary, SyncAction } from './contracts.js';
import { coin, label, networkNames } from './icons.js';

type Branch = Summary['branches'][number];
type Preview = Extract<Result, { kind: 'scopePreview' | 'batchPreview' }>;
type Confirmation = Extract<Result, { kind: 'sources' | 'batchPaired' }>;
export type PairingResult = { id: string; title: string; message: string; warning: boolean };

function text<K extends keyof HTMLElementTagNameMap>(tag: K, value: string, style = '') {
    const el = document.createElement(tag);
    el.className = style;
    el.textContent = value;
    return el;
}

function asset(branch: Branch) {
    const name = text('span', '', 'pair-asset');
    name.append(coin(branch), text('strong', label(branch.network, branch.asset)));
    return name;
}

function title(scope: Scope) {
    const b = scope.binding;
    return label(b.network, b.asset) + ' · 渠道 #' + b.method_id;
}

function access(scope: Scope) {
    if (scope.binding.environment === 'testnet') return '测试网限时授权';
    return scope.timestamp === null ? '长期归集' : '仅查账';
}

export function pairingGroups(host: HTMLElement, summary: Summary, scopes: Scope[], paired: (s: Scope) => boolean,
    results: PairingResult[]) {
    const groups = new Map<string, HTMLElement>();
    const active = scopes.filter(s => s.origin !== 'local' && !s.offline && paired(s));
    const origins = new Set(active.map(s => s.origin));
    // Never prefill a destination from pasted data, a migration snapshot or an offline manifest.
    if (origins.size === 1) document.querySelector<HTMLInputElement>('#origin')!.value = active[0]!.origin;
    if (results.length) {
        const report = text('div', '', 'pair-results');
        report.id = 'pairResults';
        report.setAttribute('role', 'status');
        report.append(text('strong', results.some(r => r.warning) ? '配对结果 · 请检查下列提示' : '已配对并同步 ' + results.length + ' 个币种'));
        for (const result of results) {
            const row = text('div', '', result.warning ? 'attention' : '');
            row.append(text('b', result.title), text('span', result.message));
            report.append(row);
        }
        const form = document.querySelector<HTMLDetailsElement>('#pairForm')!;
        form.open = false;
        form.before(report);
    }
    for (const b of summary.branches) {
        const matches = (s: Scope) => s.binding.source_fingerprint === b.fingerprint;
        const rows = scopes.filter(matches);
        const current = active.filter(matches);
        const online = rows.filter(s => s.origin !== 'local' && !s.offline);
        const group = document.createElement(rows.length ? 'details' : 'div');
        group.className = 'pair-group';
        const heading = text(rows.length ? 'summary' : 'div', '', 'pair-row');
        const status = current.length ? '已配对' : online.length ? '需重新配对' : '未配对';
        const modes = [...new Set(current.map(access))].join(' / ');
        const info = modes || (rows.length ? '查看来源' : '—');
        heading.append(asset(b), text('small', networkNames[b.network]!), text('span', status, current.length ? 'tag' : ''),
            text('small', info + (rows.length > 1 ? ' · ' + rows.length + ' 个来源' : '')));
        group.append(heading);
        if (group instanceof HTMLDetailsElement) group.open = scopes.length === 1;
        groups.set(b.fingerprint, group);
        host.append(group);
    }
    return groups;
}

export function pairingReview(summary: Summary, preview: Preview, existing: Scope[]) {
    const batch = preview.kind === 'batchPreview';
    const scopes = batch ? preview.scopes : [preview.scope];
    const first = scopes[0]!;
    const b = first.binding;
    const channel = b.merchant_id === 'channel';
    const owner = (b.owner.startsWith('merchant:') ? '商户 #' : '渠道管理员 #') + b.owner.split(':')[1];
    const target = channel ? '当前和今后新增的所有已分配商户' : '订单商户 #' + b.merchant_id;
    const box = document.getElementById('scopeInfo')!;
    box.append(text('strong', first.origin, 'pair-origin'));
    const mode = first.offline ? '离线清单' : b.environment === 'testnet' ? '测试网限时授权' :
        batch ? { readonly: '仅查账', manual: '手动归集', automatic: '含自动归集权限' }[preview.mode] :
        channel ? '整个渠道 · 长期归集' : b.owner.startsWith('user:') ? '仅查账' : '商户自有渠道';
    box.append(text('div', '钱包归属　' + owner + '　·　' + target), text('strong', '配对范围　' + mode));
    for (const scope of scopes) {
        const binding = scope.binding;
        const branch = summary.branches.find(row => row.fingerprint === binding.source_fingerprint)!;
        const card = text('div', '', 'pair-review');
        const details = document.createElement('details');
        const heading = text('summary', '', 'pair-review-head');
        heading.append(asset(branch), text('span', networkNames[binding.network]!), text('span', '支付渠道 #' + binding.method_id),
            text('span', '核对公钥指纹', 'pair-key'));
        details.append(heading, text('code', '接收分支 ' + binding.path + ' · ' + binding.script + ' · 绑定 v' + binding.version),
            text('code', '公钥指纹 ' + binding.source_fingerprint));
        card.append(details);
        if (binding.contract_address) card.append(text('code', '请独立核对合约 ' + binding.contract_address));
        if (binding.owner.startsWith('merchant:') && (!batch || preview.mode === 'readonly')
            && existing.some(s => s.id === scope.id && !s.offline && s.timestamp === null)) {
            card.append(text('div', '本机已有长期归集凭证。若配对只读设备，将覆盖本机凭证，原归集授权仍在后台有效。', 'pair-risk'));
        }
        box.append(card);
    }
    if (!first.offline && b.environment === 'mainnet') {
        if (channel) box.append(text('strong', '本渠道设备配对永久有效，新配对将替换原归集设备。归集须另行在本机确认。'));
        else if (b.owner.startsWith('merchant:') && (!batch || preview.mode !== 'readonly')) {
            box.append(text('strong', '归集配对长期有效，会替换原归集设备。临时配对仅供查账。请与后台核对授权类型。'));
        }
        box.append(text('small', '首次主网配对会固定站点和保管方，移除来源后仍保留设备身份。配对不会开启本机交易权限。'));
    }
    const name = batch ? scopes.length + ' 个币种' : label(b.network, b.asset);
    const confirm = document.getElementById('confirmScope')!;
    confirm.textContent = first.offline ? '已核对，保存离线清单' :
        '确认配对 ' + name + (channel ? '（整个渠道）' : '') + ' 并同步';
    return { scopes, id: batch ? preview.id : first.id };
}

// Each round reads one page per newly paired asset. A long history must not delay the other assets.
export async function syncPaired(scopes: Scope[], response: Confirmation, progress: Pick<HTMLElement, 'isConnected' | 'textContent'>,
    send: (action: SyncAction) => Promise<Result | undefined>) {
    const results: PairingResult[] = [];
    const pending = new Map<Scope, PairingResult>();
    for (const scope of scopes) {
        const id = scope.id;
        const saved = response.sources.find(s => s.id === id);
        const result = { id, title: title(scope), message: '', warning: true };
        results.push(result);
        if (!saved || (response.kind === 'batchPaired' && !response.pairedIds.includes(id))) {
            const failure = response.kind === 'batchPaired' && response.failures.find(f => f.id === id);
            result.message = '配对未完成。' + (failure ? failure.message : '') + ' 请单独核对该渠道并重新生成配对内容。';
            continue;
        }
        pending.set(saved, result);
    }
    // Two requests per page. Leave room under the server's 60/device and 240/IP per-minute limits.
    let started = Date.now();
    for (let page = 1; pending.size; page++) {
        if (page > 1 && (page - 1) % 20 === 0) {
            while (Date.now() - started < 61000) {
                if (!progress.isConnected) return;
                progress.textContent = '历史地址较多，稍后自动继续同步。离开本页可暂停，已保存当前进度。';
                await new Promise(resolve => setTimeout(resolve, 1000));
            }
            started = Date.now();
        }
        for (const [saved, result] of pending) {
            if (!progress.isConnected) return;
            progress.textContent = '正在同步 ' + result.title + ' · 第 ' + page + ' 批，剩余 ' + pending.size + ' 个币种';
            const reply = await send({ kind: 'syncPage', id: saved.id, page: 0, refresh: true });
            if (reply?.kind !== 'addresses') {
                pending.delete(saved);
                result.message = '已完成配对，地址同步失败。请检查来源并继续同步。';
                continue;
            }
            if (reply.data.next) continue;
            pending.delete(saved);
            result.warning = false;
            result.message = access(saved) + ' · ' + reply.data.total + ' 个地址 · 已同步';
        }
    }
    return results;
}
