<?php
/** Exercise plugin evidence collection and the pull/ack boundary without a WordPress site or network. */
if (PHP_SAPI !== 'cli') { exit(1); }
define('ABSPATH', dirname(__DIR__) . '/');
define('ARRAY_A', 'ARRAY_A');
define('PGA_ENCRYPTION_KEY', base64_encode(random_bytes(32)));
function current_time($format, $gmt = false) { return gmdate('Y-m-d H:i:s'); }
function wp_generate_uuid4() { static $counter = 0; return sprintf('10000000-0000-4000-b000-%012d', ++$counter); }
function wp_json_encode($value) { return json_encode($value, JSON_THROW_ON_ERROR); }
function get_option($key, $default = false) { return $key === 'pga_outbound_shared_secret' ? 'test-archive-only' : $default; }
function wp_unslash($value) { return $value; }
function sanitize_text_field($value) { return $value; }
function is_ssl() { return true; }
function wc_api_hash($value) { return hash('sha256', $value); }
function wp_set_current_user($id) { $GLOBALS['test_user'] = $id; }
function current_user_can($capability) { return $GLOBALS['test_user'] === 7 && $GLOBALS['test_role_enabled']; }
class WooCommerce {}
class WP_Error { public function __construct(...$args) {} }
class WP_REST_Response {
    public $data;
    public $status;
    public $headers = [];
    public function __construct($data, $status) { $this->data = $data; $this->status = $status; }
    public function header($name, $value) { $this->headers[$name] = $value; }
}
class WP_REST_Request {
    public $query;
    public $headers;
    public $body;
    public $method;
    public function __construct($method, $body, $headers = [], $query = []) {
        $this->method = $method; $this->body = $body; $this->headers = $headers; $this->query = $query;
    }
    public function get_param($name) { return $name === 'gateway' ? $this->method : ($this->query[$name] ?? null); }
    public function get_query_params() { return $this->query; }
    public function get_header($name) { return $this->headers[$name] ?? null; }
    public function get_headers() { return array_map(static function ($value) { return [$value]; }, $this->headers); }
    public function get_json_params() { return json_decode($this->body, true); }
    public function get_body() { return $this->body; }
    public function get_route() { return '/payment-plugin/v1/webhook/' . $this->method; }
}
require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/PluginTestDatabase.php';

use PaymentGatewayAggregator\API\Controllers\PaymentEvidenceController;
use PaymentGatewayAggregator\API\Controllers\WebhookController;
use PaymentGatewayAggregator\Core\ConfigEncryptor;
use PaymentGatewayAggregator\Core\OutboundSigner;
use PaymentGatewayAggregator\Core\PaymentEvidence;

function expectEvidence($expected, $actual, string $case): void
{
    if ($expected !== $actual) { throw new RuntimeException($case); }
}
function claimRequest(string $action, array $params): WP_REST_Request
{
    $now = (string) time();
    $body = json_encode($params, JSON_THROW_ON_ERROR);
    $key = 'ck_fixture';
    return new WP_REST_Request('', $body, [
        'x-pga-archive-time' => $now,
        'x-pga-archive-signature' => OutboundSigner::sign(implode("\n", ['pga-archive-v1', $action, $now, hash('sha256', $body), hash('sha256', $key)])),
    ], ['consumer_key' => $key, 'consumer_secret' => 'cs_fixture']);
}

