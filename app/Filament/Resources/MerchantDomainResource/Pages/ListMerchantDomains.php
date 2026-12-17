<?php

namespace App\Filament\Resources\MerchantDomainResource\Pages;

use App\Filament\Resources\MerchantDomainResource;
use App\Filament\Support\HasOrderHeaderFilters;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListMerchantDomains extends ListRecords
{
    use HasOrderHeaderFilters;

    protected static string $resource = MerchantDomainResource::class;

    protected function headerFilterColumns(): array
    {
        return [
            'merchant.name' => 'merchant_id',
            'verified_at' => 'verified_at',
            'cf_ssl_status' => 'cf_ssl_status',
            'is_active' => 'is_active',
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->authorize(fn (): bool => MerchantDomainResource::canCreate()),
        ];
    }
}
