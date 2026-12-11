<?php
/** Real gateway signature, refund inbox, records and queue over an isolated in-memory SQL database. */
if (PHP_SAPI !== 'cli') { exit(1); }
define('ABSPATH', dirname(__DIR__) . '/');
define('ARRAY_A', 'ARRAY_A');
define('PGA_ENCRYPTION_KEY', base64_encode(random_bytes(32)));
function wp_generate_uuid4() { static $id = 0; return sprintf('20000000-0000-4000-b000-%012d', ++$id); }
function wp_json_encode($value) { return json_encode($value); }
function current_time($format, $gmt = false) { return gmdate('Y-m-d H:i:s'); }
function wp_next_scheduled($hook) { return true; }
function spawn_cron() {}
function sanitize_text_field($value) { return $value; }
function wp_unslash($value) { return $value; }
function get_option($key, $default = false) { return $key === 'pga_db_version' ? ($GLOBALS['refundSchemaVersion'] ?? '1.7.0') : $default; }
function get_transient($key) { return 'fixture-token'; }
function is_wp_error($response) { return false; }
function wp_remote_retrieve_response_code($response) { return 200; }
function wp_remote_retrieve_body($response) { return $response['body']; }
function wp_remote_post($url, $options) { return ($GLOBALS['paypalVerification'])($url, $options); }

use PaymentGatewayAggregator\Core\ConfigEncryptor;
use PaymentGatewayAggregator\Core\PaymentEvidence;
use PaymentGatewayAggregator\Core\RefundInbox;
use PaymentGatewayAggregator\Core\RefundRecords;
use PaymentGatewayAggregator\Core\WebhookRouter;
require dirname(__DIR__) . '/vendor/autoload.php';

/** Only the provider's upstream HTTP boundary is faked. Signatures, parsing, persistence and queues run normally. */
final class FixtureStripeGateway extends \PaymentGatewayAggregator\Gateways\StripeGateway
{
    public static $items = [];
    public static $queries = 0;
    public static $fail = false;
    public static $onQuery;
    protected function refundClient()
    {
        return (object) ['refunds' => new class {
            public function all(array $options, array $context)
            {
                FixtureStripeGateway::$queries++;
                if (FixtureStripeGateway::$onQuery) { (FixtureStripeGateway::$onQuery)(); }
                if (FixtureStripeGateway::$fail) { throw new RuntimeException('Offline'); }
                $rows = array_values(array_filter(FixtureStripeGateway::$items, static function ($row) use ($options) {
                    $field = isset($options['charge']) ? 'charge' : 'payment_intent';
                    return $row[$field] === $options[$field];
                }));
                return new class($rows) {
                    private $rows;
                    public function __construct($rows) { $this->rows = $rows; }
                    public function toArray() { return ['data' => $this->rows, 'has_more' => false]; }
                };
            }
        }];
    }
    public function findCheckoutSessionForPaymentIntent($piId, ?string $account = null): ?string { return null; }
}
final class FixtureAntomGateway extends \PaymentGatewayAggregator\Gateways\AntomGateway
{
    public static $list = [];
    public static $queries = [];
    public function queryRefunds(array $transaction): array
    {
        self::$queries[] = $transaction['s_order_id'];
        return ['kind' => 'succeeded', 'refunds' => self::$list[$transaction['s_order_id']] ?? [], 'evidence' => []];
    }
}
$gateways = new ReflectionProperty(\PaymentGatewayAggregator\Core\GatewayFactory::class, 'map');
$gateways->setAccessible(true);
$gateways->setValue(null, array_merge($gateways->getValue(), ['stripe' => FixtureStripeGateway::class, 'antom' => FixtureAntomGateway::class]));

