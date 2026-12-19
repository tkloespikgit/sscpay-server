<?php

use App\Models\SystemConfig;
use App\Support\PlatformMonitoringSettings;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        foreach (PlatformMonitoringSettings::EXTERNAL_PROVIDERS as $monitor => $key) {
            $this->addSetting($key, 'string', '{"provider":"healthchecks"}', 'External monitoring provider for '.$monitor);
        }

        $this->addSetting(PlatformMonitoringSettings::HETRIXTOOLS_TOKEN, 'secret', null, 'HetrixTools webhook authentication token');
    }

    public function down(): void
    {
        $keys = [...array_values(PlatformMonitoringSettings::EXTERNAL_PROVIDERS), PlatformMonitoringSettings::HETRIXTOOLS_TOKEN];
        DB::table('system_configs')->whereIn('config_key', $keys)->delete();
        foreach ($keys as $key) {
            SystemConfig::forget($key);
        }
    }

    private function addSetting(string $key, string $type, ?string $value, string $description): void
    {
        DB::table('system_configs')->insertOrIgnore([
            'config_key' => $key,
            'group' => 'platform_monitoring',
            'value_type' => $type,
            'config_value' => $value,
            'description' => $description,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        SystemConfig::forget($key);
    }
};
