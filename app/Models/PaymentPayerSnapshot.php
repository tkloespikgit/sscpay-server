<?php

namespace App\Models;

use App\Models\Concerns\BelongsToMerchant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentPayerSnapshot extends Model
{
    use BelongsToMerchant;

    public $timestamps = false;

    protected $guarded = ['id'];

    protected $hidden = [
        'payer_account_id', 'provider_customer_id', 'card_fingerprint', 'payer_email', 'checkout_email',
        'billing_email', 'payer_name', 'payer_phone', 'payer_phone_type', 'billing_name', 'billing_phone',
        'payer_address', 'billing_address', 'shipping_address',
    ];

    protected function casts(): array
    {
        return [
            'payer_account_id' => 'encrypted', 'provider_customer_id' => 'encrypted', 'card_fingerprint' => 'encrypted',
            'payer_email' => 'encrypted', 'checkout_email' => 'encrypted', 'billing_email' => 'encrypted',
            'payer_name' => 'encrypted', 'payer_phone' => 'encrypted', 'billing_name' => 'encrypted',
            'payer_phone_type' => 'encrypted',
            'billing_phone' => 'encrypted', 'payer_address' => 'encrypted:array', 'billing_address' => 'encrypted:array',
            'shipping_address' => 'encrypted:array', 'livemode' => 'boolean', 'field_sources' => 'array',
        ];
    }

    public function receipt(): BelongsTo
    {
        return $this->belongsTo(GatewayWebhookReceipt::class, 'receipt_id');
    }
}
