<?php

namespace App\Filament\Support;

trait HasFinanceHeaderFilters
{
    use HasOrderHeaderFilters;

    /** @return array<string, string> */
    protected function headerFilterColumns(): array
    {
        return [
            'merchant.owner.name' => 'agent_id',
            'merchant.name' => 'merchant_id',
            'type' => 'type',
            'status' => 'status',
            'mode' => 'mode',
            'source' => 'source',
            'network' => 'network',
            'asset' => 'asset',
            'kind' => 'kind',
            'chain_status' => 'chain_status',
        ];
    }
}
