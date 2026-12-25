import { test, type TestContext } from 'node:test';
import assert from 'node:assert/strict';
import { chmodSync, copyFileSync, existsSync, mkdirSync, mkdtempSync, readFileSync, rmSync, symlinkSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join, win32 } from 'node:path';
import { restartAfterCrash, setUnattendedStartup } from '../src/startup.js';
import { Preferences } from '../src/preferences.js';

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

test('desktop preferences survive restart and optional login startup is independent from unattended authorization', async t => {
    const { host, calls } = fixture(t, 'darwin');
    const support = { startup: true, notifications: true, protect() {}, register: (enabled: boolean) => setUnattendedStartup(enabled, host) };
    const app = new Preferences(host.profile, support);
    const initial = { idleMinutes: 5, lockOnMinimize: true, closeToTray: true, notifications: true, startup: false,
        startHidden: false, allowRemoteDisplay: false };
    assert.deepEqual(app.current, initial);
    const settings = { ...initial, idleMinutes: 10, startup: true, startHidden: true, notifications: false };
    await app.save(settings, false);
    assert.deepEqual(calls, [{ openAtLogin: true }]);
    await app.unattended(false);
    assert.deepEqual(calls, [{ openAtLogin: true }]);
    const restored = new Preferences(host.profile, support);
    assert.deepEqual(restored.current, settings);
    const relocated = new Preferences(host.profile, { ...support, startup: false });
    assert.equal(relocated.status(false).startHidden, false);
    assert.equal(relocated.status(true).startHidden, false);
    await assert.rejects(restored.save({ ...settings, startup: false }, true), /无人值守/);
    await restored.save({ ...initial, startHidden: true }, false);
    assert.deepEqual(restored.current, initial);
    await restored.unattended(true);
    assert.ok(restored.status(true).startup && restored.status(true).startupRequired);
    await restored.save({ ...settings, closeToTray: false }, true);
    await restored.unattended(false);
    assert.equal(restored.status(false).startup, false);
    assert.equal(restored.status(false).startHidden, false);
    assert.deepEqual(calls, [true, false, true, false].map(openAtLogin => ({ openAtLogin })));
});

test('old preferences retain their startup and lock settings while remote display requires an explicit opt-in', async t => {
    const { host } = fixture(t, 'darwin');
    const path = join(host.profile, 'desktop-preferences-v1.json');
    const previous = { idleMinutes: 10, lockOnMinimize: false, closeToTray: true,
        notifications: false, startup: true, startHidden: true };
    writeFileSync(path, JSON.stringify(previous), { mode: 0o600 });
    const calls: boolean[] = [];
    const support = { startup: true, notifications: true, async register() { assert.fail('unexpected startup change'); },
        protect(enabled: boolean) { calls.push(enabled); } };
    const prefs = new Preferences(host.profile, support);
    assert.deepEqual(prefs.current, { ...previous, allowRemoteDisplay: false });
    assert.deepEqual(calls, [true]);
    assert.deepEqual(JSON.parse(readFileSync(path, 'utf8')), previous);
    await prefs.save({ ...previous, allowRemoteDisplay: true }, false);
    assert.deepEqual(calls, [true, false]);
    const reloaded = new Preferences(host.profile, support);
    assert.ok(reloaded.current.allowRemoteDisplay && reloaded.current.startHidden);
    assert.deepEqual(calls, [true, false, false]);
    await reloaded.save({ ...previous, allowRemoteDisplay: false }, false);
    assert.deepEqual(calls, [true, false, false, true]);
});

test('remote display stays blocked until the draft ends and the renderer replaces its sensitive page', async t => {
    const { host } = fixture(t, 'darwin');
    const calls: boolean[] = [];
    const prefs = new Preferences(host.profile, { startup: false, notifications: true, async register() {},
        protect(enabled) { calls.push(enabled); } });
    await prefs.save({ ...prefs.current, allowRemoteDisplay: true }, false);
    prefs.protectSensitive();
    assert.throws(() => prefs.finishSensitive());
    prefs.draftEnded();
    assert.equal(calls.at(-1), true);
    prefs.protectSensitive();
    assert.throws(() => prefs.finishSensitive());
    prefs.draftEnded();
    prefs.finishSensitive();
    assert.deepEqual(calls, [true, false, true, true, false]);
    await prefs.save({ ...prefs.current, allowRemoteDisplay: false }, false);
    prefs.protectSensitive();
    await prefs.save({ ...prefs.current, allowRemoteDisplay: true }, false);
    assert.equal(calls.at(-1), true);
    prefs.draftEnded();
    prefs.finishSensitive();
    assert.equal(calls.at(-1), false);
});

test('a native display error keeps the previous preference and blocks the sensitive request', async t => {
    const { host } = fixture(t, 'darwin');
    let blocked = false;
    const prefs = new Preferences(host.profile, { startup: false, notifications: true, async register() {},
        protect() { if (blocked) throw new Error('unavailable'); } });
    blocked = true;
    assert.throws(() => prefs.protectSensitive());
    await assert.rejects(prefs.save({ ...prefs.current, allowRemoteDisplay: true }, false));
    assert.equal(prefs.current.allowRemoteDisplay, false);
    assert.equal(existsSync(join(host.profile, 'desktop-preferences-v1.json')), false);
});

test('insecure preference files cannot disable locking or hide the next launch', { skip: !process.getuid }, t => {
    const { host } = fixture(t, 'darwin');
    const support = { startup: true, notifications: true, protect() {}, async register() { assert.fail('unexpected registration'); } };
    const initial = new Preferences(host.profile, support).current;
    const file = join(host.profile, 'desktop-preferences-v1.json');
    writeFileSync(file, JSON.stringify({ ...initial, idleMinutes: 0, startup: true, startHidden: true }));
    chmodSync(file, 0o644);
    const prefs = new Preferences(host.profile, support);
    assert.deepEqual(prefs.current, initial);
    assert.equal(prefs.status(false).startHidden, false);
});

test('unsupported login items, invalid preference fields and failed system writes cannot silently disable locking', async t => {
    const { host } = fixture(t, 'win32');
    const support = { startup: false, notifications: false, protect() {}, async register() { throw new Error('blocked'); } };
    const app = new Preferences(host.profile, support);
    const initial = { ...app.current };
    for (const change of [{ idleMinutes: 2 }, { idleMinutes: '0' }, { startup: true }, { extra: true }, { lockOnMinimize: 0 },
        { allowRemoteDisplay: 'true' }, { allowRemoteDisplay: 1 }]) {
        await assert.rejects(app.save({ ...initial, ...change } as typeof initial, false));
    }
    const installed = new Preferences(host.profile, { ...support, startup: true });
    await assert.rejects(installed.save({ ...initial, startup: true, idleMinutes: 0 }, false), /登录启动/);
    assert.deepEqual(installed.current, initial);
    assert.equal(existsSync(join(host.profile, 'desktop-preferences-v1.json')), false);
    writeFileSync(join(host.profile, 'desktop-preferences-v1.json'), '{"idleMinutes":0}');
    assert.deepEqual(new Preferences(host.profile, support).current, initial);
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
