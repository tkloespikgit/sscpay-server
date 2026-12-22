import assert from 'node:assert/strict';
import { mkdtemp, rm } from 'node:fs/promises';
import { createRequire } from 'node:module';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { test } from 'node:test';
import { _electron, type ElectronApplication } from 'playwright-core';
import { verifyEvm } from '../src/core/evm-sign.js';
import type { EvmSigned } from '../src/core/evm.js';
import { fixture } from './auto-grant-fixture.js';
import { clearMainnet, mainnetGrant } from '../src/core/mainnet.js';

for (const [network, owner] of [['Testnet', 'channel'], ['Mainnet', 'channel'], ['Mainnet', 'merchant']] as const) {
    test(network + ' ' + owner + ' Electron utilities require the approved scope and reject a changed merchant',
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
        const result = await application.evaluate(async ({ utilityProcess }, { path, grant, payment, permission }) => {
            function run<T>(request: unknown, capability = permission): Promise<T> {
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
                const opened = await run<{ signed: { sealed: Uint8Array } }>({ ...grant, key, backup });
                const request = { ...payment, backup: new Uint8Array() };
                const msg = { kind: 'autoSign', policy: grant.policy, key, request, sealed: opened.signed.sealed };
                const approved = await run<{ signed: EvmSigned }>(msg);
                const revoked = permission ? await run<unknown>(msg, null) : null;
                request.intent.scope.binding.merchant_id = '98';
                const rejected = await run<unknown>(msg);
                return { grantFields: Object.keys(opened.signed), approved, rejected, revoked };
            } finally {
                key.fill(0);
                backup.fill(0);
            }
        }, {
            path: resolve('dist/src/sign-process.cjs'),
            permission: mainnetGrant(f.policy.scope),
            grant: { ...f.grant, key: Array.from(f.key), backup: Array.from(f.grant.backup) },
            payment: { ...request, backup: [] },
        });
        assert.deepEqual(result.grantFields, ['sealed']);
        assert.deepEqual(Object.keys(result.approved), ['signed']);
        assert.deepEqual(Object.keys(result.approved.signed).sort(), ['raw', 'txid']);
        verifyEvm(request.intent, result.approved.signed);
        assert.deepEqual(result.rejected, { failed: true });
        if (mainnet) assert.deepEqual(result.revoked, { failed: true });
    });
}
