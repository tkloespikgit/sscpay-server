<?php

namespace App\Services;

use App\Exceptions\BalanceOperationException;
use App\Models\CryptoPaymentRequest;
use App\Models\CryptoPaymentResolution;
use App\Models\Order;
use App\Support\CryptoPublicKey;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use JsonException;

final class CryptoWalletAddressService
{
    public function __construct(private readonly CryptoPaymentEvidenceService $evidence) {}

    /** @param array<string,mixed> $scope */
    public function addresses(array $scope): Builder
    {
        $binding = $scope['binding'];

        $addresses = DB::table('crypto_addresses as a')->where('a.payment_method_id', $binding['method_id']);
        if (isset($scope['assignments'])) {
            $addresses->whereIntegerInRaw('a.merchant_id', array_keys($scope['assignments']));
        } else {
            $addresses->where('a.merchant_id', $binding['merchant_id']);
        }

        return $addresses
            ->leftJoin('crypto_payment_requests as r', 'r.crypto_address_id', '=', 'a.id')
            ->leftJoin('crypto_address_allocations as x', 'x.id', '=', 'a.crypto_address_allocation_id')
            ->leftJoin('crypto_public_accounts as p', 'p.id', '=', 'x.crypto_public_account_id')
            ->leftJoin('orders as o', 'o.id', '=', 'a.order_id')
            ->select([
                'a.id', 'a.merchant_id', 'a.address', 'a.derivation_index', 'a.network', 'a.source_fingerprint', 'a.order_id', 'a.scan_from_block',
                'r.id as request_id', 'r.status', 'r.credited_at', 'r.review_reason', 'r.quote_snapshot', 'r.decimals',
                'r.due_units', 'r.created_at as quoted_at', 'r.expires_at',
                'r.order_id as request_order', 'r.network as request_network', 'r.asset as request_asset',
                'r.merchant_id as request_merchant', 'r.payment_method_id as request_method',
                'x.order_id as allocation_order', 'x.status as allocation_status', 'x.recovery_checked_at',
                'x.network as allocation_network', 'x.asset as allocation_asset', 'x.address as allocation_address',
                'x.derivation_index as allocation_index', 'x.public_config_snapshot',
                'x.merchant_id as allocation_merchant', 'x.payment_method_id as allocation_method',
                'p.fingerprint', 'p.extended_public_key', 'p.family', 'p.derivation_profile',
                'o.merchant_id as order_merchant', 'o.payment_method_id as order_method', 'o.payment_type', 'o.paid_at', 'o.status as order_status',
            ]);
    }