require __DIR__ . '/PluginTestDatabase.php';
function sameRefund($wanted, $actual, $label)
{
    if ($wanted !== $actual) { throw new RuntimeException($label . ': ' . json_encode($actual)); }
}
function stripeRefundNotice($eventId, $refundId, $amount, $ref = 'pi_paid', $signed = true, $status = 'succeeded')
{
    $body = json_encode(['id' => $eventId, 'object' => 'event', 'type' => 'refund.updated', 'livemode' => false,
        'created' => 1780000000, 'data' => ['object' => ['object' => 'refund', 'id' => $refundId,
            'status' => $status, 'currency' => 'usd', 'payment_intent' => $ref, 'charge' => 'ch_order', 'amount' => $amount]]]);
    return signedRefundBody($body, $signed);
}
function signedRefundBody(string $body, bool $signed = true)
{
    $now = time();
    $signature = hash_hmac('sha256', $now . '.' . $body, $signed ? 'fixture_webhook' : 'wrong');
    $headers = ['stripe-signature' => "t={$now},v1={$signature}"];
    $receipt = PaymentEvidence::receive('stripe', $body, $headers, '/notify/stripe');
    $result = WebhookRouter::handle('stripe', $body, $headers, $receipt);
    $receipt->finish($result['http_status'] < 300);
    return $result;
}
$wpdb = new PluginTestDatabase([
    'payment_evidence' => 'id INTEGER PRIMARY KEY,delivery_id TEXT UNIQUE,query_key TEXT UNIQUE,envelope TEXT,quarantined INTEGER DEFAULT 1,state TEXT,available_at TEXT,created_at TEXT',
    'payment_transactions' => 'id INTEGER PRIMARY KEY, s_order_id TEXT, payment_method TEXT, amount TEXT, currency TEXT, paid_at TEXT, status TEXT, payment_intent TEXT, transaction_id TEXT, gateway_config TEXT, gateway_config_id INTEGER, updated_at TEXT',
    'payment_refund_inbox' => "id INTEGER PRIMARY KEY, receipt_key TEXT UNIQUE, failed_source TEXT, payment_method TEXT, config_source TEXT, config_id INTEGER, config_hash TEXT, s_order_id TEXT, verified_body TEXT, status TEXT, attempts INTEGER DEFAULT 0, lookup_cursor INTEGER DEFAULT 0, next_attempt_at TEXT, created_at TEXT,last_error TEXT DEFAULT ''",
    'payment_refunds' => 'id INTEGER PRIMARY KEY, refund_key TEXT UNIQUE, source_hash TEXT UNIQUE, amount NUMERIC, s_order_id TEXT, payload TEXT',
    'payment_callback_queue' => 'id INTEGER PRIMARY KEY, s_order_id TEXT, event_type TEXT, payload TEXT, retry_count INTEGER, max_retries INTEGER, next_retry_at TEXT, status TEXT, created_at TEXT, updated_at TEXT',
    'payment_gateway_configs' => 'id INTEGER PRIMARY KEY, payment_method TEXT, config_encrypted TEXT, status TEXT',
    'payment_session_references' => 'id INTEGER PRIMARY KEY, ref_hash TEXT',
    'payment_logs' => 'id INTEGER PRIMARY KEY, s_order_id TEXT, wp_order_id INTEGER, payment_method TEXT, level TEXT, message TEXT, request_data TEXT, response_data TEXT, callback_data TEXT, ip TEXT, user_agent TEXT, created_at TEXT'
]);
$config = ConfigEncryptor::encrypt(['mode' => 'sandbox', 'webhook_secret' => 'fixture_webhook']);
$wpdb->insert('test_payment_transactions', ['s_order_id' => 'S1', 'payment_method' => 'stripe', 'currency' => 'USD',
    'amount' => '100.00', 'status' => 'paid', 'paid_at' => gmdate('Y-m-d H:i:s'),
    'payment_intent' => 'cs_paid', 'transaction_id' => 'pi_paid', 'gateway_config' => $config]);
