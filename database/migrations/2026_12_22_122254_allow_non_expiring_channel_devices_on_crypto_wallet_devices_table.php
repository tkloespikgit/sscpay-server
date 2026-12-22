<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('crypto_wallet_devices', function (Blueprint $table): void {
            $table->timestamp('expires_at')->nullable()->change();
            $table->string('device_name', 64)->nullable();
        });

        // A prior temporary grant or unredeemed code cannot become lasting consent.
        DB::table('crypto_wallet_devices')->whereNull('merchant_id')->whereNull('revoked_at')
            ->update(['revoked_at' => now(), 'code_hash' => null, 'token_hash' => null]);
    }

    public function down(): void
    {
        if (DB::table('crypto_wallet_devices')->whereNull('expires_at')->orWhereNotNull('device_name')->exists()) {
            throw new LogicException('Cannot remove a permanent channel grant or its device name from wallet history.');
        }
        Schema::table('crypto_wallet_devices', function (Blueprint $table): void {
            $table->timestamp('expires_at')->nullable(false)->change();
            $table->dropColumn('device_name');
        });
    }
};
