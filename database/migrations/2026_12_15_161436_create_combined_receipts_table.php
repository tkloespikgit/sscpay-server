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
        Schema::create('combined_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained()->restrictOnDelete();
            $table->foreignId('combined_order_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('order_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('original_order_id')->nullable()->unique()->constrained('orders')->restrictOnDelete();
            $table->foreignId('linked_order_id')->nullable()->unique()->constrained('orders')->restrictOnDelete();
            $table->foreignId('operator_id')->constrained('users')->restrictOnDelete();
            $table->string('source', 16);
            $table->string('reference', 128);
            $table->char('reference_hash', 64);
            $table->unique(['merchant_id', 'reference_hash']);
            $table->string('currency', 3);
            $table->decimal('amount', 15, 2);
            $table->decimal('converted_amount', 15, 2);
            $table->string('reason', 500);
            $table->string('proof_path')->nullable();
            $table->timestamp('reconciled_at')->nullable();
            $table->timestamp('duplicate_paid_at')->nullable();
            $table->timestamps();
            $table->index(['merchant_id', 'source', 'reconciled_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('combined_receipts')->exists()) {
            throw new RuntimeException('已有尾款确认记录，请使用前向迁移保留审计记录。');
        }

        Schema::dropIfExists('combined_receipts');
    }
};