$wpdb = new PluginTestDatabase([
    'payment_evidence' => 'id INTEGER PRIMARY KEY,delivery_id TEXT UNIQUE,query_key TEXT UNIQUE,envelope TEXT,quarantined INTEGER DEFAULT 1,state TEXT,available_at TEXT,created_at TEXT',
    'payment_transactions' => 'id INTEGER PRIMARY KEY,s_order_id TEXT,payment_method TEXT,transaction_id TEXT,payment_intent TEXT,paid_at TEXT,gateway_config TEXT,status TEXT,amount TEXT,currency TEXT,gateway_session TEXT,updated_at TEXT',
    'payment_session_references' => 'id INTEGER PRIMARY KEY,ref_hash TEXT UNIQUE,external_ref TEXT,session_ref TEXT,s_order_id TEXT,session_data TEXT,created_at TEXT',
    'payment_webhook_events' => 'id INTEGER PRIMARY KEY,payment_method TEXT,event_id TEXT,s_order_id TEXT,event_type TEXT,processed_at TEXT,UNIQUE(payment_method,event_id)',
    'payment_logs' => 'id INTEGER PRIMARY KEY,s_order_id TEXT,wp_order_id INTEGER,payment_method TEXT,level TEXT,message TEXT,request_data TEXT,response_data TEXT,callback_data TEXT,ip TEXT,user_agent TEXT,created_at TEXT',
    'woocommerce_api_keys' => 'key_id INTEGER PRIMARY KEY,user_id INTEGER,permissions TEXT,truncated_key TEXT,consumer_key TEXT,consumer_secret TEXT,last_access TEXT',
]);
$test_role_enabled = true;
$test_user = 0;
$wpdb->insert('test_woocommerce_api_keys', ['key_id'=>1,'user_id'=>7,'permissions'=>'read_write','truncated_key'=>'fixture','consumer_key'=>wc_api_hash('ck_fixture'),'consumer_secret'=>'cs_fixture']);
$claim = claimRequest('claim', ['limit'=>8]);
$allow = PaymentEvidenceController::permission('claim');
expectEvidence(true, $allow($claim), 'Valid administrator key and archive HMAC');
expectEvidence(true, PaymentEvidenceController::permission('ack')($claim) instanceof WP_Error, 'HMAC cannot be replayed for another action');
$modified = clone $claim; $modified->body .= ' ';
expectEvidence(true, $allow($modified) instanceof WP_Error, 'HMAC binds exact bytes');
$modified = clone $claim; $modified->query['consumer_key'] = 'ck_other';
expectEvidence(true, $allow($modified) instanceof WP_Error, 'HMAC binds Woo credential');
$modified = clone $claim; $modified->headers = [];
expectEvidence(true, $allow($modified) instanceof WP_Error, 'Woo credential alone is insufficient');
$modified = clone $claim; $modified->headers['x-pga-archive-time'] = (string)(time()-301);
expectEvidence(true, $allow($modified) instanceof WP_Error, 'Expired challenge denied');
$test_role_enabled = false;
expectEvidence(true, $allow($claim) instanceof WP_Error, 'Site management capability required');
$test_role_enabled = true;

