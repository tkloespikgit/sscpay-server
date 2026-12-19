<div class="platform-monitor-overview-grid">
    <x-filament::section :heading="__($scope.'current_incidents')">
        <x-slot name="afterHeader">
            <x-filament::link :href="\App\Filament\Pages\PlatformMonitoring::getUrl(['tab' => 'alerts'])">
                {{ __($scope.'alerts') }}
            </x-filament::link>
        </x-slot>

        <p class="platform-monitor-sub">{{ __($scope.'active_incident_count', ['count' => $overviewActivity['count']]) }}</p>
        <ul class="platform-monitor-incidents">
            @foreach ($overviewActivity['alerts'] as $alert)
                <li class="platform-monitor-incident" wire:key="overview-alert-{{ $alert->id }}">
                    <div>
                        <div class="platform-monitor-links">
                            <x-filament::badge :color="$color($alert->severity)">{{ __($scope.'states.'.$alert->severity) }}</x-filament::badge>
                            <x-filament::badge :color="$color($alert->status)">{{ __($scope.'states.'.$alert->status) }}</x-filament::badge>
                        </div>
                        <h3>{{ \App\Services\PlatformMonitoring\MonitorCatalog::label($alert->key) }}</h3>
                        @if (isset($alert->details['count'], $alert->details['currency_codes']))
                            <p>{{ __($scope.'summary_currencies', ['count' => count($alert->details['currency_codes'])]) }}</p>
                        @elseif (isset($alert->details['count']))
                            <p>{{ __($scope.'summary_count', ['count' => $alert->details['count']]) }}
                                @if (isset($alert->details['seconds']))
                                    · {{ $age($alert->details['seconds']) }}
                                @endif
                            </p>
                        @elseif (isset($alert->details['seconds']))
                            <p>{{ $age($alert->details['seconds']) }}</p>
                        @endif
                        <p class="platform-monitor-sub">
                            {{ __($scope.(str_starts_with($alert->key, 'external:') ? 'external' : 'local')) }} ·
                            {{ __($scope.($alert->resolved_at ? 'states.resolved' : 'first_seen')) }}
                            {{ $alert->resolved_at ?? \Illuminate\Support\Carbon::parse($alert->history[0]['at'] ?? $alert->last_seen_at)->setTimezone(config('app.timezone'))->toDateTimeString() }}
                        </p>
                    </div>
                    <x-filament::link tag="button" wire:click="openAlert({{ $alert->id }})"
                        :aria-label="__($scope.'diagnose').' · '.\App\Services\PlatformMonitoring\MonitorCatalog::label($alert->key)">
                        {{ __($scope.'diagnose') }}
                    </x-filament::link>
                </li>
            @endforeach
        </ul>
    </x-filament::section>

    <x-filament::section :heading="__($scope.'monitor_data_health')">
        <div class="platform-monitor-source-health">
            <div>
                <h3>{{ __($scope.'local') }}</h3>
                <p class="platform-monitor-sub">{{ __($scope.'latest_collection', ['time' => $overviewActivity['lastLocal'] ?? '—']) }}</p>
                <p>{{ __($scope.'local_unavailable_count', ['count' => $overviewActivity['localUnavailable']]) }}</p>
            </div>
            <div>
                <h3>{{ __($scope.'external') }}</h3>
                <p class="platform-monitor-sub">{{ __($scope.'latest_callback', ['time' => $overviewActivity['lastExternal'] ?? '—']) }}</p>
                @if ($overviewActivity['externalCritical'] > 0)
                    <x-filament::badge color="danger">{{ __($scope.'external_critical_count', ['count' => $overviewActivity['externalCritical']]) }}</x-filament::badge>
                @endif
                <p class="platform-monitor-sub">{{ __($scope.'external_change_note') }}</p>
            </div>
            @if ($overviewActivity['schedulerStale'] || $overviewActivity['localUnavailable'] > 0)
                <p class="platform-monitor-source-note">{{ __($scope.($overviewActivity['schedulerStale'] ? 'scheduler_stale_hint' : 'unavailable_hint')) }}</p>
            @endif
        </div>
    </x-filament::section>
</div>

