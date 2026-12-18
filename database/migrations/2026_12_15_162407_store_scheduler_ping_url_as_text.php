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
        DB::transaction(function (): void {
            $query = DB::table('system_configs')->where('config_key', PlatformMonitoringSettings::SCHEDULER_PING_URL)
                ->where('value_type', 'secret');
            $record = $query->lockForUpdate()->first();
            if ($record === null) {
                return;
            }

            $query->update([
                'value_type' => 'string',
                'config_value' => filled($record->secret_value) ? Crypt::decryptString($record->secret_value) : '',
                'secret_value' => null,
                'updated_at' => now(),
            ]);
        });

        SystemConfig::forget(PlatformMonitoringSettings::SCHEDULER_PING_URL);
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            $query = DB::table('system_configs')->where('config_key', PlatformMonitoringSettings::SCHEDULER_PING_URL)
                ->where('value_type', 'string');
            $record = $query->lockForUpdate()->first();
            if ($record === null) {
                return;
            }

            $query->update([
                'value_type' => 'secret',
                'config_value' => null,
                'secret_value' => filled($record->config_value) ? Crypt::encryptString($record->config_value) : null,
                'updated_at' => now(),
            ]);
        });

        SystemConfig::forget(PlatformMonitoringSettings::SCHEDULER_PING_URL);
    }
};
