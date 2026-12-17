<?php

namespace App\Filament\Resources\CombinedOrders\Pages;

use App\Filament\Resources\CombinedOrders\CombinedOrderResource;
use App\Filament\Support\HasOrderHeaderFilters;
use Filament\Resources\Pages\ManageRecords;

class ManageCombinedOrders extends ManageRecords
{
    use HasOrderHeaderFilters {
        headerFilterColumns as private orderHeaderFilterColumns;
    }

    protected static string $resource = CombinedOrderResource::class;

    protected function headerFilterColumns(): array
    {
        return [...$this->orderHeaderFilterColumns(), 'receipt_state' => 'receipt_state'];
    }

    protected function getHeaderActions(): array
    {
        return [];
    }
}
