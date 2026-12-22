// Only run from test-windows.ps1 after its clean-machine, signature and hash checks.
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { once } from 'node:events';
import { copyFileSync, existsSync, mkdtempSync, readFileSync, rmSync, unlinkSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';
import { pathToFileURL } from 'node:url';

const env = process.env;
assert.ok(process.platform === 'win32' && process.arch === 'x64' && env.GITHUB_ACTIONS === 'true' &&
    env.RUNNER_ENVIRONMENT === 'github-hosted' && env.WALLET_RELEASE_CHANNEL === 'main' && !env.ACTIONS_ID_TOKEN_REQUEST_URL);
const [, , current, installer, digest, certificate] = process.argv;
assert.equal(current, join(env.LOCALAPPDATA, 'Programs', 'SSCPay Wallet'));
const app = join(current, 'resources/app');
const pkg = JSON.parse(readFileSync(join(app, 'package.json')));
assert.equal(pkg.windowsCertSha256, certificate.toLowerCase());
const { windowsHandoff } = await import(pathToFileURL(join(app, 'dist/src/update-handoff.js')).href);
const work = mkdtempSync(join(dirname(current), '.sscpay-update-test-'));
try {
    copyFileSync(installer, join(work, 'setup.exe'));
    const ready = join(work, 'ready');
    const child = spawn(join(env.SystemRoot, 'System32/WindowsPowerShell/v1.0/powershell.exe'),
        ['-NoLogo', '-NoProfile', '-NonInteractive', '-Command', windowsHandoff], {
            cwd: dirname(work), windowsHide: true, timeout: 40000, stdio: 'inherit',
            env: {
                SystemRoot: env.SystemRoot, WINDIR: env.SystemRoot, PATH: join(env.SystemRoot, 'System32') + ';' + env.SystemRoot,
                USERPROFILE: env.USERPROFILE, APPDATA: env.APPDATA, LOCALAPPDATA: env.LOCALAPPDATA, TEMP: env.TEMP, TMP: env.TMP,
                WALLET_STAGE: work, WALLET_PARENT: String(process.pid), WALLET_PROGRAM: current, WALLET_CERT: certificate,
                WALLET_DIGEST: digest, WALLET_VERSION: pkg.version, WALLET_OLD: pkg.version, WALLET_PUBLIC: pkg.updatePublicKey,
            },
        });
    const exit = once(child, 'exit');
    for (let i = 0; i < 300 && child.exitCode === null && !existsSync(ready); i++) await delay(100);
    const verified = existsSync(ready);
    // Never send the commit marker or launch the user's actual wallet.
    if (verified) unlinkSync(ready);
    const [code] = await exit;
    assert.ok(verified && code === 0, 'Expected a validated, cancellable PowerShell helper');
    assert.ok(!existsSync(work), 'Cancellation left staging files behind');
} finally {
    rmSync(work, { recursive: true, force: true, maxRetries: 5 });
}
