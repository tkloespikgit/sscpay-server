<?php

namespace App\Services;

use App\Models\PaymentMethod;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class GatewayPayerReceiptSync
{
    private const BATCH_SIZE = 10;

    public function __construct(
        private readonly GatewayPayerReceiptService $receipts,
        private readonly WooCommerceAuthorizationService $authorization,
    ) {}

    public function run(): bool
    {
        $this->receipts->retryPending();
        $sites = [];
        $complete = true;
        $methods = PaymentMethod::query()->where('payment_type', 'fiat')
            ->whereHas('configMap', fn ($query) => $query->whereIn('payment_config_tag', ['stripe', 'paypal_js', 'paypal_rest']))
            ->whereNotNull('domain')->whereNotNull('domain_client_id')->whereNotNull('domain_client_sk')
            ->lazyById(100);

        foreach ($methods as $method) {
            $site = 'method-'.$method->getKey();
            try {
                $site = $this->authorization->normalizeDomain($method->domain);
                if ($sites[$site] ?? false) {
                    continue;
                }
                $complete = $this->collect($site, $method) && $complete;
                $sites[$site] = true;
            } catch (Throwable $error) {
                $sites[$site] = false;
                Log::warning('付款站资料同步失败，下轮重试', [
                    'payment_method_id' => $method->id, 'error_type' => $error::class,
                    'http_status' => $error->getCode() >= 300 && $error->getCode() <= 599 ? $error->getCode() : null,
                ]);
            }
        }

        return $complete && ! in_array(false, $sites, true);
    }

    private function collect(string $site, PaymentMethod $method): bool
    {
        $complete = true;
        // Bound the work per site so a busy site cannot monopolize a run.
        for ($batch = 0; $batch < 10; $batch++) {
            $data = $this->request($site, $method, 'claim', ['limit' => self::BATCH_SIZE]);
            $deliveries = $data['deliveries'] ?? null;
            if (! is_array($deliveries) || ! array_is_list($deliveries) || count($deliveries) > self::BATCH_SIZE) {
                throw new RuntimeException('付款站归档批次格式无效');
            }

            $committed = [];
            foreach ($deliveries as $receipt) {
                try {
                    if (! is_array($receipt) || ! is_string($receipt['delivery_id'] ?? null) || ! Str::isUuid($receipt['delivery_id'])) {
                        throw new RuntimeException('付款站归档记录缺少有效投递编号');
                    }
                    $this->receipts->receive($method, $receipt);
                    $committed[] = $receipt['delivery_id'];
                } catch (Throwable $error) {
                    $complete = false;
                    Log::warning('付款资料未落库，保留付款站收件', ['payment_method_id' => $method->id, 'error_type' => $error::class]);
                }
            }

            if ($committed !== []) {
                $ack = $this->request($site, $method, 'ack', ['delivery_ids' => $committed]);
                if (($ack['acknowledged'] ?? null) !== count($committed)) {
                    throw new RuntimeException('付款站未确认完整归档批次');
                }
            }
            if (count($deliveries) < self::BATCH_SIZE) {
                break;
            }
        }

        return $complete;
    }

    /** @return array<string, mixed> */
    private function request(string $site, PaymentMethod $method, string $action, array $payload): array
    {
        $secret = (string) config('payment_gateway.webhook_secret');
        if ($secret === '' || blank($method->domain_client_id) || blank($method->domain_client_sk)) {
            throw new RuntimeException('付款站归档凭据未配置');
        }
        $json = json_encode($payload, JSON_THROW_ON_ERROR);
        $timestamp = (string) now()->timestamp;
        $message = implode("\n", ['pga-archive-v1', $action, $timestamp, hash('sha256', $json), hash('sha256', $method->domain_client_id)]);
        $response = Http::acceptJson()->withoutRedirecting()
            ->withQueryParameters(['consumer_key' => $method->domain_client_id, 'consumer_secret' => $method->domain_client_sk])
            ->withHeaders(['X-PGA-Archive-Time' => $timestamp, 'X-PGA-Archive-Signature' => hash_hmac('sha256', $message, $secret)])
            ->withBody($json, 'application/json')->connectTimeout(5)->timeout((int) config('payment_gateway.timeout', 15))
            ->post($site.'/wp-json/payment-plugin/v1/payment-evidence/'.$action);

        if ($action === 'claim' && $response->notFound() && $response->json('code') === 'rest_no_route') {
            return ['deliveries' => []]; // Site is still running the earlier plugin.
        }
        if (! $response->successful() || $response->json('code') !== 0 || ! is_array($response->json('data'))) {
            throw new RuntimeException('付款站归档请求失败', $response->status());
        }

        return $response->json('data');
    }
}
