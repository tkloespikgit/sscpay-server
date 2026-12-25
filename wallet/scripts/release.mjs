import { execFileSync } from 'node:child_process';
import { createHash, createPrivateKey, createPublicKey, sign, verify } from 'node:crypto';
import { existsSync, readFileSync, renameSync, unlinkSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { manifest, platforms, releaseName, versionNumber } from './verify-release.mjs';

export function releaseChannel(env = process.env) {
    const channel = env.WALLET_RELEASE_CHANNEL;
    if (!['main', 'dev'].includes(channel)) throw Error('发布渠道必须为 main 或 dev');
    return channel;
}

// Only these public pins travel with the installed main release.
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

export const releaseUiFiles = ['ui/index.html', 'dist/src/renderer.js', 'dist/src/core/network-presets.js'];

function releasePresets(text, main) {
    const source = text.match(/^const catalog = (\{[\s\S]*?^\});$/m);
    if (!source) throw Error('找不到钱包网络预设');
    const catalog = JSON.parse(source[1]);
    if (catalog.omitted.length) throw Error('网络预设已按渠道生成');
    for (const [network, { url, tatumUrl }] of Object.entries(catalog.nodes)) {
        if (!/-(mainnet|testnet|sepolia|shasta)$/.test(network) ||
            (tatumUrl !== undefined && tatumUrl !== 'https://' + network + '.gateway.tatum.io') ||
            new URL(url).href.replace(/\/+$/, '') !== url) throw Error('钱包网络预设无效');
        if (network.endsWith('-mainnet') !== main) {
            catalog.omitted.push(createHash('sha256').update(url).digest('hex'));
            if (tatumUrl) catalog.omitted.push(createHash('sha256').update(tatumUrl).digest('hex'));
            delete catalog.nodes[network];
        }
    }
    if (!catalog.omitted.length || !Object.keys(catalog.nodes).length) throw Error('缺少钱包网络预设');
    return text.replace(source[0], () => 'const catalog = ' + JSON.stringify(catalog) + ';');
}

// Stamp only the disposable staging tree. Unpackaged source can exercise both environments.
export function releaseUi(path, text, version, stable, channel = 'main') {
    versionNumber(version);
    if (!['main', 'dev'].includes(channel) && (stable || channel !== 'candidate')) throw Error('无效发布渠道');
    const main = stable && channel === 'main';
    if (path === 'dist/src/core/network-presets.js') return releasePresets(text, main);
    const label = main ? '正式发布版 · 主网默认只读' : (stable ? '测试发布版' : '验收候选版') + ' · 仅限测试网';
    if (path === 'ui/index.html') {
        if (!/v\d+\.\d+\.\d+<\/span>/.test(text)) throw Error('找不到钱包版本标识');
        const footer = '验收候选版　·　主网交易默认关闭';
        if (!text.includes('<html lang="zh-CN">') || !text.includes('<title>SSCPay Wallet</title>') ||
            !text.includes(footer) || !text.includes('id="mainnetState">主网只读')) throw Error('找不到钱包发布标识');
        text = text.replace(/v\d+\.\d+\.\d+<\/span>/, 'v' + version + '</span>')
            .replace('<html lang="zh-CN">', '<html lang="zh-CN" data-channel="' + (main ? 'main' : 'dev') + '">')
            .replace(footer, label);
        if (!main) text = text.replace('id="mainnetState">主网只读', 'id="mainnetState">仅限测试网');
        if (stable && !main) text = text.replace('<title>SSCPay Wallet</title>', '<title>SSCPay Wallet Dev</title>');
        return text;
    }
    if (!text.includes('验收候选版')) throw Error('找不到钱包发布标识');
    return text.replaceAll('验收候选版', label);
}

export function isUpgrade(version, previous) {
    return versionNumber(version) > versionNumber('0.8.0') &&
        (previous === null || versionNumber(version) > versionNumber(previous));
}

const validHash = hash => typeof hash === 'string' && /^[a-f0-9]{40}$/.test(hash) && !/^0+$/.test(hash);

export function buildVersion(version, channel, tree) {
    if (!isUpgrade(version, null) || version.split('.').some(n => Number(n) > 65535)) throw Error('无效安装版本');
    if (channel === 'main') return version;
    if (channel !== 'dev' || !validHash(tree)) throw Error('无效测试版本');
    return version + '-dev.' + tree;
}

export function releaseSource(project, channel) {
    const git = (...args) => execFileSync('git', args, { cwd: project, encoding: 'utf8', stdio: 'pipe' }).trim();
    if (!['main', 'dev'].includes(channel) || git('branch', '--show-current') !== channel) {
        throw Error('请在同名 main 或 dev 分支打包');
    }
    if (git('status', '--porcelain', '--untracked-files=all', '--', '.')) {
        throw Error('请先提交 wallet/ 内的全部变更');
    }
    const tree = git('rev-parse', 'HEAD:wallet');
    if (!validHash(tree)) throw Error('钱包源码版本无效');
    const { name, version } = JSON.parse(git('show', tree + ':package.json'));
    const lock = JSON.parse(git('show', tree + ':package-lock.json'));
    if (name !== 'sscpay-wallet' || version !== lock.version || version !== lock.packages[''].version ||
        name !== lock.name || name !== lock.packages[''].name) throw Error('钱包名称或锁文件版本未同步');
    return { version, tree, release: buildVersion(version, channel, tree) };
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
    const bytes = Buffer.isBuffer(encodedKey) ? encodedKey : Buffer.from(encodedKey, 'base64');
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
