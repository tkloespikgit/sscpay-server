@php
    $monitoringEnabled = \App\Support\PlatformMonitoringSettings::enabled();
@endphp

<x-filament::section>
    <dl class="platform-monitor-summary">
        <div>
            <dt>{{ __($scope.'monitor_switch') }}</dt>
            <dd>
                <x-filament::badge :color="$monitoringEnabled ? 'success' : 'gray'">
                    {{ __($scope.($monitoringEnabled ? 'monitor_on' : 'disabled')) }}
                </x-filament::badge>
                <x-filament::link :href="$configurationUrl">{{ __($scope.'configure') }}</x-filament::link>
            </dd>
        </div>
        <div>
            <dt>{{ __($scope.'last_collection') }}</dt>
            <dd>
                {{ $overviewActivity['lastLocal'] ?? '—' }}
                @if ($monitoringEnabled)
                    <x-filament::badge :color="$color($overviewActivity['collectionStatus'])">
                        {{ __($scope.'states.'.$overviewActivity['collectionStatus']) }}
                    </x-filament::badge>
                @endif
            </dd>
        </div>
        <div>
            <dt>{{ __($scope.'unresolved_alerts') }}</dt>
            <dd>
                <x-filament::link :href="\App\Filament\Pages\PlatformMonitoring::getUrl(['tab' => 'alerts'])"
                    :aria-label="__($scope.'active_incident_count', ['count' => $overviewActivity['count']])"
                    :color="$overviewActivity['count'] > 0 ? 'warning' : 'gray'">
                    {{ __($scope.'result_count', ['count' => $overviewActivity['count']]) }}
                </x-filament::link>
            </dd>
        </div>
    </dl>
    @if (! $monitoringEnabled)
        <p class="platform-monitor-source-note">{{ __($scope.'monitor_paused_hint') }}</p>
    @elseif ($overviewActivity['schedulerStale'])
        <p class="platform-monitor-source-note">{{ __($scope.'scheduler_stale_hint') }}</p>
    @endif
    @if ($overviewActivity['externalCritical'] > 0)
        <p class="platform-monitor-sub">{{ __($scope.'external_critical_count', ['count' => $overviewActivity['externalCritical']]) }}</p>
    @endif
</x-filament::section>

<x-filament::section :heading="__($scope.($overviewActivity['count'] === 0 && $overviewActivity['alerts']->isNotEmpty() ? 'recent_recovery' : 'current_incidents'))">
    <x-slot name="afterHeader">
        <x-filament::link :href="\App\Filament\Pages\PlatformMonitoring::getUrl(['tab' => 'alerts'])">
            {{ __($scope.'alert_handling') }}
        </x-filament::link>
    </x-slot>

    <ul class="platform-monitor-incidents">
        @forelse ($overviewActivity['alerts'] as $alert)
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
                <div class="platform-monitor-links">
                    @if ($queueUrl = \App\Filament\Pages\PlatformMonitoring::queueUrlForMonitor($alert->key))
                        <x-filament::link :href="$queueUrl">{{ __($scope.'queues') }}</x-filament::link>
                    @endif
                    <x-filament::link tag="button" wire:click="openAlert({{ $alert->id }})"
                        :aria-label="__($scope.'diagnose').' · '.\App\Services\PlatformMonitoring\MonitorCatalog::label($alert->key)">
                        {{ __($scope.'diagnose') }}
                    </x-filament::link>
                </div>
            </li>
        @empty
            <li class="platform-monitor-sub">{{ __($scope.'no_active_incidents') }}</li>
        @endforelse
    </ul>
</x-filament::section>

<x-filament::section :heading="__($scope.'monitor_states')">
    <div class="platform-monitor-controls" role="group" aria-label="{{ __($scope.'state') }}">
        @foreach (['' => 'all', 'critical' => 'states.critical', 'warning' => 'overview_warning', 'healthy' => 'states.healthy', 'unavailable' => 'overview_unavailable', 'unconfigured' => 'states.unconfigured'] as $filter => $label)
            <x-filament::button size="sm" :color="$overviewFilter === $filter ? 'primary' : 'gray'"
                aria-pressed="{{ $overviewFilter === $filter ? 'true' : 'false' }}" wire:click="$set('overviewFilter', '{{ $filter }}')">
                {{ __($scope.$label) }} · {{ $filter === '' ? $summaryCounts->sum() : $summaryCounts->get($filter, 0) }}
            </x-filament::button>
        @endforeach
        @if ($summary->except(['website'])->contains(fn (array $reading): bool => ($reading['external']['status'] ?? null) === 'unconfigured'))
            <x-filament::button size="sm" color="gray" outlined class="platform-monitor-result"
                aria-controls="platform-monitor-readings" :aria-expanded="$showUnconfiguredExternal ? 'true' : 'false'"
                wire:click="$set('showUnconfiguredExternal', {{ $showUnconfiguredExternal ? 'false' : 'true' }})">
                {{ __($scope.($showUnconfiguredExternal ? 'collapse_unconfigured_external' : 'show_unconfigured_external')) }}
            </x-filament::button>
        @endif
    </div>
    <div class="platform-monitor-table" id="platform-monitor-readings">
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
                $abnormalKeys = $summary->filter(fn (array $reading): bool => in_array($reading['status'], ['critical', 'warning', 'attention'], true))->keys()->all();
                $groups = ['abnormal' => $abnormalKeys];
                foreach (\App\Services\PlatformMonitoring\MonitorCatalog::overviewGroups() as $group => $keys) {
                    $groups[$group] = array_diff($keys, $abnormalKeys);
                }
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
                                @if (str_starts_with($key, 'worker:'))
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
                                    @if ($observation !== null && ($observation['status'] !== 'unconfigured' || $key === 'website' || $showUnconfiguredExternal))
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
                            <td class="p-2">
                                @php
                                    $seconds = $reading['local']['details']['seconds'] ?? null;
                                @endphp
                                @if (str_starts_with($key, 'worker:'))
                                    {{ $seconds !== null && ($reading['local']['details']['has_consumed'] ?? ($reading['local']['status'] === 'healthy'))
                                        ? __($scope.'probe_last_consumed', ['seconds' => $seconds])
                                        : '—' }}
                                @else
                                    {{ $age($seconds) }}
                                @endif
                            </td>
                            <td class="p-2">
                                <div class="platform-monitor-links">
                                    @if ($group === 'abnormal' && ($queueUrl = \App\Filament\Pages\PlatformMonitoring::queueUrlForMonitor($key)))
                                        <x-filament::link :href="$queueUrl">{{ __($scope.'queues') }}</x-filament::link>
                                    @endif
                                    <x-filament::link :href="$alertsUrl($key)">{{ __($scope.'view_alerts') }}</x-filament::link>
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            @empty
                <tbody><tr><td colspan="6">{{ __($scope.'monitor_empty') }}</td></tr></tbody>
            @endforelse
        </table>
    </div>
</x-filament::section>
