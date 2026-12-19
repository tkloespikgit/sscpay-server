<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crypto_wallet_devices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('binding_id')->constrained('crypto_wallet_bindings')->restrictOnDelete();
            $table->foreignId('merchant_id')->constrained()->restrictOnDelete();
            $table->foreignId('payment_method_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('assignment_id')->nullable();
            $table->char('binding_hash', 64);
            $table->char('code_hash', 64)->nullable()->unique();
            $table->char('token_hash', 64)->nullable()->unique();
            $table->string('public_key', 44)->nullable();
            $table->timestamp('created_at');
            $table->timestamp('expires_at');
            $table->timestamp('paired_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->index(['payment_method_id', 'merchant_id', 'actor_id'], 'wallet_device_scope');
        });

        Schema::create('crypto_wallet_access_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('actor_id')->index();
            $table->unsignedBigInteger('payment_method_id');
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->unsignedBigInteger('device_id')->nullable()->index();
            $table->char('nonce_hash', 64)->nullable()->unique();
            $table->string('operation', 24);
            $table->unsignedInteger('item_count')->default(0);
            $table->timestamp('created_at')->index();
        });

        Schema::create('crypto_wallet_changes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('binding_id')->constrained('crypto_wallet_bindings')->restrictOnDelete();
            $table->foreignId('merchant_id')->constrained()->restrictOnDelete();
            $table->foreignId('address_id')->constrained('crypto_addresses')->restrictOnDelete();
            $table->char('address_ref', 64)->index();
            $table->char('digest', 64);
            $table->json('payload');
            $table->timestamp('created_at');
            $table->index(['binding_id', 'merchant_id', 'address_id', 'id'], 'wallet_changes_scope');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crypto_wallet_changes');
        Schema::dropIfExists('crypto_wallet_access_logs');
        Schema::dropIfExists('crypto_wallet_devices');
    }
};
