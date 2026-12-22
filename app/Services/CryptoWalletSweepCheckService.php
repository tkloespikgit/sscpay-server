<?php

namespace App\Services;

use App\Models\Order;
use App\Support\CryptoAssetRegistry;
use App\Support\CryptoMainnetRollout;
use App\Support\CryptoNetworkPolicy;
use App\Support\CryptoVerificationPolicy;
use DomainException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/** Only supplies fresh evidence for the local wallet. No target address, keys or transactions are accepted. */
final readonly class CryptoWalletSweepCheckService
{
    private const SHASTA_GENESIS = CryptoNetworkPolicy::TESTNET_GENESIS['tron-shasta'];

    /** Bitcoin Core Testnet3 and Litecoin Core testnet use the same network names as later variants. Pin the actual chains. */
    private const UTXO_NETWORKS = [
        'bitcoin-mainnet' => ['BTC', 'p2wpkh', CryptoNetworkPolicy::GENESIS['bitcoin-mainnet']],
        'bitcoin-testnet' => ['BTC', 'p2wpkh', CryptoNetworkPolicy::TESTNET_GENESIS['bitcoin-testnet']],
        'litecoin-mainnet' => ['LTC', 'p2pkh', CryptoNetworkPolicy::GENESIS['litecoin-mainnet']],
        'litecoin-testnet' => ['LTC', 'p2pkh', CryptoNetworkPolicy::TESTNET_GENESIS['litecoin-testnet']],
    ];

    public function __construct(
        private CryptoAssetRegistry $assets,
        private CryptoWalletPackageService $packages,
        private CryptoAddressDerivationService $derivation,
    ) {}

    /**
     * @param  array<string,mixed>  $scope
     * @param  array<string,mixed>  $item
     * @return array{token_contract?:?string,genesis_hash?:string,minimum_confirmations:int,proofs:list<array{tx_hash:string,position:string,height:int,block_hash:string}>}
     */
    public function proofs(array $scope, object $row, array $item, string $destinationKey, bool $automatic = false): array
    {
        $binding = $scope['binding'];
        $policy = json_decode($row->quote_snapshot, true)['verification_policy'] ?? null;
        $channel = $scope['channel'] ?? false;
        $confirmed = $item['status'] === 'confirmed' && ($item['credited']
            ? $row->credited_at !== null && $row->paid_at !== null && ! in_array($row->order_status, Order::NEVER_PAID_STATUSES, true)
            : in_array($row->order_status, [Order::STATUS_CRYPTO_REVIEW, 'expired'], true));
        $credited = $item['credited'] && in_array($item['status'], ['credited', 'resolved'], true)
            && ! in_array($row->order_status, Order::NEVER_PAID_STATUSES, true);
        $order = ['merchant_id' => $binding['merchant_id'], 'order_id' => $row->order_id];
        if (! $scope['can_sweep_check'] || ! CryptoNetworkPolicy::allowsSweep($binding['network'], $binding['asset'], $automatic, $channel)
            || ! CryptoMainnetRollout::allowsBinding($binding, $automatic, $channel)
            || (! $credited && ! $confirmed) || $item['review'] || ! $item['evidence']
            || $row->order_method !== (int) $binding['method_id']
            || DB::table('crypto_address_checks')->where($order)
                ->where('kind', 'manual')->whereIn('status', ['pending', 'running'])->exists()
            || (! $channel && ! CryptoNetworkPolicy::exclusiveSource($binding))
            || $this->reservedDestination($scope, $destinationKey)) {
            $this->reject();
        }

        $ordinaryAutomatic = $automatic && $credited
            && ! DB::table('crypto_payment_resolutions')->where($order)->whereIn('action', ['accept', 'adjust'])->exists();
        if (($automatic || $confirmed) && ! $this->completeHistory($order, $row, $item, $ordinaryAutomatic)) {
            $this->reject();
        }

        $contract = $this->verifyBranch($scope, $destinationKey);

        return [
            ...($this->isAccountNetwork($binding['network']) ? ['token_contract' => $contract] : []),
            ...(str_starts_with($binding['network'], 'tron-') ? ['genesis_hash' => $this->tronGenesis($binding['network'])] : []),
            'minimum_confirmations' => $this->minimumConfirmations($binding, $policy, $row->decimals),
            'proofs' => $this->blockProofs($binding, $row, $item['evidence'], $ordinaryAutomatic),
        ];
    }

    /**
     * Ordinary credits must still match the full quote. Resolutions and confirmed
     * discrepancies use the actual verified transfers from the wallet projection.
     *
     * @param  array<string,mixed>  $order
     * @param  array<string,mixed>  $item
     */
    private function completeHistory(array $order, object $row, array $item, bool $ordinary): bool
    {
        if (! $row->quoted_at || ! $row->expires_at
            || $row->due_units !== (json_decode($row->quote_snapshot, true)['due_units'] ?? null)) {
            return false;
        }
        if ($ordinary) {
            $gross = '0';
            foreach ($item['evidence'] as $event) {
                $gross = bcadd($gross, $event['units'], 0);
            }
            if ($gross !== $row->due_units || ! $row->credited_at || ! $row->paid_at) {
                return false;
            }
        }

        return ! DB::table('crypto_address_checks')->where($order)->where('status', 'running')->exists()
            && ! DB::table('crypto_payment_requests')->where($order)->where(function (Builder $query) use ($row, $item): void {
                $query->whereNotNull('history_query_state')->orWhereNotNull('history_error_code');
                if ($item['status'] !== 'resolved') {
                    $query->orWhere(fn (Builder $other): Builder => $other->where('id', '!=', $row->request_id)->whereNotNull('credited_at'));
                }
            })->exists();
    }

    private function isAccountNetwork(string $network): bool
    {
        return in_array($network, ['ethereum-mainnet', 'ethereum-sepolia', 'tron-mainnet', 'tron-shasta'], true);
    }

    private function tronGenesis(string $network): ?string
    {
        return match ($network) {
            'tron-mainnet' => CryptoNetworkPolicy::GENESIS['tron-mainnet'],
            'tron-shasta' => self::SHASTA_GENESIS,
            default => null,
        };
    }

    /** @param  array<string,mixed>  $scope */
    private function verifyBranch(array $scope, string $destinationKey): ?string
    {
        $binding = $scope['binding'];
        $network = $binding['network'];
        $contract = $this->packages->verifySweepEntry([
            'template_tag' => $scope['template_tag'], 'path' => $binding['path'], 'script' => $binding['script'],
            'source_fingerprint' => $binding['source_fingerprint'], 'config' => $scope['config'],
        ], $binding['environment']);
        if (! $this->isAccountNetwork($network)) {
            return null;
        }

        $reserved = str_starts_with($network, 'tron-')
            ? ['T9yD14Nj9j7xAB4dbGeiX9h8unkKHxuWwb', CryptoNetworkPolicy::USDT['tron-mainnet']]
            : ['0x'.str_repeat('0', 40), CryptoNetworkPolicy::USDT['ethereum-mainnet']];
        foreach ([$contract, ...$reserved] as $address) {
            if ($address !== null && $this->assets->addressKey($network, $address) === $destinationKey) {
                $this->reject();
            }
        }

        return $contract;
    }

    /** @param  array<string,mixed>  $binding */
    private function minimumConfirmations(array $binding, mixed $policy, int $decimals): int
    {
        $network = $binding['network'];
        if (! is_array($policy) || (! $this->isAccountNetwork($network) && ! isset(self::UTXO_NETWORKS[$network]))) {
            $this->reject();
        }
        $genesis = $this->tronGenesis($network);
        if (isset(self::UTXO_NETWORKS[$network])) {
            [$asset, $script, $genesis] = self::UTXO_NETWORKS[$network];
            if ($asset !== $binding['asset'] || $script !== $binding['script']
                || $network !== explode('-', $network)[0].'-'.$binding['environment']) {
                $this->reject();
            }
        }
        $current = CryptoVerificationPolicy::snapshot($network);
        if ($decimals !== $this->assets->get($network.':'.$binding['asset'])['decimals']
            || ($policy['version'] ?? null) !== $current['version']) {
            $this->reject();
        }

        $minimum = 0;
        foreach ([$policy, $current] as $source) {
            $value = $source['minimum_confirmations'] ?? null;
            if (($genesis !== null && (! is_string($source['genesis_hash'] ?? null) || strtolower($source['genesis_hash']) !== $genesis))
                || (! is_string($value) && ! is_int($value)) || ! preg_match('/^[1-9][0-9]{0,5}$/D', (string) $value)
                || (int) $value < (CryptoNetworkPolicy::MINIMUM[$network] ?? 1) || (int) $value > 100000) {
                $this->reject();
            }
            $minimum = max($minimum, (int) $value);
        }

        return $minimum;
    }

    /**
     * The desktop wallet must independently verify each block and depth with its node.
     *
     * @param  array<string,mixed>  $binding
     * @param  list<array{tx_hash:string,position:string,units:string}>  $evidence
     * @return list<array{tx_hash:string,position:string,height:int,block_hash:string}>
     */
    private function blockProofs(array $binding, object $row, array $evidence, bool $requireOnTime): array
    {
        $events = DB::table('crypto_chain_events')->where('merchant_id', $binding['merchant_id'])
            ->where('crypto_payment_request_id', $row->request_id)->whereNull('orphaned_at')->orderBy('id')->get();
        if ($events->count() !== count($evidence)) {
            $this->reject();
        }

        $evm = str_starts_with($binding['network'], 'ethereum-');
        $tron = str_starts_with($binding['network'], 'tron-');
        $blockPattern = $evm ? '/^0x[0-9a-f]{64}$/D' : '/^[0-9a-f]{64}$/D';
        $proofs = $transactionBlocks = $hashes = $heights = $logs = [];
        foreach ($events as $index => $event) {
            $approved = $evidence[$index];
            $tx = $event->transaction_hash;
            $position = $event->event_position;
            $hash = $event->block_hash;
            $height = $event->block_height;
            if ($event->network !== $binding['network'] || $event->asset !== $binding['asset']
                || ! $event->verified_at || ! $event->confirmed_at || ! $event->block_time
                || $event->block_time < $row->quoted_at || ($requireOnTime && $event->block_time > $row->expires_at)
                || $tx !== $approved['tx_hash'] || $position !== $approved['position'] || $event->amount_units !== $approved['units']
                || $event->event_key !== hash('sha256', $event->network.':'.$tx.':'.$position)
                || $tx === str_repeat('0', 64) || ! $this->validPosition($event->asset, $position, $tron)
                || ! is_int($height) || $height < 1 || $height > 4294967295 || $height < $row->scan_from_block
                || ! is_string($hash) || ! preg_match($blockPattern, $hash) || str_ends_with($hash, str_repeat('0', 64))
                || ($tron && ! str_starts_with($hash, sprintf('%016x', $height)))
                || ($transactionBlocks[$tx] ?? $hash) !== $hash || ($hashes[$height] ?? $hash) !== $hash || ($heights[$hash] ?? $height) !== $height) {
                $this->reject();
            }
            if ($event->asset === 'USDT') {
                // TRON positions index the transaction receipt. EVM logIndex indexes the entire block.
                $logScope = $tron ? $tx : $hash;
                if (isset($logs[$logScope][$position])) {
                    $this->reject();
                }
                $logs[$logScope][$position] = true;
            }
            $transactionBlocks[$tx] = $hashes[$height] = $hash;
            $heights[$hash] = $height;
            $proofs[] = ['tx_hash' => $tx, 'position' => $position, 'height' => $height, 'block_hash' => $hash];
        }

        return $proofs;
    }

    private function validPosition(string $asset, string $position, bool $tron): bool
    {
        if ($asset === 'ETH') {
            return $position === 'native:0';
        }
        $kind = $asset === 'USDT' ? 'log' : 'vout';

        return preg_match('/^'.$kind.':(0|[1-9][0-9]{0,9})$/D', $position, $match) && (int) $match[1] <= ($tron ? 9999 : 4294967295);
    }

    /** @param  array<string,mixed>  $scope */
    private function reservedDestination(array $scope, string $destinationKey): bool
    {
        foreach (['recovery_address_0', 'recovery_address_1'] as $field) {
            if ($this->assets->addressKey($scope['binding']['network'], $scope['config'][$field]) === $destinationKey) {
                return true;
            }
        }

        return DB::table('crypto_addresses')->where('address_key', $destinationKey)->exists()
            || DB::table('crypto_address_allocations')->where('address_key', $destinationKey)->exists()
            || $this->otherRecoveryAddress($scope['binding']['network'], (int) $scope['binding']['method_id'], $destinationKey);
    }

    /** A manually configured channel may claim any address. Only block a match proven by public derivation. */
    private function otherRecoveryAddress(string $network, int $methodId, string $destinationKey): bool
    {
        $methods = DB::table('payment_methods')->where('payment_type', 'crypto')->where('id', '!=', $methodId)
            ->where('config->network', $network)
            ->select('config->extended_public_key as public_key', 'config->recovery_address_0 as first_address',
                'config->recovery_address_1 as second_address')->cursor();
        foreach ($methods as $method) {
            foreach ([$method->first_address, $method->second_address] as $index => $address) {
                if (! is_string($address) || ! is_string($method->public_key) || strlen($address) > 90) {
                    continue;
                }
                try {
                    if ($this->assets->addressKey($network, $address) === $destinationKey
                        && $this->assets->addressKey($network, $this->derivation->deriveAddress($network, $method->public_key, $index, $address)) === $destinationKey) {
                        return true;
                    }
                } catch (InvalidArgumentException|DomainException) {
                    // No valid child key proves control of this address.
                }
            }
        }

        return false;
    }

    private function reject(): never
    {
        throw ValidationException::withMessages(['ref' => __('wallet_access.unverified')]);
    }
}