    /**
     * @param  array<string,mixed>  $scope
     * @param  Collection<int,object>  $rows
     * @return array<int,array<string,mixed>>
     */
    public function items(array $scope, Collection $rows): array
    {
        $binding = $scope['binding'];
        $merchant = $binding['merchant_id'];
        $requests = $rows->pluck('request_id');
        $orders = $rows->pluck('order_id');
        $events = DB::table('crypto_chain_events')->where('merchant_id', $merchant)
            ->whereIn('crypto_payment_request_id', $requests)->orderBy('id')->get()->groupBy('crypto_payment_request_id');
        $unresolved = DB::table('crypto_webhook_receipts as w')
            ->join('crypto_payment_requests as q', 'q.id', '=', 'w.crypto_payment_request_id')
            ->where('w.merchant_id', $merchant)->where('q.merchant_id', $merchant)->whereIn('q.order_id', $orders)
            ->whereNotIn('w.status', ['verified', 'ignored'])
            ->get(['q.order_id', 'q.id as request_id', 'w.status', 'w.last_error_code', 'w.transaction_hash'])->groupBy('order_id');
        $uncreditedEvents = DB::table('crypto_chain_events as e')
            ->join('crypto_payment_requests as q', 'q.id', '=', 'e.crypto_payment_request_id')
            ->where('e.merchant_id', $merchant)->where('q.merchant_id', $merchant)->whereIn('q.order_id', $orders)
            ->whereNull('q.credited_at')->whereNull('e.orphaned_at')->distinct()->get(['q.order_id', 'q.id'])->groupBy('order_id');
        $flagged = DB::table('crypto_payment_requests')->where('merchant_id', $merchant)->whereIn('order_id', $orders)
            ->where(fn (Builder $q) => $q->whereNotNull('review_reason')->orWhere('status', 'review')->orWhereNotNull('credited_at'))
            ->get(['id', 'order_id', 'review_reason', 'status'])->groupBy('order_id');
        $credits = DB::table('crypto_ledger_entries')->where('merchant_id', $merchant)->whereIn('order_id', $orders)
            ->where('network', $binding['network'])->where('asset', $binding['asset'])->where('type', 'order_paid')
            ->whereIn('crypto_asset_balance_id', DB::table('crypto_asset_balances')->where('merchant_id', $merchant)
                ->where('network', $binding['network'])->where('asset', $binding['asset'])->select('id'))
            ->get(['crypto_payment_request_id', 'crypto_asset_balance_id', 'order_id', 'gross_units'])->keyBy('order_id');
        $latest = DB::table('crypto_payment_resolutions')->where('merchant_id', $merchant)->whereIn('order_id', $orders)
            ->whereIn('action', ['accept', 'adjust'])->selectRaw('MAX(id)')->groupBy('order_id');
        $resolutions = CryptoPaymentResolution::query()->forMerchant((int) $merchant)->whereIn('id', $latest)
            ->with(['order' => fn ($query) => $query->forMerchant((int) $merchant)->withTrashed()->select(['id', 'merchant_id', 'payment_type', 'paid_at'])])
            ->get()->keyBy('order_id');
        $approved = $resolutions->map(fn (CryptoPaymentResolution $resolution): array => $this->approvedEvidence(
            $resolution, $credits->get($resolution->order_id), $binding,
        ));

        $items = [];
        foreach ($rows as $row) {
            $this->assertSource($scope, $row);
            $flags = $flagged->get($row->order_id, collect());
            $review = $row->order_status === Order::STATUS_CRYPTO_REVIEW
                || $flags->contains(fn (object $flag): bool => $flag->review_reason !== null || $flag->status === 'review');
            $confirmed = false;
            $resolution = $resolutions->get($row->order_id);
            $quote = $approved->get($row->order_id)[$row->request_id] ?? null;
            if ($resolution && (! ($quote['additional'] ?? false) || $quote['address_id'] !== $row->id)) {
                $root = $resolution->crypto_payment_request_id === $row->request_id;
                $review = $review || ($quote['address_id'] ?? null) !== $row->id
                    || $row->status !== ($root ? 'credited' : 'resolved') || $root !== ($row->credited_at !== null);
                $evidence = $review ? [] : $quote['evidence'];
                $credited = $evidence !== [];
            } else {
                $income = $credits->get($row->order_id);
                $credited = $row->paid_at !== null && $row->credited_at !== null && $income?->crypto_payment_request_id === $row->request_id;
                $evidence = [];
                $late = [];
                $gross = '0';
                $invalid = false;
                $transfers = $events->get($row->request_id, collect());
                foreach ($transfers as $event) {
                    if ($event->network !== $binding['network'] || $event->asset !== $binding['asset']
                        || $event->confirmed_at === null || $event->verified_at === null || $event->orphaned_at !== null
                        || ! $event->block_time || $event->block_time < $row->quoted_at || $event->block_height < $row->scan_from_block
                        || ! $this->supportedTransfer($event->transaction_hash, $event->event_position, $event->amount_units)) {
                        $invalid = true;

                        continue;
                    }
                    if ($event->block_time > $row->expires_at) {
                        $late[$event->transaction_hash] = true;
                    }
                    $gross = bcadd($gross, $event->amount_units, 0);
                    $evidence[] = ['tx_hash' => $event->transaction_hash, 'position' => $event->event_position, 'units' => $event->amount_units];
                }
                if (! $invalid && $evidence !== []
                    && ! $flags->contains(fn (object $flag): bool => $flag->id !== $row->request_id)
                    && $this->isPaymentDiscrepancy($row, $late, $unresolved->get($row->order_id, collect()))) {
                    $confirmed = $credited
                        ? ! in_array($row->order_status, Order::NEVER_PAID_STATUSES, true)
                            && ! $uncreditedEvents->has($row->order_id)
                            && $this->hasAdditionalPayment($row, $income, $resolution, $transfers)
                        : ! $resolution && ! $income && $row->paid_at === null && $row->credited_at === null
                            && in_array($row->order_status, [Order::STATUS_CRYPTO_REVIEW, 'expired'], true)
                            && $uncreditedEvents->get($row->order_id)?->pluck('id')->all() === [$row->request_id];
                }
                $review = ! $confirmed && ($review || $invalid || $unresolved->has($row->order_id) || $uncreditedEvents->has($row->order_id) || ($row->credited_at !== null && ! $credited)
                    || ($credited && (! $evidence || $gross !== $income->gross_units || $row->status !== 'credited'))
                    || (! $credited && $evidence !== []));
            }
            $waiting = $review && $this->awaitingReceipts($row, $flags, $unresolved->get($row->order_id, collect()),
                $events->get($row->request_id, collect()));
            $items[$row->id] = [
                'ref' => $this->reference($binding['ref'], ($scope['channel'] ?? false) ? 'address:'.$scope['assignment_id'] : 'address', $row->id),
                'request_ref' => $this->reference($binding['ref'], 'request', $row->request_id),
                'index' => $row->derivation_index, 'address' => $row->address,
                'status' => $waiting ? 'sweep_pending' : ($confirmed ? 'confirmed' : $row->status),
                'credited' => $credited, 'review' => $review,
                'evidence' => $credited || $confirmed ? $evidence : [],
            ];
            if ($scope['channel'] ?? false) {
                $items[$row->id] += ['merchant_id' => (string) $merchant, 'assignment_id' => (string) $scope['assignment_id']];
            }
        }

        return $items;
    }

