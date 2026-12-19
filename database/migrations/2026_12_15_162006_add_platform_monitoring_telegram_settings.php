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
        $token = trim((string) config('platform-monitoring.telegram_token'));
        $chatId = trim((string) config('platform-monitoring.telegram_chat'));
        $now = now();

        DB::table('system_configs')->insertOrIgnore([
            [
                'config_key' => PlatformMonitoringSettings::TELEGRAM_BOT_TOKEN,
                'group' => 'platform_monitoring',
                'value_type' => 'secret',
                'config_value' => null,
                'secret_value' => $token === '' ? null : Crypt::encryptString($token),
                'description' => '运维告警 Telegram Bot Token。',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'config_key' => PlatformMonitoringSettings::TELEGRAM_CHAT_ID,
                'group' => 'platform_monitoring',
                'value_type' => 'string',
                'config_value' => $chatId,
                'secret_value' => null,
                'description' => '接收平台告警和恢复通知的 Telegram 群 ID。',
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        $this->forgetSettings();
    }

    public function down(): void
    {
        DB::table('system_configs')->whereIn('config_key', [
            PlatformMonitoringSettings::TELEGRAM_BOT_TOKEN, PlatformMonitoringSettings::TELEGRAM_CHAT_ID,
        ])->delete();

        $this->forgetSettings();
    }

    private function forgetSettings(): void
    {
        SystemConfig::forget(PlatformMonitoringSettings::TELEGRAM_BOT_TOKEN);
        SystemConfig::forget(PlatformMonitoringSettings::TELEGRAM_CHAT_ID);
    }
};
