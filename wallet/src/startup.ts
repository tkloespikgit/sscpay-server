import { execFileSync } from 'node:child_process';
import { randomUUID } from 'node:crypto';
import { lstatSync, mkdirSync, readFileSync, renameSync, unlinkSync, writeFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { dirname, join, win32 } from 'node:path';
import type { App, Settings } from 'electron';

const unit = 'sscpay-wallet.service';
const product = 'SSCPay Wallet';
const desktopEntry = [
    '[Desktop Entry]', 'Type=Application', 'Name=SSCPay Wallet',
    'Exec=/usr/bin/systemctl --user start sscpay-wallet.service', 'Terminal=false', '',
].join('\n');

interface Startup {
    platform: NodeJS.Platform;
    executable: string;
    home: string;
    config: string;
    profile: string;
    production: boolean;
    setLoginItem(settings: Settings): void;
    loginItem(): { openAtLogin: boolean; status?: string; executableWillLaunchAtLogin?: boolean };
    systemctl(...args: string[]): string;
    relaunch(): void;
    exit(): void;
}

function runtime(): Startup {
    const app: App = createRequire(import.meta.url)('electron').app;
    const manifest = app.isPackaged && !app.commandLine.hasSwitch('self-test')
        ? JSON.parse(readFileSync(join(app.getAppPath(), 'package.json'), 'utf8')) : null;
    return {
        platform: process.platform, executable: process.execPath, home: app.getPath('home'),
        config: app.getPath('appData'), profile: app.getPath('userData'),
        production: manifest?.releaseChannel === 'main' && manifest.name === 'sscpay-wallet' && manifest.mainnetEligible === true,
        setLoginItem: settings => app.setLoginItemSettings(settings),
        loginItem: () => app.getLoginItemSettings(),
        systemctl: (...args) => execFileSync('/usr/bin/systemctl', ['--user', '--no-pager', ...args, unit], {
            encoding: 'utf8', timeout: 2500, maxBuffer: 4096, killSignal: 'SIGKILL', stdio: ['ignore', 'pipe', 'ignore'],
        }).trim(),
        relaunch: () => app.relaunch({ args: [] }),
        exit: () => app.exit(1),
    };
}

// Only the installed, signed distribution may register. Never copy invocation
// arguments, directory overrides, or wallet credentials into the login item.
export function installed(host: Pick<Startup, 'platform' | 'home' | 'executable' | 'production'>): boolean {
    const { platform, home, executable } = host;
    if (!host.production) return false;
    if (platform === 'darwin') {
        return ['/Applications', join(home, 'Applications')].some(folder =>
            executable === join(folder, product + '.app', 'Contents/MacOS', product));
    }
    if (platform === 'win32') {
        return win32.join(home, 'AppData/Local/Programs', product, product + '.exe').toLowerCase() === executable.toLowerCase();
    }
    return platform === 'linux' && executable === join(home, '.local/opt/sscpay-wallet/sscpay-wallet');
}

export function supportsLoginStartup(): boolean {
    return installed(runtime());
}

function linuxLogin(host: Startup, enabled: boolean): void {
    const directory = join(host.config, 'autostart');
    const path = join(directory, 'sscpay-wallet.desktop');
    if (enabled) {
        // Start the existing graphical-session unit with its sandbox settings.
        // Registering a second direct invocation would bypass these protections.
        const unitPath = join(host.config, 'systemd/user', unit);
        if (host.systemctl('show', '--property=FragmentPath', '--value') !== unitPath ||
            !readFileSync(unitPath).equals(readFileSync(join(dirname(host.executable), unit)))) {
            throw new Error('请按手册安装并加载正式版钱包的当前用户服务。');
        }
        mkdirSync(directory, { mode: 0o700, recursive: true });
    }
    const folder = lstatSync(directory, { throwIfNoEntry: false });
    if (!folder && !enabled) return;
    if (!folder?.isDirectory() || folder.uid !== process.getuid?.() || (folder.mode & 0o022)) {
        throw new Error('无法确认本机用户的登录启动目录。');
    }
    const existing = lstatSync(path, { throwIfNoEntry: false });
    if (existing) {
        if (!existing.isFile() || existing.uid !== folder.uid || existing.nlink !== 1 ||
            existing.size !== Buffer.byteLength(desktopEntry) || readFileSync(path, 'utf8') !== desktopEntry) {
            throw new Error('钱包登录启动项已被修改，请在系统中核对。');
        }
        if (!enabled) unlinkSync(path);
    } else if (enabled) {
        writeFileSync(path, desktopEntry, { mode: 0o600, flag: 'wx', flush: true });
    }
}

export async function setUnattendedStartup(enabled: boolean, host: Startup = runtime()): Promise<void> {
    if (!installed(host)) throw new Error('请在正式安装目录中使用登录自动启动。');
    if (host.platform === 'linux') return linuxLogin(host, enabled);
    const windows = host.platform === 'win32';
    const update = (openAtLogin: boolean) => host.setLoginItem(windows
        ? { openAtLogin, name: product, path: host.executable, args: [] }
        : { openAtLogin });
    if (!enabled) return update(false);
    update(true);
    const state = host.loginItem();
    if (!state.openAtLogin || !(windows ? state.executableWillLaunchAtLogin : state.status === 'enabled')) {
        update(false);
        throw new Error('系统未允许钱包登录自动启动，请检查应用签名和登录项权限。');
    }
}

// Survive repeated page failures across process boundaries, without a persistent
// watchdog. This non-secret marker can only suppress relaunch, never grant access.
function reserveRestart(profile: string, now: number): boolean {
    const file = join(profile, 'wallet-restart-times.json');
    const info = lstatSync(file, { throwIfNoEntry: false });
    if (info && (!info.isFile() || info.nlink !== 1 || info.size > 128)) return false;
    const times = info ? JSON.parse(readFileSync(file, 'utf8')) : [];
    if (!Array.isArray(times) || times.some(time => !Number.isSafeInteger(time) || time > now)) return false;
    const recent = times.filter(time => time > now - 600_000);
    if (recent.length >= 3) return false;
    const temp = file + '.' + randomUUID();
    writeFileSync(temp, JSON.stringify([...recent, now]), { mode: 0o600, flag: 'wx', flush: true });
    renameSync(temp, file);
    return true;
}

export function restartAfterCrash(host: Startup = runtime(), now = Date.now()): void {
    try {
        if (!installed(host) || !reserveRestart(host.profile, now)) return;
        if (host.platform === 'linux' && host.systemctl('show', '--property=MainPID', '--value') === String(process.pid)) {
            // A child relaunch would be terminated with the service's control group.
            host.systemctl('--no-block', 'restart');
        } else {
            host.relaunch();
        }
    } catch {
        // Do not continue signing or loop after a failed relaunch.
    } finally {
        host.exit();
    }
}
