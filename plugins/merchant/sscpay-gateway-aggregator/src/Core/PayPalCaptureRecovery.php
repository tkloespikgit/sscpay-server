<?php

namespace PaymentGatewayAggregator\Core;

use PaymentGatewayAggregator\Gateways\AbstractPayPalGateway;
use RuntimeException;

if (!defined('ABSPATH')) {
    exit;
}

final class PayPalCaptureRecovery
{
    /** 以本站留存的 Order 编号核实收款，支持成功通知指向较早的付款尝试。 */
    public static function confirm(array $transaction, string $externalRef, AbstractPayPalGateway $gateway, ?array $event = null): array
    {
        if ($event !== null && (($event['event_status'] ?? null) !== 'paid'
            || !is_string($event['event_id'] ?? null) || trim($event['event_id']) === '')) {
            throw new RuntimeException('PayPal 旧单恢复只接受带事件编号的成功扣款通知');
        }
        $reference = PaymentSessionReferences::findReference($externalRef);
        if ($reference && $reference['s_order_id'] !== $transaction['s_order_id']) {
            throw new RuntimeException('PayPal 支付引用属于其他订单');
        }
        $orderId = $reference['session_ref'] ?? $transaction['payment_intent'];
        if (!$reference && !in_array($externalRef, [$orderId, $transaction['transaction_id'] ?? null], true)) {
            throw new RuntimeException('PayPal 支付引用未绑定到该订单');
        }
        $session = $reference ? PaymentSessionReferences::decodeSessionData($reference) : TransactionManager::getGatewaySession($transaction);
        if (($session['order_id'] ?? $orderId) !== $orderId || ($session['external_ref'] ?? $orderId) !== $orderId) {
            throw new RuntimeException('PayPal Order 与本地付款会话不一致');
        }

        $proof = $gateway->confirmCapturedOrder($orderId, $transaction);
        $captureId = $proof['transaction_id'];
        $currentCapture = $orderId === $transaction['payment_intent'] ? ($transaction['transaction_id'] ?? null) : null;
        if (!in_array($externalRef, [$orderId, $captureId], true)
            || (!empty($currentCapture) && $currentCapture !== $captureId)
            || (!empty($session['transaction_id']) && $session['transaction_id'] !== $captureId)) {
            throw new RuntimeException('PayPal Capture 与本地支付引用不一致');
        }
        if ($event !== null && (!in_array($event['external_ref'], [$orderId, $captureId], true)
            || $event['transaction_id'] !== $captureId || $event['amount_minor'] !== $proof['amount_minor']
            || $event['currency'] !== $proof['currency'])) {
            throw new RuntimeException('PayPal 通知与原订单实收凭证不一致');
        }

        return $proof + [
            'event_status' => 'paid',
            'event_id' => $event['event_id'] ?? null,
            'external_ref' => $orderId,
            'source' => 'paypal_capture_recovery',
        ];
    }
}