$refundSchemaVersion = '1.6.0';
sameRefund(503, stripeRefundNotice('evt_migrating', 're_one', 2000)['http_status'], 'Incomplete schema rejected before writes');
sameRefund([], $wpdb->get_col('SELECT id FROM test_payment_refund_inbox'), 'No receipt without transactional schema');
$refundSchemaVersion = '1.7.0';
sameRefund(400, stripeRefundNotice('evt_invalid', 're_one', 2000, 'pi_paid', false)['http_status'], 'Invalid signature');
sameRefund([], RefundRecords::forOrder('S1'), 'Rejected refund has no effect');
sameRefund(200, stripeRefundNotice('evt_one', 're_one', 2000)['http_status'], 'First partial refund accepted');
sameRefund(200, stripeRefundNotice('evt_one', 're_one', 2000)['http_status'], 'Delivery replay');
sameRefund(200, stripeRefundNotice('evt_two', 're_one', 2000)['http_status'], 'Distinct event, same refund');
$rawDeliveries = PaymentEvidence::claim(10);
$verified = array_values(array_filter($rawDeliveries, static function ($packet) { return $packet['verification'] === 'verified'; }));
sameRefund(3, count($verified), 'Each valid refund HTTP delivery archived independently');
foreach ($verified as $packet) {
    sameRefund('S1', $packet['s_order_id'], 'Verified refund retains original order mapping');
    sameRefund(false, $packet['payment_confirmed'], 'Refund cannot supply a successful payer snapshot');
}
sameRefund(null, $rawDeliveries[1]['s_order_id'], 'Invalid refund delivery isolated');
PaymentEvidence::acknowledge(array_column($rawDeliveries, 'delivery_id'));
$first = RefundRecords::forOrder('S1');
sameRefund(1, count($first), 'Exactly one refund');
sameRefund('20.00', $first[0]['amount'], 'Principal is actual PSP amount');
sameRefund('pi_paid', $first[0]['payment_reference'], 'Stable payment reference');
sameRefund('paid', $wpdb->get_var('SELECT status FROM test_payment_transactions'), 'Partial keeps paid status');
sameRefund(200, stripeRefundNotice('evt_failed', 're_failed', 1000, 'pi_paid', true, 'failed')['http_status'], 'Failed refund acknowledged');
sameRefund(1, count(RefundRecords::forOrder('S1')), 'Failed refund has no financial effect');
stripeRefundNotice('evt_conflicting', 're_one', 9999);
sameRefund('review', $wpdb->get_var('SELECT status FROM test_payment_refund_inbox ORDER BY id DESC LIMIT 1'), 'Conflicting fact held for review');
sameRefund(1, count($wpdb->get_col('SELECT * FROM test_payment_callback_queue')), 'Replay or conflict cannot enqueue again');
stripeRefundNotice('evt_second', 're_two', 8000);
sameRefund(['20.00','80.00'], array_column(RefundRecords::forOrder('S1'), 'amount'), 'Two distinct refund amounts');
sameRefund('refunded', $wpdb->get_var('SELECT status FROM test_payment_transactions'), 'Confirmed totals close order');
sameRefund(['payment_refund', 'payment_refund'], $wpdb->get_col('SELECT event_type FROM test_payment_callback_queue'), 'No legacy full deduction');
$wpdb->update('test_payment_transactions', ['paid_at' => null, 'status' => 'pending', 's_order_id' => 'S2'], ['s_order_id' => 'S1']);
stripeRefundNotice('evt_early', 're_early', 500);
sameRefund([], RefundRecords::forOrder('S2'), 'Early refund waits for payment');
$wpdb->update('test_payment_transactions', ['paid_at' => gmdate('Y-m-d H:i:s'), 'status' => 'paid'], ['s_order_id' => 'S2']);
$wpdb->pdo->exec("UPDATE test_payment_refund_inbox SET next_attempt_at='2000-01-01' WHERE status='pending'");
RefundInbox::retryDue();
sameRefund(['5.00'], array_column(RefundRecords::forOrder('S2'), 'amount'), 'Early refund survives retry');

$transaction = \PaymentGatewayAggregator\Core\TransactionManager::findBySOrderId('S2');
$aggregate = json_encode(['id' => 'evt_charge', 'object' => 'event', 'type' => 'charge.refunded', 'created' => time(), 'livemode' => false,
    'data' => ['object' => ['id' => 'ch_order', 'object' => 'charge', 'payment_intent' => 'pi_paid', 'refunded' => true, 'amount_refunded' => 10000]]]);
