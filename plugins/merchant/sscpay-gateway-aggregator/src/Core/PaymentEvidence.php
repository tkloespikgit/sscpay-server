<?php

namespace PaymentGatewayAggregator\Core;

use PaymentGatewayAggregator\Gateways\StripeGateway;
use PaymentGatewayAggregator\Helpers\SiteCipher;

if (!defined('ABSPATH')) { exit; }

/** Each provider HTTP delivery has its own encrypted envelope, including unassociated requests. */
final class PaymentEvidence
{
    private array $packet;
    private ?string $queryKey = null;
    private ?array $candidate = null;
    private bool $staged = false;
    private bool $retryMatch = false;
    private int $quarantineClass = 1;

    const LARGE_BODY_BYTES = 1048576;
    const LARGE_UNVERIFIED_WINDOW = 2;
    const UNVERIFIED_WINDOW = 120;

    private function __construct(string $provider, string $source, string $rawBody)
    {
        $this->packet = [
            'delivery_id' => wp_generate_uuid4(),
            'source' => $source,
            'provider' => $provider,
            'captured_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'occurred_at' => null,
            'verification' => 'unverified',
            's_order_id' => null,
            'payment_method' => null,
            'provider_account_key' => null,
            'provider_order_id' => null,
            'transaction_id' => null,
            'payment_confirmed' => false,
            'livemode' => null,
            'event_id' => null,
            'event_type' => null,
            'api_version' => null,
            'lookup_component' => null,
            'request_method' => null,
            'request_path' => null,
            'headers' => [],
            'raw_body_base64' => base64_encode($rawBody),
            'body_sha256' => hash('sha256', $rawBody),
        ];
    }

    public static function supports(string $method): bool
    {
        return in_array($method, ['stripe', 'paypal', 'paypal_rest', 'paypal_js'], true);
    }

    /** Exclude unsigned internet probes before allocating an encrypted inbox entry. */
    public static function looksLikeDelivery(string $method, array $headers): bool
    {
        if ($method === 'stripe') {
            return preg_match('/(?:^|,)\s*t=\d+(?=,|$)/', $headers['stripe-signature'] ?? '') === 1
                && preg_match('/(?:^|,)\s*v1=[a-fA-F0-9]{64}(?=,|$)/', $headers['stripe-signature'] ?? '') === 1;
        }
        return self::supports($method) && !empty($headers['paypal-transmission-id']) && !empty($headers['paypal-transmission-sig']);
    }

    /** Preserve provider headers only. The invocation URL may contain query credentials. */
    public static function safeHeaders(string $provider, array $headers): array
    {
        $names = $provider === 'stripe'
            ? ['stripe-signature']
            : ['paypal-auth-algo', 'paypal-cert-url', 'paypal-transmission-id', 'paypal-transmission-sig', 'paypal-transmission-time'];
        $names[] = 'content-type';
        return array_intersect_key($headers, array_flip($names));
    }

