<?php

use App\Models\SystemConfig;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $token = (string) config('platform-monitoring.healthchecks_token');
        $now = now();

        DB::table('system_configs')->insertOrIgnore([
            'config_key' => 'platform_monitoring.external_token',
            'group' => 'platform_monitoring',
            'value_type' => 'secret',
            'config_value' => null,
            'secret_value' => $token === '' ? null : Crypt::encryptString($token),
            'description' => '外部监控回传所用的 Bearer 令牌。',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        SystemConfig::forget('platform_monitoring.external_token');
    }

    public function down(): void
    {
        DB::table('system_configs')->where('config_key', 'platform_monitoring.external_token')->delete();

        SystemConfig::forget('platform_monitoring.external_token');
    }
};
