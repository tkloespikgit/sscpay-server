import { execFileSync } from 'node:child_process';
import { existsSync, lstatSync, mkdirSync, readFileSync, readdirSync, renameSync, writeFileSync } from 'node:fs';
import { join, resolve } from 'node:path';
import { releaseName, versionNumber } from './verify-release.mjs';
import { releaseChannel } from './release-ci.mjs';

const project = resolve(import.meta.dirname, '..');
const { version } = JSON.parse(readFileSync(join(project, 'package.json')));
const windows = join(project, 'release/windows');
const installer = 'SSCPay-Wallet.exe';

function compile(dir, uninstaller, channel) {
    versionNumber(version);
    if (version.split('.').some(part => Number(part) > 65535)) throw Error('Windows 的版本字段不能超过 65535');
    const args = ['-NOCD', '-WX', '-V2', '-DVERSION=' + version];
    if (channel === 'dev') args.push('-DDEV');
    if (uninstaller) args.push('-DUNINSTALLER');
    execFileSync('makensis', [...args, join(project, 'scripts/windows.nsi')], { cwd: dir, stdio: 'inherit' });
}

// Generate explicit deletes for packaged files. A merchant's backup is never in this list.
function removalList(folder) {
    const paths = readdirSync(folder, { recursive: true }).sort().reverse();
    return paths.map(path => {
        const item = lstatSync(join(folder, path));
        if ((!item.isFile() && !item.isDirectory()) || /["$\\\r\n]/.test(path)) throw Error('Windows 安装路径无效');
        return (item.isDirectory() ? 'RMDir' : 'Delete') + ' "$INSTDIR\\' + path.replaceAll('/', '\\') + '"';
    }).join('\n') + '\n';
}

export function stageWindows(dir, runtime, channel, archive) {
    if (process.platform !== 'darwin') throw Error('请在 macOS 上交叉构建 Windows 版');
    const app = join(dir, 'app');
    renameSync(runtime, app);
    execFileSync('sips', ['-s', 'format', 'ico', '-z', '256', '256', join(project, 'ui/logo.png'),
        '--out', join(app, 'wallet.ico')]);
    writeFileSync(join(dir, 'remove.nsh'), removalList(app));
    compile(dir, true, channel);
    if (!lstatSync(join(dir, 'Uninstall.exe')).isFile()) throw Error('缺少卸载程序');
    if (channel !== 'candidate') {
        if (existsSync(windows)) throw Error('请使用干净的 Windows 构建目录');
        // Move only the runtime and generated uninstaller to the signing job.
        const stage = join(dir, 'windows');
        mkdirSync(stage);
        renameSync(app, join(stage, 'app'));
        renameSync(join(dir, 'Uninstall.exe'), join(stage, 'Uninstall.exe'));
        renameSync(stage, windows);
        return;
    }
    assembleWindows(dir, archive);
}

export function assembleWindows(dir, output, channel = 'candidate') {
    if (existsSync(output) || existsSync(output + '.sig') || existsSync(join(dir, installer))) {
        throw Error('拒绝覆盖已有发布文件');
    }
    const pkg = JSON.parse(readFileSync(join(dir, 'app/resources/app/package.json')));
    const dev = channel === 'dev';
    if (pkg.name !== (dev ? 'sscpay-wallet-dev' : 'sscpay-wallet') || pkg.version !== version ||
        pkg.productName !== (dev ? 'SSCPay Wallet Dev' : 'SSCPay Wallet') || pkg.releaseChannel !== channel ||
        pkg.mainnetEligible !== (channel === 'main')) throw Error('Windows 版本或发布通道与代码不匹配');
    compile(dir, false, channel);
    renameSync(join(dir, installer), output);
}

// Called on a fresh build runner after both payload executables have been signed.
if (import.meta.main) {
    const output = join(project, 'release/stable', releaseName('win32-x64', version));
    mkdirSync(join(project, 'release/stable'), { recursive: true });
    assembleWindows(windows, output, releaseChannel());
}
