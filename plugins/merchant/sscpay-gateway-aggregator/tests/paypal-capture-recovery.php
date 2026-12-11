<?php
/** Exercise the authenticated, read-only recovery of an existing PayPal Order. */
use PaymentGatewayAggregator\Core\GatewayFactory;
use PaymentGatewayAggregator\Core\PayPalCaptureRecovery;

if (PHP_SAPI !== 'cli') { exit(1); }
define('ABSPATH', dirname(__DIR__) . '/');
define('ARRAY_A', 'ARRAY_A');
require ABSPATH . 'vendor/autoload.php';
require __DIR__ . '/PluginTestDatabase.php';

function get_transient($key) { return 'fixture-access-token'; }
function wp_remote_get($url, $options)
{
    $expected = 'https://api-m.sandbox.paypal.com/v2/checkout/orders/ORDER1';
    if ($url !== $expected || $options['headers']['Authorization'] !== 'Bearer fixture-access-token') {
        throw new LogicException('Unexpected PayPal request');
    }
    ++$GLOBALS['reads'];
    return $GLOBALS['order'];
}
function is_wp_error($response) { return false; }
function wp_remote_retrieve_response_code($response) { return 200; }
function wp_remote_retrieve_body($response) { return json_encode($response); }
function mustReject(callable $operation, string $scenario): void
{
    try {
        $operation();
    } catch (RuntimeException $e) {
        return;
    }
    throw new LogicException('Accepted ' . $scenario);
}

$wpdb = new PluginTestDatabase([
    'payment_session_references' => 'ref_hash TEXT UNIQUE,external_ref TEXT,s_order_id TEXT,session_ref TEXT,session_data TEXT',
]);
$reads = 0;
$money = ['value' => '12.50', 'currency_code' => 'USD'];
$capture = ['id' => 'CAPTURE1', 'status' => 'COMPLETED', 'final_capture' => true, 'amount' => $money];
$unit = ['payments' => ['captures' => [$capture]], 'amount' => $money, 'invoice_id' => 'INVOICE'];
$paid = ['id' => 'ORDER1', 'intent' => 'CAPTURE', 'status' => 'COMPLETED', 'purchase_units' => [$unit]];
$order = $paid;
$config = ['env' => 'sandbox', 'client_id' => 'client', 'client_secret' => 'secret'];
$tx = ['s_order_id' => 'LOCAL', 'payment_intent' => 'ORDER1', 'gateway_session' => '{"order_id":"ORDER1"}',
    'status' => 'expired', 'amount' => '12.5000', 'currency' => 'USD', 'invoice_number' => 'INVOICE'];
$event = ['event_status' => 'paid', 'event_id' => 'EVENT1', 'external_ref' => 'ORDER1',
    'transaction_id' => 'CAPTURE1', 'amount_minor' => 1250, 'currency' => 'USD'];
foreach (['paypal_js', 'paypal_rest'] as $method) {
    $tx['payment_method'] = $method;
    $gateway = GatewayFactory::create($method, $config);
    $proof = PayPalCaptureRecovery::confirm($tx, 'ORDER1', $gateway);
    if ($proof['event_status'] !== 'paid' || $proof['transaction_id'] !== 'CAPTURE1'
        || $proof['amount_minor'] !== 1250 || $proof['currency'] !== 'USD' || $proof['external_ref'] !== 'ORDER1') {
        throw new LogicException('Missing capture identity or gross amount for ' . $method);
    }
}
if ($reads !== 2) { throw new LogicException('Expected one Order GET per confirmation'); }

$badOrders = [
    'different order' => ['id' => 'ORDER2'],
    'approval without capture' => ['status' => 'APPROVED', 'purchase_units' => [array_merge($unit, ['payments' => []])]],
    'authorization' => ['intent' => 'AUTHORIZE'],
    'ambiguous units' => ['purchase_units' => [$unit, $unit]],
    'different invoice' => ['purchase_units' => [array_merge($unit, ['invoice_id' => 'OTHER'])]],
];
foreach ([
    'non-final capture' => ['final_capture' => false],
    'pending' => ['status' => 'PENDING'],
    'partially refunded' => ['status' => 'PARTIALLY_REFUNDED'],
    'unrelated parent' => ['supplementary_data' => ['related_ids' => ['order_id' => 'ORDER2']]],
    'short payment' => ['amount' => ['value' => '11.50', 'currency_code' => 'USD']],
    'wrong currency' => ['amount' => ['value' => '12.50', 'currency_code' => 'EUR']],
] as $label => $changes) {
    $badOrders[$label] = ['purchase_units' => [array_merge($unit, ['payments' => ['captures' => [array_merge($capture, $changes)]]])]];
}
foreach (['multiple captures' => ['captures' => [$capture, $capture]], 'refund' => ['captures' => [$capture], 'refunds' => [['id' => 'R1']]]] as $label => $payments) {
    $badOrders[$label] = ['purchase_units' => [array_merge($unit, ['payments' => $payments])]];
}
foreach ($badOrders as $label => $changes) {
    $order = array_merge($paid, $changes);
    mustReject(static function () use ($gateway, $tx) { PayPalCaptureRecovery::confirm($tx, 'ORDER1', $gateway); }, $label);
}
$order = $paid;
foreach (['external_ref' => 'UNKNOWN', 'transaction_id' => 'WRONG', 'amount_minor' => 1251, 'currency' => 'EUR', 'event_status' => 'failed', 'event_id' => ''] as $field => $invalid) {
    $changed = array_merge($event, [$field => $invalid]);
    mustReject(static function () use ($gateway, $tx, $changed) { PayPalCaptureRecovery::confirm($tx, 'ORDER1', $gateway, $changed); }, 'conflicting event ' . $field);
}
foreach (['transaction_id' => 'OTHER', 'gateway_session' => '{"order_id":"OTHER"}'] as $field => $invalid) {
    $changed = array_merge($tx, [$field => $invalid]);
    mustReject(static function () use ($gateway, $changed) { PayPalCaptureRecovery::confirm($changed, 'ORDER1', $gateway); }, 'conflicting local ' . $field);
}

$wpdb->insert('test_payment_session_references', [
    'ref_hash' => hash('sha256', 'ORDER1'), 'external_ref' => 'ORDER1', 's_order_id' => 'LOCAL',
    'session_ref' => 'ORDER1', 'session_data' => '{"order_id":"ORDER1"}',
]);
$tx['payment_intent'] = 'LATER-ORDER';
$tx['gateway_session'] = '{"order_id":"LATER-ORDER"}';
$proof = PayPalCaptureRecovery::confirm($tx, 'ORDER1', $gateway, $event);
if ($proof['event_id'] !== 'EVENT1' || $proof['external_ref'] !== 'ORDER1') {
    throw new LogicException('Historical PayPal attempt lost its verified event or Order identity');
}
$tx['s_order_id'] = 'OTHER-LOCAL';
mustReject(static function () use ($gateway, $tx) { PayPalCaptureRecovery::confirm($tx, 'ORDER1', $gateway); }, 'other local order');
echo "PASS PayPal capture recovery with read-only provider evidence and historical references\n";
