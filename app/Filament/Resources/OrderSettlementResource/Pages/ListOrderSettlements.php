<?php

namespace App\Filament\Resources\OrderSettlementResource\Pages;

use App\Filament\Resources\OrderSettlementResource;
use App\Filament\Support\HasFinanceHeaderFilters;
use Filament\Resources\Pages\ListRecords;

class ListOrderSettlements extends ListRecords
{
    use HasFinanceHeaderFilters;

    protected static string $resource = OrderSettlementResource::class;

    public function getSubheading(): ?string
    {
        return __('settlement.list_help');
    }
}
