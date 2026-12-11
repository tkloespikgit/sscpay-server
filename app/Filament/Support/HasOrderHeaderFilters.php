<?php

namespace App\Filament\Support;

use Filament\Tables\Columns\Column;
use Filament\Tables\Filters\SelectFilter;

trait HasOrderHeaderFilters
{
    private const ORDER_HEADER_FILTERS = [
        'merchant.owner.name' => 'agent_id',
        'merchant.name' => 'merchant_id',
        'application.name' => 'application_id',
        'status' => 'status',
        'paymentMethod.method_name' => 'payment_method',
        'payment_method' => 'payment_method',
    ];

    public function renderOrderHeaderFilter(Column $column): string
    {
        if ($column->isSortable()) {
            return '';
        }

        $name = self::ORDER_HEADER_FILTERS[$column->getName()] ?? null;
        $filter = $name === null ? null : $this->getTable()->getFilter($name);
        if (! $filter instanceof SelectFilter || ! $filter->isMultiple()) {
            return '';
        }

        return view('filament.tables.order-header-filter', [
            'column' => $column,
            'filterName' => $name,
            'options' => $filter->getOptions(),
            'selected' => array_map('strval', (array) ($this->tableFilters[$name]['values'] ?? [])),
        ])->render();
    }

    public function applyOrderHeaderFilter(string $name, string $value): void
    {
        $resource = static::getResource();
        abort_unless($resource::canViewAny(), 403);

        $hasVisibleColumn = collect($this->getTable()->getVisibleColumns())
            ->contains(fn (Column $column): bool => (self::ORDER_HEADER_FILTERS[$column->getName()] ?? null) === $name);
        $filter = $hasVisibleColumn ? $this->getTable()->getFilter($name) : null;
        abort_unless($filter instanceof SelectFilter && $filter->isMultiple(), 403);

        $options = $filter->getOptions();
        abort_unless($value === '' || collect($options)->contains(
            fn (mixed $option, int|string $key): bool => is_array($option)
                ? array_key_exists($value, $option)
                : (string) $key === $value,
        ), 422);

        $selected = array_map('strval', (array) ($this->tableFilters[$name]['values'] ?? []));
        $state = match (true) {
            $value === '' => [],
            in_array($value, $selected, true) => array_values(array_diff($selected, [$value])),
            default => [...$selected, $value],
        };

        $draft = $this->tableDeferredFilters;
        $this->tableFilters[$name]['values'] = $state;
        $this->updatedTableFilters();

        if ($draft !== null) {
            $draft[$name]['values'] = $state;
            $this->tableDeferredFilters = $draft;
        }
    }
}
