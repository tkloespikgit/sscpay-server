<?php

namespace App\Services;

use App\Models\CryptoAddress;
use App\Models\CryptoAddressMonitor;
use App\Support\CryptoAssetRegistry;
use App\Support\CryptoRuntimeSettings;
use App\Support\TatumAlertChain;
use App\Support\TatumHttpRetry;
use DomainException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use SensitiveParameter;

/** Subscription management only. No signing, transaction broadcast, or balance accounting. */
final class TatumSubscriptionClient
{
    public function __construct(private readonly CryptoAssetRegistry $assets) {}

    public function credentialFingerprint(string $environment): string
    {
        return hash('sha256', $this->key($environment));
    }

    public function assertCredentialsConfigured(string $environment): void
    {
        $this->hmacSecret($environment, $this->key($environment));
    }

    public function enableHmac(string $environment, bool $force = false): void
    {
        $credential = $this->key($environment);
        $key = 'crypto:tatum:subscription-hmac:'.hash('sha256', $credential);
        Cache::lock($key.':lock', 30)->block(5, function () use ($key, $credential, $environment, $force): void {
            if ($this->key($environment) !== $credential) {
                throw new DomainException('Tatum API credential changed during HMAC synchronization.');
            }
            $secret = $this->hmacSecret($environment, $credential);
            $version = hash_hmac('sha256', $secret, $credential);
            if (! $force && Cache::get($key) === $version) {
                return;
            }

            // A timed-out PUT may have changed the remote secret.
            Cache::forget($key);
            $response = $this->request('PUT', '/v4/subscription', $credential, ['hmacSecret' => $secret]);
            if ($response->status() !== 204) {
                throw new DomainException('Tatum HMAC setup failed.', $response->status());
            }
            Cache::put($key, $version, 86400);
        });
    }

    public function create(CryptoAddressMonitor $monitor): string
    {
        $body = [
            'type' => 'ADDRESS_EVENT',
            'attr' => ['chain' => TatumAlertChain::name($monitor->network), 'address' => $this->address($monitor), 'url' => $monitor->callback_url],
        ];
        if ($this->supportsFinality($monitor)) {
            $body['finality'] = 'final';
        }
        $response = $this->request('POST', '/v4/subscription', $this->key($monitor->environment), $body, ['type' => $monitor->environment]);
        if (! in_array($response->status(), [200, 201], true)) {
            throw new DomainException('Tatum subscription creation was not confirmed.', $response->status());
        }
        $data = $response->json();
        $id = is_string($data) ? $data : (is_array($data) ? ($data['id'] ?? null) : null);
        $this->validateId($id);

        return $id;
    }

    private function supportsFinality(CryptoAddressMonitor $monitor): bool
    {
        if (! str_starts_with($monitor->network, 'ethereum-') && ! str_starts_with($monitor->network, 'tron-')) {
            return false;
        }
        $key = 'crypto:tatum:alert-capabilities:'.$this->credentialFingerprint($monitor->environment);
        $chains = Cache::get($key);
        if (! is_array($chains)) {
            $chains = Cache::lock($key.':lock', 30)->block(5, function () use ($monitor, $key): array {
                $cached = Cache::get($key);
                if (is_array($cached)) {
                    return $cached;
                }
                try {
                    $response = $this->request('GET', '/v4/subscription/chains', $this->key($monitor->environment));
                    $chains = $response->json('chains');
                    if (! $response->successful() || ! is_array($chains) || ! array_is_list($chains)) {
                        throw new DomainException('Tatum alert capabilities lookup failed.', $response->status());
                    }
                    $capabilities = [];
                    foreach ($chains as $chain) {
                        if (! is_array($chain) || ! is_string($chain['chain'] ?? null) || ! is_bool($chain['testnet'] ?? null)
                            || ! is_bool($chain['finality'] ?? null) || ! is_array($chain['types'] ?? null)
                            || isset($capabilities[$chain['chain']])) {
                            throw new DomainException('Tatum alert capabilities are malformed.');
                        }
                        $capabilities[$chain['chain']] = ['testnet' => $chain['testnet'],
                            'finality' => $chain['finality'] && in_array('ADDRESS_EVENT', $chain['types'], true)];
                    }
                    Cache::put($key, $capabilities, 86400);

                    return $capabilities;
                } catch (DomainException) {
                    Cache::put($key, [], 60);

                    return [];
                }
            });
        }
        $chain = $chains[TatumAlertChain::name($monitor->network)] ?? [];

        return ($chain['testnet'] ?? null) === ($monitor->environment === 'testnet') && ($chain['finality'] ?? false) === true;
    }

