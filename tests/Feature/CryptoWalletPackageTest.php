<?php

namespace Tests\Feature;

use App\Models\PaymentMethodConfigMap;
use App\Services\CryptoAddressDerivationService;
use App\Services\CryptoWalletPackageService;
use App\Support\CryptoPublicKey;
use Database\Seeders\CryptoPaymentTemplatesSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CryptoWalletPackageTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const TEST_CONTRACTS = [
        'crypto.test_tokens.ethereum-sepolia' => '0xcccccccccccccccccccccccccccccccccccccccc',
        'crypto.test_tokens.tron-shasta' => 'TWCL826n2tBuoR7mp6oj5FzgitmfWSwCGZ',
    ];

    public function test_resolves_every_exported_branch_against_local_template_ids_without_creating_payment_methods(): void
    {
        $this->seed(CryptoPaymentTemplatesSeeder::class);
        $json = $this->fixture('mainnet');
        $expected = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        $ids = PaymentMethodConfigMap::query()->pluck('id', 'payment_config_tag');
        foreach ($expected['entries'] as $index => $entry) {
            $expected['entries'][$index]['config_map_id'] = $ids[$entry['template_tag']];
        }

        $actual = app(CryptoWalletPackageService::class)->parse($json);

        $this->assertSame($expected, $actual);
        $this->assertDatabaseCount('payment_methods', 0);
        $this->assertDatabaseCount('crypto_public_accounts', 0);
    }

    /** @return array<string, array{list<int>, list<string>}> */
    public static function optionalTokenCombinations(): array
    {
        return [
            'native only' => [[0, 1, 2], []],
            'with sepolia' => [[0, 1, 2, 3], ['crypto.test_tokens.ethereum-sepolia']],
            'with shasta' => [[0, 1, 2, 4], ['crypto.test_tokens.tron-shasta']],
            'all in reverse order' => [[4, 3, 2, 1, 0], array_keys(self::TEST_CONTRACTS)],
        ];
    }

    #[DataProvider('optionalTokenCombinations')]
    public function test_resolves_testnet_in_input_order_with_optional_tokens(array $indexes, array $contracts): void
    {
        $this->seed(CryptoPaymentTemplatesSeeder::class);
        $this->setCryptoSettings(Arr::only(self::TEST_CONTRACTS, $contracts));
        $package = $this->package('testnet');
        $package['entries'] = array_map(fn (int $index): array => $package['entries'][$index], $indexes);

        $parsed = app(CryptoWalletPackageService::class)->parse($this->encode($package), true);

        $this->assertSame(array_column($package['entries'], 'template_tag'), array_column($parsed['entries'], 'template_tag'));
    }

    /** @return array<string, array{string, mixed, string}> */
    public static function malformedFields(): array
    {
        return [
            'wrong package version type' => ['package_version', 1, 'format'],
            'fake date' => ['exported_at', '2026-02-31T03:00:00.000Z', 'format'],
            'missing milliseconds' => ['exported_at', '2026-02-03T03:00:00Z', 'format'],
            'unexpected outer field' => ['secret', 'DO_NOT_ECHO', 'format'],
            'unsupported environment' => ['environment', 'production', 'format'],
            'wrong entries type' => ['entries', 5, 'format'],
            'no entries' => ['entries', [], 'entries'],
            'entry template id' => ['entries.0.config_map_id', 1, 'entries'],
            'unknown tag' => ['entries.0.template_tag', 'crypto_bitcoin_foo', 'entries'],
            'non-string tag' => ['entries.0.template_tag', [], 'entries'],
            'private config' => ['entries.0.config.private_key', 'DO_NOT_ECHO', 'entries'],
            'wrong config version type' => ['entries.0.config.config_version', 1, 'entries'],
            'mixed network' => ['entries.0.config.network', 'bitcoin-testnet', 'entries'],
            'incorrect asset' => ['entries.0.config.asset', 'USDT', 'entries'],
            'native contract even if null' => ['entries.0.config.contract_address', null, 'entries'],
            'wrong derivation profile' => ['entries.0.config.derivation_profile', 'DO_NOT_ECHO', 'template'],
            'wrong confirmation policy' => ['entries.0.config.confirmation_policy', 'DO_NOT_ECHO', 'template'],
            'nested value' => ['entries.0.config.recovery_address_0', [], 'entries'],
            'account path' => ['entries.0.path', "m/84'/0'/0'", 'entries'],
            'wrong script' => ['entries.0.script', 'p2pkh', 'entries'],
            'private key in public key slot' => ['entries.0.config.extended_public_key', 'xprvDO_NOT_ECHO', 'branch'],
            'incorrect fingerprint' => ['entries.0.source_fingerprint', str_repeat('0', 64), 'branch'],
            'unchecked last branch' => ['entries.4.config.recovery_address_1', 'DO_NOT_ECHO', 'branch'],
            'invalid first address' => ['entries.0.config.recovery_address_0', 'bc1qinvalid', 'branch'],
            'fake ERC20 contract' => ['entries.3.config.contract_address', '0x'.str_repeat('c', 40), 'contract'],
            'fake TRC20 contract' => ['entries.4.config.contract_address', self::TEST_CONTRACTS['crypto.test_tokens.tron-shasta'], 'contract'],
        ];
    }

    #[DataProvider('malformedFields')]
    public function test_rejects_an_invalid_field_anywhere_in_the_package(string $field, mixed $value, string $reason): void
    {
        $this->seed(CryptoPaymentTemplatesSeeder::class);
        $package = $this->package();
        Arr::set($package, $field, $value);

        $this->assertRejected($this->encode($package), $reason);
    }

    public function test_rejects_noncanonical_or_oversized_input_without_echoing_it_in_either_language(): void
    {
        $json = $this->fixture('mainnet');
        foreach (['en', 'zh_CN'] as $locale) {
            app()->setLocale($locale);
            $this->assertStringContainsString('32 KiB', __('wallet_package.format'));
            $this->assertRejected($json."\n", 'format');
            $this->assertRejected('{"package_version":"DO_NOT_ECHO",'.substr($json, 1), 'format');
            $this->assertRejected(str_replace('"network":', '"network":"DO_NOT_ECHO","network":', $json), 'format');
            $this->assertRejected(str_repeat('X', 32 * 1024 + 1), 'format');
            $this->assertRejected("SSCPAYB\x01\xFFDO_NOT_ECHO", 'format');
        }
    }

    public function test_rejects_missing_or_duplicate_assets_and_shared_ethereum_branches(): void
    {
        $package = $this->package();
        $tron = array_pop($package['entries']);
        $this->assertRejected($this->encode($package), 'entries');
        $package['entries'][] = $package['entries'][0];
        $this->assertRejected($this->encode($package), 'entries');
        $package['entries'][4] = $tron;
        $eth = $package['entries'][2];
        $package['entries'][3]['source_fingerprint'] = $eth['source_fingerprint'];
        foreach (['extended_public_key', 'recovery_address_0', 'recovery_address_1'] as $key) {
            $package['entries'][3]['config'][$key] = $eth['config'][$key];
        }
        $this->assertRejected($this->encode($package), 'entries');
    }

    public function test_rejects_the_wrong_key_version_depth_or_child_even_with_a_recomputed_checksum(): void
    {
        $package = $this->package();
        $payload = CryptoPublicKey::payload($package['entries'][0]['config']['extended_public_key']);
        foreach ([substr_replace($payload, hex2bin('043587cf'), 0, 4), substr_replace($payload, "\x03", 4, 1),
            substr_replace($payload, pack('N', 1), 9, 4)] as $wrong) {
            $package['entries'][0]['config']['extended_public_key'] = CryptoPublicKey::base58Check($wrong);
            $this->assertRejected($this->encode($package), 'branch');
        }
    }

    public function test_rejects_a_non_curve_point_even_with_a_matching_fingerprint_and_checksum(): void
    {
        $package = $this->package();
        $payload = CryptoPublicKey::payload($package['entries'][0]['config']['extended_public_key']);
        $key = CryptoPublicKey::base58Check(substr($payload, 0, 46).str_repeat("\xff", 32));
        $package['entries'][0]['config']['extended_public_key'] = $key;
        $package['entries'][0]['source_fingerprint'] = CryptoPublicKey::fingerprint('bitcoin', $key);

        $this->assertRejected($this->encode($package), 'branch');
    }

    public function test_rejects_legacy_bitcoin_even_when_both_addresses_derive_and_requires_exact_eip55_case(): void
    {
        $package = $this->package();
        $config = $package['entries'][0]['config'];
        foreach ([0, 1] as $index) {
            $package['entries'][0]['config']['recovery_address_'.$index] = app(CryptoAddressDerivationService::class)
                ->deriveAddress('bitcoin-mainnet', $config['extended_public_key'], $index, '1');
        }
        $this->assertRejected($this->encode($package), 'branch');
        $package = $this->package();
        $package['entries'][2]['config']['recovery_address_1'] = strtolower($package['entries'][2]['config']['recovery_address_1']);
        $this->assertRejected($this->encode($package), 'branch');
    }

    public function test_requires_current_test_contract_approval_and_refuses_mainnet_contracts_even_if_misconfigured(): void
    {
        $this->seed(CryptoPaymentTemplatesSeeder::class);
        $this->assertRejected($this->fixture('testnet'), 'contract');
        $this->setCryptoSettings(self::TEST_CONTRACTS);
        $service = app(CryptoWalletPackageService::class);
        $this->assertCount(5, $service->parse($this->fixture('testnet'))['entries']);
        $this->setCryptoSettings(['crypto.test_tokens.tron-shasta' => null]);
        $this->assertRejected($this->fixture('testnet'), 'contract', true);

        foreach ([3 => 'ethereum-sepolia', 4 => 'tron-shasta'] as $index => $network) {
            $test = $this->package('testnet');
            $test['entries'][$index]['config']['contract_address'] = $this->package()['entries'][$index]['config']['contract_address'];
            $this->setCryptoSettings([...self::TEST_CONTRACTS, 'crypto.test_tokens.'.$network => $test['entries'][$index]['config']['contract_address']]);
            $this->assertRejected($this->encode($test), 'contract');
        }
    }

    public function test_requires_one_active_matching_template_per_tag_and_rechecks_it_on_import(): void
    {
        $this->seed(CryptoPaymentTemplatesSeeder::class);
        $tag = 'crypto_tron_usdt';
        $template = PaymentMethodConfigMap::query()->where('payment_config_tag', $tag)->sole();
        $copy = $template->replicate();
        $copy->name = 'Additional TRON template';
        $copy->save();
        $this->assertRejected($this->fixture('mainnet'), 'template');
        $copy->update(['is_active' => false]);
        $this->assertCount(5, app(CryptoWalletPackageService::class)->parse($this->fixture('mainnet'))['entries']);

        $fields = $template->fields;
        $fields[1]['options'] = ['tron-shasta' => 'tron-shasta'];
        $template->update(['fields' => $fields]);
        $this->assertRejected($this->fixture('mainnet'), 'template', true);
        $template->update(['fields' => [], 'is_active' => true]);
        $this->assertRejected($this->fixture('mainnet'), 'template', true);
        $template->update(['is_active' => false]);
        $this->assertRejected($this->fixture('mainnet'), 'template', true);
    }

    public function test_checks_test_contract_encoding_even_when_the_operator_registered_the_bad_value(): void
    {
        $this->seed(CryptoPaymentTemplatesSeeder::class);
        foreach ([
            [3, '0x'.str_repeat('0', 40)],
            [3, '0xC'.str_repeat('c', 39)],
            [4, 'T'.str_repeat('1', 33)],
            [4, CryptoPublicKey::base58Check("\x41".str_repeat("\0", 20))],
        ] as [$index, $value]) {
            $package = $this->package('testnet');
            $network = $package['entries'][$index]['config']['network'];
            $package['entries'][$index]['config']['contract_address'] = $value;
            $this->setCryptoSettings([...self::TEST_CONTRACTS, 'crypto.test_tokens.'.$network => $value]);
            $this->assertRejected($this->encode($package), 'contract');
        }
    }

    private function assertRejected(string $json, string $reason, bool $lock = false): void
    {
        try {
            app(CryptoWalletPackageService::class)->parse($json, $lock);
            $this->fail('The wallet package was accepted.');
        } catch (ValidationException $error) {
            $this->assertSame(['package' => [__('wallet_package.'.$reason)]], $error->errors());
            $this->assertStringNotContainsString('DO_NOT_ECHO', $error->getMessage());
        }
    }

    private function fixture(string $network): string
    {
        return file_get_contents(base_path('wallet/test/fixtures/'.$network.'.json'));
    }

    /** @return array<string, mixed> */
    private function package(string $network = 'mainnet'): array
    {
        return json_decode($this->fixture($network), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param array<string,mixed> $package */
    private function encode(array $package): string
    {
        return json_encode($package, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }
}
