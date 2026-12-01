<?php

namespace App\Filament\Resources\CryptoAssetStatementResource\Pages;

use App\Filament\Resources\CryptoAssetStatementResource;
use Filament\Resources\Pages\ManageRecords;

class ManageCryptoAssetStatements extends ManageRecords
{
    protected static string $resource = CryptoAssetStatementResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }
}
