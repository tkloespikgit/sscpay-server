<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const PREFIX = '商户订单回调：';

    public function up(): void
    {
        foreach ($this->settings('notify')->get(['id', 'description']) as $setting) {
            $description = $setting->description ?? '';
            DB::table('system_configs')->where('id', $setting->id)->update([
                'group' => 'platform_monitoring',
                'description' => str_starts_with($description, self::PREFIX) ? $description : self::PREFIX.$description,
            ]);
        }
    }

    public function down(): void
    {
        foreach ($this->settings('platform_monitoring')->get(['id', 'description']) as $setting) {
            $description = $setting->description ?? '';
            DB::table('system_configs')->where('id', $setting->id)->update([
                'group' => 'notify',
                'description' => str_starts_with($description, self::PREFIX) ? substr($description, strlen(self::PREFIX)) : $setting->description,
            ]);
        }
    }

    private function settings(string $group): Builder
    {
        return DB::table('system_configs')->where('group', $group)->whereIn('config_key', [
            'notify.max_attempts',
            'notify.response_body_max_length',
            'notify.retry_intervals_seconds',
        ]);
    }
};
