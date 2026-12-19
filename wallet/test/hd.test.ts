import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { test } from 'node:test';
import { entropyToMnemonic, validateMnemonic } from '@scure/bip39';
import { wordlist } from '@scure/bip39/wordlists/english.js';
import { createMnemonic, deriveBranches, derivePublicAddress, normalizeMnemonic, type Branch } from '../src/core/hd.js';

// Trezor BIP39 English vector, 256 bits of zero entropy, passphrase TREZOR.
// The first addresses below were computed from the published seed with
// HDKey.derive(path) and PHP, independently of the wallet's path builder.
// https://github.com/trezor/python-mnemonic/blob/master/vectors.json
const phrase = entropyToMnemonic(new Uint8Array(32), wordlist);
const vectors = {
    mainnet: [
        ['BTC', 'bitcoin-mainnet', "m/84'/0'/0'/0", 'p2wpkh', 'bc1q8ee9jp2ga509lae7xdcu88j0elzlyv0khhryaq'],
        ['LTC', 'litecoin-mainnet', "m/44'/2'/0'/0", 'p2pkh', 'LXd8AecePSzbSEX6W2aGHCguAwzjDAVGKF'],
        ['ETH', 'ethereum-mainnet', "m/44'/60'/0'/0", 'eip55', '0x2b5D7A0E9d3EC34D629D07c6bDE5c41fb613c655'],
        ['USDT', 'ethereum-mainnet', "m/44'/60'/1'/0", 'eip55', '0x7aBb15A014B82491c56E7fA27C88314Fc303B471'],
        ['USDT', 'tron-mainnet', "m/44'/195'/0'/0", 'tron-base58check', 'TUxz2kwj8gAZocscfj8cxseDdv4M2apZZz'],
    ],
    testnet: [
        ['BTC', 'bitcoin-testnet', "m/84'/1'/0'/0", 'p2wpkh', 'tb1qfpuapaaset2r7qrn6a4pfxtn96l6uqvrv56whn'],
        ['LTC', 'litecoin-testnet', "m/44'/1'/1'/0", 'p2pkh', 'n1bTw6YNkuxjaW8cWGb71HNTZ2i4KJVVaR'],
        ['ETH', 'ethereum-sepolia', "m/44'/60'/2'/0", 'eip55', '0x64E56808C1c161B1BbA552BF61e40a38D50cb509'],
        ['USDT', 'ethereum-sepolia', "m/44'/60'/3'/0", 'eip55', '0xe384b12eb8Bc7bc99F6724178CbAb1D511D6d334'],
        ['USDT', 'tron-shasta', "m/44'/195'/1'/0", 'tron-base58check', 'TE6fHnNAUikRCv9deWskVU1Xrf9FL14Dqr'],
    ],
};

test('new phrases are distinct, valid 24-word English mnemonics', () => {
    const first = createMnemonic();
    assert.equal(first.split(' ').length, 24);
    assert.ok(validateMnemonic(first, wordlist));
    assert.ok(first !== createMnemonic());
});

test('recovery tolerates case and whitespace but rejects wrong length, language and checksum', () => {
    assert.ok(normalizeMnemonic('  ' + phrase.toUpperCase().replaceAll(' ', '\n\t ') + '\u3000') === phrase);
    const invalid = [
        entropyToMnemonic(new Uint8Array(16), wordlist),
        Array(24).fill(wordlist[0]).join(' '),
        Array(24).fill('错误').join(' '),
        'private-marker ' + phrase.slice(phrase.indexOf(' ') + 1),
    ];
    for (const input of invalid) {
        assert.throws(() => deriveBranches(input, '', 'testnet'), { message: '请输入校验和正确的 24 个英文助记词。' });
    }
});

test('BIP39 passphrases retain spaces and use Unicode NFKD', () => {
    const source = (pass: string) => deriveBranches(phrase, pass, 'testnet', [0])[0]!.fingerprint;
    assert.equal(source('é'), source('e\u0301'));
    assert.notEqual(source(''), source(' '));
    assert.throws(() => source('\ud800'));
});

