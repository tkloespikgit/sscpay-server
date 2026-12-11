<?php

namespace App\Services;

use App\Support\CryptoRuntimeSettings;
use App\Support\TatumHttpRetry;
use DomainException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use JsonException;

/** Fixed Bitcoin/Litecoin/TRON gateways and read-method allowlists only. */
final class TatumChainReadClient
{
    /** @param list<mixed> $params */
    public function utxo(string $network, string $method, array $params = [], bool $quickProbe = false): mixed
    {
        if (! in_array($network, ['bitcoin-mainnet', 'bitcoin-testnet', 'litecoin-mainnet', 'litecoin-testnet'], true)
            || ! in_array($method, ['getblockchaininfo', 'getblockhash', 'getrawtransaction', 'getblock', 'validateaddress'], true)) {
            throw new DomainException('Unsupported UTXO read request.');
        }
        $body = $this->post($network, '/', ['jsonrpc' => '1.0', 'id' => 1, 'method' => $method, 'params' => $params], quickProbe: $quickProbe);
        if (($body['id'] ?? null) !== 1 || (isset($body['jsonrpc']) && ! in_array($body['jsonrpc'], ['1.0', '2.0'], true))) {
            throw new DomainException('Invalid UTXO RPC envelope.');
        }
        if (($body['error'] ?? null) !== null) {
            if ($method === 'getrawtransaction' && is_array($body['error']) && ($body['error']['code'] ?? null) === -5) {
                return null;
            }
            throw new DomainException('UTXO RPC read was rejected.');
        }
        if (! array_key_exists('result', $body)) {
            throw new DomainException('Missing UTXO RPC result.');
        }

        return $body['result'];
    }

    /** @param array<string, int|string|bool> $params
     * @return array<string, mixed>
     */
    public function tron(string $network, string $view, string $method, array $params = [], bool $quickProbe = false): array
    {
        if (! in_array($network, ['tron-mainnet', 'tron-shasta'], true) || ! in_array($view, ['wallet', 'walletsolidity'], true)
            || ! in_array($method, ['gettransactioninfobyid', 'gettransactionbyid', 'getblockbynum', 'getnowblock', 'gettransactioninfobyblocknum'], true)) {
            throw new DomainException('Unsupported TRON read request.');
        }
        $body = $this->post($network, '/'.$view.'/'.$method, $params, $method === 'gettransactioninfobyblocknum', $quickProbe);
        if (array_key_exists('Error', $body) || array_key_exists('error', $body)) {
            throw new DomainException('TRON read was rejected.');
        }

        return $body;
    }

    /** @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function post(string $network, string $path, array $body, bool $allowList = false, bool $quickProbe = false): array
    {
        $key = CryptoRuntimeSettings::get(str_ends_with($network, '-mainnet') ? 'api_key' : 'testnet_key');
        if (! is_string($key) || trim($key) === '') {
            throw new DomainException('Tatum read credentials are missing.');
        }
        try {
            $response = Http::acceptJson()->withHeaders(['x-api-key' => $key])->connectTimeout(2)->timeout($quickProbe ? 2 : 5)->withoutRedirecting()
                ->retry($quickProbe ? 1 : 2, TatumHttpRetry::delay(...), TatumHttpRetry::shouldRetry(...))
                ->send('POST', 'https://'.$network.'.gateway.tatum.io'.$path, ['json' => (object) $body])->throw();
            if (! $response->successful() || strlen($response->body()) > 8 * 1024 * 1024) {
                throw new DomainException('Tatum chain read response was rejected.');
            }
            $data = json_decode($response->body(), true, 64, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
            if (! is_array($data) || ! str_starts_with(ltrim($response->body()), $allowList ? '[' : '{')) {
                throw new DomainException('Tatum chain read returned an invalid object.');
            }

            return $data;
        } catch (RequestException $error) {
            throw new DomainException('Tatum chain read failed.', $error->response->status());
        } catch (ConnectionException|JsonException) {
            throw new DomainException('Tatum chain read failed.');
        }
    }
}
