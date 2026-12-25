import assert from 'node:assert/strict';
import { mkdtemp, rm } from 'node:fs/promises';
import { createRequire } from 'node:module';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { test } from 'node:test';
import { _electron, type ElectronApplication } from 'playwright-core';
import { autoGrant } from '../src/core/auto-grant.js';
import { fixture } from './auto-grant-fixture.js';
import { clearMainnet, mainnetGrant } from '../src/core/mainnet.js';

for (const [network, owner] of [['Testnet', 'channel'], ['Mainnet', 'channel'], ['Mainnet', 'merchant']] as const) {
    test(network + ' ' + owner + ' signer refuses both new and previously sealed automatic collection grants',
    { timeout: 60000 }, async t => {
        const dir = await mkdtemp(join(tmpdir(), 'sscpay-auto-'));
        let application: ElectronApplication | undefined;
        t.after(async () => {
            try { await application?.close(); }
            finally { await rm(dir, { recursive: true, force: true }); }
        });
        application = await _electron.launch({
            executablePath: createRequire(import.meta.url)('electron') as string,
            args: [resolve('.'), '--user-data-dir=' + join(dir, 'profile')],
            timeout: 20000,
        });
        await application.firstWindow();
        t.after(() => clearMainnet());
        const mainnet = network === 'Mainnet';
        const f = fixture(3, mainnet, owner === 'merchant' ? 'unattended' : 15, owner);
        const request = f.ethereum(true);
        // Simulate a valid grant left by an older wallet without enabling automation in the app.
        const previous = await autoGrant({ ...f.grant, key: Buffer.from(f.key), backup: Buffer.from(f.grant.backup) });
        const result = await application.evaluate(async ({ utilityProcess }, { path, grant, payment, permission, sealed }) => {
            function run(request: unknown, capability = permission): Promise<unknown> {
                return new Promise((resolve, reject) => {
                    const child = utilityProcess.fork(path, [], { stdio: 'ignore', env: {}, execArgv: [] });
                    const timeout = setTimeout(() => { child.kill(); reject(new Error('Signer timed out')); }, 15000);
                    child.once('message', reply => {
                        clearTimeout(timeout);
                        resolve(reply);
                        child.kill();
                    });
                    child.once('error', () => { clearTimeout(timeout); reject(new Error('Signer failed')); });
                    child.once('exit', () => { clearTimeout(timeout); reject(new Error('Signer exited')); });
                    child.once('spawn', () => child.postMessage({ request, grant: capability }));
                });
            }
            const key = Uint8Array.from(grant.key);
            const backup = Uint8Array.from(grant.backup);
            try {
                const opened = await run({ ...grant, key, backup });
                const request = { ...payment, backup: new Uint8Array() };
                const msg = { kind: 'autoSign', policy: grant.policy, key, request, sealed: Uint8Array.from(sealed) };
                const resumed = await run(msg);
                const revoked = permission ? await run(msg, null) : null;
                request.intent.scope.binding.merchant_id = '98';
                const rejected = await run(msg);
                return { opened, resumed, rejected, revoked };
            } finally {
                key.fill(0);
                backup.fill(0);
            }
        }, {
            path: resolve('dist/src/sign-process.cjs'),
            permission: mainnetGrant(f.policy.scope),
            sealed: Array.from(previous.sealed),
            grant: { ...f.grant, key: Array.from(f.key), backup: Array.from(f.grant.backup) },
            payment: { ...request, backup: [] },
        });
        assert.deepEqual(result.opened, { failed: true });
        assert.deepEqual(result.resumed, { failed: true });
        assert.deepEqual(result.rejected, { failed: true });
        if (mainnet) assert.deepEqual(result.revoked, { failed: true });
    });
}
