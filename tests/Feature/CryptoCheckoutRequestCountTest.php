<?php

namespace Tests\Feature;

use App\Models\PaymentMethod;
use App\Services\CryptoCheckoutService;
use App\Support\CryptoNetworkPolicy;
use Database\Factories\CryptoPublicAccountFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use Tests\Concerns\ApprovesWalletRollout;
use Tests\Concerns\CreatesCryptoCheckout;
use Tests\TestCase;

class CryptoCheckoutRequestCountTest extends TestCase
{
    use ApprovesWalletRollout;
    use CreatesCryptoCheckout;
    use RefreshDatabase;

    #[DataProviderExternal(CryptoAddressAllocationTest::class, 'mainnetTemplates')]
    public function test_new_address_only_becomes_payable_after_a_complete_handoff_within_its_request_budget(
        string $template, string $assetKey, array $addresses, ?string $contract = null,
    ): void {
        [$existing] = $this->checkoutFixture();
        [$network, $asset] = explode(':', $assetKey);
        [$family] = explode('-', $network);
        $policy = match ($family) {
            'bitcoin', 'litecoin' => 'utxo',
            'ethereum' => 'evm',
            'tron' => 'tron',
        };
        $method = PaymentMethod::findOrFail($existing->payment_method_id);
        $config = [
            'config_version' => '1', 'asset' => $asset, 'network' => $network,
            'extended_public_key' => CryptoPublicAccountFactory::EXAMPLE_XPUB,
            'recovery_address_0' => $addresses[0], 'recovery_address_1' => $addresses[1],
            'derivation_profile' => 'tatum-v3-'.$family.'-v1', 'confirmation_policy' => $family.'-configured-v1',
        ];
        if ($contract !== null) {
            $config['contract_address'] = $contract;
        }
        $method->update(['config' => $config]);
        $this->enableMainnet($method);
        $height = 100;
        $this->fakePaymentNetwork($network, $asset, $height);
        $service = app(CryptoCheckoutService::class);
        $warmBudget = match ($asset) {
            'USDT' => 9, 'ETH' => 10, 'BTC', 'LTC' => 11,
        };
        $coldLookups = $policy === 'utxo' ? 2 : 3;
        $published = [];

        foreach (['first' => $warmBudget + $coldLookups, 'warm' => $warmBudget, 'advanced' => $warmBudget + 1] as $scenario => $budget) {
            $before = Http::recorded()->count();
            $order = $this->makeOrder($scenario, $scenario, ['status' => 'pending', 'payment_type' => 'crypto', 'payment_method_id' => $method->id]);
            $url = config('app.url').route('payment.crypto.status', $order->payment_link_token, false);
            $service->initialize($order);
            $this->postJson($url, ['action' => 'open', 'request_id' => null])->assertAccepted();
            $this->assertSame($before, Http::recorded()->count());

            $service->process($order->merchant_id, $order->id);
            $this->getJson($url)->assertOk()->assertJsonPath('address', null)->assertJsonPath('state', 'checking');
            if ($scenario === 'advanced') {
                $height++;
            }
            $service->process($order->merchant_id, $order->id);
            $response = $this->getJson($url)->assertOk()->assertJsonPath('state', 'ready');
            $published[] = $response->json('address');
            $this->assertNotEmpty($response->json('qr'));
            $this->assertSame($budget, Http::recorded()->count() - $before, "$template / $scenario");
        }

        $this->assertSame($addresses[2], $published[0]);
        $this->assertCount(3, array_unique($published));
    }

    private function fakePaymentNetwork(string $network, string $asset, int &$height): void
    {
        $alerts = [];
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use ($network, $asset, &$alerts, &$height) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if (parse_url($request->url(), PHP_URL_HOST) === $network.'.gateway.tatum.io') {
                if ($path === '/wallet/getnowblock' || $path === '/wallet/getblockbynum') {
                    $number = $path === '/wallet/getnowblock' ? $height : $request['num'];

                    return Http::response(['blockID' => $number === 0 ? CryptoNetworkPolicy::GENESIS[$network] : $this->blockHash($number), 'block_header' => ['raw_data' => [
                        'number' => $number, 'timestamp' => now()->getTimestampMs(), 'parentHash' => $this->blockHash(max(0, $number - 1)),
                    ]]]);
                }
                $params = $request['params'];
                $result = match ($request['method']) {
                    'eth_chainId' => '0x1',
                    'eth_getBlockByNumber' => $this->evmHeader($params[0] === 'latest' ? $height : hexdec($params[0])),
                    'getblockchaininfo' => ['chain' => 'main', 'blocks' => $height, 'bestblockhash' => $this->blockHash($height), 'initialblockdownload' => false],
                    'getblockhash' => $params[0] === 0 ? CryptoNetworkPolicy::GENESIS[$network] : $this->blockHash($params[0]),
                    'getblock' => ['hash' => $params[0], 'height' => hexdec(substr($params[0], 0, 16)),
                        'previousblockhash' => $this->blockHash(max(0, hexdec(substr($params[0], 0, 16)) - 1)), 'time' => now()->timestamp],
                };

                return Http::response(['jsonrpc' => $request['jsonrpc'], 'id' => 1, 'result' => $result]);
            }

            $this->assertSame('api.tatum.io', parse_url($request->url(), PHP_URL_HOST));
            if ($path === '/v4/subscription') {
                if ($request->method() === 'PUT') {
                    return Http::response('', 204);
                }
                $this->assertSame('POST', $request->method(), 'A fresh address needs no subscription list lookup.');
                $id = 'alert-'.(count($alerts) + 1);
                $alerts[$id] = [...$request->data(), 'id' => $id];

                return Http::response(['id' => $id], 201);
            }

            return Http::response(match (true) {
                $path === '/v4/subscription/chains' => $this->alertCapabilities(),
                isset($alerts[basename($path)]) => $alerts[basename($path)],
                $path === '/v4/data/rate/symbol' => ['value' => '100', 'timestamp' => now()->getTimestampMs(), 'symbol' => $asset, 'basePair' => 'USD'],
                str_ends_with($path, '/trc20') => ['transactions' => []],
                $path === '/v4/data/transaction/history' => ['result' => []],
                $path === '/v4/data/blockchains/transaction/history/utxos', $path === '/v4/data/blockchains/transaction/internal' => [],
            });
        });
    }

    private function blockHash(int $height): string
    {
        return str_pad(dechex($height), 16, '0', STR_PAD_LEFT).str_repeat('a', 48);
    }

    private function evmHeader(int $height): array
    {
        return ['number' => '0x'.dechex($height), 'hash' => '0x'.$this->blockHash($height),
            'parentHash' => '0x'.$this->blockHash(max(0, $height - 1)), 'timestamp' => '0x'.dechex(now()->timestamp)];
    }
}
