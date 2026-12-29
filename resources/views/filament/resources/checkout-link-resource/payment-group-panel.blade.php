@once
    <style>
        .cl-group-panel { min-width: 0; }
        .cl-group-panel .fi-section-header { flex-wrap: wrap; }
        .cl-group-panel .fi-section-header-text-ctn { min-width: min-content; }
        .cl-group-panel .fi-section-header-after-ctn { margin-inline-start: auto; }
        .cl-group-list { container: cl-groups / inline-size; display: grid; gap: .5rem; }
        .cl-group-row, .cl-group-choice {
            display: flex; align-items: center; min-width: 0; gap: .625rem;
            border: 1px solid color-mix(in srgb, currentColor 14%, transparent); border-radius: .625rem;
        }
        .cl-group-row:has(:checked), .cl-group-choice:has(:checked) {
            border-color: color-mix(in srgb, var(--primary-500) 60%, transparent);
            background: color-mix(in srgb, var(--primary-500) 7%, transparent);
        }
        .cl-group-row:has(:focus-visible), .cl-group-choice:has(:focus-visible) { outline: 2px solid var(--primary-500); outline-offset: 2px; }
        .cl-group-label, .cl-group-choice { display: flex; align-items: center; gap: .625rem; min-height: 3.25rem; padding: .5rem .75rem; cursor: pointer; }
        .cl-group-label { flex: 1; min-width: 0; padding-inline-end: 0; }
        .cl-group-label:has(:disabled) { cursor: default; }
        .cl-group-label input, .cl-group-choice input { flex: none; }
        .cl-group-logo { flex: none; width: 4.5rem; height: 1.875rem; object-fit: contain; background: white; padding: .125rem; border-radius: .375rem; }
        .cl-group-name { min-width: 0; font-size: .875rem; font-weight: 500; overflow-wrap: anywhere; }
        .cl-group-key, .cl-group-status { display: block; font-size: .75rem; font-weight: 400; }
        .cl-group-key { opacity: .7; }
        .cl-group-status { color: var(--danger-700); }
        .dark .cl-group-status { color: var(--danger-400); }
        .cl-group-default { margin-inline-start: auto; flex: none; color: var(--primary-700); font-size: .75rem; font-weight: 600; }
        .dark .cl-group-default { color: var(--primary-400); }
        .cl-group-remove { flex: none; display: grid; place-items: center; width: 2.25rem; min-height: 2.75rem; cursor: pointer; opacity: .7; }
        .cl-group-remove:is(:hover, :focus-visible) { color: var(--danger-600); opacity: 1; }
        .cl-group-empty, .cl-group-help { font-size: .8125rem; line-height: 1.5; opacity: .75; }
        .cl-group-help { margin-top: .625rem; }
        .cl-group-empty { padding: 1.25rem .5rem; text-align: center; border: 1px dashed color-mix(in srgb, currentColor 20%, transparent); border-radius: .625rem; }
        .cl-group-choices { display: grid; gap: .5rem; margin-top: .875rem; max-height: min(48dvh, 25rem); overflow-y: auto; padding: .25rem; }
        .cl-group-choice:hover { background: color-mix(in srgb, currentColor 5%, transparent); }
        @container cl-groups (max-width: 20rem) {
            .cl-group-row { gap: .25rem; }
            .cl-group-label { gap: .5rem; padding-inline-start: .5rem; }
            .cl-group-logo { width: 3.25rem; height: 1.5rem; }
            .cl-group-name { font-size: .8125rem; }
        }
    </style>
@endonce

@php
    $pickerId = 'checkout-link-group-picker-'.($merchantId ?? 'none');
    $choices = $groups->filter(fn ($group): bool => $group->is_active && ! $group->trashed())
        ->map(fn ($group): array => [
            'id' => (int) $group->id,
            'name' => $group->group_name,
            'key' => $group->group_key,
            'logo' => $group->logoUrl(),
        ])->values()->all();
@endphp