    /**
     * Keep the review gate closed while the node is still confirming a payment.
     * This only tells the wallet when it can retry synchronization without a new grant.
     *
     * @param  Collection<int,object>  $flags
     * @param  Collection<int,object>  $receipts
     * @param  Collection<int,object>  $events
     */
    private function awaitingReceipts(object $row, Collection $flags, Collection $receipts, Collection $events): bool
    {
        if ($receipts->isEmpty() || $flags->contains(fn (object $flag): bool => $flag->id !== $row->request_id)
            || ($row->review_reason !== null && ! in_array($row->review_reason, $row->credited_at === null
                ? CryptoPaymentRequest::PAYMENT_DISCREPANCIES : CryptoPaymentRequest::POSSIBLE_ADDITIONAL_PAYMENTS, true))) {
            return false;
        }

        $late = [];
        foreach ($events as $event) {
            if ($event->orphaned_at || ! $event->verified_at || ! $event->block_time
                || $event->block_time < $row->quoted_at || $event->block_height < $row->scan_from_block) {
                return false;
            }
            if ($event->confirmed_at && $event->block_time > $row->expires_at) {
                $late[$event->transaction_hash] = true;
            }
        }
        $waiting = false;
        foreach ($receipts as $receipt) {
            if ($receipt->request_id !== $row->request_id) {
                return false;
            }
            if (in_array($receipt->status, ['pending', 'confirming'], true)
                && in_array($receipt->last_error_code, [null, 'solid_receipt_unavailable'], true)) {
                $waiting = true;
            } elseif ($receipt->status !== 'review' || $receipt->last_error_code !== 'manual_review_required'
                || ! isset($late[$receipt->transaction_hash])) {
                return false;
            }
        }

        return $waiting;
    }

