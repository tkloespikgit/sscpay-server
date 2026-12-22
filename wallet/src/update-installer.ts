import { execFile, spawn } from 'node:child_process';
import { createHash, randomUUID } from 'node:crypto';
import { constants, createReadStream, lstatSync, readFileSync, writeFileSync } from 'node:fs';
import { chmod, copyFile, lstat, mkdir, mkdtemp, readFile, readdir, realpath, rename, rm, unlink, writeFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
import { basename, dirname, isAbsolute, join, resolve, sep } from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';
import { promisify } from 'node:util';
import type { App } from 'electron';
import { UpdateDownload, updateFile, updateVersion, type VerifiedUpdate } from './core/update-download.js';
import { windowsFilePath } from './core/windows.js';
import { installed } from './startup.js';
import { unixHandoff, windowsHandoff } from './update-handoff.js';

const execute = promisify(execFile);
const service = 'sscpay-wallet.service';

interface Identity {
    platform: NodeJS.Platform;
    arch: string;
    production: boolean;
    executable: string;
    home: string;
    config: string;
    version: string;
    publicKey: string;
    certificate: string;
}

function check(ok: unknown): asserts ok {
    if (!ok) throw new Error('无法确认正式钱包的安装位置、版本、签名或更新环境。');
}

function runtime(): Identity {
    const app: App = createRequire(import.meta.url)('electron').app;
    check(app.isPackaged && !app.commandLine.hasSwitch('self-test'));
    const pkg = JSON.parse(readFileSync(join(app.getAppPath(), 'package.json'), 'utf8'));
    return {
        platform: process.platform, arch: process.arch, executable: process.execPath, home: app.getPath('home'),
        config: app.getPath('appData'), version: app.getVersion(), publicKey: pkg.updatePublicKey, certificate: pkg.windowsCertSha256,
        production: pkg.releaseChannel === 'main' && pkg.name === 'sscpay-wallet' && pkg.mainnetEligible === true &&
            pkg.version === app.getVersion() && app.getAppPath() === join(process.resourcesPath, 'app'),
    };
}

function pathCheck(path: string): void {
    check(isAbsolute(path) && resolve(path) === path && (process.platform !== 'win32' || windowsFilePath(path)));
    for (let dir = dirname(path); dir !== dirname(dir); dir = dirname(dir)) {
        if (process.platform === 'darwin' && (dir === '/var' || dir === '/tmp')) break;
        check(lstatSync(dir).isDirectory());
    }
}

function packageIdentity(root: string, host: Identity, version: string): void {
    const resources = join(root, host.platform === 'darwin' ? 'Contents/Resources' : 'resources');
    const manifest = join(resources, 'app/package.json');
    pathCheck(manifest);
    const file = lstatSync(manifest);
    check(file.isFile() && file.nlink === 1 && file.size < 65536);
    const pkg = JSON.parse(readFileSync(manifest, 'utf8'));
    check(pkg.name === 'sscpay-wallet' && pkg.productName === 'SSCPay Wallet' &&
        pkg.main === 'dist/src/main.js' && pkg.releaseChannel === 'main' && pkg.mainnetEligible === true &&
        pkg.version === version && pkg.updatePublicKey === host.publicKey && pkg.windowsCertSha256 === host.certificate &&
        lstatSync(join(resources, 'app', pkg.main)).isFile() &&
        !lstatSync(join(resources, 'app.asar'), { throwIfNoEntry: false }) &&
        !lstatSync(join(resources, 'default_app.asar'), { throwIfNoEntry: false }));
}

function installation(host: Identity, update: VerifiedUpdate): string {
    const { executable, platform, arch } = host;
    check(installed(host) && platform + '-' + arch === update.platform &&
        update.file === updateFile(update.platform, update.version) && basename(update.path) === update.file &&
        updateVersion(update.version) > updateVersion(host.version) &&
        /^[a-f0-9]{64}$/.test(host.certificate) && /^[A-Za-z0-9+/]{43}=$/.test(host.publicKey));
    pathCheck(executable);
    pathCheck(update.path);
    const source = lstatSync(update.path);
    const uid = process.getuid?.();
    check(source.isFile() && source.nlink === 1 && source.size === update.bytes && source.size > 0 && source.size <= 1024 ** 3 &&
        (uid === undefined || (uid !== 0 && source.uid === uid && !(source.mode & 0o077))));
    const current = platform === 'darwin' ? dirname(dirname(dirname(executable))) : dirname(executable);
    const info = lstatSync(current);
    check(info.isDirectory() && lstatSync(executable).isFile());
    packageIdentity(current, host, host.version);
    if (uid !== undefined) {
        const parent = lstatSync(dirname(current));
        check(info.uid === uid && !(info.mode & 0o002) && !(parent.mode & 0o002) &&
            (parent.uid === uid || (platform === 'darwin' && dirname(current) === '/Applications' && parent.uid === 0)));
    }
    return current;
}

async function command(file: string, args: string[], signal: AbortSignal, cwd: string): Promise<string> {
    const { stdout } = await execute(file, args, { signal, cwd, timeout: 120_000, killSignal: 'SIGKILL',
        encoding: 'utf8', maxBuffer: 8 * 1024 * 1024, env: { PATH: '/usr/bin:/bin', LC_ALL: 'C' } });
    return stdout.trimEnd();
}

async function unpack(host: Identity, archive: string, work: string, current: string, version: string, signal: AbortSignal) {
    const mac = host.platform === 'darwin';
    const root = basename(current);
    const names = (await command('/usr/bin/tar', ['-tf', archive], signal, work)).split('\n');
    check(names.length > 1 && names.length <= 100_000 && names.every(path => path.startsWith(root + '/') &&
        !/[\0-\x1f\\]/.test(path) && !path.split('/').includes('..') && !path.includes('//')));
    const payload = join(work, 'payload');
    await mkdir(payload, { mode: 0o700 });
    if (mac) await command('/usr/bin/ditto', ['-x', '-k', archive, payload], signal, work);
    else await command('/usr/bin/tar', ['-xzf', archive, '--no-same-owner', '--no-same-permissions'], signal, payload);
    const next = join(payload, root);
    check((await readdir(payload)).length === 1 && (await lstat(next)).isDirectory());
    const real = await realpath(next);
    const checksums: string[] = [];
    const directories = [next];
    let bytes = 0;
    while (directories.length) {
        const dir = directories.pop()!;
        for (const name of await readdir(dir)) {
            signal.throwIfAborted();
            check(!/[\0-\x1f\\]/.test(name));
            const path = join(dir, name);
            const info = await lstat(path);
            if (info.isSymbolicLink()) {
                check(mac && (await realpath(path)).startsWith(real + sep));
                continue;
            }
            bytes += info.size;
            check(bytes <= 3 * 1024 ** 3 && info.uid === process.getuid?.() &&
                !(info.mode & 0o6002) && (info.isDirectory() || (info.isFile() && info.nlink === 1)));
            if (info.isDirectory()) directories.push(path);
            else if (!mac) {
                const digest = createHash('sha256');
                for await (const chunk of createReadStream(path, { signal })) digest.update(chunk);
                checksums.push(digest.digest('hex') + '  .' + path.slice(next.length));
            }
        }
    }
    const binary = await lstat(join(next, mac ? 'Contents/MacOS/SSCPay Wallet' : 'sscpay-wallet'));
    check(binary.isFile() && (binary.mode & 0o100));
    packageIdentity(next, host, version);
    if (mac) {
        const plist = join(next, 'Contents/Info.plist');
        const field = (key: string) => command('/usr/bin/plutil', ['-extract', key, 'raw', '-o', '-', plist], signal, work);
        check(await field('CFBundleIdentifier') === 'com.sscpay.wallet' && await field('CFBundleShortVersionString') === version);
        await command('/usr/bin/codesign', ['--verify', '--deep', '--strict', next], signal, work);
    } else {
        const unit = join(host.config, 'systemd/user', service);
        pathCheck(unit);
        const definition = await readFile(unit);
        check((await lstat(unit)).isFile() && definition.equals(await readFile(join(current, service))) &&
            definition.equals(await readFile(join(next, service))));
        check(checksums.length > 0);
        await writeFile(join(work, 'checksums'), checksums.join('\n') + '\n', { mode: 0o600, flag: 'wx' });
    }
    await unlink(archive);
}

interface Stage {
    host: Identity;
    update: VerifiedUpdate;
    current: string;
    work: string;
}

// All scripts and command strings are fixed, arguments are assigned by the main process.
// Pass only the platform-specific environment needed for starting the installed wallet.
async function startHelper({ host, update, current, work }: Stage, signal: AbortSignal): Promise<void> {
    const parent = String(process.pid);
    const base = { PATH: '/usr/bin:/bin', HOME: host.home };
    const args = [work, current, parent, host.platform, basename(current)];
    if (host.platform === 'linux') {
        // The wallet.service control group is killed on exit. A transient user unit survives it.
        check(!/[$%\x00-\x1f]/.test(work));
        const script = join(work, 'install.sh');
        await writeFile(script, unixHandoff, { flag: 'wx', mode: 0o600 });
        const env = { ...base, XDG_RUNTIME_DIR: '/run/user/' + process.getuid!() };
        const { stdout } = await execute('/usr/bin/systemctl', ['--user', 'show', '--property=FragmentPath', '--value', service],
            { env, signal, encoding: 'utf8', timeout: 5000 });
        check(stdout.trimEnd() === join(host.config, 'systemd/user', service));
        await execute('/usr/bin/systemd-run', ['--user', '--quiet', '--collect', '--unit=sscpay-update-' + randomUUID(),
            '--property=Type=exec', '--property=NoNewPrivileges=yes', '--property=UMask=0077', '/bin/sh', script, ...args],
            { env, signal, timeout: 10_000 });
    } else {
        const windows = host.platform === 'win32';
        const system = process.env.SystemRoot ?? '';
        if (windows) check(windowsFilePath(system));
        const program = windows ? join(system, 'System32/WindowsPowerShell/v1.0/powershell.exe') : '/bin/sh';
        const env = windows ? {
            SystemRoot: system, WINDIR: system, PATH: join(system, 'System32') + ';' + system,
            USERPROFILE: host.home, APPDATA: host.config, LOCALAPPDATA: join(host.home, 'AppData/Local'),
            TEMP: join(host.home, 'AppData/Local/Temp'), TMP: join(host.home, 'AppData/Local/Temp'),
            WALLET_STAGE: work, WALLET_PARENT: parent, WALLET_PROGRAM: current, WALLET_CERT: host.certificate,
            WALLET_DIGEST: update.sha256, WALLET_VERSION: update.version, WALLET_OLD: host.version, WALLET_PUBLIC: host.publicKey,
        } : base;
        const child = spawn(program, windows ? ['-NoLogo', '-NoProfile', '-NonInteractive', '-Command', windowsHandoff] :
            ['-c', unixHandoff, 'sscpay-install', ...args], { detached: true, windowsHide: true, cwd: dirname(work), stdio: 'ignore', env });
        let failed = false;
        child.once('error', () => { failed = true; });
        child.unref();
        for (let i = 0; i < 300 && !lstatSync(join(work, 'ready'), { throwIfNoEntry: false }); i++) {
            check(!failed && child.exitCode === null && child.signalCode === null);
            await delay(100, undefined, { signal });
        }
        return;
    }
    for (let i = 0; i < 100 && !lstatSync(join(work, 'ready'), { throwIfNoEntry: false }); i++) {
        await delay(100, undefined, { signal });
    }
}

export async function prepareInstallation(update: VerifiedUpdate, signal: AbortSignal,
    host: Identity = runtime(), prepare = startHelper): Promise<{ launch(): void; cancel(): void }> {
    signal.throwIfAborted();
    const current = installation(host, update);
    const work = await mkdtemp(join(dirname(current), '.sscpay-update-'));
    let settled = false;
    const cancel = () => {
        if (settled) return;
        settled = true;
        signal.removeEventListener('abort', cancel);
        void rm(work, { recursive: true, force: true, maxRetries: 4 }).catch(() => {});
    };
    try {
        const archive = join(work, update.file);
        await copyFile(update.path, archive, constants.COPYFILE_EXCL);
        if (host.platform !== 'win32') await chmod(archive, 0o600);
        const verifier = new UpdateDownload({ directory: work, publicKey: host.publicKey, version: host.version, platform: update.platform });
        await verifier.verify({ ...update, path: archive }, signal);
        if (host.platform === 'win32') await rename(archive, join(work, 'setup.exe'));
        else await unpack(host, archive, work, current, update.version, signal);
        signal.throwIfAborted();
        await prepare({ host, update, current, work }, signal);
        const ready = join(work, 'ready');
        const witness = await lstat(ready);
        check(witness.isFile() && witness.nlink === 1);
        signal.throwIfAborted();
        signal.addEventListener('abort', cancel, { once: true });
        return {
            cancel,
            launch() {
                signal.throwIfAborted();
                check(!settled && installation(host, update) === current);
                const entry = lstatSync(ready);
                check(entry.isFile() && entry.nlink === 1 && entry.ino === witness.ino && entry.dev === witness.dev);
                writeFileSync(join(work, 'commit'), '', { flag: 'wx', mode: 0o600, flush: true });
                settled = true;
                signal.removeEventListener('abort', cancel);
            },
        };
    } catch (error) {
        cancel();
        throw error;
    }
}
