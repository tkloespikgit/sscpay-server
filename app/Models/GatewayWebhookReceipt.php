<?php

namespace App\Models;

use App\Models\Scopes\MerchantScope;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[ScopedBy([MerchantScope::class])]
class GatewayWebhookReceipt extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected $hidden = ['body_encrypted', 'headers_encrypted', 'body_sha256', 'delivery_hash'];

    protected function casts(): array
    {
        return [
            'body_encrypted' => 'encrypted', 'headers_encrypted' => 'encrypted:array',
            'livemode' => 'boolean', 'payment_confirmed' => 'boolean',
        ];
    }

    public function snapshot(): HasOne
    {
        return $this->hasOne(PaymentPayerSnapshot::class, 'receipt_id');
    }
}