    public static function receive(string $method, string $body, array $headers, string $path): self
    {
        $provider = $method === 'stripe' ? 'stripe' : 'paypal';
        $receipt = new self($provider, 'webhook', $body);
        $data = json_decode($body, true);
        $data = is_array($data) ? $data : [];
        $receipt->packet['event_id'] = self::stringValue($data['id'] ?? null);
        $receipt->packet['event_type'] = self::stringValue($data[$provider === 'stripe' ? 'type' : 'event_type'] ?? null);
        $receipt->packet['api_version'] = self::stringValue($data[$provider === 'stripe' ? 'api_version' : 'event_version'] ?? null);
        $receipt->packet['request_method'] = 'POST';
        $receipt->packet['request_path'] = explode('?', $path, 2)[0];
        $receipt->packet['headers'] = self::safeHeaders($provider, $headers);
        if ($provider === 'stripe') {
            if (is_int($data['created'] ?? null) && $data['created'] > 0 && $data['created'] <= 253402300799) {
                $receipt->packet['occurred_at'] = gmdate('Y-m-d\TH:i:s\Z', $data['created']);
            }
            if (is_bool($data['livemode'] ?? null)) { $receipt->packet['livemode'] = $data['livemode']; }
        } elseif (is_string($data['create_time'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/D', $data['create_time'])) {
            $date = strtotime($data['create_time']);
            if ($date !== false) { $receipt->packet['occurred_at'] = gmdate('Y-m-d\TH:i:s\Z', $date); }
        }
        // Only a bounded number of plausible, unverified deliveries may reserve space before verification.
        // A verified delivery can always be written after processing, even when the public inbox is flooded.
        $receipt->quarantineClass = strlen($body) > self::LARGE_BODY_BYTES ? 2 : 1;
        if (self::hasStagingCapacity($receipt->quarantineClass)) {
            $receipt->insert('receiving');
            $receipt->staged = true;
        }
        return $receipt;
    }

    private static function hasStagingCapacity(int $class): bool
    {
        global $wpdb;
        $table = $wpdb->prefix . 'payment_evidence';
        $cutoff = gmdate('Y-m-d H:i:s', time() - 60);
        // The index scan stops at the threshold regardless of how large the archive becomes.
        $last = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} WHERE quarantined=%d AND created_at >= %s ORDER BY created_at,id LIMIT 1 OFFSET %d",
            $class, $cutoff, ($class === 2 ? self::LARGE_UNVERIFIED_WINDOW : self::UNVERIFIED_WINDOW) - 1));
        return !$wpdb->last_error && $last === null;
    }

    private static function stringValue($value): ?string
    {
        return is_string($value) && $value !== '' && strlen($value) <= 255 ? $value : null;
    }

    public function markVerified(): void
    {
        $this->packet['verification'] = 'verified';
    }

    public function markInvalid(): void
    {
        $this->packet['verification'] = 'invalid';
    }

    /** Allow the payment transaction to commit before requesting redelivery for an archive-only failure. */
    public function deferMatch(): void
    {
        $this->retryMatch = true;
    }

    /** Call only after the signed event was matched to an independently established payment reference. */
    public function associate(array $transaction, array $config, ?string $session, bool $confirmed = false): void
    {
        $live = $this->packet['provider'] === 'stripe'
            ? StripeGateway::evidenceLivemode($config)
            : PaymentBase::resolveMode($config) === PaymentBase::MODE_LIVE;
        if ($live !== null && $this->packet['livemode'] !== null && $live !== $this->packet['livemode']) { return; }
        $this->packet['livemode'] = $this->packet['livemode'] ?? $live;
        if ($this->packet['livemode'] === null) { return; }
        $this->packet['s_order_id'] = $transaction['s_order_id'];
        $this->packet['payment_method'] = $transaction['payment_method'];
        $this->packet['provider_order_id'] = $session;
        if (!empty($transaction['gateway_config_id'])) {
            try {
                $registered = GatewayConfigManager::findById($transaction['gateway_config_id']);
                if (!empty($registered['config_key'])) { $this->packet['provider_account_key'] = 'config:' . $registered['config_key']; }
            } catch (\Throwable $error) {
                // This optional label is independent of the authenticated receipt.
            }
        }
        $this->packet['payment_confirmed'] = $confirmed;
        $this->packet['transaction_id'] = $confirmed ? $transaction['transaction_id'] : null;
    }

    public function matchWebhook(array $transaction, array $config, string $externalRef, array $event): void
    {
        $matchedSession = $transaction['payment_intent'] ?? null;
        if ($externalRef !== $matchedSession && $externalRef !== ($transaction['transaction_id'] ?? null)) {
            $reference = PaymentSessionReferences::findReference($externalRef);
            if (!$reference || $reference['s_order_id'] !== $transaction['s_order_id']) { return; }
            $matchedSession = $reference['session_ref'];
        }
        if (!is_string($matchedSession) || $matchedSession === '') { return; }
        if (($event['event_status'] ?? null) !== 'paid') {
            $this->associate($transaction, $config, $matchedSession);
            return;
        }
        if (!is_string($event['transaction_id'] ?? null) || $event['transaction_id'] === ''
            || !isset($event['currency'], $event['amount_minor'])
            || !CurrencyManager::amountsMatch($transaction['amount'], $transaction['currency'], $event['amount_minor'], $event['currency'])) {
            return;
        }
        $this->candidate = [$transaction['s_order_id'], $matchedSession, $event['transaction_id'], $config];
    }

    public static function recordQuery(array $transaction, string $component, string $body, ?string $apiVersion = null): void
    {
        $provider = $transaction['payment_method'] === 'stripe' ? 'stripe' : 'paypal';
        $components = $provider === 'paypal' ? ['paypal_order'] : ['stripe_session', 'stripe_charge'];
        if (!self::supports($transaction['payment_method']) || empty($transaction['paid_at'])
            || empty($transaction['payment_intent']) || empty($transaction['transaction_id'])
            || !in_array($component, $components, true)) {
            throw new \UnexpectedValueException('补查证据缺少已收款身份');
        }
        $receipt = new self($provider, 'query', $body);
        $receipt->packet['verification'] = 'authenticated';
        $receipt->packet['lookup_component'] = $component;
        $receipt->packet['api_version'] = $apiVersion;
        if ($provider === 'stripe') {
            $snapshot = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            $receipt->packet['livemode'] = is_bool($snapshot['livemode'] ?? null) ? $snapshot['livemode'] : null;
        }
        $receipt->associate($transaction, TransactionManager::decryptGatewayConfig($transaction), $transaction['payment_intent'], true);
        if (!$receipt->packet['payment_confirmed']) { throw new \UnexpectedValueException('渠道补查环境不匹配'); }
        $receipt->queryKey = hash('sha256', implode("\0", [$transaction['s_order_id'], $transaction['payment_intent'], $transaction['transaction_id'], $component]));
        $receipt->insert('ready');
    }

    private function seal(): string
    {
        return SiteCipher::encrypt(json_encode($this->packet, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    private function insert(string $state): void
    {
        global $wpdb;
        $table = $wpdb->prefix . 'payment_evidence';
        $available = gmdate('Y-m-d H:i:s', time() + ($state === 'receiving' ? 3600 : 0));
        $uuid = $this->packet['delivery_id'];
        $body = $this->seal();
        if ($this->queryKey !== null) {
            $ok = $wpdb->query($wpdb->prepare("INSERT INTO {$table} (delivery_id,query_key,envelope,quarantined,state,available_at,created_at)
                VALUES (%s,%s,%s,0,%s,%s,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE id=id", $uuid, $this->queryKey, $body, $state, $available));
        } else {
            $ok = $wpdb->insert($table, ['delivery_id' => $uuid, 'envelope' => $body, 'state' => $state,
                'quarantined' => $this->packet['verification'] === 'verified' ? 0 : $this->quarantineClass,
                'available_at' => $available, 'created_at' => gmdate('Y-m-d H:i:s')]);
        }
        if ($ok === false) { throw new \RuntimeException('付款证据保存失败'); }
    }

    public function finish(bool $processed): bool
    {
        global $wpdb;
        // The PSP may deliver the same success after the browser confirmed it, or another attempt may have won.
        // Resolve only after the payment handler commits, never from the event's claimed order metadata alone.
        if ($processed && $this->candidate !== null) {
            list($order, $session, $reference, $config) = $this->candidate;
            $winner = TransactionManager::findBySOrderId($order);
            if ($winner && !empty($winner['paid_at']) && $winner['payment_intent'] === $session && $winner['transaction_id'] === $reference) {
                $this->associate($winner, $config, $session, true);
            }
        }
        if (!$this->staged) {
            if ($this->packet['verification'] !== 'verified') { return false; }
            $this->insert('ready');
            return !$this->retryMatch;
        }
        $written = $wpdb->update($wpdb->prefix . 'payment_evidence', [
            'envelope' => $this->seal(), 'quarantined' => $this->packet['verification'] === 'verified' ? 0 : $this->quarantineClass,
            'state' => 'ready', 'available_at' => gmdate('Y-m-d H:i:s'),
        ], ['delivery_id' => $this->packet['delivery_id'], 'state' => 'receiving']);
        if ($written !== 1) { throw new \RuntimeException('付款证据处理结果保存失败'); }
        return !$this->retryMatch;
    }

    /** Lease before decrypting. An unreadable packet backs off so later receipts remain deliverable. */
    public static function claim(int $limit): array
    {
        global $wpdb;
        $table = $wpdb->prefix . 'payment_evidence';
        $ids = $wpdb->get_col($wpdb->prepare("SELECT id FROM {$table} WHERE state IN ('ready','leased','receiving')
            AND available_at <= UTC_TIMESTAMP() ORDER BY available_at,id LIMIT %d", $limit));
        if ($wpdb->last_error) { throw new \RuntimeException('付款证据列表读取失败'); }
        $deliveries = [];
        $deliveredBytes = 0;
        foreach ($ids ?: [] as $id) {
            $leased = $wpdb->query($wpdb->prepare("UPDATE {$table} SET state='leased',available_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 5 MINUTE)
                WHERE id=%d AND state IN ('ready','leased','receiving') AND available_at <= UTC_TIMESTAMP()", $id));
            if ($leased === false) { throw new \RuntimeException('付款证据领取失败'); }
            if (!$leased) { continue; }
            $sealed = $wpdb->get_var($wpdb->prepare("SELECT envelope FROM {$table} WHERE id=%d AND state='leased'", $id));
            if ($wpdb->last_error) { throw new \RuntimeException('付款证据读取失败'); }
            if ($sealed === null) { continue; }
            try {
                $packet = json_decode(SiteCipher::decrypt($sealed), true, 512, JSON_THROW_ON_ERROR);
                $deliveries[] = $packet;
                $deliveredBytes += strlen($packet['raw_body_base64']);
                if ($deliveredBytes >= 4194304) { break; }
            } catch (\Throwable $error) {
                LogManager::error(LogManager::SYSTEM_ORDER_ID, '付款证据暂时无法解密，请核对站点密钥', ['response_data' => ['receipt_id' => (int) $id]]);
            }
        }
        return $deliveries;
    }

    /** Acknowledgements are repeatable. Keep only the identifiers necessary for deduplication. */
    public static function acknowledge(array $ids): int
    {
        global $wpdb;
        $table = $wpdb->prefix . 'payment_evidence';
        $parameters = implode(',', array_fill(0, count($ids), '%s'));
        $count = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE delivery_id IN ({$parameters}) AND state IN ('leased','acked')", ...$ids));
        if ($wpdb->last_error || (int) $count !== count($ids)) { throw new \UnexpectedValueException('付款证据确认包含未知或未领取的编号'); }
        if ($wpdb->query($wpdb->prepare("UPDATE {$table} SET state='acked',envelope=NULL WHERE delivery_id IN ({$parameters}) AND state='leased'", ...$ids)) === false) {
            throw new \RuntimeException('付款证据确认失败');
        }
        return count($ids);
    }
}
