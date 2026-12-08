<?php

namespace Tests\Concerns;

use App\Models\CryptoAddressMonitor;
use App\Models\CryptoCheckout;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\SystemConfig;
use App\Services\CryptoCheckoutService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\CryptoConfigurationTest;

trait CreatesCryptoCheckout
{
    use CreatesCryptoHistory;

    protected function checkoutFixture(bool $withPayment = false, array $requestOverrides = []): array
    {
        [$monitor, $rpc] = $this->historyFixture(requestOverrides: $requestOverrides);
        $this->setCryptoSettings(['app.url' => 'http://localhost', 'crypto.checkout_enabled' => true,
            'crypto.evm_min_confirmations.ethereum-sepolia' => '3']);
        $this->withoutVite();
        SystemConfig::set('crypto.quote_ttl_seconds', '900');
        SystemConfig::set('crypto.max_market_price_age_seconds', '60');
        SystemConfig::set('crypto.quote_markup_percent', '2');
        SystemConfig::set('crypto.subscription_reopen_max_renewals', '3');
        PaymentMethod::query()->findOrFail($monitor->paymentRequest->payment_method_id)->update([
            'config' => CryptoConfigurationTest::publicConfig(), 'fee_percent' => '1', 'fee_fixed' => '0',
        ]);
        $checkout = CryptoCheckout::factory()->create([
            'merchant_id' => $monitor->merchant_id, 'order_id' => $monitor->paymentRequest->order_id,
            'payment_method_id' => $monitor->paymentRequest->payment_method_id, 'current_request_id' => $monitor->crypto_payment_request_id,
            'requested_at' => now()->subMinute(),
        ]);
        if (! $withPayment) {
            $rpc['blocks'][100]['transactions'] = [];
            $rpc['receipts'] = $rpc['traces'] = $rpc['logs'] = [];
        }

        return [$checkout, $monitor, $rpc];
    }

    protected function openBitcoinCheckout(array &$provider): Order
    {
        [$original] = $this->checkoutFixture();
        $genesis = str_repeat('a', 64);
        $addresses = ['mipcBbFg9gMiCh81Kj8tqqdgoZub1ZJRfn', 'n2eMqTT929pb1RDNuqEnxdaLau1rxy3efi', 'mk2QpYatsKicvFVuTAQLBryyccRXMUaGHP'];
        $this->setCryptoSettings(['crypto.genesis_hashes.bitcoin-testnet' => $genesis, 'crypto.utxo_min_confirmations.bitcoin-testnet' => '3']);
        PaymentMethod::query()->findOrFail($original->payment_method_id)->update(['config' => [
            'config_version' => '1', 'network' => 'bitcoin-testnet', 'asset' => 'BTC', 'extended_public_key' => CryptoConfigurationTest::XPUB,
            'derivation_profile' => 'tatum-v3-bitcoin-v1', 'confirmation_policy' => 'bitcoin-configured-v1',
            'recovery_address_0' => $addresses[0], 'recovery_address_1' => $addresses[1],
        ]]);
        $order = $this->makeOrder('first-btc', 'first-btc', ['payment_type' => 'crypto', 'payment_method_id' => $original->payment_method_id, 'status' => 'pending']);
        $provider += [
            'head' => 100, 'hashes' => [0 => $genesis, 100 => str_repeat('b', 64), 101 => str_repeat('c', 64), 102 => str_repeat('d', 64)],
            'address' => $addresses[2], 'history' => [], 'alert' => null,
        ];
        Http::preventStrayRequests();
        Http::fake([
            'https://bitcoin-testnet.gateway.tatum.io/' => function (Request $request) use (&$provider) {
                $hashes = $provider['hashes'];
                $head = $provider['head'];
                $result = match ($request['method']) {
                    'getblockhash' => $hashes[$request['params'][0]],
                    'getblockchaininfo' => ['chain' => 'test', 'blocks' => $head, 'bestblockhash' => $hashes[$head], 'initialblockdownload' => false],
                    'getblock' => ['height' => array_search($request['params'][0], $hashes, true), 'hash' => $request['params'][0],
                        'previousblockhash' => str_repeat('f', 64), 'time' => now()->getTimestamp()],
                };

                return Http::response(['id' => 1, 'result' => $result, 'error' => null]);
            },
            'https://api.tatum.io/v3/bitcoin/address/*' => fn (Request $request) => Http::response(['address' => $addresses[basename(parse_url($request->url(), PHP_URL_PATH))]]),
            'https://api.tatum.io/v4/data/rate/symbol*' => function () use (&$provider) {
                return Http::response(['value' => '90000', 'timestamp' => now()->getTimestampMs(), 'basePair' => 'USD', 'symbol' => 'BTC'], $provider['price_status'] ?? 200);
            },
            'https://api.tatum.io/v4/data/blockchains/transaction/history/utxos*' => function () use (&$provider) {
                return Http::response($provider['history'], $provider['history_status'] ?? 200);
            },
            'https://api.tatum.io/v4/subscription*' => function (Request $request) use (&$provider) {
                if (parse_url($request->url(), PHP_URL_PATH) === '/v4/subscription/alert-1') {
                    return Http::response([...$provider['alert'], 'paused' => $provider['paused'] ?? false]);
                }
                if ($request->method() === 'POST') {
                    $provider['alert'] = ['id' => 'alert-1', ...$request->data()];
                    if (isset($provider['on_subscribe'])) {
                        $provider['on_subscribe']();
                    }

                    return Http::response(['id' => 'alert-1'], 201);
                }

                return match ($request->method()) {
                    'PUT' => Http::response('', 204),
                    'GET' => Http::response($provider['alert'] ? [$provider['alert']] : []),
                };
            },
        ]);
        app(CryptoCheckoutService::class)->initialize($order);
        $this->postJson(route('payment.crypto.status', ['token' => $order->payment_link_token]), ['action' => 'open', 'request_id' => null])->assertAccepted();
        Http::assertNothingSent();

        return $order;
    }

