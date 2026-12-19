import assert from 'node:assert/strict';
import { mkdtemp, readFile, readdir, rm, stat } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test, type TestContext } from 'node:test';
import { entropyToMnemonic } from '@scure/bip39';
import { wordlist } from '@scure/bip39/wordlists/english.js';
import { deriveBranches } from '../src/core/hd.js';
import { writeNewLocalFile } from '../src/core/local-file.js';
import { createPaymentConfig, paymentConfigFilename } from '../src/core/payment-config.js';
import { WalletSession } from '../src/core/session.js';
import type { Action, TestContracts } from '../src/contracts.js';

// Public BIP39 vector and simulated contract allowlist used by the PHP import tests.
const phrase = entropyToMnemonic(new Uint8Array(32), wordlist);
const time = new Date('2026-12-18T00:00:00.000Z');
const tokens = { sepolia: '0x' + 'c'.repeat(40), shasta: 'TWCL826n2tBuoR7mp6oj5FzgitmfWSwCGZ' };
const mainnetErc20 = '0xdac17f958d2ee523a2206206994597c13d831ec7';
const mainnetTrc20 = 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t';

async function testDirectory(t: TestContext): Promise<string> {
    const dir = await mkdtemp(join(tmpdir(), 'sscpay-config-'));
    t.after(() => rm(dir, { recursive: true, force: true }));
    return dir;
}

for (const environment of ['mainnet', 'testnet'] as const) {
    test(environment + ' matches the public PHP fixture byte for byte with no wallet or signing material', async () => {
        const testContracts = environment === 'testnet' ? tokens : undefined;
        const branches = deriveBranches(phrase, 'TREZOR', environment);
        const { json, count } = createPaymentConfig(environment, branches, testContracts, time);

        assert.equal(count, 5);
        assert.ok(Buffer.byteLength(json) < 32 * 1024);
        assert.ok(!json.includes(phrase) && !/TREZOR|password|phrase|seed|xprv|tprv|private/i.test(json));
        assert.equal(json, await readFile(new URL('../../test/fixtures/' + environment + '.json', import.meta.url), 'utf8'));
        const data = JSON.parse(json);
        assert.equal(JSON.stringify(data), json);
        assert.deepEqual(Object.keys(data), ['package_version', 'environment', 'exported_at', 'entries']);
        assert.equal(data.package_version, '1');
        assert.equal(data.environment, environment);
        assert.equal(data.exported_at, time.toISOString());
        assert.equal(data.entries.length, 5);
        for (const [i, branch] of branches.entries()) {
            const { network, asset, xpub, path, script, fingerprint, addresses } = branch;
            const family = network.split('-')[0];
            const contract = [
                undefined, undefined, undefined, testContracts?.sepolia ?? mainnetErc20, testContracts?.shasta ?? mainnetTrc20,
            ][i];
            assert.deepEqual(data.entries[i], {
                template_tag: 'crypto_' + family + '_' + asset.toLowerCase(), source_fingerprint: fingerprint, path, script,
                config: {
                    config_version: '1', network, asset, extended_public_key: xpub,
                    derivation_profile: 'tatum-v3-' + family + '-v1',
                    recovery_address_0: addresses[0], recovery_address_1: addresses[1],
                    confirmation_policy: family + '-configured-v1',
                    ...(contract ? { contract_address: contract } : {}),
                },
            });
        }
    });
}

test('testnet can omit both tokens or include either contract independently', () => {
    const branches = deriveBranches(phrase, 'TREZOR', 'testnet');
    const native = ['crypto_bitcoin_btc', 'crypto_litecoin_ltc', 'crypto_ethereum_eth'];
    for (const [testContracts, tags] of [
        [undefined, native],
        [{ sepolia: '', shasta: '' }, native],
        [{ ...tokens, shasta: '' }, [...native, 'crypto_ethereum_usdt']],
        [{ ...tokens, sepolia: '' }, [...native, 'crypto_tron_usdt']],
    ] as const) {
        const { json, count } = createPaymentConfig('testnet', branches, testContracts);
        assert.equal(count, tags.length);
        const { entries } = JSON.parse(json);
        assert.deepEqual(entries.map((entry: { template_tag: string }) => entry.template_tag), tags);
    }
});

