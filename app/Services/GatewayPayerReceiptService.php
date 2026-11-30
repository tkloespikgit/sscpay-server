<?php

namespace App\Services;

use App\Models\GatewayWebhookReceipt;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\PaymentPayerSnapshot;
use App\Models\Scopes\MerchantScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;
use UnexpectedValueException;

final readonly class GatewayPayerReceiptService
{
    public function __construct(
        private WooCommerceAuthorizationService $sites,
        private GatewayPayerSnapshotMapper $mapper,
    ) {}

    /** @param array<string,mixed> $receipt A record read over the site's authenticated evidence endpoint. */
    public function receive(PaymentMethod $site, array $receipt): void
    {
        $record = $this->record($this->sites->normalizeDomain((string) $site->domain), $receipt);
        $stored = GatewayWebhookReceipt::withoutGlobalScope(MerchantScope::class)->firstOrCreate(
            ['delivery_id' => $record['delivery_id']], $record
        );
        if (! hash_equals($stored->delivery_hash, $record['delivery_hash'])) {
            throw new UnexpectedValueException('Conflicting immutable gateway receipt: '.$record['delivery_id']);
        }
        if ($stored->extraction_status === 'pending') {
            $this->attemptExtraction($stored->id);
        }
    }

    public function retryPending(int $limit = 100): int
    {
        $ids = GatewayWebhookReceipt::withoutGlobalScope(MerchantScope::class)
            ->where('extraction_status', 'pending')->where('next_attempt_at', '<=', now('UTC'))
            ->orderBy('next_attempt_at')->orderBy('id')->limit($limit)->pluck('id');
        foreach ($ids as $id) {
            $this->attemptExtraction($id);
        }

        return $ids->count();
    }

    /**
     * @param  array<string,mixed>  $wire
     * @return array<string,mixed>
     */
    private function record(string $site, array $wire): array
    {
        $data = Validator::make($wire, [
            'delivery_id' => ['required', 'uuid'],
            'source' => ['required', Rule::in(['query', 'webhook'])],
            'provider' => ['required', Rule::in(['paypal', 'stripe'])],
            'verification' => ['required', Rule::in(['verified', 'unverified', 'invalid', 'authenticated'])],
            'raw_body_base64' => ['present', 'string'],
            'body_sha256' => ['required', 'regex:/^[a-f0-9]{64}$/D'],
            'captured_at' => ['required', 'date'],
            'occurred_at' => ['nullable', 'date'],
            'headers' => ['nullable', 'array'],
        ])->validate();
        $body = base64_decode($data['raw_body_base64'], true);
        if ($body === false || ! hash_equals($data['body_sha256'], hash('sha256', $body))) {
            throw new UnexpectedValueException('Invalid gateway receipt digest: '.$data['delivery_id']);
        }
        $object = json_decode($body, true);
        $query = $data['source'] === 'query';
        $eventObject = $query ? $object : ($data['provider'] === 'stripe' ? ($object['data']['object'] ?? null) : ($object['resource'] ?? null));

        $headers = [];
        foreach ($data['headers'] ?? [] as $key => $value) {
            $name = strtolower(str_replace('_', '-', (string) $key));
            if (in_array($name, ['content-type', 'stripe-signature', 'paypal-transmission-sig',
                'paypal-transmission-time', 'paypal-transmission-id', 'paypal-auth-algo', 'paypal-cert-url'], true)
                && is_string($value)) {
                $headers[$name] = $value;
            }
        }
        ksort($headers);
        $record = [
            'delivery_id' => strtolower($data['delivery_id']),
            'source_site' => $site,
            'source_type' => $query ? 'api_lookup' : 'webhook',
            'provider' => $data['provider'],
            'provider_api_version' => $this->identifier($wire['api_version'] ?? null, 64),
            'provider_account_key' => $this->identifier($wire['provider_account_key'] ?? null),
            'livemode' => is_bool($wire['livemode'] ?? null) ? $wire['livemode'] : null,
            'gateway_reference' => $this->identifier($wire['s_order_id'] ?? null, 64),
            'gateway_method' => $this->identifier($wire['payment_method'] ?? null, 32),
            'provider_transaction_id' => $this->identifier($wire['transaction_id'] ?? null),
            'provider_order_id' => $this->identifier($wire['provider_order_id'] ?? null),
            'provider_event_id' => $this->identifier($wire['event_id'] ?? null),
            'event_type' => $this->identifier($wire['event_type'] ?? null, 120),
            'source_object_id' => $this->identifier($eventObject['id'] ?? null),
            'lookup_component' => $this->identifier($wire['lookup_component'] ?? null, 32),
            'body_format' => 'raw_bytes',
            'headers_encrypted' => $headers,
            'request_method' => $this->identifier($wire['request_method'] ?? null, 8),
            'request_path' => isset($wire['request_path']) && is_string($wire['request_path'])
                ? parse_url($wire['request_path'], PHP_URL_PATH) ?: null : null,
            'verification_status' => $data['verification'],
            'payment_confirmed' => ($wire['payment_confirmed'] ?? false) === true,
            'occurred_at' => isset($data['occurred_at']) ? $this->utc($data['occurred_at']) : null,
            'observed_at' => $this->utc($data['captured_at']),
        ];
        $trusted = $record['verification_status'] === ($query ? 'authenticated' : 'verified');

        return $record + [
            'body_encrypted' => $body, 'body_sha256' => hex2bin($data['body_sha256']),
            'delivery_hash' => hash('sha256', json_encode([$record, $data['body_sha256']], JSON_THROW_ON_ERROR)),
            'extraction_status' => $trusted && $record['gateway_reference'] !== null ? 'pending' : 'archived',
            'next_attempt_at' => $trusted && $record['gateway_reference'] !== null ? now('UTC') : null,
            'received_at' => now('UTC')->format('Y-m-d H:i:s.v'),
        ];
    }

    private function identifier(mixed $value, int $limit = 191): ?string
    {
        return is_string($value) && $value !== '' && strlen($value) <= $limit ? $value : null;
    }

    private function utc(string $timestamp): string
    {
        return CarbonImmutable::parse($timestamp, 'UTC')->utc()->format('Y-m-d H:i:s.v');
    }

    /** Receipt durability determines the ACK; a parsing/storage failure is retried independently. */
    private function attemptExtraction(int $id): void
    {
        try {
            $this->extract($id);
        } catch (Throwable $error) {
            GatewayWebhookReceipt::withoutGlobalScope(MerchantScope::class)->whereKey($id)
                ->where('extraction_status', 'pending')->update(['next_attempt_at' => now('UTC')->addMinutes(5)]);
            Log::warning('付款资料提取失败，将独立重试', ['receipt_id' => $id, 'error_type' => $error::class]);
        }
    }

    private function extract(int $id): void
    {
        DB::transaction(function () use ($id): void {
            $receipt = GatewayWebhookReceipt::withoutGlobalScope(MerchantScope::class)->lockForUpdate()->findOrFail($id);
            if ($receipt->extraction_status !== 'pending') {
                return;
            }
            $reference = $receipt->gateway_reference;
            $orders = Order::withoutGlobalScope(MerchantScope::class)->withTrashed()->where('payment_type', 'fiat')
                ->where(fn ($q) => $q->where('gateway_order_no', $reference)
                    ->orWhere(fn ($legacy) => $legacy->whereNull('gateway_order_no')->where('order_no', $reference)))
                ->limit(2)->get(['id', 'merchant_id']);
            if ($orders->isEmpty()) {
                $receipt->update(['next_attempt_at' => now('UTC')->addHour()]);

                return;
            }
            $order = null;
            if ($orders->count() === 1) {
                $candidate = $orders->first();
                // The receipt and snapshot foreign keys lock the merchant. Follow the ledger's merchant/order lock order.
                DB::table('merchants')->where('id', $candidate->merchant_id)->sharedLock()->first(['id']);
                $order = Order::forMerchant($candidate->merchant_id)->withTrashed()
                    ->whereKey($candidate->id)->lockForUpdate()->first();
            }
            if (! $order || $order->payment_type !== 'fiat' || $order->gatewayOrderReference() !== $reference
                || ! $this->matchesChannel($order, $receipt)) {
                $receipt->update(['extraction_status' => 'mismatch', 'next_attempt_at' => null]);

                return;
            }
            if (! $receipt->payment_confirmed) {
                $receipt->update($this->ownership($order) + ['extraction_status' => 'archived', 'next_attempt_at' => null]);

                return;
            }
            if ($order->paid_at === null || blank($order->transaction_id)) {
                $receipt->update(['next_attempt_at' => now('UTC')->addMinutes(5)]);

                return;
            }

            $body = json_decode($receipt->body_encrypted, true);
            $fields = is_array($body) && $receipt->provider_order_id !== null && $order->transaction_id === $receipt->provider_transaction_id
                ? $this->mapper->extract($receipt, $body) : null;
            if ($fields === null) {
                $receipt->update(['extraction_status' => 'mismatch', 'next_attempt_at' => null]);

                return;
            }

            $receipt->fill($this->ownership($order));
            if ($fields['field_sources'] !== []) {
                PaymentPayerSnapshot::create($fields + $this->ownership($order) + $receipt->only([
                    'provider', 'provider_account_key', 'livemode', 'gateway_reference', 'provider_transaction_id',
                    'provider_order_id', 'observed_at',
                ]) + [
                    'receipt_id' => $receipt->id, 'parser_version' => 1,
                    'paid_at' => $order->paid_at->copy()->utc()->format('Y-m-d H:i:s.v'),
                ]);
            }
            $receipt->update(['extraction_status' => $fields['field_sources'] === [] ? 'no_fields' : 'extracted', 'next_attempt_at' => null]);
        }, 3);
    }

    private function matchesChannel(Order $order, GatewayWebhookReceipt $receipt): bool
    {
        $method = $order->paymentMethodConfig();
        if (! $method || ($order->payment_method_id && $order->payment_method_id !== $method->id)
            || ($method->merchant_id !== null && $method->merchant_id !== $order->merchant_id)) {
            return false;
        }

        $tag = $method->configMap?->payment_config_tag;
        $family = in_array($tag, ['paypal_rest', 'paypal_js'], true) ? 'paypal' : $tag;
        if ($receipt->gateway_method !== $tag || $receipt->provider !== $family || $receipt->livemode === null) {
            return false;
        }

        // Platform-generated registration keys include the channel ID. Legacy/manual keys are opaque.
        if (preg_match('/^config:pm_[0-9]+_/', (string) $receipt->provider_account_key)
            && $receipt->provider_account_key !== 'config:pm_'.$method->id.'_'.$tag) {
            return false;
        }

        // The order's stored payment link identifies the site actually used, even after an administrator edits the channel.
        if (filled($order->pay_url)) {
            $expectedPath = rtrim((string) parse_url($receipt->source_site, PHP_URL_PATH), '/').'/payment/'.rawurlencode($receipt->gateway_reference);
            $parts = parse_url($order->pay_url);
            $site = parse_url($receipt->source_site);
            if (! is_array($parts) || strtolower($parts['scheme'] ?? '') !== $site['scheme']
                || strtolower($parts['host'] ?? '') !== $site['host'] || ($parts['port'] ?? 443) !== ($site['port'] ?? 443)
                || ($parts['path'] ?? '') !== $expectedPath) {
                return false;
            }
        } else {
            try {
                if ($this->sites->normalizeDomain((string) $method->domain) !== $receipt->source_site) {
                    return false;
                }
            } catch (ValidationException) {
                return false;
            }
        }

        return $this->matchesEnvironment($method, $order, $receipt);
    }

    private function matchesEnvironment(PaymentMethod $method, Order $order, GatewayWebhookReceipt $receipt): bool
    {
        $previous = GatewayWebhookReceipt::withoutGlobalScope(MerchantScope::class)
            ->where('merchant_id', $order->merchant_id)->where('order_id', $order->id)
            ->where('payment_method_id', $method->id)->where('provider', $receipt->provider)
            ->where('provider_transaction_id', $order->transaction_id)
            ->whereIn('extraction_status', ['extracted', 'no_fields'])
            ->orderBy('id')->sharedLock()->first(['livemode', 'provider_order_id']);
        if ($previous !== null) {
            return $previous->livemode === $receipt->livemode
                && (! $receipt->payment_confirmed || $previous->provider_order_id === $receipt->provider_order_id);
        }

        // The payment site authenticates the winning transaction with its frozen credentials.
        // Current channel settings may describe a later configuration than the order's original payment URL.
        if ($receipt->payment_confirmed && filled($order->pay_url) && $order->payment_method_id === $method->id
            && $method->updated_at?->greaterThan($order->created_at)) {
            return true;
        }

        $config = $method->config ?? [];
        $mode = strtolower(trim((string) ($config['mode'] ?? $config['env'] ?? '')));
        if ($mode !== '') {
            return in_array($mode, ['live', 'test', 'sandbox'], true) && ($mode === 'live') === $receipt->livemode;
        }
        if ($receipt->provider === 'stripe') {
            foreach (['secret_key', 'publishable_key'] as $key) {
                if (preg_match('/^(?:sk|rk|pk)_(live|test)_/', (string) ($config[$key] ?? ''), $match)) {
                    return ($match[1] === 'live') === $receipt->livemode;
                }
            }
        }

        // Without a local mode hint, the verified source supplies the mode. Stripe payloads are checked again in the mapper.
        return true;
    }

    /** @return array{merchant_id:int,order_id:int,payment_method_id:int} */
    private function ownership(Order $order): array
    {
        return ['merchant_id' => $order->merchant_id, 'order_id' => $order->id,
            'payment_method_id' => $order->payment_method_id ?? $order->paymentMethodConfig()->id];
    }
}
