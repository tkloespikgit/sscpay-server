<?php

namespace App\Filament\Support;

use Filament\Tables\Columns\Column;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;

trait HasOrderHeaderFilters
{
    /** @return array<string, string> */
    protected function headerFilterColumns(): array
    {
        return [
            'merchant.owner.name' => 'agent_id',
            'merchant.name' => 'merchant_id',
            'application.name' => 'application_id',
            'status' => 'status',
            'paymentMethod.method_name' => 'payment_method',
            'payment_method' => 'payment_method',
        ];
    }

    public function renderOrderHeaderFilter(Column $column): string
    {
        $name = $this->headerFilterColumns()[$column->getName()] ?? null;
        $filter = $name === null ? null : $this->getTable()->getFilter($name);
        if (! $filter instanceof SelectFilter) {
            return '';
        }

        $stateKey = $filter->isMultiple() ? 'values' : 'value';
        $state = $this->tableFilters[$name][$stateKey] ?? null;
        if (is_bool($state)) {
            $state = (int) $state;
        }

        $sortDirection = $column->isSortable() && $this->getTableSortColumn() === $column->getName()
            ? $this->getTableSortDirection()
            : null;

        return view('filament.tables.order-header-filter', [
            'column' => $column,
            'filterName' => $name,
            'options' => $this->headerFilterOptions($filter),
            'selected' => $state === '' ? [] : array_map('strval', (array) $state),
            'sortDirection' => $sortDirection,
        ])->render();
    }

    public function applyOrderHeaderFilter(string $name, string $value): void
    {
        abort_unless($this->canApplyHeaderFilters(), 403);

        $columns = $this->headerFilterColumns();
        $hasVisibleColumn = collect($this->getTable()->getVisibleColumns())
            ->contains(fn (Column $column): bool => ($columns[$column->getName()] ?? null) === $name);
        $filter = $hasVisibleColumn ? $this->getTable()->getFilter($name) : null;
        abort_unless($filter instanceof SelectFilter, 403);

        $options = $this->headerFilterOptions($filter);
        abort_unless($value === '' || collect($options)->contains(
            fn (mixed $option, int|string $key): bool => is_array($option)
                ? array_key_exists($value, $option)
                : (string) $key === $value,
        ), 422);

        $stateKey = $filter->isMultiple() ? 'values' : 'value';
        if ($filter->isMultiple()) {
            $selected = array_map('strval', (array) ($this->tableFilters[$name][$stateKey] ?? []));
            $state = match (true) {
                $value === '' => [],
                in_array($value, $selected, true) => array_values(array_diff($selected, [$value])),
                default => [...$selected, $value],
            };
        } else {
            $state = $value === '' ? null : $value;
        }

        $draft = $this->tableDeferredFilters;
        $this->tableFilters[$name][$stateKey] = $state;
        $this->updatedTableFilters();

        if ($draft !== null) {
            $draft[$name][$stateKey] = $state;
            $this->tableDeferredFilters = $draft;
        }
    }

    protected function canApplyHeaderFilters(): bool
    {
        return static::getResource()::canViewAny();
    }

    private function headerFilterOptions(SelectFilter $filter): array
    {
        return $filter instanceof TernaryFilter
            ? [1 => $filter->getTrueLabel(), 0 => $filter->getFalseLabel()]
            : $filter->getOptions();
    }
}
