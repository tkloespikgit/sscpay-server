<?php

namespace App\Filament\Resources\ApplicationResource\Pages;

use App\Filament\Resources\ApplicationResource;
use App\Filament\Support\HasOrderHeaderFilters;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListApplications extends ListRecords
{
    use HasOrderHeaderFilters;

    protected static string $resource = ApplicationResource::class;

    protected function headerFilterColumns(): array
    {
        return [
            'merchant.name' => 'merchant_id',
            'status' => 'status',
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            ApplicationResource::apiDocumentationAction(),
            CreateAction::make(),
        ];
    }
}
