<?php

namespace App\Filament\Resources\CryptoChainEventResource\Pages;

use App\Filament\Resources\CryptoChainEventResource;
use App\Filament\Support\HasFinanceHeaderFilters;
use Filament\Resources\Pages\ManageRecords;

class ManageCryptoChainEvents extends ManageRecords
{
    use HasFinanceHeaderFilters;

    protected static string $resource = CryptoChainEventResource::class;

    protected function getHeaderActions(): array
    {
        return [
        ];
    }
}