$event = "{\n  \"id\":\"evt_ignore\", \"type\":\"invoice.created\", \"object\":\"event\", \"livemode\":false, \"data\":{\"object\":{\"email\":\"buyer@example.test\"}}\n}";
$headers = ['stripe-signature' => 't='.time().',v1='.str_repeat('a',64), 'authorization'=>'do-not-store', 'cookie'=>'do-not-store'];
$_SERVER['REQUEST_URI'] = '/webhook/stripe?secret=drop';
expectEvidence(200, WebhookController::handle(new WP_REST_Request('stripe', $event))->status, 'Unsigned probes retain normal response');
expectEvidence(0, (int)$wpdb->get_var('SELECT COUNT(*) FROM test_payment_evidence'), 'Unsigned probe is not a PSP receipt');
expectEvidence(200, WebhookController::handle(new WP_REST_Request('stripe', $event, $headers))->status, 'Ignored event is accepted without authenticating it');
expectEvidence(200, WebhookController::handle(new WP_REST_Request('stripe', $event, $headers))->status, 'Repeated raw HTTP deliveries each retained');
$envelope = $wpdb->get_var('SELECT envelope FROM test_payment_evidence LIMIT 1');
expectEvidence(false, strpos($envelope, 'buyer@example.test') !== false, 'Stored evidence encrypted');
$listed = PaymentEvidenceController::claim($claim);
expectEvidence('no-store, private', $listed->headers['Cache-Control'], 'Receipt response is not cacheable');
$packets = $listed->data['data']['deliveries'];
$exportDeliveries = $packets;
expectEvidence(2, count($packets), 'Distinct inbound deliveries of the same event');
expectEvidence(false, $packets[0]['delivery_id'] === $packets[1]['delivery_id'], 'Unique receipt identifiers');
foreach ($packets as $packet) {
    expectEvidence($event, base64_decode($packet['raw_body_base64'], true), 'Exact HTTP bytes including whitespace');
    expectEvidence(hash('sha256', $event), $packet['body_sha256'], 'Integrity digest');
    expectEvidence('unverified', $packet['verification'], 'Ignored PSP response does not imply verification');
    expectEvidence(null, $packet['s_order_id'], 'Unverified event isolated');
    expectEvidence(['stripe-signature'=>$headers['stripe-signature']], $packet['headers'], 'Only signature headers retained');
    expectEvidence('/webhook/stripe', $packet['request_path'], 'Query stripped from HTTP path');
}
expectEvidence([], PaymentEvidence::claim(20), 'Outstanding delivery leased');
$wpdb->pdo->exec("UPDATE test_payment_evidence SET available_at='2000-01-01'");
expectEvidence(array_column($packets, 'delivery_id'), array_column(PaymentEvidence::claim(10), 'delivery_id'), 'Expired leases return stable receipt ids');
$ack = claimRequest('ack', ['delivery_ids'=>array_column($packets,'delivery_id')]);
expectEvidence(2, PaymentEvidenceController::ack($ack)->data['data']['acknowledged'], 'Persist then acknowledge');
expectEvidence(2, PaymentEvidenceController::ack($ack)->data['data']['acknowledged'], 'ACK response loss may be retried');
expectEvidence(0, (int)$wpdb->get_var('SELECT COUNT(*) FROM test_payment_evidence WHERE envelope IS NOT NULL'), 'Acknowledgement releases local PII');
expectEvidence(409, PaymentEvidenceController::ack(claimRequest('ack',['delivery_ids'=>[wp_generate_uuid4()]]))->status, 'Unseen receipt may not be acknowledged');

$expired = new WP_REST_Request('stripe', str_replace('invoice.created', 'payment_intent.succeeded', $event),
    ['stripe-signature' => 't=1600000000,v1='.str_repeat('a',64)]);
expectEvidence(400, WebhookController::handle($expired)->status, 'Expired signature retains upstream rejection');
$invalid = PaymentEvidence::claim(1)[0];
expectEvidence('invalid', $invalid['verification'], 'Expired signed delivery quarantined as invalid');
expectEvidence(false, $invalid['payment_confirmed'], 'Invalid signature cannot add a payer');
PaymentEvidence::acknowledge([$invalid['delivery_id']]);
$broken = PaymentEvidence::receive('paypal', "\xFF broken JSON", ['paypal-transmission-id'=>'fixture'], '/notify');
$broken->finish(false);
$packet = PaymentEvidence::claim(1)[0];
expectEvidence("\xFF broken JSON", base64_decode($packet['raw_body_base64'], true), 'Unparseable non-UTF8 bytes preserved exactly');
PaymentEvidence::acknowledge([$packet['delivery_id']]);

$config = ['mode'=>'live','client_id'=>'fixture'];
$transaction = ['s_order_id'=>'S-1','payment_method'=>'paypal_rest','transaction_id'=>'CAPTURE-A','payment_intent'=>'ORDER-WINNER','paid_at'=>'2026-11-30 05:00:00','gateway_config'=>ConfigEncryptor::encrypt($config)];
$transaction += ['status'=>'paid','amount'=>'12.34','currency'=>'USD','gateway_session'=>'{}'];
$wpdb->insert('test_payment_transactions', $transaction);

