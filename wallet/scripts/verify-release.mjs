import { createHash, createPublicKey, verify } from 'node:crypto';
import { createReadStream, lstatSync, readFileSync } from 'node:fs';
import { basename } from 'node:path';

const formats = new Map([['darwin-arm64', 'zip'], ['linux-x64', 'tar.gz'], ['win32-x64', 'exe']]);
export const platforms = Object.freeze([...formats.keys()]);

export function versionNumber(value) {
    if (typeof value !== 'string' || !/^(?:0|[1-9]\d{0,5})(?:\.(?:0|[1-9]\d{0,5})){2}$/.test(value)) throw Error('版本号无效');
    return value.split('.').reduce((count, part) => count * 1000000n + BigInt(part), 0n);
}

export function archiveName(platform, version) {
    versionNumber(version);
    if (!formats.has(platform)) throw Error('平台无效');
    return 'SSCPay-Wallet-' + version + '-' + platform + '-candidate.' + formats.get(platform);
}

function releaseBase(version) {
    if (typeof version !== 'string') throw Error('无效版本');
    const base = version.replace(/-dev\.[0-9a-f]{40}$/, '');
    versionNumber(base);
    return base;
}

export function releaseName(platform, version) {
    if (versionNumber(releaseBase(version)) <= versionNumber('0.8.0') || !formats.has(platform)) throw Error('平台或正式版本号无效');
    return 'SSCPay-Wallet-' + version + '-' + platform + '.' + formats.get(platform);
}

function size(path, maximum) {
    const info = lstatSync(path);
    if (!info.isFile() || info.size === 0 || info.size > maximum) throw Error('文件无效');
    return info.size;
}

export async function sha256(path) {
    const hash = createHash('sha256');
    for await (const chunk of createReadStream(path)) hash.update(chunk);
    return hash.digest('hex');
}

export async function manifest(archive, version) {
    const file = basename(archive);
    const base = releaseBase(version);
    const candidate = base === version ? platforms.find(target => archiveName(target, version) === file) : undefined;
    const platform = candidate ?? (versionNumber(base) > versionNumber('0.8.0') &&
        platforms.find(target => releaseName(target, version) === file));
    if (!platform) throw Error('安装包与指定版本不符');
    const data = {
        format: candidate ? 'sscpay-wallet-candidate-v1' : base === version ? 'sscpay-wallet-release-v1' : 'sscpay-wallet-dev-v1',
        version, platform, file,
        bytes: size(archive, 1024 ** 3), sha256: await sha256(archive),
    };
    return Buffer.from(JSON.stringify(data, null, 2) + '\n');
}

// Run from a trusted checkout. Neither the public key nor the target version comes from the download.
export async function verifyRelease(archive, trustedPublicKey, expectedVersion) {
    const installed = JSON.parse(readFileSync(new URL('../package.json', import.meta.url), 'utf8')).version;
    if (versionNumber(releaseBase(expectedVersion)) < versionNumber(installed)) throw Error('拒绝安装低于当前版本的钱包');
    size(trustedPublicKey, 1024);
    const pem = readFileSync(trustedPublicKey, 'utf8');
    if (!pem.startsWith('-----BEGIN PUBLIC KEY-----')) throw Error('需提供独立可信的发布公钥');
    const key = createPublicKey(pem);
    if (key.asymmetricKeyType !== 'ed25519') throw Error('发布公钥类型错误');
    size(archive + '.json', 2048);
    const signed = readFileSync(archive + '.json');
    if (size(archive + '.sig', 64) !== 64 || !verify(null, signed, key, readFileSync(archive + '.sig'))) {
        throw Error('发布签名不匹配');
    }
    if (!signed.equals(await manifest(archive, expectedVersion))) throw Error('安装包与签名清单不符');
    return JSON.parse(signed).format;
}

if (import.meta.main) {
    try {
        if (process.argv.length !== 5) throw Error('参数应为安装包、可信公钥、预期版本');
        const format = await verifyRelease(...process.argv.slice(2));
        console.log(format === 'sscpay-wallet-release-v1'
            ? '正式包签名、版本与摘要核验通过。'
            : format === 'sscpay-wallet-dev-v1' ? '测试版签名、源码版本与摘要核验通过，仅供测试网络使用。'
                : '候选包签名、版本与摘要核验通过，仅供隔离验收。');
    } catch {
        console.error('验签失败，请停止安装。请核对安装包、清单、签名、独立可信公钥和预期版本。');
        process.exitCode = 1;
    }
}
