<?php

namespace App\Filament\Support;

use App\Filament\Resources\CryptoPaymentReviewResource;
use App\Models\CryptoAddressCheck;
use App\Models\Order;
use Filament\Notifications\Notification;
use Livewire\Attributes\Locked;

trait InteractsWithCryptoReceipt
{
    /** @var array{order_id: int, check_id: ?int, started_at: int, issue: ?string, confirm_only: bool, hash: string, request_key: string}|null */
    #[Locked]
    public ?array $cryptoReceiptPreview = null;

    public function refreshCryptoReceipt(): void
    {
        $preview = $this->cryptoReceiptPreview;
        $action = $this->getMountedAction();
        if (($preview['issue'] ?? null) !== 'checking' || $action?->getName() !== 'reconcile') {
            return;
        }

        $order = $action->getRecord();
        if (! $order instanceof Order || $order->id !== $preview['order_id'] || $order->cryptoIncome !== null
            || ! CryptoPaymentReviewResource::canReconcilePayment($order)) {
            $this->cryptoReceiptPreview = null;
            $this->unmountAction();
            Notification::make()->warning()->title(__('crypto.review.errors.state'))->send();

            return;
        }

        $check = CryptoAddressCheck::query()->forMerchant($order->merchant_id)
            ->where('order_id', $order->id)->where('kind', 'manual')->find($preview['check_id']);
        if (in_array($check?->status, ['pending', 'running'], true)) {
            if (now()->timestamp - $preview['started_at'] < 120) {
                $this->skipRender();

                return;
            }
            $this->cryptoReceiptPreview['issue'] = 'check_timeout';

            return;
        }
        if ($check?->status !== 'completed') {
            $this->cryptoReceiptPreview['issue'] = 'check_failed';

            return;
        }

        $this->getMountedActionSchema()?->fill(CryptoPaymentReviewResource::receiptFormData($order, $this, $check));
    }
}
