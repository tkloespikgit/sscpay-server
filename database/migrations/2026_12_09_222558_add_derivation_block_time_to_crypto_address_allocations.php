<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('crypto_address_allocations', function (Blueprint $table): void {
            $table->unsignedBigInteger('derivation_block_time_ms')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('crypto_address_allocations', function (Blueprint $table): void {
            $table->dropColumn('derivation_block_time_ms');
        });
    }
};
