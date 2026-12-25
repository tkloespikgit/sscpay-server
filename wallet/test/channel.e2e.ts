import assert from 'node:assert/strict';
import { cp, mkdtemp, readFile, rm, symlink, writeFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import test from 'node:test';
import { _electron, type ElectronApplication } from 'playwright-core';
import type { Action, Result } from '../src/contracts.js';
import { networkPreset } from '../src/core/network-presets.js';
import { newDraft } from '../src/core/wallet.js';

const { releaseUi, releaseUiFiles } = await import(new URL('../../scripts/release.mjs', import.meta.url).href);
const coins = ['BTC', 'LTC', 'ETH', 'USDT · ERC20', 'USDT · TRC20'];

for (const channel of ['candidate', 'dev', 'main']) test('Electron channel UI: ' + channel + ' shows one environment throughout', {
    timeout: 60000,
}, async t => {
    const main = channel === 'main';
    const environment = main ? 'mainnet' : 'testnet';
    const dir = await mkdtemp(join(tmpdir(), 'sscpay-channel-'));
    let app: ElectronApplication | undefined;
    t.after(async () => {
        try { await app?.close(); }
        finally { await rm(dir, { recursive: true, force: true }); }
    });

    // Run the real sandboxed window and preload from a disposable, channel-stamped tree.
    const root = join(dir, 'wallet');
    await cp('dist/src', join(root, 'dist/src'), { recursive: true });
    await cp('ui', join(root, 'ui'), { recursive: true });
    await cp('package.json', join(root, 'package.json'));
    await symlink(resolve('node_modules'), join(root, 'node_modules'), 'junction');
    const { version } = JSON.parse(await readFile('package.json', 'utf8'));
    for (const file of releaseUiFiles) {
        const source = await readFile(file, 'utf8');
        await writeFile(join(root, file), releaseUi(file, source, version, channel !== 'candidate', channel));
    }
    app = await _electron.launch({
        executablePath: createRequire(import.meta.url)('electron') as string,
        args: [root, '--user-data-dir=' + join(dir, 'profile')], timeout: 20000,
    });
    const page = await app.firstWindow();
    page.setDefaultTimeout(8000);
    await page.bringToFront();
    const { summary } = newDraft({ environment, name: '渠道检查', passphrase: '' });
    // Only public branch data enters the app. No signing, file pickers or network connections.
    const requests = await app.evaluateHandle(({ ipcMain }, wallet) => {
        const actions: string[][] = [];
        ipcMain.removeHandler('wallet:display');
        ipcMain.handle('wallet:display', (_event, kind: string): Result => {
            if (kind === 'protectSensitive') return { kind: 'protected' };
            if (kind === 'finishSensitive') return { kind: 'protectionRestored' };
            throw new Error('Unexpected display request');
        });
        ipcMain.removeHandler('wallet:request');
        ipcMain.handle('wallet:request', (_event, action: Action): Result => {
            switch (action.kind) {
                case 'create':
                case 'recover':
                    actions.push([action.kind, action.setup.environment]);
                    return { kind: 'draft', summary: wallet, positions: [0, 1, 2, 3] };
                case 'lock': return { kind: 'locked' };
                case 'open': return { kind: 'opened', summary: wallet };
                case 'walletProfile': return { kind: 'walletProfile', profile: { name: wallet.name, targets: [],
                    lowCapacity: 0, lowEth: '0', lowTrx: '0', scanMinutes: 0 } };
                case 'preferences':
                case 'dashboard': return { kind: 'cancelled' };
                case 'networkSettings': return { kind: 'networkSettings', nodes: {} };
                default:
                    actions.push([action.kind]);
                    return { kind: 'error', message: '非预期的钱包操作' };
            }
        });
        return actions;
    }, summary);
    const click = (id: string) => page.locator('#' + id).click();
    const checkEnvironment = async () => {
        const text = await page.locator('body').innerText();
        assert.doesNotMatch(text, main ? /测试币|测试钱包|测试网|Sepolia|Shasta|Testnet/i : /主网|正式网络|正式钱包|mainnet/i);
        assert.match(text, main ? /主网/ : /测试币/);
    };
    await page.locator('#new').waitFor();
    assert.equal(await page.locator('html').getAttribute('data-channel'), main ? 'main' : 'dev');
    assert.deepEqual(await page.locator('.chips span').allTextContents(), coins);
    assert.equal(await page.locator('#networks').innerText(), '支持的币种');
    await checkEnvironment();
    await click('networks');
    await checkEnvironment();
    assert.deepEqual(await page.locator('tbody th').allTextContents(), coins);
    assert.deepEqual(await page.locator('tbody tr td:first-of-type').allTextContents(), main
        ? ['比特币主网', '莱特币主网', '以太坊主网', '以太坊主网', '波场主网']
        : ['Bitcoin Testnet3', 'Litecoin Testnet', 'Sepolia', 'Sepolia', 'Shasta']);
    await click('home');

    for (const button of ['new', 'recover']) {
        await click(button);
        await page.locator('#name').waitFor();
        await checkEnvironment();
        assert.equal(await page.locator('input[name=env]').count(), 0);
        await page.locator('#name').fill('渠道检查');
        if (button === 'recover') await page.locator('#phrase').fill('mock recovery input');
        await click('submit');
        await page.locator(button === 'new' ? '#grid' : '#checks').waitFor();
        await checkEnvironment();
        if (button === 'recover') assert.equal(await page.locator('#checks code').count(), 5);
        await click('back');
    }
    await click('open');
    await checkEnvironment();
    await page.locator('#password').fill('unused-test-password');
    await click('submit');
    await page.locator('#branches').waitFor();
    const branches = page.locator('#branches button');
    assert.equal(await branches.count(), 5);
    assert.equal(await page.locator('#actionsMenu #settingsMenu').count(), 0);
    assert.equal(await page.locator('#networkSettings, #manageFees, #targets, #mainnetSettings, #sync').count(), 0);
    const dimensions = () => page.locator('#deskContent').evaluate(el => {
        const { width, height } = el.getBoundingClientRect();
        return [width, height];
    });
    const overview = await dimensions();
    const checkManualOnly = async () => {
        assert.equal(await page.locator('#autoCenter, #autoRows, #autoDashboard, #automationSettings, #trxToggle').count(), 0);
        assert.doesNotMatch(await page.locator('body').innerText(), /自动归集|无人值守|持续运行/);
    };
    await checkManualOnly();
    await click('preferences');
    await page.locator('#pairSettings').waitFor();
    assert.equal(await page.locator('#nodeSettings, #feeAccounts, #targets, #manageFees, #networkSettings').count(), 0);
    assert.deepEqual(await dimensions(), overview);
    assert.equal(await page.locator('#mainnetSettings').isVisible(), main);
    await checkManualOnly();
    await click('allAssets');
    const names = ['BTC', 'LTC', 'ETH', 'USDT-ERC20', 'USDT-TRC20'];
    const expected = main ? ['bitcoin-mainnet', 'litecoin-mainnet', 'ethereum-mainnet', 'ethereum-mainnet', 'tron-mainnet']
        : ['bitcoin-testnet', 'litecoin-testnet', 'ethereum-sepolia', 'ethereum-sepolia', 'tron-shasta'];
    for (const [index, name] of names.entries()) {
        await branches.nth(index).click();
        assert.equal(await page.locator('#asset').innerText(), name);
        assert.deepEqual(await dimensions(), overview);
        assert.equal(await page.locator('#sync, #pairSettings').count(), 0);
        const tiles = await page.locator('#configuration button').evaluateAll(buttons =>
            buttons.map(el => [el.id, el.getBoundingClientRect().top] as const));
        assert.deepEqual(tiles.map(([id]) => id), index >= 3
            ? ['networkSettings', 'manageFees', 'targets'] : ['networkSettings', 'targets']);
        assert.equal(new Set(tiles.map(([, top]) => top)).size, 1);
        await checkManualOnly();
        await checkEnvironment();

        await click('networkSettings');
        assert.deepEqual(await dimensions(), overview);
        assert.equal(await page.locator('#networkSettings').getAttribute('aria-expanded'), 'true');
        const network = expected[index]!;
        assert.equal(await page.locator('input[type=hidden]#connectionNetwork').inputValue(), network);
        await click('tatumChoice');
        assert.equal(await page.locator('#tatumKey').getAttribute('type'), 'password');
        assert.match(await page.locator('#tatumStorage').innerText(), /API Key.*助记词.*私钥.*系统密钥库.*仅发送至 Tatum/);
        if (index < 2) {
            const hint = await page.locator('#tatumInfo').innerText();
            const chain = main ? [/比特币主网/, /莱特币主网/] : [/Testnet3.*不支持 Testnet4/, /莱特币测试网/];
            assert.match(hint, chain[index]!);
            assert.match(hint, /保存前.*RPC.*数据接口权限/);
            assert.match(hint, /扫描时.*Tatum.*收款地址.*消耗额度/);
        }
        await checkEnvironment();
        await click('publicChoice');
        assert.equal(await page.locator('#publicUrl').innerText(), networkPreset(network)!.url);
        await checkEnvironment();
        await click('back');
        assert.equal(await page.locator('#asset').innerText(), name);
        assert.equal(await page.locator('#networkSettings').getAttribute('aria-expanded'), 'false');
    }
    await click('scanWallet');
    assert.deepEqual(await dimensions(), overview);
    assert.equal(await page.locator('#scanAsset option').count(), 5);
    for (const branch of summary.branches) {
        await page.locator('#scanAsset').selectOption(branch.fingerprint);
        assert.equal(await page.locator('#contract').isVisible(), !main && branch.asset === 'USDT');
        await checkEnvironment();
    }
    assert.deepEqual(await requests.jsonValue(), [['create', environment], ['recover', environment]]);
    await requests.dispose();
});
