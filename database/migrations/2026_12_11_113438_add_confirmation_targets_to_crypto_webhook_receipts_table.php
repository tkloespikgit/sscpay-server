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
        Schema::table('crypto_webhook_receipts', function (Blueprint $table): void {
            $table->unsignedBigInteger('confirmation_block_height')->nullable();
            $table->unsignedBigInteger('confirmation_target_height')->nullable();
            $table->unsignedBigInteger('observed_confirmations')->nullable();
            $table->unsignedTinyInteger('confirmation_failures')->default(0);
            $table->index(['status', 'confirmation_target_height'], 'crypto_receipt_confirmation_height_index');
        });

        DB::table('crypto_webhook_receipts')->where('status', 'confirming')->whereNull('last_error_code')
            ->where('next_attempt_at', '>', now())->update(['next_attempt_at' => now()]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('crypto_webhook_receipts', function (Blueprint $table): void {
            $table->dropIndex('crypto_receipt_confirmation_height_index');
            $table->dropColumn(['confirmation_block_height', 'confirmation_target_height', 'observed_confirmations', 'confirmation_failures']);
        });
    }
};
