<?php

namespace App\Filament\Resources\AdminResource\Pages;

use App\Filament\Resources\AdminResource;
use App\Filament\Support\HasOrderHeaderFilters;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListAdmins extends ListRecords
{
    use HasOrderHeaderFilters;

    protected static string $resource = AdminResource::class;

    protected function headerFilterColumns(): array
    {
        return [
            'is_super_admin' => 'is_super_admin',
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
