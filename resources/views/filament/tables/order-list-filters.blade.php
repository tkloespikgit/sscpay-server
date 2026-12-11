<div id="order-list-filters" class="fi-ta-filters-above-content-ctn" x-cloak x-show="areFiltersOpen">
    <x-filament-tables::filters
        :apply-action="$table->getFiltersApplyAction()"
        :form="$table->getFiltersForm()"
        :reset-action="method_exists($table, 'getFiltersResetAction') ? $table->getFiltersResetAction() : null"
        :reset-action-position="$table->getFiltersResetActionPosition()"
    />
</div>
