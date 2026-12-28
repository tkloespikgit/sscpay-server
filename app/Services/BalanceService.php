<?php

namespace App\Services;

use App\Exceptions\BalanceOperationException;
use App\Exceptions\UnsettledReversalException;
use App\Models\CombinedReceipt;
use App\Models\GatewayRefund;
use App\Models\Merchant;
use App\Models\MerchantBalanceTransaction;
use App\Models\MerchantFundFreeze;
use App\Models\MerchantWithdrawal;
use App\Models\Order;
use App\Models\OrderAccountingTask;
use App\Models\OrderDisputeEvent;
use App\Models\OrderRefund;
use App\Models\OrderSettlement;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 商户余额账务服务：所有会改动商户余额/冻结余额的操作都必须经过这里，
 * 保证「事务 + 行锁 + 幂等 + 统一流水台账」四件事：
 *
 *   - 事务/行锁：每个写操作在 DB::transaction 内先 lockForUpdate 锁住商户行，
 *     避免并发下的余额竞态（两笔退款同时读到旧余额）。
 *   - 幂等：自动入账用 idempotency_key 唯一约束兜底，重复事件不会重复入账。
 *   - 台账：每一次总余额增减都落一条 merchant_balance_transactions。
 *
 * 记账口径统一 USD。金额一律用 bcmath 字符串运算，避免浮点误差。
 * 余额允许为负（退款/拒付可能超过当前余额），但提现不能超过可用余额。
 */
class BalanceService
{
    /** 旧网关退款凭证已将此提示作为待核对原因保存。 */
    public const ALREADY_REFUNDED_MESSAGE = '该订单已全额退款并完成扣款，不能重复退款。';

    public function __construct(private readonly OrderLifecycleService $lifecycle) {}

    /**
     * 按净结算金额入账；新单进入待结算，旧单仍直接可提现。同一订单仅入账一次。
     * 与状态事务分开执行；若有外层账务事务，必须先锁商户、再锁订单。
     *
     * @return MerchantBalanceTransaction|null 已入过账则返回 null
     */
    public function creditForPaidOrder(Order $order): ?MerchantBalanceTransaction
    {
        $key = 'order_paid:'.$order->id;

        return $this->mutate($order->merchant_id, function (Merchant $merchant) use ($order, $key) {
            $fresh = Order::query()->withoutGlobalScopes()->where('merchant_id', $merchant->id)
                ->lockForUpdate()->findOrFail($order->id);
            $this->assertFiatOrder($fresh);

            if ($fresh->isCombinedReceipt() && ! CombinedReceipt::forMerchant($merchant->id)
                ->where('order_id', $fresh->id)->where('source', 'platform')->whereNotNull('reconciled_at')->exists()) {
                throw new BalanceOperationException(__('combined_receipt.no_balance'));
            }

            $exists = MerchantBalanceTransaction::query()
                ->withoutGlobalScopes()
                ->where('idempotency_key', $key)
                ->exists();

            if ($exists) {
                return null;
            }

            $amount = (string) $fresh->settlement_amount;
            $attributes = [
                'order_id' => $fresh->id,
                'idempotency_key' => $key,
            ];

            if ($fresh->settlement_mode !== null) {
                $startedAt = $fresh->settlement_mode === 'immediate' ? ($fresh->paid_at ?? now()) : null;
                $merchant->pending_settlement_balance = bcadd((string) $merchant->pending_settlement_balance, $amount, 2);
                $attributes['pending_settlement_change'] = $amount;
                $settlement = OrderSettlement::query()->create([
                    'merchant_id' => $merchant->id,
                    'order_id' => $fresh->id,
                    'amount' => $amount,
                    'remaining_amount' => $amount,
                    'mode' => $fresh->settlement_mode,
                    'cycle_days' => $fresh->settlement_days,
                    'reserve_percent' => $fresh->reserve_percent ?? '0',
                    'reserve_days' => $fresh->reserve_days ?? 0,
                    'status' => $startedAt ? OrderSettlement::STATUS_PENDING : OrderSettlement::STATUS_WAITING_SHIPMENT,
                    'started_at' => $startedAt,
                    'due_at' => $startedAt?->copy()->addSeconds((int) $fresh->settlement_days * 86400),
                ]);
            }

            $transaction = $this->writeLedger($merchant, MerchantBalanceTransaction::TYPE_ORDER_PAID, $amount, $attributes);

            if (isset($settlement)) {
                $this->startShipmentCycle($fresh, $settlement);
                $this->settleLockedOrder($merchant, $fresh, $settlement);
                $this->lifecycle->sync($fresh);
            }

            return $transaction;
        });
    }

    public function startSettlementForShippedOrder(Order $order): void
    {
        $this->mutate($order->merchant_id, function (Merchant $merchant) use ($order): void {
            $fresh = Order::query()->withoutGlobalScopes()->where('merchant_id', $merchant->id)
                ->lockForUpdate()->findOrFail($order->id);
            $this->assertFiatOrder($fresh);

            $settlement = OrderSettlement::query()->withoutGlobalScopes()->where('merchant_id', $merchant->id)
                ->where('order_id', $fresh->id)->lockForUpdate()->first();

            if (! $settlement) {
                $this->lifecycle->sync($fresh);

                return;
            }

            $this->startShipmentCycle($fresh, $settlement);
            $this->settleLockedOrder($merchant, $fresh, $settlement);
            $this->lifecycle->sync($fresh);
        });
    }

    public function settleOrder(OrderSettlement $settlement): bool
    {
        return $this->mutate($settlement->merchant_id, function (Merchant $merchant) use ($settlement): bool {
            $order = Order::query()->withoutGlobalScopes()->where('merchant_id', $merchant->id)
                ->lockForUpdate()->findOrFail($settlement->order_id);
            $fresh = OrderSettlement::query()->withoutGlobalScopes()->where('merchant_id', $merchant->id)
                ->where('order_id', $order->id)->lockForUpdate()->findOrFail($settlement->id);

            return $this->settleLockedOrder($merchant, $order, $fresh);
        });
    }

