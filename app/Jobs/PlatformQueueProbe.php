<?php

namespace App\Jobs;

use App\Services\PlatformMonitoring\MonitorTransport;
use App\Support\PlatformMonitoringSettings;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

class PlatformQueueProbe implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $uniqueFor = 3600;

    public function __construct(public readonly string $queueName) {}

    public function uniqueId(): string
    {
        return $this->queueName;
    }

    public function handle(MonitorTransport $transport): void
    {
        if (! PlatformMonitoringSettings::enabled()) {
            return;
        }

        Cache::put('platform-monitor:worker:'.$this->queueName, now()->timestamp, now()->addDay());

        $transport->ping(PlatformMonitoringSettings::queuePingUrl($this->queueName));
    }
}
