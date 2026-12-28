<?php

namespace App\Http\Controllers;

use App\Services\CryptoWalletDeviceService;
use App\Services\WalletReleaseService;
use App\Support\CryptoAmount;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class CryptoWalletController extends Controller
{
    public function __invoke(Request $request, CryptoWalletDeviceService $devices, WalletReleaseService $releases): Response
    {
        try {
            $operation = substr($request->route()->getName(), strlen('wallet.'));
            $body = $request->getContent();
            $uri = $request->getRequestUri();
            abort_unless($request->isSecure() && strlen($body) <= 512 && strlen($uri) <= 512, 400);
            $key = '';
            $params = [];
            if ($operation === 'pair') {
                $fields = json_decode($body, true, 3);
                abort_unless($request->isJson() && $request->getRealMethod() === 'POST'
                    && $uri === '/wallet/v1/pair' && ! $request->hasHeader('Authorization')
                    && is_array($fields) && in_array(array_keys($fields), [
                        ['code', 'public_key'], ['code', 'public_key', 'binding', 'mode'],
                    ], true)
                    && is_string($fields['code']) && is_string($fields['public_key'])
                    && preg_match('/^[a-f0-9]{64}$/D', $fields['code'])
                    && json_encode($fields, JSON_UNESCAPED_SLASHES) === $body, 400);
                $token = $fields['code'];
                $key = $fields['public_key'];
                if (array_key_exists('binding', $fields)) {
                    abort_unless(is_string($fields['binding']) && preg_match('/^[a-f0-9]{64}$/D', $fields['binding'])
                        && in_array($fields['mode'], ['readonly', 'manual', 'automatic'], true), 400);
                    $params = ['binding' => $fields['binding'], 'mode' => $fields['mode']];
                }
            } else {
                if ($operation !== 'sweeps') {
                    abort_unless($request->getRealMethod() === 'GET' && $body === '', 400);
                }
                abort_unless(preg_match('/^Bearer ([a-f0-9]{64})$/D', (string) $request->header('Authorization'), $match), 401);
                $token = $match[1];
                if ($operation === 'sweeps') {
                    abort_unless($request->isJson() && $request->getRealMethod() === 'POST' && $uri === '/wallet/v1/sweeps', 400);
                    $params = $this->sweepReport($body);
                } elseif ($operation === 'update-check' || $operation === 'update-archive') {
                    $path = '/wallet/v1/updates/'.$request->route('platform');
                    if ($operation === 'update-archive') {
                        $path .= '/'.$request->route('version').'/archive';
                    }
                    abort_unless($uri === $path && ! $request->hasHeader('Range'), 400);
                } elseif ($operation === 'addresses') {
                    $query = $request->query->all();
                    abort_unless(! array_diff(array_keys($query), ['binding', 'limit', 'cursor'])
                        && is_string($query['binding'] ?? null) && preg_match('/^[0-9a-f]{64}$/D', $query['binding'])
                        && is_string($query['limit'] ?? '100') && preg_match('/^([1-9][0-9]?|100)$/D', $query['limit'] ?? '100')
                        && $uri === '/wallet/v1/addresses?'.http_build_query($query), 400);
                    abort_if(isset($query['cursor']) && (! is_string($query['cursor']) || ! preg_match('/^[0-9a-f]{64}$/D', $query['cursor'])), 409);
                    $params = $query + ['limit' => '100'];
                } elseif ($operation === 'address') {
                    $params = ['ref' => $request->route('ref')];
                    abort_unless($uri === '/wallet/v1/addresses/'.$params['ref'], 400);
                } elseif ($operation === 'sweep-check') {
                    $destination = $request->query('destination_key');
                    $automatic = $request->query('automatic') === '1';
                    $prefix = $automatic ? '?automatic=1&destination_key=' : '?destination_key=';
                    abort_unless(is_string($destination) && preg_match('/^[0-9a-f]{64}$/D', $destination)
                        && $uri === '/wallet/v1/sweep-check/'.$request->route('ref').$prefix.$destination, 400);
                    $params = ['ref' => $request->route('ref'), 'destination_key' => $destination, 'automatic' => $automatic];
                } else {
                    $automatic = $uri === '/wallet/v1/bindings?automatic=1';
                    abort_unless($operation === 'bindings' && ($automatic || $uri === '/wallet/v1/bindings'), 400);
                    $params = ['automatic' => $automatic];
                }
            }
            $result = $devices->respond($operation, [
                'method' => $request->getRealMethod(), 'origin' => $request->getSchemeAndHttpHost(), 'uri' => $uri,
                'time' => (string) $request->header('X-Wallet-Time'), 'nonce' => (string) $request->header('X-Wallet-Nonce'),
                'signature' => (string) $request->header('X-Wallet-Signature'), 'body' => $body, 'token' => $token, 'key' => $key,
            ], $params);

            if ($operation === 'update-check') {
                $manifest = $releases->signedUpdateManifest($request->route('platform'));
                $headers = ['Cache-Control' => 'private, no-store'];

                return $manifest === null
                    ? response()->noContent(204, $headers)
                    : response()->json($manifest, 200, $headers, JSON_UNESCAPED_SLASHES);
            }
            if ($operation === 'update-archive') {
                abort_unless(WalletReleaseService::activeChannel() === 'main', 404);
                $path = $releases->downloadPath($request->route('version'), $request->route('platform'), 'archive');
                abort_if($path === null, 404);

                return response()->download($path, basename($path), [
                    'Content-Type' => 'application/octet-stream',
                    'Cache-Control' => 'private, no-store, no-transform',
                    'X-Content-Type-Options' => 'nosniff',
                ])->setPrivate();
            }

            return response()->json($result, 200, ['Cache-Control' => 'private, no-store'], JSON_UNESCAPED_SLASHES);
        } catch (ValidationException|HttpExceptionInterface $exception) {
            $status = $exception instanceof ValidationException ? 422 : $exception->getStatusCode();

            return response()->json(['error' => 'wallet_request_denied'], $status, ['Cache-Control' => 'private, no-store']);
        }
    }

    /** @return array{index:int,address:string,tx_hash:string,amount_units:string,confirmed_at:string} */
    private function sweepReport(string $body): array
    {
        $fields = json_decode($body, true, 3);
        abort_unless(is_array($fields) && array_keys($fields) === ['index', 'address', 'tx_hash', 'amount_units', 'confirmed_at']
            && is_int($fields['index']) && $fields['index'] >= 2 && $fields['index'] <= 2147483647
            && is_string($fields['address']) && preg_match('/^[a-zA-Z0-9]{1,128}$/D', $fields['address'])
            && is_string($fields['tx_hash']) && preg_match('/^[a-f0-9]{64}$/D', $fields['tx_hash']) && $fields['tx_hash'] !== str_repeat('0', 64)
            && is_string($fields['amount_units']) && preg_match('/^[1-9][0-9]{0,77}$/D', $fields['amount_units'])
            && bccomp($fields['amount_units'], CryptoAmount::MAX_UNITS, 0) <= 0
            && is_string($fields['confirmed_at']) && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/D', $fields['confirmed_at'])
            && json_encode($fields, JSON_UNESCAPED_SLASHES) === $body, 400);

        return $fields;
    }
}