    private function startShipmentCycle(Order $order, OrderSettlement $settlement): void
    {
        if ($settlement->status !== OrderSettlement::STATUS_WAITING_SHIPMENT
            || ! in_array($order->status, ['paid', 'pending_settlement', 'shipped', 'completed', 'partially_refunded', 'disputing', Order::STATUS_DISPUTE_REVIEW], true)) {
            return;
        }

        $shipping = $order->shipping()->withoutGlobalScopes()->where('merchant_id', $order->merchant_id)
            ->whereNull('order_shippings.deleted_at')
            ->oldest('created_at')->first();

        if (! $shipping) {
            return;
        }

        $startedAt = $shipping->created_at->copy();

        if ($order->paid_at && $order->paid_at->greaterThan($startedAt)) {
            $startedAt = $order->paid_at->copy();
        }

        $settlement->update([
            'status' => OrderSettlement::STATUS_PENDING,
            'started_at' => $startedAt,
            'due_at' => $startedAt->copy()->addSeconds($settlement->cycle_days * 86400),
        ]);
    }

    /** 商户、订单、结算记录已按顺序锁定；只做本地账务，禁止外部副作用。 */
    private function settleLockedOrder(Merchant $merchant, Order $order, OrderSettlement $settlement): bool
    {
        $this->assertFiatOrder($order);

        if ($settlement->status !== OrderSettlement::STATUS_PENDING
            || ! $settlement->due_at || $settlement->due_at->isFuture()
            || ! in_array($order->status, ['paid', 'pending_settlement', 'shipped', 'completed', 'partially_refunded'], true)
            || $this->lifecycle->isBlocked($order)) {
            return false;
        }

        $amount = (string) $settlement->remaining_amount;
        $reserve = $settlement->reserve_days > 0
            ? bcmul($amount, bcdiv((string) $settlement->reserve_percent, '100', 8), 2)
            : '0.00';
        $settledAt = now();
        $freeze = null;

        if (bccomp($reserve, '0', 2) > 0) {
            $freeze = MerchantFundFreeze::query()->create([
                'merchant_id' => $merchant->id,
                'order_id' => $order->id,
                'amount' => $reserve,
                'remaining_amount' => $reserve,
                'status' => MerchantFundFreeze::STATUS_FROZEN,
                'reason' => __('settlement.reserve.auto_reason'),
                'frozen_at' => $settledAt,
                'release_at' => $settledAt->copy()->addSeconds($settlement->reserve_days * 86400),
            ]);
        }

        $merchant->pending_settlement_balance = bcsub((string) $merchant->pending_settlement_balance, $amount, 2);
        $merchant->frozen_balance = bcadd((string) $merchant->frozen_balance, $reserve, 2);
        $settlement->update([
            'status' => OrderSettlement::STATUS_SETTLED,
            'remaining_amount' => '0.00',
            'reserve_amount' => $reserve,
            'available_amount' => bcsub($amount, $reserve, 2),
            'settled_at' => $settledAt,
        ]);
        $this->writeLedger($merchant, MerchantBalanceTransaction::TYPE_ORDER_SETTLEMENT, '0.00', [
            'order_id' => $order->id,
            'fund_freeze_id' => $freeze?->id,
            'pending_settlement_change' => '-'.$amount,
            'frozen_change' => $reserve,
            'idempotency_key' => 'order_settlement:'.$order->id,
        ]);
        $this->lifecycle->sync($order);

        return true;
    }

    /**
     * 可以执行退款的订单状态。
     *
     * refunded 也在列内，是为了支持「补录」：网关推送 refunded 时本系统只改了
     * 订单状态、钱还挂在商户余额上（历史行为，见 OrderPaymentStatusService），
     * 这些订单必须还能把账扣平。真正防重复扣款的是 refunded_amount < amount
     * 这个条件（见 assertRefundable()），不是状态本身。
     */
    private const REFUNDABLE_STATUSES = ['paid', 'pending_settlement', 'shipped', 'completed', 'partially_refunded', 'refunded'];

    /** 部分退款可人工确认剩余本金；refunded 仅在退款已全额记账后补扣拒付费。 */
    private const CHARGEBACKABLE_STATUSES = ['paid', 'pending_settlement', 'shipped', 'completed', 'partially_refunded', 'refunded', 'chargeback'];

    /**
     * 退款（支持部分退款）。amountOriginal 为订单原币种金额，
     * 换算成 USD 记账，并按支付方式收取固定退款手续费（USD）。
     * 退款本金受该单实际净入账上限约束，固定手续费另计。
     *
     * @param  ?User  $operator  操作人；网关回调自动入账时为 null（系统行为）
     * @param  ?string  $idempotencyKey  幂等键前缀，自动入账时必传：余额流水表对该列
     *                                   有唯一索引，是防重复扣款的数据库层兜底。
     *                                   人工退款留空——同一订单本来就允许多次部分退款。
     */
    public function refund(Order $order, string|float $amountOriginal, ?User $operator, ?string $reason = null, ?string $idempotencyKey = null): OrderRefund
    {
        $amountOriginal = $this->normalize($amountOriginal);

        if (bccomp($amountOriginal, '0', 2) <= 0) {
            throw new BalanceOperationException('退款金额必须大于 0。');
        }

        return $this->mutate($order->merchant_id, function (Merchant $merchant) use ($order, $amountOriginal, $operator, $reason, $idempotencyKey) {
            $fresh = Order::query()->withoutGlobalScopes()->where('merchant_id', $merchant->id)->lockForUpdate()->findOrFail($order->id);

            if ($idempotencyKey !== null) {
                $previous = $fresh->balanceTransactions()->withoutGlobalScopes()->where('merchant_id', $merchant->id)
                    ->where('idempotency_key', $idempotencyKey.':principal')->first();
                if ($previous) {
                    $refund = $fresh->refunds()->withoutGlobalScopes()->where('merchant_id', $merchant->id)->find($previous->order_refund_id);
                    if (! $refund || bccomp((string) $refund->amount, $amountOriginal, 2) !== 0) {
                        throw new BalanceOperationException(__('admin.finance.chargeback.refund_accounting_mismatch'));
                    }

                    return $refund;
                }
            }

            $this->assertRefundable($fresh, $operator === null && $idempotencyKey !== null);

            $quote = $this->refundQuote($fresh, $amountOriginal);
            $amountUsd = $quote['amount_usd'];
            $principal = $quote['principal_deducted_usd'];
            $fee = $quote['fee'];
            $bucketChanges = bccomp($principal, '0', 2) > 0 ? $this->consumeOrderFunds($merchant, $fresh, $principal) : [];

            $refund = OrderRefund::query()->create([
                'merchant_id' => $fresh->merchant_id,
                'order_id' => $fresh->id,
                'currency' => $fresh->currency,
                'amount' => $amountOriginal,
                'exchange_rate' => $fresh->exchange_rate,
                'amount_usd' => $amountUsd,
                'principal_deducted_usd' => $principal,
                'fee' => $fee,
                'operator_id' => $operator?->id,
                'reason' => $reason,
            ]);

            // 扣退款本金
            $this->writeLedger($merchant, MerchantBalanceTransaction::TYPE_REFUND, bcsub('0', $principal, 2), array_merge($bucketChanges, [
                'order_id' => $fresh->id,
                'order_refund_id' => $refund->id,
                'operator_id' => $operator?->id,
                'reason' => $reason,
                'idempotency_key' => $idempotencyKey ? $idempotencyKey.':principal' : null,
            ]));

            // 扣退款手续费（>0 才落）
            if (bccomp($fee, '0', 2) > 0) {
                $this->writeLedger($merchant, MerchantBalanceTransaction::TYPE_REFUND_FEE, '-'.$fee, [
                    'order_id' => $fresh->id,
                    'order_refund_id' => $refund->id,
                    'operator_id' => $operator?->id,
                    'idempotency_key' => $idempotencyKey ? $idempotencyKey.':fee' : null,
                ]);
            }

            $fresh->refunded_amount = bcadd((string) $fresh->refunded_amount, $amountOriginal, 2);
            $this->lifecycle->sync($fresh);

            return $refund;
        });
    }

