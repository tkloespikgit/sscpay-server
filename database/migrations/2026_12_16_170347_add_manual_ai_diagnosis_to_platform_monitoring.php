<?php

use App\Models\SystemConfig;
use App\Support\PlatformMonitoringSettings;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_monitor_alerts', function (Blueprint $table): void {
            $table->json('ai_diagnosis')->nullable();
        });

        $now = now();
        DB::table('system_configs')->insertOrIgnore([
            [
                'config_key' => PlatformMonitoringSettings::OPENAI_API_KEY,
                'group' => 'platform_monitoring',
                'value_type' => 'secret',
                'config_value' => null,
                'secret_value' => null,
                'description' => '手动告警诊断使用的 OpenAI API Key。',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'config_key' => PlatformMonitoringSettings::OPENAI_MODEL,
                'group' => 'platform_monitoring',
                'value_type' => 'string',
                'config_value' => PlatformMonitoringSettings::DEFAULT_OPENAI_MODEL,
                'secret_value' => null,
                'description' => '手动告警诊断使用的 OpenAI 模型。',
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        $this->forgetSettings();
    }

    public function down(): void
    {
        DB::table('system_configs')->whereIn('config_key', [
            PlatformMonitoringSettings::OPENAI_API_KEY, PlatformMonitoringSettings::OPENAI_MODEL,
        ])->delete();

        Schema::table('platform_monitor_alerts', function (Blueprint $table): void {
            $table->dropColumn('ai_diagnosis');
        });

        $this->forgetSettings();
    }

    private function forgetSettings(): void
    {
        SystemConfig::forget(PlatformMonitoringSettings::OPENAI_API_KEY);
        SystemConfig::forget(PlatformMonitoringSettings::OPENAI_MODEL);
    }
};
