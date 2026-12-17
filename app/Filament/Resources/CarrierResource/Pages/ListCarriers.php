<?php

namespace App\Filament\Resources\CarrierResource\Pages;

use App\Filament\Resources\CarrierResource;
use App\Filament\Support\HasOrderHeaderFilters;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListCarriers extends ListRecords
{
    use HasOrderHeaderFilters;

    protected static string $resource = CarrierResource::class;

    protected function headerFilterColumns(): array
    {
        return [
            'status' => 'status',
            'pp_supported' => 'pp_supported',
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