    /**
     * 拒付扣减未退款的 USD 本金及固定拒付费；已全额退款时仅补扣拒付费。
     * 部分退款经人工确认后扣剩余本金及拒付费；保留原退款记录与手续费。
     *
     * @param  ?User  $operator  操作人；网关回调自动入账时为 null（系统行为）
     * @param  ?string  $idempotencyKey  幂等键前缀，说明见 refund()
     */
    public function chargeback(Order $order, ?User $operator, ?string $reason = null, ?string $idempotencyKey = null): void
    {
        $this->assertChargebackable($order, $operator);

        $this->mutate($order->merchant_id, function (Merchant $merchant) use ($order, $operator, $reason, $idempotencyKey) {
            // 在锁内重新读取订单最新状态/退款额：等锁期间订单可能已被另一笔并发的
            // 退款/拒付改变状态，不能只信外层（加锁前）读到的旧值，否则会对同一笔
            // 订单重复扣款（如退款已发生后又被拒付扣了全额）。
            $fresh = Order::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($order->id);

            $this->assertChargebackable($fresh, $operator);

            if ((int) $fresh->merchant_id !== (int) $merchant->id) {
                throw new BalanceOperationException(__('settlement.errors.order_merchant_mismatch'));
            }

            $fullyRefunded = bccomp((string) $fresh->refunded_amount, '0', 2) > 0
                && bccomp((string) $fresh->refunded_amount, (string) $fresh->amount, 2) === 0;
            $amountUsd = $this->chargebackPrincipalAmount($fresh);
            $method = $fresh->paymentMethodConfig();
            $fee = (string) ($fresh->chargeback_fee_snapshot ?? $method?->chargeback_fee ?? '0');

            if (! $fullyRefunded && $fresh->settlement_mode !== null) {
                $this->creditForPaidOrder($fresh);
                $merchant->refresh();
            }
            $bucketChanges = bccomp($amountUsd, '0', 2) === 0 ? [] : $this->consumeOrderFunds($merchant, $fresh, $amountUsd);

            // 全额退款转拒付也保留零本金凭证，统一作为防重和可靠待办的结清证据。
            $this->writeLedger($merchant, MerchantBalanceTransaction::TYPE_CHARGEBACK, bcsub('0', $amountUsd, 2), array_merge($bucketChanges, [
                'order_id' => $fresh->id,
                'operator_id' => $operator?->id,
                'reason' => $reason,
                'idempotency_key' => $idempotencyKey ? $idempotencyKey.':principal' : null,
            ]));

            if (bccomp($fee, '0', 2) > 0) {
                $this->writeLedger($merchant, MerchantBalanceTransaction::TYPE_CHARGEBACK_FEE, '-'.$fee, [
                    'order_id' => $fresh->id,
                    'operator_id' => $operator?->id,
                    'reason' => $reason,
                    'idempotency_key' => $idempotencyKey ? $idempotencyKey.':fee' : null,
                ]);
            }

            $fresh->status = 'chargeback';
            $fresh->save();
            $this->lifecycle->sync($fresh);
        });
    }

    /**
     * 本次拒付应扣的 USD 本金。部分退款按实际退款凭证及台账扣除，保留分次换汇的尾差。
     * 执行扣款时调用方必须已锁商户和订单；后台也复用此方法展示扣款预览。
     */
    public function chargebackPrincipalAmount(Order $order): string
    {
        $this->assertFiatOrder($order);

        if (bccomp((string) $order->refunded_amount, '0', 2) === 0) {
            return (string) $order->converted_amount;
        }

        if (bccomp((string) $order->refunded_amount, (string) $order->amount, 2) === 0) {
            return '0.00';
        }

        return $this->refundAccounting($order)['available_principal'];
    }

    /** @return array{amount_usd: string, principal_deducted_usd: string, fee: string} */
    public function refundQuote(Order $order, string $amountOriginal): array
    {
        $this->assertFiatOrder($order);
        $remaining = $order->refundableAmount();
        if (bccomp($amountOriginal, '0', 2) <= 0 || bccomp((string) $order->amount, '0', 2) <= 0) {
            throw new BalanceOperationException('退款金额与订单金额必须大于 0。');
        }
        if (bccomp($amountOriginal, $remaining, 2) > 0) {
            throw new BalanceOperationException("退款金额超过剩余可退金额（剩余 {$remaining} {$order->currency}）。");
        }

        $accounting = $this->refundAccounting($order);
        $newOriginal = bcadd((string) $order->refunded_amount, $amountOriginal, 2);
        $cumulativeUsd = bcdiv(bcmul((string) $order->converted_amount, $newOriginal, 6), (string) $order->amount, 2);
        $amountUsd = bcsub($cumulativeUsd, $accounting['refunded_usd'], 2);
        if (bccomp($amountUsd, '0', 2) < 0) {
            throw new BalanceOperationException(__('admin.finance.chargeback.refund_accounting_mismatch'));
        }

        return [
            'amount_usd' => $amountUsd,
            'principal_deducted_usd' => bccomp($amountUsd, $accounting['available_principal'], 2) > 0 ? $accounting['available_principal'] : $amountUsd,
            'fee' => $this->refundFee($order),
        ];
    }

