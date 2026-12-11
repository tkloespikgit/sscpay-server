<?php

namespace PaymentGatewayAggregator\Core;

use PaymentGatewayAggregator\Gateways\StripeGateway;
use RuntimeException;

if (!defined('ABSPATH')) {
    exit;
}

final class StripePaymentRecovery
{
    /** 本地引用决定要查的会话。Webhook 的订单元数据只用于查找，不能作为实收依据。 */
    public static function confirm(array $transaction, string $externalRef, StripeGateway $gateway, ?array $event = null): array
    {
        if ($event !== null && $event['event_status'] !== 'paid') {
            throw new RuntimeException('旧单恢复只接受成功付款事件');
        }
        $reference = PaymentSessionReferences::findReference($externalRef);
        if ($reference && $reference['s_order_id'] !== $transaction['s_order_id']) {
            throw new RuntimeException('Stripe 支付引用属于其他订单');
        }
        $sessionId = $reference['session_ref'] ?? $transaction['_pga_matched_session_ref'] ?? $transaction['payment_intent'];
        $proof = $gateway->confirmCapturedSession($sessionId);
        $intentId = $proof['transaction_id'];
        $sessionData = $reference ? PaymentSessionReferences::decodeSessionData($reference) : TransactionManager::getGatewaySession($transaction);
        $currentIntent = $sessionId === $transaction['payment_intent'] ? ($transaction['transaction_id'] ?? null) : null;
        if (!in_array($externalRef, [$sessionId, $intentId], true)
            || (!empty($currentIntent) && $currentIntent !== $intentId)
            || (!empty($sessionData['transaction_id']) && $sessionData['transaction_id'] !== $intentId)) {
            throw new RuntimeException('Stripe 实收凭证与本地支付引用不一致');
        }
        if (!CurrencyManager::amountsMatch($transaction['amount'], $transaction['currency'], $proof['amount_minor'], $proof['currency'])) {
            throw new RuntimeException('Stripe 实收金额或币种与订单不一致');
        }
        if ($event !== null && (!in_array($event['external_ref'], [$sessionId, $intentId], true)
            || $event['transaction_id'] !== $intentId || $event['amount_minor'] !== $proof['amount_minor']
            || $event['currency'] !== $proof['currency'])) {
            throw new RuntimeException('Stripe 通知与原支付会话的实收凭证不一致');
        }
        return $proof + [
            'event_status' => 'paid',
            'event_id' => $event['event_id'] ?? null,
            'external_ref' => $sessionId,
            'source' => 'stripe_capture_recovery',
        ];
    }
}