    protected function fakeCheckoutProvider(array &$rpc): void
    {
        $rpc['alerts'] ??= [];
        $rpc['provider_handler'] = function (Request $request) use (&$rpc) {
            if (str_contains($request->url(), '/v3/ethereum/address/')) {
                preg_match('~/([0-9]+)(?:\?|$)~', $request->url(), $matches);
                $letter = ['a', 'b', 'c', 'e', 'f'][(int) $matches[1]];

                return Http::response(['address' => '0x'.str_repeat($letter, 40)]);
            }
            if (str_contains($request->url(), '/v4/data/rate/symbol')) {
                return Http::response(['value' => $rpc['price'] ?? '2500', 'timestamp' => now()->getTimestampMs(), 'basePair' => 'USD', 'symbol' => 'ETH']);
            }
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/v4/subscription/chains') {
                return Http::response($this->alertCapabilities());
            }
            if ($path === '/v4/subscription') {
                if ($request->method() === 'PUT') {
                    return Http::response('', 204);
                }
                if ($request->method() === 'GET') {
                    return Http::response(array_values($rpc['alerts']));
                }
                $this->assertSame('POST', $request->method());
                $monitor = CryptoAddressMonitor::query()->where('callback_url', $request['attr']['url'])->sole();
                $id = 'alert-'.$monitor->id;
                $rpc['alerts'][$id] = $this->alertData($monitor, $id);
                if (isset($rpc['after_subscribe'])) {
                    $rpc['after_subscribe']($monitor);
                }

                return Http::response(['id' => $id], 201);
            }
            $id = basename($path);
            if ($request->method() === 'DELETE') {
                unset($rpc['alerts'][$id]);

                return Http::response('', 204);
            }
            $this->assertSame('GET', $request->method());
            $this->assertSame('/v4/subscription/'.$id, $path);

            return isset($rpc['alerts'][$id]) ? Http::response($rpc['alerts'][$id]) : Http::response([], 404);
        };
        $this->fakeHistoryRpc($rpc);
    }
}
