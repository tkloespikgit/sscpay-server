<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('crypto_checkouts', 'preparation_failures')) {
            Schema::table('crypto_checkouts', function (Blueprint $table): void {
                $table->unsignedTinyInteger('preparation_failures')->default(0);
            });
        }

        // 旧版只保留最近一次准备失败的标记，没有逐单失败次数。
        DB::table('crypto_checkouts')
            ->where('error_code', 'preparation_retry')
            ->where('preparation_failures', 0)
            ->update(['preparation_failures' => 1]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('crypto_checkouts', function (Blueprint $table): void {
            $table->dropColumn('preparation_failures');
        });
    }
};