    /**
     * A late verified receipt can still require merchant review. Only its own
     * confirmed transaction may clear that flag for the wallet projection.
     *
     * @param  array<string,true>  $late
     * @param  Collection<int,object>  $receipts
     */
    private function isPaymentDiscrepancy(object $row, array $late, Collection $receipts): bool
    {
        $allowed = match ($row->status) {
            'expired' => $row->credited_at === null && $row->order_status === 'expired' && $row->review_reason === null,
            'review' => in_array($row->review_reason, $row->credited_at === null
                ? CryptoPaymentRequest::PAYMENT_DISCREPANCIES : CryptoPaymentRequest::POSSIBLE_ADDITIONAL_PAYMENTS, true)
                && ($row->review_reason !== 'late_or_mismatched_transfer' || $late !== []),
            default => false,
        };

        return $allowed && $receipts->every(fn (object $receipt): bool => $receipt->request_id === $row->request_id
            && $receipt->status === 'review' && $receipt->last_error_code === 'manual_review_required'
            && isset($late[$receipt->transaction_hash]));
    }

    /**
     * Evidence is ordered by event id. The original credit must still be covered
     * in full before counting another transaction as a separate deposit.
     *
     * @param  Collection<int, object>  $transfers
     */
    private function hasAdditionalPayment(object $row, object $income, ?CryptoPaymentResolution $resolution, Collection $transfers): bool
    {
        if (! $resolution && ($income->gross_units !== $row->due_units || $row->review_reason === 'resolved_evidence_changed')) {
            return false;
        }
        $remaining = $resolution?->gross_after_units ?? $income->gross_units;
        $original = [];
        $additional = false;
        foreach ($transfers as $event) {
            if ($remaining !== '0') {
                if (! $resolution && ($event->block_time > $row->expires_at || $event->confirmed_at > $row->credited_at)) {
                    return false;
                }
                $remaining = bcsub($remaining, $event->amount_units, 0);
                $original[$event->transaction_hash] = true;
            } elseif (isset($original[$event->transaction_hash]) || $event->confirmed_at < $row->credited_at) {
                return false;
            } else {
                $additional = true;
            }
        }

        return $original !== [] && $additional;
    }

    /**
     * The original income voucher never changes on adjustment. Check the latest
     * whole-order approval even when this page contains just one of its addresses.
     *
     * @param  array<string,mixed>  $binding
     * @return array<int,array{address_id:int,evidence:list<array{tx_hash:string,position:string,units:string}>,additional?:bool}>
     */
    private function approvedEvidence(CryptoPaymentResolution $resolution, ?object $income, array $binding): array
    {
        if (! $income || $resolution->order?->paid_at === null || $resolution->network !== $binding['network']
            || $resolution->asset !== $binding['asset'] || $resolution->crypto_payment_request_id !== $income->crypto_payment_request_id
            || $resolution->crypto_asset_balance_id !== $income->crypto_asset_balance_id || ! is_array($resolution->evidence_snapshot)) {
            return [];
        }
        try {
            $current = $this->evidence->capture($resolution->order);
            $root = $current['request'];
            if ($root->id !== $resolution->crypto_payment_request_id || $root->credited_at === null
                || $current['gross'] !== $current['confirmed_gross'] || ! in_array($current['issue'], [null, 'history'], true)) {
                return [];
            }
            if ($root->status === 'review' && in_array($root->review_reason, ['resolved_evidence_changed', 'late_or_mismatched_transfer'], true)
                && $this->evidence->hasResolutionPrefix($resolution, $current)) {
                return [$root->id => ['address_id' => $root->crypto_address_id, 'evidence' => [], 'additional' => true]];
            }
            if ($root->status !== 'credited' || $current['gross'] !== $resolution->gross_after_units
                || $this->evidence->compareResolution($resolution, $current) !== 'unchanged') {
                return [];
            }
        } catch (BalanceOperationException|InvalidArgumentException|JsonException) {
            return [];
        }
        $approved = array_column($resolution->evidence_snapshot, null, 'request_id');
        if (count($approved) !== count($current['snapshot']) || count($approved) !== count($resolution->evidence_snapshot)) {
            return [];
        }
        $quotes = [];
        foreach ($current['snapshot'] as $item) {
            $previous = $approved[$item['request_id']] ?? null;
            if (($previous['address_id'] ?? null) !== $item['address_id'] || ($previous['events'] ?? null) !== $item['events']
                || ($previous['network'] ?? null) !== $item['network'] || ($previous['asset'] ?? null) !== $item['asset']
                || $item['network'] !== $resolution->network || $item['asset'] !== $resolution->asset) {
                return [];
            }
            $evidence = [];
            foreach ($item['events'] as [, $hash, $position, $network, $asset, $units, , , , $verified, $confirmed, $orphaned]) {
                if ($orphaned) {
                    continue;
                }
                if (! $verified || ! $confirmed || $network !== $resolution->network || $asset !== $resolution->asset
                    || ! $this->supportedTransfer($hash, $position, $units)) {
                    return [];
                }
                $evidence[] = ['tx_hash' => $hash, 'position' => $position, 'units' => $units];
            }
            $quotes[$item['request_id']] = ['address_id' => $item['address_id'], 'evidence' => $evidence];
        }

        return $quotes;
    }

