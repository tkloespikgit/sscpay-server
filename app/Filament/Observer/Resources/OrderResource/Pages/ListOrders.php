<?php

namespace App\Filament\Observer\Resources\OrderResource\Pages;

use App\Filament\Observer\Resources\OrderResource;
use App\Filament\Support\HasOrderHeaderFilters;
use App\Services\ObserverOrderExportService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Resources\Pages\ListRecords;

class ListOrders extends ListRecords
{
    use HasOrderHeaderFilters;

    protected static string $resource = OrderResource::class;

    protected function headerFilterColumns(): array
    {
        return [
            'merchant.owner.name' => 'agent_id',
            'merchant.name' => 'merchant_id',
            'paymentMethod.method_name' => 'payment_method_id',
            'status' => 'status',
        ];
    }

    protected function canApplyHeaderFilters(): bool
    {
        return Filament::getCurrentPanel()?->getId() === 'observer' && (bool) OrderResource::currentObserver()?->status;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('exportOrders')
                ->label(__('observer.orders.export'))
                ->icon('heroicon-o-arrow-down-tray')
                ->action(function (ObserverOrderExportService $service) {
                    $observer = OrderResource::currentObserver();
                    abort_unless($observer?->status, 403);

                    return $service->download($observer, $this->getFilteredTableQuery());
                }),
        ];
    }
}