    /** @return array<string, mixed>|null */
    public function get(string $environment, string $id): ?array
    {
        $this->validateId($id);
        $response = $this->request('GET', '/v4/subscription/'.$id, $this->key($environment), [], ['type' => $environment]);
        if ($this->absent($response)) {
            return null;
        }
        $data = $response->json();
        if (! $response->successful() || ! is_array($data) || array_is_list($data)) {
            throw new DomainException('Tatum subscription lookup failed.', $response->status());
        }

        return $data;
    }

    public function cancel(string $environment, string $id): void
    {
        $this->validateId($id);
        $response = $this->request('DELETE', '/v4/subscription/'.$id, $this->key($environment), [], ['type' => $environment]);
        if ($response->status() !== 204 && ! $this->absent($response)) {
            throw new DomainException('Tatum subscription cancellation was not confirmed.');
        }
    }

    /** A missing alert is 404, or 403 "No such subscription" on either network. Other 403 responses stay failures. */
    private function absent(Response $response): bool
    {
        if ($response->status() === 404) {
            return true;
        }
        $code = $response->json('errorCode');
        $message = $response->json('message');

        return $response->status() === 403 && is_string($code) && is_string($message)
            && str_starts_with($message, 'No such subscription')
            && in_array($code, ['subscription.not.exists', 'subscription.subscription.not.match'], true);
    }

    /** Fully scans bounded filtered pages before declaring that no matching alert exists.
     * @return list<string>
     */
    public function matchingIds(CryptoAddressMonitor $monitor): array
    {
        $matches = [];
        for ($page = 0; $page < 3; $page++) {
            $response = $this->request('GET', '/v4/subscription', $this->key($monitor->environment), [], [
                'pageSize' => 50, 'offset' => $page * 50, 'address' => $this->address($monitor),
                'type' => 'ADDRESS_EVENT', 'chain' => TatumAlertChain::name($monitor->network),
            ]);
            $payload = $response->object();
            if (! $response->successful() || ! is_array($payload->data ?? $payload)) {
                throw new DomainException('Tatum subscription reconciliation failed.', $response->status());
            }
            $items = $response->json(is_array($payload) ? null : 'data');
            foreach ($items as $item) {
                if (! is_array($item) || ! is_string($item['id'] ?? null) || ! is_string($item['type'] ?? null)
                    || ! is_array($item['attr'] ?? null) || ! is_string($item['attr']['chain'] ?? null)
                    || ! is_string($item['attr']['address'] ?? null) || ! is_string($item['attr']['url'] ?? null)) {
                    throw new DomainException('Tatum subscription list is malformed.');
                }
                if ($item['attr']['url'] !== $monitor->callback_url) {
                    continue;
                }
                if (! $this->identifies($monitor, $item)) {
                    throw new DomainException('Tatum subscription identity conflicts with its callback.');
                }
                $this->validateId($item['id']);
                $matches[] = $item['id'];
            }
            if (count($items) < 50) {
                return array_values(array_unique($matches));
            }
        }

        throw new DomainException('Tatum reconciliation page limit reached.');
    }

    /** @param array<string, mixed> $alert */
    public function matches(CryptoAddressMonitor $monitor, array $alert): bool
    {
        return $this->identifies($monitor, $alert) && ($alert['paused'] ?? false) === false
            && (! isset($alert['status']) || $alert['status'] === 'active')
            && (! isset($alert['templateId']) || in_array($alert['templateId'], ['legacy', 'enriched', 'enriched_with_raw_data'], true));
    }

