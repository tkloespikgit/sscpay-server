<?php

namespace App\Models;

use App\Models\Concerns\BelongsToMerchant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CombinedReceiptStatement extends Model
{
    use BelongsToMerchant;

    protected $fillable = ['merchant_id', 'reference', 'reference_hash', 'currency', 'amount', 'net_usd'];

    protected function casts(): array
    {
        return [
            'merchant_id' => 'integer', 'combined_receipt_id' => 'integer',
            'amount' => 'decimal:2', 'net_usd' => 'decimal:2',
        ];
    }

    public function combinedReceipt(): BelongsTo
    {
        return $this->belongsTo(CombinedReceipt::class);
    }
}