<x-filament::section :heading="__($scope.'monitor_states')" :description="__($scope.'overview_help')">
    <div class="platform-monitor-controls" role="group" aria-label="{{ __($scope.'state') }}">
        @foreach (['' => 'all', 'critical' => 'states.critical', 'warning' => 'overview_warning', 'healthy' => 'states.healthy', 'unavailable' => 'overview_unavailable', 'unconfigured' => 'states.unconfigured'] as $filter => $label)
            <x-filament::button size="sm" :color="$overviewFilter === $filter ? 'primary' : 'gray'"
                aria-pressed="{{ $overviewFilter === $filter ? 'true' : 'false' }}" wire:click="$set('overviewFilter', '{{ $filter }}')">
                {{ __($scope.$label) }} · {{ $filter === '' ? $summaryCounts->sum() : $summaryCounts->get($filter, 0) }}
            </x-filament::button>
        @endforeach
    </div>
    <div class="platform-monitor-table">
        <table class="w-full text-sm">
            <thead class="text-start">
                <tr>
                    <th scope="col" class="p-2 text-start">{{ __($scope.'monitor') }}</th>
                    <th scope="col" class="p-2 text-start">{{ __($scope.'local') }}</th>
                    <th scope="col" class="p-2 text-start">{{ __($scope.'external') }}</th>
                    <th scope="col" class="p-2 text-start">{{ __($scope.'count') }}</th>
                    <th scope="col" class="p-2 text-start">{{ __($scope.'wait') }}</th>
                    <th scope="col" class="p-2 text-start">{{ __($scope.'details') }}</th>
                </tr>
            </thead>
            @php
                $groups = \App\Services\PlatformMonitoring\MonitorCatalog::overviewGroups();
            @endphp
            @forelse (array_filter($groups, fn ($keys) => $summary->only($keys)->isNotEmpty()) as $group => $keys)
                <tbody wire:key="monitor-group-{{ $group }}">
                    <tr class="platform-monitor-queue-heading">
                        <th scope="rowgroup" colspan="6">{{ __($scope.'monitor_groups.'.$group) }}</th>
                    </tr>
                    @foreach ($summary->only($keys) as $key => $reading)
                        <tr wire:key="monitor-{{ $key }}" data-monitor-status="{{ $reading['status'] }}">
                            <th scope="row" class="p-2 text-start font-medium">
                                {{ \App\Services\PlatformMonitoring\MonitorCatalog::label($key) }}
                                @if ($group === 'workers')
                                    @php
                                        $queue = \Illuminate\Support\Str::after($key, 'worker:');
                                        $jobs = \App\Services\PlatformMonitoring\MonitorCatalog::QUEUES[$queue];
                                    @endphp
                                    <span class="platform-monitor-sub font-normal">
                                        {{ implode(' · ', array_map(fn (string $job): string => __($scope.'jobs.'.$job), $jobs)) }}
                                    </span>
                                @endif
                            </th>
                            @foreach (['local', 'external'] as $source)
                                @php
                                    $observation = $reading[$source];
                                @endphp
                                <td class="p-2" data-monitor-source="{{ $source }}">
                                    @if ($observation !== null)
                                        <x-filament::badge :color="$color($observation['status'])">{{ __($scope.'states.'.$observation['status']) }}</x-filament::badge>
                                        @isset($observation['time'])
                                            <span class="platform-monitor-sub">{{ $observation['time'] }}</span>
                                        @endisset
                                        @if ($observation['status'] === 'unconfigured')
                                            <x-filament::link :href="$configurationUrl">{{ __($scope.'configure') }}</x-filament::link>
                                        @endif
                                    @else
                                        —
                                    @endif
                                </td>
                            @endforeach
                            <td class="p-2">{{ $reading['local']['details']['count'] ?? '—' }}</td>
                            <td class="p-2">{{ $age($reading['local']['details']['seconds'] ?? null) }}</td>
                            <td class="p-2"><x-filament::link :href="$alertsUrl($key)">{{ __($scope.'view_alerts') }}</x-filament::link></td>
                        </tr>
                    @endforeach
                </tbody>
            @empty
                <tbody><tr><td colspan="6">{{ __($scope.'monitor_empty') }}</td></tr></tbody>
            @endforelse
        </table>
    </div>
</x-filament::section>
