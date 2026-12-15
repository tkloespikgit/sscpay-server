<?php

namespace App\Services;

use App\Models\CombinedOrder;
use App\Models\CombinedReceipt;
use App\Models\CombinedReceiptStatement;
use App\Models\Merchant;
use App\Models\Order;
use DomainException;
use Illuminate\Support\Facades\DB;

final readonly class CombinedReceiptReconciliationService
{
    public function __construct(private BalanceService $balances) {}

    /** 商户确认时只查已导入的可信账单，确认资料本身不作为资金凭证。 */
    public function reconcile(CombinedReceipt $receipt): bool
    {
        return DB::transaction(function () use ($receipt): bool {
            $merchant = Merchant::query()->lockForUpdate()->findOrFail($receipt->merchant_id);
            $locked = CombinedReceipt::query()->forMerchant($merchant->id)
                ->where('source', 'platform')->whereNull('reconciled_at')->lockForUpdate()->find($receipt->id);
            if (! $locked) {
                return false;
            }

            $statement = $this->statement($merchant->id, $locked->reference_hash);

            return $statement && $this->credit($merchant, $locked, $statement);
        }, 3);
    }

    /** @param list<string> $fields */
    public function importRow(array $fields): string
    {
        if (count($fields) !== 5) {
            throw new DomainException('列数不正确。');
        }
        [$merchantId, $reference, $currency, $amount, $net] = array_map('trim', $fields);
        if (! ctype_digit($merchantId) || (string) (int) $merchantId !== $merchantId || (int) $merchantId < 1
            || ! preg_match('/\A[^\p{C}]{1,128}\z/u', $reference) || ! preg_match('/\A[A-Z]{3}\z/', $currency)) {
            throw new DomainException('商户 ID、流水号或币种无效。');
        }
        $decimal = '/\A[0-9]{1,13}(?:\.[0-9]{1,2})?\z/';
        if (! preg_match($decimal, $amount) || ! preg_match($decimal, $net) || bccomp($amount, '0', 2) <= 0
            || ($currency === 'USD' && bccomp($net, $amount, 2) > 0)) {
            throw new DomainException('原币金额或美元净额无效。');
        }

        return DB::transaction(function () use ($merchantId, $reference, $currency, $amount, $net): string {
            $merchant = Merchant::query()->lockForUpdate()->find($merchantId);
            if (! $merchant) {
                throw new DomainException('找不到商户。');
            }

            $hash = CombinedReceipt::referenceHash($reference);
            $statement = $this->statement($merchant->id, $hash);
            if (! $statement) {
                $statement = CombinedReceiptStatement::query()->create([
                    'merchant_id' => $merchant->id, 'reference' => $reference, 'reference_hash' => $hash,
                    'currency' => $currency, 'amount' => $amount, 'net_usd' => $net,
                ]);
            } elseif ($statement->reference !== $reference || $statement->currency !== $currency
                || bccomp($statement->amount, $amount, 2) !== 0 || bccomp($statement->net_usd, $net, 2) !== 0) {
                throw new DomainException('同一流水号的账单数据不一致，原记录未改动。');
            }
            if ($statement->combined_receipt_id !== null) {
                return 'duplicate';
            }

            $receipt = CombinedReceipt::query()->forMerchant($merchant->id)->where('source', 'platform')
                ->where('reference_hash', $hash)->lockForUpdate()->first();
            if (! $receipt) {
                return 'pending';
            }
            if (! $this->credit($merchant, $receipt, $statement)) {
                throw new DomainException('尾款与流水不符或订单需核对，未入账。');
            }

            return 'credited';
        }, 3);
    }

    private function statement(int $merchantId, string $hash): ?CombinedReceiptStatement
    {
        return CombinedReceiptStatement::query()->forMerchant($merchantId)
            ->where('reference_hash', $hash)->lockForUpdate()->first();
    }

    /** 两条路径先锁定同一商户，再核对并在同一事务内绑定两份凭证和入账。 */
    private function credit(Merchant $merchant, CombinedReceipt $receipt, CombinedReceiptStatement $statement): bool
    {
        if ($receipt->reconciled_at !== null || $receipt->duplicate_paid_at !== null || $statement->combined_receipt_id !== null
            || $receipt->reference !== $statement->reference || $receipt->currency !== $statement->currency
            || bccomp($receipt->amount, $statement->amount, 2) !== 0
            || bccomp($statement->net_usd, $receipt->converted_amount, 2) > 0) {
            return false;
        }

        $parent = CombinedOrder::query()->forMerchant($merchant->id)->where('status', 'paid')
            ->lockForUpdate()->find($receipt->combined_order_id);
        if (! $parent) {
            return false;
        }
        $order = Order::query()->forMerchant($merchant->id)->where('combined_order_id', $parent->id)
            ->where('source', Order::SOURCE_COMBINED_RECEIPT)->where('payment_type', 'fiat')->whereNull('payment_method_id')
            ->whereIn('status', ['paid', 'shipped'])->whereNotNull('paid_at')->whereNull('settlement_mode')
            ->lockForUpdate()->find($receipt->order_id);
        if (! $order || $order->currency !== $receipt->currency || bccomp($order->amount, $receipt->amount, 2) !== 0
            || bccomp($order->converted_amount, $receipt->converted_amount, 2) !== 0) {
            return false;
        }

        $statement->combined_receipt_id = $receipt->id;
        $statement->save();
        $receipt->update(['reconciled_at' => now()]);
        $order->update([
            'settlement_amount' => $statement->net_usd,
            'settlement_mode' => $merchant->settlement_mode, 'settlement_days' => $merchant->settlement_days,
            'reserve_percent' => $merchant->default_reserve_percent, 'reserve_days' => $merchant->default_reserve_days,
        ]);
        if (! $this->balances->creditForPaidOrder($order)) {
            throw new DomainException('已有入账记录，请核对交易。');
        }

        return true;
    }
}
