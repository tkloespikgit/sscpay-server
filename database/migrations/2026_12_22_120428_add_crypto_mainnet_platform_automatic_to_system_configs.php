<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $key = 'crypto.mainnet_platform_automatic_enabled';
        DB::table('system_configs')->insertOrIgnore([
            'config_key' => $key, 'config_value' => 'false', 'value_type' => 'boolean', 'group' => 'crypto',
            'description' => '允许平台钱包主网自动归集，仍需归集总开关、币种开关、归属人和本机分别授权',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        Cache::forget('system_config:'.$key);
    }

    /** 旧版本不读取此开关。保留管理员的选择。 */
    public function down(): void {}
};
