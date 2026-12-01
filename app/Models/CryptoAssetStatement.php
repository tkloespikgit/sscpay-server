<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Read-only union of crypto income vouchers and withdrawal requests. Not a stored table. */
class CryptoAssetStatement extends Model
{
    protected $table = 'crypto_asset_statements';

    protected $primaryKey = 'statement_key';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    public static function lines(): Builder
    {
        $income = DB::table('crypto_ledger_entries')
            ->leftJoin('orders', function ($join): void {
                $join->on('orders.id', '=', 'crypto_ledger_entries.order_id')
                    ->whereColumn('orders.merchant_id', 'crypto_ledger_entries.merchant_id');
            })
            ->selectRaw(self::key('crypto_ledger_entries', 'income').' as statement_key')
            ->selectRaw("'income' as kind")
            ->addSelect([
                'crypto_ledger_entries.merchant_id',
                'crypto_ledger_entries.network',
                'crypto_ledger_entries.asset',
                'crypto_ledger_entries.amount_units',
            ])
            ->selectRaw('crypto_ledger_entries.balance_before_units as balance_before_units')
            ->selectRaw('crypto_ledger_entries.balance_after_units as balance_after_units')
            ->selectRaw('crypto_ledger_entries.order_id as order_id')
            ->selectRaw('orders.order_no as reference')
            ->selectRaw("'credited' as status")
            ->selectRaw('crypto_ledger_entries.created_at as created_at');

        $withdrawals = DB::table('crypto_withdrawals')
            ->selectRaw(self::key('crypto_withdrawals', 'withdrawal').' as statement_key')
            ->selectRaw("'withdrawal' as kind")
            ->selectRaw('crypto_withdrawals.merchant_id as merchant_id')
            ->selectRaw('crypto_withdrawals.network as network')
            ->selectRaw('crypto_withdrawals.asset as asset')
            ->selectRaw('crypto_withdrawals.amount_units as amount_units')
            ->selectRaw(self::withdrawalBalance('balance_before_units'))
            ->selectRaw(self::withdrawalBalance('balance_after_units'))
            ->selectRaw('NULL as order_id')
            ->selectRaw('crypto_withdrawals.destination_address as reference')
            ->selectRaw('crypto_withdrawals.status as status')
            ->selectRaw('crypto_withdrawals.created_at as created_at');

        return $income->unionAll($withdrawals);
    }

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class)->withTrashed();
    }

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }

    private static function withdrawalBalance(string $column): string
    {
        return '(select '.$column.' from crypto_withdrawal_events'
            .' where crypto_withdrawal_id = crypto_withdrawals.id order by id desc limit 1) as '.$column;
    }

    private static function key(string $table, string $prefix): string
    {
        $id = $table.'.id';

        return DB::connection()->getDriverName() === 'sqlite'
            ? "'{$prefix}-' || {$id}"
            : "CONCAT('{$prefix}-', {$id})";
    }
}
