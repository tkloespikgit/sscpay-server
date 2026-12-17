<?php

namespace App\Filament\Resources\PaymentMethodConfigMapResource\Pages;

use App\Filament\Resources\PaymentMethodConfigMapResource;
use App\Filament\Support\HasOrderHeaderFilters;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListPaymentMethodConfigMaps extends ListRecords
{
    use HasOrderHeaderFilters;

    protected static string $resource = PaymentMethodConfigMapResource::class;

    protected function headerFilterColumns(): array
    {
        return [
            'payment_type' => 'payment_type',
            'is_active' => 'is_active',
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