<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    <div
        class="cl-group-panel"
        wire:key="checkout-link-groups-{{ $merchantId ?? 'none' }}"
        x-data="{
            selection: $wire.$entangle(@js($getStatePath())),
            choices: @js($choices),
            pickerId: @js($pickerId),
            search: '',
            pending: [],
            get rows() { return Array.isArray(this.selection) ? this.selection : [] },
            selected(id) { return this.rows.some(row => Number(row.id) === id) },
            isDefault(id) { return this.rows.some(row => Number(row.id) === id && row.is_default) },
            get matches() {
                const query = this.search.trim().toLowerCase();
                return this.choices.filter(group => !this.selected(group.id)
                    && (group.name + ' ' + group.key).toLowerCase().includes(query));
            },
            openPicker() {
                this.search = '';
                this.pending = [];
                this.$dispatch('open-modal', { id: this.pickerId });
            },
            addPending() {
                const rows = [...this.rows];
                for (const id of new Set(this.pending.map(Number))) {
                    if (this.selected(id) || !this.choices.some(group => group.id === id)) continue;
                    rows.push({ id, is_default: !rows.length });
                }
                this.selection = rows;
            },
            remove(id) {
                const rows = this.rows.filter(row => Number(row.id) !== id);
                if (rows.length && !rows.some(row => row.is_default)) {
                    rows[0] = { ...rows[0], is_default: true };
                }
                this.selection = rows;
            },
            makeDefault(id) {
                this.selection = this.rows.map(row => ({ ...row, is_default: Number(row.id) === id }));
            },
        }"
    >
        <x-filament::section compact icon="heroicon-o-credit-card" icon-size="md" icon-color="primary"
            :heading="__('admin.checkout_link.group_panel.title')">
            @if ($merchantId)
                <x-slot name="afterHeader">
                    <x-filament::link tag="button" size="sm" icon="heroicon-m-plus"
                        x-ref="addGroups" x-on:click="openPicker()" aria-haspopup="dialog"
                        aria-controls="{{ $pickerId }}" :disabled="$isDisabled()">
                        {{ __('admin.checkout_link.group_panel.add') }}
                    </x-filament::link>
                </x-slot>

                <div class="cl-group-list" role="radiogroup" aria-label="{{ __('admin.checkout_link.group_panel.set_default') }}">
                    @foreach ($groups as $group)
                        @php $groupId = (int) $group->id; @endphp
                        <div class="cl-group-row" wire:key="checkout-link-group-{{ $merchantId }}-{{ $groupId }}"
                            x-show="selected({{ $groupId }})" x-cloak>
                            <label class="cl-group-label">
                                <x-filament::input.radio name="{{ $getId() }}-default" value="{{ $groupId }}"
                                    x-bind:checked="isDefault({{ $groupId }})" x-on:change="makeDefault({{ $groupId }})"
                                    :disabled="$isDisabled() || $group->trashed() || ! $group->is_active" />
                                @if ($logo = $group->logoUrl())
                                    <img class="cl-group-logo" src="{{ $logo }}" alt="" loading="lazy">
                                @endif
                                <span class="cl-group-name">
                                    {{ $group->group_name }}
                                    <span class="cl-group-key">{{ $group->group_key }}</span>
                                    @if ($group->trashed())
                                        <span class="cl-group-status">{{ __('admin.checkout_link.group_panel.deleted') }}</span>
                                    @elseif (! $group->is_active)
                                        <span class="cl-group-status">{{ __('admin.checkout_link.group_panel.inactive') }}</span>
                                    @endif
                                </span>
                                <span class="cl-group-default" x-show="isDefault({{ $groupId }})">{{ __('admin.checkout_link.group_panel.default') }}</span>
                            </label>
                            <button type="button" class="cl-group-remove" @disabled($isDisabled())
                                x-on:click="remove({{ $groupId }}); $nextTick(() => $refs.addGroups.focus())"
                                aria-label="{{ __('admin.checkout_link.group_panel.remove_named', ['name' => $group->group_name]) }}">
                                <x-filament::icon icon="heroicon-m-x-mark" :size="\Filament\Support\Enums\IconSize::Small" />
                            </button>
                        </div>
                    @endforeach
                </div>
                <p x-show="!rows.length" x-cloak class="cl-group-empty">{{ __('admin.checkout_link.group_panel.empty_included') }}</p>
                <p x-show="rows.length" x-cloak class="cl-group-help">{{ __('admin.checkout_link.group_panel.description') }}</p>
            @else
                <p class="cl-group-empty">{{ __('admin.checkout_link.group_panel.choose_merchant') }}</p>
            @endif
        </x-filament::section>

        @if ($merchantId && ! $isDisabled())
            <x-filament::modal :id="$pickerId" width="md" :heading="__('admin.checkout_link.group_panel.add')">
                <x-filament::input.wrapper prefix-icon="heroicon-m-magnifying-glass">
                    <x-filament::input type="search" x-model="search" x-on:keydown.enter.prevent
                        :placeholder="__('admin.checkout_link.group_panel.search')"
                        :aria-label="__('admin.checkout_link.group_panel.search_available')" />
                </x-filament::input.wrapper>
                <div class="cl-group-choices" role="group" aria-label="{{ __('admin.checkout_link.group_panel.available') }}">
                    <template x-for="group in matches" :key="group.id">
                        <label class="cl-group-choice">
                            <x-filament::input.checkbox x-bind:value="group.id" x-model="pending" />
                            <template x-if="group.logo">
                                <img class="cl-group-logo" x-bind:src="group.logo" alt="" loading="lazy">
                            </template>
                            <span class="cl-group-name">
                                <span x-text="group.name"></span>
                                <span class="cl-group-key" x-text="group.key"></span>
                            </span>
                        </label>
                    </template>
                    <p x-show="!matches.length" class="cl-group-empty">{{ __('admin.checkout_link.group_panel.empty_available') }}</p>
                </div>
                <x-slot name="footerActions">
                    <x-filament::button type="button" x-on:click="addPending(); close()" x-bind:disabled="!pending.length">
                        {{ __('admin.checkout_link.group_panel.done') }}
                        <span x-show="pending.length" x-text="'(' + pending.length + ')'" aria-live="polite"></span>
                    </x-filament::button>
                </x-slot>
            </x-filament::modal>
        @endif
    </div>
</x-dynamic-component>
