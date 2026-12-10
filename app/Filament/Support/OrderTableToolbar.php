<?php

namespace App\Filament\Support;

use Filament\Actions\Action;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Table;
use Livewire\Component;

final class OrderTableToolbar
{
    public static function configure(Table $table): Table
    {
        return $table
            ->filtersLayout(FiltersLayout::Hidden)
            ->filtersFormColumns(4)
            ->filtersTriggerAction(fn (Action $action): Action => $action->button())
            ->columnManagerTriggerAction(fn (Action $action): Action => $action->button()->label(__('admin.order.actions.display_columns')));
    }

    public static function inlineFiltersFor(?Component $page): ?Table
    {
        if (! $page instanceof HasTable || ! method_exists($page, 'renderOrderHeaderFilter')) {
            return null;
        }

        $table = $page->getTable();

        return $table->getFiltersLayout() === FiltersLayout::Hidden ? $table : null;
    }
}