// The only simulated PayPal boundary is its remote signature verification response.
class EvidencePayPalGateway extends \PaymentGatewayAggregator\Gateways\PayPalRestGateway
{
    public function verifyCallbackSignature($rawBody, array $headers, array $config)
    {
        return ($headers['paypal-transmission-sig'] ?? '') === 'verified-fixture';
    }
}
$map = new ReflectionProperty(\PaymentGatewayAggregator\Core\GatewayFactory::class, 'map');
$map->setAccessible(true);
$map->setValue(null, array_merge($map->getValue(), ['paypal_rest' => EvidencePayPalGateway::class]));
$completed = json_encode(['id'=>'WHE-1','event_type'=>'PAYMENT.CAPTURE.COMPLETED','resource'=>[
    'id'=>'CAPTURE-A','supplementary_data'=>['related_ids'=>['order_id'=>'ORDER-WINNER']],
    'amount'=>['value'=>'12.34','currency_code'=>'USD'],
]], JSON_PRETTY_PRINT);
foreach (['incorrect', 'verified-fixture', 'verified-fixture'] as $signature) {
    $verified = $signature === 'verified-fixture';
    $reply = WebhookController::handle(new WP_REST_Request('paypal', $completed,
        ['paypal-transmission-sig'=>$signature,'paypal-transmission-id'=>'test-attempt']));
    expectEvidence($verified ? 200 : 400, $reply->status, 'PayPal provider response preserved');
    $packet = PaymentEvidence::claim(1)[0];
    $exportDeliveries[] = $packet;
    expectEvidence($verified ? 'S-1' : null, $packet['s_order_id'], 'Only verified matching PayPal delivery attached');
    expectEvidence($verified, $packet['payment_confirmed'], 'Webhook arriving after reconciliation can confirm the winner');
    expectEvidence($verified ? 'verified' : 'unverified', $packet['verification'], 'PayPal verification provenance');
    PaymentEvidence::acknowledge([$packet['delivery_id']]);
}
expectEvidence(1, (int)$wpdb->get_var('SELECT COUNT(*) FROM test_payment_webhook_events'), 'Provider dedup is independent of HTTP receipt count');
foreach ([['CAPTURE-B',false], ['CAPTURE-A',true]] as [$capture,$confirmed]) {
    $receipt = PaymentEvidence::receive('paypal_rest', '{"id":"WH-received"}', ['paypal-transmission-id'=>'http-delivery'], '/notify/paypal');
    $receipt->markVerified();
    $receipt->matchWebhook($transaction, $config, 'ORDER-WINNER', ['event_status'=>'paid','transaction_id'=>$capture,'amount_minor'=>1234,'currency'=>'USD']);
    $receipt->finish(true);
    $record = PaymentEvidence::claim(1)[0];
    expectEvidence($confirmed, $record['payment_confirmed'], 'Only winner can supply payer identity');
    expectEvidence($confirmed ? 'S-1' : null, $record['s_order_id'], 'Wrong capture quarantined');
    PaymentEvidence::acknowledge([$record['delivery_id']]);
}
$queryBody = "{ \"id\" : \"ORDER-WINNER\" }";
PaymentEvidence::recordQuery($transaction, 'paypal_order', $queryBody);
PaymentEvidence::recordQuery($transaction, 'paypal_order', $queryBody);
$queried = PaymentEvidence::claim(3);
expectEvidence(1, count($queried), 'Retry of same authenticated component has one receipt');
expectEvidence('authenticated', $queried[0]['verification'], 'Provider API query authenticated');
expectEvidence($queryBody, base64_decode($queried[0]['raw_body_base64']), 'Unchanged query response');
PaymentEvidence::acknowledge([$queried[0]['delivery_id']]);
PaymentEvidence::recordQuery($transaction, 'paypal_order', $queryBody);
expectEvidence([], PaymentEvidence::claim(20), 'Component dedup survives acknowledgement');
$oversized = substr($event, 0, -1) . ', "padding": "' . str_repeat('q', PaymentEvidence::LARGE_BODY_BYTES) . '"}';
for ($i = 0; $i < PaymentEvidence::LARGE_UNVERIFIED_WINDOW; $i++) {
    $reply = WebhookController::handle(new WP_REST_Request('stripe', $oversized, $headers));
    expectEvidence(200, $reply->status, 'Large signed-shape ignored provider messages fit their own admission class');
}
$received = PaymentEvidence::claim(20);
expectEvidence(PaymentEvidence::LARGE_UNVERIFIED_WINDOW, count($received), 'Large unverified admission capacity');
foreach ($received as $packet) {
    expectEvidence($oversized, base64_decode($packet['raw_body_base64']), 'Large ignored event retained byte-for-byte');
}
PaymentEvidence::acknowledge(array_column($received,'delivery_id'));
expectEvidence(503, WebhookController::handle(new WP_REST_Request('stripe', $oversized, $headers))->status, 'Large quarantine traffic bounded while full');
$valid = PaymentEvidence::receive('paypal', $oversized, [], '/notify');
$valid->markVerified();
$valid->finish(true);
$large = PaymentEvidence::claim(1)[0];
expectEvidence($oversized, base64_decode($large['raw_body_base64']), 'Verified oversized body preserved in full');
PaymentEvidence::acknowledge([$large['delivery_id']]);
for ($i = 0; $i < PaymentEvidence::UNVERIFIED_WINDOW; ++$i) {
    $wpdb->insert('test_payment_evidence', ['delivery_id'=>wp_generate_uuid4(), 'state'=>'acked','available_at'=>gmdate('Y-m-d H:i:s'),'created_at'=>gmdate('Y-m-d H:i:s')]);
}
$limited = PaymentEvidence::receive('paypal', '{}', [], '/notify');
$limited->finish(true);
expectEvidence([], PaymentEvidence::claim(20), 'Quarantine admission budget bounds unsigned or inconclusive traffic');
$valid = PaymentEvidence::receive('paypal', '{}', [], '/notify');
$valid->markVerified();
$valid->finish(true);
expectEvidence(1, count(PaymentEvidence::claim(20)), 'Verified traffic survives a full quarantine');
$busy = WebhookController::handle(new WP_REST_Request('stripe', $event, $headers));
expectEvidence(503, $busy->status, 'An ignored real event cannot receive a silent 2xx during saturation');
expectEvidence('60', $busy->headers['Retry-After'], 'A bounded retry delay is returned');
$wpdb->pdo->exec("UPDATE test_payment_evidence SET created_at='2000-01-01'");
expectEvidence(200, WebhookController::handle(new WP_REST_Request('stripe', $oversized, $headers))->status, 'Large ignored event redelivers after its window reopens');
$lateLarge = PaymentEvidence::claim(1)[0];
expectEvidence($oversized, base64_decode($lateLarge['raw_body_base64']), 'Oversized redelivery preserved in full');
PaymentEvidence::acknowledge([$lateLarge['delivery_id']]);
expectEvidence(200, WebhookController::handle(new WP_REST_Request('stripe', $event, $headers))->status, 'Redelivery succeeds after capacity recovers');
expectEvidence($event, base64_decode(PaymentEvidence::claim(1)[0]['raw_body_base64']), 'Previously throttled delivery archived');
$wpdb->insert('test_payment_evidence', ['delivery_id'=>wp_generate_uuid4(),'envelope'=>'corrupt','state'=>'ready',
    'available_at'=>'2000-01-01','created_at'=>'2000-01-01']);
expectEvidence(200, WebhookController::handle(new WP_REST_Request('stripe', $event, $headers))->status, 'New delivery queued after corrupted item');
expectEvidence(1, count(PaymentEvidence::claim(20)), 'Unable to decrypt an earlier item does not block subsequent delivery');

if (in_array('--export-deliveries', $argv, true)) {
    echo json_encode($exportDeliveries, JSON_THROW_ON_ERROR);
} else {
    echo "PASS raw byte retention, signature provenance, winner association, encryption, dual authorization, leasing, idempotent ACK and query deduplication\n";
}
