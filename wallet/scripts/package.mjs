import { execFileSync } from 'node:child_process';
import { copyFileSync, cpSync, existsSync, lstatSync, mkdirSync, mkdtempSync, readFileSync, readdirSync,
    renameSync, rmSync, unlinkSync, writeFileSync } from 'node:fs';
import { homedir } from 'node:os';
import { join, resolve } from 'node:path';
import { archiveName, manifest, releaseName, sha256 } from './verify-release.mjs';
import { releaseChannel, releaseUi, updateTrust } from './release.mjs';
import { stageWindows } from './windows-installer.mjs';

const project = resolve(import.meta.dirname, '..');
const stable = process.argv[3] === '--stage-release';
const channel = stable ? releaseChannel() : 'candidate';
const dev = channel === 'dev';
const cacheRoot = join(project, 'release');
const release = stable ? join(cacheRoot, 'stable') : cacheRoot;
const pkg = JSON.parse(readFileSync(join(project, 'package.json'), 'utf8'));
const productName = dev ? 'SSCPay Wallet Dev' : pkg.productName;
const packageName = dev ? 'sscpay-wallet-dev' : pkg.name;
const bundleId = dev ? 'com.sscpay.wallet.dev' : 'com.sscpay.wallet';
const lock = JSON.parse(readFileSync(join(project, 'package-lock.json'), 'utf8'));
const electron = pkg.devDependencies.electron;
const platform = process.argv[2];
const mac = platform === 'darwin-arm64';
const win = platform === 'win32-x64';
const filename = (stable ? releaseName : archiveName)(platform, pkg.version);
const zip = 'electron-v' + electron + '-' + platform + '.zip';
const checksum = JSON.parse(readFileSync(join(project, 'node_modules/electron/checksums.json'), 'utf8'))[zip];

function run(command, args, cwd) {
    execFileSync(command, args, { cwd, stdio: ['ignore', 'pipe', 'inherit'], env: { ...process.env, COPYFILE_DISABLE: '1' } });
}

async function electronArchive() {
    const cache = process.platform === 'darwin' ? join(homedir(), 'Library/Caches/electron')
        : join(process.env.XDG_CACHE_HOME || join(homedir(), '.cache'), 'electron');
    const local = join(cacheRoot, 'cache', zip);
    const paths = [local];
    if (existsSync(cache)) {
        for (const item of readdirSync(cache)) paths.push(join(cache, item, zip));
    }
    let file = paths.find(path => existsSync(path) && lstatSync(path).isFile());
    if (!file) {
        const url = 'https://github.com/electron/electron/releases/download/v' + electron + '/' + zip;
        if (!stable) throw Error('请先下载官方运行包到 release/cache/。' + url);
        const temp = mkdtempSync(join(cacheRoot, 'cache', '.download-'));
        try {
            const incoming = join(temp, zip);
            run('curl', ['-fsSL', '--proto', '=https', '--retry', '3', '--max-time', '300', '-o', incoming, url]);
            if (await sha256(incoming) !== checksum) throw Error('Electron 下载摘要不符');
            renameSync(incoming, local);
            file = local;
        } finally {
            rmSync(temp, { recursive: true, force: true });
        }
    }
    if (lock.packages['node_modules/electron'].version !== electron || await sha256(file) !== checksum) {
        throw Error('Electron 版本或摘要不符');
    }
    return file;
}

// Compile to a fresh directory, not an existing dist/ or the developer's node_modules/.
function stageApp(tmp, resources) {
    const app = join(resources, 'app');
    mkdirSync(join(app, 'ui'), { recursive: true });
    for (const asset of ['index.html', 'styles.css', 'logo.png']) {
        const path = join(project, 'ui', asset);
        if (!lstatSync(path).isFile()) throw Error('界面资源无效');
        copyFileSync(path, join(app, 'ui', asset));
    }
    const compiled = join(tmp, 'compiled');
    run(join(project, 'node_modules/.bin/tsc'), ['-p', 'tsconfig.json', '--outDir', compiled], project);
    cpSync(join(compiled, 'src'), join(app, 'dist/src'), { recursive: true });
    for (const path of ['ui/index.html', 'dist/src/renderer.js']) {
        const output = join(app, path);
        writeFileSync(output, releaseUi(path, readFileSync(output, 'utf8'), pkg.version, stable, dev ? 'dev' : 'main'));
    }
    for (const file of ['package.json', 'package-lock.json']) copyFileSync(join(project, file), join(app, file));
    run('npm', ['ci', '--offline', '--ignore-scripts', '--omit=dev', '--no-audit', '--no-fund'], app);
    unlinkSync(join(app, 'package-lock.json'));
    unlinkSync(join(app, 'node_modules/.package-lock.json'));
    const { version, type, main, dependencies } = pkg;
    writeFileSync(join(app, 'package.json'), JSON.stringify({ name: packageName, productName, version, type, main, dependencies,
        releaseChannel: channel, mainnetEligible: channel === 'main', ...updateTrust(channel) }));
    const packages = Object.entries(lock.packages).filter(([path, item]) => path && !item.dev)
        .map(([path, { version, integrity, license }]) => ({ path, version, integrity, license }));
    writeFileSync(join(app, 'components.json'), JSON.stringify({ electron, zip, checksum, packages }, null, 2));
    unlinkSync(join(resources, 'default_app.asar'));
}

