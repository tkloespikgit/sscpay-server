import assert from 'node:assert/strict';
import { webcrypto } from 'node:crypto';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = readFileSync(new URL('../../resources/js/wallet-package.js', import.meta.url), 'utf8');
const mainnet = readFileSync(new URL('../../wallet/test/fixtures/mainnet.json', import.meta.url), 'utf8');
const testnet = readFileSync(new URL('../../wallet/test/fixtures/testnet.json', import.meta.url), 'utf8');
const invalid = { message: 'Invalid wallet package.' };

// Like the Blade x-data attribute, embed the entire script as a single property expression.
function reader(options = {}) {
    return vm.runInNewContext('({ readPackage: ' + source + ' })', {
        File, TextEncoder, TextDecoder, isSecureContext: true, crypto: webcrypto, ...options,
    }).readPackage;
}

function file(contents, name = 'sscpay-payment-config.json') {
    return new File([contents], name, { type: 'application/json' });
}

function change(json, mutate) {
    const data = JSON.parse(json);
    mutate(data, data.entries[0], data.entries[0].config);
    return JSON.stringify(data);
}

test('浏览器离线检查钱包真实导出，返回原紧凑字符串并允许测试网单独选择代币', async () => {
    let requests = 0;
    const read = reader({ fetch: () => { requests++; } });
    for (const json of [mainnet, testnet]) {
        assert.equal(await read(file(json)), json);
        const reversed = change(json, data => data.entries.reverse());
        assert.equal(await read(file(reversed, 'new.JSON')), reversed);
    }
    for (const indexes of [[0, 1, 2], [0, 1, 2, 3], [0, 1, 2, 4]]) {
        const json = change(testnet, data => { data.entries = indexes.map(i => data.entries[i]); });
        assert.equal(await read(file(json)), json);
    }
    assert.equal(requests, 0);
});

test('安全上下文、Web Crypto、File 类型、扩展名和 32 KiB 上限在读取前检查', async () => {
    class NotForReading extends File {
        async arrayBuffer() {
            reads++;
            return super.arrayBuffer();
        }
    }
    let reads = 0;
    const candidate = new NotForReading([mainnet], 'test.json');
    await assert.rejects(reader({ isSecureContext: false })(candidate), invalid);
    await assert.rejects(reader({ crypto: {} })(candidate), invalid);
    const read = reader();
    for (const input of [
        null, { name: 'test.json', size: 1 }, new NotForReading([], 'empty.json'),
        new NotForReading([mainnet], 'wallet.backup'), new NotForReading([mainnet], 'wallet.BACKUP.json'),
        new NotForReading([new Uint8Array(32 * 1024)], 'exact.json'),
        new NotForReading([new Uint8Array(32 * 1024 + 1)], 'large.json'),
    ]) {
        await assert.rejects(read(input), invalid);
    }
    assert.equal(reads, 0);
});

test('备份改名、字节损坏、重复键、空格、换行与解析异常均不会回显文件内容', async () => {
    const read = reader();
    for (const value of [
        'SSCPAYB\u0001sensitive-marker', Uint8Array.of(0x7b, 0xff, 0x7d), '\ufeff' + mainnet,
        '{invalid-sensitive-marker', 'null', '[]', mainnet + '\n', ' ' + mainnet, JSON.stringify(JSON.parse(mainnet), null, 2),
        '{"package_version":"sensitive-marker",' + mainnet.slice(1),
        mainnet.replace('"asset":', '"asset":"other","asset":'),
        mainnet.replace('"network":', '"\\u006eetwork":'),
    ]) {
        await assert.rejects(read(file(value)), invalid);
    }
    await assert.rejects(reader({ crypto: { subtle: { digest: async () => { throw new Error('sensitive-marker'); } } } })(file(mainnet)), invalid);
});

