import { createPublicKey } from 'node:crypto';
import { lstatSync, readFileSync, realpathSync } from 'node:fs';
import { dirname, isAbsolute, join } from 'node:path';
import { parseEnv } from 'node:util';
import { updateTrust } from './release.mjs';

function checkPath(path, directory = false) {
    const info = lstatSync(path);
    if (realpathSync(path) !== path || info.uid !== process.geteuid() || (info.mode & 0o077) ||
        (directory ? !info.isDirectory() : !info.isFile() || info.nlink !== 1 || info.size < 1 || info.size > 65536)) {
        throw Error('签名材料的权限或路径无效');
    }
    return path;
}

function publicPins(root, channel) {
    const dir = checkPath(join(root, channel), true);
    const publicPath = checkPath(join(dir, 'release-public.pem'));
    const key = createPublicKey(readFileSync(publicPath));
    const publicKey = Buffer.from(key.export({ format: 'jwk' }).x, 'base64url').toString('base64');
    const fingerprint = readFileSync(checkPath(join(dir, 'windows/windows.sha256')), 'utf8').trim();
    const server = parseEnv(readFileSync(checkPath(join(dir, 'server.env.example')), 'utf8'));
    if (key.asymmetricKeyType !== 'ed25519' || server.WALLET_RELEASE_CHANNEL !== channel ||
        server.WALLET_RELEASE_PUBLIC_KEY !== publicKey) throw Error('签名渠道或发布公钥不符');
    const { windowsCertSha256 } = updateTrust('main', {
        WALLET_RELEASE_PUBLIC_KEY: publicKey, WALLET_WINDOWS_CERT_SHA256: fingerprint,
    });
    return { dir, publicPath, publicKey, fingerprint: windowsCertSha256 };
}

// The old initializer kept the same public files and a separate Base64 copy for each signing job.
export function signingMaterial(root, channel) {
    if (!isAbsolute(root) || !['dev', 'main'].includes(channel)) throw Error('请选择仓库外的签名根目录');
    checkPath(root, true);
    for (let current = root; current !== '/'; current = dirname(current)) {
        if (lstatSync(join(current, '.git'), { throwIfNoEntry: false })) throw Error('签名密钥不能存放于项目目录');
    }
    const pins = publicPins(root, channel);
    const other = publicPins(root, channel === 'dev' ? 'main' : 'dev');
    if (pins.publicKey === other.publicKey || pins.fingerprint === other.fingerprint) {
        throw Error('两个渠道的发布密钥和证书必须独立');
    }
    const { dir } = pins;
    const prefix = channel === 'dev' ? 'wallet-dev-' : 'wallet-';
    const legacy = lstatSync(join(dir, 'github-secrets'), { throwIfNoEntry: false });
    const key = checkPath(legacy ? join(dir, 'github-secrets', prefix + 'publish/WALLET_RELEASE_SIGNING_KEY')
        : join(dir, 'release-private.pk8'));
    const pass = checkPath(legacy ? join(dir, 'github-secrets', prefix + 'windows/WALLET_WINDOWS_PFX_PASSWORD')
        : join(dir, 'windows/password'));
    const cert = checkPath(join(dir, 'windows/windows.pfx'));

    // Open each secret only when its signing step runs. Never use child-process arguments or environment variables.
    return {
        ...pins,
        privateKey: () => legacy ? readFileSync(key, 'utf8').trim() : readFileSync(key),
        windows: () => ({ pfx: readFileSync(cert), password: readFileSync(pass, 'utf8') }),
    };
}
