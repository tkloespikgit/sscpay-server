@php
    use Filament\Support\Icons\Heroicon;
    use Filament\Tables\View\TablesIconAlias;
    use Illuminate\Support\Js;

    $clearAction = 'applyOrderHeaderFilter('.Js::from($filterName).", '')";
    $searchPrompt = __('filament-forms::components.select.search_prompt');
@endphp

<th
    scope="col"
    @class(['fi-ta-header-cell', 'fi-ta-header-cell-sorted' => $sortDirection !== null])
    data-order-header-filter="{{ $filterName }}"
    @if ($column->isSortable())
        aria-sort="{{ match ($sortDirection) { 'asc' => 'ascending', 'desc' => 'descending', default => 'none' } }}"
    @endif
>
    @once
        <style>
            .fi-dropdown-panel.order-header-filter-panel {
                width: max-content;
            }

            .order-header-filter-scroll {
                min-width: min(20rem, calc(100vw - 2rem));
                max-width: calc(100vw - 2rem);
                max-height: 18rem;
                overflow: auto;
            }

            .order-header-filter-scroll > .fi-dropdown-list {
                width: max-content;
                min-width: 100%;
                white-space: nowrap;
            }

            .order-header-filter-search,
            .order-header-filter-empty {
                padding: 0.5rem;
            }

            .order-header-filter-empty {
                color: var(--gray-500);
                font-size: 0.875rem;
            }

            .dark .order-header-filter-empty {
                color: var(--gray-400);
            }

            .order-header-filter-controls {
                display: inline-flex;
                align-items: center;
                gap: 0.375rem;
            }

            .order-header-filter-panel [aria-pressed="true"] > .fi-icon {
                color: var(--text);
            }

            .dark .order-header-filter-panel [aria-pressed="true"] > .fi-icon {
                color: var(--dark-text);
            }
        </style>
    @endonce

    <div class="order-header-filter-controls">
        <x-filament::dropdown
            placement="bottom-start"
            :teleport="true"
            :shift="true"
            width="fi-width-none order-header-filter-panel"
            wire:key="order-header-filter-{{ $filterName }}"
        >
            <x-slot name="trigger">
                <button type="button" class="fi-ta-header-cell-sort-btn">
                    <span>{{ $column->getLabel() }}</span>
                    {{ \Filament\Support\generate_icon_html(Heroicon::ChevronDown, size: \Filament\Support\Enums\IconSize::Small) }}

                    @if ($selected !== [])
                        <x-filament::badge size="sm">{{ count($selected) }}</x-filament::badge>
                    @endif
                </button>
            </x-slot>

            <div
                x-data="{
                    search: '',
                    matches(label) {
                        return label.toLocaleLowerCase().includes(this.search.trim().toLocaleLowerCase())
                    },
                    hasMatches() {
                        return Array.from(this.$refs.options.querySelectorAll('[data-option-label]'))
                            .some(option => this.matches(option.dataset.optionLabel))
                    },
                    resetSearch() {
                        this.search = ''
                        this.$refs.options.scrollTop = 0
                    },
                }"
            >
                <div class="order-header-filter-search">
                    <x-filament::input.wrapper :prefix-icon="Heroicon::MagnifyingGlass">
                        <x-filament::input
                            type="search"
                            x-model="search"
                            x-on:input="$refs.options.scrollTop = 0"
                            x-on:keydown.enter.prevent
                            x-on:dropdown-autofocus="resetSearch()"
                            :placeholder="$searchPrompt"
                            :aria-label="$column->getLabel().' · '.$searchPrompt"
                            data-dropdown-autofocus
                        />
                    </x-filament::input.wrapper>
                </div>

                <div class="order-header-filter-scroll" x-ref="options">
                    <x-filament::dropdown.list>
                        <x-filament::dropdown.list.item
                            :color="$selected === [] ? 'success' : 'gray'"
                            :icon="$selected === [] ? Heroicon::Check : null"
                            aria-pressed="{{ $selected === [] ? 'true' : 'false' }}"
                            :wire:click="$clearAction"
                        >
                            {{ __('filament-tables::table.filters.select.placeholder') }}
                        </x-filament::dropdown.list.item>

                        @foreach ($options as $key => $option)
                            @if (is_array($option))
                                <x-filament::dropdown.header x-show="{{ Js::from(array_values($option)) }}.some(label => matches(label))">
                                    {{ $key }}
                                </x-filament::dropdown.header>
                            @endif

                            @foreach (is_array($option) ? $option : [$key => $option] as $value => $label)
                                @php
                                    $isSelected = in_array((string) $value, $selected, true);
                                    $action = 'applyOrderHeaderFilter('.Js::from($filterName).', '.Js::from((string) $value).')';
                                @endphp

                                <x-filament::dropdown.list.item
                                    :color="$isSelected ? 'success' : 'gray'"
                                    :icon="$isSelected ? Heroicon::Check : null"
                                    aria-pressed="{{ $isSelected ? 'true' : 'false' }}"
                                    :wire:click="$action"
                                    data-option-label="{{ $label }}"
                                    x-show="matches($el.dataset.optionLabel)"
                                >
                                    {{ $label }}
                                </x-filament::dropdown.list.item>
                            @endforeach
                        @endforeach
                    </x-filament::dropdown.list>

                    <p class="order-header-filter-empty" x-cloak x-show="search.trim() && !hasMatches()" role="status">
                        {{ __('filament-forms::components.select.no_search_results_message') }}
                    </p>
                </div>
            </div>
        </x-filament::dropdown>

        @if ($column->isSortable())
            @php
                $sortLabel = __('filament-tables::table.sorting.fields.column.label').' · '.$column->getLabel();
                $sortAlias = match ($sortDirection) {
                    'asc' => TablesIconAlias::HEADER_CELL_SORT_ASC_BUTTON,
                    'desc' => TablesIconAlias::HEADER_CELL_SORT_DESC_BUTTON,
                    default => TablesIconAlias::HEADER_CELL_SORT_BUTTON,
                };
            @endphp

            <button
                type="button"
                class="fi-ta-header-cell-sort-btn"
                wire:click="sortTable({{ Js::from($column->getName()) }})"
                aria-label="{{ $sortLabel }}"
                title="{{ $sortLabel }}"
            >
                {{ \Filament\Support\generate_icon_html(Heroicon::ArrowsUpDown, alias: $sortAlias, size: \Filament\Support\Enums\IconSize::Small) }}
            </button>
        @endif
    </div>
</th>
