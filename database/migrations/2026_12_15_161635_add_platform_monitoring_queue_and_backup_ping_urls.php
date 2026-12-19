<?php

use App\Models\SystemConfig;
use App\Support\PlatformMonitoringSettings;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $legacy = [PlatformMonitoringSettings::BACKUP_PING_URL => config('platform-monitoring.backup_ping')];
        foreach (PlatformMonitoringSettings::QUEUE_PING_URLS as $queue => $key) {
            $legacy[$key] = config('platform-monitoring.queue_pings.'.$queue);
        }

        $now = now();
        DB::table('system_configs')->insertOrIgnore(collect($legacy)
            ->map(fn (?string $url, string $key): array => [
                'config_key' => $key,
                'group' => 'platform_monitoring',
                'value_type' => 'string',
                'config_value' => trim($url ?? ''),
                'secret_value' => null,
                'description' => 'Healthchecks Ping URL',
                'created_at' => $now,
                'updated_at' => $now,
            ])->values()->all());

        $this->forgetSettings();
    }

    public function down(): void
    {
        DB::table('system_configs')->whereIn('config_key', $this->keys())->delete();

        $this->forgetSettings();
    }

    /** @return list<string> */
    private function keys(): array
    {
        return [PlatformMonitoringSettings::BACKUP_PING_URL, ...array_values(PlatformMonitoringSettings::QUEUE_PING_URLS)];
    }

    private function forgetSettings(): void
    {
        foreach ($this->keys() as $key) {
            SystemConfig::forget($key);
        }
    }
};
