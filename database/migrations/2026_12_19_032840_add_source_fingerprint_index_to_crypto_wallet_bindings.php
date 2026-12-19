<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('crypto_wallet_bindings', function (Blueprint $table): void {
            $table->index('source_fingerprint', 'wallet_binding_fingerprint_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('crypto_wallet_bindings', function (Blueprint $table): void {
            $table->dropIndex('wallet_binding_fingerprint_index');
        });
    }
};
