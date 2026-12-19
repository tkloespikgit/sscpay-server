<?php

use App\Models\SystemConfig;
use App\Support\PlatformMonitoringSettings;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $url = trim((string) config('platform-monitoring.scheduler_ping'));
        $now = now();

        DB::table('system_configs')->insertOrIgnore([
            [
                'config_key' => PlatformMonitoringSettings::ENABLED,
                'group' => 'platform_monitoring',
                'value_type' => 'boolean',
                'config_value' => 'false',
                'secret_value' => null,
                'description' => '启用平台监控、告警采集与运维通知投递。',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'config_key' => PlatformMonitoringSettings::SCHEDULER_PING_URL,
                'group' => 'platform_monitoring',
                'value_type' => 'secret',
                'config_value' => null,
                'secret_value' => $url === '' ? null : Crypt::encryptString($url),
                'description' => 'Laravel 调度器发送 Healthchecks 心跳使用的完整 UUID 地址。',
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        $this->forgetSettings();
    }

    public function down(): void
    {
        DB::table('system_configs')->whereIn('config_key', [
            PlatformMonitoringSettings::ENABLED, PlatformMonitoringSettings::SCHEDULER_PING_URL,
        ])->delete();

        $this->forgetSettings();
    }

    private function forgetSettings(): void
    {
        SystemConfig::forget(PlatformMonitoringSettings::ENABLED);
        SystemConfig::forget(PlatformMonitoringSettings::SCHEDULER_PING_URL);
    }
};
