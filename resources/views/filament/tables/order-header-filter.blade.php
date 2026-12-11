@php
    use Filament\Support\Icons\Heroicon;
    use Illuminate\Support\Js;

    $clearAction = 'applyOrderHeaderFilter('.Js::from($filterName).", '')";
@endphp

<th scope="col" class="fi-ta-header-cell" data-order-header-filter="{{ $filterName }}">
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

            .order-header-filter-panel [aria-pressed="true"] > .fi-icon {
                color: var(--text);
            }

            .dark .order-header-filter-panel [aria-pressed="true"] > .fi-icon {
                color: var(--dark-text);
            }
        </style>
    @endonce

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

        <div class="order-header-filter-scroll">
            <x-filament::dropdown.list>
                <x-filament::dropdown.list.item
                    :color="$selected === [] ? 'success' : 'gray'"
                    :icon="$selected === [] ? Heroicon::Check : null"
                    aria-pressed="{{ $selected === [] ? 'true' : 'false' }}"
                    :wire:click="$clearAction"
                    data-dropdown-autofocus
                >
                    {{ __('filament-tables::table.filters.select.placeholder') }}
                </x-filament::dropdown.list.item>

                @foreach ($options as $key => $option)
                    @if (is_array($option))
                        <x-filament::dropdown.header>{{ $key }}</x-filament::dropdown.header>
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
                        >
                            {{ $label }}
                        </x-filament::dropdown.list.item>
                    @endforeach
                @endforeach
            </x-filament::dropdown.list>
        </div>
    </x-filament::dropdown>
</th>
