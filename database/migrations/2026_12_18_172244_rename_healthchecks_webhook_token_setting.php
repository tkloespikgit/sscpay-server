<?php

use App\Models\SystemConfig;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $this->renameSetting('platform_monitoring.external_token', 'platform_monitoring.healthchecks_token', 'Healthchecks.io 回传所用的 Bearer 令牌。');
    }

    public function down(): void
    {
        $this->renameSetting('platform_monitoring.healthchecks_token', 'platform_monitoring.external_token', '外部监控回传所用的 Bearer 令牌。');
    }

    private function renameSetting(string $from, string $to, string $description): void
    {
        DB::transaction(function () use ($from, $to, $description): void {
            $settings = DB::table('system_configs')->whereIn('config_key', [$from, $to])->lockForUpdate()->get(['config_key'])->keyBy('config_key');
            if (! $settings->has($from)) {
                return;
            }

            if ($settings->has($to)) {
                throw new RuntimeException('Both Healthchecks webhook token settings exist. Resolve the duplicate before migrating.');
            }

            DB::table('system_configs')->where('config_key', $from)->update([
                'config_key' => $to,
                'description' => $description,
                'updated_at' => now(),
            ]);
        }, 3);

        SystemConfig::forget($from);
        SystemConfig::forget($to);
    }
};
