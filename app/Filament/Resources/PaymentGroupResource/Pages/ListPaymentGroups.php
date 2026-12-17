<?php

namespace App\Filament\Resources\PaymentGroupResource\Pages;

use App\Filament\Resources\PaymentGroupResource;
use App\Filament\Support\HasOrderHeaderFilters;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListPaymentGroups extends ListRecords
{
    use HasOrderHeaderFilters;

    protected static string $resource = PaymentGroupResource::class;

    protected function headerFilterColumns(): array
    {
        return [
            'merchant.owner.name' => 'agent_id',
            'merchant.name' => 'merchant_id',
            'is_active' => 'is_active',
            'is_combine_payment_enabled' => 'is_combine_payment_enabled',
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
