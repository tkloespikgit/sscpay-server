import { test, type TestContext } from 'node:test';
import assert from 'node:assert/strict';
import { copyFileSync, existsSync, mkdirSync, mkdtempSync, readFileSync, rmSync, symlinkSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join, win32 } from 'node:path';
import { restartAfterCrash, setUnattendedStartup } from '../src/startup.js';

type Host = NonNullable<Parameters<typeof setUnattendedStartup>[1]>;

function fixture(t: TestContext, platform: NodeJS.Platform) {
    const profile = mkdtempSync(join(tmpdir(), 'sscpay-startup-'));
    t.after(() => rmSync(profile, { recursive: true, force: true }));
    const home = platform === 'win32' ? 'C:\\Users\\Wallet Test' : profile;
    const config = join(home, '.config');
    const calls: unknown[] = [];
    const host: Host = {
        platform, profile, home, config, production: true,
        executable: platform === 'darwin' ? join('/Applications', 'SSCPay Wallet.app/Contents/MacOS/SSCPay Wallet')
            : platform === 'linux' ? join(home, '.local/opt/sscpay-wallet/sscpay-wallet')
            : win32.join(home, 'AppData/Local/Programs/SSCPay Wallet/SSCPay Wallet.exe'),
        setLoginItem: item => calls.push(item),
        loginItem: () => ({ openAtLogin: true, status: 'enabled', executableWillLaunchAtLogin: true }),
        systemctl: (...args) => { calls.push(args); return ''; },
        relaunch: () => calls.push('relaunch'),
        exit: () => calls.push('exit'),
    };
    return { host, calls };
}

test('register and remove only the current user wallet without credentials or arguments', async t => {
    const mac = fixture(t, 'darwin');
    await setUnattendedStartup(true, mac.host);
    await setUnattendedStartup(false, mac.host);
    assert.deepEqual(mac.calls, [{ openAtLogin: true }, { openAtLogin: false }]);

    const windows = fixture(t, 'win32');
    await setUnattendedStartup(true, windows.host);
    await setUnattendedStartup(false, windows.host);
    const item = { name: 'SSCPay Wallet', path: windows.host.executable, args: [] };
    assert.deepEqual(windows.calls, [{ openAtLogin: true, ...item }, { openAtLogin: false, ...item }]);
});

test('declined or disabled operating system login permission rolls registration back', async t => {
    for (const platform of ['win32', 'darwin'] as const) {
        const { host, calls } = fixture(t, platform);
        host.loginItem = () => ({ openAtLogin: true, status: 'requires-approval', executableWillLaunchAtLogin: false });
        await assert.rejects(setUnattendedStartup(true, host), /系统未允许/);
        assert.equal(calls.length, 2);
        assert.partialDeepStrictEqual(calls[1], { openAtLogin: false });
    }
});

test('self-tests, development builds, unsupported systems and copies outside the installation cannot register or restart', async t => {
    for (const platform of ['darwin', 'linux', 'win32', 'freebsd'] as const) {
        const { host, calls } = fixture(t, platform);
        await assert.rejects(setUnattendedStartup(true, { ...host, production: false }));
        await assert.rejects(setUnattendedStartup(true, { ...host, executable: host.executable + '.copy' }));
        restartAfterCrash({ ...host, production: false });
        assert.deepEqual(calls, ['exit']);
    }
});

test('Linux login starts the installed graphical user service and never overwrites a foreign entry',
    { skip: process.platform === 'win32' }, async t => {
        const { host, calls } = fixture(t, 'linux');
        const entry = join(host.config, 'autostart/sscpay-wallet.desktop');
        const unit = join(host.config, 'systemd/user/sscpay-wallet.service');
        const shipped = join(dirname(host.executable), 'sscpay-wallet.service');
        mkdirSync(dirname(shipped), { recursive: true });
        mkdirSync(dirname(unit), { recursive: true });
        writeFileSync(shipped, 'test service');
        writeFileSync(unit, 'other service');
        await assert.rejects(setUnattendedStartup(true, host), /用户服务/);
        host.systemctl = () => unit;
        await assert.rejects(setUnattendedStartup(true, host), /用户服务/);
        assert.equal(existsSync(entry), false);
        copyFileSync(shipped, unit);
        await setUnattendedStartup(true, host);
        await setUnattendedStartup(true, host);
        assert.match(readFileSync(entry, 'utf8'), /^Exec=\/usr\/bin\/systemctl --user start sscpay-wallet\.service$/m);
        await setUnattendedStartup(false, host);
        await setUnattendedStartup(false, host);
        assert.equal(existsSync(entry), false);
        writeFileSync(entry, 'someone else');
        await assert.rejects(setUnattendedStartup(true, host), /已被修改/);
        await assert.rejects(setUnattendedStartup(false, host), /已被修改/);
        assert.equal(readFileSync(entry, 'utf8'), 'someone else');
        assert.deepEqual(calls, [['show', '--property=FragmentPath', '--value']]);
    });

test('crash relaunch is bounded across process starts and blocked on clock rollback or unavailable state', t => {
    const { host, calls } = fixture(t, 'darwin');
    for (let i = 0; i < 4; i++) restartAfterCrash(host, 1_000 + i);
    assert.deepEqual(calls, ['relaunch', 'exit', 'relaunch', 'exit', 'relaunch', 'exit', 'exit']);
    calls.length = 0;
    restartAfterCrash(host, 100);
    restartAfterCrash(host, 601_000);
    writeFileSync(join(host.profile, 'wallet-restart-times.json'), 'broken');
    restartAfterCrash(host, 602_000);
    assert.deepEqual(calls, ['exit', 'relaunch', 'exit', 'exit']);
});

test('Linux service process asks its user manager for one restart and fails closed on aliased state',
    { skip: process.platform === 'win32' }, t => {
        const { host, calls } = fixture(t, 'linux');
        host.systemctl = (...args) => { calls.push(args); return String(process.pid); };
        restartAfterCrash(host, 1_000);
        assert.deepEqual(calls, [['show', '--property=MainPID', '--value'], ['--no-block', 'restart'], 'exit']);
        const other = fixture(t, 'linux');
        symlinkSync(join(host.profile, 'wallet-restart-times.json'), join(other.host.profile, 'wallet-restart-times.json'));
        restartAfterCrash(other.host, 2_000);
        assert.deepEqual(other.calls, ['exit']);
    });
