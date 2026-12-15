<?php

namespace App\Models;

use App\Models\Concerns\BelongsToMerchant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CombinedReceipt extends Model
{
    use BelongsToMerchant;

    protected $fillable = [
        'merchant_id', 'combined_order_id', 'order_id', 'original_order_id', 'linked_order_id',
        'operator_id', 'source', 'reference', 'currency', 'amount', 'converted_amount',
        'reason', 'proof_path', 'reconciled_at', 'duplicate_paid_at',
    ];

    protected $hidden = ['reference_hash', 'proof_path'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2', 'converted_amount' => 'decimal:2',
            'reconciled_at' => 'datetime', 'duplicate_paid_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $receipt): void {
            $receipt->reference = trim($receipt->reference);
            $receipt->reference_hash = self::referenceHash($receipt->reference);
        });
    }

    public static function referenceHash(string $reference): string
    {
        return hash('sha256', trim($reference));
    }

    public function operator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'operator_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
