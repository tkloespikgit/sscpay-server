<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_gateway_status_events', function (Blueprint $table): void {
            $table->json('monitor_snapshot')->nullable();
            $table->boolean('monitor_pending')->default(false);
            $table->index(['monitor_pending', 'id'], 'gateway_event_monitor_pending_idx');
        });

        Schema::create('platform_payment_discrepancies', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('alert_id')->constrained('platform_monitor_alerts')->cascadeOnDelete();
            $table->foreignId('first_event_id')->constrained('order_gateway_status_events')->restrictOnDelete();
            $table->foreignId('last_event_id')->constrained('order_gateway_status_events')->restrictOnDelete();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('payment_method_id');
            $table->string('gateway_reference', 64);
            $table->dateTime('first_seen_at');
            $table->dateTime('resolved_at')->nullable();
            $table->dateTime('recheck_at')->nullable();
            $table->unsignedInteger('rechecks')->default(0);
            $table->index(['order_id', 'gateway_reference', 'resolved_at'], 'payment_discrepancy_current_idx');
            $table->index(['payment_method_id', 'resolved_at'], 'payment_discrepancy_channel_idx');
            $table->index(['resolved_at', 'recheck_at'], 'payment_discrepancy_recheck_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_payment_discrepancies');

        Schema::table('order_gateway_status_events', function (Blueprint $table): void {
            $table->dropIndex('gateway_event_monitor_pending_idx');
            $table->dropColumn(['monitor_snapshot', 'monitor_pending']);
        });
    }
};
