<?php

namespace App\Services\PlatformMonitoring;

use App\Support\PlatformMonitoringSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

final class MonitorTransport
{
    public function ping(#[\SensitiveParameter] ?string $url, ExternalMonitorProvider $provider = ExternalMonitorProvider::Healthchecks): bool
    {
        if (! is_string($url) || ! preg_match($provider->heartbeatPattern(), $url)) {
            return false;
        }

        try {
            if ($provider->sendHeartbeat(Http::connectTimeout(1)->timeout(2)->withoutRedirecting(), $url)) {
                return true;
            }
        } catch (Throwable) {
            // The exception may include the private ping address.
        }

        Log::warning('Platform monitoring heartbeat was not accepted.');

        return false;
    }

    public function observeSafely(string $key, string $status, array $details = [], bool $external = false): void
    {
        try {
            app(MonitorStore::class)->observe($key, $status, $details, immediate: true, external: $external);
        } catch (Throwable) {
            Log::warning('Platform monitoring could not record an observation.', ['monitor' => $key]);
        }
    }

    public function scheduler(): void
    {
        try {
            $url = PlatformMonitoringSettings::schedulerPingUrl();
            $provider = PlatformMonitoringSettings::externalBinding('scheduler')['provider'];
        } catch (Throwable) {
            Log::warning('The scheduler heartbeat setting could not be read.');
            $this->observeSafely('scheduler', 'unknown', ['probe' => 'failed'], external: true);

            return;
        }
        $configured = filled($url);
        $accepted = $this->sendManagedHeartbeat($url, $provider);
        $this->observeSafely('scheduler', $configured && ! $accepted ? 'unknown' : 'healthy', [
            'probe' => $accepted ? 'accepted' : ($configured ? 'failed' : 'local'),
        ], external: true);
    }

    public function pipelineCompleted(string $monitor): void
    {
        $this->observeSafely($monitor, 'healthy', external: true);
        try {
            $provider = PlatformMonitoringSettings::externalBinding($monitor)['provider'];
            $this->sendManagedHeartbeat(PlatformMonitoringSettings::pipelinePingUrl($monitor), $provider);
        } catch (Throwable) {
            Log::warning('A platform monitoring heartbeat provider could not be read.', ['monitor' => $monitor]);
        }
    }

    private function sendManagedHeartbeat(#[\SensitiveParameter] ?string $url, ExternalMonitorProvider $provider): bool
    {
        $id = $provider === ExternalMonitorProvider::Healthchecks ? HealthchecksManagement::checkId($url) : null;
        if ($id === null) {
            return $this->ping($url, $provider);
        }

        try {
            return Cache::lock(HealthchecksMonitorSwitch::LOCK, 90)->block(4, fn (): bool => app(HealthchecksMonitorSwitch::class)->canSend($id)
                && $this->ping($url, $provider));
        } catch (Throwable) {
            Log::warning('Platform monitoring heartbeat could not be sent during Healthchecks coordination.');

            return false;
        }
    }
}
