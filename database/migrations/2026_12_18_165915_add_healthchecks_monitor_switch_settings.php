<?php

use App\Models\SystemConfig;
use App\Support\PlatformMonitoringSettings;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        foreach ($this->keys() as $key) {
            DB::table('system_configs')->insertOrIgnore([
                'config_key' => $key,
                'config_value' => null,
                'value_type' => 'secret',
                'group' => 'platform_monitoring',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            SystemConfig::forget($key);
        }
    }

    public function down(): void
    {
        DB::table('system_configs')->whereIn('config_key', $this->keys())->delete();
        foreach ($this->keys() as $key) {
            SystemConfig::forget($key);
        }
    }

    private function keys(): array
    {
        return [PlatformMonitoringSettings::HEALTHCHECKS_API_KEY, PlatformMonitoringSettings::HEALTHCHECKS_PAUSE_STATE];
    }
};
