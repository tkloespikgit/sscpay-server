import { execFileSync } from 'node:child_process';
import { X509Certificate } from 'node:crypto';
import { lstatSync, mkdtempSync, readFileSync, renameSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';

function run(command, args) {
    // Neither the PFX nor its password belongs in arguments, logs or child environments.
    try {
        return execFileSync(command, args, {
            env: { PATH: process.env.PATH, LC_ALL: 'C' }, stdio: ['ignore', 'pipe', 'pipe'], timeout: 120000,
        });
    } catch {
        throw Error(command + ' 签名或校验失败。');
    }
}

function checkCertificate(certificate, fingerprint) {
    const cert = new X509Certificate(readFileSync(certificate));
    const now = Date.now();
    if (!/^[0-9a-f]{64}$/i.test(fingerprint) ||
        cert.fingerprint256.replaceAll(':', '').toLowerCase() !== fingerprint.toLowerCase() ||
        cert.ca || cert.subject !== cert.issuer || !cert.verify(cert.publicKey) ||
        !cert.keyUsage?.includes('1.3.6.1.5.5.7.3.3') || now < cert.validFromDate || now >= cert.validToDate) {
        throw Error('自签证书指纹、用途或有效期不符。');
    }
}

export function verifyWindows(file, certificate, fingerprint) {
    checkCertificate(certificate, fingerprint);
    // The pinned leaf is trusted for this verification only. No system trust store changes.
    run('osslsigncode', ['verify', '-CAfile', certificate, '-require-leaf-hash', 'sha256:' + fingerprint, '-in', file]);
}

export function signWindows(files, pfx, password, fingerprint) {
    if (!Buffer.isBuffer(pfx) || !pfx.length || pfx.length > 32768 ||
        !password || /[\0\r\n]/.test(password)) throw Error('Windows 签名凭据缺失或无效。');
    const temp = mkdtempSync(join(tmpdir(), 'sscpay-authenticode-'));
    const key = join(temp, 'publisher.pfx');
    const pass = join(temp, 'pass');
    const cert = join(temp, 'publisher.pem');
    const staged = [];
    try {
        writeFileSync(key, pfx, { mode: 0o600 });
        writeFileSync(pass, password, { mode: 0o600 });
        const publicKey = run('openssl', ['pkcs12', '-in', key, '-passin', 'file:' + pass, '-clcerts', '-nokeys']);
        writeFileSync(cert, new X509Certificate(publicKey).toString());
        checkCertificate(cert, fingerprint);
        for (const file of files) {
            if (!lstatSync(file).isFile()) throw Error('Windows 签名输入不合法。');
            const stage = mkdtempSync(join(dirname(file), '.sign-'));
            const output = join(stage, 'signed.exe');
            staged.push({ file, stage, output });
            run('osslsigncode', ['sign', '-pkcs12', key, '-readpass', pass, '-h', 'sha256',
                '-n', 'SSCPay Wallet', '-in', file, '-out', output]);
            verifyWindows(output, cert, fingerprint);
        }
        for (const { file, output } of staged) renameSync(output, file);
    } finally {
        rmSync(temp, { recursive: true, force: true });
        for (const { stage } of staged) rmSync(stage, { recursive: true, force: true });
    }
}
