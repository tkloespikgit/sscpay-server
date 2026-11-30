<?php

namespace App\Services;

use App\Models\GatewayWebhookReceipt;

/** Extract only transaction-scoped identity values. The complete source remains in the encrypted receipt. */
final class GatewayPayerSnapshotMapper
{
    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>|null Null indicates an unsupported or mismatched source object.
     */
    public function extract(GatewayWebhookReceipt $receipt, array $body): ?array
    {
        $webhook = $receipt->source_type === 'webhook';
        $prefix = '';
        $object = $body;
        $component = $receipt->lookup_component;
        if ($webhook) {
            $eventType = $receipt->provider === 'stripe' ? ($body['type'] ?? null) : ($body['event_type'] ?? null);
            if ($receipt->provider_event_id !== ($body['id'] ?? null) || $receipt->event_type !== $eventType) {
                return null;
            }
            $component = match ($eventType) {
                'PAYMENT.CAPTURE.COMPLETED' => 'paypal_capture',
                'checkout.session.completed', 'checkout.session.async_payment_succeeded' => 'stripe_session',
                'payment_intent.succeeded' => 'stripe_intent',
                'charge.succeeded' => 'stripe_charge',
                default => null,
            };
            $prefix = $receipt->provider === 'stripe' ? 'data.object.' : 'resource.';
            $object = data_get($body, rtrim($prefix, '.'));
        }
        if (! is_array($object)) {
            return null;
        }

        if ($receipt->provider === 'paypal') {
            return $this->paypal($receipt, $object, $component, $prefix);
        }

        if ($webhook && ($body['livemode'] ?? null) !== $receipt->livemode) {
            return null;
        }

        return $this->stripe($receipt, $object, $component, $prefix);
    }

    /** @param array<string,mixed> $object */
    private function paypal(GatewayWebhookReceipt $receipt, array $object, ?string $component, string $prefix): ?array
    {
        $links = $object['links'] ?? [];
        foreach (is_array($links) ? $links : [] as $link) {
            $host = is_string($link['href'] ?? null) ? strtolower((string) parse_url($link['href'], PHP_URL_HOST)) : '';
            $live = match ($host) {
                'api-m.paypal.com', 'api.paypal.com' => true,
                'api-m.sandbox.paypal.com', 'api.sandbox.paypal.com' => false,
                default => null,
            };
            if ($live !== null && $live !== $receipt->livemode) {
                return null;
            }
        }
        $paths = [
            'payer_account_id' => ['payment_source.paypal.account_id', 'payer.payer_id'],
            'payer_email' => ['payment_source.paypal.email_address', 'payer.email_address'],
            'payer_name' => ['payment_source.paypal.name', 'payer.name'],
            'payer_phone' => ['payment_source.paypal.phone_number.national_number', 'payer.phone.phone_number.national_number'],
            'payer_phone_type' => ['payment_source.paypal.phone_type', 'payer.phone.phone_type'],
            'payer_address' => ['payment_source.paypal.address', 'payer.address'],
        ];
        if ($component === 'paypal_order') {
            if (empty($receipt->provider_order_id) || ($object['id'] ?? null) !== $receipt->provider_order_id) {
                return null;
            }
            $unit = $this->capturedUnit($object, $receipt->provider_transaction_id);
            if ($unit === null) {
                return null;
            }
            $paths['shipping_address'] = ["purchase_units.{$unit}.shipping.address"];
            $paths['billing_name'] = ['payment_source.card.name'];
            $paths['billing_address'] = ['payment_source.card.billing_address'];
        } elseif ($component === 'paypal_capture') {
            if (($object['id'] ?? null) !== $receipt->provider_transaction_id
                || (isset($object['status']) && $object['status'] !== 'COMPLETED')
                || (isset($object['supplementary_data']['related_ids']['order_id']) && $receipt->provider_order_id
                    && $object['supplementary_data']['related_ids']['order_id'] !== $receipt->provider_order_id)) {
                return null;
            }
        } else {
            return null;
        }

        return $this->fields($object, $paths, $prefix);
    }

