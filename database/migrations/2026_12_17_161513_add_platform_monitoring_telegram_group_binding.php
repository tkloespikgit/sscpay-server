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
        DB::table('system_configs')->insertOrIgnore([
            'config_key' => PlatformMonitoringSettings::TELEGRAM_GROUP_BINDING,
            'group' => 'platform_monitoring',
            'value_type' => SystemConfig::TYPE_STRING,
            'config_value' => null,
            'description' => '平台告警使用的 Telegram 运维群绑定。',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        SystemConfig::forget(PlatformMonitoringSettings::TELEGRAM_GROUP_BINDING);
    }

    public function down(): void
    {
        DB::table('system_configs')->where('config_key', PlatformMonitoringSettings::TELEGRAM_GROUP_BINDING)->delete();
        SystemConfig::forget(PlatformMonitoringSettings::TELEGRAM_GROUP_BINDING);
    }
};