// Electron 45 fuse wire v1. Refuse a changed binary layout until reviewed.
function harden(binary) {
    const bytes = readFileSync(binary);
    const marker = Buffer.from('dL7pKGdnNz796PbbjQWNKmHXBZaB9tsX');
    const at = bytes.indexOf(marker);
    const offset = at + marker.length;
    if (at < 0 || bytes.lastIndexOf(marker) !== at || bytes[offset] !== 1 || bytes[offset + 1] !== 9) {
        throw Error('Electron 安全开关不兼容');
    }
    // RunAsNode, EnableNodeOptionsEnvironmentVariable, EnableNodeCliInspectArguments, GrantFileProtocolExtraPrivileges.
    for (const index of [0, 2, 3, 7]) {
        if (bytes[offset + 2 + index] !== 0x31) throw Error('Electron 安全开关异常');
        bytes[offset + 2 + index] = 0x30;
    }
    writeFileSync(binary, bytes);
}

function buildMac(tmp, runtime, archive) {
    if (process.platform !== 'darwin' || process.arch !== 'arm64') throw Error('请在 Apple Silicon Mac 上使用 arm64 Node.js 构建');
    const bundle = join(tmp, productName + '.app');
    renameSync(join(runtime, 'Electron.app'), bundle);
    const contents = join(bundle, 'Contents');
    const resources = join(contents, 'Resources');
    stageApp(tmp, resources);
    for (const name of ['LICENSE', 'LICENSES.chromium.html']) copyFileSync(join(runtime, name), join(resources, name));
    const plist = join(contents, 'Info.plist');
    renameSync(join(contents, 'MacOS/Electron'), join(contents, 'MacOS', productName));
    const fields = {
        CFBundleExecutable: productName,
        CFBundleName: productName, CFBundleDisplayName: productName, CFBundleIdentifier: bundleId,
        CFBundleShortVersionString: pkg.version, CFBundleVersion: pkg.version,
        LSApplicationCategoryType: 'public.app-category.finance',
    };
    for (const [key, value] of Object.entries(fields)) run('plutil', ['-replace', key, '-string', value, plist]);
    run('plutil', ['-remove', 'ElectronAsarIntegrity', plist]);
    const icons = join(tmp, 'wallet.iconset');
    mkdirSync(icons);
    for (const size of [16, 32, 128, 256, 512]) {
        for (const scale of [1, 2]) {
            const image = 'icon_' + size + 'x' + size + (scale === 2 ? '@2x' : '') + '.png';
            run('sips', ['-Z', String(size * scale), join(resources, 'app/ui/logo.png'), '--out', join(icons, image)]);
        }
    }
    run('iconutil', ['-c', 'icns', icons, '-o', join(resources, 'electron.icns')]);
    const framework = join(contents, 'Frameworks/Electron Framework.framework');
    harden(join(framework, 'Versions/A/Electron Framework'));
    const frameworks = join(contents, 'Frameworks');
    for (const helper of readdirSync(frameworks).filter(name => name.endsWith('.app'))) {
        const current = helper.slice(0, -4);
        const name = current.replace('Electron', productName);
        const dir = join(frameworks, helper, 'Contents');
        const info = join(dir, 'Info.plist');
        renameSync(join(dir, 'MacOS', current), join(dir, 'MacOS', name));
        run('plutil', ['-replace', 'CFBundleName', '-string', name, info]);
        run('plutil', ['-replace', 'CFBundleIdentifier', '-string', bundleId + '.helper', info]);
        run('plutil', ['-insert', 'CFBundleExecutable', '-string', name, info]);
        renameSync(join(frameworks, helper), join(frameworks, name + '.app'));
    }
    run('bash', [join(project, 'scripts/sign-mac.sh'), bundle, pkg.version, channel]);
    run('ditto', ['-c', '-k', '--norsrc', '--noextattr', '--noacl', '--keepParent', bundle, archive]);
}

function buildLinux(tmp, runtime, archive) {
    stageApp(tmp, join(runtime, 'resources'));
    const binary = join(runtime, packageName);
    renameSync(join(runtime, 'electron'), binary);
    harden(binary);
    const service = readFileSync(join(project, 'scripts/sscpay-wallet.service'), 'utf8');
    writeFileSync(join(runtime, packageName + '.service'), service.replaceAll('sscpay-wallet', packageName)
        .replace('SSCPay Wallet', productName));
    const owners = process.platform === 'darwin'
        ? ['--uid', '0', '--gid', '0', '--uname', 'root', '--gname', 'root']
        : ['--owner=0', '--group=0', '--numeric-owner'];
    run('tar', [...owners, '-czf', archive, packageName], tmp);
}

mkdirSync(release, { recursive: true });
const output = join(release, filename);
if (existsSync(output + '.sig') || (stable && existsSync(output))) throw Error('拒绝覆盖已有发布文件');
const source = await electronArchive();
const tmp = mkdtempSync(join(release, '.build-'));
try {
    const runtime = join(tmp, packageName);
    const archive = join(tmp, filename);
    run('unzip', ['-q', source, '-d', runtime]);
    if (mac) buildMac(tmp, runtime, archive);
    else if (win) {
        stageApp(tmp, join(runtime, 'resources'));
        const binary = join(runtime, pkg.productName + '.exe');
        renameSync(join(runtime, 'electron.exe'), binary);
        harden(binary);
        stageWindows(tmp, runtime, channel, archive);
    } else buildLinux(tmp, runtime, archive);
    if (stable) {
        if (!win) renameSync(archive, output);
        console.log(channel + ' 构建暂存完成，尚未签发三平台发布清单，不可分发。');
    } else {
        const data = await manifest(archive, pkg.version);
        writeFileSync(archive + '.json', data, { flag: 'wx' });
        renameSync(archive, output);
        renameSync(archive + '.json', output + '.json');
        console.log('仅供本地验收，缺少正式发布签名。', output, JSON.parse(data).sha256);
    }
} finally {
    rmSync(tmp, { recursive: true, force: true });
}
