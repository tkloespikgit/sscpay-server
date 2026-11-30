<?php

namespace App\Services;

use App\Models\GatewayWebhookReceipt;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\PaymentPayerSnapshot;
use App\Models\Scopes\MerchantScope;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\Paginator;

final class OrderPayerDetails
{
    private const SOURCE_COLUMNS = [
        'id', 'delivery_id', 'source_type', 'lookup_component', 'provider', 'provider_event_id',
        'event_type', 'observed_at', 'received_at',
    ];

    private const PAYER_FIELDS = [
        'payer_account_id', 'provider_customer_id', 'payer_email', 'checkout_email',
        'billing_email', 'payer_address', 'billing_address',
    ];

    public function canView(Order $order): bool
    {
        return $this->visibleOrderAndMethod($order) !== null;
    }

    /** @return array{snapshots: Paginator<int, PaymentPayerSnapshot>, webhooks: Paginator<int, GatewayWebhookReceipt>} */
    public function details(Order $order): array
    {
        [$order, $methodId] = $this->visibleOrderAndMethod($order) ?? throw new AuthorizationException;
        $receipts = $this->boundReceipts($order)->where('payment_method_id', $methodId);
        $snapshotSources = (clone $receipts)->where('extraction_status', 'extracted')->where('payment_confirmed', true);

        $snapshots = PaymentPayerSnapshot::forMerchant($order->merchant_id)
            ->where('order_id', $order->id)->where('payment_method_id', $methodId)
            ->whereRaw('HEX(gateway_reference) = HEX(?)', [$order->gatewayOrderReference()])
            ->whereRaw('HEX(provider_transaction_id) = HEX(?)', [$order->transaction_id])
            ->whereIn('receipt_id', $snapshotSources->select('id'))
            ->where(fn (Builder $query) => $query->whereNotNull(self::PAYER_FIELDS, 'or'))
            ->with(['receipt' => fn ($source) => $source->select(self::SOURCE_COLUMNS)])
            ->orderByDesc('observed_at')->orderByDesc('id')
            ->simplePaginate(10, ['id', 'receipt_id', 'provider', 'observed_at', ...self::PAYER_FIELDS], 'payerSnapshotsPage');

        $webhooks = $receipts->where('source_type', 'webhook')->orderByDesc('observed_at')->orderByDesc('id')
            ->simplePaginate(10, self::SOURCE_COLUMNS, 'payerWebhooksPage');

        return ['snapshots' => $snapshots, 'webhooks' => $webhooks];
    }

    public function webhook(Order $order, int $receiptId): GatewayWebhookReceipt
    {
        [$order, $methodId] = $this->visibleOrderAndMethod($order) ?? throw new AuthorizationException;

        return $this->boundReceipts($order)->where('payment_method_id', $methodId)->where('source_type', 'webhook')
            ->findOrFail($receiptId, [...self::SOURCE_COLUMNS, 'body_encrypted']);
    }

    /** Resolve current ownership and visibility on every request, including opening a previously rendered receipt link.
     *
     * @return array{Order, int}|null
     */
    private function visibleOrderAndMethod(Order $record): ?array
    {
        $viewer = auth()->user();
        if (! $viewer instanceof User) {
            return null;
        }
        $actor = User::query()->where('status', true)->find($viewer->id);
        if (! $actor || ! $actor->can(Permissions::ORDERS_VIEW)) {
            return null;
        }

        $orders = Order::withoutGlobalScope(MerchantScope::class)->where('payment_type', 'fiat');
        if (! $actor->is_super_admin) {
            if ($actor->isMerchantManager()) {
                $orders->whereIn('merchant_id', $actor->ownedMerchants()->select('id'));
            } else {
                $orders->where('merchant_id', $actor->merchant_id)->whereHas('merchant', fn ($q) => $q->where('status', true));
            }
        }
        $order = $orders->find($record->getKey(), ['id', 'merchant_id', 'payment_method_id', 'order_no', 'gateway_order_no', 'transaction_id']);
        if (! $order) {
            return null;
        }
        $methodId = $order->payment_method_id;
        if ($methodId === null) {
            // Older orders only carried a mutable method code. Use the channel identity already bound at ingestion.
            $ids = $this->boundReceipts($order)->distinct()->limit(2)->pluck('payment_method_id');
            if ($ids->count() !== 1) {
                return null;
            }
            $methodId = $ids->first();
        }

        $methods = PaymentMethod::withoutGlobalScope(MerchantScope::class)->withTrashed()->where('payment_type', 'fiat');
        if ($actor->is_super_admin) {
            $methods->where(fn ($q) => $q->whereNull('merchant_id')->orWhere('merchant_id', $order->merchant_id));
        } elseif ($actor->isMerchantManager()) {
            $methods->whereNull('merchant_id')->where('owner_id', $actor->id);
        } else {
            $methods->where('merchant_id', $actor->merchant_id);
        }
        $method = $methods->select('id')->withExists([
            'configMap as collects_payer_details' => fn ($map) => $map->whereIn('payment_config_tag', ['paypal_js', 'paypal_rest', 'stripe']),
        ])->find($methodId);
        if (! $method || (! $method->collects_payer_details && ! $this->boundReceipts($order)->where('payment_method_id', $methodId)->exists())) {
            return null;
        }

        return [$order, (int) $methodId];
    }

    /** @return Builder<GatewayWebhookReceipt> */
    private function boundReceipts(Order $order): Builder
    {
        return GatewayWebhookReceipt::withoutGlobalScope(MerchantScope::class)
            ->where('merchant_id', $order->merchant_id)->where('order_id', $order->id)
            // Provider references are case-sensitive, including on databases with a case-insensitive default collation.
            ->whereNotNull('payment_method_id')->whereRaw('HEX(gateway_reference) = HEX(?)', [$order->gatewayOrderReference()])
            ->whereIn('provider', ['paypal', 'stripe'])->whereIn('extraction_status', ['extracted', 'no_fields', 'archived'])
            ->where(fn ($q) => $q->where(fn ($source) => $source->where('source_type', 'webhook')->where('verification_status', 'verified'))
                ->orWhere(fn ($source) => $source->where('source_type', 'api_lookup')->where('verification_status', 'authenticated')))
            ->where(fn ($q) => $q->where('payment_confirmed', false)
                ->when(filled($order->transaction_id), fn ($q) => $q->orWhereRaw('HEX(provider_transaction_id) = HEX(?)', [$order->transaction_id])));
    }
}
