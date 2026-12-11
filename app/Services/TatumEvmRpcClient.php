<?php

namespace App\Services;

use App\Support\CryptoRuntimeSettings;
use App\Support\TatumHttpRetry;
use DomainException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use JsonException;

/** Only read RPC methods on fixed Tatum hosts, never signing or transaction submission. */
final class TatumEvmRpcClient
{
    /** @param list<mixed> $params */
    public function read(string $network, string $method, array $params = [], bool $quickProbe = false): mixed
    {
        if (! in_array($network, ['ethereum-mainnet', 'ethereum-sepolia'], true)
            || ! in_array($method, ['eth_chainId', 'eth_getTransactionByHash', 'eth_getTransactionReceipt', 'eth_getBlockByNumber',
                'eth_getLogs', 'debug_traceTransaction', 'debug_traceBlockByNumber'], true)) {
            throw new DomainException('Unsupported read-only EVM RPC request.');
        }
        $key = CryptoRuntimeSettings::get($network === 'ethereum-mainnet' ? 'api_key' : 'testnet_key');
        if (! is_string($key) || trim($key) === '') {
            throw new DomainException('Tatum RPC credentials are missing.');
        }
        try {
            $response = Http::acceptJson()->withHeaders(['x-api-key' => $key])
                ->connectTimeout(2)->timeout($quickProbe ? 2 : 5)->withoutRedirecting()
                ->retry($quickProbe ? 1 : 2, TatumHttpRetry::delay(...), TatumHttpRetry::shouldRetry(...))
                ->post('https://'.$network.'.gateway.tatum.io/', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params])->throw();
            if (! $response->successful() || strlen($response->body()) > 4 * 1024 * 1024) {
                throw new DomainException('Tatum EVM RPC response was rejected.');
            }
            $body = json_decode($response->body(), true, 64, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
            if (! is_array($body) || ($body['jsonrpc'] ?? null) !== '2.0' || ($body['id'] ?? null) !== 1
                || array_key_exists('error', $body) || ! array_key_exists('result', $body)) {
                throw new DomainException('Tatum EVM RPC response was rejected.');
            }
            if (in_array($method, ['eth_getLogs', 'debug_traceBlockByNumber'], true)
                && ! is_array(json_decode($response->body(), false, 64, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING)->result)) {
                throw new DomainException('Tatum EVM RPC expected a complete list.');
            }

            return $body['result'];
        } catch (RequestException $error) {
            throw new DomainException('Tatum EVM RPC read failed.', $error->response->status());
        } catch (ConnectionException|JsonException) {
            throw new DomainException('Tatum EVM RPC read failed.');
        }
    }
}
