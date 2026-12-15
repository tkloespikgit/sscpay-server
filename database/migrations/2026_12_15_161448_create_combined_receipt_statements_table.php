<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('combined_receipt_statements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('merchant_id')->constrained()->restrictOnDelete();
            $table->string('reference', 128);
            $table->char('reference_hash', 64)->unique();
            $table->string('currency', 3);
            $table->decimal('amount', 15, 2);
            $table->decimal('net_usd', 15, 2);
            $table->foreignId('combined_receipt_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        if (DB::table('combined_receipt_statements')->exists()) {
            throw new RuntimeException('已有平台收款对账流水，请使用前向迁移保留审计记录。');
        }

        Schema::dropIfExists('combined_receipt_statements');
    }
};
