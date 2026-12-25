import assert from 'node:assert/strict';
import { mkdir, mkdtemp, rm } from 'node:fs/promises';
import { createRequire } from 'node:module';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { test } from 'node:test';
import { _electron, type ElectronApplication } from 'playwright-core';
import { encryptBackup, writeBackupFile } from '../src/core/backup.js';
import { newDraft } from '../src/core/wallet.js';
import { localSource } from '../src/core/local-source.js';
import { derivePublicAddress } from '../src/core/hd.js';
import type { Action, Dashboard, Result } from '../src/contracts.js';

test('workspace retains encrypted settings across view lock and renders five assets, addresses, QR and reports offline',
    { timeout: 55000 }, async t => {
    const dir = await mkdtemp(join(tmpdir(), 'sscpay-workspace-'));
    let application: ElectronApplication | undefined;
    t.after(async () => {
        try { await application?.close(); }
        finally { await rm(dir, { recursive: true, force: true }); }
    });
    const password = 'local-only-test-password';
    const file = join(dir, 'test.backup');
    const draft = newDraft({ name: '跨境收款', environment: 'testnet', passphrase: '' });
    await writeBackupFile(file, await encryptBackup(draft.payload, password));
    const app = application = await _electron.launch({
        executablePath: createRequire(import.meta.url)('electron') as string,
        args: [resolve('.'), '--user-data-dir=' + join(dir, 'profile')], timeout: 20000,
    });
    const requests = await app.evaluateHandle(({ dialog, safeStorage }, path) => {
        const calls: string[] = [];
        dialog.showOpenDialog = async () => {
            calls.push('open');
            return { canceled: false, filePaths: [path] };
        };
        const vault = new Map<string, string>();
        safeStorage.isAsyncEncryptionAvailable = async () => true;
        safeStorage.getSelectedStorageBackend = () => 'gnome_libsecret';
        safeStorage.encryptStringAsync = async data => {
            const key = 'sealed-' + vault.size;
            vault.set(key, data);
            return Buffer.from(key);
        };
        safeStorage.decryptStringAsync = async data => ({ result: vault.get(data.toString())!, shouldReEncrypt: false });
        globalThis.fetch = async () => {
            calls.push('network');
            throw new Error('unexpected node connection');
        };
        return calls;
    }, file);
    const page = await app.firstWindow();
    await page.bringToFront();
    page.setDefaultTimeout(8500);
    const errors: string[] = [];
    page.on('pageerror', error => errors.push(error.message));
    const click = (id: string) => page.locator('#' + id).click();
    const menu = async (id: string) => {
        await page.locator('#actionsMenu summary').click();
        await click(id);
    };
    const preview = async (name: string) => {
        const path = process.env.WALLET_PREVIEW_DIR;
        if (!path) return;
        await mkdir(path, { recursive: true });
        await page.locator('#notice').waitFor({ state: 'hidden' });
        await page.screenshot({ path: join(path, name + '.png'), fullPage: true, scale: 'css' });
    };
    await click('open');
    await page.locator('#password').fill(password);
    await click('submit');
    await page.locator('#refreshStats:enabled').waitFor();
    assert.equal(await page.locator('#title').textContent(), '跨境收款');
    assert.equal(await page.locator('#id').textContent(), draft.summary.id);
    assert.equal(await page.locator('.asset-table tbody tr').count(), 5);
    const positions = () => page.locator('.workbench, #allAssets, #preferences, #runReports, #actionsMenu summary')
        .evaluateAll(items => items.map(el => el.getBoundingClientRect().toJSON()));
    const frame = await positions();
    const scan = await page.locator('#scanWallet').boundingBox();
    await preview('overview');
    assert.equal(await page.locator('#pairSettings, #configuration button, #settingsMenu').count(), 0);
    assert.doesNotMatch(await page.locator('body').innerText(), /自动归集|地址与配对/);
    await page.locator('#actionsMenu > summary').click();
    assert.doesNotMatch(await page.locator('#actionsMenu').innerText(), /钱包设置|地址与配对|自动归集/);
    await page.locator('#actionsMenu > summary').click();
    const coin = async (i: number) => {
        await page.locator('#branches button').nth(i).click();
        const tiles = await page.locator('#configuration button').evaluateAll(
            items => items.map(el => el.getBoundingClientRect().width));
        assert.equal(tiles.length, i < 3 ? 2 : 3);
        assert.ok(tiles.every(w => Math.abs(w - tiles[0]!) <= 1));
        assert.equal(await page.locator('#manageFees').count(), i < 3 ? 0 : 1);
        assert.equal(await page.locator('#sweepStart').isVisible(), true);
        assert.doesNotMatch(await page.locator('body').innerText(), /自动归集|地址与配对/);
        assert.deepEqual(await positions(), frame);
        assert.deepEqual(await page.locator('#scanWallet').boundingBox(), scan);
    };
    for (const index of [0, 1, 2, 4, 3]) await coin(index);
    await page.locator('#refreshStats:enabled').waitFor();
    assert.match(await page.locator('#snapshot').innerText(), /最近归集/);
    await preview('asset');
    await click('assetDetail');
    await page.locator('#filter').selectOption('pending');
    await click('preferences');
    await page.locator('#pairSettings').waitFor();
    assert.deepEqual(await positions(), frame);
    assert.equal(await page.locator('#networkSettings, #targets, #manageFees, #feeAccounts').count(), 0);
    await preview('settings');
    await click('basicSettings');
    await page.locator('#alias').fill('门店一号');
    await click('saveProfile');
    await coin(2);
    await click('targets');
    await page.locator('#newTarget').waitFor();
    await preview('address');
    const target = '0x' + '1'.repeat(40);
    for (const id of ['newTarget', 'repeatTarget']) await page.locator('#' + id).fill(target);
    await page.locator('#targetPassword').fill(password);
    await click('saveTarget');
    await page.locator('#storedTarget').getByText('二维码', { exact: true }).click();
    await page.locator('#storedTarget canvas').waitFor();
    assert.equal(await page.locator('#targetPassword').inputValue(), '');
    await click('back');
    for (const i of [3, 4]) {
        await coin(i);
        await click('networkSettings');
        await click('tatumChoice');
        await preview('nodes-' + i);
        await click('manageFees');
        await page.locator('#fees .address-card code').waitFor();
        assert.equal(await page.locator('#fees .address-card').count(), 1);
        assert.match(await page.locator('#fees h2').innerText(), i === 3 ? /ETH/ : /TRX/);
        await preview('fees-' + i);
        await click('back');
    }
    await click('preferences');
    await click('securitySettings');
    await page.locator('#idleMinutes').selectOption('15');
    await click('savePreferences');
    await click('securitySettings');
    assert.equal(await page.locator('#idleMinutes').inputValue(), '15');
    await preview('security');
    await click('runReports');
    assert.deepEqual(await positions(), frame);
    await page.locator('#period').selectOption('month');
    assert.equal(await page.locator('#reportRows .scope').count(), 5);
    await menu('lockView');
    await page.locator('#unlockPassword').waitFor();
    assert.doesNotMatch(await page.locator('body').innerText(), /门店一号|1111111111/);
    await preview('locked');
    await page.locator('#unlockPassword').fill(password);
    await click('unlockView');
    await page.locator('#refreshStats:enabled').waitFor();
    assert.equal(await page.locator('#title').textContent(), '门店一号');
    await coin(2);
    await click('targets');
    await page.locator('#storedTarget code').waitFor();
    assert.equal(await page.locator('#storedTarget code').textContent(), target);
    assert.deepEqual(await requests.jsonValue(), ['open']);
    assert.deepEqual(errors, []);
});

