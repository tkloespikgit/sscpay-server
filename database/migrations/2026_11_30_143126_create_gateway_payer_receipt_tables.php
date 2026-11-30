<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gateway_webhook_receipts', function (Blueprint $table): void {
            $table->id();
            $table->uuid('delivery_id')->unique();
            $table->string('source_site');
            $table->string('source_type', 16);
            $table->string('provider', 24);
            $table->string('provider_api_version', 64)->nullable();
            $table->string('provider_account_key', 191)->nullable();
            $table->boolean('livemode')->nullable();
            $table->foreignId('merchant_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('order_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('payment_method_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('gateway_reference', 64)->nullable();
            $table->string('gateway_method', 32)->nullable();
            $table->string('provider_transaction_id', 191)->nullable();
            $table->string('provider_order_id', 191)->nullable();
            $table->string('provider_event_id', 191)->nullable();
            $table->string('event_type', 120)->nullable();
            $table->string('source_object_id', 191)->nullable();
            $table->string('lookup_component', 32)->nullable();
            $table->longText('body_encrypted');
            $table->binary('body_sha256', length: 32, fixed: true);
            $table->char('delivery_hash', 64);
            $table->string('body_format', 16);
            $table->text('headers_encrypted')->nullable();
            $table->string('request_method', 8)->nullable();
            $table->text('request_path')->nullable();
            $table->boolean('payment_confirmed');
            $table->string('verification_status', 24);
            $table->string('extraction_status', 24);
            $table->dateTime('next_attempt_at')->nullable();
            $table->dateTime('occurred_at', 3)->nullable();
            $table->dateTime('observed_at', 3);
            $table->dateTime('received_at', 3);
            $table->index(['provider', 'provider_account_key', 'livemode', 'provider_event_id'], 'gw_receipt_event_idx');
            $table->index(['merchant_id', 'order_id', 'received_at'], 'gw_receipt_order_idx');
            $table->index(['extraction_status', 'next_attempt_at', 'id'], 'gw_receipt_pending_idx');
        });

        Schema::create('payment_payer_snapshots', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('receipt_id')->unique()->constrained('gateway_webhook_receipts')->restrictOnDelete();
            $table->foreignId('merchant_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->foreignId('payment_method_id')->constrained()->restrictOnDelete();
            $table->string('gateway_reference', 64);
            $table->string('provider_transaction_id', 191);
            $table->string('provider', 24);
            $table->string('provider_account_key', 191)->nullable();
            $table->boolean('livemode');
            $table->string('provider_order_id', 191)->nullable();
            $table->string('provider_charge_id', 191)->nullable();
            foreach (['payer_account_id', 'provider_customer_id', 'card_fingerprint', 'payer_email', 'checkout_email',
                'billing_email', 'payer_name', 'payer_phone', 'payer_phone_type', 'billing_name', 'billing_phone', 'payer_address',
                'billing_address', 'shipping_address'] as $field) {
                $table->text($field)->nullable();
            }
            $table->json('field_sources');
            $table->unsignedSmallInteger('parser_version');
            $table->dateTime('paid_at', 3);
            $table->dateTime('observed_at', 3);
            $table->index(['merchant_id', 'order_id', 'gateway_reference'], 'payer_snapshot_order_idx');
            $table->index(['provider', 'provider_account_key', 'livemode', 'provider_transaction_id'], 'payer_snapshot_txn_idx');
        });
    }

    public function down(): void
    {
        if (DB::table('gateway_webhook_receipts')->exists()) {
            throw new RuntimeException('已有渠道原文，请使用前向迁移以保留付款资料。');
        }
        Schema::dropIfExists('payment_payer_snapshots');
        Schema::dropIfExists('gateway_webhook_receipts');
    }
};
