<?php

namespace App\Filament\Resources\OrderEventResource\Pages;

use App\Filament\Resources\OrderEventResource;
use App\Filament\Support\HasOrderHeaderFilters;
use Filament\Resources\Pages\ListRecords;

class ListOrderEvents extends ListRecords
{
    use HasOrderHeaderFilters;

    protected static string $resource = OrderEventResource::class;

    protected function headerFilterColumns(): array
    {
        return [
            'level' => 'level',
        ];
    }
}
