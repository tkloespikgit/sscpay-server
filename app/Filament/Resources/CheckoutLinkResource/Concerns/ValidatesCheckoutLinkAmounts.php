<?php

namespace App\Filament\Resources\CheckoutLinkResource\Concerns;

use App\Filament\Resources\CheckoutLinkResource;
use App\Models\CheckoutLink;
use App\Models\OrderItem;
use Filament\Notifications\Notification;
use Illuminate\Validation\ValidationException;

trait ValidatesCheckoutLinkAmounts
{
    /**
     * 关系型 Repeater 的明细在原始表单中。创建和编辑都在字段校验前重算，
     * 让固定金额的必填、最小值和上限校验作用于服务端合计。
     */
    protected function beforeValidate(): void
    {
        $items = $this->data['items'] ?? [];
        if (! is_array($items)) {
            throw ValidationException::withMessages(['data.items' => __('admin.checkout_link.amount_check.incomplete')]);
        }

        if (($this->data['amount_mode'] ?? null) !== CheckoutLink::MODE_FIXED) {
            if ($items !== [] || ! $this->hasZeroFees()) {
                $this->failWith(__('admin.checkout_link.errors.requires_fixed_amount'));
            }

            return;
        }

        if ($items !== []) {
            $this->data['fixed_amount'] = null;
        } elseif ($this->hasZeroFees()) {
            return;
        }

        // 此时字段尚未校验。非法输入交给对应字段提示，不能直接传入 BCMath。
        foreach (['shipping_fee', 'tax', 'discount'] as $field) {
            if (! $this->isDecimalAmount($this->data[$field] ?? null)) {
                return;
            }
        }

        $shipping = (string) $this->data['shipping_fee'];
        $tax = (string) $this->data['tax'];
        $discount = (string) $this->data['discount'];

        foreach ($items as $item) {
            if (! $this->isDecimalAmount($item['unit_price'] ?? null)
                || ! is_numeric($item['quantity'] ?? null)
                || ! preg_match('/^[1-9][0-9]{0,9}$/D', (string) $item['quantity'])) {
                return;
            }
        }

        $subtotal = OrderItem::sumTotalPrice($items);
        if (bccomp($subtotal, CheckoutLinkResource::MAX_AMOUNT, 2) > 0) {
            throw ValidationException::withMessages(['data.fixed_amount' => __('admin.checkout_link.amount_check.overflow')]);
        }

        $total = bcadd(bcsub(bcadd($subtotal, $shipping, 2), $discount, 2), $tax, 2);
        if ($items !== []) {
            $this->data['fixed_amount'] = $total;

            return;
        }

        // 未添加商品的固定金额仍由商户填写，沿用已有费用一致性校验。
        $fixed = $this->data['fixed_amount'] ?? null;
        if ($this->isDecimalAmount($fixed) && bccomp($total, (string) $fixed, 2) !== 0) {
            $this->failWith(__('admin.checkout_link.errors.amount_mismatch', [
                'expected' => $total,
                'actual' => $fixed,
            ]));
        }
    }

    private function hasZeroFees(): bool
    {
        foreach (['shipping_fee', 'tax', 'discount'] as $field) {
            $fee = $this->data[$field] ?? null;
            if (! $this->isDecimalAmount($fee) || bccomp((string) $fee, '0', 2) !== 0) {
                return false;
            }
        }

        return true;
    }

    private function isDecimalAmount(mixed $amount): bool
    {
        return is_numeric($amount) && preg_match('/^[+-]?0*\d{0,13}(?:\.\d{0,2})?$/D', (string) $amount) === 1;
    }

    private function failWith(string $message): never
    {
        Notification::make()
            ->danger()
            ->title(__('admin.checkout_link.errors.title'))
            ->body($message)
            ->persistent()
            ->send();

        $this->halt();
    }
}
