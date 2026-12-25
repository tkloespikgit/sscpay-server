import { test } from 'node:test';
import assert from 'node:assert/strict';
import { linkSync, mkdirSync, mkdtempSync, rmSync, symlinkSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { createWindowsProfile, windowsFilePath, windowsLaunchAllowed, windowsProfilePath } from '../src/core/windows.js';
import { journalPath } from '../src/core/local-file.js';

test('the installed Windows wallet accepts only a normal launch or an isolated self-test', () => {
    const exe = 'C:\\Users\\Alice\\AppData\\Local\\Programs\\SSCPay Wallet\\SSCPay Wallet.exe';
    assert.ok(windowsLaunchAllowed(exe, [], false));
    assert.ok(windowsLaunchAllowed(exe, ['--self-test'], true));
    assert.equal(windowsLaunchAllowed('C:\\copy.exe', [], false), false);
    for (const extra of ['--user-data-dir=C:\\Temp', '--remote-debugging-port=0', '--no-sandbox', 'untrusted.backup']) {
        assert.equal(windowsLaunchAllowed(exe, [extra], false), false);
        assert.equal(windowsLaunchAllowed(exe, ['--self-test', extra], true), false);
    }
});

test('Windows wallets reject UNC paths, devices and alternate streams before file access', () => {
    assert.ok(windowsFilePath('C:\\Users\\张三\\私有 备份.backup'));
    assert.ok(windowsFilePath('D:/Archive/console.json'));
    for (const invalid of [
        'C:file', 'C:\\..\\wallet', 'C:\\wallet.\\file', 'D:\\wallet \\file', 'C:\\Users\\file:secret',
        'C:\\NUL.backup', 'C:\\COM1', 'C:\\AUX .json', 'C:\\LPT²\\test.backup', 'C:\\conout$',
        '\\\\example.invalid\\share\\wallet', '//example.invalid/share/file', '\\\\.\\pipe\\name', '\\\\?\\C:\\file',
    ]) assert.equal(windowsFilePath(invalid), false, invalid);
});

test('Windows user data stays outside roaming AppData and the program directory', () => {
    const home = 'C:\\Users\\User 1';
    const local = home + '\\AppData\\Local';
    assert.equal(windowsProfilePath(home, local), local + '\\SSCPay Wallet\\User Data');
    assert.equal(windowsProfilePath(home, local, true), local + '\\SSCPay Wallet Dev\\User Data');
    assert.equal(windowsProfilePath(home, local, 'candidate'), local + '\\SSCPay Wallet Candidate\\User Data');
    for (const invalid of [undefined, home + '\\AppData\\Roaming', 'C:\\Temp', local + '\\..\\Local']) {
        assert.throws(() => windowsProfilePath(home, invalid), /本机用户数据/);
    }
});

if (process.platform === 'win32') {
    test('Windows profile initialization opens the same journal on restart and refuses a directory junction', t => {
        const home = mkdtempSync(join(tmpdir(), 'sscpay-windows-'));
        t.after(() => rmSync(home, { recursive: true, force: true }));
        const local = join(home, 'AppData', 'Local');
        mkdirSync(local, { recursive: true });
        const profile = createWindowsProfile(home, local);
        const journal = journalPath(profile);
        assert.equal(journalPath(createWindowsProfile(home, local)), journal);
        const alias = join(home, 'alias');
        linkSync(journal, alias);
        assert.throws(() => journalPath(profile), /同步文件不可用/);
        rmSync(alias);
        rmSync(profile, { recursive: true });
        const redirect = join(home, 'redirect');
        mkdirSync(redirect);
        symlinkSync(redirect, profile, 'junction');
        assert.throws(() => createWindowsProfile(home, local), /不可重定向/);
    });
}