    public function refundFee(Order $order): string
    {
        return (string) ($order->refund_fee_snapshot ?? $order->paymentMethodConfig()?->refund_fee ?? '0.00');
    }

    /** 关联全额退款凭证前，只读核验原币、折美元总额和净入账本金。 */
    public function assertFullRefundAccounting(Order $order): void
    {
        $this->assertFiatOrder($order);
        $this->assertOriginalPayment($order);
        $accounting = $this->refundAccounting($order);
        if (! $order->isFullyRefunded()
            || bccomp($accounting['refunded_usd'], (string) $order->converted_amount, 2) !== 0
            || ! $accounting['principal_settled']) {
            throw new BalanceOperationException(__('admin.finance.chargeback.refund_accounting_mismatch'));
        }
    }

    /** @return array{refunded_usd: string, available_principal: string, principal_settled: bool} */
    private function refundAccounting(Order $order): array
    {
        $ledger = $order->balanceTransactions()->withoutGlobalScopes()->where('merchant_id', $order->merchant_id);
        $income = (clone $ledger)->where('type', MerchantBalanceTransaction::TYPE_ORDER_PAID)->get();
        if ($income->count() !== 1 || bccomp((string) $income->first()->amount, '0', 2) < 0) {
            throw new BalanceOperationException(__('admin.finance.refund.income_review'));
        }
        $refunds = $order->refunds()->withoutGlobalScopes()->where('merchant_id', $order->merchant_id)->get();
        $entries = $ledger->where('type', MerchantBalanceTransaction::TYPE_REFUND)->get()->groupBy('order_refund_id');
        if ($refunds->count() !== $entries->count()) {
            throw new BalanceOperationException(__('admin.finance.chargeback.refund_accounting_mismatch'));
        }

        $refundedOriginal = $refundedUsd = $deductedUsd = $legacyPrincipal = '0.00';
        foreach ($refunds as $refund) {
            $principal = (string) ($refund->principal_deducted_usd ?? $refund->amount_usd);
            $principalEntries = $entries->get($refund->id);
            if ($refund->currency !== $order->currency || bccomp((string) $refund->amount, '0', 2) <= 0
                || bccomp($principal, '0', 2) < 0 || bccomp($principal, (string) $refund->amount_usd, 2) > 0
                || $principalEntries?->count() !== 1 || bccomp(bcsub('0', $principal, 2), (string) $principalEntries->first()->amount, 2) !== 0) {
                throw new BalanceOperationException(__('admin.finance.chargeback.refund_accounting_mismatch'));
            }
            $refundedOriginal = bcadd($refundedOriginal, (string) $refund->amount, 2);
            $refundedUsd = bcadd($refundedUsd, (string) $refund->amount_usd, 2);
            $deductedUsd = bcadd($deductedUsd, $principal, 2);
            if ($refund->principal_deducted_usd === null) {
                $legacyPrincipal = bcadd($legacyPrincipal, $principal, 2);
            }
        }
        if (bccomp($refundedOriginal, (string) $order->refunded_amount, 2) !== 0
            || bccomp($refundedUsd, (string) $order->converted_amount, 2) > 0) {
            throw new BalanceOperationException(__('admin.finance.chargeback.refund_accounting_mismatch'));
        }

        $credited = (string) $income->first()->amount;
        $available = bcsub($credited, $deductedUsd, 2);
        // 旧版按退款折美元金额扣款，已扣本金可能超过净入账。新记录不得再超过该上限。
        $fullPrincipal = bccomp($legacyPrincipal, $credited, 2) > 0 ? $legacyPrincipal : $credited;

        return [
            'refunded_usd' => $refundedUsd,
            'available_principal' => bccomp($available, '0', 2) > 0 ? $available : '0.00',
            'principal_settled' => bccomp($deductedUsd, $fullPrincipal, 2) === 0,
        ];
    }

    /** Crypto balances must never enter the fiat balance ledger. */
    private function assertFiatOrder(Order $order): void
    {
        if ($order->payment_type !== 'fiat') {
            throw new BalanceOperationException(__('admin.finance.crypto_order_not_supported'));
        }
    }

    /**
     * 持有商户和订单锁时校验可退状态，历史已退款但未扣足的订单允许核对后补录。
     */
    private function assertRefundable(Order $order, bool $confirmedGatewayRefund): void
    {
        $this->assertFiatOrder($order);
        $this->assertOriginalPayment($order);

        if (! in_array($order->status, self::REFUNDABLE_STATUSES, true)
            && ! ($confirmedGatewayRefund && in_array($order->status, ['disputing', Order::STATUS_DISPUTE_REVIEW], true))) {
            throw new BalanceOperationException("当前订单状态「{$order->status}」不可退款，只有已收款的订单才能退款。");
        }

        if (self::hasChargebackLedger($order)) {
            throw new BalanceOperationException('该订单已完成拒付扣款，不能再退款。');
        }

        if ($order->status === 'refunded'
            && bccomp((string) $order->refunded_amount, (string) $order->amount, 2) >= 0) {
            throw new BalanceOperationException(self::ALREADY_REFUNDED_MESSAGE);
        }
    }