    /** @param array<string, mixed> $alert */
    public function identifies(CryptoAddressMonitor $monitor, array $alert): bool
    {
        $attr = $alert['attr'] ?? null;
        if (($alert['type'] ?? null) !== 'ADDRESS_EVENT' || ! is_array($attr)
            || ! $this->matchesNetwork($monitor, $alert, $attr) || ($attr['url'] ?? null) !== $monitor->callback_url
            || ! is_string($attr['address'] ?? null)) {
            return false;
        }

        try {
            return $this->assets->addressKey($monitor->network, $attr['address']) === $this->assets->addressKey($monitor->network, $this->address($monitor));
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    /** @param array<string, mixed> $alert
     * @param  array<string, mixed>  $attr
     */
    private function matchesNetwork(CryptoAddressMonitor $monitor, array $alert, array $attr): bool
    {
        if (array_key_exists('chain', $alert) && ! TatumAlertChain::matches($monitor->network, $alert['chain'])) {
            return false;
        }
        if (TatumAlertChain::matches($monitor->network, $attr['chain'] ?? null)) {
            return true;
        }
        $currency = match ($monitor->network) {
            'bitcoin-mainnet', 'bitcoin-testnet' => 'BTC',
            'litecoin-mainnet', 'litecoin-testnet' => 'LTC',
            'ethereum-mainnet', 'ethereum-sepolia' => 'ETH',
            'tron-mainnet', 'tron-shasta' => 'TRON',
            default => null,
        };

        return $currency !== null && array_key_exists('chain', $alert)
            && TatumAlertChain::matches($monitor->network, $alert['chain']) && ($attr['chain'] ?? null) === $currency;
    }

    private function key(string $environment): string
    {
        if (! in_array($environment, ['mainnet', 'testnet'], true)) {
            throw new DomainException('Unsupported Tatum credential environment.');
        }
        $key = CryptoRuntimeSettings::get($environment === 'mainnet' ? 'api_key' : 'testnet_key');
        if (! is_string($key) || trim($key) === '') {
            throw new DomainException('Tatum subscription credentials are missing.');
        }

        return $key;
    }

    private function hmacSecret(string $environment, #[SensitiveParameter] string $credential): string
    {
        $secret = CryptoRuntimeSettings::get($environment.'_hmac_secret');
        if (! is_string($secret) || strlen($secret) < 16 || strlen($secret) > 100) {
            throw new DomainException('Tatum HMAC secret is not configured.');
        }
        $otherEnvironment = $environment === 'mainnet' ? 'testnet' : 'mainnet';
        $otherKey = CryptoRuntimeSettings::get($otherEnvironment === 'mainnet' ? 'api_key' : 'testnet_key');
        if ($otherKey === $credential) {
            $otherSecret = CryptoRuntimeSettings::get($otherEnvironment.'_hmac_secret');
            if (filled($otherSecret) && $otherSecret !== $secret) {
                throw new DomainException('A shared Tatum API credential requires the same HMAC secret in both environments.');
            }
        }

        return $secret;
    }

    private function address(CryptoAddressMonitor $monitor): string
    {
        $address = $monitor->relationLoaded('address') ? $monitor->getRelation('address') : null;
        if (! $address instanceof CryptoAddress || (int) $address->id !== (int) $monitor->crypto_address_id
            || (int) $address->merchant_id !== (int) $monitor->merchant_id || $address->network !== $monitor->network) {
            $address = CryptoAddress::query()->forMerchant($monitor->merchant_id)->where('network', $monitor->network)->findOrFail($monitor->crypto_address_id);
            $monitor->setRelation('address', $address);
        }

        return $address->address;
    }

    private function validateId(mixed $id): void
    {
        if (! is_string($id) || ! preg_match('/^[a-zA-Z0-9_-]{1,128}$/D', $id)) {
            throw new DomainException('Invalid Tatum subscription identity.');
        }
    }

    /** @param array<string, mixed> $body
     * @param  array<string, int|string>  $query
     */
    private function request(string $method, string $path, #[SensitiveParameter] string $credential, #[SensitiveParameter] array $body = [], array $query = []): Response
    {
        $request = Http::acceptJson()->withHeaders(['x-api-key' => $credential])
            ->connectTimeout(2)->timeout(3)->withoutRedirecting();
        if ($method === 'GET' || ($method === 'PUT' && $path === '/v4/subscription')) {
            $request->retry(2, TatumHttpRetry::delay(...), TatumHttpRetry::shouldRetry(...), throw: false);
        }
        try {
            return $request->send($method, 'https://api.tatum.io'.$path, $body === [] ? ['query' => $query] : ['query' => $query, 'json' => $body]);
        } catch (ConnectionException|RequestException) {
            throw new DomainException('Tatum subscription request failed.');
        }
    }
}
