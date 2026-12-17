<?php

namespace App\Filament\Resources\ObserverResource\Pages;

use App\Filament\Resources\ObserverResource;
use App\Filament\Support\HasOrderHeaderFilters;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListObservers extends ListRecords
{
    use HasOrderHeaderFilters;

    protected static string $resource = ObserverResource::class;

    protected function headerFilterColumns(): array
    {
        return [
            'status' => 'status',
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