    /**
     * 订单当前是否还能拒付。只有尚未登记拒付结清凭证时才放行，
     * 防止查询将状态纠正为 paid 后重复扣款，同时支持补录网关拒付。
     *
     * @throws BalanceOperationException
     */
    private function assertChargebackable(Order $order, ?User $operator): void
    {
        $this->assertFiatOrder($order);
        $this->assertOriginalPayment($order);

        if (! in_array($order->status, self::CHARGEBACKABLE_STATUSES, true)) {
            throw new BalanceOperationException("当前订单状态「{$order->status}」不可拒付。");
        }

        if (bccomp((string) $order->refunded_amount, '0', 2) > 0
            && bccomp((string) $order->refunded_amount, (string) $order->amount, 2) < 0
            && $operator === null) {
            throw new BalanceOperationException(__('admin.finance.chargeback.partial_refund_requires_review'));
        }

        if (bccomp((string) $order->refunded_amount, '0', 2) < 0
            || bccomp((string) $order->refunded_amount, (string) $order->amount, 2) > 0) {
            throw new BalanceOperationException(__('admin.finance.chargeback.refund_accounting_mismatch'));
        }

        if ($order->status === 'refunded' && (bccomp((string) $order->refunded_amount, '0', 2) <= 0
            || bccomp((string) $order->refunded_amount, (string) $order->amount, 2) < 0)) {
            throw new BalanceOperationException('该订单退款尚未完成扣款，请先补录退款，再转拒付。');
        }

        if (self::hasChargebackLedger($order)) {
            throw new BalanceOperationException('该订单已完成拒付扣款，不能重复拒付。');
        }
    }

    private function assertOriginalPayment(Order $order): void
    {
        if ($order->isCombinedReceipt()) {
            throw new BalanceOperationException(__('combined_receipt.no_balance'));
        }
    }

    /**
     * 该订单是否已经落过拒付结清凭证（全额退款转拒付的本金为零）。
     *
     * 订单状态是 chargeback 但没有这条流水，说明是网关推送过来只改了状态、
     * 没有扣款的历史数据——那种订单需要补录，见 assertChargebackable()。
     */
    public static function hasChargebackLedger(Order $order): bool
    {
        return MerchantBalanceTransaction::query()
            ->withoutGlobalScopes()
            ->where('order_id', $order->id)
            ->where('type', MerchantBalanceTransaction::TYPE_CHARGEBACK)
            ->exists();
    }

    /**
     * 本金先消耗本单待结算及循环保证金，其余由可提现余额承担。
     * 固定保证金、其他订单及待出款均不挪用；额外手续费不走此方法。
     *
     * @return array{pending_settlement_change: string, frozen_change: string, fund_freeze_id?: int}
     */
    private function consumeOrderFunds(Merchant $merchant, Order $order, string $amount): array
    {
        $changes = ['pending_settlement_change' => '0.00', 'frozen_change' => '0.00'];

        if ($order->settlement_mode === null) {
            return $changes;
        }

        $settlement = OrderSettlement::query()->withoutGlobalScopes()->where('merchant_id', $merchant->id)
            ->where('order_id', $order->id)->lockForUpdate()->first();

        if ($settlement && in_array($settlement->status, [OrderSettlement::STATUS_WAITING_SHIPMENT, OrderSettlement::STATUS_PENDING], true)) {
            $pending = (string) $settlement->remaining_amount;
            $consumed = bccomp($pending, $amount, 2) < 0 ? $pending : $amount;
            $remaining = bcsub($pending, $consumed, 2);
            $merchant->pending_settlement_balance = bcsub((string) $merchant->pending_settlement_balance, $consumed, 2);
            $changes['pending_settlement_change'] = '-'.$consumed;
            $amount = bcsub($amount, $consumed, 2);
            $settlement->remaining_amount = $remaining;

            if (bccomp($remaining, '0', 2) === 0) {
                $settlement->status = OrderSettlement::STATUS_CANCELLED;
                $settlement->cancelled_at = now();
            }

            $settlement->save();
        }

        if (bccomp($amount, '0', 2) <= 0) {
            return $changes;
        }

        $freeze = MerchantFundFreeze::query()->withoutGlobalScopes()->where('merchant_id', $merchant->id)
            ->where('order_id', $order->id)->where('status', MerchantFundFreeze::STATUS_FROZEN)->lockForUpdate()->first();

        if ($freeze) {
            $reserve = $freeze->remainingAmount();
            $consumed = bccomp($reserve, $amount, 2) < 0 ? $reserve : $amount;
            $remaining = bcsub($reserve, $consumed, 2);
            $merchant->frozen_balance = bcsub((string) $merchant->frozen_balance, $consumed, 2);
            $freeze->remaining_amount = $remaining;

            if (bccomp($remaining, '0', 2) === 0) {
                $freeze->status = MerchantFundFreeze::STATUS_CONSUMED;
            }

            $freeze->save();
            $changes['frozen_change'] = '-'.$consumed;
            $changes['fund_freeze_id'] = $freeze->id;
        }

        return $changes;
    }

    /**
     * 人工调整余额（���/减）。amount 带符号，reason 必填，operator 记录操作人。
     */
    public function manualAdjust(Merchant $merchant, string|float $amount, User $operator, string $reason): MerchantBalanceTransaction
    {
        $amount = $this->normalize($amount);

        if (bccomp($amount, '0', 2) === 0) {
            throw new BalanceOperationException('调整金额不能为 0。');
        }

        if (trim($reason) === '') {
            throw new BalanceOperationException('人工调整必须填写理由。');
        }

        return $this->mutate($merchant->id, function (Merchant $locked) use ($amount, $operator, $reason) {
            return $this->writeLedger($locked, MerchantBalanceTransaction::TYPE_MANUAL_ADJUST, $amount, [
                'operator_id' => $operator->id,
                'reason' => $reason,
            ]);
        });
    }

    /**
     * 申请提现：可提现资金转入待出款，总余额不变。
     */
    public function requestWithdrawal(Merchant $merchant, string|float $amount, User $requester, ?string $payoutAccount = null, ?string $remark = null): MerchantWithdrawal
    {
        $amount = $this->normalize($amount);

        if (bccomp($amount, '0', 2) <= 0) {
            throw new BalanceOperationException('提现金额必须大于 0。');
        }

        return $this->mutate($merchant->id, function (Merchant $locked) use ($amount, $requester, $payoutAccount, $remark) {
            $this->assertReversalsAccounted($locked);
            $available = $locked->availableBalance();

            if (bccomp($amount, $available, 2) > 0) {
                throw new BalanceOperationException("提现金额超过可提现余额（可提现 {$available} USD）。");
            }

            $locked->pending_withdrawal_balance = bcadd((string) $locked->pending_withdrawal_balance, $amount, 2);

            $withdrawal = MerchantWithdrawal::query()->create([
                'merchant_id' => $locked->id,
                'amount' => $amount,
                'status' => MerchantWithdrawal::STATUS_PENDING,
                'payout_account' => $payoutAccount,
                'remark' => $remark,
                'requested_by' => $requester->id,
                'uses_pending_balance' => true,
            ]);
            $this->writeLedger($locked, MerchantBalanceTransaction::TYPE_WITHDRAWAL_REQUEST, '0.00', [
                'withdrawal_id' => $withdrawal->id,
                'operator_id' => $requester->id,
                'pending_withdrawal_change' => $amount,
                'reason' => $remark,
            ]);

            return $withdrawal;
        });
    }

