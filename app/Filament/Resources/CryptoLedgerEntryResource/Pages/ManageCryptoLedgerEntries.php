<?php

namespace App\Filament\Resources\CryptoLedgerEntryResource\Pages;

use App\Filament\Resources\CryptoLedgerEntryResource;
use App\Filament\Support\HasFinanceHeaderFilters;
use Filament\Resources\Pages\ManageRecords;

class ManageCryptoLedgerEntries extends ManageRecords
{
    use HasFinanceHeaderFilters;

    protected static string $resource = CryptoLedgerEntryResource::class;

    protected function getHeaderActions(): array
    {
        return [
        ];
    }
}
