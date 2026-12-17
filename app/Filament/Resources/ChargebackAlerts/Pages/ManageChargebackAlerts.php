<?php

namespace App\Filament\Resources\ChargebackAlerts\Pages;

use App\Filament\Resources\ChargebackAlerts\ChargebackAlertResource;
use App\Filament\Support\HasOrderHeaderFilters;
use Filament\Resources\Pages\ManageRecords;

class ManageChargebackAlerts extends ManageRecords
{
    use HasOrderHeaderFilters;

    protected static string $resource = ChargebackAlertResource::class;

    protected function headerFilterColumns(): array
    {
        return [
            'service' => 'service',
            'match_status' => 'match_status',
        ];
    }
}
