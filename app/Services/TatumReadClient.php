<?php

namespace App\Services;

use App\Models\SystemConfig;
use App\Support\CryptoAmount;
use App\Support\CryptoAssetRegistry;
use App\Support\CryptoRuntimeSettings;
use App\Support\TatumHttpRetry;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

/** Reads the USD market rate used for checkout quotes. */
final class TatumReadClient
{
    public function __construct(private readonly CryptoAssetRegistry $assets) {}

    /** @return array{value: string, at: CarbonImmutable, source: string} */
    public function usdPrice(string $assetKey): array
    {
        $asset = $this->assets->get($assetKey);
        $result = $this->getUsdRate($asset['asset']);
        $value = $result['value'] ?? null;
        $timestamp = $result['timestamp'] ?? null;
        if (! is_string($value) || ! is_int($timestamp) || $timestamp <= 0
            || ($result['basePair'] ?? null) !== 'USD' || ($result['symbol'] ?? null) !== $asset['asset']) {
            throw new DomainException('Tatum returned an invalid USD market quote.');
        }
        try {
            [$numerator] = CryptoAmount::fraction($value);
        } catch (InvalidArgumentException) {
            throw new DomainException('Tatum returned an invalid USD market quote.');
        }
        if ($numerator === '0') {
            throw new DomainException('Tatum market price must be positive.');
        }
        $maxAge = SystemConfig::get('crypto.max_market_price_age_seconds');
        if (! is_string($maxAge) || ! preg_match('/^[1-9][0-9]{0,6}$/D', $maxAge)
            || $timestamp > now()->getTimestampMs() || $timestamp < now()->getTimestampMs() - (int) $maxAge * 1000) {
            throw new DomainException('Tatum market quote is stale or freshness is unconfigured.');
        }
        $at = CarbonImmutable::createFromTimestampMs($timestamp);

        return ['value' => $value, 'at' => $at, 'source' => 'Tatum'];
    }

    /** @return array<string, mixed> */
    private function getUsdRate(string $symbol): array
    {
        $key = CryptoRuntimeSettings::get('api_key');
        if (! is_string($key) || trim($key) === '') {
            throw new DomainException('Tatum credentials are not configured for this environment.');
        }
        try {
            $response = Http::acceptJson()->withHeaders(['x-api-key' => $key])
                ->connectTimeout((int) CryptoRuntimeSettings::get('connect_timeout', 3))
                ->timeout((int) CryptoRuntimeSettings::get('timeout', 10))
                ->withoutRedirecting()->retry(2, TatumHttpRetry::delay(...), TatumHttpRetry::shouldRetry(...))
                ->get('https://api.tatum.io/v4/data/rate/symbol', ['symbol' => $symbol, 'basePair' => 'USD'])->throw();
            if (! $response->successful()) {
                throw new DomainException('Tatum read request failed.');
            }
            $data = $response->json();
            if (! is_array($data) || array_is_list($data)) {
                throw new DomainException('Tatum returned an invalid response.');
            }

            return $data;
        } catch (RequestException $error) {
            throw new DomainException('Tatum read request failed.', $error->response->status());
        } catch (ConnectionException) {
            throw new DomainException('Tatum read request failed.');
        }
    }
}