test('拒绝额外字段、秘密、混网、时间异常、重复及缺失模板、错误路径或脚本', async () => {
    const read = reader();
    for (const mutate of [
        data => { data.password = 'sensitive-marker'; },
        data => { data.package_version = 1; },
        data => { data.environment = 'production'; },
        data => { data.exported_at = '2026-02-30T00:00:00.000Z'; },
        data => { data.exported_at = '2026-12-18T00:00:00Z'; },
        data => { data.entries = { ...data.entries }; },
        data => data.entries.pop(),
        data => { data.entries[4] = data.entries[1]; },
        data => { data.entries[4] = JSON.parse(testnet).entries[4]; },
        (_, entry) => { entry.config_map_id = 1; },
        (_, entry) => { entry.template_tag = 'constructor'; },
        (_, entry) => { entry.path = "m/84'/0'/0'"; },
        (_, entry) => { entry.script = 'p2pkh'; },
        (_, entry) => { entry.config = null; },
        (_, entry) => { entry.config.private_key = 'sensitive-marker'; },
        (_, entry, config) => { config.config_version = 1; },
        (_, entry, config) => { config.asset = 'ETH'; },
        (_, entry, config) => { config.network = 'bitcoin-testnet'; },
        (_, entry, config) => { config.derivation_profile = 'sensitive-marker'; },
        (_, entry, config) => { config.confirmation_policy = 'sensitive-marker'; },
        (_, entry, config) => { config.contract_address = null; },
        (_, entry, config) => { config.recovery_address_0 = [config.recovery_address_0]; },
        (_, entry, config) => { config.recovery_address_1 = config.recovery_address_0; },
        (_, entry, config) => { config.recovery_address_1 = 'bc1q' + 'i'.repeat(38); },
        data => { data.entries[1].config.recovery_address_1 = 'L' + '1'.repeat(33); },
        data => { data.entries[2].config.recovery_address_1 = '0x' + 'a'.repeat(64); },
        data => { data.entries[4].config.recovery_address_1 = 'T' + '1'.repeat(33); },
    ]) {
        await assert.rejects(read(file(change(mainnet, mutate))), invalid);
    }
    await assert.rejects(read(file(change(testnet, data => data.entries.shift()))), invalid);
});

test('以 Base58Check 和 SHA-256 核对每条公钥来源，阻止任意 64 位十六进制值被当作指纹', async () => {
    const read = reader();
    for (const mutate of [
        (_, entry) => { entry.source_fingerprint = 'a'.repeat(64); },
        (_, entry) => { entry.source_fingerprint = entry.source_fingerprint.toUpperCase(); },
        data => { data.entries[4].source_fingerprint = '0'.repeat(64); },
        (_, entry, config) => { config.extended_public_key = 'xprv' + '1'.repeat(107); },
        (_, entry, config) => { config.extended_public_key = 'xpub' + '0'.repeat(107); },
        (_, entry, config) => {
            const key = config.extended_public_key;
            config.extended_public_key = key.slice(0, -1) + (key.endsWith('1') ? '2' : '1');
        },
        data => {
            const eth = data.entries[2];
            const token = data.entries[3];
            token.config.extended_public_key = eth.config.extended_public_key;
            token.source_fingerprint = eth.source_fingerprint;
        },
    ]) {
        await assert.rejects(read(file(change(mainnet, mutate))), invalid);
    }
});

test('主网合约必须完全匹配，测试网拒绝正式合约、零地址及错误链地址', async () => {
    const read = reader();
    for (const [json, other] of [[mainnet, testnet], [testnet, mainnet]]) {
        for (const i of [3, 4]) {
            const foreign = JSON.parse(other).entries[i].config.contract_address;
            for (const contract of [undefined, foreign, '0x' + '0'.repeat(40), 'T9yD14Nj9j7xAB4dbGeiX9h8unkKHxuWwb']) {
                const value = change(json, data => { data.entries[i].config.contract_address = contract; });
                await assert.rejects(read(file(value)), invalid);
            }
        }
    }
});