test('the default preview is indices 0, 1 and 2 and custom indices retain caller order', () => {
    const branches = deriveBranches(phrase, 'TREZOR', 'mainnet');
    const custom = deriveBranches(phrase, 'TREZOR', 'mainnet', [2, 0, 1]);
    for (const [i, branch] of branches.entries()) {
        assert.deepEqual(Object.keys(branch).sort(), ['addresses', 'asset', 'fingerprint', 'network', 'path', 'script', 'xpub']);
        assert.equal(branch.addresses.length, 3);
        assert.deepEqual(custom[i]!.addresses, [2, 0, 1].map(index => branch.addresses[index]));
    }
});

const php = String.raw`
    require 'vendor/autoload.php';
    $service = new App\Services\CryptoAddressDerivationService();
    $registry = new App\Support\CryptoAssetRegistry();
    $request = json_decode(stream_get_contents(STDIN), true, 16, JSON_THROW_ON_ERROR);
    $result = [];
    foreach ($request['branches'] as $branch) {
        $network = $branch['network'];
        $registry->get($network.':'.$branch['asset']);
        $key = $branch['xpub'];
        $result[] = [
            'fingerprint' => App\Support\CryptoPublicKey::fingerprint(explode('-', $network, 2)[0], $key),
            'addresses' => array_map(fn ($index) =>
                $service->deriveAddress($network, $key, $index, $branch['reference']), $request['indices']),
        ];
    }
    echo json_encode($result, JSON_THROW_ON_ERROR);
`;

for (const environment of ['mainnet', 'testnet'] as const) {
    test(`${environment} matches fixed recovery addresses and PHP at every selected index`, () => {
        const indices = [0, 1, 2, 2147483647];
        const branches = deriveBranches(phrase, 'TREZOR', environment, indices);
        assert.deepEqual(
            branches.map(b => [b.asset, b.network, b.path, b.script, b.addresses[0]]),
            vectors[environment],
        );
        assert.equal(new Set(branches.map(b => b.fingerprint)).size, 5);
        for (const branch of branches) {
            assert.equal(branch.xpub.length, 111);
            assert.ok(branch.xpub.startsWith(environment === 'mainnet' ? 'xpub' : 'tpub'));
            assert.deepEqual(indices.map(i => derivePublicAddress({ ...branch, addresses: [] }, i)), branch.addresses);
        }

        // Send explicitly allowlisted public fields via stdin. Never launch Laravel or a database.
        const input = JSON.stringify({
            indices,
            branches: branches.map(b => ({ network: b.network, asset: b.asset, xpub: b.xpub, reference: b.addresses[0] })),
        });
        const output = execFileSync('php', ['-r', php], {
            cwd: new URL('../../../', import.meta.url), input, encoding: 'utf8', timeout: 30_000,
        });
        assert.deepEqual(JSON.parse(output), branches.map(({ fingerprint, addresses }) => ({ fingerprint, addresses })));
    });
}

test('unknown environments and invalid public indices are rejected before deriving addresses', () => {
    assert.throws(() => deriveBranches(phrase, '', 'other' as 'testnet'));
    const [branch] = deriveBranches(phrase, '', 'testnet');
    assert.ok(branch);
    for (const index of [-1, 0.5, NaN, Infinity, 2147483648, '2' as unknown as number]) {
        assert.throws(() => deriveBranches(phrase, '', 'testnet', [index]), RangeError);
        assert.throws(() => derivePublicAddress(branch, index), RangeError);
    }
});

test('public checks reject incompatible metadata, private key prefixes and damaged keys without echoing them', () => {
    const [branch] = deriveBranches(phrase, '', 'testnet');
    assert.ok(branch);
    const corrupt = branch.xpub.slice(0, -1) + (branch.xpub.endsWith('1') ? '2' : '1');
    const changes: Partial<Branch>[] = [
        { network: 'bitcoin-mainnet' }, { asset: 'LTC' }, { path: "m/84'/1'/0'" }, { script: 'p2pkh' },
        { fingerprint: '0'.repeat(64) }, { xpub: 'tprv' + '1'.repeat(107) }, { xpub: corrupt },
    ];
    for (const change of changes) {
        assert.throws(() => derivePublicAddress({ ...branch, ...change }, 0), { message: '无法从指定接收分支派生地址。' });
    }
});
