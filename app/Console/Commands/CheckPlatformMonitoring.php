<?php

namespace App\Console\Commands;

use App\Services\OrderPaymentStatusService;
use App\Services\PlatformMonitoring\BusinessReadings;
use App\Services\PlatformMonitoring\ExchangeRateReadings;
use App\Services\PlatformMonitoring\MonitorTransport;
use App\Services\PlatformMonitoring\OpsDelivery;
use App\Services\PlatformMonitoring\PaymentStatusDiscrepancies;
use App\Services\PlatformMonitoring\QueueReadings;
use App\Support\PlatformMonitoringSettings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class CheckPlatformMonitoring extends Command
{
    protected $signature = 'platform:monitor {--deliver : Deliver pending notifications to the platform operations group} {--recheck-payments : Recheck unresolved payment discrepancies}';

    protected $description = 'Collect platform monitoring observations or deliver the operations outbox';

    public function handle(BusinessReadings $business, QueueReadings $queues, ExchangeRateReadings $exchange, OpsDelivery $delivery, PaymentStatusDiscrepancies $payments, MonitorTransport $transport): int
    {
        if (! PlatformMonitoringSettings::enabled()) {
            return self::SUCCESS;
        }

        if ($this->option('deliver')) {
            if ($delivery->deliver()) {
                $transport->pipelineCompleted('ops-delivery');
            }

            return self::SUCCESS;
        }

        if ($this->option('recheck-payments')) {
            $payments->recheckDue(app(OrderPaymentStatusService::class));

            return self::SUCCESS;
        }

        $failed = false;
        foreach ([
            ExchangeRateReadings::class => $exchange->collect(...),
            BusinessReadings::class => $business->collect(...),
            QueueReadings::class => $queues->collect(...),
            PaymentStatusDiscrepancies::class => $payments->collect(...),
        ] as $name => $collect) {
            try {
                $collect();
            } catch (Throwable) {
                $failed = true;
                Log::warning('Platform monitoring collector failed.', ['collector' => $name]);
            }
        }

        if ($failed) {
            return self::FAILURE;
        }

        $transport->pipelineCompleted('collector');

        return self::SUCCESS;
    }
}
