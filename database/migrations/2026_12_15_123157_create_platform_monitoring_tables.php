<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_monitor_readings', function (Blueprint $table): void {
            $table->string('key', 120)->primary();
            $table->string('status', 24);
            $table->unsignedInteger('streak')->default(0);
            $table->json('details');
            $table->timestamp('observed_at')->nullable();
        });

        Schema::create('platform_monitor_alerts', function (Blueprint $table): void {
            $table->id();
            $table->string('key', 120)->index();
            $table->string('severity', 24);
            $table->string('status', 24)->index();
            $table->foreignId('assignee_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('occurrences')->default(1);
            $table->unsignedInteger('version')->default(1);
            $table->json('details');
            $table->json('history');
            $table->timestamp('last_seen_at');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->index(['key', 'resolved_at']);
        });

        Schema::create('platform_monitor_alert_reads', function (Blueprint $table): void {
            $table->foreignId('alert_id')->constrained('platform_monitor_alerts')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->primary(['alert_id', 'user_id']);
        });

        Schema::create('platform_monitor_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('alert_id')->constrained('platform_monitor_alerts')->cascadeOnDelete();
            $table->string('event', 24);
            $table->json('snapshot');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('available_at');
            $table->timestamp('sent_at')->nullable();
            $table->index(['sent_at', 'available_at']);
            $table->unique(['alert_id', 'event']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_monitor_deliveries');
        Schema::dropIfExists('platform_monitor_alert_reads');
        Schema::dropIfExists('platform_monitor_alerts');
        Schema::dropIfExists('platform_monitor_readings');
    }
};