    private function supportedTransfer(string $hash, string $position, string $units): bool
    {
        return preg_match('/^[0-9a-f]{64}$/D', $hash)
            && preg_match('/^(native|vout|log):(0|[1-9][0-9]{0,19})$/D', $position)
            && preg_match('/^[1-9][0-9]{0,77}$/D', $units);
    }

    private function reference(string $binding, string $type, int $id): string
    {
        return hash_hmac('sha256', "$binding:$type:$id", config('app.key'));
    }

    /** @param array<string,mixed> $scope */
    public function assertSource(array $scope, object $row): void
    {
        $binding = $scope['binding'];
        $config = $scope['config'];
        $allocation = json_decode($row->public_config_snapshot ?? 'null', true);
        $quote = json_decode($row->quote_snapshot ?? 'null', true)['payment_config_snapshot'] ?? null;
        if ($row->allocation_status !== 'derived' || $row->recovery_checked_at === null || $row->payment_type !== 'crypto'
            || $row->request_order !== $row->order_id || $row->allocation_order !== $row->order_id
            || $row->order_merchant !== (int) $binding['merchant_id'] || $row->request_merchant !== $row->order_merchant
            || $row->allocation_merchant !== $row->order_merchant || $row->request_method !== (int) $binding['method_id']
            || $row->allocation_method !== $row->request_method || $row->network !== $binding['network']
            || $row->request_network !== $row->network || $row->allocation_network !== $row->network
            || $row->request_asset !== $binding['asset'] || $row->allocation_asset !== $binding['asset']
            || $row->source_fingerprint !== $binding['source_fingerprint'] || $row->fingerprint !== $row->source_fingerprint
            || $row->family !== explode('-', $row->network)[0] || $row->derivation_profile !== $config['derivation_profile']
            || ($row->extended_public_key !== $config['extended_public_key']
                && CryptoPublicKey::fingerprint($row->family, $row->extended_public_key) !== $row->fingerprint)
            || $row->allocation_address !== $row->address || $row->derivation_index !== $row->allocation_index
            || $row->derivation_index < 2 || $row->derivation_index > 2147483647
            || collect($allocation)->sortKeys()->all() !== $config || collect($quote)->sortKeys()->all() !== $config) {
            throw ValidationException::withMessages(['merchant_id' => __('wallet_access.unverified')]);
        }
    }
}
