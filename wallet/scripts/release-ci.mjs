import { execFileSync } from 'node:child_process';
import { createPrivateKey, createPublicKey, sign, verify } from 'node:crypto';
import { appendFileSync, existsSync, readFileSync, renameSync, unlinkSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { manifest, platforms, releaseName, versionNumber } from './verify-release.mjs';

export function releaseChannel(env = process.env) {
    const channel = env.WALLET_RELEASE_CHANNEL;
    if (!['main', 'dev'].includes(channel) || env.GITHUB_ACTIONS !== 'true' ||
        !['push', 'workflow_dispatch'].includes(env.GITHUB_EVENT_NAME) ||
        env.GITHUB_REF !== 'refs/heads/' + channel || env.GITHUB_REF_PROTECTED !== 'true') {
        throw Error('发布渠道与受保护分支不一致');
    }
    return channel;
}

// The signing jobs hold the private keys. Only these public pins travel with the installed main release.
export function updateTrust(channel, env = process.env) {
    if (channel !== 'main') return {};
    const { WALLET_RELEASE_PUBLIC_KEY: updatePublicKey, WALLET_WINDOWS_CERT_SHA256: certificate } = env;
    if (typeof updatePublicKey !== 'string' || !/^[A-Za-z0-9+/]{43}=$/.test(updatePublicKey) ||
        Buffer.from(updatePublicKey, 'base64').toString('base64') !== updatePublicKey ||
        !Buffer.from(updatePublicKey, 'base64').some(Boolean) ||
        typeof certificate !== 'string' || !/^[a-fA-F0-9]{64}$/.test(certificate) || /^0+$/.test(certificate)) {
        throw Error('正式包缺少独立更新验签公钥或 Windows 证书指纹。');
    }
    return { updatePublicKey, windowsCertSha256: certificate.toLowerCase() };
}

// Stamp the disposable staging tree only. The development UI always identifies itself as a candidate.
export function releaseUi(path, text, version, stable, channel = 'main') {
    versionNumber(version);
    if (!['main', 'dev'].includes(channel)) throw Error('无效发布渠道');
    if (path === 'ui/index.html') {
        if (!/v\d+\.\d+\.\d+<\/span>/.test(text)) throw Error('找不到钱包版本标识');
        text = text.replace(/v\d+\.\d+\.\d+<\/span>/, 'v' + version + '</span>');
        if (stable && channel === 'dev') {
            if (!text.includes('<html lang="zh-CN">') || !text.includes('<title>SSCPay Wallet</title>')) throw Error('缺少测试版标识');
            text = text.replace('<html lang="zh-CN">', '<html lang="zh-CN" data-channel="dev">')
                .replace('<title>SSCPay Wallet</title>', '<title>SSCPay Wallet Dev</title>');
        }
    }
    if (!text.includes('验收候选版')) throw Error('找不到钱包发布标识');
    if (!stable) return text;
    return text.replaceAll('验收候选版', channel === 'dev' ? '测试发布版 · 禁止主网转出' : '正式发布版 · 主网默认只读');
}

export function isUpgrade(version, previous) {
    return versionNumber(version) > versionNumber('0.8.0') &&
        (previous === null || versionNumber(version) > versionNumber(previous));
}

const git = (...args) => execFileSync('git', args, { encoding: 'utf8' }).trim();
const validHash = hash => typeof hash === 'string' && /^[a-f0-9]{40}$/.test(hash) && !/^0+$/.test(hash);

export function buildVersion(version, channel, tree) {
    if (!isUpgrade(version, null) || version.split('.').some(n => Number(n) > 65535)) throw Error('无效安装版本');
    if (channel === 'main') return version;
    if (channel !== 'dev' || !validHash(tree)) throw Error('无效测试版本');
    return version + '-dev.' + tree;
}

function checkVersion(version, release, channel, env) {
    if (env.GITHUB_EVENT_NAME === 'workflow_dispatch') {
        if (!validHash(env.EXPECTED_COMMIT) || env.EXPECTED_COMMIT !== env.GITHUB_SHA ||
            env.EXPECTED_RELEASE !== release) throw Error('补建版本与部署不一致');
    } else if (channel === 'main') {
        const base = env.PUSH_BASE;
        if (!validHash(base)) throw Error('无法确认推送前版本');
        const previous = git('ls-tree', '--name-only', base, '--', 'package.json')
            ? JSON.parse(git('show', base + ':wallet/package.json')).version : null;
        if (!isUpgrade(version, previous)) {
            console.log('未提升正式版本，跳过构建。');
            return;
        }
    } else if (validHash(env.PUSH_BASE) && git('ls-tree', '--name-only', env.PUSH_BASE, '--', '.') &&
        git('rev-parse', env.PUSH_BASE + ':wallet') === git('rev-parse', 'HEAD:wallet')) {
        console.log('钱包源码未变化，跳过重复测试包。');
        return;
    }
    const lock = JSON.parse(readFileSync('package-lock.json'));
    if (version !== lock.version || version !== lock.packages[''].version) throw Error('锁文件版本未同步');
    appendFileSync(env.GITHUB_OUTPUT, 'version=' + version + '\nrelease=' + release + '\n');
}

// No release key is present when the application, dependencies or packaging tests execute.
export async function prepareManifests(dir, version, targets = platforms) {
    for (const target of targets) {
        const path = join(dir, releaseName(target, version));
        writeFileSync(path + '.json', await manifest(path, version), { flag: 'wx' });
    }
}

// Native installers require a numeric version. Bind the tested bytes to the dev tree before signing.
export async function finalizeTestedFiles(dir, version, release, targets) {
    if (version === release) return;
    if (release !== buildVersion(version, 'dev', release.slice(-40))) throw Error('测试版本不匹配');
    for (const target of targets) {
        const path = join(dir, releaseName(target, version));
        const final = join(dir, releaseName(target, release));
        if (existsSync(final) || existsSync(final + '.json') || existsSync(path + '.sig') ||
            !readFileSync(path + '.json').equals(await manifest(path, version))) throw Error('测试包已变化');
        renameSync(path, final);
        unlinkSync(path + '.json');
        await prepareManifests(dir, release, [target]);
    }
}

export async function sealRelease(dir, version, encodedKey, expectedPublicKey) {
    const bytes = Buffer.from(encodedKey, 'base64');
    try {
        const key = createPrivateKey({ key: bytes, type: 'pkcs8', format: 'der' });
        const trusted = createPublicKey(key);
        if (key.asymmetricKeyType !== 'ed25519' ||
            Buffer.from(trusted.export({ format: 'jwk' }).x, 'base64url').toString('base64') !== expectedPublicKey) {
            throw Error('发布密钥与平台公钥不匹配');
        }
        const signatures = new Map();
        for (const target of platforms) {
            const path = join(dir, releaseName(target, version));
            const data = await manifest(path, version);
            if (!readFileSync(path + '.json').equals(data)) throw Error('安装包与构建清单不一致');
            const signature = sign(null, data, key);
            if (!verify(null, data, trusted, signature)) throw Error('签名自检失败');
            signatures.set(path + '.sig', signature);
        }
        for (const [file, signature] of signatures) writeFileSync(file, signature, { flag: 'wx' });
    } finally {
        bytes.fill(0);
    }
}

if (import.meta.main) {
    try {
        const env = process.env;
        const signingKey = env.WALLET_RELEASE_SIGNING_KEY;
        delete env.WALLET_RELEASE_SIGNING_KEY;
        const channel = releaseChannel(env);
        if (!validHash(env.GITHUB_SHA) || git('rev-parse', 'HEAD') !== env.GITHUB_SHA) throw Error();
        const { version, name } = JSON.parse(readFileSync('package.json'));
        if (name !== 'sscpay-wallet') throw Error();
        const release = buildVersion(version, channel, git('rev-parse', 'HEAD:wallet'));
        const dir = 'release/stable';
        switch (process.argv[2]) {
            case 'check': checkVersion(version, release, channel, env); break;
            case 'manifest-unix': await prepareManifests(dir, version, ['darwin-arm64', 'linux-x64']); break;
            case 'tested-unix': await finalizeTestedFiles(dir, version, release, ['darwin-arm64', 'linux-x64']); break;
            case 'manifest-windows':
                await prepareManifests(dir, version, ['win32-x64']);
                await finalizeTestedFiles(dir, version, release, ['win32-x64']);
                break;
            case 'seal': await sealRelease(dir, release, signingKey, env.WALLET_RELEASE_PUBLIC_KEY); break;
            default: throw Error();
        }
    } catch {
        console.error('发布检查失败，已停止。请核对受保护分支、源码版本、构建清单及独立签名配置。');
        process.exitCode = 1;
    }
}
