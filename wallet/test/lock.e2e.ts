import { test, type TestContext } from 'node:test';
import assert from 'node:assert/strict';
import { mkdir, mkdtemp, rm, writeFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { _electron, type ElectronApplication, type JSHandle } from 'playwright-core';
import type { Action, DesktopPreferences } from '../src/contracts.js';
import { encryptBackup, writeBackupFile } from '../src/core/backup.js';
import { newDraft } from '../src/core/wallet.js';
import type { ObservedWindow } from './observe-protection.js';

function launchWallet(profile: string) {
    return _electron.launch({
        executablePath: createRequire(import.meta.url)('electron') as string,
        args: ['-r', resolve('dist/test/observe-protection.js'), resolve('.'), '--user-data-dir=' + profile], timeout: 20000,
    });
}

// AppKit can keep reporting NSWindowSharingNone after switching back to read-only.
// Require an independent window to demonstrate the same behavior in this process.
async function macReleaseFlag(app: ElectronApplication): Promise<boolean> {
    const flags = await app.evaluate(({ BaseWindow }) => {
        const probe = new BaseWindow({ show: false, width: 1, height: 1, focusable: false });
        try {
            const initial = probe.isContentProtected();
            probe.setContentProtection(true);
            probe.showInactive();
            const protectedFlag = probe.isContentProtected();
            probe.setContentProtection(false);
            return { initial, protectedFlag, released: probe.isContentProtected() };
        } finally { probe.destroy(); }
    });
    assert.equal(flags.initial, false, 'The macOS control window must start unprotected');
    assert.equal(flags.protectedFlag, true, 'The macOS control window did not enable protection');
    return flags.released;
}

async function walletWindow(app: ElectronApplication, t: TestContext) {
    const page = await app.firstWindow();
    page.setDefaultTimeout(7000);
    await page.locator('#open').waitFor();
    const nativeWindow: JSHandle<ObservedWindow> = await app.browserWindow(page);
    await nativeWindow.evaluate(async win => {
        if (!win.isVisible()) await new Promise<void>(resolve => win.once('show', () => resolve()));
        // The renderer waits for two painted frames before releasing a sensitive page.
        win.webContents.setBackgroundThrottling(false);
    });
    await page.bringToFront();

    // Always start protected, even on a restart with remote display enabled.
    const expectedChanges = [true];
    const assertProtection = async (enabled: boolean) => {
        if (expectedChanges.at(-1) !== enabled) expectedChanges.push(enabled);
        const { changes, native } = await nativeWindow.evaluate(async (win, expected) => {
            const read = () => process.platform === 'darwin' || process.platform === 'win32' ? win.isContentProtected() : null;
            const deadline = performance.now() + 3000;
            // Enabling protection must be immediate. Only release can wait for a replacement frame.
            while (!expected && (win.protectionChanges.at(-1) !== false || read()) && performance.now() < deadline) {
                await new Promise(resolve => setTimeout(resolve, 25));
            }
            return { changes: win.protectionChanges, native: read() };
        }, enabled);
        assert.deepEqual(changes, expectedChanges, 'Unexpected wallet setContentProtection transitions');
        if (native !== null) {
            const expectedNative = process.platform === 'darwin' && !enabled && native ? await macReleaseFlag(app) : enabled;
            assert.equal(native, expectedNative, 'Unexpected native wallet window protection');
            if (!enabled && native) t.diagnostic('macOS reports both wallet and control windows protected after release');
        }
    };
    return { page, nativeWindow, assertProtection };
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
    const app = application = await launchWallet(join(directory, 'profile'));
    await app.evaluate(({ dialog }, path) => {
        dialog.showOpenDialog = async () => ({ canceled: false, filePaths: [path] });
        dialog.showMessageBox = async () => ({ response: 0, checkboxChecked: false });
    }, file);
    const { page, nativeWindow, assertProtection } = await walletWindow(app, t);
    await assertProtection(true);
    const request = (action: Action) => page.evaluate(value => window.wallet.request(value), action);
    assert.equal((await request({ kind: 'preferences' })).kind, 'error');
    assert.equal((await request({ kind: 'open', password, passphrase })).kind, 'opened');
    const prefs = await request({ kind: 'preferences' });
    assert.ok(prefs.kind === 'preferences' && prefs.closeToTray && prefs.lockOnMinimize && !prefs.startupAvailable);
    assert.equal(prefs.allowRemoteDisplay, false);
    await assertProtection(true);
    const custom: DesktopPreferences = { notifications: false, startup: false, startHidden: false, idleMinutes: 10,
        lockOnMinimize: false, closeToTray: true, allowRemoteDisplay: true };
    assert.equal((await request({ kind: 'savePreferences', ...custom, idleMinutes: 2 })).kind, 'error');
    await assertProtection(true);
    assert.partialDeepStrictEqual(await request({ kind: 'savePreferences', ...custom }), { kind: 'preferences', ...custom });
    await assertProtection(false);
    const minimize = () => nativeWindow.evaluate(win => win.emit('minimize'));
    await minimize();
    assert.partialDeepStrictEqual(await request({ kind: 'preferences' }), custom);
    await nativeWindow.evaluate(win => new Promise<void>(resolve => {
        win.once('hide', () => resolve());
        win.close();
    }));
    assert.ok(await nativeWindow.evaluate(win => {
        const hidden = !win.isVisible();
        win.show();
        return hidden;
    }));
    assert.equal((await request({ kind: 'address', branch: 0, index: 2 })).kind, 'guarded');
    assert.equal((await request({ kind: 'savePreferences', ...custom, allowRemoteDisplay: false })).kind, 'error');
    await assertProtection(false);
    assert.equal((await request({ kind: 'unlockView', password: 'wrong' })).kind, 'error');
    assert.equal((await request({ kind: 'unlockView', password })).kind, 'opened');
    assert.partialDeepStrictEqual(await request({ kind: 'preferences' }), custom);
    const change = { ...custom, lockOnMinimize: true, closeToTray: false, allowRemoteDisplay: false };
    assert.partialDeepStrictEqual(await request({ kind: 'savePreferences', ...change }), { kind: 'preferences', ...change });
    await assertProtection(true);
    await minimize();
    assert.equal((await request({ kind: 'address', branch: 0, index: 2 })).kind, 'guarded');
    assert.equal((await request({ kind: 'unlockView', password })).kind, 'opened');
    assert.equal((await request({ kind: 'quit' })).kind, 'cancelled');
    await nativeWindow.evaluate(win => win.close());
    assert.ok(await nativeWindow.evaluate(win => win.isVisible()));
    assert.partialDeepStrictEqual(await request({ kind: 'preferences' }), change);
    const exit = app.waitForEvent('close', { timeout: 10000 });
    await app.evaluate(({ dialog }) => {
        dialog.showMessageBox = async () => ({ response: 1, checkboxChecked: false });
    });
    await nativeWindow.evaluate(win => win.close());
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
        const app = application = await launchWallet(profile);
        await app.evaluate(({ dialog }, path) => {
            dialog.showOpenDialog = async () => ({ canceled: false, filePaths: [path] });
            dialog.showSaveDialog = async () => ({ canceled: false, filePath: path + '.restored.backup' });
            dialog.showMessageBox = async () => ({ response: 1, checkboxChecked: false });
        }, file);
        const { page, assertProtection } = await walletWindow(app, t);
        const click = (id: string) => page.locator('#' + id).click();
        await assertProtection(!allowed);
        await click('open');
        await page.locator('#password').fill(password);
        await click('submit');
        await click('preferences');
        await click('securitySettings');
        const toggle = page.locator('#allowRemoteDisplay');
        assert.equal(await toggle.isChecked(), allowed);
        assert.partialDeepStrictEqual(await page.evaluate(() => window.wallet.request({ kind: 'preferences' })),
            { ...previous, allowRemoteDisplay: allowed });
        await assertProtection(!allowed);
        return { app, page, click, toggle, assertProtection };
    };
    const first = await launch(false);
    await first.toggle.check();
    await first.click('savePreferences');
    await first.page.locator('#securitySettings').waitFor();
    assert.partialDeepStrictEqual(await first.page.evaluate(() => window.wallet.request({ kind: 'preferences' })),
        { ...previous, allowRemoteDisplay: true });
    await first.assertProtection(false);
    await first.app.close();
    application = undefined;

    const { page, click, assertProtection } = await launch(true);
    await page.locator('#actionsMenu summary').click();
    await click('emergency');
    await page.locator('#new').waitFor();
    await assertProtection(false);
    const cannotRestoreEarly = async () => {
        assert.equal(await page.evaluate(async () => (await window.wallet.request({ kind: 'finishSensitive' })).kind), 'error');
        await assertProtection(true);
    };
    await click('new');
    await page.locator('#name').waitFor();
    await assertProtection(true);
    await page.locator('#name').fill('临时钱包');
    await click('submit');
    await page.locator('#grid').waitFor();
    await cannotRestoreEarly();
    await click('back');
    await page.locator('#new').waitFor();
    await assertProtection(false);

    await click('recover');
    await page.locator('#phrase').waitFor();
    await cannotRestoreEarly();
    await page.locator('#name').fill('恢复测试');
    // Avoid routing the phrase through the focused element if another window takes keyboard focus.
    await page.locator('#phrase').evaluate((input: HTMLTextAreaElement, phrase) => {
        input.value = phrase;
        input.dispatchEvent(new Event('input', { bubbles: true }));
    }, draft.payload.phrase);
    await click('submit');
    assert.equal(await page.locator('#walletId').innerText(), draft.summary.id);
    await page.locator('#checked').check();
    await cannotRestoreEarly();
    await page.locator('#password').fill(password);
    await page.locator('#confirm').fill(password);
    await click('submit');
    assert.equal(await page.locator('#id').innerText(), draft.summary.id);
    await assertProtection(false);
    await click('preferences');
    await click('securitySettings');
    await page.locator('#allowRemoteDisplay').uncheck();
    await click('savePreferences');
    await page.locator('#securitySettings').waitFor();
    await assertProtection(true);
    assert.partialDeepStrictEqual(await page.evaluate(() => window.wallet.request({ kind: 'preferences' })),
        { ...previous, allowRemoteDisplay: false });
});
