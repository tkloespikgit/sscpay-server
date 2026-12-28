import { test } from 'node:test';
import assert from 'node:assert/strict';
import { mkdtemp, readFile, rm, writeFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { _electron, type ElectronApplication } from 'playwright-core';
import type { Action, AddressPage, EvmRecord, EvmView, Result, Scope, SweepRecord, SweepView } from '../src/contracts.js';
import type { TronRecord, TronView } from '../src/contracts.js';
import { derivePublicAddress } from '../src/core/hd.js';
import { contracts } from '../src/core/payment-config.js';
import { newDraft, restoreBackup } from '../src/core/wallet.js';
import { encryptBackup, writeBackupFile } from '../src/core/backup.js';

test('Electron: create, confirm, encrypt, inspect branches, lock and recover by file and words', { timeout: 90000 }, async t => {
    const dir = await mkdtemp(join(tmpdir(), 'sscpay-ui-'));
    let app: ElectronApplication | undefined;
    t.after(async () => {
        try { await app?.close(); }
        finally { await rm(dir, { recursive: true, force: true }); }
    });
    const application = app = await _electron.launch({
        executablePath: createRequire(import.meta.url)('electron') as string,
        args: [resolve('.'), '--user-data-dir=' + join(dir, 'profile')],
        timeout: 20000,
    });
    const file = join(dir, 'created.backup');
    const second = join(dir, 'copy.backup');
    const third = join(dir, 'restored.backup');
    const config = join(dir, 'sscpay-payment-config.json');
    // Replace only the native picker. The real UI, sandbox, encryption, disk IO and recovery run unchanged.
    await application.evaluate(({ dialog }, choices) => {
        const [first] = choices;
        dialog.showSaveDialog = async () => ({ canceled: false, filePath: choices.shift()! });
        dialog.showOpenDialog = async () => ({ canceled: false, filePaths: [first!] });
    }, [file, second, config, third]);
    const page = await application.firstWindow();
    page.setDefaultTimeout(8000);
    await page.bringToFront();
    const click = (id: string) => page.locator('#' + id).click();
    const fill = (id: string, data: string) => page.locator('#' + id).fill(data);
    const submit = () => click('submit');
    await page.locator('#new').waitFor();
    assert.equal(await page.locator('#exportConfig').count(), 0);
    assert.equal(await page.evaluate(async () => (await window.wallet.request({ kind: 'exportConfig' })).kind), 'error');
    assert.equal(page.url(), 'sscpay://wallet/');
    assert.ok(await page.evaluate(() => typeof window.wallet?.request === 'function' &&
        !('require' in window) && !('process' in window)));
    assert.ok(await page.evaluate(async () => {
        try { await fetch('https://example.invalid/'); return false; } catch { return true; }
    }));
    if (process.env.WALLET_PREVIEW_DIR) {
        await page.screenshot({ path: join(process.env.WALLET_PREVIEW_DIR, 'home.png') });
    }
    await click('networks');
    assert.equal(await page.locator('.network-sheet tbody tr').count(), 5);
    assert.deepEqual(await page.locator('.network-sheet tbody th').allTextContents(), ['BTC', 'LTC', 'ETH', 'USDT · ERC20', 'USDT · TRC20']);
    assert.equal(await page.locator('#lock').isVisible(), false);
    assert.ok(await page.evaluate(() => document.body.scrollWidth <= window.innerWidth));
    if (process.env.WALLET_PREVIEW_DIR) {
        await page.screenshot({ path: join(process.env.WALLET_PREVIEW_DIR, 'networks.png'), fullPage: true, scale: 'css' });
    }
    await click('home');
    await click('new');
    await page.locator('#name').waitFor();
    assert.equal(await page.locator('#networks').isVisible(), false);
    await fill('name', '离线测试钱包');
    await submit();
    await click('show');
    await page.waitForFunction(() => document.getElementById('show')?.textContent === '隐藏助记词');
    const words = await page.locator('#grid div').evaluateAll(nodes => nodes.map(n => n.lastChild?.textContent ?? ''));
    assert.equal(words.length, 24);
    await click('written');
    await submit();
    const positions = await page.locator('.answers label').allTextContents();
    assert.equal(positions.length, 4);
    for (const [i, label] of positions.entries()) {
        const position = Number(label.match(/\d+/)?.[0]);
        await fill('answer' + i, words[position - 1]!);
    }
    await submit();
    const password = 'local test backup 2026';
    const save = async () => {
        await fill('password', password);
        await fill('confirm', password);
        await submit();
        await page.locator('#branches').waitFor();
    };
    await save();
    const id = await page.locator('#id').innerText();
    assert.equal(id.length, 24);
    const restored = await restoreBackup(await readFile(file), password, '');
    assert.equal(restored.summary.id, id);
    const branches = page.locator('#branches button');
    assert.equal(await branches.count(), 5);
    assert.equal(await page.evaluate(async () => (await window.wallet.request({ kind: 'autoStatus' })).kind), 'error');
    assert.equal(await page.locator('#autoCenter, #automationMenu, #pairMenu, #settingsMenu').count(), 0);
    for (let i = 0; i < 5; i++) {
        await branches.nth(i).click();
        assert.equal(await page.locator('#addresses div').count(), 3);
        await page.locator('#branchDetails > summary').click();
        await fill('index', '2147483647');
        await page.locator('.lookup button').click();
        await page.locator('#result:not(:empty)').waitFor();
        assert.ok((await page.locator('#result').innerText()).startsWith('/2147483647'));
    }
    if (process.env.WALLET_PREVIEW_DIR) {
        await page.screenshot({ path: join(process.env.WALLET_PREVIEW_DIR, 'overview.png') });
    }
    await page.locator('#actionsMenu > summary').click();
    await click('copy');
    await page.getByText(/已校验加密副本/).waitFor();
    assert.ok((await readFile(file)).equals(await readFile(second)));
    await page.locator('#actionsMenu > summary').click();
    await click('exportConfig');
    assert.match(await page.locator('#submit').innerText(), /3 项配置/);
    await fill('sepolia', '0xdac17f958d2ee523a2206206994597c13d831ec7');
    await submit();
    await page.getByText(/请填写有效的 Sepolia/).waitFor();
    await fill('sepolia', '0x' + 'c'.repeat(40));
    assert.match(await page.locator('#submit').innerText(), /4 项配置/);
    await fill('shasta', 'TWCL826n2tBuoR7mp6oj5FzgitmfWSwCGZ');
    assert.match(await page.locator('#submit').innerText(), /5 项配置/);
    await submit();
    await page.getByText(/已导出 5 项/).waitFor();
    const contents = await readFile(config, 'utf8');
    assert.ok(!contents.includes(words.join(' ')) && !contents.includes(password));
    const data = JSON.parse(contents);
    assert.equal(data.environment, 'testnet');
    assert.equal(data.entries.length, 5);
    assert.ok(data.entries[4].config.extended_public_key === restored.branches[4]!.xpub);
    assert.ok(!await page.evaluate(() => document.body.innerText.includes('tpub')));
    await page.locator('#actionsMenu > summary').click();
    await click('lockView');
    await page.locator('#unlockPassword').waitFor();
    assert.equal(await page.locator('#id').count(), 0);
    assert.equal(await page.evaluate(async () => (await window.wallet.request({ kind: 'walletProfile' })).kind), 'guarded');
    await fill('unlockPassword', password + 'x');
    await click('unlockView');
    await page.getByText(/钱包密码不正确/).waitFor();
    await fill('unlockPassword', password);
    await click('unlockView');
    assert.equal(await page.locator('#id').innerText(), id);
    await page.locator('#actionsMenu > summary').click();
    await click('emergency');
    await click('open');
    await fill('password', password + 'x');
    await submit();
    await page.getByText(/恢复失败/).waitFor();
    await fill('password', password);
    await submit();
    assert.equal(await page.locator('#id').innerText(), id);
    await application.evaluate(({ powerMonitor }) => powerMonitor.emit('lock-screen'));
    await page.locator('#new').waitFor();
    assert.equal(await page.locator('#id').count(), 0);
    await click('recover');
    await fill('name', '恢复后');
    await fill('phrase', words.join(' '));
    const masked = () => page.locator('#phrase').evaluate(el => getComputedStyle(el).getPropertyValue('-webkit-text-security'));
    assert.equal(await masked(), 'disc');
    await click('showPhrase');
    assert.equal(await masked(), 'none');
    await page.evaluate(() => window.dispatchEvent(new Event('blur')));
    assert.equal(await masked(), 'disc');
    await fill('expected', id);
    await submit();
    assert.equal(await page.locator('#walletId').innerText(), id);
    await click('checked');
    await save();
    assert.equal(await page.locator('#id').innerText(), id);
    assert.equal((await restoreBackup(await readFile(third), password, '')).summary.id, id);
    await application.evaluate(({ powerMonitor }) => powerMonitor.emit('suspend'));
    await page.locator('#new').waitFor();
    assert.equal(await page.locator('#id').count(), 0);
});

test('Electron update panel shows progress, supports deferral and cancellation, and never auto-installs', async t => {
    const dir = await mkdtemp(join(tmpdir(), 'sscpay-update-ui-'));
    let app: ElectronApplication | undefined;
    t.after(async () => {
        try { await app?.close(); }
        finally { await rm(dir, { recursive: true, force: true }); }
    });
    const application = app = await _electron.launch({
        executablePath: createRequire(import.meta.url)('electron') as string, args: [resolve('.'), '--user-data-dir=' + dir],
    });
    const page = await application.firstWindow();
    page.setDefaultTimeout(5000);
    await page.locator('#open').waitFor();
    assert.equal(await page.locator('#checkUpdate').isVisible(), false);
    await application.evaluate(({ ipcMain, BrowserWindow }) => {
        const contents = BrowserWindow.getAllWindows()[0]!.webContents;
        const version = '1.2.3';
        ipcMain.removeHandler('wallet:update');
        ipcMain.handle('wallet:update', (_, action) => {
            if (action === 'check') return { phase: 'downloading', percent: 45, version };
            if (action === 'later') return { phase: 'later', version };
            if (action === 'install') return { phase: 'waiting', version };
            if (action === 'show' || action === 'cancel') return { phase: 'ready', version };
            throw new Error('unexpected command');
        });
        contents.send('wallet:update-status', { phase: 'idle' });
    });
    await page.getByRole('button', { name: '检查更新' }).click();
    await page.getByText(/正在下载 v1.2.3 · 45%/).waitFor();
    assert.equal(await page.locator('#installUpdate').isVisible(), false);
    await application.evaluate(({ BrowserWindow }) => BrowserWindow.getAllWindows()[0]!.webContents
        .send('wallet:update-status', { phase: 'ready', version: '1.2.3' }));
    await page.getByRole('button', { name: '稍后提醒' }).click();
    await page.getByRole('button', { name: '查看更新 v1.2.3' }).click();
    await page.getByRole('button', { name: '立即安装' }).click();
    await page.getByText('等待在途交易核清').waitFor();
    await page.getByRole('button', { name: '取消更新' }).click();
    await page.getByText('新版 v1.2.3 已通过验签').waitFor();
    assert.ok(await page.evaluate(() => document.body.scrollWidth <= window.innerWidth));
});

test('offline migration between separate Electron profiles requires review and produces a locked, unchanged backup', { timeout: 90000 }, async t => {
    const dir = await mkdtemp(join(tmpdir(), 'sscpay-move-'));
    let app: ElectronApplication | undefined;
    t.after(async () => {
        try { await app?.close(); }
        finally { await rm(dir, { recursive: true, force: true }); }
    });
    const original = join(dir, 'old.backup');
    const migration = join(dir, 'wallet.sscmove');
    const copy = join(dir, 'restored.backup');
    const draft = newDraft({ environment: 'testnet', name: 'Move me', passphrase: '' });
    const password = 'offline test backup';
    const transfer = 'offline test export';
    const backup = await encryptBackup(draft.payload, password);
    await writeBackupFile(original, backup);
    for (const exporting of [true, false]) {
        app = await _electron.launch({
            executablePath: createRequire(import.meta.url)('electron') as string,
            args: [resolve('.'), '--user-data-dir=' + join(dir, exporting ? 'old' : 'new')],
            timeout: 20000,
        });
        await app.evaluate(({ dialog }, files) => {
            dialog.showOpenDialog = async () => ({ canceled: false, filePaths: [files.open] });
            dialog.showSaveDialog = async () => ({ canceled: false, filePath: files.save });
            dialog.showMessageBox = async () => ({ response: 1, checkboxChecked: false });
        }, { open: exporting ? original : migration, save: exporting ? migration : copy });
        const page = await app.firstWindow();
        page.setDefaultTimeout(12000);
        await page.bringToFront();
        if (exporting) {
            await page.locator('#open').click();
            await page.locator('#password').fill(password);
            await page.locator('#submit').click();
            await page.locator('#actionsMenu > summary').click();
            await page.locator('#moveOut').click();
            await page.locator('#moveAgain').fill(transfer);
        } else await page.locator('#moveIn').click();
        await page.locator('#backupPassword').fill(password);
        await page.locator('#movePassword').fill(transfer);
        await page.locator('#submit').click();
        assert.ok((await page.locator('#moveIdentity').innerText()).includes(draft.summary.id));
        assert.match(await page.locator('#moveIdentity code').innerText(), /^[a-f0-9]{64}$/);
        if (exporting) {
            assert.match(await page.locator('#moveTitle').innerText(), /已锁定/);
        } else {
            await page.locator('#moveFinish').click();
            await assert.rejects(readFile(copy));
            await page.locator('#confirmed').check();
            await page.locator('#moveFinish').click();
            await page.getByText('已恢复钱包和记录').waitFor();
            assert.deepEqual(await readFile(copy), backup);
        }
        assert.equal(await page.evaluate(async () => (await window.wallet.request({ kind: 'sources' })).kind), 'error');
        await app.close();
        app = undefined;
    }
});

test('a separate desktop profile opens a Node-created encrypted wallet only with its BIP39 passphrase', async t => {
    const dir = await mkdtemp(join(tmpdir(), 'sscpay-restore-'));
    let app: ElectronApplication | undefined;
    t.after(async () => {
        try { await app?.close(); }
        finally { await rm(dir, { recursive: true, force: true }); }
    });
    const path = join(dir, 'fixture.backup');
    const password = 'demo-backup-2026';
    const draft = newDraft({ environment: 'mainnet', name: 'Public vector', passphrase: 'TREZOR' },
        { phrase: 'abandon '.repeat(23) + 'art', expectedId: '' });
    await writeBackupFile(path, await encryptBackup(draft.payload, password));
    app = await _electron.launch({
        executablePath: createRequire(import.meta.url)('electron') as string,
        args: [resolve('.'), '--user-data-dir=' + join(dir, 'profile')],
        timeout: 20000,
    });
    const config = join(dir, 'sscpay-payment-config.json');
    await app.evaluate(({ dialog }, files) => {
        dialog.showOpenDialog = async () => ({ canceled: false, filePaths: [files.path] });
        dialog.showSaveDialog = async () => ({ canceled: false, filePath: files.config });
    }, { path, config });
    const page = await app.firstWindow();
    page.setDefaultTimeout(8000);
    await page.locator('#open').click();
    await page.locator('#password').fill(password);
    await page.locator('#submit').click();
    await page.getByText(/恢复失败/).waitFor();
    await page.locator('summary').click();
    await page.locator('#passphrase').fill('TREZOR');
    await page.locator('summary').click();
    assert.match(await page.locator('summary').innerText(), /仍生效/);
    await page.locator('#submit').click();
    assert.equal(await page.locator('#id').innerText(), draft.summary.id);
    await page.locator('#preferences').click();
    await page.locator('#mainnetSettings').click();
    assert.match(await page.locator('#mainnetHint').innerText(), /主网签名、广播和补费均关闭/);
    assert.equal(await page.locator('#mainnetFees').count(), 0);
    assert.equal(await page.locator('#mainnetRows button').count(), 0);
    assert.equal(await page.evaluate(async () => (await window.wallet.request({ kind: 'mainnetAuthorize', id: 'a'.repeat(64),
        permissions: { auto: true, fund: true, delegate: true } })).kind), 'error');
    await page.locator('#back').click();
    for (const [i, branch] of draft.branches.entries()) {
        await page.locator('#branches button').nth(i).click();
        await page.locator('#branchDetails > summary').click();
        await page.locator('#branchDetails details summary').click();
        assert.ok((await page.locator('#path').innerText()).includes(branch.path));
        assert.equal(await page.locator('#fingerprint').innerText(), branch.fingerprint);
        const rows = await page.locator('#addresses div').allTextContents();
        assert.deepEqual(rows, branch.addresses.map((address, position) => '/' + position + address));
        if (branch.asset === 'USDT') {
            await page.locator('#manageFees').click();
            const fees = draft.mainnetFees!;
            assert.equal(await page.locator('#fees .address-card code').innerText(),
                branch.network === 'ethereum-mainnet' ? fees.feeAddress : fees.tronFeeAddress);
            await page.locator('#back').click();
        }
    }
    await page.locator('#actionsMenu > summary').click();
    await page.locator('#exportConfig').click();
    await page.getByText(/已导出 5 项/).waitFor();
    const exported = JSON.parse(await readFile(config, 'utf8'));
    const vector = JSON.parse(await readFile('test/fixtures/mainnet.json', 'utf8'));
    assert.deepEqual({ ...exported, exported_at: vector.exported_at }, vector);

    const manifest = join(dir, 'readonly.json');
    const eth = draft.branches[2]!;
    const origin = 'https://pay.example.test';
    await writeFile(manifest, JSON.stringify({
        origin, exported_at: '2026-12-18T00:00:00.000Z',
        binding: { ref: 'a'.repeat(64), version: 1, owner: 'user:42', merchant_id: '7', method_id: '12',
            environment: 'mainnet', network: eth.network, asset: eth.asset, source_fingerprint: eth.fingerprint,
            path: eth.path, script: eth.script, contract_address: null },
        items: [{ ref: 'b'.repeat(64), request_ref: 'c'.repeat(64), version: 1, index: 2, address: eth.addresses[2],
            status: 'credited', credited: true, review: false,
            evidence: [{ tx_hash: 'd'.repeat(64), position: 'native:0', units: '1000000000000000001' }] }],
    }));
    await app.evaluate(({ dialog }, file) => {
        dialog.showOpenDialog = async () => ({ canceled: false, filePaths: [file] });
    }, manifest);
    await page.locator('#preferences').click();
    await page.locator('#pairSettings').click();
    await page.locator('#origin').fill('https://other.example.test');
    await page.locator('#manifest').click();
    await page.getByText(/手动输入的站点与资料不一致/).waitFor();
    await page.locator('#origin').fill(origin);
    await page.locator('#manifest').click();
    const offline = await page.locator('#scopeInfo').innerText();
    assert.match(offline, /渠道管理员 #42.*订单商户 #7/);
    assert.match(offline, /ETH[\s\S]*Ethereum 主网[\s\S]*支付渠道 #12/);
    await page.locator('#confirmScope').click();
    await page.getByText('查看清单', { exact: true }).click();
    const records = await page.locator('#records').innerText();
    assert.ok(records.includes(eth.addresses[2]!));
    assert.match(records, /1\.000000000000000001 ETH/);
    assert.match(records, /尚未核实/);
    assert.equal(await page.locator('#refresh').isVisible(), false);
    await page.locator('#actionsMenu > summary').click();
    await page.locator('#emergency').click();
    await page.locator('#new').waitFor();
    assert.equal(await page.evaluate(async () => (await window.wallet.request({ kind: 'sources' })).kind), 'error');
    assert.equal(await page.evaluate(async () => (await window.wallet.request({ kind: 'networkSettings' })).kind), 'error');
});

test('Electron UI with stubbed IPC: network defaults follow the wallet, share Sepolia and allow one-off scans', { timeout: 60000 }, async t => {
    const dir = await mkdtemp(join(tmpdir(), 'sscpay-networks-ui-'));
    let app: ElectronApplication | undefined;
    t.after(async () => {
        try { await app?.close(); }
        finally { await rm(dir, { recursive: true, force: true }); }
    });
    const application = app = await _electron.launch({
        executablePath: createRequire(import.meta.url)('electron') as string,
        args: [resolve('.'), '--user-data-dir=' + join(dir, 'profile')], timeout: 20000,
    });
    const page = await application.firstWindow();
    page.setDefaultTimeout(8000);
    await page.bringToFront();
    const wallet = (name: string) => newDraft({ name, environment: 'testnet', passphrase: '' }).summary;
    const first = wallet('测试钱包一');
    const other = wallet('测试钱包二');
    const eth = first.branches.find(b => b.asset === 'ETH')!;
    const token = first.branches.find(b => b.asset === 'USDT' && b.network === eth.network)!;
    const btc = first.branches.find(b => b.asset === 'BTC')!;
    const rpc = 'https://ethereum-sepolia-rpc.publicnode.com';
    const explorer = 'https://bitcoin.example.test/api';
    const temporary = 'https://alternate.example.test/sepolia';
    const requests = await application.evaluateHandle(({ ipcMain }, { first, other, temporary, eth }) => {
        const nodes: Record<string, string> = {};
        const checked: string[][] = [];
        const saved: string[][] = [];
        let current: typeof first | undefined;
        ipcMain.removeHandler('wallet:request');
        ipcMain.handle('wallet:request', (_event, action: Action): Result => {
            switch (action.kind) {
                case 'open':
                    current = action.password === 'second-wallet-test' ? other : first;
                    return { kind: 'opened', summary: current };
                case 'lock':
                    current = undefined;
                    return { kind: 'locked' };
                case 'networkSettings':
                    if (current) return { kind: 'networkSettings', nodes: current === first ? nodes : {} };
                    break;
                case 'walletProfile':
                case 'dashboard': return { kind: 'cancelled' };
                case 'saveNetwork':
                    if (current !== first || !first.branches.some(b => b.network === action.network)) break;
                    saved.push([action.network, action.nodeUrl]);
                    if (action.nodeUrl) nodes[action.network] = action.nodeUrl;
                    else delete nodes[action.network];
                    return { kind: 'networkSettings', nodes };
                case 'testNetwork':
                    checked.push([action.network, action.nodeUrl]);
                    return { kind: 'networkChecked' };
                case 'scanLocal':
                    if (current === first && action.fingerprint === eth.fingerprint && action.nodeUrl === temporary) {
                        return { kind: 'error', message: '临时节点暂时不可用' };
                    }
                    break;
            }
            return { kind: 'error', message: '非预期的网络配置请求' };
        });
        return { checked, saved };
    }, { first, other, temporary, eth });
    const click = (id: string) => page.locator('#' + id).click();
    const open = async (second = false) => {
        await click('open');
        await page.locator('#password').fill(second ? 'second-wallet-test' : 'first-wallet-test');
        await click('submit');
        assert.equal(await page.locator('#id').innerText(), second ? other.id : first.id);
    };
    const network = page.locator('#connectionNetwork');
    const url = page.locator('#connectionUrl');
    const asset = page.locator('#scanAsset');
    const endpoint = page.locator('#endpoint');
    const configure = async (index: number) => {
        await page.locator('#branches button').nth(index).click();
        await click('networkSettings');
        assert.equal(await network.inputValue(), first.branches[index]!.network);
    };
    await open();
    await configure(2);
    await click('publicChoice');
    await click('usePublicNode');
    await page.locator('#notice.success').waitFor();
    assert.deepEqual(await requests.jsonValue(), { checked: [], saved: [[eth.network, rpc]] });
    await click('testNetwork');
    await page.locator('#connectionFeedback').filter({ hasText: '网络匹配' }).waitFor();
    assert.deepEqual((await requests.jsonValue()).checked, [[eth.network, rpc]]);
    await click('back');
    await configure(0);
    assert.equal(await url.isVisible(), false);
    await click('customChoice');
    assert.equal(await url.inputValue(), '');
    await url.fill(explorer);
    await click('saveNetwork');
    await page.locator('#notice.success').waitFor();
    await click('back');
    await click('scanWallet');
    await asset.selectOption(eth.fingerprint);
    assert.equal(await endpoint.inputValue(), rpc);
    assert.equal(await endpoint.isVisible(), false);
    assert.equal(await page.locator('#editConnection, #usePublicNode').count(), 0);
    await asset.selectOption(btc.fingerprint);
    assert.equal(await endpoint.inputValue(), explorer);
    await asset.selectOption(token.fingerprint);
    assert.equal(await endpoint.inputValue(), rpc);
    assert.equal(await endpoint.isVisible(), false);
    assert.equal(await page.locator('#contract').isVisible(), true);

    await page.locator('#actionsMenu > summary').click();
    await click('emergency');
    await open(true);
    await click('scanWallet');
    await asset.selectOption(other.branches.find(b => b.asset === 'ETH')!.fingerprint);
    assert.equal(await endpoint.inputValue(), '');
    assert.equal(await endpoint.isVisible(), true);
    await page.locator('#actionsMenu > summary').click();
    await click('emergency');
    await open();
    await configure(0);
    await click('customChoice');
    assert.equal(await url.inputValue(), explorer);
    await click('back');
    await configure(3);
    await click('clearNetwork');
    await page.locator('#notice.success').waitFor();
    await page.locator('#actionsMenu > summary').click();
    await click('emergency');
    await open();
    await click('scanWallet');
    await asset.selectOption(token.fingerprint);
    assert.equal(await endpoint.inputValue(), '');
    assert.equal(await endpoint.isVisible(), true);
    await asset.selectOption(eth.fingerprint);
    await endpoint.fill(temporary);
    await click('startScan');
    await page.getByText('临时节点暂时不可用', { exact: true }).waitFor();
    await asset.selectOption(btc.fingerprint);
    assert.equal(await endpoint.inputValue(), explorer);
    await asset.selectOption(eth.fingerprint);
    assert.equal(await endpoint.inputValue(), '');
    assert.deepEqual(await requests.jsonValue(), {
        checked: [[eth.network, rpc]],
        saved: [[eth.network, rpc], [btc.network, explorer], [eth.network, '']],
    });
    await requests.dispose();
});

function sweepFixture(environment: 'testnet' | 'mainnet') {
    const { summary, branches } = newDraft({ environment, name: '收款钱包', passphrase: '' });
    const btc = branches.find(b => b.asset === 'BTC')!;
    const timestamp = new Date(Date.now() + 3600_000).toISOString();
    const source: Scope = {
        id: '1'.repeat(64), origin: 'https://pay.example.test', offline: false, timestamp,
        binding: { ref: 'a'.repeat(64), version: 1, owner: 'user:42', merchant_id: '7', method_id: '12',
            environment, network: btc.network, asset: btc.asset, source_fingerprint: btc.fingerprint,
            path: btc.path, script: btc.script, contract_address: null },
    };
    const item = {
        ref: 'b'.repeat(64), request_ref: 'c'.repeat(64), version: 1, index: 2, address: btc.addresses[2]!,
        status: 'credited', credited: true, review: false,
        evidence: [{ tx_hash: 'd'.repeat(64), position: 'vout:0', units: '100000' }],
    };
    const reviewed = { ...item, ref: 'e'.repeat(64), request_ref: 'f'.repeat(64), review: true,
        index: 3, address: derivePublicAddress(btc, 3), evidence: [{ ...item.evidence[0]!, position: 'vout:1' }] };
    const reserved = { ...item, ref: '3'.repeat(64), request_ref: '4'.repeat(64),
        index: 4, address: derivePublicAddress(btc, 4), evidence: [{ ...item.evidence[0]!, position: 'vout:2' }] };
    const data: AddressPage = {
        scope: source, page: 0, next: false, total: 3, checked: 0, fresh: 0, subtotal: '0', oldest: null,
        rows: [item, reviewed, reserved].map(item => ({ item, balance: null, stale: true,
            eligible: !item.review, reserved: environment === 'testnet' && item === reserved })),
    };
    const sources = [source, { ...source, id: '2'.repeat(64), offline: true, timestamp: new Date().toISOString() }];
    return { summary, data, sources };
}

test('Electron UI with stubbed IPC: only eligible independent or paired testnet receipts reach sweep confirmation and history', { timeout: 60000 }, async t => {
    const dir = await mkdtemp(join(tmpdir(), 'sscpay-sweep-ui-'));
    let app: ElectronApplication | undefined;
    t.after(async () => {
        try { await app?.close(); }
        finally { await rm(dir, { recursive: true, force: true }); }
    });
    const application = app = await _electron.launch({
        executablePath: createRequire(import.meta.url)('electron') as string,
        args: [resolve('.'), '--user-data-dir=' + join(dir, 'profile')],
        timeout: 20000,
    });
    const page = await application.firstWindow();
    page.setDefaultTimeout(8000);
    await page.bringToFront();
    const testnet = sweepFixture('testnet');
    const mainnet = sweepFixture('mainnet');
    const item = testnet.data.rows[0]!.item;
    const target = newDraft({ environment: 'testnet', name: '总钱包', passphrase: '' }).summary.branches[0]!.addresses[0]!;
    const nodeUrl = 'https://node.example.test/api';
    const view: SweepView = {
        id: '3'.repeat(64), scope: testnet.data.scope, target, rate: 2, maxRate: 5, maxFee: '1000',
        inputs: [{ txid: item.evidence[0]!.tx_hash, vout: 0, index: item.index, address: item.address, units: '100000' }],
        total: '100000', fee: '220', output: '99780', vsize: 110, created: new Date().toISOString(),
    };
    const record: SweepRecord = { ...view, state: 'pending', txid: '4'.repeat(64), updated: view.created };
    // Keep the renderer and preload real. This process has no access to a signing request or node via IPC.
    await application.evaluate(({ ipcMain }, { testnet, mainnet, nodeUrl, view, record }) => {
        let wallet = testnet;
        const channel = { ...mainnet.data.scope, id: '5'.repeat(64), timestamp: null,
            binding: { ...mainnet.data.scope.binding, merchant_id: 'channel', ref: '6'.repeat(64) } };
        let confirmations = 0;
        ipcMain.removeHandler('wallet:request');
        ipcMain.handle('wallet:request', (_event, action: Action): Result => {
            switch (action.kind) {
                case 'open': return { kind: 'opened', summary: wallet.summary };
                case 'preferences':
                case 'walletProfile':
                case 'dashboard': return { kind: 'cancelled' };
                case 'networkSettings': return { kind: 'networkSettings', nodes: { [wallet.data.scope.binding.network]: nodeUrl } };
                case 'lock':
                    wallet = mainnet;
                    return { kind: 'locked' };
                case 'sources': return { kind: 'sources', sources: wallet.sources };
                case 'scanLocal': {
                    if (action.fingerprint !== wallet.data.scope.binding.source_fingerprint || action.first !== 2 ||
                        action.last !== 21 || action.contractAddress !== '' || action.nodeUrl !== nodeUrl) break;
                    const scope = { ...wallet.data.scope, origin: 'local', timestamp: null,
                        binding: { ...wallet.data.scope.binding, method_id: '2-21', merchant_id: 'local', owner: 'local:' + wallet.summary.id } };
                    const rows = wallet.data.rows.map(r => ({ ...r, repeat: r.eligible, item: { ...r.item, credited: false, status: 'confirmed' } }));
                    return { kind: 'addresses', data: { ...wallet.data, scope, rows } };
                }
                case 'pairPreview':
                    if (wallet !== mainnet || action.origin !== channel.origin) break;
                    return { kind: 'scopePreview', scope: channel, count: 0 };
                case 'confirmScope':
                    if (wallet !== mainnet || action.id !== channel.id) break;
                    wallet.sources = [channel];
                    return { kind: 'sources', sources: wallet.sources };
                case 'sweepHistory':
                case 'checkSweep': return { kind: 'sweepRecords', records: [{ ...record, scope: mainnet.data.scope,
                    state: action.kind === 'sweepHistory' ? 'unknown' : 'confirmed' }] };
                case 'evmHistory': return { kind: 'evmRecords', records: [], warning: '' };
                case 'tronHistory': return { kind: 'tronRecords', records: [], warning: '' };
                case 'syncPage': {
                    const scope = wallet.sources.find(s => s.id === action.id);
                    if (!scope || scope.offline === action.refresh) break;
                    if (scope.id === channel.id) {
                        const rows = wallet.data.rows.map((row, i) => ({ ...row, item: { ...row.item,
                            merchant_id: String(i + 7), assignment_id: String(i + 51) } }));
                        return { kind: 'addresses', data: { ...wallet.data, rows, scope } };
                    }
                    return { kind: 'addresses', data: { ...wallet.data, scope } };
                }
                case 'planSweep':
                    if (action.id !== view.scope.id || action.refs.length !== 1 || action.refs[0] !== testnet.data.rows[0]!.item.ref ||
                        action.target !== view.target || action.nodeUrl !== nodeUrl || action.maxRate !== String(view.maxRate) ||
                        action.maxFee !== view.maxFee) break;
                    return { kind: 'sweepPreview', plan: { ...view, nodeUrl, previous: null, expires: new Date(Date.now() + 60000).toISOString() } };
                case 'confirmSweep':
                    if (++confirmations !== 1 || action.id !== view.id || action.target !== view.target || !action.password) break;
                    return { kind: 'sweepRecords', records: [record] };
            }
            return { kind: 'error', message: '非预期的界面请求' };
        });
    }, { testnet, mainnet, nodeUrl, view, record });

    const click = (id: string) => page.locator('#' + id).click();
    const fill = (id: string, data: string) => page.locator('#' + id).fill(data);
    const open = async () => {
        await click('open');
        await fill('password', 'unused-test-password');
        await click('submit');
        await page.locator('#branches').waitFor();
    };
    const choices = page.locator('#records input[type=checkbox]');
    const readOnly = async () => {
        await page.locator('#records article').first().waitFor();
        assert.equal(await page.locator('#selection').isVisible(), false);
        assert.equal(await choices.count(), 0);
    };
    await open();
    await click('scanWallet');
    assert.equal(await page.locator('#first').inputValue(), '2');
    assert.equal(await page.locator('#last').inputValue(), '21');
    assert.equal(await page.locator('#endpoint').isVisible(), false);
    assert.equal(await page.locator('#endpoint').inputValue(), nodeUrl);
    await click('startScan');
    await page.locator('#selection').waitFor();
    assert.match(await page.locator('#scopeInfo').innerText(), /独立钱包.*收款地址编号 2-21/);
    assert.match(await page.locator('#subtotal').innerText(), /0\.001 BTC/);
    assert.match(await page.locator('#records').innerText(), /新增来款/);
    assert.equal(await choices.count(), 1);
    assert.equal(await page.locator('#history').isVisible(), false);
    await click('refresh');
    assert.ok(await page.locator('#first').isEditable() === false);
    await click('back');
    await click('preferences');
    await click('pairSettings');
    await page.locator('summary.pair-row').click();
    await page.getByText('查看清单', { exact: true }).click();
    await readOnly();
    await click('back');
    await page.locator('#pairData').waitFor();
    await click('back');
    await click('sweepStart');
    await page.locator('#manualSweep').waitFor();
    assert.equal(await page.locator('#pair, #pairData, #manifest, #origin').count(), 0);
    assert.equal(await page.getByText('查看清单', { exact: true }).count(), 0);
    assert.equal(await page.locator('#sources .scope').count(), 1);
    await page.getByText('继续同步', { exact: true }).click();
    await page.locator('#selection').waitFor();
    assert.equal(await page.locator('#records article').count(), 3);
    assert.match(await page.locator('#records').innerText(), /本机已签名占用/);
    assert.equal(await choices.count(), 1);
    assert.ok(await page.locator('#prepare').isDisabled());
    await choices.check();
    assert.match(await page.locator('#selectionHint').innerText(), /1\/5 个地址，1\/20 个输入/);
    await click('prepare');
    await fill('target', target);
    assert.equal(await page.locator('#nodeUrl').inputValue(), nodeUrl);
    assert.equal(await page.locator('#nodeUrl').isVisible(), false);
    await fill('rate', '5');
    await fill('fee', '1000');
    await click('preview');
    await page.locator('#actionTitle').waitFor();
    const preview = await page.locator('#preview').innerText();
    assert.match(preview, /渠道管理员 #42.*支付渠道 #12.*订单商户 #7/);
    assert.ok(preview.includes(target));
    assert.match(preview, /最高 5 sat\/vB · 费用上限 1000 sat/);
    assert.deepEqual(await page.locator('#preview .sweep-amounts strong').allTextContents(),
        ['0.001 BTC', '0.0000022 BTC', '0.0009978 BTC']);
    await page.locator('#preview summary').click();
    assert.ok((await page.locator('#preview details').innerText()).includes(item.address));
    await fill('target', item.address);
    await fill('backupKey', 'unused-test-password');
    await click('confirm');
    await page.getByText(/两次填写的目标不一致/).waitFor();
    assert.equal(await page.locator('#backupKey').inputValue(), '');
    await fill('target', target);
    await fill('backupKey', 'unused-test-password');
    await click('confirm');
    await page.getByRole('heading', { name: '归集记录' }).waitFor();
    const records = await page.locator('#records').innerText();
    assert.match(records, /等待确认/);
    assert.ok(records.includes(record.txid) && records.includes(target));
    await page.locator('#actionsMenu > summary').click();
    await click('emergency');
    await open();
    await click('sweepStart');
    await page.locator('#manualSweep').waitFor();
    assert.equal(await page.locator('#sources .scope').count(), 0);
    assert.equal(await page.locator('#pair, #pairData, #manifest, #origin').count(), 0);
    await click('back');
    await click('sweepLog');
    await page.getByText(/结果未知　·/).waitFor();
    assert.equal(await page.getByText('核对并重播原交易').count(), 0);
    assert.equal(await page.locator('#nodeUrl').inputValue(), nodeUrl);
    await page.getByText('重新查链', { exact: true }).click();
    await page.getByText(/已确认　·/).waitFor();
    await click('back');
    await click('tronLog');
    await page.getByRole('heading', { name: 'TRON 主网 归集记录' }).waitFor();
    await click('back');
    await click('evmLog');
    await page.getByRole('heading', { name: 'Ethereum 主网 归集记录' }).waitFor();
    await click('back');
    await click('preferences');
    await click('pairSettings');
    await page.locator('#origin').waitFor();
    assert.equal(await page.locator('#evmLog').isVisible(), true);
    assert.equal(await page.locator('#tronLog').isVisible(), true);
    await page.locator('summary.pair-row').click();
    await page.getByText('继续同步', { exact: true }).click();
    await readOnly();
    assert.match(await page.locator('#scopeInfo').innerText(), /bitcoin-mainnet/);
    assert.match(await page.locator('#scopeInfo').innerText(), /仅供核对/);
    await click('back');
    await fill('origin', mainnet.data.scope.origin);
    await fill('pairData', 'test-channel-pairing');
    await click('pair');
    const details = await page.locator('#scopeInfo').innerText();
    assert.match(details, /渠道管理员 #42.*当前和今后新增的所有已分配商户/);
    assert.match(details, /BTC[\s\S]*Bitcoin 主网[\s\S]*支付渠道 #12/);
    assert.match(details, /设备配对永久有效，新配对将替换原归集设备/);
    assert.match(details, /归集须另行在本机确认/);
    await page.getByRole('button', { name: '确认配对 BTC（整个渠道） 并同步' }).click();
    await page.getByText('已配对并同步 1 个币种').waitFor();
    await page.getByText(/设备配对 · 永久有效/).waitFor();
    await page.getByText('继续同步', { exact: true }).click();
    await readOnly();
    const channelRows = await page.locator('#records').innerText();
    assert.match(channelRows, /订单商户 #7 · 分配 #51/);
    assert.match(channelRows, /订单商户 #8 · 分配 #52/);
});

test('Electron UI: one paste and confirmation sync all five assets, only retry failed channels separately', { timeout: 60000 }, async t => {
    const dir = await mkdtemp(join(tmpdir(), 'sscpay-five-assets-'));
    let app: ElectronApplication | undefined;
    t.after(async () => {
        try { await app?.close(); }
        finally { await rm(dir, { recursive: true, force: true }); }
    });
    const application = app = await _electron.launch({
        executablePath: createRequire(import.meta.url)('electron') as string,
        args: [resolve('.'), '--user-data-dir=' + join(dir, 'profile')],
        timeout: 20000,
    });
    const page = await application.firstWindow();
    page.setDefaultTimeout(8000);
    const { summary, data } = sweepFixture('mainnet');
    const origin = data.scope.origin;
    const scopes: Scope[] = summary.branches.map((b, i) => ({
        id: String(i + 1).repeat(64), origin, offline: false, timestamp: null,
        binding: { ...data.scope.binding, ref: String(i + 1).repeat(64), network: b.network, asset: b.asset,
            path: b.path, script: b.script, source_fingerprint: b.fingerprint, method_id: String(30 + i), merchant_id: 'channel',
            contract_address: b.asset === 'USDT' ? contracts('mainnet')[b.network.startsWith('tron-') ? 'tron' : 'ethereum'] : null },
    }));
    await application.evaluate(({ ipcMain }, { summary, scopes, origin, data }) => {
        let confirmations = 0;
        const calls: string[] = [];
        ipcMain.removeHandler('wallet:request');
        ipcMain.handle('wallet:request', (_event, action: Action): Result => {
            switch (action.kind) {
                case 'open': return { kind: 'opened', summary };
                case 'networkSettings': return { kind: 'networkSettings', nodes: {} };
                case 'walletProfile':
                case 'preferences':
                case 'dashboard': return { kind: 'cancelled' };
                case 'sources': return { kind: 'sources', sources: confirmations ? scopes : [] };
                case 'pairPreview':
                    if (action.origin !== origin || action.package !== 'fixture-batch') break;
                    return { kind: 'batchPreview', id: 'a'.repeat(64), mode: 'manual', scopes };
                case 'confirmScope':
                    if (action.id !== 'a'.repeat(64)) break;
                    calls.length = 0;
                    confirmations++;
                    return { kind: 'batchPaired', sources: scopes,
                        pairedIds: scopes.filter((_, i) => confirmations === 1 || i !== 1).map(s => s.id),
                        failures: confirmations === 1 ? [] : [{ id: scopes[1]!.id, message: '配对码已过期。' }] };
                case 'syncPage': {
                    const scope = scopes.find(s => s.id === action.id);
                    if (!scope || !action.refresh || action.page !== 0) break;
                    const id = scope.binding.method_id;
                    calls.push(id);
                    if (confirmations === 2 && id === '32') return { kind: 'error', message: '连接中断' };
                    const next = id === '30' && calls.filter(v => v === id).length === 1;
                    return { kind: 'addresses', data: { ...data, scope, next, total: id === '30' && !next ? 101 : 1 } };
                }
            }
            return { kind: 'error', message: '非预期请求' };
        });
        Object.assign(globalThis, { pairingTestStatus: () => ({ confirmations, calls }) });
    }, { summary, scopes, origin, data });
    const status = () => application.evaluate(() => (globalThis as unknown as {
        pairingTestStatus(): { confirmations: number; calls: string[] };
    }).pairingTestStatus());
    const paste = () => page.locator('#pairData').evaluate((el: HTMLTextAreaElement) => {
        el.value = 'fixture-batch';
        el.dispatchEvent(new InputEvent('input', { bubbles: true, inputType: 'insertFromPaste' }));
    });
    await page.locator('#open').click();
    await page.locator('#password').fill('unused-test-password');
    await page.locator('#submit').click();
    await page.locator('#preferences').click();
    await page.locator('#pairSettings').click();
    assert.equal(await page.locator('#origin').inputValue(), '');
    assert.equal(await page.getByText('未配对', { exact: true }).count(), 5);
    await page.locator('#origin').fill(origin);
    await paste();
    await page.locator('#confirmScope').waitFor();
    assert.deepEqual(await page.locator('.pair-review .pair-asset strong').allTextContents(),
        ['BTC', 'LTC', 'ETH', 'USDT-ERC20', 'USDT-TRC20']);
    assert.equal(await page.locator('#scopeInfo').getByText(/请独立核对合约/).count(), 2);
    assert.doesNotMatch(await page.locator('body').innerText(), /fixture-batch/);
    assert.match(await page.locator('#confirmScope').innerText(), /5 个币种/);
    const firstBranch = page.locator('.pair-review').first();
    await firstBranch.locator('summary').click();
    assert.ok((await firstBranch.innerText()).includes(scopes[0]!.binding.source_fingerprint));
    assert.deepEqual(await status(), { confirmations: 0, calls: [] });
    await page.locator('#confirmScope').click();
    await page.getByText('已配对并同步 5 个币种').waitFor();
    assert.deepEqual(await status(), { confirmations: 1, calls: ['30', '31', '32', '33', '34', '30'] });
    assert.equal(await page.locator('#sources .tag').count(), 5);
    assert.match(await page.locator('#pairResults').innerText(), /101 个地址/);
    assert.equal(await page.locator('#origin').inputValue(), origin);
    await page.locator('summary.pair-row').first().click();
    await page.getByText('查看本机设备指纹', { exact: true }).first().waitFor();
    await application.evaluate(({ BrowserWindow }) => BrowserWindow.getAllWindows()[0]!.setContentSize(820, 650));
    assert.equal(await page.locator('#deskContent').evaluate(el => el.scrollWidth <= el.clientWidth), true);
    await page.locator('#pairForm > summary').click();
    await paste();
    await page.locator('#confirmScope').click();
    await page.getByText('配对结果 · 请检查下列提示').waitFor();
    assert.deepEqual(await status(), { confirmations: 2, calls: ['30', '32', '33', '34', '30'] });
    const warnings = await page.locator('#pairResults .attention').allTextContents();
    assert.equal(warnings.length, 2);
    assert.match(warnings[0]!, /LTC.*配对码已过期/);
    assert.match(warnings[1]!, /ETH.*地址同步失败/);
    assert.match(await page.locator('#pairResults').innerText(), /USDT-TRC20[\s\S]*已同步/);
});

test('Electron UI: permanent pairing permits manual mainnet authorization without starting automatic collection', async t => {
    const dir = await mkdtemp(join(tmpdir(), 'sscpay-permanent-pairing-'));
    let app: ElectronApplication | undefined;
    t.after(async () => {
        try { await app?.close(); }
        finally { await rm(dir, { recursive: true, force: true }); }
    });
    app = await _electron.launch({
        executablePath: createRequire(import.meta.url)('electron') as string,
        args: [resolve('.'), '--user-data-dir=' + join(dir, 'profile')], timeout: 20000,
    });
    const { summary, data: { scope } } = sweepFixture('mainnet');
    scope.binding.merchant_id = 'channel';
    scope.timestamp = null;
    const requests = await app.evaluateHandle(({ ipcMain }, { summary, scope }) => {
        const calls: Action[] = [];
        ipcMain.removeHandler('wallet:request');
        ipcMain.handle('wallet:request', (_event, action: Action): Result => {
            switch (action.kind) {
                case 'open': return { kind: 'opened', summary };
                case 'networkSettings': return { kind: 'networkSettings', nodes: {} };
                case 'preferences':
                case 'walletProfile':
                case 'dashboard': return { kind: 'cancelled' };
                case 'mainnetStatus': return { kind: 'mainnetStatus', available: true, fees: [], rows: [{ scope, permissions: null }] };
                case 'mainnetAuthorize':
                    calls.push(action);
                    return { kind: 'mainnetStatus', available: true, fees: [], rows: [{ scope, permissions: action.permissions }] };
                default:
                    calls.push(action);
                    return { kind: 'error', message: '非预期的主网授权请求' };
            }
        });
        return calls;
    }, { summary, scope });
    const page = await app.firstWindow();
    page.setDefaultTimeout(8000);
    await page.bringToFront();
    const click = (id: string) => page.locator('#' + id).click();
    await click('open');
    await page.locator('#password').fill('local-test-password');
    await click('submit');
    await click('preferences');
    await click('mainnetSettings');
    await page.getByText(/设备配对 · 永久有效/).waitFor();
    assert.equal(await page.locator('#mainnetRows input[type=checkbox]').count(), 0);
    await page.getByRole('switch', { name: /主网交易/ }).click();
    await page.getByText('已授权 · 点击关闭', { exact: true }).waitFor();
    await click('back');
    await page.locator('#sweepStart').waitFor();
    assert.equal(await page.locator('#autoCenter, #automationMenu, #pauseAuto, #autoDashboard').count(), 0);
    assert.doesNotMatch(await page.locator('body').innerText(), /自动归集|无人值守|持续运行/);
    assert.deepEqual(await requests.jsonValue(), [
        { kind: 'mainnetAuthorize', id: scope.id, permissions: { auto: false, fund: false, delegate: false } },
    ]);
    await requests.dispose();
});

function sepoliaFixture() {
    const setup = { environment: 'testnet', name: 'Sepolia 测试钱包', passphrase: '' } as const;
    const { summary, branches, feeAddress } = newDraft(setup);
    assert.ok(feeAddress);
    const target = newDraft(setup).branches.find(b => b.asset === 'ETH')!.addresses[0]!;
    const contract = '0x' + 'c'.repeat(40);
    function receipts(asset: 'ETH' | 'USDT'): AddressPage {
        const branch = branches.find(b => b.network === 'ethereum-sepolia' && b.asset === asset)!;
        const native = asset === 'ETH';
        const scope: Scope = {
            id: (native ? '1' : '2').repeat(64), origin: 'https://pay.example.test', offline: false,
            timestamp: new Date(Date.now() + 3600_000).toISOString(),
            binding: { ref: (native ? 'a' : 'b').repeat(64), version: 1, owner: 'user:42',
                merchant_id: native ? '7' : '8', method_id: native ? '12' : '13',
                environment: 'testnet', network: branch.network, asset, source_fingerprint: branch.fingerprint,
                path: branch.path, script: branch.script, contract_address: native ? null : contract },
        };
        return {
            scope, page: 0, next: false, total: 3, checked: 0, fresh: 0, subtotal: '0', oldest: null,
            rows: [2, 3, 4].map(index => ({
                item: { index, address: derivePublicAddress(branch, index), ref: String(index).repeat(64),
                    request_ref: String(index + 3).repeat(64), version: 1, status: 'credited', credited: true, review: index === 3,
                    evidence: [{ tx_hash: String(index).repeat(64), position: native ? 'native:0' : 'log:4',
                        units: native ? '1000000000000000001' : '5000056' }] },
                balance: null, stale: true, eligible: index === 2, reserved: index === 4,
            })),
        };
    }
    const eth = receipts('ETH');
    const token = receipts('USDT');
    const common = { created: new Date().toISOString(), feeAddress, target, contract, nonce: 0, gasLimit: 21000,
        maxFeePerGas: '2000000000', maxPriorityFeePerGas: '1000000000', maxCost: '1000000000000001',
        spent: '0', funded: '0', feeWei: '10000000000000000' };
    const source = eth.rows[0]!.item.address;
    const native: EvmView = { ...common, id: 'a'.repeat(64), scope: eth.scope, step: 'eth', source, from: source,
        units: '999958000000000001', sourceWei: '1000000000000000001', tokenUnits: '0', maxFunding: '0' };
    const fund: EvmView = { ...common, id: 'b'.repeat(64), scope: token.scope, step: 'fund', allowTopUp: true,
        source: token.rows[0]!.item.address, from: feeAddress, nonce: 7, units: '180000000000000',
        sourceWei: '0', tokenUnits: '5000056', maxFunding: '500000000000001' };
    const transfer: EvmView = { ...fund, id: 'd'.repeat(64), step: 'token', from: fund.source, nonce: 0,
        units: fund.tokenUnits, gasLimit: 90000, sourceWei: fund.units, funded: fund.units, spent: '31500000000000' };
    const sponsored: EvmView = { ...common, id: 'c'.repeat(64), scope: token.scope, step: 'token', source: fund.source,
        from: feeAddress, nonce: 6, units: fund.tokenUnits, sourceWei: '0', tokenUnits: fund.tokenUnits, maxFunding: '0',
        revokeReserve: '92000000000000', sponsor: { delegate: '0x' + '12'.repeat(20), deadline: Math.floor(Date.now() / 1000) + 900 }, gasLimit: 190000 };
    return { summary, eth, token, native, fund, transfer, sponsored, nodeUrl: 'https://rpc.example.test/sepolia' };
}

test('Electron UI with stubbed IPC: Sepolia direct sponsorship, budgets, fee address and confirmed top-up before token transfer', { timeout: 60000 }, async t => {
    const dir = await mkdtemp(join(tmpdir(), 'sscpay-sepolia-ui-'));
    let app: ElectronApplication | undefined;
    t.after(async () => {
        try { await app?.close(); }
        finally { await rm(dir, { recursive: true, force: true }); }
    });
    const application = app = await _electron.launch({
        executablePath: createRequire(import.meta.url)('electron') as string,
        args: [resolve('.'), '--user-data-dir=' + join(dir, 'profile')],
        timeout: 20000,
    });
    const page = await application.firstWindow();
    page.setDefaultTimeout(8000);
    await page.bringToFront();
    const fixture = sepoliaFixture();
    await application.evaluate(({ ipcMain }, { summary, eth, token, native, fund, transfer, sponsored, nodeUrl }) => {
        const records: EvmRecord[] = [];
        let preview: EvmView | undefined;
        const next = (view: EvmView): Result => {
            preview = view;
            return { kind: 'evmPreview', plan: { ...view, nodeUrl, previous: null, replay: null,
                expires: new Date(Date.now() + 60000).toISOString() } };
        };
        const history = (): Result => ({ kind: 'evmRecords', records, warning: '' });
        ipcMain.removeHandler('wallet:request');
        ipcMain.handle('wallet:request', (_event, action: Action): Result => {
            switch (action.kind) {
                case 'open': return { kind: 'opened', summary };
                case 'walletProfile':
                case 'dashboard': return { kind: 'cancelled' };
                case 'networkSettings': return { kind: 'networkSettings', nodes: { [eth.scope.binding.network]: nodeUrl } };
                case 'sources': return { kind: 'sources', sources: [eth.scope, token.scope] };
                case 'evmHistory': return history();
                case 'evmFeeAddress': return { kind: 'evmFeeAddress', address: fund.feeAddress };
                case 'syncPage': {
                    const data = [eth, token].find(d => d.scope.id === action.id);
                    if (!data || !action.refresh) break;
                    return { kind: 'addresses', data };
                }
                case 'evmPlan': {
                    const view = action.id === eth.scope.id ? native : action.sponsorDelegate ? sponsored : fund;
                    if (action.id !== view.scope.id || action.ref !== '2'.repeat(64) || action.nodeUrl !== nodeUrl ||
                        action.maxCost !== view.maxCost || action.maxFunding !== view.maxFunding || action.target !== view.target ||
                        action.allowTopUp !== view.allowTopUp || action.sponsorDelegate !== view.sponsor?.delegate) break;
                    return next(view);
                }
                case 'evmConfirm':
                    if (!preview || action.id !== preview.id || action.target !== preview.target || !action.password) break;
                    records.unshift({ ...preview, txid: '0x' + preview.id, state: 'pending', next: null,
                        ...(preview.sponsor ? { revocation: { state: 'watching' as const } } : {}) });
                    preview = undefined;
                    return history();
                case 'evmCheck':
                    if (action.id !== fund.id || action.nodeUrl !== nodeUrl || records[0]?.step !== 'fund') break;
                    Object.assign(records[0], { state: 'confirmed', confirmations: 72, height: 500,
                        blockHash: '0x' + 'e'.repeat(64), fee: transfer.spent, next: 'token' });
                    return history();
                case 'evmNext':
                    if (action.id !== fund.id || action.nodeUrl !== nodeUrl || records[0]?.next !== 'token') break;
                    records[0].next = null;
                    return next(transfer);
            }
            return { kind: 'error', message: '非预期的 Sepolia 界面请求' };
        });
    }, fixture);

    const { native, fund, transfer, sponsored, nodeUrl } = fixture;
    const click = (id: string) => page.locator('#' + id).click();
    const fill = (id: string, text: string) => page.locator('#' + id).fill(text);
    const button = (name: string) => page.getByRole('button', { name, exact: true });
    const confirm = async (address: string) => {
        await fill('target', address);
        await fill('backupKey', 'unused-test-password');
        await click('confirm');
    };
    await click('open');
    await fill('password', 'unused-test-password');
    await click('submit');
    await click('evmLog');
    await page.getByText(/还没有 Sepolia 归集记录/).waitFor();
    assert.equal(await page.locator('#feeAddress, #feeInfo').count(), 0);
    await click('back');
    await page.locator('#branches button').nth(3).click();
    await click('manageFees');
    assert.equal(await page.locator('#fees .address-card code').innerText(), fund.feeAddress);
    for (const plan of [native, sponsored, fund]) {
        const eth = plan.step === 'eth';
        await click('back');
        await page.locator('#branches button').nth(eth ? 2 : 3).click();
        await click('sweepStart');
        await page.locator('#manualSweep').waitFor();
        assert.equal(await page.locator('#sources .scope').count(), 1);
        await page.locator('#sources .scope').filter({ hasText: '订单商户 #' + plan.scope.binding.merchant_id })
            .getByText('继续同步', { exact: true }).click();
        const collect = button(eth ? '归集 ETH' : '归集 USDT-ERC20');
        await collect.waitFor();
        assert.equal(await collect.count(), 1);
        assert.equal(await button('已签名 · 查看 Sepolia 记录').count(), 1);
        assert.equal(await page.locator('#selection').isVisible(), false);
        await collect.click();
        await page.locator('#evmTitle').waitFor();
        const scope = await page.locator('#scopeInfo').innerText();
        assert.ok(scope.includes(plan.source));
        assert.equal(await page.locator('#fundField').isVisible(), false);
        assert.equal(await page.locator('#allowTopUp').isVisible(), false);
        assert.equal(await page.locator('#directGas').isVisible(), !eth);
        if (plan.sponsor) {
            assert.equal(await page.locator('#directGas').isChecked(), true);
            await fill('sponsorDelegate', plan.sponsor.delegate);
        } else if (!eth) {
            await page.locator('#directGas').uncheck();
            assert.equal(await page.locator('#sponsorDelegate').isVisible(), false);
            assert.ok(scope.includes(fund.feeAddress) && scope.includes(fund.contract!));
            assert.equal(await page.locator('#fundBudget').inputValue(), '0');
            assert.equal(await page.locator('#allowTopUp').isChecked(), false);
            await page.locator('#allowTopUp').check();
            await fill('fundBudget', '0.000500000000000001');
        }
        await fill('target', plan.target);
        assert.equal(await page.locator('#nodeUrl').inputValue(), nodeUrl);
        assert.equal(await page.locator('#nodeUrl').isVisible(), false);
        await fill('gasBudget', '0.100000000000000001');
        await click('preview');
        await page.getByText(/请按 ETH 输入有效额度/).waitFor();
        await fill('gasBudget', '0.001000000000000001');
        await click('preview');
        await page.locator('#confirm').waitFor();
        assert.deepEqual(await page.locator('#preview .sweep-amounts strong').allTextContents(),
            [eth ? '0.999958000000000001 ETH' : plan.sponsor ? '5.000056 USDT' : '0.00018 ETH',
                plan.sponsor ? '0.00038 ETH' : '0.000042 ETH', '0.001000000000000001 ETH']);
        const preview = await page.locator('#preview').innerText();
        assert.ok(preview.includes(plan.target) && preview.includes(plan.source));
        if (plan.sponsor) {
            assert.ok(preview.includes(plan.sponsor.delegate) && preview.includes(fund.feeAddress));
            assert.match(preview, /订单地址不收 ETH.*归集最终确认后自动撤销.*10 个地址.*10 分钟/);
            assert.ok(preview.includes('撤销预留 0.000092 ETH'));
            assert.doesNotMatch(preview, /补费上限/);
        } else if (!eth) {
            assert.ok(preview.includes(fund.feeAddress) && preview.includes('0.000500000000000001 ETH'));
            assert.match(preview, /渠道管理员 #42.*支付渠道 #13.*订单商户 #8/);
        }
        await confirm(plan.source);
        await page.getByText(/两次填写的总钱包地址不一致/).waitFor();
        assert.equal(await page.locator('#backupKey').inputValue(), '');
        await confirm(plan.target);
        await page.getByRole('heading', { name: 'Sepolia 归集记录' }).waitFor();
        assert.equal(await page.locator('#nodeUrl').inputValue(), nodeUrl);
        const latest = await page.locator('#records article').first().innerText();
        assert.ok(latest.includes('0x' + plan.id) && latest.includes('等待最终确认'));
        if (plan.sponsor) assert.match(latest, /EIP-7702 委托 · 等待归集最终确认/);
        assert.equal(await button('继续转出代币').count(), 0);
    }
    await page.locator('#records article').first().getByText('重新查链', { exact: true }).click();
    await button('继续转出代币').waitFor();
    assert.match(await page.locator('#records article').first().innerText(), /实际手续费 0\.0000315 ETH/);
    await button('继续转出代币').click();
    await page.getByRole('heading', { name: '确认 · 转出 USDT-ERC20' }).waitFor();
    assert.deepEqual(await page.locator('#preview .sweep-amounts strong').allTextContents(),
        ['5.000056 USDT', '0.00018 ETH', '0.001000000000000001 ETH']);
    const details = await page.locator('#preview').innerText();
    assert.ok(details.includes(transfer.source) && details.includes(transfer.target) && details.includes(transfer.contract!));
    assert.match(details, /此前已付手续费 0\.0000315 ETH/);
    await confirm(transfer.target);
    await page.getByRole('heading', { name: 'Sepolia 归集记录' }).waitFor();
    assert.equal(await page.locator('#records article').count(), 4);
    assert.match(await page.locator('#records article').first().innerText(), /订单商户 #8.*渠道 #13.*5\.000056 USDT/);
    assert.equal(await button('继续转出代币').count(), 0);
});

function shastaFixture() {
    const setup = { name: 'Shasta', environment: 'testnet', passphrase: 'test' } as const;
    const wallet = newDraft(setup);
    const branch = wallet.branches[4]!;
    const target = newDraft(setup).branches[4]!.addresses[0]!;
    const contract = 'TBaMsCRNTxUD6jdncyoSaLRggXJfPSYyX5';
    const timestamp = Date.now();
    const scope: Scope = {
        id: 'a'.repeat(64), origin: 'https://shop.example.test', offline: false,
        timestamp: new Date(timestamp + 3600000).toISOString(),
        binding: { ref: 'b'.repeat(64), version: 1, owner: 'user:42', merchant_id: '8', method_id: '13',
            environment: 'testnet', network: branch.network, asset: 'USDT', source_fingerprint: branch.fingerprint,
            path: branch.path, script: branch.script, contract_address: contract },
    };
    const tokenUnits = '5000056';
    const receipts: AddressPage = {
        scope, page: 0, next: false, total: 4, checked: 0, fresh: 0, subtotal: '0', oldest: null,
        rows: [2, 3, 4, 5].map(index => ({
            item: { index, address: derivePublicAddress(branch, index), ref: String(index).repeat(64),
                request_ref: String(index + 3).repeat(64), version: 1, status: 'credited', credited: index !== 5, review: index === 3,
                evidence: [{ tx_hash: String(index).repeat(64), position: 'log:4', units: tokenUnits }] },
            balance: null, stale: true, eligible: index === 2, reserved: index === 4,
        })),
    };
    const source = receipts.rows[0]!.item.address;
    const feeAddress = wallet.tronFeeAddress!;
    const fund: TronView = {
        id: 'f'.repeat(64), scope, source, feeAddress, target, contract, step: 'delegate', from: feeAddress, to: source,
        units: '1800000000', tokenUnits, sourceSun: '0', payerSun: '100000000', energy: 0, bandwidth: 0, freeBandwidth: 600,
        energyRequired: 60000, energyBudget: 72000, energyPrice: 100, bandwidthPrice: 1000, bandwidthRequired: 268,
        feeLimit: '0', cost: '268000', spent: '0', funded: '0', delegated: '0',
        maxCost: '15000001', maxFunding: '0', maxDelegate: '10000000000',
        maxBandwidth: '10000000000', allowCreate: true, waitForResources: true,
        timestamp, expiration: timestamp + 180000, heightRef: 1600,
    };
    const token: TronView = { ...fund, id: 'c'.repeat(64), step: 'token', from: source, to: target, units: tokenUnits,
        feeLimit: '7200000', cost: '0', spent: fund.cost, delegated: fund.units, bandwidthRequired: 345 };
    const refund: TronView = { ...token, id: 'd'.repeat(64), step: 'reclaim', from: feeAddress, to: source, units: fund.units,
        cost: '0', feeLimit: '0', energyBudget: 0, bandwidthRequired: 268 };
    return { summary: wallet.summary, receipts, fund, token, refund, nodeUrl: 'https://shasta.example.test' };
}

test('Electron UI with stubbed IPC: the TRX resource account checks the dedicated address and waits for settlement', { timeout: 60000 }, async t => {
    const dir = await mkdtemp(join(tmpdir(), 'sscpay-stake-ui-'));
    let app: ElectronApplication | undefined;
    t.after(async () => {
        try { await app?.close(); }
        finally { await rm(dir, { recursive: true, force: true }); }
    });
    const application = app = await _electron.launch({
        executablePath: createRequire(import.meta.url)('electron') as string,
        args: [resolve('.'), '--user-data-dir=' + join(dir, 'profile')], timeout: 20000,
    });
    const page = await application.firstWindow();
    page.setDefaultTimeout(8000);
    await page.bringToFront();
    const fixture = shastaFixture();
    await application.evaluate(({ ipcMain }, { summary, fund, nodeUrl }) => {
        const { scope, feeAddress } = fund;
        const resources = { feeAddress, active: true, sun: '100000000', energy: 21000, bandwidth: 180, freeBandwidth: 200,
            energyStaked: '60000000', bandwidthStaked: '15000000', energyAvailable: '49000000', bandwidthAvailable: '13000000',
            withdrawing: '33000000', withdrawable: '2000000', delayDays: 14, latest: null,
            capacity: { count: 7, reason: '受可委托能量限制', energyPerOrder: 156000 } };
        let step = 'stake';
        let preview = false;
        ipcMain.removeHandler('wallet:request');
        ipcMain.handle('wallet:request', (_event, action: Action): Result => {
            if ('nodeUrl' in action && action.nodeUrl !== nodeUrl) return { kind: 'error', message: '节点不一致' };
            switch (action.kind) {
                case 'open': return { kind: 'opened', summary };
                case 'walletProfile':
                case 'dashboard': return { kind: 'cancelled' };
                case 'networkSettings': return { kind: 'networkSettings', nodes: { [scope.binding.network]: nodeUrl } };
                case 'sources': return { kind: 'sources', sources: [scope] };
                case 'tronFeeAddress': return { kind: 'tronFeeAddress', address: feeAddress };
                case 'tronResources':
                    if (action.id === scope.id && !preview) return { kind: 'tronResources', resources };
                    break;
                case 'tronStakePlan': {
                    if (preview || action.step !== step || action.id !== scope.id || action.units !== '12000000' ||
                        action.maxCost !== '1000001' || action.resource !== (step === 'stake' ? 'energy' : 'bandwidth')) break;
                    preview = true;
                    return { kind: 'tronStakePreview', plan: { id: fund.id, scope, nodeUrl, feeAddress, step: action.step,
                        resource: action.resource, units: action.units, maxCost: action.maxCost, cost: '245000', delayDays: 14,
                        expires: new Date(Date.now() + 120000).toISOString() } };
                }
                case 'tronStakeCancel':
                    if (!preview) break;
                    preview = false;
                    step = 'unstake';
                    return { kind: 'cancelled' };
                case 'tronStakeConfirm':
                    if (action.id !== fund.id || step !== 'unstake' || !preview || action.feeAddress !== feeAddress ||
                        !action.password || !action.passphrase) break;
                    preview = false;
                    return { kind: 'tronResources', resources: { ...resources, latest: {
                        txid: fund.id, step: 'unstake', resource: 'bandwidth', units: '12000000', state: 'unknown' } } };
            }
            return { kind: 'error', message: '非预期的资源管理操作' };
        });
    }, fixture);
    const click = (id: string) => page.locator('#' + id).click();
    const fill = (id: string, text: string) => page.locator('#' + id).fill(text);
    await click('open');
    await fill('password', 'unused-test-password');
    await click('submit');
    await page.locator('#branches button').nth(4).click();
    await click('manageFees');
    await click('tronCenter');
    for (const step of ['stake', 'unstake']) {
        await page.getByText('7 笔', { exact: true }).waitFor();
        assert.equal(await page.locator('#trxBalance').innerText(), '100 TRX');
        assert.equal(await page.locator('#trxToggle').count(), 0);
        assert.equal(await page.locator('#stakePreview').isVisible(), false);
        await page.locator('#resourceAdmin summary').click();
        await page.locator('#stakePreview').waitFor();
        assert.equal(await page.locator('#resourceStatus code').innerText(), fixture.fund.feeAddress);
        assert.deepEqual(await page.locator('#resourceDetail dd').allTextContents(),
            ['60 TRX', '15 TRX', '49 TRX', '13 TRX', '33 TRX', '2 TRX']);
        await page.selectOption('#operation', step);
        await page.selectOption('#resource', step === 'stake' ? 'energy' : 'bandwidth');
        await fill('stakeUnits', '12');
        await fill('stakeCost', '1.000001');
        await click('stakePreview');
        await page.getByRole('heading', { name: step === 'stake' ? '质押 · 能量' : '解除质押 · 带宽', exact: true }).waitFor();
        assert.match(await page.locator('#stakeDetails').innerText(), /14 天/);
        assert.deepEqual(await page.locator('#stakeDetails .sweep-amounts strong').allTextContents(),
            ['12 TRX', '0.245 TRX', '1.000001 TRX']);
        if (step === 'stake') await click('back');
    }
    const confirm = async (payer: string) => {
        await fill('payer', payer);
        await fill('backupKey', 'unused-test-password');
        await fill('extraKey', 'unused-test-passphrase');
        await click('confirm');
    };
    await confirm(fixture.fund.source);
    await page.getByText(/专户地址不一致/).waitFor();
    for (const id of ['backupKey', 'extraKey']) assert.equal(await page.locator('#' + id).inputValue(), '');
    await confirm(fixture.fund.feeAddress);
    await page.getByText(/结果未知/).waitFor();
    assert.ok((await page.locator('#resourceStatus').innerText()).includes(fixture.fund.id));
    assert.equal(await page.locator('#stakePreview').isVisible(), false);
});

test('Electron UI with stubbed IPC: Shasta budgets, custody, replay, continue and stop for recovery', { timeout: 60000 }, async t => {
    const dir = await mkdtemp(join(tmpdir(), 'sscpay-shasta-ui-'));
    let app: ElectronApplication | undefined;
    t.after(async () => {
        try { await app?.close(); }
        finally { await rm(dir, { recursive: true, force: true }); }
    });
    const application = app = await _electron.launch({
        executablePath: createRequire(import.meta.url)('electron') as string,
        args: [resolve('.'), '--user-data-dir=' + join(dir, 'profile')],
        timeout: 20000,
    });
    const page = await application.firstWindow();
    page.setDefaultTimeout(8000);
    await page.bringToFront();
    const fixture = shastaFixture();
    await application.evaluate(({ ipcMain }, { summary, receipts, fund, token, refund, nodeUrl }) => {
        let record: TronRecord | undefined;
        let preview: TronView | undefined;
        const history = (): Result => ({ kind: 'tronRecords', records: record ? [record] : [], warning: '' });
        const next = (plan: TronView, replay: string | null = null): Result => {
            preview = plan;
            return { kind: 'tronPreview', plan: { ...plan, expires: Date.now() + 120000, nodeUrl, replay, replaces: null } };
        };
        ipcMain.removeHandler('wallet:request');
        ipcMain.handle('wallet:request', (_event, action: Action): Result => {
            if ('nodeUrl' in action && action.nodeUrl !== nodeUrl) return { kind: 'error', message: '节点不一致' };
            switch (action.kind) {
                case 'open': return { kind: 'opened', summary };
                case 'walletProfile':
                case 'dashboard': return { kind: 'cancelled' };
                case 'networkSettings': return { kind: 'networkSettings', nodes: { [receipts.scope.binding.network]: nodeUrl } };
                case 'sources': return { kind: 'sources', sources: [receipts.scope] };
                case 'tronHistory': return history();
                case 'tronFeeAddress': return { kind: 'tronFeeAddress', address: fund.feeAddress };
                case 'syncPage':
                    if (action.id !== receipts.scope.id || !action.refresh) break;
                    return { kind: 'addresses', data: receipts };
                case 'tronPlan':
                    if (action.id !== fund.scope.id || action.ref !== '2'.repeat(64) || action.target !== fund.target ||
                        action.maxCost !== fund.maxCost || action.maxFunding !== fund.maxFunding || action.maxDelegate !== fund.maxDelegate ||
                        action.maxBandwidth !== fund.maxBandwidth || action.allowCreate !== true || action.waitForResources !== true) break;
                    return next(fund);
                case 'tronConfirm':
                    if (!preview || preview.id !== action.id || action.target !== fund.target || !action.password || !action.passphrase) break;
                    record = { ...preview, txid: preview.id, state: 'unknown', next: false, retry: true, cleanup: false };
                    preview = undefined;
                    return history();
                case 'tronCancel':
                    preview = undefined;
                    return { kind: 'cancelled' };
                case 'tronCheck':
                    if (action.id !== record?.id) break;
                    Object.assign(record, { state: 'confirmed', confirmations: 25, height: 1700, blockHash: 'e'.repeat(64),
                        fee: fund.cost, netUsed: 268, energyUsed: 0, next: true, retry: false, cleanup: true });
                    return history();
                case 'tronRetry':
                    if (record?.retry && record.id === action.id) return next(fund, record.txid);
                    break;
                case 'tronNext':
                    if (record?.next && record.id === action.id) return next(token);
                    break;
                case 'tronCleanup':
                    if (record?.cleanup && record.id === action.id) return next(refund);
                    break;
            }
            return { kind: 'error', message: '非预期的 Shasta 界面请求' };
        });
    }, fixture);
    const { fund, nodeUrl } = fixture;
    const click = (id: string) => page.locator('#' + id).click();
    const fill = (id: string, text: string) => page.locator('#' + id).fill(text);
    const button = (name: string) => page.getByRole('button', { name, exact: true });
    await click('open');
    await fill('password', 'unused-test-password');
    await click('submit');
    await click('tronLog');
    await page.getByText(/还没有 Shasta 归集记录/).waitFor();
    assert.equal(await page.locator('#feeAddress, #feeInfo').count(), 0);
    await click('back');
    await page.locator('#branches button').nth(4).click();
    await click('manageFees');
    assert.equal(await page.locator('#fees .address-card code').innerText(), fund.feeAddress);
    await click('back');
    await click('sweepStart');
    await button('继续同步').click();
    const collect = button('归集 USDT-TRC20');
    await collect.waitFor();
    assert.equal(await collect.count(), 1);
    assert.equal(await button('已签名 · 查看 Shasta 记录').count(), 1);
    assert.equal(await page.locator('#selection').isVisible(), false);
    await collect.click();
    await page.locator('#costBudget').waitFor();
    const scope = await page.locator('#scopeInfo').innerText();
    assert.ok(scope.includes(fund.source) && scope.includes(fund.feeAddress) && scope.includes(fund.contract));
    assert.match(scope, /渠道管理员 #42.*支付渠道 #13.*订单商户 #8/);
    assert.equal(await page.locator('#costBudget').inputValue(), '3');
    assert.equal(await page.locator('#fundBudget,#delegateBudget,#bandwidthBudget,#allowCreate,#waitForResources').count(), 0);
    await fill('target', fund.target);
    assert.equal(await page.locator('#nodeUrl').inputValue(), nodeUrl);
    assert.equal(await page.locator('#nodeUrl').isVisible(), false);
    for (const [id, bad, good, message] of [
        ['costBudget', '200.000001', '15.000001', '手续费上限须'],
    ] as const) {
        await fill(id, bad);
        await click('preview');
        assert.ok((await page.locator('#notice').innerText()).includes(message));
        await fill(id, good);
    }
    await click('preview');
    await page.getByRole('heading', { name: '确认 · 委托能量' }).waitFor();
    assert.deepEqual(await page.locator('#preview .sweep-amounts strong').allTextContents(),
        ['1800 TRX', '0.268 TRX', '15.000001 TRX']);
    await page.locator('#preview summary').click();
    assert.match(await page.locator('#preview').innerText(), /60000 \/ 72000/);
    assert.equal(await page.evaluate(() => document.body.scrollWidth <= window.innerWidth), true);
    const confirm = async (address: string) => {
        await fill('target', address);
        await fill('backupKey', 'unused-test-password');
        await fill('extraKey', 'unused-test-passphrase');
        await click('confirm');
    };
    await confirm(fund.source);
    await page.getByText(/两次填写的总钱包地址不一致/).waitFor();
    for (const id of ['backupKey', 'extraKey']) assert.equal(await page.locator('#' + id).inputValue(), '');
    await confirm(fund.target);
    await button('核对并重播原交易').click();
    await page.getByRole('heading', { name: '重播原交易 · 委托能量' }).waitFor();
    assert.ok((await page.locator('#preview').innerText()).includes(fund.id));
    await click('back');
    await button('重新查链').click();
    await button('继续归集').waitFor();
    assert.match(await page.locator('#records article').innerText(), /实际费用 0\.268 TRX/);
    await button('继续归集').click();
    await page.getByRole('heading', { name: '确认 · 转出 USDT-TRC20' }).waitFor();
    assert.deepEqual(await page.locator('#preview .sweep-amounts strong').allTextContents(),
        ['5.000056 USDT', '0 TRX', '15.000001 TRX']);
    assert.ok((await page.locator('#preview').innerText()).includes(fund.target));
    await click('back');
    await button('停止归集并核对回收').click();
    await page.getByRole('heading', { name: '确认 · 收回能量委托' }).waitFor();
    const info = await page.locator('#preview').innerText();
    assert.ok(info.includes(fund.source) && info.includes(fund.feeAddress) && info.includes(fund.target));
});
