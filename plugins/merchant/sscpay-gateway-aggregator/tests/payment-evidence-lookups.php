<?php
/** Authenticated post-payment lookups over actual encrypted evidence storage and an isolated SQL database. */
namespace PaymentGatewayAggregator\Core {
    function microtime($asFloat = false) { return $GLOBALS['lookupClock'] ?? \microtime($asFloat); }
}
namespace {
if (PHP_SAPI !== 'cli') { exit(1); }
define('ABSPATH', dirname(__DIR__) . '/');
define('ARRAY_A', 'ARRAY_A');
define('PGA_ENCRYPTION_KEY', base64_encode(random_bytes(32)));

use PaymentGatewayAggregator\Core\ConfigEncryptor;
use PaymentGatewayAggregator\Core\GatewayFactory;
use PaymentGatewayAggregator\Core\PaymentEvidenceLookup;
use PaymentGatewayAggregator\Gateways\StripeGateway;
use PaymentGatewayAggregator\Helpers\SiteCipher;

require ABSPATH . 'vendor/autoload.php';
require __DIR__ . '/PluginTestDatabase.php';

$options = ['pga_evidence_enabled_at' => '2025-01-01 00:00:00'];
function get_option($key, $default = false) { return $GLOBALS['options'][$key] ?? $default; }
function update_option($key, $value, $autoload = false) { $GLOBALS['options'][$key] = $value; }
function wp_json_encode($value) { return json_encode($value); }
function wp_generate_uuid4() { return sprintf('%s-0000-4000-8000-%s', bin2hex(random_bytes(4)), bin2hex(random_bytes(6))); }
function wp_next_scheduled($hook) { return $GLOBALS['lookupEvents'][$hook] ?? false; }
function wp_schedule_single_event($timestamp, $hook)
{
    if (isset($GLOBALS['lookupEvents'][$hook])) { throw new RuntimeException('Duplicate lookup continuation'); }
    $GLOBALS['lookupEvents'][$hook] = $timestamp;
    return true;
}
function get_transient($key) { return 'token'; }
function is_wp_error($response) { return false; }
function wp_remote_retrieve_response_code($response) { return $response['status']; }
function wp_remote_retrieve_body($response) { return $response['raw']; }
function wp_remote_get($url, $options) { return ($GLOBALS['paypalGet'])($url, $options); }
function expectLookup($condition, $label) { if (!$condition) { throw new RuntimeException($label); } }

final class FixtureEvidenceStripe extends StripeGateway
{
    public static $objects = [];
    public static $failCharge = false;
    public static $reads = [];

