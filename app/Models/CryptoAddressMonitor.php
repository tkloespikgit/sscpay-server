<?php

namespace App\Models;

use App\Models\Concerns\BelongsToMerchant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** One immutable subscription generation. Renewal creates a new row. */
class CryptoAddressMonitor extends Model
{
    use BelongsToMerchant;
    use HasFactory;

    protected $fillable = [
        'merchant_id', 'crypto_payment_request_id', 'crypto_address_id', 'generation', 'callback_uuid', 'callback_url',
        'network', 'environment', 'credential_fingerprint', 'subscription_id', 'status', 'ttl_seconds', 'attempts',
        'first_create_pending', 'last_error_code', 'next_attempt_at', 'activated_at', 'expires_at', 'cancelled_at',
        'backfill_to_block', 'backfill_to_hash', 'backfill_completed_at', 'cold_scan_to_block', 'cold_scan_to_hash', 'cold_scan_checked_at',
    ];

    protected $hidden = ['credential_fingerprint'];

    protected function casts(): array
    {
        return [
            'generation' => 'integer', 'ttl_seconds' => 'integer', 'attempts' => 'integer', 'first_create_pending' => 'boolean',
            'next_attempt_at' => 'immutable_datetime', 'activated_at' => 'immutable_datetime', 'expires_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime', 'backfill_to_block' => 'integer', 'backfill_completed_at' => 'immutable_datetime',
            'cold_scan_to_block' => 'integer', 'cold_scan_checked_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $monitor): void {
            if ($monitor->isDirty(['merchant_id', 'crypto_payment_request_id', 'crypto_address_id', 'generation', 'callback_uuid', 'callback_url', 'network', 'environment', 'credential_fingerprint', 'ttl_seconds'])
                || ($monitor->isDirty('first_create_pending') && $monitor->first_create_pending)
                || ($monitor->getOriginal('subscription_id') !== null && $monitor->isDirty('subscription_id'))
                || ($monitor->getOriginal('activated_at') !== null && $monitor->isDirty(['activated_at', 'expires_at']))) {
                throw new LogicException('Subscription identity and lifetime snapshots cannot be rewritten.');
            }
        });
        static::deleting(fn () => throw new LogicException('Subscription history cannot be deleted.'));
    }

    public function paymentRequest(): BelongsTo
    {
        return $this->belongsTo(CryptoPaymentRequest::class, 'crypto_payment_request_id');
    }

    /** Initial activation belongs to the checkout worker, which counts each failed preparation. */
    public function scopeForIndependentMaintenance(Builder $query): Builder
    {
        return $query->whereNotExists(CryptoCheckout::query()->withoutGlobalScopes()
            ->select('crypto_checkouts.id')
            ->join('crypto_payment_requests as requests', 'requests.id', '=', 'crypto_checkouts.current_request_id')
            ->whereColumn('crypto_checkouts.merchant_id', 'crypto_address_monitors.merchant_id')
            ->whereColumn('requests.merchant_id', 'crypto_checkouts.merchant_id')
            ->whereColumn('requests.order_id', 'crypto_checkouts.order_id')
            ->whereColumn('requests.id', 'crypto_address_monitors.crypto_payment_request_id')
            ->whereColumn('requests.current_monitor_id', 'crypto_address_monitors.id')
            ->whereIn('crypto_address_monitors.status', ['preparing', 'creating', 'error'])
            ->where('crypto_checkouts.status', 'checking')
            ->where('requests.status', 'preparing')->where('requests.expires_at', '>', now()));
    }

    public function address(): BelongsTo
    {
        return $this->belongsTo(CryptoAddress::class, 'crypto_address_id');
    }
}
