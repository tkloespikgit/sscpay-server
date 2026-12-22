<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crypto_wallet_sweeps', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('merchant_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->foreignId('crypto_address_id')->constrained()->restrictOnDelete();
            $table->foreignId('device_id')->constrained('crypto_wallet_devices')->restrictOnDelete();
            $table->char('transaction_hash', 64);
            $table->string('amount_units', 78);
            $table->dateTime('confirmed_at', 3);
            $table->timestamp('created_at');
            $table->unique(['crypto_address_id', 'transaction_hash'], 'wallet_sweep_address_tx');
            $table->index(['merchant_id', 'order_id', 'confirmed_at'], 'wallet_sweep_order_time');
        });
    }

    public function down(): void
    {
        if (DB::table('crypto_wallet_sweeps')->exists()) {
            throw new RuntimeException('Cannot drop recorded wallet sweeps.');
        }

        Schema::dropIfExists('crypto_wallet_sweeps');
    }
};
