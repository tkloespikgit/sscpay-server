<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $forCheckout = static fn (string $table): Builder => DB::table($table)
            ->select('order_id')
            ->whereColumn("$table.order_id", 'crypto_checkouts.order_id')
            ->whereColumn("$table.merchant_id", 'crypto_checkouts.merchant_id');

        DB::table('crypto_checkouts')
            ->where('status', 'checking')
            ->where('phase', 'backfill')
            ->where('action', 'open')
            ->whereNull('current_request_id')
            ->whereNotExists($forCheckout('crypto_payment_requests'))
            ->whereNotExists($forCheckout('crypto_addresses'))
            ->whereNotExists($forCheckout('crypto_address_allocations')
                ->where(fn (Builder $allocation): Builder => $allocation->where('status', 'derived')->orWhereNotNull('address')))
            ->update(['status' => 'unopened', 'next_attempt_at' => null]);
    }

    /** 保留首次打开的状态，避免回滚时把未访问的订单重新加入付费准备队列。 */
    public function down(): void {}
};
