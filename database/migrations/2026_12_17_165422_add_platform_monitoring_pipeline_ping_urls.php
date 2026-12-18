<?php

use App\Models\SystemConfig;
use App\Support\PlatformMonitoringSettings;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        foreach (PlatformMonitoringSettings::PIPELINE_PING_URLS as $key) {
            DB::table('system_configs')->insertOrIgnore([
                'config_key' => $key,
                'group' => 'platform_monitoring',
                'value_type' => 'string',
                'config_value' => '',
                'description' => 'Healthchecks Ping URL',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            SystemConfig::forget($key);
        }
    }

    public function down(): void
    {
        $keys = PlatformMonitoringSettings::PIPELINE_PING_URLS;
        DB::table('system_configs')->whereIn('config_key', array_values($keys))->delete();
        foreach ($keys as $key) {
            SystemConfig::forget($key);
        }
    }
};
