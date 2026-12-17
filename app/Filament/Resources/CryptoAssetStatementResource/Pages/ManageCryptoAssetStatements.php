<?php

namespace App\Filament\Resources\CryptoAssetStatementResource\Pages;

use App\Filament\Resources\CryptoAssetStatementResource;
use App\Filament\Support\HasFinanceHeaderFilters;
use Filament\Resources\Pages\ManageRecords;

class ManageCryptoAssetStatements extends ManageRecords
{
    use HasFinanceHeaderFilters;

    protected static string $resource = CryptoAssetStatementResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }
}
