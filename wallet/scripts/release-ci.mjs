import { execFileSync } from 'node:child_process';
import { createPrivateKey, createPublicKey, sign, verify } from 'node:crypto';
import { appendFileSync, readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { manifest, platforms, releaseName, versionNumber } from './verify-release.mjs';

// Stamp the disposable staging tree only. The development UI always identifies itself as a candidate.
export function releaseUi(path, text, version, stable) {
    versionNumber(version);
    if (path === 'ui/index.html') {
        if (!/v\d+\.\d+\.\d+<\/span>/.test(text)) throw Error('找不到钱包版本标识');
        text = text.replace(/v\d+\.\d+\.\d+<\/span>/, 'v' + version + '</span>');
    }
    if (!text.includes('验收候选版')) throw Error('找不到钱包发布标识');
    return stable ? text.replaceAll('验收候选版', '正式发布版 · 主网默认只读') : text;
}

export function isUpgrade(version, previous) {
    return versionNumber(version) > versionNumber('0.8.0') &&
        (previous === null || versionNumber(version) > versionNumber(previous));
}

function checkVersion(version, base) {
    if (!/^[a-f0-9]{40}$/.test(base) || /^0+$/.test(base)) throw Error('无法确认推送前版本');
    const git = (...args) => execFileSync('git', args, { encoding: 'utf8' });
    const previous = git('ls-tree', '--name-only', base, '--', 'package.json')
        ? JSON.parse(git('show', base + ':wallet/package.json')).version : null;
    if (!isUpgrade(version, previous)) {
        console.log('未提升正式版本，跳过构建。');
        return;
    }
    const lock = JSON.parse(readFileSync('package-lock.json'));
    if (version !== lock.version || version !== lock.packages[''].version) throw Error('锁文件版本未同步');
    appendFileSync(process.env.GITHUB_OUTPUT, 'version=' + version + '\n');
}

// No release key is present when the application, dependencies or packaging tests execute.
export async function prepareManifests(dir, version, targets = platforms) {
    for (const target of targets) {
        const path = join(dir, releaseName(target, version));
        writeFileSync(path + '.json', await manifest(path, version), { flag: 'wx' });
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
        if (env.GITHUB_ACTIONS !== 'true' || env.GITHUB_EVENT_NAME !== 'push' ||
            env.GITHUB_REF !== 'refs/heads/main' || env.GITHUB_REF_PROTECTED !== 'true') throw Error();
        const { version } = JSON.parse(readFileSync('package.json'));
        const dir = 'release/stable';
        switch (process.argv[2]) {
            case 'check': checkVersion(version, env.PUSH_BASE); break;
            case 'manifest': await prepareManifests(dir, version); break;
            case 'manifest-unix': await prepareManifests(dir, version, ['darwin-arm64', 'linux-x64']); break;
            case 'manifest-windows': await prepareManifests(dir, version, ['win32-x64']); break;
            case 'seal': await sealRelease(dir, version, env.WALLET_RELEASE_SIGNING_KEY, env.WALLET_RELEASE_PUBLIC_KEY); break;
            default: throw Error();
        }
    } catch {
        console.error('正式版检查失败，已停止。请核对受保护分支、版本、三份构建清单及独立签名配置。');
        process.exitCode = 1;
    }
}
