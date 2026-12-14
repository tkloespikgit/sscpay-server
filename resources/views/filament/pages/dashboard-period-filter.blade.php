<x-filament::section
    divided
    x-on:dashboard-order-detail.window="$wire.mountAction('orderDetails', $event.detail)"
    x-on:dashboard-ranking-selected.window="$wire.openDashboardRanking($event.detail.report, $event.detail.id ?? null)"
    x-on:dashboard-report-opened.window="$nextTick(() => document.getElementById('data-reports')?.scrollIntoView({ block: 'start' }))"
>
    @php
        $superAdmin = (bool) auth()->user()?->is_super_admin;
        $coverage = $superAdmin ? $this->getDashboardCoverage() : null;
    @endphp
    <x-slot name="heading">
        {{ __('admin.dashboard.filters.period') }}
    </x-slot>

    <x-slot name="description">
        {{ $this->getDateRangeLabel() }}
        @if ($coverage['last_completed'] ?? null)
            · {{ __('admin.dashboard.stats.last_completed', ['time' => $coverage['last_completed']->format('Y-m-d H:i')]) }}
        @endif
    </x-slot>

    @if ($this->refreshTodayStatsAction->isVisible())
        <x-slot name="afterHeader">
            {{ $this->refreshTodayStatsAction }}
        </x-slot>
    @endif

    <x-filament::tabs :label="__('admin.dashboard.filters.period')">
        @foreach ($this->getPeriodOptions() as $period => $label)
            <x-filament::tabs.item
                :active="$this->filters['period'] === $period"
                wire:click="selectPeriod('{{ $period }}')"
                wire:loading.attr="disabled"
                wire:target="selectPeriod"
                wire:key="dashboard-period-{{ $period }}"
            >
                {{ $label }}
            </x-filament::tabs.item>
        @endforeach

        <x-filament::tabs.item
            :active="$this->filters['period'] === 'custom'"
            wire:click="mountAction('customDateRange')"
            wire:loading.attr="disabled"
            wire:target="mountAction"
        >
            {{ __('admin.dashboard.periods.custom') }}
        </x-filament::tabs.item>
    </x-filament::tabs>

    {{ $this->dimensionFiltersForm }}

    @if ($superAdmin)
        @php($selectedDimensions = $this->getSelectedDashboardDimensions())
        @if ($selectedDimensions !== [] || $this->filters['period'] !== 'last_30_days')
            <div style="display: flex; gap: .5rem; align-items: center; flex-wrap: wrap; margin-top: .75rem;">
                @foreach ($selectedDimensions as $field => $label)
                    @php($dimension = $field === 'owner_id' ? __('admin.dashboard.filters.owner') : __('admin.order_stats.filters.'.str_replace('_id', '', $field)))
                    <x-filament::button size="xs" color="gray" outlined :aria-label="__('admin.dashboard.filters.remove', ['name' => $label])" wire:click="clearDashboardDimension('{{ $field }}')">
                        {{ $dimension }} · {{ $label }} ×
                    </x-filament::button>
                @endforeach
                <x-filament::button size="xs" color="gray" wire:click="resetDashboardFilters">
                    {{ __('admin.dashboard.filters.reset') }}
                </x-filament::button>
            </div>
        @endif
        @if ($coverage['missing'] !== [])
            @php($missing = $coverage['missing'])
            <div style="margin-top: .75rem;">
                <x-filament::badge color="warning" :tooltip="implode(', ', $missing)">
                    {{ __('admin.dashboard.stats.pending_dates', ['count' => count($missing), 'dates' => implode(', ', array_slice($missing, 0, 3)).(count($missing) > 3 ? '…' : '')]) }}
                </x-filament::badge>
            </div>
        @endif
    @endif

    <x-slot name="footer">
        {{ __('admin.dashboard.stats.data_note') }}
    </x-slot>
</x-filament::section>