    /** @param array<string,mixed> $order */
    private function capturedUnit(array $order, string $transactionId): ?int
    {
        $units = $order['purchase_units'] ?? null;
        if (! is_array($units)) {
            return null;
        }

        foreach ($units as $index => $unit) {
            $captures = $unit['payments']['captures'] ?? null;
            if (! is_array($captures)) {
                continue;
            }
            foreach ($captures as $capture) {
                if (is_int($index) && ($capture['id'] ?? null) === $transactionId
                    && in_array($capture['status'] ?? null, ['COMPLETED', 'PARTIALLY_REFUNDED', 'REFUNDED'], true)) {
                    return $index;
                }
            }
        }

        return null;
    }

    /** @param array<string,mixed> $object */
    private function stripe(GatewayWebhookReceipt $receipt, array $object, ?string $component, string $prefix): ?array
    {
        if (($object['livemode'] ?? null) !== $receipt->livemode) {
            return null;
        }
        if (preg_match('/^cs_(live|test)_/', (string) $receipt->provider_order_id, $sessionMode)
            && ($sessionMode[1] === 'live') !== $receipt->livemode) {
            return null;
        }
        $paths = ['provider_customer_id' => ['customer.id', 'customer']];
        switch ($component) {
            case 'stripe_intent':
                if (($object['object'] ?? null) !== 'payment_intent' || ($object['id'] ?? null) !== $receipt->provider_transaction_id
                    || ($object['status'] ?? null) !== 'succeeded') {
                    return null;
                }
                $paths['provider_charge_id'] = ['latest_charge.id', 'latest_charge'];
                break;
            case 'stripe_session':
                if (($object['object'] ?? null) !== 'checkout.session' || ! $receipt->provider_order_id
                    || ($object['id'] ?? null) !== $receipt->provider_order_id || ($object['payment_status'] ?? null) !== 'paid'
                    || self::stripeId($object['payment_intent'] ?? null) !== $receipt->provider_transaction_id) {
                    return null;
                }
                $paths += [
                    'checkout_email' => ['customer_details.email'],
                    'payer_name' => ['customer_details.name'],
                    'payer_phone' => ['customer_details.phone'],
                    'billing_address' => ['customer_details.address'],
                    'shipping_address' => ['collected_information.shipping_details.address', 'shipping_details.address'],
                ];
                break;
            case 'stripe_charge':
                if (($object['object'] ?? null) !== 'charge' || ! is_string($object['id'] ?? null)
                    || ($object['paid'] ?? null) !== true || ($object['captured'] ?? null) !== true || ($object['status'] ?? null) !== 'succeeded'
                    || self::stripeId($object['payment_intent'] ?? null) !== $receipt->provider_transaction_id) {
                    return null;
                }
                $paths += [
                    'provider_charge_id' => ['id'],
                    'card_fingerprint' => ['payment_method_details.card.fingerprint'],
                    'billing_email' => ['billing_details.email'],
                    'billing_name' => ['billing_details.name'],
                    'billing_phone' => ['billing_details.phone'],
                    'billing_address' => ['billing_details.address'],
                ];
                break;
            default:
                return null;
        }

        return $this->fields($object, $paths, $prefix);
    }

    private static function stripeId(mixed $value): ?string
    {
        $id = is_array($value) ? ($value['id'] ?? null) : $value;

        return is_string($id) ? $id : null;
    }

    /**
     * @param  array<string,mixed>  $object
     * @param  array<string,list<string>>  $paths
     * @return array<string,mixed>
     */
    private function fields(array $object, array $paths, string $prefix): array
    {
        $fields = ['field_sources' => []];
        foreach ($paths as $column => $candidates) {
            foreach ($candidates as $path) {
                $value = data_get($object, $path);
                if ($column === 'payer_name' && is_array($value)) {
                    $value = $value['full_name'] ?? implode(' ', array_filter([
                        $value['given_name'] ?? null, $value['surname'] ?? null,
                    ], 'is_string'));
                }

                if (str_ends_with($column, '_address')) {
                    if (! is_array($value) || $value === [] || array_is_list($value)
                        || ! array_filter($value, static fn ($part): bool => $part !== null && $part !== '')) {
                        continue;
                    }
                } elseif (! is_string($value) || trim($value) === '') {
                    continue;
                }
                $fields[$column] = $value;
                $fields['field_sources'][$column] = $prefix.$path;
                break;
            }
        }

        return $fields;
    }
}
