<?php

namespace App\Http\Controllers;

use App\Services\PlatformMonitoring\ExternalMonitorProvider;
use App\Services\PlatformMonitoring\MonitorCatalog;
use App\Services\PlatformMonitoring\MonitorStore;
use App\Support\PlatformMonitoringSettings;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

final class PlatformMonitorWebhookController
{
    public function __invoke(Request $request, string $monitor, MonitorStore $store): Response
    {
        $provider = ExternalMonitorProvider::Healthchecks;
        $this->authenticate($request, $provider);
        abort_unless(MonitorCatalog::isExternal($monitor) && PlatformMonitoringSettings::externalBinding($monitor)['provider'] === $provider, 404);

        $data = $request->validate([
            'status' => ['required', Rule::in(['up', 'down'])],
            'observed_at' => ['required', 'date', 'before_or_equal:'.now()->addMinute()->toIso8601String()],
        ]);

        return $this->record($store, $provider, $monitor, $data['status'] === 'up', Carbon::parse($data['observed_at']));
    }

    public function hetrixTools(Request $request, MonitorStore $store): Response
    {
        $provider = ExternalMonitorProvider::HetrixTools;
        $this->authenticate($request, $provider);

        $data = $request->validate([
            'monitor_id' => ['required', 'string', 'regex:'.PlatformMonitoringSettings::HETRIXTOOLS_MONITOR_ID_PATTERN],
            'monitor_status' => ['required', Rule::in(['online', 'offline'])],
            'timestamp' => ['required', 'integer', 'min:1', 'max:'.now()->addMinute()->timestamp],
        ]);
        $monitor = PlatformMonitoringSettings::hetrixToolsMonitor($data['monitor_id']);
        abort_if($monitor === null, 404);

        return $this->record($store, $provider, $monitor, $data['monitor_status'] === 'online', Carbon::createFromTimestampUTC((int) $data['timestamp']));
    }

    private function authenticate(Request $request, ExternalMonitorProvider $provider): void
    {
        abort_unless(PlatformMonitoringSettings::enabled(), 404);
        $token = PlatformMonitoringSettings::externalToken($provider);
        abort_unless($token !== null && strlen($token) >= PlatformMonitoringSettings::TOKEN_MIN_LENGTH, 404);
        abort_unless(hash_equals($token, (string) $request->bearerToken()), 401);
    }

    private function record(MonitorStore $store, ExternalMonitorProvider $provider, string $monitor, bool $healthy, Carbon $at): Response
    {
        $store->observe('external:'.$monitor, $healthy ? 'healthy' : 'critical', [
            'probe' => 'external',
            'provider' => $provider->value,
        ], immediate: true, at: $at, external: true);

        return response()->noContent();
    }
}
