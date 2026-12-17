<?php

namespace App\Filament\Support;

use Filament\Actions\Action;
use Filament\Support\Facades\FilamentIcon;
use Filament\Support\Facades\FilamentView;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Table;
use Filament\Tables\View\TablesIconAlias;
use Filament\Tables\View\TablesRenderHook;
use Livewire\Livewire;

final class TableToolbar
{
    public static function register(): void
    {
        FilamentIcon::register([
            TablesIconAlias::HEADER_CELL_SORT_BUTTON => view('filament.tables.sort-icon', ['direction' => null]),
            TablesIconAlias::HEADER_CELL_SORT_ASC_BUTTON => view('filament.tables.sort-icon', ['direction' => 'asc']),
            TablesIconAlias::HEADER_CELL_SORT_DESC_BUTTON => view('filament.tables.sort-icon', ['direction' => 'desc']),
        ]);

        Table::configureUsing(fn (Table $table): Table => $table
            ->filtersLayout(FiltersLayout::Hidden)
            ->filtersFormColumns(['default' => 1, 'sm' => 2, 'lg' => 4])
            ->filtersTriggerAction(fn (Action $action): Action => $action->button())
            ->columnManagerTriggerAction(fn (Action $action): Action => $action->button()->label(__('admin.order.actions.display_columns'))));

        FilamentView::registerRenderHook(TablesRenderHook::HEADER_CELL, function (array $data): string {
            $livewire = Livewire::current();

            if ($data['isReordering'] || ! $livewire || ! method_exists($livewire, 'renderOrderHeaderFilter')) {
                return '';
            }

            return $livewire->renderOrderHeaderFilter($data['column']);
        });

        FilamentView::registerRenderHook(TablesRenderHook::TOOLBAR_START, function (): string {
            $livewire = Livewire::current();
            $description = $livewire instanceof HasTable
                ? ($livewire->getTable()->getArguments()['toolbarDescription'] ?? null)
                : null;

            return filled($description)
                ? view('filament.tables.toolbar-description', ['description' => $description])->render()
                : '';
        });

        FilamentView::registerRenderHook(TablesRenderHook::TOOLBAR_SEARCH_AFTER, function (): string {
            $table = self::currentFilterableTable();

            return $table ? self::trigger($table) : '';
        });

        // Filament leaves out the search/column slot on tables with filters only.
        FilamentView::registerRenderHook(TablesRenderHook::TOOLBAR_BEFORE, function (): string {
            $table = self::currentFilterableTable();

            if (! $table || $table->isSearchable() || $table->hasColumnManager()) {
                return '';
            }

            return '<div class="fi-ta-header-toolbar"><div style="margin-inline-start: auto">'.self::trigger($table).'</div></div>';
        });

        FilamentView::registerRenderHook(TablesRenderHook::TOOLBAR_AFTER, function (): string {
            $table = self::currentFilterableTable();

            return $table ? view('filament.tables.inline-filters', [
                'table' => $table,
                'id' => self::filtersId($table),
            ])->render() : '';
        });
    }

    private static function currentFilterableTable(): ?Table
    {
        $livewire = Livewire::current();

        if (! $livewire instanceof HasTable) {
            return null;
        }

        $table = $livewire->getTable();

        return $table->getFiltersLayout() === FiltersLayout::Hidden && $table->isFilterable() ? $table : null;
    }

    private static function trigger(Table $table): string
    {
        return $table->getFiltersTriggerAction()
            ->badge($table->getActiveFiltersCount())
            ->alpineClickHandler('areFiltersOpen = !areFiltersOpen')
            ->extraAttributes([
                'x-bind:aria-expanded' => 'areFiltersOpen.toString()',
                'aria-controls' => self::filtersId($table),
            ], merge: true)
            ->toHtml();
    }

    private static function filtersId(Table $table): string
    {
        return 'table-filters-'.$table->getLivewire()->getId();
    }
}