sameRefund(200, signedRefundBody($aggregate)['http_status'], 'Aggregate with no individual proofs durably saved');
sameRefund(1, count(RefundRecords::forOrder('S2')), 'Aggregate amount never creates a refund');
FixtureStripeGateway::$items = [
    ['id' => 're_early', 'status' => 'succeeded', 'charge' => 'ch_order', 'payment_intent' => 'pi_paid',
        'currency' => 'usd', 'amount' => 500, 'balance_transaction' => ['created' => time()]],
    ['id' => 're_charge', 'status' => 'succeeded', 'charge' => 'ch_order', 'payment_intent' => 'pi_paid',
        'currency' => 'usd', 'amount' => 1000, 'balance_transaction' => ['created' => time()]],
];
$wpdb->pdo->exec("UPDATE test_payment_refund_inbox SET next_attempt_at='2000-01-01' WHERE status='pending'");
RefundInbox::retryDue();
sameRefund(['5.00', '10.00'], array_column(RefundRecords::forOrder('S2'), 'amount'), 'Charge fetch and refund notifications converge');
sameRefund('paid', $wpdb->get_var("SELECT status FROM test_payment_transactions WHERE s_order_id='S2'"), 'Aggregate full flag cannot override actual partials');
sameRefund(RefundRecords::forOrder('S2'), RefundRecords::reconcile($transaction, $complete), 'Query returns identical immutable payloads');
sameRefund(true, $complete, 'Complete authenticated query');
FixtureStripeGateway::$fail = true;
sameRefund(RefundRecords::forOrder('S2'), RefundRecords::reconcile($transaction, $complete), 'Provider failure preserves saved proofs');
sameRefund(false, $complete, 'Incomplete query explicitly identified');
$before = FixtureStripeGateway::$queries;
$unpaid = array_merge($transaction, ['s_order_id' => 'S-pending', 'paid_at' => null]);
sameRefund([], RefundRecords::reconcile($unpaid, $complete), 'Unpaid order remains queryable');
sameRefund($before, FixtureStripeGateway::$queries, 'Unpaid orders do not query refunds');
FixtureStripeGateway::$fail = false;

$wpdb->pdo->exec("CREATE TRIGGER stop_outbox BEFORE INSERT ON test_payment_callback_queue BEGIN SELECT RAISE(ABORT, 'test outbox failure'); END");
sameRefund(200, stripeRefundNotice('evt_outbox', 're_outbox', 700)['http_status'], 'Durable receipt survives outbox failure');
sameRefund(2, count(RefundRecords::forOrder('S2')), 'Outbox failure rolls back refund proof');
$wpdb->pdo->exec('DROP TRIGGER stop_outbox');
$wpdb->pdo->exec("UPDATE test_payment_refund_inbox SET next_attempt_at='2000-01-01' WHERE status='pending'");
RefundInbox::retryDue();
sameRefund(['5.00', '10.00', '7.00'], array_column(RefundRecords::forOrder('S2'), 'amount'), 'Retry restores refund and queue together');
$before = (int) $wpdb->get_var('SELECT COUNT(*) FROM test_payment_refund_inbox');
sameRefund(400, stripeRefundNotice('evt_unknown_bad', 're_unknown', 300, 'pi_unknown', false)['http_status'], 'Unmatched invalid signature rejected');
sameRefund($before, (int) $wpdb->get_var('SELECT COUNT(*) FROM test_payment_refund_inbox'), 'Unverified body never persisted');
sameRefund(200, stripeRefundNotice('evt_unknown', 're_unknown', 300, 'pi_unknown')['http_status'], 'Unmatched verified body retained');
$wpdb->insert('test_payment_transactions', ['s_order_id' => 'S3', 'payment_method' => 'stripe', 'currency' => 'USD', 'amount' => '100.00',
    'status' => 'paid', 'paid_at' => gmdate('Y-m-d H:i:s'), 'payment_intent' => 'cs_unknown', 'transaction_id' => 'pi_unknown', 'gateway_config' => $config]);
$wpdb->pdo->exec("UPDATE test_payment_refund_inbox SET next_attempt_at='2000-01-01' WHERE status='pending'");
RefundInbox::retryDue();
sameRefund(['3.00'], array_column(RefundRecords::forOrder('S3'), 'amount'), 'Unmatched refund recovered using verified original payment');

$key = openssl_pkey_new(['private_key_bits' => 2048]);
$publicKey = openssl_pkey_get_details($key)['key'];
$antomConfig = ConfigEncryptor::encrypt(['mode' => 'sandbox', 'client_id' => 'fixture', 'antom_public_key' => $publicKey]);
$wpdb->insert('test_payment_transactions', ['s_order_id' => 'A1', 'payment_method' => 'antom', 'currency' => 'USD', 'amount' => '100.00',
    'status' => 'paid', 'paid_at' => gmdate('Y-m-d H:i:s'), 'payment_intent' => 'request-A1', 'transaction_id' => 'pay-A1', 'gateway_config' => $antomConfig]);
$phantom = ['notifyType' => 'REFUND_RESULT', 'refundId' => 'AR1', 'refundStatus' => 'SUCCESS',
    'refundTime' => '2026-01-01T01:02:03Z', 'refundAmount' => ['currency' => 'USD', 'value' => '1200']];