test('asset view separates pending amounts, recent transfers and the last confirmed index at minimum window size',
    { timeout: 40000 }, async t => {
    const dir = await mkdtemp(join(tmpdir(), 'sscpay-stats-'));
    let application: ElectronApplication | undefined;
    t.after(async () => {
        try { await application?.close(); }
        finally { await rm(dir, { recursive: true, force: true }); }
    });
    const app = application = await _electron.launch({
        executablePath: createRequire(import.meta.url)('electron') as string,
        args: [resolve('.'), '--user-data-dir=' + join(dir, 'profile')], timeout: 20000,
    });
    const draft = newDraft({ name: '收款钱包', environment: 'testnet', passphrase: '' });
    const asset = draft.branches[3]!;
    const contract = '0x' + '1'.repeat(40);
    const target = '0x' + '2'.repeat(40);
    const scope = localSource(draft, { kind: 'scanLocal', fingerprint: asset.fingerprint, first: 2, last: 4,
        nodeUrl: '', contractAddress: contract });
    const at = Date.now() - 60000;
    const report = { success: 1, failed: 0, fee: '42000000000000', units: '30100000' };
    const data: Dashboard = {
        rows: ['20500000', '1500000'].map((units, i) => ({ index: i + 3, units, scope: scope.id, contract,
            address: derivePublicAddress(asset, i + 3), reference: '', merchant: null, state: 'pending', reason: '已确认到账', updated: at })),
        pendingUnits: '22000000', pendingCount: 2, unconfirmedCount: 0, reviewCount: 0, inFlightCount: 0, inFlightUnits: '0',
        recent: [{ at, indices: [2], units: report.units }],
        last: { at, indices: [2], automatic: true, target, txid: '0x' + 'a'.repeat(64), fee: report.fee, units: report.units },
        scopes: [{ id: scope.id, label: '本机索引 #2 – #4', total: 3, updated: at, complete: true }],
        updated: at, total: 3, checked: 3, complete: true, warning: '', revocations: [], historyComplete: true,
        reports: { today: report, day: report, week: report, month: report, all: report },
    };
    await app.evaluate(({ ipcMain }, { summary, data, fingerprint }) => {
        ipcMain.removeHandler('wallet:request');
        ipcMain.handle('wallet:request', (_event, a: Action): Result => {
            if (a.kind === 'open') return { kind: 'opened', summary };
            if (a.kind === 'networkSettings') return { kind: 'networkSettings', nodes: {} };
            if (a.kind === 'walletProfile') return { kind: 'walletProfile', profile: { name: summary.name, lowEth: '0',
                lowTrx: '0', lowCapacity: 5, scanMinutes: 0, targets: [] } };
            if (a.kind === 'dashboard' && !a.refresh && a.fingerprint === fingerprint) {
                return { kind: 'dashboard', data };
            }
            return { kind: 'cancelled' };
        });
    }, { summary: draft.summary, data, fingerprint: asset.fingerprint });
    const page = await app.firstWindow();
    page.setDefaultTimeout(8500);
    await page.bringToFront();
    await app.evaluate(({ BrowserWindow }) => BrowserWindow.getAllWindows()[0]!.setSize(820, 650));
    await page.locator('#open').click();
    await page.locator('#password').fill('offline-test-only');
    await page.locator('#submit').click();
    await page.locator('.asset-table tbody tr').nth(3).getByText('22', { exact: true }).waitFor();
    await page.locator('#branches button').nth(3).click();
    await page.locator('#snapshot').getByText('2 个地址').waitFor();
    assert.equal(await page.locator('#sweepStart').isVisible(), true);
    assert.match(await page.locator('#snapshot .recent').innerText(), /30\.1 USDT/);
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth));
    if (process.env.WALLET_PREVIEW_DIR) {
        await mkdir(process.env.WALLET_PREVIEW_DIR, { recursive: true });
        await page.screenshot({ path: join(process.env.WALLET_PREVIEW_DIR, 'asset-example.png'), fullPage: true, scale: 'css' });
    }
    await page.locator('#assetDetail').click();
    assert.match(await page.locator('#latest').innerText(), /地址索引 #2/);
    assert.match(await page.locator('#items').innerText(), /已确认到账/);
    await page.locator('#filter').selectOption('pending');
    assert.equal(await page.locator('#items .scope').count(), 2);
});
