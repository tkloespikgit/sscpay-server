import test from 'node:test';
import assert from 'node:assert/strict';
import { generateKeyPairSync, sign } from 'node:crypto';
import { mkdtempSync, readFileSync, rmSync, symlinkSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { archiveName, manifest, verifyRelease } from '../scripts/verify-release.mjs';

const version = JSON.parse(readFileSync(new URL('../package.json', import.meta.url))).version;

async function fixture(t, target, expected = version) {
    const folder = mkdtempSync(join(tmpdir(), 'sscpay-release-'));
    t.after(() => rmSync(folder, { recursive: true, force: true }));
    const archive = join(folder, archiveName(target, expected));
    const trusted = join(folder, 'trusted.pem');
    const { publicKey, privateKey } = generateKeyPairSync('ed25519');
    writeFileSync(trusted, publicKey.export({ type: 'spki', format: 'pem' }));
    writeFileSync(archive, 'synthetic candidate');
    const bytes = await manifest(archive, expected);
    writeFileSync(archive + '.json', bytes);
    return { archive, trusted, signature: sign(null, bytes, privateKey), bytes };
}

for (const target of ['darwin-arm64', 'linux-x64', 'win32-x64']) {
    test(target + ' requires an external valid signature over the exact candidate', async t => {
        const { archive, trusted, signature, bytes } = await fixture(t, target);
        await assert.rejects(verifyRelease(archive, trusted, version), { code: 'ENOENT' });

        writeFileSync(archive + '.sig', signature);
        await verifyRelease(archive, trusted, version);

        writeFileSync(archive + '.json', Buffer.concat([bytes, Buffer.from(' ')]));
        await assert.rejects(verifyRelease(archive, trusted, version), /签名不匹配/);
        writeFileSync(archive + '.json', bytes);
        writeFileSync(archive, 'Synthetic candidate');
        await assert.rejects(verifyRelease(archive, trusted, version), /清单不符/);
    });
}

test('release verification rejects substitution of signer, platform, digest and version', async t => {
    const mac = await fixture(t, 'darwin-arm64');
    const linux = await fixture(t, 'linux-x64');
    writeFileSync(mac.archive + '.sig', mac.signature);
    await assert.rejects(verifyRelease(mac.archive, linux.trusted, version), /签名不匹配/);
    await assert.rejects(verifyRelease(mac.archive, mac.trusted, '999.999.999'), /指定版本/);

    writeFileSync(linux.archive + '.json', mac.bytes);
    writeFileSync(linux.archive + '.sig', mac.signature);
    await assert.rejects(verifyRelease(linux.archive, mac.trusted, version), /清单不符/);

    const downgraded = await fixture(t, 'linux-x64', '0.7.9');
    writeFileSync(downgraded.archive + '.sig', downgraded.signature);
    await assert.rejects(verifyRelease(downgraded.archive, downgraded.trusted, '0.7.9'), /低于当前版本/);
});

test('signature sidecars cannot redirect verification through symlinks', async t => {
    const { archive, trusted, signature } = await fixture(t, 'darwin-arm64');
    writeFileSync(archive + '.external', signature);
    symlinkSync(archive + '.external', archive + '.sig');
    await assert.rejects(verifyRelease(archive, trusted, version), /文件无效/);
});
