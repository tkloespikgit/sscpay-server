<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('crypto_address_allocations', function (Blueprint $table): void {
            $table->unsignedBigInteger('derivation_block_height')->nullable();
            $table->char('derivation_block_hash', 64)->nullable();
        });
        Schema::table('crypto_payment_requests', function (Blueprint $table): void {
            $table->unsignedBigInteger('history_from_block')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('crypto_payment_requests', function (Blueprint $table): void {
            $table->dropColumn('history_from_block');
        });
        Schema::table('crypto_address_allocations', function (Blueprint $table): void {
            $table->dropColumn(['derivation_block_height', 'derivation_block_hash']);
        });
    }
};
