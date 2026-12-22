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
            $table->unsignedBigInteger('merchant_id')->nullable()->change();
        });
        Schema::table('crypto_wallet_bindings', function (Blueprint $table): void {
            $table->timestamp('sweep_paused_at')->nullable();
        });
        Schema::table('crypto_wallet_changes', function (Blueprint $table): void {
            // Historical assignment identifiers outlive the pivot row.
            $table->unsignedBigInteger('channel_assignment_id')->nullable();
            $table->index(['binding_id', 'channel_assignment_id', 'address_id', 'id'], 'wallet_changes_channel');
        });
    }

    public function down(): void
    {
        if (DB::table('crypto_wallet_devices')->whereNull('merchant_id')->exists()
            || DB::table('crypto_wallet_bindings')->whereNotNull('sweep_paused_at')->exists()
            || DB::table('crypto_wallet_changes')->whereNotNull('channel_assignment_id')->exists()) {
            throw new LogicException('Cannot roll back channel authorization history or a paused wallet.');
        }
        Schema::table('crypto_wallet_changes', function (Blueprint $table): void {
            $table->dropIndex('wallet_changes_channel');
            $table->dropColumn('channel_assignment_id');
        });
        Schema::table('crypto_wallet_bindings', function (Blueprint $table): void {
            $table->dropColumn('sweep_paused_at');
        });
        Schema::table('crypto_wallet_devices', function (Blueprint $table): void {
            $table->unsignedBigInteger('merchant_id')->nullable(false)->change();
        });
    }
};
