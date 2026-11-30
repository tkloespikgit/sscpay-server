<?php

namespace PaymentGatewayAggregator\Core;

if (!defined('ABSPATH')) { exit; }

/** Authenticated post-payment lookups have their own leases and never write payment state. */
final class PaymentEvidenceLookup
{
    public const CONTINUATION_HOOK = 'pga_continue_payment_evidence_lookups';
    private const RUN_SECONDS = 12;
    private const RECOVERY_SECONDS = 2;
    private const MAX_LOOKUPS = 5;

    public static function schedule(array $transaction, bool $scheduleWorker = true): void
    {
        global $wpdb;
        $enabledAt = get_option('pga_evidence_enabled_at', '');
        if (!$enabledAt || empty($transaction['paid_at']) || $transaction['paid_at'] < $enabledAt
            || !in_array($transaction['payment_method'], ['stripe', 'paypal_js', 'paypal_rest'], true)) {
            return;
        }
        $table = $wpdb->prefix . 'payment_evidence_lookups';
        $saved = $wpdb->query($wpdb->prepare(
            "INSERT INTO {$table} (s_order_id, session_ref, payment_reference, status, attempt_count, next_attempt_at, created_at, updated_at)
             VALUES (%s, %s, NULLIF(%s,''), 'pending', 0, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE id=id",
            $transaction['s_order_id'], $transaction['payment_intent'] ?? '', $transaction['transaction_id'] ?? ''
        ));
        if ($saved === false) {
            throw new \RuntimeException('付款资料补查任务保存失败');
        }
        if ($saved === 1 && $scheduleWorker) { self::scheduleContinuation(); }
    }

    /** Only enqueue a local cron event here. Provider HTTP belongs to the worker. */
    private static function scheduleContinuation(): void
    {
        if (!wp_next_scheduled(self::CONTINUATION_HOOK)) {
            wp_schedule_single_event(time() + 15, self::CONTINUATION_HOOK);
        }
    }

    public static function continueDue(): void
    {
        self::run(false);
    }

    public static function processDue(): void
    {
        self::run(true);
    }

    private static function run(bool $recoverMissed): void
    {
        global $wpdb;
        try {
            if (!get_option('pga_evidence_enabled_at', '')) { return; }
            $started = microtime(true);
            $deadline = $started + self::RUN_SECONDS;
            if ($recoverMissed) {
                try {
                    self::recoverMissedPayments($started + self::RECOVERY_SECONDS);
                } catch (\Throwable $failure) {
                    error_log('付款资料补查暂未完成遗漏任务扫描');
                }
            }
            $table = $wpdb->prefix . 'payment_evidence_lookups';
            $jobs = $wpdb->get_results("SELECT * FROM {$table} WHERE status='pending' AND next_attempt_at<=UTC_TIMESTAMP()
                ORDER BY next_attempt_at,id LIMIT " . self::MAX_LOOKUPS, ARRAY_A);
            if (!empty($wpdb->last_error)) { throw new \RuntimeException('付款资料补查任务读取失败'); }
            foreach ($jobs ?: [] as $index => $job) {
                if ($index > 0 && microtime(true) >= $deadline) { break; }
                self::process($job, $deadline);
            }
            if ($jobs && $wpdb->get_var("SELECT id FROM {$table} WHERE status='pending' AND next_attempt_at<=UTC_TIMESTAMP() LIMIT 1")) {
                self::scheduleContinuation();
            }
        } catch (\Throwable $failure) {
            // Do not use the database logger or allow a failure here to abort unrelated WP-Cron actions.
            error_log('付款资料补查暂时不可用，等待下次调度');
        }
    }

    /** Prioritize recent paid rows. A separate bounded sweep catches outages and late commits. */
    private static function recoverMissedPayments(float $deadline): void
    {
        global $wpdb;
        $enabledAt = get_option('pga_evidence_enabled_at');
        $recentFrom = max($enabledAt, gmdate('Y-m-d H:i:s', time() - 600));
        $select = "SELECT t.id,t.s_order_id,t.status,t.paid_at,t.payment_method,t.payment_intent,t.transaction_id,l.id AS lookup_id
            FROM {$wpdb->prefix}payment_transactions t
            LEFT JOIN {$wpdb->prefix}payment_evidence_lookups l ON l.s_order_id=t.s_order_id
            WHERE t.payment_method IN ('stripe','paypal_js','paypal_rest')";
        $recent = $wpdb->get_results($wpdb->prepare(
            $select." AND t.paid_at>=%s AND l.id IS NULL ORDER BY t.paid_at,t.id LIMIT 50", $recentFrom
        ), ARRAY_A);
        if (!empty($wpdb->last_error)) { throw new \RuntimeException('近期收款补查任务读取失败'); }
        foreach ($recent ?: [] as $row) {
            if (microtime(true) >= $deadline) { return; }
            self::recover($row);
        }
        if (microtime(true) >= $deadline) { return; }

        $cursor = get_option('pga_evidence_recovery_cursor', []);
        $since = max($enabledAt, $cursor['paid_at'] ?? $enabledAt);
        $rows = $wpdb->get_results($wpdb->prepare(
            $select." AND t.paid_at>=%s AND t.paid_at<%s AND (t.paid_at>%s OR t.id>%d)
             ORDER BY t.paid_at,t.id LIMIT 500", $since, $recentFrom, $since, (int) ($cursor['id'] ?? 0)
        ), ARRAY_A);
        if (!empty($wpdb->last_error)) { throw new \RuntimeException('历史收款补查任务读取失败'); }
        $last = null;
        $interrupted = false;
        foreach ($rows ?: [] as $row) {
            if (microtime(true) >= $deadline) { $interrupted = true; break; }
            if ($row['lookup_id'] === null) { self::recover($row); }
            $last = $row;
        }

        $rescanAt = (int) ($cursor['rescan_at'] ?? (time() + 86400));
        if ($interrupted || count($rows ?: []) === 500) {
            if ($last === null) { return; }
            $next = ['paid_at' => $last['paid_at'], 'id' => (int) $last['id'], 'rescan_at' => $rescanAt];
        } elseif (time() >= $rescanAt) {
            $next = ['paid_at' => $enabledAt, 'id' => 0, 'rescan_at' => time() + 86400];
        } else {
            $next = ['paid_at' => $recentFrom, 'id' => 0, 'rescan_at' => $rescanAt];
        }
        if ($next !== $cursor) { update_option('pga_evidence_recovery_cursor', $next, false); }
    }

    private static function recover(array $transaction): void
    {
        global $wpdb;
        // Use the original paid callback to recover the winning capture/PI after a dispute.
        $payloads = $wpdb->get_col($wpdb->prepare(
            "SELECT payload FROM {$wpdb->prefix}payment_callback_queue WHERE s_order_id=%s AND event_type='payment_status' ORDER BY id",
            $transaction['s_order_id']
        ));
        if (!empty($wpdb->last_error)) { throw new \RuntimeException('原始收款引用读取失败'); }
        if ($transaction['status'] !== TransactionStateMachine::PAID) { $transaction['transaction_id'] = ''; }
        foreach ($payloads ?: [] as $payload) {
            $paid = json_decode($payload, true);
            if (($paid['status'] ?? null) !== 'paid' || ($paid['s_order_id'] ?? null) !== $transaction['s_order_id']
                || ($paid['paid_at'] ?? null) !== $transaction['paid_at']
                || ($paid['payment_method'] ?? null) !== $transaction['payment_method']) { continue; }
            $transaction['transaction_id'] = $paid['transaction_id'] ?? '';
            $reference = PaymentSessionReferences::findReference($transaction['transaction_id']);
            if ($reference && $reference['s_order_id'] === $transaction['s_order_id']) {
                $transaction['payment_intent'] = $reference['session_ref'];
            }
            break;
        }
        self::schedule($transaction, false);
    }

    private static function process(array $job, float $deadline): void
    {
        global $wpdb;
        $table = $wpdb->prefix . 'payment_evidence_lookups';
        $attempt = (int) $job['attempt_count'] + 1;
        $claimed = $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET attempt_count=%d, next_attempt_at=DATE_ADD(UTC_TIMESTAMP(), INTERVAL 10 MINUTE), updated_at=UTC_TIMESTAMP()
             WHERE id=%d AND status='pending' AND attempt_count=%d AND next_attempt_at<=UTC_TIMESTAMP()",
            $attempt, $job['id'], $job['attempt_count']
        ));
        if ($claimed === false) { throw new \RuntimeException('付款资料补查任务领取失败'); }
        if (!$claimed) { return; }

        $claim = ['id' => $job['id'], 'attempt_count' => $attempt, 'status' => 'pending'];
        try {
            $transaction = TransactionManager::findBySOrderId($job['s_order_id']);
            if (!$transaction || empty($transaction['paid_at']) || $transaction['s_order_id'] !== $job['s_order_id']) {
                throw new \UnexpectedValueException('补查任务没有匹配的已付订单');
            }
            $sessionId = $job['session_ref'];
            if ($sessionId === '' && !empty($job['payment_reference'])) {
                $reference = PaymentSessionReferences::findReference($job['payment_reference']);
                if ($reference && $reference['s_order_id'] === $job['s_order_id']) { $sessionId = $reference['session_ref']; }
            }
            if ($sessionId === '') { throw new \UnexpectedValueException('缺少首笔收款的渠道订单号'); }
            $transaction['payment_intent'] = $sessionId;
            $transaction['transaction_id'] = $job['payment_reference'] ?? '';
            $transaction['_evidence_session_archived'] = (bool) $job['session_archived'];
            $config = TransactionManager::decryptGatewayConfig($transaction);
            $gateway = GatewayFactory::create($transaction['payment_method'], $config);
            $changes = ['status' => 'complete', 'last_error' => null];
            foreach ($gateway->queryPaymentEvidence($transaction) as $component => $snapshot) {
                $transaction['transaction_id'] = $snapshot['transaction_id'];
                PaymentEvidence::recordQuery($transaction, $component, $snapshot['raw_body'], $snapshot['api_version'] ?? null);
                if ($component === 'stripe_session') {
                    $saved = $wpdb->update($table, ['session_archived' => 1, 'payment_reference' => $snapshot['transaction_id']], $claim);
                    if ($saved === false) { throw new \RuntimeException('Stripe Session补查进度写入失败'); }
                    if ($saved === 0) { return; }
                    if (microtime(true) >= $deadline) {
                        $changes = ['last_error' => null, 'next_attempt_at' => gmdate('Y-m-d H:i:s')];
                        break;
                    }
                }
            }
        } catch (\Throwable $error) {
            // SDK/HTTP exception messages may contain the complete provider response.
            $delay = min(21600, 60 * (2 ** min(9, $attempt - 1)));
            $changes = ['last_error' => $error instanceof \UnexpectedValueException ? 'identity_unconfirmed' : 'lookup_failed',
                'next_attempt_at' => gmdate('Y-m-d H:i:s', time() + $delay)];
        }
        $changes['updated_at'] = gmdate('Y-m-d H:i:s');
        if ($wpdb->update($table, $changes, $claim) === false) {
            throw new \RuntimeException('付款资料补查任务结果写入失败');
        }
    }
}