$raw = json_encode($phantom);
$path = '/wp-json/sscpay/v1/webhook/antom';
$time = gmdate('c');
openssl_sign("POST {$path}\nfixture.{$time}.{$raw}", $sig, $key, OPENSSL_ALGO_SHA256);
$headers = ['x-pga-http-method' => 'POST', 'x-pga-http-path' => $path, 'request-time' => $time,
    'client-id' => 'fixture', 'signature' => 'algorithm=RSA256,keyVersion=1,signature=' . rawurlencode(base64_encode($sig))];
sameRefund(200, WebhookRouter::handle('antom', $raw, $headers)['http_status'], 'Antom orphan retained');
sameRefund([], FixtureAntomGateway::$queries, 'Orphan received before querying any candidate payment');
sameRefund([], RefundRecords::forOrder('A1'), 'Order not guessed from same account or amount');
FixtureAntomGateway::$list['A1'] = [['refund_id' => 'AR1', 'amount' => '12.00', 'currency' => 'USD',
    'refunded_at' => $phantom['refundTime'], 'payment_refs' => ['pay-A1']]];
$wpdb->pdo->exec("UPDATE test_payment_refund_inbox SET next_attempt_at='2000-01-01' WHERE status='pending'");
RefundInbox::retryDue();
sameRefund(['A1'], FixtureAntomGateway::$queries, 'Only payment from same verified account queried');
sameRefund(['12.00'], array_column(RefundRecords::forOrder('A1'), 'amount'), 'Orphan matched by exact provider refund number on original payment');
sameRefund(null, $wpdb->get_var("SELECT verified_body FROM test_payment_refund_inbox WHERE payment_method='antom'"), 'Verified body removed after completion');

FixtureStripeGateway::$items[1]['status'] = 'failed';
$remaining = RefundRecords::reconcile($transaction, $complete);
sameRefund(false, in_array('re_charge', array_column($remaining, 'refund_id'), true), 'An authenticated query of a failed refund suppresses prior success');
sameRefund(false, $complete, 'Failed-after-success conflict remains outstanding');

stripeRefundNotice('evt_success_then_failed', 're_unknown', 300, 'pi_unknown', true, 'failed');
sameRefund([], RefundRecords::forOrder('S3'), 'A later failure suppresses disputed success in order queries');
sameRefund(true, RefundRecords::hasFailedNotice('S3', 're_unknown'), 'Outstanding success deliveries held for finance review');
sameRefund('review', $wpdb->get_var("SELECT status FROM test_payment_refund_inbox WHERE failed_source IS NOT NULL ORDER BY id DESC LIMIT 1"), 'Success then failed flagged for review');
stripeRefundNotice('evt_revived', 're_failed', 1000, 'pi_paid');
sameRefund(false, in_array('re_failed', array_column(RefundRecords::forOrder('S2'), 'refund_id'), true), 'Late success cannot override an earlier verified failure');

$old = \PaymentGatewayAggregator\Core\TransactionManager::findBySOrderId('A1');
$wpdb->update('test_payment_transactions', ['transaction_id' => 'AR1'], ['s_order_id' => 'A1']);
$proof = FixtureAntomGateway::$list['A1'][0];
$proof['payment_refs'][] = $old['payment_intent'];
$proof['refund_id'] = 'AR2';
try {
    RefundRecords::record($old, ConfigEncryptor::decrypt($antomConfig), [$proof]);
    throw new RuntimeException('An unverified local payment_reference should be rejected');
} catch (UnexpectedValueException $expected) {
    sameRefund(['AR1'], array_column(RefundRecords::forOrder('A1'), 'refund_id'), 'Historic refund ID cannot be used as original payment');
}
// A rotated API credential preserves the endpoint signing secret and the original payment.
$wpdb->insert('test_payment_gateway_configs', ['id' => 9, 'payment_method' => 'stripe', 'status' => 'active',
    'config_encrypted' => ConfigEncryptor::encrypt(['mode' => 'sandbox', 'webhook_secret' => 'fixture_webhook', 'secret_key' => 'rotated-fixture'])]);
$wpdb->insert('test_payment_transactions', ['s_order_id' => 'S-bound', 'payment_method' => 'stripe', 'currency' => 'USD', 'amount' => '100.00',
    'status' => 'paid', 'paid_at' => gmdate('Y-m-d H:i:s'), 'payment_intent' => 'cs_bound', 'transaction_id' => 'pi_bound',
    'gateway_config' => $config, 'gateway_config_id' => 9]);
