import assert from 'node:assert/strict';
import { mkdtemp, rm } from 'node:fs/promises';
import { createRequire } from 'node:module';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { test } from 'node:test';
import { _electron, type ElectronApplication } from 'playwright-core';
import { encryptBackup, writeBackupFile } from '../src/core/backup.js';
import { networkGenesis } from '../src/core/mainnet.js';
import { networkPreset } from '../src/core/network-presets.js';
import { newDraft } from '../src/core/wallet.js';

test('Tatum credentials are masked, tested before replacement and isolated across networks and wallets', {
    timeout: 50000,
}, async t => {
    const dir = await mkdtemp(join(tmpdir(), 'sscpay-node-settings-'));
    let application: ElectronApplication | undefined;
    t.after(async () => {
        try { await application?.close(); }
        finally { await rm(dir, { recursive: true, force: true }); }
    });
    const password = 'test-only-wallet-pass';
    const files = [join(dir, 'first.backup'), join(dir, 'other.backup')];
    for (const [index, file] of files.entries()) {
        const draft = newDraft({ name: '节点测试 ' + index, environment: 'testnet', passphrase: '' });
        await writeBackupFile(file, await encryptBackup(draft.payload, password));
    }
    const app = application = await _electron.launch({
        executablePath: createRequire(import.meta.url)('electron') as string,
        args: [resolve('.'), '--user-data-dir=' + join(dir, 'profile')], timeout: 20000,
    });
    // Exercise the actual IPC, settings and node reader. Keep the OS keychain and external services out of the test.
    const requests = await app.evaluateHandle(({ dialog, safeStorage }, { files, genesis }) => {
        dialog.showOpenDialog = async () => ({ canceled: false, filePaths: [files.shift()!] });
        const vault = new Map<string, string>();
        safeStorage.isAsyncEncryptionAvailable = async () => true;
        safeStorage.getSelectedStorageBackend = () => 'gnome_libsecret';
        safeStorage.encryptStringAsync = async data => {
            const id = 'test-envelope-' + vault.size;
            vault.set(id, data);
            return Buffer.from(id);
        };
        safeStorage.decryptStringAsync = async data => ({ result: vault.get(data.toString())!, shouldReEncrypt: false });
        const calls: string[] = [];
        globalThis.fetch = async (url, options) => {
            const key = new Headers(options?.headers).get('x-api-key');
            if (options?.redirect !== 'error' || options.credentials !== 'omit') throw new Error('Unexpected node request');
            if ((options.method ?? 'GET') === 'GET') {
                for (const network of ['bitcoin-testnet', 'litecoin-testnet'] as const) {
                    if (url !== 'https://api.tatum.io/v4/data/blockchains/block/hash?chain=' + network + '&blockNumber=0') continue;
                    if (key === 'fixture-data-rejected') {
                        calls.push('data-rejected');
                        return new Response(key, { status: 403 });
                    }
                    calls.push(key === 'fixture-' + network ? network + '-data' : 'invalid');
                    return Response.json({ hash: genesis[network] });
                }
                calls.push('unexpected-get');
                throw new Error('Unexpected data request');
            }
            if (options.method !== 'POST') throw new Error('Unexpected HTTP method');
            const request = JSON.parse(String(options.body));
            if (url === 'https://tron-shasta.gateway.tatum.io/walletsolidity/getblock' && request.id_or_num === '0') {
                calls.push(key === 'fixture-tron-shasta' ? 'tron-shasta' : 'invalid');
                return Response.json({ blockID: genesis['tron-shasta'] });
            }
            if (request.jsonrpc !== '2.0' || request.id == null) throw new Error('Invalid JSON-RPC request');
            for (const network of ['bitcoin-testnet', 'litecoin-testnet'] as const) {
                if (url !== 'https://' + network + '.gateway.tatum.io/') continue;
                if (request.method !== 'getblockhash' || JSON.stringify(request.params) !== '[0]') {
                    throw new Error('Unexpected network probe');
                }
                const mismatch = key === 'fixture-wrong-network';
                calls.push(mismatch ? 'wrong-network' : key === 'fixture-' + network || key === 'fixture-data-rejected' ? network : 'invalid');
                return Response.json({ jsonrpc: '2.0', id: request.id, result: mismatch ? genesis['bitcoin-mainnet'] : genesis[network] });
            }
            if (url !== 'https://ethereum-sepolia.gateway.tatum.io/' || request.method !== 'eth_chainId' ||
                request.params.length !== 0) throw new Error('Unexpected node request');
            if (key === 'fixture-rejected') {
                calls.push('rejected');
                return new Response(key, { status: 403 });
            }
            calls.push(key === 'fixture-initial' ? 'initial' : key === 'fixture-rotated' ? 'rotated' : 'invalid');
            return Response.json({ jsonrpc: '2.0', id: request.id, result: '0xaa36a7' });
        };
        return calls;
    }, { files, genesis: networkGenesis });
    const page = await app.firstWindow();
    page.setDefaultTimeout(7000);
    await page.bringToFront();
    const click = (id: string) => page.locator('#' + id).click();
    const key = page.locator('#tatumKey');
    const networks = ['bitcoin-testnet', 'litecoin-testnet', 'ethereum-sepolia', 'ethereum-sepolia', 'tron-shasta'] as const;
    const configure = async (index: 0 | 1 | 2 | 3 | 4) => {
        await page.locator('#branches button').nth(index).click();
        await click('networkSettings');
        assert.equal(await page.locator('#connectionNetwork').inputValue(), networks[index]);
        await click('tatumChoice');
        assert.equal(await key.inputValue(), '');
    };
    const open = async () => {
        await click('open');
        await page.locator('#password').fill(password);
        await click('submit');
        await configure(2);
    };
    const saved: Record<string, string> = {};
    const checkSettings = async () => {
        assert.deepEqual(await page.evaluate(() => window.wallet.request({ kind: 'networkSettings' })),
            { kind: 'networkSettings', nodes: saved });
    };
    const save = async (name: string, rejected = false) => {
        const network = await page.locator('#connectionNetwork').inputValue();
        await key.fill('fixture-' + name);
        await click('saveTatum');
        await page.locator(rejected ? '#notice:not(.success)' : '#notice.success').waitFor();
        if (!rejected) saved[network] = networkPreset(network)!.tatumUrl!;
        assert.equal(await key.inputValue(), '');
        assert.doesNotMatch(await page.locator('body').innerText(), /fixture-/);
        await checkSettings();
    };
    await open();
    assert.equal(await key.getAttribute('type'), 'password');
    await key.fill('fixture-discard');
    await click('customChoice');
    await click('tatumChoice');
    assert.equal(await key.inputValue(), '');
    await key.fill('fixture-discard');
    await click('back');
    await configure(4);
    assert.match(await page.locator('#tatumInfo').innerText(), /历史索引/);
    await click('back');
    await configure(2);
    await save('initial');
    await click('back');
    await configure(3);
    assert.match(await page.locator('#currentNode').innerText(), /Tatum.*加密/);
    await save('rejected', true);
    await click('testNetwork');
    await page.locator('#notice.success').waitFor();
    await save('rotated');
    await click('testNetwork');
    await page.locator('#connectionFeedback').filter({ hasText: '网络匹配' }).waitFor();
    const expectedCalls = ['initial', 'rejected', 'initial', 'rotated', 'rotated'];
    const expectProbe = (index: 0 | 1 | 2 | 4) => {
        expectedCalls.push(index === 2 ? 'rotated' : networks[index]);
        if (index === 0 || index === 1) expectedCalls.push(networks[index] + '-data');
    };
    for (const index of [0, 1, 4] as const) {
        await click('back');
        await configure(index);
        assert.equal(await page.locator('#clearNetwork').isVisible(), false);
        await save(networks[index]);
        expectProbe(index);
    }
    for (const index of [0, 1, 4, 2] as const) {
        await click('back');
        await configure(index);
        if (index === 0) {
            await save('wrong-network', true);
            expectedCalls.push('wrong-network');
        } else if (index === 1) {
            // An unauthenticated gateway response alone must never replace the saved key.
            await save('data-rejected', true);
            expectedCalls.push(networks[index], 'data-rejected');
        }
        await click('testNetwork');
        await page.locator('#connectionFeedback').filter({ hasText: '网络匹配' }).waitFor();
        expectProbe(index);
    }
    await click('back');
    await configure(0);
    await click('publicChoice');
    await click('usePublicNode');
    await page.locator('#notice.success').waitFor();
    saved['bitcoin-testnet'] = networkPreset('bitcoin-testnet')!.url;
    await checkSettings();
    assert.equal(await page.evaluate(async () => (await window.wallet.request({
        kind: 'testNetwork', network: 'bitcoin-testnet', nodeUrl: 'https://bitcoin-testnet.gateway.tatum.io',
    })).kind), 'error');
    assert.deepEqual(await requests.jsonValue(), expectedCalls);
    await click('back');
    await configure(2);
    await key.fill('fixture-no-persistence');
    await page.locator('#actionsMenu summary').click();
    await click('lockView');
    await page.locator('#unlockPassword').waitFor();
    assert.equal(await key.count(), 0);
    await click('stopAndLock');
    await open();
    assert.equal(await page.locator('#clearNetwork').isVisible(), false);
    assert.deepEqual(await page.evaluate(() => window.wallet.request({ kind: 'networkSettings' })),
        { kind: 'networkSettings', nodes: {} });
    await requests.dispose();
});
