import { execFileSync } from 'node:child_process';
import { createHash, generateKeyPairSync, randomBytes } from 'node:crypto';
import { lstatSync, mkdirSync, realpathSync, rmSync, writeFileSync } from 'node:fs';
import { dirname, isAbsolute, join, resolve } from 'node:path';
import { parseArgs } from 'node:util';

const usage = 'npm run signing:init -- "$HOME/SSCPay-Signing"';
const repository = realpathSync(new URL('../../', import.meta.url));
const certificateTool = join(repository, 'wallet/scripts/create-windows-certificate.sh');
const childOptions = {
    env: { PATH: process.env.PATH, LC_ALL: 'C' },
    stdio: 'pipe', timeout: 120000,
};

class SetupError extends Error {}

function destination(path) {
    if (!isAbsolute(path) || path.split('/').includes('..') || /[\x00-\x1f\x7f]/.test(path)) {
        throw new SetupError('请选择仓库外新目录的绝对路径。');
    }
    const dir = resolve(path);
    const parent = dirname(dir);
    const info = lstatSync(parent);
    if (realpathSync(parent) !== parent || !info.isDirectory() || info.uid !== process.geteuid() || (info.mode & 0o022)) {
        throw new SetupError('父目录需归当前用户所有，不允许符号链接或其他用户写入。');
    }
    for (let current = parent; current !== '/'; current = dirname(current)) {
        if (current === repository || lstatSync(join(current, '.git'), { throwIfNoEntry: false })) {
            throw new SetupError('请在所有 Git 工作区以外保存发布密钥。');
        }
    }
    if (lstatSync(dir, { throwIfNoEntry: false })) throw new SetupError('目标已存在，拒绝覆盖密钥或使用符号链接。');
    return dir;
}

function save(dir, name, data) {
    writeFileSync(join(dir, name), data, { flag: 'wx', mode: 0o600 });
}

function initialize(dir, channel) {
    mkdirSync(dir, { mode: 0o700 });

    const { privateKey, publicKey } = generateKeyPairSync('ed25519');
    const key = Buffer.from(publicKey.export({ format: 'jwk' }).x, 'base64url').toString('base64');
    const der = privateKey.export({ type: 'pkcs8', format: 'der' });
    try {
        save(dir, 'release-private.pk8', der);
    } finally {
        der.fill(0);
    }
    save(dir, 'release-public.pem', publicKey.export({ type: 'spki', format: 'pem' }));
    save(dir, 'release-public.sha256', createHash('sha256').update(publicKey.export({ type: 'spki', format: 'der' })).digest('hex') + '\n');

    const certDir = join(dir, 'windows');
    const password = randomBytes(32).toString('base64url');
    execFileSync('/bin/bash', [certificateTool, certDir, channel], { ...childOptions, input: password + '\n' });
    save(certDir, 'password', password);
    save(dir, 'server.env.example', 'WALLET_RELEASE_CHANNEL=' + channel + '\nWALLET_RELEASE_PUBLIC_KEY=' + key + '\n');
}

function main() {
    const { positionals, values } = parseArgs({ allowPositionals: true, options: {
        help: { type: 'boolean', short: 'h' },
        bucket: { type: 'string', default: '' },
        region: { type: 'string', default: '' },
    } });
    if (values.help) return console.log(usage);
    if (positionals.length !== 1) throw new SetupError(usage);
    if (process.platform === 'win32') throw new SetupError('请使用 macOS 或 Linux 初始化签名材料。');
    const dir = destination(positionals[0]);
    if (values.bucket || values.region) {
        if (!/^[a-z0-9][a-z0-9-]{1,61}[a-z0-9]$/.test(values.bucket) || !/^[a-z0-9-]+$/.test(values.region)) {
            throw new SetupError('请移除旧版 OSS 桶名和地域参数。');
        }
        console.log('已忽略旧版 OSS 参数。');
    }
    try {
        const version = execFileSync('openssl', ['version'], childOptions).toString();
        if (!(Number(/^OpenSSL (\d+)\./.exec(version)?.[1]) >= 3)) throw new Error();
    } catch {
        throw new SetupError('请在 PATH 中提供 OpenSSL 3 或更高版本。');
    }
    process.umask(0o077);
    mkdirSync(dir, { mode: 0o700 });
    try {
        for (const channel of ['dev', 'main']) initialize(join(dir, channel), channel);
    } catch {
        rmSync(dir, { recursive: true, force: true });
        throw new SetupError('初始化失败，请检查磁盘权限和 OpenSSL。');
    }
    console.log('已在指定目录生成 dev 与 main 两套独立的签名材料。请离线备份，并将 PFX 密码与私钥分开保管。');
    console.log('服务器只配置每个渠道 server.env.example 中的公开信息。请勿上传整个目录。');
    console.log('可通过 WALLET_SIGNING_DIR 指定本目录，在相应分支执行 npm run release -- dev 或 main。');
}

try {
    main();
} catch (error) {
    console.error(error instanceof SetupError ? error.message : '请检查目录和参数。用法 ' + usage);
    process.exitCode = 1;
}
