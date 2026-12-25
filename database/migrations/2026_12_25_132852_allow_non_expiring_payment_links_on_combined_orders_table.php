<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('combined_orders', function (Blueprint $table): void {
            $table->timestamp('expires_at')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::table('combined_orders')->whereNull('expires_at')->exists()) {
            throw new LogicException('Cannot remove support for existing non-expiring combined payment links.');
        }

        Schema::table('combined_orders', function (Blueprint $table): void {
            $table->timestamp('expires_at')->nullable(false)->change();
        });
    }
};
