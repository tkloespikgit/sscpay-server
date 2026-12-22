import { execFileSync } from 'node:child_process';
import { existsSync, linkSync, lstatSync, mkdirSync, mkdtempSync, rmSync, symlinkSync, unlinkSync, writeFileSync } from 'node:fs';
import { homedir } from 'node:os';
import { join, resolve } from 'node:path';
import { finalizeTestedFiles, prepareManifests, releaseSource, sealRelease } from './release.mjs';
import { signingMaterial } from './signing-material.mjs';
import { signWindows } from './sign-windows.mjs';
import { platforms, releaseName, sha256, verifyRelease } from './verify-release.mjs';

const project = resolve(import.meta.dirname, '..');
const output = join(project, 'release');
const bin = { PATH: process.env.PATH, COPYFILE_DISABLE: '1' };

export async function bundle(dir, release, publicPath, archive) {
    if (lstatSync(archive, { throwIfNoEntry: false })) throw Error('拒绝覆盖已有签名包');
    const files = [];
    for (const platform of platforms) {
        const name = releaseName(platform, release);
        await verifyRelease(join(dir, name), publicPath, release);
        files.push(name, name + '.json', name + '.sig');
    }
    const options = { cwd: dir, env: bin, stdio: 'pipe' };
    try {
        execFileSync('zip', ['-q', '-0', '-X', archive, ...files], options);
        if (lstatSync(archive).size > 1024 ** 3) throw Error('签名包超过 1 GiB');
        execFileSync('unzip', ['-tq', archive], options);
    } catch (error) {
        rmSync(archive, { force: true });
        throw error;
    }
}

function signFiles(files, keys) {
    const { pfx, password } = keys.windows();
    try {
        signWindows(files, pfx, password, keys.fingerprint);
    } finally {
        pfx.fill(0);
    }
}

async function build(temp, channel, source, keys, destination) {
    const { tree, version, release } = source;
    const wallet = join(temp, 'wallet');
    const stable = join(wallet, 'release/stable');
    const windows = join(wallet, 'release/windows');
    const archive = join(temp, 'bundle.zip');
    const env = {
        ...bin, HOME: homedir(), TMPDIR: process.env.TMPDIR, LANG: 'en_US.UTF-8', NSISDIR: process.env.NSISDIR,
        WALLET_RELEASE_CHANNEL: channel, WALLET_RELEASE_PUBLIC_KEY: keys.publicKey,
        WALLET_WINDOWS_CERT_SHA256: keys.fingerprint, WALLET_RELEASE_TEST: '1',
    };
    const options = { cwd: wallet, env, stdio: 'inherit' };
    const run = (...args) => execFileSync(process.execPath, args, options);
    const npm = (...args) => execFileSync('npm', args, options);

    // Export exactly the committed wallet tree. Only the runtime cache and PHP test dependencies are shared.
    mkdirSync(wallet);
    const tar = join(temp, 'wallet.tar');
    execFileSync('git', ['archive', '--format=tar', '--output=' + tar, tree], { cwd: resolve(project, '..'), env: bin });
    execFileSync('tar', ['-xf', tar], options);
    mkdirSync(join(wallet, 'release'));
    symlinkSync(join(output, 'cache'), join(wallet, 'release/cache'));
    symlinkSync(resolve(project, '../vendor'), join(temp, 'vendor'));
    npm('ci', '--ignore-scripts', '--prefer-offline', '--no-fund', '--no-audit');
    npm('audit', '--audit-level=high', '--registry=https://registry.npmjs.org/');
    run('node_modules/electron/install.js');
    npm('test');
    npm('run', 'test:desktop');

    console.log('正在构建和验证三平台安装包…');
    for (const platform of platforms) run('scripts/package.mjs', platform, '--stage-release');
    await prepareManifests(stable, version, ['darwin-arm64', 'linux-x64']);
    run('--test', 'test/packaged.e2e.mjs');

    const app = join(windows, 'app/SSCPay Wallet.exe');
    const uninstaller = join(windows, 'Uninstall.exe');
    const installer = join(stable, releaseName('win32-x64', version));
    signFiles([app, uninstaller], keys);
    const checks = {
        channel, version, release, certificateSha256: keys.fingerprint,
        appSha256: await sha256(app), uninstallerSha256: await sha256(uninstaller),
    };
    run('scripts/windows-installer.mjs');
    signFiles([installer], keys);
    checks.installerSha256 = await sha256(installer);
    await prepareManifests(stable, version, ['win32-x64']);
    run('--test', 'test/windows-package.e2e.mjs');

    if (releaseSource(project, channel).tree !== tree) throw Error('打包期间源码发生变化');
    await finalizeTestedFiles(stable, version, release, platforms);
    await sealRelease(stable, release, keys.privateKey(), keys.publicKey);
    await bundle(stable, release, keys.publicPath, archive);
    const metadata = archive + '.windows.json';
    writeFileSync(metadata, JSON.stringify(checks, null, 2) + '\n', { flag: 'wx', mode: 0o600 });
    // Publish only complete files, without replacing a prior release or another concurrent build.
    linkSync(metadata, destination + '.windows.json');
    try {
        linkSync(archive, destination);
    } catch (error) {
        unlinkSync(destination + '.windows.json');
        throw error;
    }
}

async function main(channel) {
    if (process.argv.length !== 3 || !['dev', 'main'].includes(channel)) throw Error('用法 npm run release -- main 或 dev');
    if (process.platform !== 'darwin' || process.arch !== 'arm64') throw Error('请在 Apple Silicon Mac 上使用 arm64 Node.js 构建');
    const source = releaseSource(project, channel);
    const destination = join(output, 'sscpay-wallet-signed-' + source.release + '.zip');
    if (existsSync(destination) || existsSync(destination + '.windows.json')) throw Error('本机已有该版本，请勿覆盖');
    for (const command of ['makensis', '7zz', 'osslsigncode', 'openssl', 'zip', 'php']) {
        try {
            execFileSync('which', [command], { env: bin, stdio: 'ignore' });
        } catch {
            throw Error('缺少本机构建工具 ' + command);
        }
    }
    if (!existsSync(resolve(project, '../vendor/autoload.php'))) throw Error('请先安装项目 Composer 依赖');
    let keys;
    try {
        keys = signingMaterial(process.env.WALLET_SIGNING_DIR || join(homedir(), 'SSCPay-Signing'), channel);
    } catch {
        throw Error('请核对 WALLET_SIGNING_DIR、两个渠道的签名材料、文件权限和公钥配置');
    }
    console.log('准备构建', source.release, '钱包源码', source.tree);
    mkdirSync(join(output, 'cache'), { recursive: true });
    const temp = mkdtempSync(join(output, '.release-'));
    try {
        await build(temp, channel, source, keys, destination);
    } catch {
        throw Error('本机发布失败，请检查上述测试结果、工具、签名材料和可用空间');
    } finally {
        rmSync(temp, { recursive: true, force: true });
    }
    console.log('仅上传签名包', destination);
    console.log('独立 Windows x64 验收信息（请另行安全传递）', destination + '.windows.json');
}

if (import.meta.main) {
    try {
        await main(process.argv[2]);
    } catch (error) {
        console.error(error.message);
        process.exitCode = 1;
    }
}
