<?php

namespace App\Services\PlatformMonitoring;

use App\Models\ExchangeRate;
use App\Models\SystemConfig;
use App\Support\PlatformMonitoringSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class ExchangeRateReadings
{
    public const FETCH = 'exchange-rate-fetch';

    public const FRESHNESS = 'exchange-rate-freshness';

    public const WARNING_SECONDS = 135 * 60;

    public const CRITICAL_SECONDS = 255 * 60;

    public function __construct(private readonly MonitorStore $store) {}

    /** @param list<string> $writtenCurrencies */
    public function recordResult(array $writtenCurrencies): void
    {
        if (! PlatformMonitoringSettings::enabled()) {
            return;
        }

        try {
            $this->collectReadings($writtenCurrencies);
        } catch (Throwable) {
            Log::warning('Platform monitoring could not record the exchange rate fetch result.');
        }
    }

    public function collect(): void
    {
        $this->collectReadings(null);
    }

    /** @param list<string>|null $writtenCurrencies Null means a freshness check without a fetch result. */
    private function collectReadings(?array $writtenCurrencies): void
    {
        DB::transaction(function () use ($writtenCurrencies): void {
            $readings = DB::table('platform_monitor_readings');
            $readings->insertOrIgnore(['key' => self::FETCH, 'status' => 'unknown', 'details' => '{}']);
            $fetch = $readings->where('key', self::FETCH)->lockForUpdate()->first();
            $previous = $readings->where('key', self::FRESHNESS)->first();
            $trackedSince = $previous ? json_decode($previous->details, true, flags: JSON_THROW_ON_ERROR)['tracked_since'] ?? [] : [];
            $currencies = collect(SystemConfig::getArray('exchange.supported_currencies'))
                ->filter(fn ($currency): bool => is_string($currency) && preg_match('/\A[A-Z]{3}\z/', $currency) === 1 && $currency !== 'USD')
                ->unique()->values()->all();
            $now = now();

            if ($currencies === []) {
                $this->store->observe(self::FETCH, 'disabled');
                $this->store->observe(self::FRESHNESS, 'disabled');

                return;
            }

            $rates = ExchangeRate::query()->where('base_currency', 'USD')->whereIn('target_currency', $currencies)
                ->where('rate', '>', 0)->get(['target_currency', 'retrieved_at'])->keyBy('target_currency');
            $stale = [];
            $oldest = 0;
            $latest = null;
            $tracking = [];
            foreach ($currencies as $currency) {
                $retrievedAt = $rates->get($currency)?->retrieved_at;
                $latest = max($latest, $retrievedAt?->toDateTimeString());
                $tracking[$currency] = $trackedSince[$currency]
                    ?? ($previous === null && $retrievedAt ? $retrievedAt->timestamp : $now->timestamp);
                $seconds = $now->timestamp - max($tracking[$currency], $retrievedAt?->timestamp ?? 0);
                if ($seconds >= self::WARNING_SECONDS) {
                    $stale[$currency] = ['last_updated' => $retrievedAt?->toDateTimeString(), 'seconds' => $seconds];
                    $oldest = max($oldest, $seconds);
                }
            }

            $fetchStatus = $fetch->status;
            if ($writtenCurrencies !== null) {
                $missing = array_values(array_diff($currencies, $writtenCurrencies));
                $fetchStatus = count($missing) === count($currencies) ? 'critical' : 'healthy';
                $this->store->observe(self::FETCH, $fetchStatus, [
                    'stage' => 'exchange-fetch',
                    'count' => count($missing),
                    'currency_codes' => $missing,
                    'last_exchange_update' => $latest,
                ], immediate: true);
            } elseif ($fetchStatus === 'disabled') {
                $this->store->observe(self::FETCH, 'unknown');
            }

            $this->store->observe(self::FRESHNESS, match (true) {
                $oldest >= self::CRITICAL_SECONDS => 'critical',
                $oldest >= self::WARNING_SECONDS => 'warning',
                default => 'healthy',
            }, [
                'stage' => 'exchange-freshness',
                'count' => count($stale),
                'seconds' => $oldest,
                'currency_codes' => array_keys($stale),
                'currencies' => $stale,
                'tracked_since' => $tracking,
                'last_exchange_update' => $latest,
            ], immediate: true, suppressCriticalDelivery: $fetchStatus === 'critical');
        }, 3);
    }
}