    /**
     * 后台确认放款：扣除总余额和提现占用额；兼容旧冻结方式。
     */
    public function approveWithdrawal(MerchantWithdrawal $withdrawal, User $reviewer, ?string $remark = null): void
    {
        $this->mutate($withdrawal->merchant_id, function (Merchant $locked) use ($withdrawal, $reviewer, $remark) {
            $fresh = MerchantWithdrawal::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($withdrawal->id);

            if (! $fresh->isPending()) {
                throw new BalanceOperationException('该提现单已被处理，无法重复操作。');
            }

            $this->assertReversalsAccounted($locked);
            $amount = (string) $fresh->amount;

            if (bccomp($locked->availableBalance(), '0', 2) < 0) {
                throw new BalanceOperationException(__('settlement.errors.negative_available'));
            }

            $bucket = $fresh->uses_pending_balance ? 'pending_withdrawal_balance' : 'frozen_balance';

            if (bccomp((string) $locked->$bucket, $amount, 2) < 0) {
                throw new BalanceOperationException(__('settlement.errors.invalid_withdrawal_hold'));
            }

            $locked->$bucket = bcsub((string) $locked->$bucket, $amount, 2);
            $this->writeLedger($locked, MerchantBalanceTransaction::TYPE_WITHDRAWAL, '-'.$amount, [
                'withdrawal_id' => $fresh->id,
                'operator_id' => $reviewer->id,
                'reason' => $remark,
                $fresh->uses_pending_balance ? 'pending_withdrawal_change' : 'frozen_change' => '-'.$amount,
            ]);

            $fresh->update([
                'status' => MerchantWithdrawal::STATUS_APPROVED,
                'reviewed_by' => $reviewer->id,
                'reviewed_at' => now(),
                'review_remark' => $remark,
            ]);
        });
    }

    /**
     * 驳回提现：释放占用额，可提现恢复；总余额不变，记录分类划转流水。
     */
    public function rejectWithdrawal(MerchantWithdrawal $withdrawal, User $reviewer, ?string $remark = null): void
    {
        $this->mutate($withdrawal->merchant_id, function (Merchant $locked) use ($withdrawal, $reviewer, $remark) {
            $fresh = MerchantWithdrawal::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($withdrawal->id);

            if (! $fresh->isPending()) {
                throw new BalanceOperationException('该提现单已被处理，无法重复操作。');
            }

            $bucket = $fresh->uses_pending_balance ? 'pending_withdrawal_balance' : 'frozen_balance';
            $locked->$bucket = bcsub((string) $locked->$bucket, (string) $fresh->amount, 2);
            $this->writeLedger($locked, MerchantBalanceTransaction::TYPE_WITHDRAWAL_REJECTED, '0.00', [
                'withdrawal_id' => $fresh->id,
                'operator_id' => $reviewer->id,
                'reason' => $remark,
                $fresh->uses_pending_balance ? 'pending_withdrawal_change' : 'frozen_change' => '-'.$fresh->amount,
            ]);

            $fresh->update([
                'status' => MerchantWithdrawal::STATUS_REJECTED,
                'reviewed_by' => $reviewer->id,
                'reviewed_at' => now(),
                'review_remark' => $remark,
            ]);
        });
    }

    /**
     * 开启争议审核事件：冻结订单剩余未退本金（按订单快照折算 USD），订单状态改为
     * Order::STATUS_DISPUTE_REVIEW。加锁顺序与 refund()/chargeback() 一致——
     * 先锁 Merchant（mutate()），闭包内再锁 Order，避免引入新的死锁风险。
     * 新单扣除本单已被待结算或循环保证金占用的部分，避免重复冻结；记录分类流水。
     *
     * 允许待发货、待结算、已发货、已完成、部分退款及网关争议中的订单开立，
     * 这些状态共用同一套冻结/回复/结束流程，
     * 结束时根据网关、结算及退款事实恢复状态；关闭人工审核不代表网关争议胜诉。
     *
     * $attributes 需已完成校验/XSS 过滤/图片转存（由 OrderDisputeService 负责），
     * 这里只管钱和落库，期望包含：event_no, reason, images, final_action,
     * deadline_value, deadline_unit, deadline_hours。
     *
     * @throws BalanceOperationException 订单不在已收款状态族，或已有处理中的事件
     */
    public function freezeForDisputeEvent(Order $order, User $operator, array $attributes): OrderDisputeEvent
    {
        return $this->mutate($order->merchant_id, function (Merchant $merchant) use ($order, $operator, $attributes) {
            $fresh = Order::query()->withoutGlobalScopes()->where('merchant_id', $merchant->id)
                ->lockForUpdate()->findOrFail($order->id);

            $this->assertFiatOrder($fresh);
            $this->assertOriginalPayment($fresh);

            if (! in_array($fresh->status, ['paid', 'pending_settlement', 'shipped', 'completed', 'partially_refunded', 'disputing'], true)) {
                throw new BalanceOperationException("当前订单状态「{$fresh->status}」不可开立争议审核事件，只有已收款或争议中的订单才能开立。");
            }

            $hasProcessing = OrderDisputeEvent::query()
                ->withoutGlobalScopes()
                ->where('order_id', $fresh->id)
                ->where('status', OrderDisputeEvent::STATUS_PROCESSING)
                ->exists();

            if ($hasProcessing) {
                throw new BalanceOperationException('该订单已存在处理中的争议审核事件，不能重复开立。');
            }

            $amount = (string) $fresh->converted_amount;

            if (bccomp((string) $fresh->refunded_amount, '0', 2) > 0) {
                $remaining = bcsub((string) $fresh->amount, (string) $fresh->refunded_amount, 2);
                $amount = bccomp($remaining, '0', 2) > 0
                    ? bcdiv(bcmul($amount, $remaining, 6), (string) $fresh->amount, 2)
                    : '0.00';
            }

            if ($fresh->settlement_mode !== null) {
                $this->creditForPaidOrder($fresh);
                $merchant->refresh();
                $settlement = OrderSettlement::query()->withoutGlobalScopes()->where('merchant_id', $merchant->id)
                    ->where('order_id', $fresh->id)->lockForUpdate()->first();
                $held = $settlement && in_array($settlement->status, [OrderSettlement::STATUS_WAITING_SHIPMENT, OrderSettlement::STATUS_PENDING], true)
                    ? (string) $settlement->remaining_amount : '0.00';
                $freeze = MerchantFundFreeze::query()->withoutGlobalScopes()->where('merchant_id', $merchant->id)
                    ->where('order_id', $fresh->id)->where('status', MerchantFundFreeze::STATUS_FROZEN)->lockForUpdate()->first();
                $held = bcadd($held, $freeze?->remainingAmount() ?? '0.00', 2);
                $amount = bccomp($held, $amount, 2) >= 0 ? '0.00' : bcsub($amount, $held, 2);
            }

            $openedAt = now();

            $fresh->normal_status = $this->lifecycle->normalStatus($fresh);

            if ($fresh->status === 'disputing' && $fresh->gateway_status === null) {
                $fresh->gateway_status = 'disputing';
            }

            $event = OrderDisputeEvent::query()->create(array_merge($attributes, [
                'merchant_id' => $fresh->merchant_id,
                'order_id' => $fresh->id,
                'order_no' => $fresh->order_no,
                'payment_method' => $fresh->payment_method,
                'status' => OrderDisputeEvent::STATUS_PROCESSING,
                'frozen_amount' => $amount,
                'opened_by' => $operator->id,
                'opened_at' => $openedAt,
                'due_at' => (clone $openedAt)->addHours((int) $attributes['deadline_hours']),
            ]));

            $merchant->frozen_balance = bcadd((string) $merchant->frozen_balance, $amount, 2);
            $this->writeLedger($merchant, MerchantBalanceTransaction::TYPE_DISPUTE_FREEZE, '0.00', [
                'order_id' => $fresh->id,
                'operator_id' => $operator->id,
                'frozen_change' => $amount,
            ]);

            $fresh->save();
            $this->lifecycle->sync($fresh);

            return $event;
        });
    }

