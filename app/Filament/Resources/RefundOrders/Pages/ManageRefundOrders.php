<?php

namespace App\Filament\Resources\RefundOrders\Pages;

use App\Filament\Resources\RefundOrders\RefundOrderResource;
use App\Filament\Support\HasOrderHeaderFilters;
use Filament\Resources\Pages\ManageRecords;

class ManageRefundOrders extends ManageRecords
{
    use HasOrderHeaderFilters;

    protected static string $resource = RefundOrderResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }
}
