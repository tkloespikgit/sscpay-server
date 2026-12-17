<?php

namespace App\Filament\Resources\MerchantResource\Pages;

use App\Filament\Resources\MerchantResource;
use App\Filament\Support\HasOrderHeaderFilters;
use Filament\Resources\Pages\ListRecords;

class ListMerchants extends ListRecords
{
    use HasOrderHeaderFilters;

    protected static string $resource = MerchantResource::class;

    protected function headerFilterColumns(): array
    {
        return [
            'owner.name' => 'owner_id',
            'status' => 'status',
        ];
    }

    protected function getHeaderActions(): array
    {
        return [];
    }
}
