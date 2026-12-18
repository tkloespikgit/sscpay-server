<?php

namespace App\Services\PlatformMonitoring;

final class MonitorCatalog
{
    public const QUEUES = [
        'notifications' => ['SendOrderNotificationJob'],
        'payment-links' => ['SendPaymentLinkJob'],
        'default' => ['SendTelegramNotification', 'SendLogisticsAnomalyNotification', 'QueryCryptoAddressCheck'],
        'low' => ['SyncSiteProductsJob', 'ProcessLogisticsImportJob', 'SyncOrderTrackingJob', 'SyncMerchantShipmentJob', 'RegisterLogisticsTrackingJob', 'NotifyAdConversionJob'],
    ];

    public const BUSINESS = ['accounting', 'settlement', 'fund-freeze', 'crypto-verify', 'crypto-settlement'];

    public const RETIRED_BACKUP_KEYS = ['backup', 'external:backup'];

    private const INFRASTRUCTURE = ['website', 'scheduler', 'collector', 'ops-delivery'];

    /** @return array<string, list<string>> */
    public static function overviewGroups(): array
    {
        return [
            'infrastructure' => self::INFRASTRUCTURE,
            'workers' => array_map(fn (string $queue): string => 'worker:'.$queue, array_keys(self::QUEUES)),
            'business' => [
                ...self::BUSINESS,
                'manual-accounting',
                ...(PaymentStatusDiscrepancies::enabled() ? [PaymentStatusDiscrepancies::KEY] : []),
                ExchangeRateReadings::FETCH,
                ExchangeRateReadings::FRESHNESS,
            ],
        ];
    }

    public static function labels(): array
    {
        $keys = [...self::INFRASTRUCTURE, 'manual-accounting', PaymentStatusDiscrepancies::KEY, ExchangeRateReadings::FETCH, ExchangeRateReadings::FRESHNESS, ...self::BUSINESS];
        $labels = [];
        foreach ($keys as $key) {
            $labels[$key] = __('platform_monitoring.monitors.'.$key);
        }
        foreach (self::QUEUES as $queue => $jobs) {
            $labels['worker:'.$queue] = __('platform_monitoring.worker', ['queue' => $queue]);
            foreach ($jobs as $job) {
                $labels['queue:'.$queue.':'.$job] = __('platform_monitoring.jobs.'.$job).' · '.$queue;
            }
        }

        foreach (array_keys($labels) as $key) {
            if (self::isExternal($key)) {
                $labels['external:'.$key] = $labels[$key];
            }
        }

        $labels['backup'] = $labels['external:backup'] = __('platform_monitoring.monitors.backup');

        return $labels;
    }

    public static function label(string $key): string
    {
        if (self::isPaymentDiscrepancy($key)) {
            return __('platform_monitoring.monitors.'.PaymentStatusDiscrepancies::KEY).' · #'.substr($key, strlen(PaymentStatusDiscrepancies::KEY) + 1);
        }

        return self::labels()[$key] ?? $key;
    }

    public static function isPaymentDiscrepancy(string $key): bool
    {
        return str_starts_with($key, PaymentStatusDiscrepancies::KEY.':');
    }

    public static function isExternal(string $key): bool
    {
        return in_array($key, self::INFRASTRUCTURE, true) || (str_starts_with($key, 'worker:') && isset(self::QUEUES[substr($key, 7)]));
    }
}