    /**
     * 关闭争议审核事件（人工手动或系统到期自动均走这里）：按事件自身的
     * frozen_amount 快照释放冻结（不重新读取订单当前 converted_amount，
     * 避免订单金额在此期间发生变化导致释放金额与当初冻结的不一致），订单
     * 状态按独立网关及本地业务事实重新推导，事件状态置为 closed。
     *
     * 幂等：事件已不是 processing 时静默返回 false，不抛异常——手动关闭
     * 与到期自动关闭的定时任务可能并发碰到同一个事件，不应该让后到达的
     * 一方看到报错。
     *
     * $operator 为 null 表示系统自动关闭（closed_by 落 NULL）。
     */
    public function releaseForDisputeEvent(
        OrderDisputeEvent $event,
        ?User $operator,
        string $closeType,
        ?string $remark = null,
    ): bool {
        $released = $this->mutate($event->merchant_id, function (Merchant $merchant) use ($event, $operator, $closeType, $remark) {
            $order = Order::query()->withoutGlobalScopes()->where('merchant_id', $merchant->id)
                ->lockForUpdate()->findOrFail($event->order_id);
            $fresh = OrderDisputeEvent::query()->withoutGlobalScopes()->where('merchant_id', $merchant->id)
                ->where('order_id', $order->id)->lockForUpdate()->findOrFail($event->id);

            if (! $fresh->isProcessing()) {
                return false;
            }

            $merchant->frozen_balance = bcsub((string) $merchant->frozen_balance, (string) $fresh->frozen_amount, 2);
            $this->writeLedger($merchant, MerchantBalanceTransaction::TYPE_DISPUTE_RELEASE, '0.00', [
                'order_id' => $fresh->order_id,
                'operator_id' => $operator?->id,
                'frozen_change' => '-'.$fresh->frozen_amount,
                'reason' => $remark,
            ]);

            $fresh->update([
                'status' => OrderDisputeEvent::STATUS_CLOSED,
                'closed_by' => $operator?->id,
                'closed_at' => now(),
                'close_type' => $closeType,
                'close_remark' => $remark,
            ]);

            $this->lifecycle->sync($order);

            return true;
        });

        if ($released) {
            $event->refresh();
        }

        return $released;
    }

    /**
     * 通用人工冻结（与订单/提现无关）：amount 冻结进 merchants.frozen_balance，
     * reason 必填，operator 记录操作人。releaseAt 为 null 表示只能人工解冻，
     * 否则由 fund-freezes:release-due 命令到期自动释放（见 releaseFundFreeze()）。
     * 只允许冻结可提现余额，不得挪用待结算、待出款或其他保证金。
     */
    public function freezeFunds(Merchant $merchant, string|float $amount, User $operator, string $reason, \DateTimeInterface|string|null $releaseAt = null): MerchantFundFreeze
    {
        $amount = $this->normalize($amount);

        // $releaseAt 允许传字符串：Filament 的 DateTimePicker 提交上来的表单值
        // 就是 'Y-m-d H:i:s' 字符串，直接传给 ?DateTimeInterface 会 TypeError
        // （Argument #5 must be of type ?DateTimeInterface, string given）。
        // 这里统一规范化，调用方不必各自记得转换。
        $releaseAt = $this->normalizeDateTime($releaseAt);

        if (bccomp($amount, '0', 2) <= 0) {
            throw new BalanceOperationException('冻结金额必须大于 0。');
        }

        if (trim($reason) === '') {
            throw new BalanceOperationException('冻结必须填写理由。');
        }

        return $this->mutate($merchant->id, function (Merchant $locked) use ($amount, $operator, $reason, $releaseAt) {
            if (bccomp($amount, $locked->availableBalance(), 2) > 0) {
                throw new BalanceOperationException(__('settlement.errors.freeze_exceeds_available'));
            }

            $freeze = MerchantFundFreeze::query()->create([
                'merchant_id' => $locked->id,
                'amount' => $amount,
                'remaining_amount' => $amount,
                'status' => MerchantFundFreeze::STATUS_FROZEN,
                'reason' => $reason,
                'release_at' => $releaseAt,
                'frozen_by' => $operator->id,
                'frozen_at' => now(),
            ]);

            $locked->frozen_balance = bcadd((string) $locked->frozen_balance, $amount, 2);
            $this->writeLedger($locked, MerchantBalanceTransaction::TYPE_RESERVE_FREEZE, '0.00', [
                'fund_freeze_id' => $freeze->id,
                'operator_id' => $operator->id,
                'frozen_change' => $amount,
                'reason' => $reason,
            ]);

            return $freeze;
        });
    }

