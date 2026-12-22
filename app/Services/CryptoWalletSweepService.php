<?php

namespace App\Services;

use App\Support\CryptoAssetRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Device reports are informational. They never enter payment verification or settlement. */
final readonly class CryptoWalletSweepService
{
    public function __construct(
        private CryptoWalletAddressService $addresses,
        private CryptoWalletChannelService $channels,
        private CryptoAssetRegistry $assets,
    ) {}

    /**
     * Runs inside the authenticated device transaction under the binding lock.
     *
     * @param  array<string,mixed>  $scope
     * @param  array{index:int,address:string,tx_hash:string,amount_units:string,confirmed_at:string}  $report
     * @return int Merchant ID for the device access audit.
     */
    public function record(array $scope, object $device, array $report): int
    {
        $binding = $scope['binding'];
        try {
            $addressKey = $this->assets->addressKey($binding['network'], $report['address']);
        } catch (InvalidArgumentException) {
            abort(400);
        }
        if ($binding['merchant_id'] === 'channel') {
            $merchantId = DB::table('crypto_addresses')->where('payment_method_id', $device->payment_method_id)
                ->where('address_key', $addressKey)->where('source_fingerprint', $binding['source_fingerprint'])
                ->where('derivation_index', $report['index'])->value('merchant_id');
            abort_unless($merchantId, 404);
            $assignment = $this->channels->assignments($scope, $device->actor_id, $merchantId)[$merchantId] ?? null;
            abort_unless($assignment, 404);
            $scope = $this->channels->projection($scope, $merchantId, $assignment);
        }
        $row = $this->addresses->addresses($scope)->where('a.address_key', $addressKey)
            ->where('a.derivation_index', $report['index'])->addSelect('a.created_at as address_created_at')->first();
        abort_unless($row && $this->assets->addressKey($binding['network'], $row->address) === $addressKey, 404);
        $this->addresses->assertSource($scope, $row);

        $confirmed = CarbonImmutable::createFromFormat('!Y-m-d\TH:i:s.v\Z', $report['confirmed_at'], 'UTC');
        abort_unless($confirmed && $confirmed->format('Y-m-d\TH:i:s.v\Z') === $report['confirmed_at']
            && $confirmed->lte(now()->addSeconds(120))
            && $confirmed->gte(CarbonImmutable::parse($row->address_created_at)->subSeconds(120)), 400);
        $time = $confirmed->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s.v');

        // One UTXO transaction may sweep several orders. Retrying a report must not replace its first receipt.
        $key = ['crypto_address_id' => $row->id, 'transaction_hash' => $report['tx_hash']];
        $existing = DB::table('crypto_wallet_sweeps')->where($key)->lockForUpdate()->first();
        if ($existing) {
            abort_unless($existing->merchant_id === $row->merchant_id && $existing->order_id === $row->order_id
                && $existing->amount_units === $report['amount_units'] && $existing->confirmed_at === $time, 409);

            return $row->merchant_id;
        }

        DB::table('crypto_wallet_sweeps')->insert($key + [
            'merchant_id' => $row->merchant_id, 'order_id' => $row->order_id, 'device_id' => $device->id,
            'amount_units' => $report['amount_units'], 'confirmed_at' => $time, 'created_at' => now(),
        ]);

        return $row->merchant_id;
    }
}
