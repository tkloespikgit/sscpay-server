<?php

namespace App\Services;

use App\Models\PaymentMethodConfigMap;
use App\Models\SystemConfig;
use App\Support\CryptoEvm;
use App\Support\CryptoKeccak;
use App\Support\CryptoNetworkPolicy;
use App\Support\CryptoPublicKey;
use App\Support\CryptoRuntimeSettings;
use App\Support\CryptoTronAddress;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use JsonException;
use SensitiveParameter;

final readonly class CryptoWalletPackageService
{
    /** The v1 receiving branches must agree with wallet/src/core/hd.ts. */
    private const PROFILES = [
        'crypto_bitcoin_btc' => ['BTC', 'p2wpkh', 'bitcoin-testnet', "m/84'/0'/0'/0", "m/84'/1'/0'/0"],
        'crypto_litecoin_ltc' => ['LTC', 'p2pkh', 'litecoin-testnet', "m/44'/2'/0'/0", "m/44'/1'/1'/0"],
        'crypto_ethereum_eth' => ['ETH', 'eip55', 'ethereum-sepolia', "m/44'/60'/0'/0", "m/44'/60'/2'/0"],
        'crypto_ethereum_usdt' => ['USDT', 'eip55', 'ethereum-sepolia', "m/44'/60'/1'/0", "m/44'/60'/3'/0"],
        'crypto_tron_usdt' => ['USDT', 'tron-base58check', 'tron-shasta', "m/44'/195'/0'/0", "m/44'/195'/1'/0"],
    ];

    private const CONFIG_KEYS = [
        'config_version', 'network', 'asset', 'extended_public_key', 'derivation_profile',
        'recovery_address_0', 'recovery_address_1', 'confirmation_policy',
    ];

    public function __construct(
        private CryptoPaymentConfigurationService $configuration,
        private CryptoAddressDerivationService $derivation,
    ) {}

    /**
     * The caller owns the transaction when locking templates for import.
     *
     * @return array{package_version: string, environment: string, exported_at: string, entries: list<array{template_tag: string, source_fingerprint: string, path: string, script: string, config: array<string,string>, config_map_id: int}>}
     */
    public function parse(#[SensitiveParameter] string $json, bool $lockTemplates = false): array
    {
        if (strlen($json) >= 32 * 1024) {
            $this->reject('format');
        }
        try {
            $package = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
            // Exact re-encoding also rejects duplicate keys and numeric-key objects masquerading as lists.
            if (json_encode($package, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) !== $json) {
                $this->reject('format');
            }
        } catch (JsonException) {
            $this->reject('format');
        }
        if (! $this->hasKeys($package, ['package_version', 'environment', 'exported_at', 'entries'])
            || $package['package_version'] !== '1'
            || ! in_array($package['environment'], ['mainnet', 'testnet'], true)
            || ! $this->validTimestamp($package['exported_at'])
            || ! is_array($package['entries']) || ! array_is_list($package['entries'])
            || count($package['entries']) > count(self::PROFILES)) {
            $this->reject('format');
        }

        $testnet = $package['environment'] === 'testnet';
        $tags = [];
        $sources = [];
        $testTokens = [];
        foreach ($package['entries'] as $entry) {
            $this->validateEntry($entry, $testnet);
            $tag = $entry['template_tag'];
            $source = $entry['source_fingerprint'];
            if (isset($tags[$tag]) || isset($sources[$source])) {
                $this->reject('entries');
            }
            $tags[$tag] = true;
            $sources[$source] = true;
            if ($testnet && $entry['config']['asset'] === 'USDT') {
                $testTokens['crypto.test_tokens.'.$entry['config']['network']] = $entry['config']['contract_address'];
            }
        }
        foreach (self::PROFILES as $tag => [$asset]) {
            if (! isset($tags[$tag]) && (! $testnet || $asset !== 'USDT')) {
                $this->reject('entries');
            }
        }

        $query = PaymentMethodConfigMap::query()->where('payment_type', 'crypto')
            ->where('is_active', true)->whereIn('payment_config_tag', array_keys($tags))->orderBy('id');
        if ($lockTemplates) {
            $query->lockForUpdate();
        }
        $templates = $query->get()->groupBy('payment_config_tag');
        if ($lockTemplates && $testTokens !== []) {
            $this->lockTestTokens($testTokens);
        }
        foreach ($package['entries'] as $index => $entry) {
            $matches = $templates->get($entry['template_tag']);
            if ($matches?->count() !== 1) {
                $this->reject('template');
            }
            $template = $matches->first();
            $this->validateTemplate($template, $entry['config']);
            $package['entries'][$index]['config_map_id'] = (int) $template->id;
        }

        return $package;
    }

    /** @param list<string> $keys */
    private function hasKeys(#[SensitiveParameter] mixed $value, array $keys): bool
    {
        return is_array($value) && count($value) === count($keys) && ! array_diff($keys, array_keys($value));
    }

    private function validTimestamp(#[SensitiveParameter] mixed $value): bool
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/D', $value)) {
            return false;
        }
        $format = 'Y-m-d\TH:i:s.v\Z';
        $date = DateTimeImmutable::createFromFormat($format, $value, new DateTimeZone('UTC'));

        return $date && $date->format($format) === $value;
    }

    /**
     * Revalidate the imported branch and current token registration before a sweep.
     * ETH also needs the token address to rule out a remaining USDT balance.
     *
     * @param  array<string,mixed>  $entry
     */
    public function verifySweepEntry(#[SensitiveParameter] array $entry, string $environment): ?string
    {
        if (! in_array($environment, ['mainnet', 'testnet'], true)) {
            $this->reject('entries');
        }
        $this->validateEntry($entry, $environment === 'testnet');
        $config = $entry['config'];
        if ($environment === 'mainnet') {
            return CryptoNetworkPolicy::USDT[$config['network']] ?? null;
        }
        if (in_array($config['asset'], ['BTC', 'LTC'], true)) {
            return null;
        }
        if ($config['network'] === 'tron-shasta') {
            if ($config['contract_address'] !== CryptoRuntimeSettings::get('test_tokens.tron-shasta')) {
                $this->reject('contract');
            }

            return $config['contract_address'];
        }
        if ($config['network'] !== 'ethereum-sepolia') {
            $this->reject('entries');
        }
        $contract = CryptoRuntimeSettings::get('test_tokens.ethereum-sepolia');
        if (($contract === null || $contract === '') && $config['asset'] === 'ETH') {
            return null;
        }
        if (! is_string($contract)) {
            $this->reject('contract');
        }
        try {
            $this->validateContract($config['network'], $contract);
        } catch (DomainException) {
            $this->reject('contract');
        }
        if ($config['asset'] === 'USDT' && strtolower($config['contract_address']) !== strtolower($contract)) {
            $this->reject('contract');
        }

        return $config['contract_address'] ?? $contract;
    }

    private function validateEntry(#[SensitiveParameter] mixed $entry, bool $testnet): void
    {
        if (! $this->hasKeys($entry, ['template_tag', 'source_fingerprint', 'path', 'script', 'config'])
            || ! is_string($entry['template_tag']) || ! isset(self::PROFILES[$entry['template_tag']])) {
            $this->reject('entries');
        }
        [$asset, $script, $testNetwork, $mainPath, $testPath] = self::PROFILES[$entry['template_tag']];
        $family = explode('-', $testNetwork)[0];
        $network = $testnet ? $testNetwork : $family.'-mainnet';
        $config = $entry['config'];
        $keys = $asset === 'USDT' ? [...self::CONFIG_KEYS, 'contract_address'] : self::CONFIG_KEYS;
        if (! $this->hasKeys($config, $keys) || $entry['script'] !== $script
            || $entry['path'] !== ($testnet ? $testPath : $mainPath)
            || $config['config_version'] !== '1' || $config['network'] !== $network || $config['asset'] !== $asset) {
            $this->reject('entries');
        }
        foreach ($config as $value) {
            if (! is_string($value) || strlen($value) > 128) {
                $this->reject('entries');
            }
        }
        if ($asset === 'USDT') {
            try {
                $this->validateContract($network, $config['contract_address']);
            } catch (DomainException) {
                $this->reject('contract');
            }
        }
        try {
            $key = $config['extended_public_key'];
            $payload = CryptoPublicKey::payload($key);
            if (! str_starts_with($key, $testnet ? 'tpub' : 'xpub') || ord($payload[4]) !== 4
                || substr($payload, 9, 4) !== "\0\0\0\0"
                || $entry['source_fingerprint'] !== CryptoPublicKey::fingerprint($family, $key)) {
                $this->reject('branch');
            }
            // The existing BTC adapter can also produce legacy P2PKH. Pin the v1 script independently.
            $reference = $asset === 'BTC' ? ($testnet ? 'tb1q' : 'bc1q') : $config['recovery_address_0'];
            foreach ([0, 1] as $index) {
                if ($config['recovery_address_'.$index] !== $this->derivation->deriveAddress($network, $key, $index, $reference)) {
                    $this->reject('branch');
                }
            }
        } catch (InvalidArgumentException|DomainException) {
            $this->reject('branch');
        }
    }

    public function validateContract(string $network, #[SensitiveParameter] string $contract): void
    {
        if ($network === 'tron-shasta') {
            if ($contract === 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t' || CryptoTronAddress::hex($contract) === '41'.str_repeat('0', 40)) {
                $this->reject('contract');
            }
        } elseif ($network === 'ethereum-sepolia') {
            $lower = CryptoEvm::address($contract);
            if (in_array($lower, ['0x'.str_repeat('0', 40), '0xdac17f958d2ee523a2206206994597c13d831ec7'], true)) {
                $this->reject('contract');
            }
            $hex = substr($lower, 2);
            if ($contract !== $lower && $contract !== '0x'.strtoupper($hex)) {
                $hash = bin2hex(CryptoKeccak::hash256($hex));
                for ($i = 0; $i < 40; $i++) {
                    if (hexdec($hash[$i]) >= 8) {
                        $hex[$i] = strtoupper($hex[$i]);
                    }
                }
                if ($contract !== '0x'.$hex) {
                    $this->reject('contract');
                }
            }
        } elseif ($contract !== (CryptoNetworkPolicy::USDT[$network] ?? null)) {
            $this->reject('contract');
        }
    }

    /** @param array<string, string> $tokens */
    private function lockTestTokens(#[SensitiveParameter] array $tokens): void
    {
        $locked = SystemConfig::query()->whereIn('config_key', array_keys($tokens))
            ->orderBy('id')->lockForUpdate()->pluck('config_value', 'config_key');
        foreach ($tokens as $key => $contract) {
            $expected = $locked->get($key);
            if (! is_string($expected) || ($key === 'crypto.test_tokens.ethereum-sepolia'
                ? strtolower($expected) !== strtolower($contract) : $expected !== $contract)) {
                $this->reject('contract');
            }
        }
    }

    /** @param array<string, string> $config */
    private function validateTemplate(PaymentMethodConfigMap $template, #[SensitiveParameter] array $config): void
    {
        $fields = $template->fields;
        if (! is_array($fields) || count($fields) !== count($config)) {
            $this->reject('template');
        }
        $seen = [];
        foreach ($fields as $field) {
            $key = $field['key'] ?? null;
            if (! is_string($key) || ! isset($config[$key]) || isset($seen[$key])
                || ! in_array($field['type'] ?? null, ['text', 'select'], true)
                || ($field['type'] === 'select' && (! is_array($field['options'] ?? null)
                    || ! array_key_exists($config[$key], $field['options'])))) {
                $this->reject('template');
            }
            $seen[$key] = true;
        }
        try {
            $this->configuration->validate(['payment_type' => 'crypto', 'config_map_id' => $template->id, 'config' => $config]);
        } catch (ValidationException $exception) {
            $this->reject(isset($exception->errors()['config.contract_address']) ? 'contract' : 'template');
        }
    }

    private function reject(string $key): never
    {
        throw ValidationException::withMessages(['package' => __('wallet_package.'.$key)]);
    }
}