    protected function stripeClient()
    {
        $api = new class {
            public function retrieve(string $id)
            {
                FixtureEvidenceStripe::$reads[] = $id;
                if ($id === 'ch_win' && FixtureEvidenceStripe::$failCharge) { throw new RuntimeException('Private API error body'); }
                if (!isset(FixtureEvidenceStripe::$objects[$id])) { throw new RuntimeException('Unexpected Stripe object'); }
                $data = FixtureEvidenceStripe::$objects[$id];
                $raw = json_encode($data, JSON_PRETTY_PRINT);
                $result = \Stripe\StripeObject::constructFrom($data);
                $result->setLastResponse(new \Stripe\ApiResponse($raw, 200, ['Stripe-Version' => 'fixture-version'], $data));
                return $result;
            }
        };
        return (object) ['checkout' => (object) ['sessions' => $api], 'paymentIntents' => $api, 'charges' => $api];
    }
}
$map = new ReflectionProperty(GatewayFactory::class, 'map');
$map->setAccessible(true);
$map->setValue(null, ['stripe' => FixtureEvidenceStripe::class] + $map->getValue());

$wpdb = new PluginTestDatabase([
    'payment_transactions' => 'id INTEGER PRIMARY KEY,s_order_id TEXT UNIQUE,paid_at TEXT,payment_method TEXT,payment_intent TEXT,transaction_id TEXT,currency TEXT,amount TEXT,gateway_config TEXT,status TEXT',
    'payment_evidence_lookups' => 'id INTEGER PRIMARY KEY,s_order_id TEXT UNIQUE,session_ref TEXT,payment_reference TEXT,session_archived INTEGER DEFAULT 0,status TEXT,attempt_count INTEGER,next_attempt_at TEXT,created_at TEXT,updated_at TEXT,last_error TEXT',
    'payment_evidence' => 'id INTEGER PRIMARY KEY,delivery_id TEXT UNIQUE,query_key TEXT UNIQUE,envelope TEXT,quarantined INTEGER DEFAULT 1,state TEXT,available_at TEXT,created_at TEXT',
    'payment_callback_queue' => 'id INTEGER PRIMARY KEY,s_order_id TEXT,event_type TEXT,payload TEXT',
    'payment_session_references' => 'id INTEGER PRIMARY KEY,ref_hash TEXT,external_ref TEXT,s_order_id TEXT,session_ref TEXT',
]);
function receipts(): array
{
    global $wpdb;
    $envelopes = $wpdb->get_col('SELECT envelope FROM test_payment_evidence ORDER BY id');
    return array_map(static function ($envelope) {
        return json_decode(SiteCipher::decrypt($envelope), true);
    }, $envelopes);
}
function jobFor(string $order): array
{
    global $wpdb;
    return $wpdb->get_row($wpdb->prepare('SELECT * FROM test_payment_evidence_lookups WHERE s_order_id=%s', $order), ARRAY_A);
}
function runRetry(): void
{
    global $wpdb;
    $wpdb->query("UPDATE test_payment_evidence_lookups SET next_attempt_at='2000-01-01' WHERE status='pending'");
    PaymentEvidenceLookup::processDue();
}

$stripe = ['s_order_id' => 'STRIPE', 'paid_at' => '2025-04-01 00:00:00', 'status' => 'paid', 'payment_method' => 'stripe',
    'transaction_id' => 'pi_win', 'payment_intent' => 'cs_win', 'amount' => '12.0000', 'currency' => 'USD',
    'gateway_config' => ConfigEncryptor::encrypt(['secret_key' => 'sk_test_fixture'])];
$wpdb->insert('test_payment_transactions', $stripe);
PaymentEvidenceLookup::schedule($stripe);
PaymentEvidenceLookup::schedule(array_merge($stripe, ['payment_intent' => 'cs_other', 'transaction_id' => 'pi_other']));
expectLookup(jobFor('STRIPE')['session_ref'] === 'cs_win', 'Repeated paid confirmations must retain the original session');
expectLookup(array_keys($lookupEvents) === [PaymentEvidenceLookup::CONTINUATION_HOOK] && FixtureEvidenceStripe::$reads === [],
    'First payment schedules a single independent lookup without a provider request or payment status worker wake');
FixtureEvidenceStripe::$objects = [
    'cs_win' => ['object' => 'checkout.session', 'id' => 'cs_win', 'payment_intent' => 'pi_win', 'livemode' => false,
        'payment_status' => 'paid', 'amount_total' => 1200, 'currency' => 'usd', 'customer_details' => ['email' => 'example@merchant.test']],
    'pi_win' => ['id' => 'pi_win', 'status' => 'succeeded', 'latest_charge' => 'ch_win', 'livemode' => false],
    'ch_win' => ['object' => 'charge', 'id' => 'ch_win', 'status' => 'succeeded', 'livemode' => false,
        'paid' => true, 'captured' => true, 'payment_intent' => 'pi_win', 'amount_captured' => 1200, 'currency' => 'usd'],
];
FixtureEvidenceStripe::$failCharge = true;
PaymentEvidenceLookup::processDue();
$first = receipts();
expectLookup(count($first) === 1 && $first[0]['lookup_component'] === 'stripe_session', 'Session is archived even when the Charge API is offline');
expectLookup(base64_decode($first[0]['raw_body_base64']) === json_encode(FixtureEvidenceStripe::$objects['cs_win'], JSON_PRETTY_PRINT), 'Preserve exact Stripe API response bytes');
expectLookup(jobFor('STRIPE')['last_error'] === 'lookup_failed' && jobFor('STRIPE')['status'] === 'pending', 'Failure retries without storing a sensitive provider message');
FixtureEvidenceStripe::$failCharge = false;
FixtureEvidenceStripe::$objects['ch_win']['payment_intent'] = 'pi_other';
runRetry();
expectLookup(count(receipts()) === 1 && jobFor('STRIPE')['last_error'] === 'identity_unconfirmed', 'Reject a Charge belonging to a different attempt');
FixtureEvidenceStripe::$objects['ch_win']['payment_intent'] = 'pi_win';
$wpdb->update('test_payment_transactions', ['status' => 'disputing', 'transaction_id' => 'dispute-id'], ['s_order_id' => 'STRIPE']);
runRetry();
expectLookup(array_column(receipts(), 'lookup_component') === ['stripe_session','stripe_charge'], 'Retry produces exactly one Session and one successful Charge');
expectLookup(jobFor('STRIPE')['status'] === 'complete' && receipts()[1]['transaction_id'] === 'pi_win', 'Later dispute does not replace the successful payment reference');
expectLookup(array_count_values(FixtureEvidenceStripe::$reads)['cs_win'] === 1, 'Only unfinished Stripe components are looked up on later retries');
expectLookup($wpdb->get_var("SELECT status FROM test_payment_transactions WHERE s_order_id='STRIPE'") === 'disputing', 'Lookup never writes financial state');
expectLookup(StripeGateway::evidenceLivemode(['secret_key' => 'rk_live_fixture']) === true, 'Legacy restricted keys support live evidence');

$capture = ['id' => 'CAPTURE1', 'status' => 'COMPLETED', 'amount' => ['value' => '12.00', 'currency_code' => 'USD']];
$rawOrder = json_encode(['id' => 'ORDER1', 'status' => 'COMPLETED', 'payer' => ['payer_id' => 'PAYER'],
    'purchase_units' => [['payments' => ['captures' => [$capture]]]]], JSON_PRETTY_PRINT);
$orderUrl = 'https://api-m.sandbox.paypal.com/v2/checkout/orders/ORDER1';
$idOnlyOrder = '{"id":"ORDER1"}';
$defaultOrderResponse = $idOnlyOrder;
$paypalRequests = [];
$paypalGet = static function ($url, $options) use ($orderUrl, $idOnlyOrder, &$defaultOrderResponse, &$paypalRequests) {
    $paypalRequests[] = $url;
    if ($url === $orderUrl . '?fields=payment_source') {
        return ['status' => 200, 'raw' => $idOnlyOrder];
    }
    expectLookup($url === $orderUrl, 'Request the original sandbox order');
    return ['status' => 200, 'raw' => $defaultOrderResponse];
};
foreach (['paypal_js','paypal_rest'] as $method) {
    $tx = array_merge($stripe, ['s_order_id' => $method, 'paid_at' => gmdate('Y-m-d H:i:s'), 'payment_method' => $method, 'payment_intent' => 'ORDER1',
        'transaction_id' => 'CAPTURE1', 'gateway_config' => ConfigEncryptor::encrypt(['mode' => 'sandbox', 'client_id' => 'fixture'])]);
    $wpdb->insert('test_payment_transactions', $tx);
}
$wpdb->insert('test_payment_transactions', array_merge($stripe, ['s_order_id' => 'legacy', 'paid_at' => '2024-01-01']));
PaymentEvidenceLookup::processDue();
expectLookup((int) $wpdb->get_var('SELECT COUNT(*) FROM test_payment_evidence_lookups') === 3, 'Recovery schedules missed confirmed payments for both PayPal methods and skips pre-upgrade payments');
expectLookup(count(receipts()) === 2, 'An ID-only PayPal order cannot be archived as confirmed evidence');
foreach (['paypal_js', 'paypal_rest'] as $method) {
    $job = jobFor($method);
    expectLookup($job['status'] === 'pending' && $job['last_error'] === 'identity_unconfirmed', 'A missing Capture must leave the lookup retryable');
}
$defaultOrderResponse = $rawOrder;
runRetry();
$paypalRows = array_slice(receipts(), 2);
expectLookup(count($paypalRows) === 2 && array_column($paypalRows, 'payment_method') === ['paypal_js','paypal_rest'], 'Both PayPal methods fetch payer evidence');
expectLookup($paypalRequests === array_fill(0, 4, $orderUrl), 'Each PayPal attempt should request the full order once');
foreach ($paypalRows as $row) {
    expectLookup(jobFor($row['payment_method'])['status'] === 'complete', 'A pending PayPal lookup completes on retry');
    expectLookup($row['lookup_component'] === 'paypal_order' && $row['transaction_id'] === 'CAPTURE1' && base64_decode($row['raw_body_base64']) === $rawOrder, 'Record the verified capture and original PayPal response');
}
$mismatch = GatewayFactory::create('paypal_rest', ['client_id' => 'fixture']);
try {
    iterator_to_array($mismatch->queryPaymentEvidence(array_merge($tx, ['transaction_id' => 'OTHER'])));
    throw new RuntimeException('Different PayPal Capture accepted');
} catch (UnexpectedValueException $expected) {}
$oldPaidAt = '2025-05-01 12:00:00';
$wpdb->insert('test_payment_transactions', array_merge($tx, ['s_order_id' => 'historical', 'status' => 'disputing',
    'paid_at' => $oldPaidAt, 'transaction_id' => 'DISPUTE-ID', 'payment_intent' => 'another-attempt']));
$wpdb->insert('test_payment_callback_queue', ['s_order_id' => 'historical', 'event_type' => 'payment_status',
    'payload' => json_encode(['s_order_id' => 'historical', 'status' => 'paid', 'paid_at' => $oldPaidAt,
        'transaction_id' => 'ORIGINAL-CAPTURE', 'payment_method' => $tx['payment_method']])]);
$wpdb->insert('test_payment_session_references', ['s_order_id' => 'historical', 'external_ref' => 'ORIGINAL-CAPTURE',
    'ref_hash' => hash('sha256', 'ORIGINAL-CAPTURE'), 'session_ref' => 'ORIGINAL-ORDER']);
update_option('pga_evidence_recovery_cursor', ['paid_at' => $oldPaidAt, 'id' => 0]);
PaymentEvidenceLookup::processDue();
expectLookup(jobFor('historical')['session_ref'] === 'ORIGINAL-ORDER' && jobFor('historical')['payment_reference'] === 'ORIGINAL-CAPTURE',
    'Historical recovery uses the original signed payment reference and its original attempt, including a paid_at boundary tie');
if (in_array('--export-deliveries', $argv, true)) {
    echo json_encode(\PaymentGatewayAggregator\Core\PaymentEvidence::claim(10), JSON_THROW_ON_ERROR);
    exit(0);
}
$lookupClock = 100.0;
$requests = 0;
$paypalGet = static function () use (&$lookupClock, &$requests, $rawOrder) {
    $requests++;
    $lookupClock += 30;
    return ['status' => 200, 'raw' => $rawOrder];
};
foreach (range(1, 8) as $i) {
    $next = array_merge($tx, ['s_order_id' => 'budget' . $i]);
    $wpdb->insert('test_payment_transactions', $next);
    PaymentEvidenceLookup::schedule($next);
}
unset($lookupEvents[PaymentEvidenceLookup::CONTINUATION_HOOK]);
PaymentEvidenceLookup::continueDue();
expectLookup($requests === 1 && jobFor('budget1')['status'] === 'complete' && (int) jobFor('budget2')['attempt_count'] === 0,
    'A single slow provider request leaves the next due order unclaimed and returns to WP-Cron');
expectLookup($lookupEvents[PaymentEvidenceLookup::CONTINUATION_HOOK] <= time() + 60, 'Due backlog schedules another short-lived independent lookup run');
$wpdb->query('ALTER TABLE test_payment_evidence_lookups RENAME TO test_temporarily_offline');
$previousLog = ini_get('error_log');
$log = tmpfile();
ini_set('error_log', stream_get_meta_data($log)['uri']);
try {
    PaymentEvidenceLookup::processDue();
    expectLookup(strpos(stream_get_contents($log), '付款资料补查暂时不可用') !== false, 'Storage outage is contained and logged without provider data');
} finally {
    ini_set('error_log', $previousLog);
    fclose($log);
}
$wpdb->query('ALTER TABLE test_temporarily_offline RENAME TO test_payment_evidence_lookups');
PaymentEvidenceLookup::processDue();
expectLookup($requests === 2 && jobFor('budget2')['status'] === 'complete', 'The next due order recovers after temporary storage failure');
$paypalGet = static function () use ($rawOrder) { return ['status' => 200, 'raw' => $rawOrder]; };
foreach (range(1, 2) as $i) {
    unset($lookupEvents[PaymentEvidenceLookup::CONTINUATION_HOOK]);
    PaymentEvidenceLookup::continueDue();
    expectLookup(isset($lookupEvents[PaymentEvidenceLookup::CONTINUATION_HOOK]) === ($i === 1), 'Only remaining due work requests another continuation');
}
expectLookup(jobFor('budget8')['status'] === 'complete', 'Independent runs drain the entire payment burst without waiting for the periodic scan');
echo "PASS encrypted PayPal/Stripe evidence lookup, first-payment binding, exact bytes, bounded worker and durable retry/recovery\n";
}
