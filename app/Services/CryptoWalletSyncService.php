<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class CryptoWalletSyncService
{
    public function __construct(
        private CryptoWalletAddressService $addresses,
        private CryptoWalletSweepCheckService $sweeps,
        private CryptoWalletChannelService $channels,
    ) {}

    /**
     * All projections run under the original wallet binding lock. No hooks on order creation or settlement.
     *
     * @param  array<string,mixed>  $scope
     * @return list<array<string,mixed>>
     */
    public function export(array $scope): array
    {
        if ($this->addresses->addresses($scope)->count() > 5000) {
            throw ValidationException::withMessages(['merchant_id' => __('wallet_access.large')]);
        }
        $end = $this->refresh($scope);

        return $this->latest($scope, $end)->get()->map($this->item(...))->all();
    }

    /**
     * @param  array<string,mixed>  $scope
     * @return array<string,mixed>
     */
    public function page(array $scope, int $deviceId, ?string $cursor, int $limit): array
    {
        $context = $scope['binding']['ref'].':'.$deviceId;
        if (isset($scope['assignments'])) {
            // Invalidate both deltas and unfinished pages on membership changes.
            // A 409 makes the wallet discard the cursor and fetch a fresh snapshot.
            $context .= ':'.hash('sha256', json_encode($scope['assignments'], JSON_THROW_ON_ERROR));
        }
        $after = $end = 0;
        if ($cursor !== null) {
            abort_unless(preg_match('/^[0-9a-f]{64}$/D', $cursor), 409);
            $after = (int) hexdec(substr($cursor, 0, 16));
            $end = (int) hexdec(substr($cursor, 16, 16));
            abort_unless(hash_equals($this->cursor($context, $after, $end), $cursor), 409);
        }
        if ($end === 0) {
            $end = $this->refresh($scope);
        }
        abort_if($after > $end, 409);
        $rows = $this->latest($scope, $end)->where('id', '>', $after)->limit($limit + 1)->get();
        $more = $rows->count() > $limit;
        $rows = $rows->take($limit);

        return [
            'binding' => $scope['binding'], 'items' => $rows->map($this->item(...))->values()->all(),
            'cursor' => $this->cursor($context, $more ? $rows->last()->id : $end, $more ? $end : 0),
            'has_more' => $more, 'snapshot' => $cursor === null,
        ];
    }

    /** @param array<string,mixed> $scope
     * @return array<string,mixed>
     */
    public function single(array $scope, string $reference, ?string $destinationKey = null, bool $automatic = false): array
    {
        $addressId = $this->changes($scope)->where('address_ref', $reference)->value('address_id');
        abort_unless($addressId, 404);
        $rows = $this->addresses->addresses($scope)->where('a.id', $addressId)
            ->addSelect('r.due_units', 'r.created_at as quoted_at', 'r.expires_at')->get();
        abort_unless($rows->count() === 1, 404);
        $items = $this->addresses->items($scope, $rows);
        $item = $items[$addressId];
        abort_unless(hash_equals($reference, $item['ref']), 404);
        $proofs = $destinationKey === null ? [] : $this->sweeps->proofs($scope, $rows->first(), $item, $destinationKey, $automatic);
        $this->appendChanges($scope, $items);
        $version = $this->changes($scope)->where('address_id', $addressId)->max('id');

        return ['item' => ['version' => $version] + $item] + $proofs;
    }

    /** @return array<string,mixed> */
    private function item(object $row): array
    {
        return ['version' => $row->id] + json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
    }

    private function cursor(string $context, int $after, int $end): string
    {
        $data = sprintf('%016x%016x', $after, $end);

        return $data.substr(hash_hmac('sha256', $context.':'.$data, config('app.key')), 0, 32);
    }

    /** @param array<string,mixed> $scope */
    private function changes(array $scope): Builder
    {
        $query = DB::table('crypto_wallet_changes')->where('binding_id', $scope['id']);
        if (isset($scope['assignments'])) {
            return $query->whereIntegerInRaw('channel_assignment_id', array_values($scope['assignments']))
                ->whereIntegerInRaw('merchant_id', array_keys($scope['assignments']));
        }

        return $query->where('merchant_id', $scope['binding']['merchant_id'])
            ->where('channel_assignment_id', ($scope['channel'] ?? false) ? $scope['assignment_id'] : null);
    }

    /** @param array<string,mixed> $scope */
    private function latest(array $scope, int $end): Builder
    {
        $ids = $this->changes($scope)->where('id', '<=', $end)->selectRaw('MAX(id)')->groupBy('address_id');

        return $this->changes($scope)->whereIn('id', $ids)->orderBy('id');
    }

    /**
     * Reconcile historical rows once per snapshot or delta, including late changes to old addresses.
     * The append-only versions freeze the cutoff for all continuation pages.
     *
     * @param  array<string,mixed>  $scope
     */
    private function refresh(array $scope): int
    {
        $this->addresses->addresses($scope)->chunkById(200, function (Collection $rows) use ($scope): void {
            if (isset($scope['assignments'])) {
                foreach ($rows->groupBy('merchant_id') as $merchantId => $group) {
                    $merchant = $this->channels->projection($scope, $merchantId, $scope['assignments'][$merchantId]);
                    $this->appendChanges($merchant, $this->addresses->items($merchant, $group));
                }
            } else {
                $this->appendChanges($scope, $this->addresses->items($scope, $rows));
            }
        }, 'a.id', 'id');

        return (int) $this->changes($scope)->max('id');
    }

    /**
     * @param  array<string,mixed>  $scope
     * @param  array<int,array<string,mixed>>  $items
     */
    private function appendChanges(array $scope, array $items): void
    {
        $ids = $this->changes($scope)->whereIn('address_id', array_keys($items))
            ->selectRaw('MAX(id)')->groupBy('address_id');
        $existing = $this->changes($scope)->whereIn('id', $ids)->pluck('digest', 'address_id');
        $insert = [];
        foreach ($items as $id => $item) {
            $payload = json_encode($item, JSON_THROW_ON_ERROR);
            $digest = hash('sha256', $payload);
            if ($digest !== $existing->get($id)) {
                $insert[] = [
                    'binding_id' => $scope['id'], 'merchant_id' => $scope['binding']['merchant_id'],
                    'channel_assignment_id' => ($scope['channel'] ?? false) ? $scope['assignment_id'] : null,
                    'address_id' => $id, 'address_ref' => $item['ref'], 'digest' => $digest,
                    'payload' => $payload, 'created_at' => now(),
                ];
            }
        }
        if ($insert) {
            DB::table('crypto_wallet_changes')->insert($insert);
        }
    }
}
