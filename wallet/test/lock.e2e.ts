import { test } from 'node:test';
import assert from 'node:assert/strict';
import { mkdir, mkdtemp, rm, writeFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { _electron, type ElectronApplication } from 'playwright-core';
import type { Action, DesktopPreferences } from '../src/contracts.js';
import { encryptBackup, writeBackupFile } from '../src/core/backup.js';
import { newDraft } from '../src/core/wallet.js';

async function assertWindowProtection(app: ElectronApplication, expected: boolean) {
    // Electron exposes the native window flag only on macOS and Windows.
    if (process.platform !== 'darwin' && process.platform !== 'win32') return;
    const protectedWindow = await app.evaluate(async ({ BrowserWindow }, expected) => {
        const window = BrowserWindow.getAllWindows()[0]!;
        // Returning to a non-sensitive page restores the preference after the replacement frame paints.
        const deadline = Date.now() + 3000;
        while (window.isContentProtected() !== expected && Date.now() < deadline) {
            await new Promise(resolve => setTimeout(resolve, 25));
        }
        return window.isContentProtected();
    }, expected);
    assert.equal(protectedWindow, expected);
}

test('desktop IPC enforces interface locks, tray close, preferences and the native exit decision', { timeout: 45000 }, async t => {
    const directory = await mkdtemp(join(tmpdir(), 'sscpay-tray-'));
    let application: ElectronApplication | undefined;
    t.after(async () => {
        try { await application?.close(); }
        finally { await rm(directory, { recursive: true, force: true }); }
    });
    const password = 'demo-view-lock-password';
    const passphrase = 'local test';
    const draft = newDraft({ name: 'Test wallet', environment: 'testnet', passphrase });
    const file = join(directory, 'test.backup');
    await writeBackupFile(file, await encryptBackup(draft.payload, password));
    const app = application = await _electron.launch({
        executablePath: createRequire(import.meta.url)('electron') as string,
        args: [resolve('.'), '--user-data-dir=' + join(directory, 'profile')], timeout: 20000,
    });
    await app.evaluate(({ dialog }, path) => {
        dialog.showOpenDialog = async () => ({ canceled: false, filePaths: [path] });
        dialog.showMessageBox = async () => ({ response: 0, checkboxChecked: false });
    }, file);
    const page = await app.firstWindow();
    await page.waitForLoadState();
    await assertWindowProtection(app, true);
    const request = (action: Action) => page.evaluate(value => window.wallet.request(value), action);
    assert.equal((await request({ kind: 'preferences' })).kind, 'error');
    assert.equal((await request({ kind: 'open', password, passphrase })).kind, 'opened');
    const prefs = await request({ kind: 'preferences' });
    assert.ok(prefs.kind === 'preferences' && prefs.closeToTray && prefs.lockOnMinimize && !prefs.startupAvailable);
    assert.equal(prefs.allowRemoteDisplay, false);
    await assertWindowProtection(app, true);
    const custom: DesktopPreferences = { notifications: false, startup: false, startHidden: false, idleMinutes: 10,
        lockOnMinimize: false, closeToTray: true, allowRemoteDisplay: true };
    assert.equal((await request({ kind: 'savePreferences', ...custom, idleMinutes: 2 })).kind, 'error');
    await assertWindowProtection(app, true);
    assert.equal((await request({ kind: 'savePreferences', ...custom })).kind, 'preferences');
    await assertWindowProtection(app, false);
    const minimize = () => app.evaluate(({ BrowserWindow }) => {
        BrowserWindow.getAllWindows()[0]!.emit('minimize');
    });
    await minimize();
    assert.partialDeepStrictEqual(await request({ kind: 'preferences' }), custom);
    await app.evaluate(({ BrowserWindow }) => new Promise<void>(resolve => {
        const window = BrowserWindow.getAllWindows()[0]!;
        window.once('hide', () => resolve());
        window.close();
    }));
    assert.ok(await app.evaluate(({ BrowserWindow }) => {
        const window = BrowserWindow.getAllWindows()[0]!;
        const hidden = !window.isVisible();
        window.show();
        return hidden;
    }));
    assert.equal((await request({ kind: 'address', branch: 0, index: 2 })).kind, 'guarded');
    assert.equal((await request({ kind: 'savePreferences', ...custom, allowRemoteDisplay: false })).kind, 'error');
    await assertWindowProtection(app, false);
    assert.equal((await request({ kind: 'unlockView', password: 'wrong' })).kind, 'error');
    assert.equal((await request({ kind: 'unlockView', password })).kind, 'opened');
    assert.partialDeepStrictEqual(await request({ kind: 'preferences' }), custom);
    const change = { ...custom, lockOnMinimize: true, closeToTray: false, allowRemoteDisplay: false };
    assert.equal((await request({ kind: 'savePreferences', ...change })).kind, 'preferences');
    await assertWindowProtection(app, true);
    await minimize();
    assert.equal((await request({ kind: 'address', branch: 0, index: 2 })).kind, 'guarded');
    assert.equal((await request({ kind: 'unlockView', password })).kind, 'opened');
    assert.equal((await request({ kind: 'quit' })).kind, 'cancelled');
    await app.evaluate(({ BrowserWindow }) => BrowserWindow.getAllWindows()[0]!.close());
    assert.ok(await app.evaluate(({ BrowserWindow }) => BrowserWindow.getAllWindows()[0]?.isVisible()));
    assert.partialDeepStrictEqual(await request({ kind: 'preferences' }), change);
    const exit = app.waitForEvent('close', { timeout: 10000 });
    await app.evaluate(({ BrowserWindow, dialog }) => {
        dialog.showMessageBox = async () => ({ response: 1, checkboxChecked: false });
        BrowserWindow.getAllWindows()[0]!.close();
    });
    await exit;
    application = undefined;
});

test('remote display preserves old lock preferences across restart and always protects mnemonic screens', {
    timeout: 60000,
}, async t => {
    const directory = await mkdtemp(join(tmpdir(), 'sscpay-display-'));
    let application: ElectronApplication | undefined;
    t.after(async () => {
        try { await application?.close(); }
        finally { await rm(directory, { recursive: true, force: true }); }
    });
    const profile = join(directory, 'profile');
    await mkdir(profile);
    const previous = { idleMinutes: 15, lockOnMinimize: false, closeToTray: true, notifications: false,
        startup: false, startHidden: false };
    await writeFile(join(profile, 'desktop-preferences-v1.json'), JSON.stringify(previous), { mode: 0o600 });
    const password = 'test-remote-display-password';
    const draft = newDraft({ name: '测试钱包', environment: 'testnet', passphrase: '' });
    const file = join(directory, 'display.backup');
    await writeBackupFile(file, await encryptBackup(draft.payload, password));
    const launch = async (allowed: boolean) => {
        const app = application = await _electron.launch({
            executablePath: createRequire(import.meta.url)('electron') as string,
            args: [resolve('.'), '--user-data-dir=' + profile], timeout: 20000,
        });
        await app.evaluate(({ dialog }, path) => {
            dialog.showOpenDialog = async () => ({ canceled: false, filePaths: [path] });
            dialog.showSaveDialog = async () => ({ canceled: false, filePath: path + '.restored.backup' });
            dialog.showMessageBox = async () => ({ response: 1, checkboxChecked: false });
        }, file);
        const page = await app.firstWindow();
        page.setDefaultTimeout(7000);
        await page.bringToFront();
        const click = (id: string) => page.locator('#' + id).click();
        await page.locator('#open').waitFor();
        await assertWindowProtection(app, !allowed);
        await click('open');
        await page.locator('#password').fill(password);
        await click('submit');
        await click('preferences');
        await click('securitySettings');
        const toggle = page.locator('#allowRemoteDisplay');
        assert.equal(await toggle.isChecked(), allowed);
        assert.partialDeepStrictEqual(await page.evaluate(() => window.wallet.request({ kind: 'preferences' })),
            { ...previous, allowRemoteDisplay: allowed });
        await assertWindowProtection(app, !allowed);
        return { app, page, click, toggle };
    };
    const first = await launch(false);
    await first.toggle.check();
    await first.click('savePreferences');
    await first.page.locator('#securitySettings').waitFor();
    await assertWindowProtection(first.app, false);
    await first.app.close();
    application = undefined;

    const { app, page, click } = await launch(true);
    await page.locator('#actionsMenu summary').click();
    await click('emergency');
    await page.locator('#new').waitFor();
    await assertWindowProtection(app, false);
    const cannotRestoreEarly = async () => {
        assert.equal(await page.evaluate(async () => (await window.wallet.request({ kind: 'finishSensitive' })).kind), 'error');
        await assertWindowProtection(app, true);
    };
    await click('new');
    await page.locator('#name').waitFor();
    await assertWindowProtection(app, true);
    await page.locator('#name').fill('临时钱包');
    await click('submit');
    await page.locator('#grid').waitFor();
    await cannotRestoreEarly();
    await click('back');
    await page.locator('#new').waitFor();
    await assertWindowProtection(app, false);

    await click('recover');
    await page.locator('#phrase').waitFor();
    await cannotRestoreEarly();
    await page.locator('#name').fill('恢复测试');
    await page.locator('#phrase').fill(draft.payload.phrase);
    await click('submit');
    await page.locator('#checked').check();
    await cannotRestoreEarly();
    await page.locator('#password').fill(password);
    await page.locator('#confirm').fill(password);
    await click('submit');
    assert.equal(await page.locator('#id').innerText(), draft.summary.id);
    await assertWindowProtection(app, false);
    await click('preferences');
    await click('securitySettings');
    await page.locator('#allowRemoteDisplay').uncheck();
    await click('savePreferences');
    await page.locator('#securitySettings').waitFor();
    await assertWindowProtection(app, true);
    assert.partialDeepStrictEqual(await page.evaluate(() => window.wallet.request({ kind: 'preferences' })),
        { ...previous, allowRemoteDisplay: false });
});
