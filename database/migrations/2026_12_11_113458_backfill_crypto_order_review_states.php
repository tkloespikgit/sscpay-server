<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('orders')->where('payment_type', 'crypto')->whereIn('status', ['pending', 'expired'])
            ->whereNull('paid_at')->whereNull('deleted_at')
            ->whereExists(fn (Builder $requests) => $requests->selectRaw('1')->from('crypto_payment_requests')
                ->whereColumn('crypto_payment_requests.order_id', 'orders.id')
                ->whereColumn('crypto_payment_requests.merchant_id', 'orders.merchant_id')
                ->where(fn (Builder $review) => $review->where('status', 'review')->orWhereNotNull('review_reason')))
            ->update(['status' => 'crypto_review']);

        DB::table('crypto_payment_requests')->whereIn('status', ['partial', 'confirming', 'confirmed'])
            ->whereNull('review_reason')->whereNull('credited_at')
            ->whereExists(fn (Builder $orders) => $orders->selectRaw('1')->from('orders')
                ->whereColumn('orders.id', 'crypto_payment_requests.order_id')
                ->whereColumn('orders.merchant_id', 'crypto_payment_requests.merchant_id')
                ->where('payment_type', 'crypto')->where('status', 'pending')->whereNull('paid_at')->whereNull('deleted_at'))
            ->update(['settlement_next_attempt_at' => now()]);
    }

    public function down(): void
    {
        if (DB::table('orders')->where('payment_type', 'crypto')->whereIn('status', ['crypto_verifying', 'crypto_review'])->exists()) {
            throw new RuntimeException('Resolve active crypto verification and review orders before rolling back their states.');
        }
    }
};
