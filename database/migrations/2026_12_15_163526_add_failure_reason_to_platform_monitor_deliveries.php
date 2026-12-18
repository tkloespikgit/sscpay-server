<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_monitor_deliveries', function (Blueprint $table): void {
            $table->string('failure_reason', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('platform_monitor_deliveries', function (Blueprint $table): void {
            $table->dropColumn('failure_reason');
        });
    }
};