    /**
     * 释放一笔人工资金冻结（人工手动或到期自动均走这里）：释放 frozen_balance，
     * 事件状态置为 released。$operator 为 null 表示系统自动解冻（released_by 落 NULL）。
     *
     * 幂等：记录已不是 frozen 时静默返回 false，不抛异常——手动解冻与到期自动解冻
     * 的定时任务可能并发碰到同一条记录，不应该让后到达的一方看到报错
     * （同 releaseForDisputeEvent() 的既有约定）。
     */
    public function releaseFundFreeze(MerchantFundFreeze $freeze, ?User $operator, string $releaseType, ?string $remark = null): bool
    {
        $released = $this->mutate($freeze->merchant_id, function (Merchant $merchant) use ($freeze, $operator, $releaseType, $remark) {
            $candidate = MerchantFundFreeze::query()->withoutGlobalScopes()->where('merchant_id', $merchant->id)->findOrFail($freeze->id);
            $order = $candidate->order_id
                ? Order::query()->withoutGlobalScopes()->where('merchant_id', $merchant->id)->lockForUpdate()->findOrFail($candidate->order_id)
                : null;
            $fresh = MerchantFundFreeze::query()->withoutGlobalScopes()->where('merchant_id', $merchant->id)->lockForUpdate()->findOrFail($freeze->id);

            if (! $fresh->isFrozen()) {
                return false;
            }

            if ($order && $releaseType !== MerchantFundFreeze::RELEASE_TYPE_AUTO) {
                throw new BalanceOperationException(__('settlement.errors.rolling_reserve_auto_only'));
            }

            if ($releaseType === MerchantFundFreeze::RELEASE_TYPE_AUTO
                && (! $fresh->release_at || $fresh->release_at->isFuture())) {
                return false;
            }

            if ($order && $this->lifecycle->isBlocked($order)) {
                return false;
            }

            $remaining = $fresh->remainingAmount();
            $merchant->frozen_balance = bcsub((string) $merchant->frozen_balance, $remaining, 2);
            $this->writeLedger($merchant, MerchantBalanceTransaction::TYPE_RESERVE_RELEASE, '0.00', [
                'order_id' => $order?->id,
                'fund_freeze_id' => $fresh->id,
                'operator_id' => $operator?->id,
                'reason' => $remark,
                'frozen_change' => '-'.$remaining,
            ]);

            $fresh->update([
                'status' => MerchantFundFreeze::STATUS_RELEASED,
                'remaining_amount' => '0.00',
                'released_by' => $operator?->id,
                'released_at' => now(),
                'release_type' => $releaseType,
                'release_remark' => $remark,
            ]);

            return true;
        });

        if ($released) {
            $freeze->refresh();
        }

        return $released;
    }

    // ------------------------------------------------------------------
    // 内部：事务 + 行锁 + 写台账
    // ------------------------------------------------------------------

    /** 反向状态已提交但账务尚未完成时，不能按旧余额继续出款。 */
    private function assertReversalsAccounted(Merchant $merchant): void
    {
        if ($this->hasUnsettledReversals($merchant->id)) {
            throw new UnsettledReversalException($merchant->id);
        }
    }

    private function hasUnsettledReversals(int $merchantId, ?int $orderId = null): bool
    {
        return OrderAccountingTask::query()->withoutGlobalScopes()->where('merchant_id', $merchantId)
            ->when($orderId !== null, fn (Builder $query) => $query->where('order_id', $orderId))
            ->unsettledReversals()->exists()
            || GatewayRefund::forMerchant($merchantId)->unsettled()
                ->when($orderId !== null, fn (Builder $query) => $query->where('order_id', $orderId))->exists();
    }

    /**
     * 在事务内锁住商户行后执行回调，回调拿到的是加锁后的最新 Merchant 实例。
     */
    private function mutate(int $merchantId, Closure $callback): mixed
    {
        return DB::transaction(function () use ($merchantId, $callback) {
            $merchant = Merchant::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($merchantId);

            return $callback($merchant);
        }, 3);
    }

    /**
     * 落一条流水并同步更新商户总余额。必须在 mutate() 的锁内调用。
     * $amount 为带符号的 USD 字符串（正增负减）。
     */
    private function writeLedger(Merchant $merchant, string $type, string $amount, array $attributes = []): MerchantBalanceTransaction
    {
        $before = (string) $merchant->balance;
        $after = bcadd($before, $amount, 2);

        $merchant->balance = $after;
        $merchant->save();

        return MerchantBalanceTransaction::query()->create(array_merge([
            'merchant_id' => $merchant->id,
            'type' => $type,
            'amount' => $amount,
            'balance_before' => $before,
            'balance_after' => $after,
        ], $attributes));
    }

    private function normalize(string|float $amount): string
    {
        return bcadd((string) $amount, '0', 2);
    }

    /**
     * 把可能来自表单的时间值统一成 DateTimeInterface。
     *
     * 背景：Filament 的 DateTimePicker 提交的是 'Y-m-d H:i:s' 字符串，
     * 而 freezeFunds() 的 $releaseAt 声明为 ?DateTimeInterface —— 直接传字符串
     * 会抛 TypeError。这里兼容字符串入参，统一用 Carbon 解析成系统时区的时间。
     */
    private function normalizeDateTime(\DateTimeInterface|string|null $value): ?\DateTimeInterface
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            $value = trim($value);

            // 空字符串（表单里字段填了又清空）按"不设解冻时间"处理
            if ($value === '') {
                return null;
            }

            return Carbon::parse($value);
        }

        return $value;
    }
}
