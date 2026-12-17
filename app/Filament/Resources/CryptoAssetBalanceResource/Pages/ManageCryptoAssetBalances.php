<?php

namespace App\Filament\Resources\CryptoAssetBalanceResource\Pages;

use App\Filament\Resources\CryptoAssetBalanceResource;
use App\Filament\Support\HasFinanceHeaderFilters;
use Filament\Resources\Pages\ManageRecords;

class ManageCryptoAssetBalances extends ManageRecords
{
    use HasFinanceHeaderFilters;

    protected static string $resource = CryptoAssetBalanceResource::class;

    protected function getHeaderActions(): array
    {
        return [
        ];
    }
}
