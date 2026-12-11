<?php

namespace Tests\Feature;

use App\Models\CryptoChainEvent;
use App\Models\CryptoPaymentRequest;
use App\Models\CryptoWebhookReceipt;
use App\Services\CryptoHistoryScanService;
use App\Support\CryptoCheckoutGuard;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\RequestInterface;
use Tests\Concerns\CreatesCryptoHistory;
use Tests\TestCase;

class CryptoHistoryScanTest extends TestCase
{
    use CreatesCryptoHistory;
    use RefreshDatabase;

    #[TestWith(['bitcoin-mainnet', 'main', '1BoatSLRHtKNngkdXEeobR76b53LETtpyT'])]
    #[TestWith(['bitcoin-testnet', 'test', 'mipcBbFg9gMiCh81Kj8tqqdgoZub1ZJRfn'])]
    public function test_bitcoin_scans_by_height_and_detects_a_reorg_of_previous_coverage(string $network, string $chain, string $address): void
    {
        $hashes = [0 => str_repeat('a', 64), 101 => str_repeat('b', 64), 102 => str_repeat('c', 64)];
        $payment = $this->createCryptoMonitor([
            'network' => $network, 'asset' => 'BTC', 'decimals' => 8,
            'quote_snapshot' => ['payment_config_snapshot' => ['network' => $network, 'asset' => 'BTC'],
                'verification_policy' => ['version' => 'utxo-canonical-v1', 'minimum_confirmations' => 3, 'genesis_hash' => $hashes[0]]],
        ], ['network' => $network, 'address' => $address, 'scan_from_block' => 100])->paymentRequest;
        $payment->update(['history_to_block' => 101, 'history_to_hash' => str_repeat('d', 64), 'credited_at' => now()]);
        $this->setCryptoSettings(['crypto.history_max_head_age_seconds' => '300']);
        Http::preventStrayRequests();
        Http::fake([
            'https://'.$network.'.gateway.tatum.io/' => fn (Request $request) => Http::response($this->bitcoinBlockResponse($request, $hashes, $chain, 102)),
            'https://api.tatum.io/v4/data/blockchains/transaction/history/utxos?*' => Http::response([]),
        ]);

        $this->query($payment);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET' && $request['address'] === $address
            && (int) $request['blockFrom'] === 100 && (int) $request['blockTo'] === 102);
        $this->assertDatabaseHas('crypto_payment_requests', ['id' => $payment->id, 'status' => 'review',
            'review_reason' => 'credited_chain_reorg', 'history_to_block' => 102, 'history_to_hash' => $hashes[102]]);
    }

    #[TestWith([102, false], 'derivation block replaced')]
    #[TestWith([99, false], 'chain shorter than derivation height')]
    #[TestWith([102, true], 'previously covered block replaced')]
    public function test_bitcoin_reorg_expands_this_and_later_checks_to_find_payments_below_the_derivation_height(int $head, bool $previouslyCovered): void
    {
        $hashes = [0 => str_repeat('a', 64), 99 => str_repeat('9', 64), 100 => str_repeat('b', 64),
            101 => str_repeat('c', 64), 102 => str_repeat('d', 64)];
        $address = 'mipcBbFg9gMiCh81Kj8tqqdgoZub1ZJRfn';
        $network = 'bitcoin-testnet';
        $payment = $this->createCryptoMonitor([
            'network' => $network, 'asset' => 'BTC', 'decimals' => 8,
            'quote_snapshot' => ['payment_config_snapshot' => ['network' => $network, 'asset' => 'BTC'],
                'derivation_block_hash' => $previouslyCovered ? $hashes[100] : str_repeat('e', 64),
                'verification_policy' => ['version' => 'utxo-canonical-v1', 'minimum_confirmations' => 3, 'genesis_hash' => $hashes[0]]],
        ], ['network' => $network, 'address' => $address, 'scan_from_block' => 100])->paymentRequest;
        if ($previouslyCovered) {
            $payment->update(['history_from_block' => 100, 'history_to_block' => 101, 'history_to_hash' => str_repeat('f', 64)]);
        }
        $this->setCryptoSettings(['crypto.history_max_head_age_seconds' => '300']);
        $txid = str_repeat('1', 64);
        $from = [];
        Http::preventStrayRequests();
        Http::fake([
            'https://bitcoin-testnet.gateway.tatum.io/' => fn (Request $request) => Http::response($this->bitcoinBlockResponse($request, $hashes, 'test', $head)),
            'https://api.tatum.io/v4/data/blockchains/transaction/history/utxos?*' => function (Request $request) use (&$from, $txid, $address) {
                $from[] = (int) $request['blockFrom'];

                return Http::response($request['blockFrom'] <= 99 ? [['hash' => $txid, 'blockNumber' => 99, 'outputs' => [['address' => $address]]]] : []);
            },
        ]);

        $this->query($payment);
        $this->assertDatabaseHas('crypto_webhook_receipts', ['crypto_payment_request_id' => $payment->id, 'transaction_hash' => $txid, 'status' => 'pending']);
        $this->assertSame(0, $payment->fresh()->history_from_block);
        $this->query($payment);
        $this->assertSame([0, 0], $from);
    }

    public function test_tron_restarts_an_old_cursor_at_the_frozen_millisecond_and_rechecks_from_genesis_after_a_reorg(): void
    {
        $network = 'tron-shasta';
        $address = 'TNPeeaaFB7K9cmo4uQpcU32zGK8G1NYqeL';
        $contract = 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t';
        $genesis = str_repeat('0', 16).str_repeat('1', 48);
        $start = str_pad('64', 16, '0', STR_PAD_LEFT).str_repeat('a', 48);
        $tip = str_pad('65', 16, '0', STR_PAD_LEFT).str_repeat('b', 48);
        $startMs = CarbonImmutable::parse('2026-11-11 12:00:00')->getTimestampMs() - 2877;
        $payment = $this->createCryptoMonitor([
            'network' => $network, 'asset' => 'USDT', 'decimals' => 6,
            'quote_snapshot' => ['payment_config_snapshot' => ['network' => $network, 'asset' => 'USDT', 'contract_address' => $contract],
                'derivation_block_hash' => $start, 'derivation_block_time_ms' => $startMs,
                'verification_policy' => ['version' => 'tron-solidified-v1', 'minimum_confirmations' => 1, 'genesis_hash' => $genesis]],
        ], ['network' => $network, 'address' => $address])->paymentRequest;
        $payment->update(['history_query_state' => ['id' => 'legacy', 'from' => 100, 'to' => 101, 'from_time' => intdiv($startMs, 1000),
            'to_time' => now()->timestamp, 'to_hash' => $tip, 'stage' => 0, 'cursor' => 'old-next']]);
        $this->setCryptoSettings(['crypto.history_max_head_age_seconds' => '300']);
        $endMs = $startMs + 3156;
        $bounds = [];
        $txid = str_repeat('c', 64);
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use (&$tip, &$bounds, $genesis, $start, $startMs, $endMs, $address, $contract, $txid) {
            if (str_contains($request->url(), '/trc20?')) {
                $this->assertArrayNotHasKey('next', $request->data());
                $bounds[] = [(int) $request['minTimestamp'], (int) $request['maxTimestamp']];

                return Http::response(['transactions' => (int) $request['minTimestamp'] === 0
                    ? [['txID' => $txid, 'type' => 'Transfer', 'to' => $address, 'tokenInfo' => ['address' => $contract]]] : []]);
            }
            $height = str_ends_with($request->url(), '/getnowblock') ? 101 : $request['num'];

            return Http::response(['blockID' => match ($height) {
                0 => $genesis, 100 => $start, 101 => $tip
            },
                'block_header' => ['raw_data' => ['number' => $height, 'parentHash' => $start, 'timestamp' => $height === 100 ? $startMs : $endMs]]]);
        });

        $this->query($payment);
        $tip = str_pad('65', 16, '0', STR_PAD_LEFT).str_repeat('f', 48);
        $this->query($payment);
        $this->query($payment);

        $this->assertSame([[$startMs, $endMs], [0, $endMs], [0, $endMs]], $bounds);
        $this->assertDatabaseHas('crypto_webhook_receipts', ['crypto_payment_request_id' => $payment->id, 'transaction_hash' => $txid, 'status' => 'pending']);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_evm_normalizes_the_saved_hash_and_discovers_an_earlier_transfer_on_a_replacement_chain(bool $reorg): void
    {
        $hash = $reorg ? str_repeat('f', 64) : substr($this->historyHash(100), 2);
        [$monitor, $rpc] = $this->historyFixture(requestOverrides: ['quote_snapshot' => [
            'derivation_block_hash' => $hash,
            'payment_config_snapshot' => ['network' => 'ethereum-sepolia', 'asset' => 'ETH'],
            'verification_policy' => ['version' => 'evm-finalized-v1', 'minimum_confirmations' => 3, 'internal_transfers' => true],
        ]]);
        $txid = str_repeat('e', 64);
        $this->addHistoryTransfer($rpc, $monitor, 99, $txid, '1', internal: true);
        $this->fakeHistoryRpc($rpc);

        $this->query($monitor->paymentRequest);

        $this->assertSame($reorg ? 0 : 100, $monitor->paymentRequest->fresh()->history_from_block);
        $this->assertSame($reorg, CryptoWebhookReceipt::query()->where('transaction_hash', $txid)->exists());
    }

    public function test_targeted_history_completes_native_and_internal_pages_without_walking_blocks(): void
    {
        [$monitor, $rpc] = $this->historyFixture();
        $monitor->update(['status' => 'cold', 'cancelled_at' => now()]);
        $this->fakeHistoryRpc($rpc);
        $request = $monitor->paymentRequest;
        $scanner = app(CryptoHistoryScanService::class);
        $scanner->scan($request->network, $request->merchant_id, $request->id);
        $this->assertNull($request->fresh()->history_checked_at);
        $this->assertSame(1, $request->fresh()->history_query_state['stage']);
        $scanner->scan($request->network, $request->merchant_id, $request->id);
        $this->assertTrue(CryptoCheckoutGuard::covered($request->fresh()));
        $this->assertSame(102, $request->fresh()->history_to_block);
        $this->assertTrue($request->fresh()->history_to_time->equalTo(now()->addSeconds(2)));
        $this->assertDatabaseCount('crypto_webhook_receipts', 1);
        $this->assertNull($request->fresh()->history_next_attempt_at);
        $this->assertNull($monitor->fresh()->cold_scan_checked_at);
        Http::assertNotSent(fn ($r): bool => in_array($r->data()['method'] ?? null, ['eth_getLogs', 'debug_traceBlockByNumber'], true)
            || (($r->data()['method'] ?? null) === 'eth_getBlockByNumber' && ($r['params'][1] ?? null) === true));
    }

    public function test_failed_internal_page_resumes_fixed_anchor_and_does_not_accept_partial_history(): void
    {
        [$monitor, $rpc] = $this->historyFixture();
        $this->fakeHistoryRpc($rpc);
        $request = $monitor->paymentRequest;
        $scanner = app(CryptoHistoryScanService::class);
        $scanner->scan($request->network, $request->merchant_id, $request->id);
        $state = $request->fresh()->history_query_state;
        $rpc['fail_address_history'] = true;
        try {
            $scanner->scan($request->network, $request->merchant_id, $request->id);
            $this->fail('Incomplete history was accepted.');
        } catch (DomainException) {
            $this->assertNull($request->fresh()->history_checked_at);
            $this->assertSame($state, $request->fresh()->history_query_state);
            $this->assertFalse(CryptoCheckoutGuard::covered($request->fresh()));
        }
        unset($rpc['fail_address_history']);
        $rpc['head'] = 105;
        $scanner->scan($request->network, $request->merchant_id, $request->id);
        $this->assertSame(102, $request->fresh()->history_to_block);
        $this->assertDatabaseCount('crypto_webhook_receipts', 1);
        $this->assertNull($request->fresh()->history_error_code);
    }

    #[TestWith(['/'], 'capturing a fixed head')]
    #[TestWith(['/v4/data/transaction/history'], 'reading history pages')]
    public function test_a_scan_started_before_subscription_handoff_cannot_finish_its_coverage(string $restartDuring): void
    {
        [$monitor, $rpc] = $this->historyFixture('USDT', ['history_query_state' => ['restart' => 'initial']]);
        $payment = $monitor->paymentRequest;
        $restart = ['restart' => 'handoff'];
        $arm = true;
        Http::globalRequestMiddleware(function (RequestInterface $http) use ($payment, $restartDuring, $restart, &$arm): RequestInterface {
            if ($arm && $http->getUri()->getPath() === $restartDuring) {
                $payment->update(['history_query_state' => $restart]);
                $arm = false;
            }

            return $http;
        });
        $this->fakeHistoryRpc($rpc);

        $this->artisan('crypto:scan-history', ['network' => $payment->network, '--merchant' => $payment->merchant_id, '--request' => $payment->id])->assertFailed();
        $this->assertSame($restart, $payment->fresh()->history_query_state);
        $this->assertFalse(CryptoCheckoutGuard::covered($payment->fresh()));
        $this->query($payment);
        $this->assertTrue(CryptoCheckoutGuard::covered($payment->fresh()));
        $this->assertDatabaseCount('crypto_webhook_receipts', 1);
    }

    public function test_full_page_uses_offset_before_completing_the_round(): void
    {
        [$monitor, $rpc] = $this->historyFixture('USDT');
        foreach (range(1, 50) as $index) {
            $this->addHistoryTransfer($rpc, $monitor, 100, str_pad(dechex($index), 64, '0', STR_PAD_LEFT), '1');
        }
        $this->fakeHistoryRpc($rpc);
        $request = $monitor->paymentRequest;
        $scanner = app(CryptoHistoryScanService::class);
        $scanner->scan($request->network, $request->merchant_id, $request->id);
        $this->assertSame(50, $request->fresh()->history_query_state['cursor']);
        $this->assertNull($request->fresh()->history_checked_at);
        $this->assertDatabaseCount('crypto_webhook_receipts', 50);
        $scanner->scan($request->network, $request->merchant_id, $request->id);
        $this->assertDatabaseCount('crypto_webhook_receipts', 51);
        $this->assertTrue(CryptoCheckoutGuard::covered($request->fresh()));
    }

    public function test_chain_anchor_change_mid_query_restarts_and_known_transactions_are_reverified(): void
    {
        [$monitor, $rpc] = $this->historyFixture();
        $this->fakeHistoryRpc($rpc);
        $request = $monitor->paymentRequest;
        $this->query($request);
        $this->artisan('crypto:verify-receipts')->assertSuccessful();
        $this->assertNotNull(CryptoChainEvent::query()->sole()->confirmed_at);
        $rpc['blocks'][100]['transactions'] = [];
        $rpc['blocks'][100]['hash'] = '0x'.str_repeat('e', 64);
        $rpc['blocks'][102]['hash'] = '0x'.str_repeat('f', 64);
        $scanner = app(CryptoHistoryScanService::class);
        $scanner->scan($request->network, $request->merchant_id, $request->id);
        $this->assertDatabaseCount('crypto_webhook_receipts', 2);
        $rpc['blocks'][102]['hash'] = '0x'.str_repeat('d', 64);
        try {
            $scanner->scan($request->network, $request->merchant_id, $request->id);
            $this->fail('Changed anchor accepted.');
        } catch (DomainException) {
            $this->assertNull($request->fresh()->history_query_state);
            $this->assertNull($request->fresh()->history_checked_at);
        }
        $this->query($request);
        $this->artisan('crypto:verify-receipts')->assertSuccessful();
        $this->assertNotNull(CryptoChainEvent::query()->sole()->orphaned_at);
        $this->assertDatabaseCount('crypto_ledger_entries', 0);
    }

    public function test_later_query_rechecks_the_full_address_range_for_delayed_index_entries(): void
    {
        [$monitor, $rpc] = $this->historyFixture();
        $tx = $rpc['blocks'][100]['transactions'];
        $rpc['blocks'][100]['transactions'] = [];
        $this->fakeHistoryRpc($rpc);
        $this->query($monitor->paymentRequest);
        $this->assertDatabaseCount('crypto_webhook_receipts', 0);
        $rpc['blocks'][100]['transactions'] = $tx;
        $this->travel(61)->seconds();
        $this->query($monitor->paymentRequest);
        $this->assertDatabaseCount('crypto_webhook_receipts', 1);
        $this->assertSame(str_repeat('c', 64), CryptoWebhookReceipt::query()->sole()->transaction_hash);
    }

    public function test_stale_head_fails_without_healthy_proof(): void
    {
        [$monitor, $rpc] = $this->historyFixture();
        $this->travel(301)->seconds();
        $rpc['blocks'][102]['timestamp'] = $rpc['blocks'][100]['timestamp'];
        $this->fakeHistoryRpc($rpc);
        $request = $monitor->paymentRequest;
        $this->artisan('crypto:scan-history', ['network' => $request->network, '--merchant' => $request->merchant_id, '--request' => $request->id])->assertFailed();
        $this->assertNull($request->fresh()->history_checked_at);
        $this->assertSame('address_history_failed', $request->fresh()->history_error_code);
        Http::assertNotSent(fn ($r): bool => str_contains($r->url(), '/v4/data/'));
    }

    public function test_explicit_merchant_scope_is_required_and_never_discovers_another_tenants_address(): void
    {
        [$monitor] = $this->historyFixture();
        Http::preventStrayRequests();
        $request = $monitor->paymentRequest;
        $this->artisan('crypto:scan-history', ['network' => $request->network])->assertExitCode(2);
        $this->artisan('crypto:scan-history', ['network' => $request->network, '--merchant' => $request->merchant_id + 1, '--request' => $request->id])->assertFailed();
        Http::assertNothingSent();
        $this->assertNull($request->fresh()->history_error_code);
        $this->assertDatabaseCount('crypto_webhook_receipts', 0);
    }

    public function test_command_resumes_pages_and_disabled_or_locked_queries_do_no_http(): void
    {
        [$monitor, $rpc] = $this->historyFixture();
        $request = $monitor->paymentRequest;
        $args = ['network' => $request->network, '--merchant' => $request->merchant_id, '--request' => $request->id];
        Http::preventStrayRequests();
        $this->setCryptoSettings(['crypto.history_enabled' => false]);
        $this->artisan('crypto:scan-history', $args)->assertSuccessful();
        $this->setCryptoSettings(['crypto.history_enabled' => true]);
        $lock = Cache::lock('crypto:address-history:'.$request->id, 120);
        $lock->get();
        try {
            $this->assertFalse(app(CryptoHistoryScanService::class)->scan($request->network, $request->merchant_id, $request->id));
        } finally {
            $lock->release();
        }
        Http::assertNothingSent();
        $this->fakeHistoryRpc($rpc);
        $this->artisan('crypto:scan-history', [...$args, '--limit' => 1])->assertSuccessful();
        $this->assertNotNull($request->fresh()->history_query_state);
        $this->artisan('crypto:scan-history', [...$args, '--limit' => 1])->assertSuccessful();
        $this->assertNull($request->fresh()->history_query_state);
        $this->artisan('crypto:scan-history', [...$args, '--limit' => 201])->assertExitCode(2);
    }

    /** @param array<int, string> $hashes */
    private function bitcoinBlockResponse(Request $request, array $hashes, string $chain, int $head): array
    {
        $result = match ($request['method']) {
            'getblockchaininfo' => ['chain' => $chain, 'blocks' => $head, 'bestblockhash' => $hashes[$head], 'initialblockdownload' => false],
            'getblockhash' => $hashes[$request['params'][0]],
            'getblock' => ['height' => array_search($request['params'][0], $hashes, true), 'hash' => $request['params'][0],
                'previousblockhash' => str_repeat('f', 64), 'time' => now()->timestamp],
        };

        return ['id' => 1, 'result' => $result];
    }

    private function query(CryptoPaymentRequest $request): void
    {
        $this->artisan('crypto:scan-history', ['network' => $request->network, '--merchant' => $request->merchant_id, '--request' => $request->id])->assertSuccessful();
    }
}