test('rejects attempts to override mainnet or use production, malformed, zero or secret test contracts', () => {
    const branches = deriveBranches(phrase, '', 'testnet');
    assert.throws(() => createPaymentConfig('mainnet', deriveBranches(phrase, '', 'mainnet'), tokens), /网络/);
    for (const sepolia of [
        '0x' + mainnetErc20.slice(2).toUpperCase(), '0x' + '0'.repeat(40), tokens.sepolia + ' ',
        '0x' + 'a'.repeat(64), '0x2B5D7A0E9d3EC34D629D07c6bDE5c41fb613c655', tokens.shasta,
    ]) {
        assert.throws(() => createPaymentConfig('testnet', branches, { ...tokens, sepolia }), /Sepolia/);
    }
    for (const shasta of [
        mainnetTrc20, 'T9yD14Nj9j7xAB4dbGeiX9h8unkKHxuWwb', tokens.shasta.slice(0, -1) + 'X', tokens.sepolia,
    ]) {
        assert.throws(() => createPaymentConfig('testnet', branches, { ...tokens, shasta }), /Shasta/);
    }
    for (const invalid of [null, {}, { ...tokens, sepolia: 1 }, { ...tokens, privateKey: 'sensitive-marker' }]) {
        assert.throws(() => createPaymentConfig('testnet', branches, invalid as TestContracts), /合约字段/);
    }
});

test('fails closed on mismatched network, branch set, fingerprints or recovery addresses', () => {
    const branches = deriveBranches(phrase, '', 'testnet');
    assert.throws(() => createPaymentConfig('mainnet', branches));
    assert.throws(() => createPaymentConfig('testnet', branches.slice(0, -1)));
    assert.throws(() => createPaymentConfig('testnet', branches.toReversed()));
    for (const change of [
        { fingerprint: branches[0]!.fingerprint }, { fingerprint: '0'.repeat(64) },
        { xpub: 'tprv' + '1'.repeat(107) }, { addresses: branches[0]!.addresses },
    ]) {
        const altered = branches.with(4, { ...branches[4]!, ...change });
        assert.throws(() => createPaymentConfig('testnet', altered, tokens));
    }
});

test('only an unlocked session can export, with no IPC path, password, private key or public key response', async t => {
    const dir = await testDirectory(t);
    const path = join(dir, paymentConfigFilename);
    const pending = Promise.withResolvers<string | undefined>();
    let pickerCalls = 0;
    const session = new WalletSession({
        open: async () => undefined, save: async () => join(dir, 'wallet.backup'),
        saveConfig: async () => {
            pickerCalls++;
            if (pickerCalls === 1) return undefined;
            if (pickerCalls === 4) return join(dir, 'wallet.backup.json');
            return pickerCalls === 5 ? pending.promise : path;
        },
    });
    const action = { kind: 'exportConfig', testContracts: tokens } as const;
    const setup = { name: 'private label', passphrase: 'TREZOR', environment: 'testnet' } as const;
    const password = 'test backup password';
    assert.equal((await session.request(action)).kind, 'error');
    assert.equal((await session.request({ kind: 'recover', setup, phrase, expectedId: '' })).kind, 'draft');
    assert.equal((await session.request(action)).kind, 'error');
    assert.equal((await session.request({ kind: 'save', password })).kind, 'opened');
    for (const extra of [{ password }, { path }, { privateKey: 'marker' }, { testContracts: { ...tokens, password } }]) {
        const result = await session.request({ ...action, ...extra } as Action);
        assert.equal(result.kind, 'error');
        assert.ok(!JSON.stringify(result).includes(password));
    }
    assert.equal(pickerCalls, 0);
    assert.equal((await session.request(action)).kind, 'cancelled');
    assert.deepEqual(await readdir(dir), ['wallet.backup']);
    assert.deepEqual(await session.request(action), { kind: 'exported', count: 5 });
    const json = await readFile(path, 'utf8');
    assert.ok(!json.includes(password) && !json.includes(setup.name) && !json.includes(phrase));
    if (process.platform !== 'win32') assert.equal((await stat(path)).mode & 0o777, 0o600);
    const repeated = await session.request({ kind: 'exportConfig' });
    assert.ok(repeated.kind === 'error' && repeated.message.includes('已存在'));
    assert.ok(await readFile(path, 'utf8') === json);
    const backupName = await session.request(action);
    assert.ok(backupName.kind === 'error' && backupName.message.includes('.backup'));

    const exporting = session.request(action);
    await session.request({ kind: 'lock' });
    pending.resolve(join(dir, 'blocked.json'));
    assert.equal((await exporting).kind, 'locked');
    assert.equal((await session.request(action)).kind, 'error');
    assert.equal(pickerCalls, 5);
    assert.deepEqual((await readdir(dir)).sort(), [paymentConfigFilename, 'wallet.backup']);
});

test('locking before publication removes the temporary configuration without exposing a target file', async t => {
    const dir = await testDirectory(t);
    let active = true;
    await writeNewLocalFile(join(dir, paymentConfigFilename), Buffer.from('{}'), () => {
        const current = active;
        active = false;
        return current;
    });
    assert.deepEqual(await readdir(dir), []);
});
