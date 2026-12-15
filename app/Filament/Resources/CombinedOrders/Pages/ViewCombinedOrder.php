<?php

namespace App\Filament\Resources\CombinedOrders\Pages;

use App\Exceptions\BalanceOperationException;
use App\Filament\Resources\CombinedOrders\CombinedOrderResource;
use App\Filament\Support\FinanceSecurity;
use App\Models\CombinedOrder;
use App\Models\User;
use App\Services\CombinedReceiptService;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ViewCombinedOrder extends ViewRecord
{
    protected static string $resource = CombinedOrderResource::class;

    #[Locked]
    public ?int $receiptVersion = null;

    #[Locked]
    public ?int $receiptOrderId = null;

    protected function getHeaderActions(): array
    {
        return [
            $this->confirmReceiptAction(),
            $this->downloadReceiptProofAction(),
        ];
    }

    private function confirmReceiptAction(): Action
    {
        return Action::make('confirmReceipt')
            ->label(__('combined.receipt.confirm'))
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->visible(fn (CombinedOrder $record): bool => auth()->user() instanceof User
                && CombinedReceiptService::canConfirm(auth()->user(), $record))
            ->modalDescription(fn (CombinedOrder $record): string => __('combined.receipt.summary', [
                'order' => $record->merchant_order_no,
                'amount' => $record->remaining_amount.' '.$record->currency,
                'usd' => $record->remaining_converted_amount,
            ]).($record->current_order_id !== null ? ' '.__('combined.receipt.local_close') : ''))
            ->modalSubmitActionLabel(fn (CombinedOrder $record): string => filled($record->notify_url)
                ? __('combined.receipt.submit') : __('combined.receipt.confirm'))
            ->fillForm(function (CombinedOrder $record): array {
                $this->receiptVersion = $record->version;
                $this->receiptOrderId = $record->current_order_id;

                return [];
            })
            ->schema([
                Radio::make('source')->label(__('combined.receipt.source'))
                    ->options(__('combined.receipt.sources'))->descriptions(__('combined.receipt.explanations'))
                    ->required()->live()
                    ->afterStateUpdated(fn (Set $set) => $set('reference', null)),
                TextInput::make('reference')
                    ->label(fn (Get $get): string => $get('source') === 'order'
                        ? __('combined.receipt.linked_order') : __('combined.receipt.reference'))
                    ->required()->maxLength(128),
                Textarea::make('reason')->label(__('combined.receipt.reason'))->required()->rows(2)->maxLength(500),
                FileUpload::make('proof')->label(__('combined.receipt.proof'))
                    ->helperText(__('combined.receipt.proof_help'))
                    ->disk('local')->visibility('private')->storeFiles(false)->preventFilePathTampering()
                    ->acceptedFileTypes(['image/jpeg', 'image/png', 'application/pdf'])->maxSize(5120)->previewable(false),
                FinanceSecurity::codeField(),
            ])
            ->action(function (CombinedOrder $record, array $data, Action $action, CombinedReceiptService $service): void {
                $user = auth()->user();
                abort_unless($user instanceof User && $this->receiptVersion !== null, 403);
                try {
                    if ($this->receiptOrderId !== $record->current_order_id) {
                        throw new BalanceOperationException(__('combined_receipt.changed'));
                    }
                    $service->confirm($user, $record, [...$data, 'version' => $this->receiptVersion]);
                } catch (ValidationException|BalanceOperationException $exception) {
                    $message = $exception instanceof ValidationException
                        ? collect($exception->errors())->flatten()->first()
                        : $exception->getMessage();
                    Notification::make()->danger()->title($message)->send();
                    $action->halt();
                }

                $this->receiptVersion = null;
                $this->receiptOrderId = null;
                $record->refresh();
                $this->dispatch('refresh-sidebar');
                Notification::make()->success()->title(__('combined.receipt.confirmed'))->send();
            });
    }

    private function downloadReceiptProofAction(): Action
    {
        return Action::make('downloadReceiptProof')
            ->label(__('combined.receipt.download'))
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->color('gray')
            ->visible(fn (CombinedOrder $record): bool => CombinedOrderResource::canViewReceipt($record)
                && filled($record->receipt?->proof_path))
            ->action(function (CombinedOrder $record): StreamedResponse {
                $user = auth()->user()?->fresh();
                abort_unless($user instanceof User && CombinedReceiptService::canViewReceipt($user, $record), 403);
                $path = $record->receipt()->forMerchant($record->merchant_id)->value('proof_path');
                $disk = Storage::disk('local');
                abort_unless(filled($path) && $disk->exists($path), 404);

                return $disk->download($path, 'receipt-'.$record->id.'.'.pathinfo($path, PATHINFO_EXTENSION), [
                    'Content-Type' => 'application/octet-stream',
                    'Cache-Control' => 'no-store, private',
                    'X-Content-Type-Options' => 'nosniff',
                ]);
            });
    }
}
