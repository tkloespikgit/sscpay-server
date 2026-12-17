<?php

namespace App\Filament\Resources\CheckoutLinkResource\Pages;

use App\Filament\Resources\CheckoutLinkResource;
use App\Filament\Support\HasOrderHeaderFilters;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListCheckoutLinks extends ListRecords
{
    use HasOrderHeaderFilters;

    protected static string $resource = CheckoutLinkResource::class;

    protected function headerFilterColumns(): array
    {
        return [
            'merchant.name' => 'merchant_id',
            'currency' => 'currency',
            'is_active' => 'is_active',
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->authorize(fn (): bool => CheckoutLinkResource::canCreate()),
        ];
    }
}