stripeRefundNotice('evt_before_failure', 're_before_failure', 400, 'pi_bound', true, 'failed');
stripeRefundNotice('evt_before_paid', 're_before_paid', 500, 'pi_bound');
$wpdb->update('test_payment_transactions', ['gateway_config' => 'unreadable-fixture'], ['s_order_id' => 'S-bound']);
$priorCount = count($wpdb->get_col('SELECT id FROM test_payment_refund_inbox'));
sameRefund(400, stripeRefundNotice('evt_bound_bad', 're_bound', 200, 'pi_bound', false)['http_status'], 'Invalid signed input rejected on bound config');
sameRefund($priorCount, count($wpdb->get_col('SELECT id FROM test_payment_refund_inbox')), 'Rejected fallback has no receipt');
sameRefund(200, stripeRefundNotice('evt_bound_ok', 're_bound', 200, 'pi_bound')['http_status'], 'Bound config accepts the signed refund');
stripeRefundNotice('evt_bound_replay', 're_bound', 200, 'pi_bound');
sameRefund(['re_before_paid', 're_bound'], array_column(RefundRecords::forOrder('S-bound'), 'refund_id'), 'Bound refund recorded once');
sameRefund('registered', $wpdb->get_var("SELECT config_source FROM test_payment_refund_inbox ORDER BY id DESC LIMIT 1"), 'Retry records the bound source');
stripeRefundNotice('evt_revive_old', 're_before_failure', 400, 'pi_bound');
sameRefund('review', $wpdb->get_var('SELECT status FROM test_payment_refund_inbox ORDER BY id DESC LIMIT 1'), 'Earlier failed refund blocks replay under rotated credentials');
stripeRefundNotice('evt_late_failure', 're_before_paid', 500, 'pi_bound', true, 'failed');
sameRefund(true, RefundRecords::hasFailedNotice('S-bound', 're_before_paid'), 'Later verified failure holds the original outbox item across rotation');
sameRefund(['re_bound'], array_column(RefundRecords::forOrder('S-bound'), 'refund_id'), 'Conflicting and failed refunds unavailable for delivery');
$wpdb->update('test_payment_transactions', ['paid_at' => null], ['s_order_id' => 'S-bound']);
stripeRefundNotice('evt_retry_bound', 're_retry_bound', 700, 'pi_bound');
sameRefund('pending', $wpdb->get_var('SELECT status FROM test_payment_refund_inbox ORDER BY id DESC LIMIT 1'), 'Verified bound receipt waits durably for payment');
$wpdb->update('test_payment_transactions', ['paid_at' => gmdate('Y-m-d H:i:s')], ['s_order_id' => 'S-bound']);
$wpdb->update('test_payment_gateway_configs', ['status' => 'revoked'], ['id' => 9]);
$wpdb->pdo->exec("UPDATE test_payment_refund_inbox SET next_attempt_at='2000-01-01' WHERE status='pending'");
RefundInbox::retryDue();
sameRefund(['re_bound'], array_column(RefundRecords::forOrder('S-bound'), 'refund_id'), 'Revocation stops pending receipt before financial writes');
$wpdb->update('test_payment_gateway_configs', ['status' => 'active'], ['id' => 9]);
$wpdb->pdo->exec("UPDATE test_payment_refund_inbox SET next_attempt_at='2000-01-01' WHERE status='pending'");
RefundInbox::retryDue();
sameRefund(['re_bound', 're_retry_bound'], array_column(RefundRecords::forOrder('S-bound'), 'refund_id'), 'Retry verifies the bound config and applies the refund');
$wpdb->update('test_payment_transactions', ['gateway_config_id' => null], ['s_order_id' => 'S-bound']);
sameRefund(503, stripeRefundNotice('evt_no_bound', 're_no_bound', 700, 'pi_bound')['http_status'], 'Missing binding cannot use an account-wide default');
$wpdb->update('test_payment_transactions', ['gateway_config_id' => 9], ['s_order_id' => 'S-bound']);
FixtureStripeGateway::$items = [['id' => 're_race', 'status' => 'failed', 'charge' => 'ch_bound', 'payment_intent' => 'pi_bound',
    'currency' => 'usd', 'amount' => 700, 'balance_transaction' => ['created' => time()]]];
