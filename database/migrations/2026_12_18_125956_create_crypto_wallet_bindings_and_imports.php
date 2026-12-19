<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crypto_wallet_bindings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('payment_method_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('config_map_id')->constrained('payment_method_config_maps')->restrictOnDelete();
            $table->string('ownership_scope', 32);
            $table->string('template_tag', 48);
            $table->string('environment', 12);
            $table->char('source_fingerprint', 64);
            $table->string('path', 64);
            $table->string('script', 24);
            $table->char('config_hash', 64);
            $table->unsignedInteger('binding_version');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->unique(['ownership_scope', 'template_tag', 'environment', 'source_fingerprint'], 'wallet_binding_source_unique');
        });

        Schema::create('crypto_wallet_imports', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('actor_id')->index();
            $table->string('ownership_scope', 32)->nullable();
            $table->string('package_version', 12)->nullable();
            $table->string('environment', 12)->nullable();
            $table->string('result', 24);
            $table->json('entries');
            $table->timestamp('created_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crypto_wallet_imports');
        Schema::dropIfExists('crypto_wallet_bindings');
    }
};
