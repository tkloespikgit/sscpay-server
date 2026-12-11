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
        Schema::table('crypto_address_monitors', function (Blueprint $table): void {
            $table->boolean('first_create_pending')->default(false);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('crypto_address_monitors', function (Blueprint $table): void {
            $table->dropColumn('first_create_pending');
        });
    }
};