FixtureStripeGateway::$onQuery = static function () use ($wpdb) {
    $wpdb->update('test_payment_transactions', ['gateway_config_id' => null], ['s_order_id' => 'S-bound']);
};
sameRefund(200, stripeRefundNotice('evt_race', 're_race', 700, 'pi_bound', true, 'pending')['http_status'], 'Verified receipt survives concurrent change during PSP query');
FixtureStripeGateway::$onQuery = null;
sameRefund('pending', $wpdb->get_var('SELECT status FROM test_payment_refund_inbox ORDER BY id DESC LIMIT 1'), 'Unbound in-flight observation retries without financial writes');
sameRefund(null, $wpdb->get_var('SELECT failed_source FROM test_payment_refund_inbox ORDER BY id DESC LIMIT 1'), 'Unbound in-flight observation cannot suppress a refund');
$wpdb->update('test_payment_transactions', ['gateway_config_id' => 9], ['s_order_id' => 'S-bound']);
$wpdb->tableEngines['test_payment_gateway_configs'] = 'MyISAM';
$wpdb->pdo->exec("UPDATE test_payment_refund_inbox SET next_attempt_at='2000-01-01' WHERE status='pending'");
RefundInbox::retryDue();
sameRefund(null, $wpdb->get_var('SELECT failed_source FROM test_payment_refund_inbox ORDER BY id DESC LIMIT 1'), 'Nontransactional config table blocks recovered observations');
$wpdb->tableEngines['test_payment_gateway_configs'] = 'InnoDB';
$wpdb->pdo->exec("UPDATE test_payment_refund_inbox SET next_attempt_at='2000-01-01' WHERE status='pending'");
RefundInbox::retryDue();
$failureSource = $wpdb->get_row('SELECT config_source,config_id,status FROM test_payment_refund_inbox ORDER BY id DESC LIMIT 1', ARRAY_A);
sameRefund(['config_source' => 'registered', 'config_id' => 9, 'status' => 'failed'], $failureSource, 'Queried failure retains its verified registered credential');

$paypalConfig = ConfigEncryptor::encrypt(['mode' => 'sandbox', 'client_id' => 'fixture-client', 'webhook_id' => 'bound-webhook']);
$wpdb->insert('test_payment_gateway_configs', ['id' => 10, 'payment_method' => 'paypal_js', 'status' => 'active', 'config_encrypted' => $paypalConfig]);
$wpdb->insert('test_payment_transactions', ['s_order_id' => 'P-bound', 'payment_method' => 'paypal_js', 'currency' => 'USD', 'amount' => '100.00',
    'status' => 'paid', 'paid_at' => gmdate('Y-m-d H:i:s'), 'payment_intent' => 'ORDER1', 'transaction_id' => 'CAP1',
    'gateway_config' => 'unreadable-fixture', 'gateway_config_id' => 10]);
$paypalEvent = ['id' => 'WH-BOUND', 'event_type' => 'PAYMENT.CAPTURE.REFUNDED', 'resource_type' => 'refund', 'resource' => [
    'id' => 'REF1', 'status' => 'COMPLETED', 'amount' => ['value' => '1.37', 'currency_code' => 'USD'], 'update_time' => '2026-05-20T12:00:00Z',
    'supplementary_data' => ['related_ids' => ['order_id' => 'ORDER1', 'capture_id' => 'CAP1']],
]];
$paypalVerification = static function ($url, $options) use ($paypalEvent) {
    sameRefund('https://api-m.sandbox.paypal.com/v1/notifications/verify-webhook-signature', $url, 'Verify using bound PayPal environment');
    $data = json_decode($options['body'], true);
    sameRefund('bound-webhook', $data['webhook_id'], 'Verify using bound PayPal webhook');
    sameRefund($paypalEvent, $data['webhook_event'], 'Original PayPal event submitted for verification');
    return ['body' => '{"verification_status":"SUCCESS"}'];
};
$headers = array_fill_keys(['paypal-transmission-id', 'paypal-transmission-time', 'paypal-cert-url', 'paypal-auth-algo', 'paypal-transmission-sig'], 'fixture');
sameRefund(200, WebhookRouter::handle('paypal', json_encode($paypalEvent), $headers)['http_status'], 'PayPal alias uses original method for refunds');
sameRefund(['1.37'], array_column(RefundRecords::forOrder('P-bound'), 'amount'), 'Verified PayPal refund for original capture is recorded');
echo "PASS partial and cumulative refunds, signed deliveries, atomic outbox, replay, credential recovery, conflicts, incomplete queries and orphan recovery\n";
