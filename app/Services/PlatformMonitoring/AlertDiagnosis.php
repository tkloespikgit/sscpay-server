<?php

namespace App\Services\PlatformMonitoring;

use App\Models\PlatformMonitorAlert;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

final class AlertDiagnosis
{
    /** @return array{reason: string, queue: ?string, evidence: list<array{key: string, status: string, time: string}>} */
    public function forAlert(PlatformMonitorAlert $alert, Collection $readings): array
    {
        if ($alert->resolved_at !== null) {
            return ['reason' => 'resolved', 'queue' => null, 'evidence' => []];
        }

        $external = str_starts_with($alert->key, 'external:');
        $key = Str::after($alert->key, 'external:');
        [$type, $queue] = array_pad(explode(':', $key, 3), 2, null);
        $queue = $queue !== null && isset(MonitorCatalog::QUEUES[$queue]) ? $queue : null;
        $workerKey = $queue !== null ? 'worker:'.$queue : null;
        $currentReading = $readings->get($alert->key);
        $current = $this->status($currentReading);
        $worker = $workerKey !== null ? $this->status($readings->get($workerKey)) : null;
        $scheduler = $this->status($readings->get('scheduler'));
        $stalePeers = $current === 'stale'
            ? $this->stalePeers($readings, $alert->key, $currentReading->observed_at)
            : collect();
        $details = $currentReading->details ?? $alert->details;

        $reason = match (true) {
            $external && $current === 'healthy' => 'checking_recovery',
            $external && $key === 'scheduler' => match ($scheduler) {
                'healthy' => 'scheduler_outbound',
                'unknown' => 'scheduler_send_failed',
                default => 'scheduler_heartbeat_missing',
            },
            $external && $key === 'website' => 'website_down',
            $external && $type === 'worker' => 'external_worker',
            $external && $key === 'backup' => 'external_backup',
            $external && $key === 'collector' => 'external_collector',
            $external && $key === 'ops-delivery' => 'external_ops_delivery',
            $current === 'stale' && ($scheduler === 'stale' || $stalePeers->count() >= 2) => 'collector_stale',
            $current === 'stale' => 'reading_stale',
            in_array($current, ['awaiting', 'unknown', 'disabled'], true) => 'insufficient',
            $current === 'healthy' => 'checking_recovery',
            MonitorCatalog::isPaymentDiscrepancy($key) => 'payment_status_mismatch',
            $type === 'worker' && ($details['stage'] ?? null) === 'queue-data-unavailable' => 'queue_data_unavailable',
            $type === 'worker' || ($type === 'queue' && $worker === 'critical') => 'worker_not_consuming',
            $type === 'queue' && isset($details['run_seconds'])
                && $details['run_seconds'] > (int) config('platform-monitoring.worker_timeouts.'.$queue) => 'queue_running',
            $type === 'queue' => match ($details['stage'] ?? null) {
                'retry' => 'queue_retry',
                default => 'queue_waiting',
            },
            $key === 'backup' => ($alert->details['stage'] ?? null) === 'backup-timeout' ? 'backup_timeout' : 'backup_failed',
            $key === ExchangeRateReadings::FETCH => 'exchange_fetch',
            $key === ExchangeRateReadings::FRESHNESS => 'exchange_freshness',
            in_array($key, MonitorCatalog::BUSINESS, true) => str_replace('-', '_', $key),
            default => 'insufficient',
        };

        $keys = [$alert->key];
        if ($external && $key !== 'website') {
            $keys[] = $key;
        }
        if ($type === 'queue' && $workerKey !== null) {
            $keys[] = $workerKey;
        }
        if (! $external && in_array($reason, ['collector_stale', 'reading_stale', 'insufficient'], true)) {
            $keys[] = 'scheduler';
        }
        if ($reason === 'collector_stale') {
            $keys = [...$keys, ...$stalePeers->take(2)->keys()->all()];
        }

        $evidence = [];
        foreach (array_unique($keys) as $readingKey) {
            $reading = $readings->get($readingKey);
            if (($reading->observed_at ?? null) !== null) {
                $evidence[] = ['key' => $readingKey, 'status' => $this->status($reading), 'time' => $reading->observed_at];
            }
        }

        return ['reason' => $reason, 'queue' => $queue, 'evidence' => $evidence];
    }

    private function stalePeers(Collection $readings, string $key, string $observedAt): Collection
    {
        $time = Carbon::parse($observedAt);

        return $readings->only([...MonitorCatalog::BUSINESS, ExchangeRateReadings::FRESHNESS, 'worker:default'])
            ->except($key)
            ->filter(fn (object $reading): bool => $this->status($reading) === 'stale'
                && Carbon::parse($reading->observed_at)->diffInSeconds($time, absolute: true) <= 60);
    }

    private function status(?object $reading): string
    {
        if (($reading->observed_at ?? null) === null) {
            return 'awaiting';
        }

        $expires = ! in_array($reading->key, ['backup', ExchangeRateReadings::FETCH], true)
            && ! str_starts_with($reading->key, 'external:');

        return $expires && Carbon::parse($reading->observed_at)->lt(now()->subSeconds(MonitorStore::READING_MAX_AGE_SECONDS))
            ? 'stale'
            : $reading->status;
    }
}
