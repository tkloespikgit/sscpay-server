<?php

namespace App\Filament\Resources\CryptoWithdrawalResource\Pages;

use App\Filament\Resources\CryptoWithdrawalResource;
use App\Filament\Support\HasFinanceHeaderFilters;
use Filament\Resources\Pages\ManageRecords;

class ManageCryptoWithdrawals extends ManageRecords
{
    use HasFinanceHeaderFilters;

    protected static string $resource = CryptoWithdrawalResource::class;

    protected function getHeaderActions(): array
    {
        return [
        ];
    }
}
