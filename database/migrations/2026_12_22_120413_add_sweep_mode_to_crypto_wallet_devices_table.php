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
            $table->string('sweep_mode', 12)->nullable();
        });

        // A channel grant requires explicit owner consent to the new mode.
        DB::table('crypto_wallet_devices')->whereNull('merchant_id')->whereNull('revoked_at')
            ->update(['revoked_at' => now(), 'token_hash' => null, 'code_hash' => null]);
    }

    public function down(): void
    {
        if (DB::table('crypto_wallet_devices')->whereNotNull('sweep_mode')->exists()) {
            throw new LogicException('Cannot remove the authorization mode of an existing wallet grant.');
        }
        Schema::table('crypto_wallet_devices', function (Blueprint $table): void {
            $table->dropColumn('sweep_mode');
        });
    }
};
