<x-dynamic-component :component="$getFieldWrapperView()" :field="$field" label-tag="div">
    @once
        <style>
            .cl-countries {
                --cl-border: color-mix(in srgb, currentColor 10%, transparent);
                --cl-accent: var(--primary-700);
                --cl-wash: color-mix(in srgb, var(--primary-500) 9%, transparent);
                min-width: 0; font-size: .875rem; container-type: inline-size;
            }
            .dark .cl-countries { --cl-accent: var(--primary-300); }
            .cl-countries .fi-section-header { flex-wrap: wrap; }
            .cl-countries .fi-section-header-text-ctn { min-width: min(9rem, 100%); }
            .cl-countries .cl-summary, .cl-countries .cl-clear { color: var(--cl-accent); font-size: .75rem; font-weight: 500; }
            .cl-countries :is(.cl-continent, .cl-tools, label, button) { display: flex; align-items: center; gap: .625rem; }
            .cl-countries .cl-tools { margin-bottom: .625rem; }
            .cl-countries .cl-tools .fi-input-wrp { flex: 1; min-width: 0; }
            .cl-countries .cl-tools .fi-input { font-size: .8125rem; }
            .cl-countries .cl-group { padding-inline: .5rem; margin-inline: -.25rem; }
            .cl-countries .cl-group + .cl-group { border-top: 1px solid var(--cl-border); }
            .cl-countries .cl-group.cl-active { background: var(--cl-wash); border-radius: .5rem; }
            .cl-countries :is(.cl-group + .cl-group.cl-active, .cl-active + .cl-group) { border-color: transparent; }
            .cl-countries .cl-active .cl-continent { color: var(--cl-accent); }
            .cl-countries .cl-continent label { flex: 1; font-weight: 500; overflow-wrap: anywhere; }
            .cl-countries label, .cl-countries button { cursor: pointer; min-height: 2.25rem; }
            .cl-countries label:has(:disabled), .cl-countries button:disabled { cursor: default; }
            .cl-countries button:focus-visible { outline: 2px solid var(--cl-accent); outline-offset: 2px; border-radius: .25rem; }
            .cl-countries .cl-count, .cl-countries .cl-summary { font-variant-numeric: tabular-nums; }
            .cl-countries .cl-count { font-size: .75rem; white-space: nowrap; opacity: .82; }
            .cl-countries .cl-chevron { width: .875rem; height: .875rem; }
            .cl-countries :dir(rtl) .cl-chevron { transform: rotate(180deg); }
            .cl-countries [aria-expanded="true"] .cl-chevron { transform: rotate(90deg); }
            .cl-countries .cl-preview { display: flex; gap: .375rem; align-items: center; flex-wrap: wrap; padding-bottom: .625rem; padding-inline-start: 1.625rem; font-size: .75rem; }
            .cl-countries .cl-chip { padding: .125rem .375rem; border-radius: .375rem; background: var(--gray-50); overflow-wrap: anywhere; }
            .dark .cl-countries .cl-chip { background: var(--gray-800); }
            .cl-countries .cl-options { max-height: 15rem; overflow-y: auto; padding-block: .25rem; border-top: 1px solid var(--cl-border); }
            .cl-countries .cl-options label { padding: .375rem .5rem; border-radius: .375rem; font-size: .8125rem; overflow-wrap: anywhere; }
            .cl-countries .cl-options label:hover { background: var(--cl-wash); }
            .cl-countries .cl-empty { padding: .875rem; text-align: center; }
            .cl-countries .cl-hint { margin-top: .75rem; color: var(--gray-600); font-size: .75rem; line-height: 1.6; }
            .dark .cl-countries .cl-hint { color: var(--gray-400); }
            @container (max-width: 20rem) {
                .cl-countries .fi-section-header { row-gap: .25rem; }
                .cl-countries .fi-section-header-after-ctn { margin-inline-start: 2rem; }
            }
            @media (pointer: coarse) {
                .cl-countries label, .cl-countries button { min-height: 2.75rem; }
            }
        </style>
    @endonce

    <div
        class="cl-countries"
        role="group"
        aria-labelledby="{{ $getId() }}-label"
        aria-describedby="{{ $getId() }}-country-hint"
        x-data="{
            selection: $wire.$entangle(@js($getStatePath())),
            groups: @js($getOptions()),
            search: '',
            get selected() { return this.selection ?? [] },
            get query() { return this.search.trim().toLowerCase() },
            matching(group) {
                const options = this.groups[group];
                if (!this.query || group.toLowerCase() === this.query) return options;
                return Object.fromEntries(Object.entries(options).filter(([code, label]) =>
                    code.toLowerCase() === this.query || label.toLowerCase().includes(this.query)
                ));
            },
            hasMatches(group) { return Object.keys(this.matching(group)).length > 0 },
            count(group) { return this.selected.filter(code => Object.hasOwn(this.groups[group], code)).length },
            preview(group) {
                const options = Object.entries(this.groups[group]);
                const count = this.count(group);
                const shorter = Math.min(count, options.length - count);
                if (!shorter || shorter > 3) return null;

                const excluded = count > options.length / 2;
                const names = options
                    .filter(([code]) => this.selected.includes(code) !== excluded)
                    .map(([, label]) => label.split(' · ')[0].replace(/ \([A-Z]{2}\)$/, ''));

                return { excluded, names };
            },
            setChecked(codes, checked) {
                const next = new Set(this.selected);
                for (const code of codes) {
                    if (checked) next.add(code);
                    else next.delete(code);
                }
                this.selection = [...next];
            },
        }"
    >
        <x-filament::section compact :heading="$getLabel()" icon="heroicon-o-globe-alt" icon-size="md" icon-color="primary">
            <x-slot name="afterHeader">
                <div class="cl-summary" role="status">
                    <span x-show="!selected.length">{{ $getPlaceholder() }}</span>
                    <span x-show="selected.length" x-cloak>
                        {{ __('admin.checkout_link.country_picker.selected') }}
                        <span x-text="selected.length"></span> / {{ array_sum(array_map('count', $getOptions())) }}
                    </span>
                </div>
            </x-slot>

            <div class="cl-tools">
                <x-filament::input.wrapper prefix-icon="heroicon-o-magnifying-glass">
                    <x-filament::input type="search" x-model="search" x-on:keydown.enter.prevent
                        :placeholder="__('admin.checkout_link.country_picker.search')"
                        :aria-label="__('admin.checkout_link.country_picker.search')" />
                </x-filament::input.wrapper>
                <button type="button" class="cl-clear" x-show="selected.length" x-cloak x-on:click="selection = []" @disabled($isDisabled())>
                    {{ __('admin.checkout_link.country_picker.clear') }}
                </button>
            </div>

            @foreach ($getOptions() as $continent => $countries)
                @php
                    $listId = $getId().'-countries-'.$loop->index;
                    $total = count($countries);
                @endphp
                <div class="cl-group" x-data="{ group: @js($continent), open: false, summary: null }"
                    x-effect="summary = preview(group)" x-show="hasMatches(group)"
                    x-bind:class="{ 'cl-active': count(group) > 0 }">
                    <div class="cl-continent">
                        <label>
                            <x-filament::input.checkbox
                                x-bind:checked="count(group) === {{ $total }}"
                                x-effect="$el.indeterminate = count(group) > 0 && count(group) < {{ $total }}"
                                x-on:change="setChecked(Object.keys(groups[group]), $event.target.checked)"
                                :disabled="$isDisabled()"
                            />
                            <span id="{{ $listId }}-name">{{ $continent }}</span>
                            <span class="fi-sr-only" x-show="count(group) < {{ $total }}">{{ __('admin.checkout_link.country_picker.select_all') }}</span>
                            <span class="fi-sr-only" x-show="count(group) === {{ $total }}" x-cloak>{{ __('admin.checkout_link.country_picker.deselect_all') }}</span>
                        </label>
                        <span class="cl-count" x-show="query" x-cloak><span x-text="count(group)"></span> / {{ $total }}</span>
                        <button type="button" x-show="!query" x-on:click="open = !open"
                            x-bind:aria-expanded="open" aria-controls="{{ $listId }}"
                            aria-labelledby="{{ $listId }}-toggle {{ $listId }}-name {{ $listId }}-count">
                            <span id="{{ $listId }}-toggle" class="fi-sr-only">
                                <span x-show="!open">{{ __('admin.checkout_link.country_picker.expand') }}</span>
                                <span x-show="open" x-cloak>{{ __('admin.checkout_link.country_picker.collapse') }}</span>
                            </span>
                            <span id="{{ $listId }}-count" class="cl-count"><span x-text="count(group)"></span> / {{ $total }}</span>
                            <x-filament::icon icon="heroicon-o-chevron-right" class="cl-chevron" />
                        </button>
                    </div>
                    <div class="cl-preview" x-show="!open && !query && summary" x-cloak wire:ignore>
                        <span x-show="summary?.excluded">{{ __('admin.checkout_link.country_picker.excluded') }}</span>
                        <span x-show="!summary?.excluded">{{ __('admin.checkout_link.country_picker.selected') }}</span>
                        <template x-for="name in (summary?.names ?? [])" :key="name">
                            <span class="cl-chip" x-text="name"></span>
                        </template>
                    </div>
                    <div class="cl-options" id="{{ $listId }}" role="group" aria-labelledby="{{ $listId }}-name"
                        x-show="open || query" x-cloak wire:ignore>
                        <template x-for="(label, code) in (open || query ? matching(group) : {})" :key="code">
                            <label>
                                <x-filament::input.checkbox x-bind:value="code" x-bind:checked="selected.includes(code)"
                                    x-on:change="setChecked([code], $event.target.checked)" :disabled="$isDisabled()" />
                                <span x-text="label"></span>
                            </label>
                        </template>
                    </div>
                </div>
            @endforeach
            <p class="cl-empty" x-show="!Object.keys(groups).some(group => hasMatches(group))" x-cloak>{{ $getNoSearchResultsMessage() }}</p>
            <p class="cl-hint" id="{{ $getId() }}-country-hint">{{ __('admin.checkout_link.help.supported_countries') }}</p>
        </x-filament::section>
    </div>
</x-dynamic-component>
