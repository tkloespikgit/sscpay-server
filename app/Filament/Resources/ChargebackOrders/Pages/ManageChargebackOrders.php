<?php

namespace App\Filament\Resources\ChargebackOrders\Pages;

use App\Filament\Resources\ChargebackOrders\ChargebackOrderResource;
use App\Filament\Support\HasOrderHeaderFilters;
use Filament\Resources\Pages\ManageRecords;

class ManageChargebackOrders extends ManageRecords
{
    use HasOrderHeaderFilters;

    protected static string $resource = ChargebackOrderResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }
}
