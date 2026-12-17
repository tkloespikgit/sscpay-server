<div id="{{ $id }}" class="fi-ta-filters-above-content-ctn" x-cloak x-show="areFiltersOpen">
    <x-filament-tables::filters
        :apply-action="$table->getFiltersApplyAction()"
        :form="$table->getFiltersForm()"
        :reset-action="$table->getFiltersResetAction()"
        :reset-action-position="$table->getFiltersResetActionPosition()"
    />
</div>
