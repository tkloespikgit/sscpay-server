<x-filament-panels::page>
    @php
        $scope = 'platform_monitoring.';
        $age = fn ($value): string => match (true) {
            $value === null => '—',
            $value >= 3600 => __($scope.'hours_minutes', ['hours' => intdiv($value, 3600), 'minutes' => intdiv($value % 3600, 60)]),
            $value >= 60 => __($scope.'minutes', ['value' => intdiv($value, 60)]),
            default => __($scope.'seconds', ['value' => $value]),
        };
        $configurationUrl = \App\Filament\Resources\SystemConfigResource::getUrl('index', ['search' => 'platform_monitoring']);
        $alertsUrl = fn (string $monitor): string => \App\Filament\Pages\PlatformMonitoring::getUrl(['tab' => 'alerts', 'state' => 'all', 'monitor' => $monitor]);
        $color = fn (string $status): string => match ($status) {
            'critical' => 'danger', 'warning', 'attention' => 'warning', 'healthy', 'resolved' => 'success',
            'assigned', 'awaiting' => 'info', 'stale' => 'warning', default => 'gray',
        };
    @endphp

    @include('filament.platform-monitoring.styles')

    <div class="platform-monitor" wire:poll.60s>
        <div class="platform-monitor-toolbar">
            @include('filament.platform-monitoring.tabs', ['monitoringTab' => $activeTab])

            <x-filament::button size="sm" color="gray" outlined icon="heroicon-m-arrow-path" wire:click="refreshMonitoring">
                {{ __($scope.'refresh_view') }}
            </x-filament::button>
        </div>

        @if (! \App\Support\PlatformMonitoringSettings::enabled())
            <div class="platform-monitor-links">
                <x-filament::badge color="warning">{{ __($scope.'disabled') }}</x-filament::badge>
                <x-filament::link :href="$configurationUrl">{{ __($scope.'configure') }}</x-filament::link>
            </div>
        @endif

        @if ($activeTab === 'overview')
            @include('filament.platform-monitoring.overview')
        @elseif ($activeTab === 'queues')
            <x-filament::section :heading="__($scope.'queues')" :description="__($scope.'queue_help')">
                <div class="platform-monitor-controls">
                    <div class="platform-monitor-links" role="group" aria-label="{{ __($scope.'state') }}">
                        @foreach (['' => 'all', 'abnormal' => 'abnormal_only', 'unavailable' => 'queue_unavailable_only'] as $filter => $label)
                            <x-filament::button size="sm" :color="$queueFilter === $filter ? 'primary' : 'gray'"
                                aria-pressed="{{ $queueFilter === $filter ? 'true' : 'false' }}" wire:click="$set('queueFilter', '{{ $filter }}')">
                                {{ __($scope.$label) }}
                            </x-filament::button>
                        @endforeach
                    </div>
                    <div class="platform-monitor-queue-filter">
                        {{ $this->queueFilterForm }}
                        <x-filament::icon icon="heroicon-m-funnel" class="platform-monitor-queue-filter-icon" aria-hidden="true" />
                    </div>
                </div>
                <div class="platform-monitor-table">
                    <table class="w-full text-sm">
                        <thead>
                            <tr>
                                @foreach (['job', 'state', 'stage', 'waiting', 'running', 'retry', 'queue_wait', 'queue_run'] as $column)
                                    <th scope="col" class="p-2 text-start">{{ __($scope.$column) }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        @foreach ($queueReadings as $queue => $jobs)
                            <tbody class="platform-monitor-queue-group" wire:key="queue-group-{{ $queue }}">
                                <tr class="platform-monitor-queue-heading" id="queue-{{ $queue }}">
                                    <th scope="rowgroup" colspan="8">
                                        {{ $queue }} · {{ __($scope.'queue_labels.'.$queue) }}
                                        @php
                                            $abnormalCount = $queueCounts[$queue]->get('critical', 0) + $queueCounts[$queue]->get('warning', 0);
                                            $unavailableCount = $queueCounts[$queue]->get('unavailable', 0);
                                        @endphp
                                        <x-filament::badge :color="$abnormalCount ? 'warning' : 'gray'">
                                            {{ __($scope.'queue_abnormal_count', ['count' => $abnormalCount]) }}
                                        </x-filament::badge>
                                        <x-filament::badge :color="$unavailableCount ? 'info' : 'gray'">
                                            {{ __($scope.'queue_unavailable_count', ['count' => $unavailableCount]) }}
                                        </x-filament::badge>
                                    </th>
                                </tr>
                                @forelse ($jobs as $job => $reading)
                                    <tr id="queue-{{ $queue }}-{{ $job }}" wire:key="queue-{{ $queue }}-{{ $job }}">
                                        <th scope="row" class="p-2 text-start font-medium">
                                            <x-filament::link :href="$alertsUrl('queue:'.$queue.':'.$job)">
                                                {{ __($scope.'jobs.'.$job) }}
                                            </x-filament::link>
                                            <span class="platform-monitor-sub">{{ $job }}</span>
                                        </th>
                                        <td class="p-2">
                                            @if ($reading['unavailable'])
                                                <x-filament::badge color="info">{{ __($scope.'overview_unavailable') }}</x-filament::badge>
                                                <span class="platform-monitor-sub">{{ __($scope.'states.'.$reading['status']) }}</span>
                                            @else
                                                <x-filament::badge :color="$color($reading['status'])">{{ __($scope.'states.'.$reading['status']) }}</x-filament::badge>
                                            @endif
                                        </td>
                                        <td @class(['p-2', 'platform-monitor-emphasis' => in_array($reading['status'], ['critical', 'warning'], true)])>{{ ! empty($reading['details']['count']) && isset($reading['details']['stage']) ? __($scope.'stages.'.$reading['details']['stage']) : '—' }}</td>
                                        @foreach (['waiting', 'running', 'retry'] as $stage)
                                            <td class="p-2">{{ $reading['details'][$stage] ?? '—' }}{{ ! empty($reading['details']['sampled']) ? '+' : '' }}</td>
                                        @endforeach
                                        <td @class(['p-2', 'platform-monitor-emphasis' => in_array($reading['status'], ['critical', 'warning'], true)])>{{ $age($reading['details']['wait_seconds'] ?? null) }}</td>
                                        <td class="p-2">{{ $age($reading['details']['run_seconds'] ?? null) }}</td>
                                    </tr>
                                @empty
                                    <tr><td colspan="8">{{ __($scope.'queue_no_matches') }}</td></tr>
                                @endforelse
                            </tbody>
                        @endforeach
                    </table>
                </div>
            </x-filament::section>
        @endif

        @if (in_array($activeTab, ['alerts', 'business'], true))
            <x-filament::tabs :label="__($scope.'alerts')">
                <x-filament::tabs.item :active="$activeTab === 'alerts'" :badge="$activeAlertCount"
                    :badge-color="$activeAlertCount > 0 ? 'warning' : 'gray'" :badge-tooltip="__($scope.'active')"
                    wire:click="selectTab('alerts')">{{ __($scope.'system_alerts') }}</x-filament::tabs.item>
                <x-filament::tabs.item :active="$activeTab === 'business'" :badge="$businessTodoCount"
                    :badge-color="$businessTodoCount > 0 ? 'warning' : 'gray'"
                    wire:click="selectTab('business')">{{ __($scope.'business_tab') }}</x-filament::tabs.item>
            </x-filament::tabs>
        @endif

        @if ($activeTab === 'alerts')
            <x-filament::section>
                <div class="platform-monitor-controls" role="group" aria-label="{{ __($scope.'state') }}">
                    @foreach (['active' => 'active', 'open' => 'states.open', 'assigned' => 'states.assigned', 'resolved' => 'states.resolved', 'all' => 'all'] as $state => $label)
                        <x-filament::button size="sm" :color="$status === $state ? 'primary' : 'gray'"
                            aria-pressed="{{ $status === $state ? 'true' : 'false' }}" wire:click="$set('status', '{{ $state }}')">
                            {{ __($scope.$label) }}
                        </x-filament::button>
                    @endforeach
                    <div class="platform-monitor-alert-filters">
                        <label class="platform-monitor-check">
                            <x-filament::input.checkbox wire:model.live="unreadOnly" />{{ __($scope.'unread') }}
                        </label>
                        <div class="platform-monitor-check platform-monitor-severity-filter">
                            {{ $this->alertSeverityForm }}
                            <x-filament::icon icon="heroicon-m-funnel" class="platform-monitor-filter-indicator" aria-hidden="true" />
                        </div>
                        <span class="platform-monitor-sub" role="status">{{ __($scope.'result_count', ['count' => $alerts->total()]) }}</span>
                    </div>
                </div>
                @if ($monitorFilter !== '')
                    <div class="platform-monitor-controls">
                        <x-filament::badge color="info">{{ __($scope.'monitor_filter', ['name' => \App\Services\PlatformMonitoring\MonitorCatalog::label($monitorFilter)]) }}</x-filament::badge>
                        <x-filament::link tag="button" wire:click="$set('monitor', '')">{{ __($scope.'clear_monitor') }}</x-filament::link>
                    </div>
                @endif
                @php
                    $hasAlertFilters = $status !== 'active' || $query !== '' || $monitorFilter !== '' || filled($severity) || $unreadOnly;
                @endphp
                @if ($hasAlertFilters || $unreadIds->isNotEmpty())
                    <div class="platform-monitor-controls platform-monitor-links">
                        @if ($hasAlertFilters)
                            <x-filament::link tag="button" wire:click="resetAlertFilters">{{ __($scope.'reset_alert_filters') }}</x-filament::link>
                        @endif
                        @if ($unreadIds->isNotEmpty())
                            <x-filament::link tag="button" wire:click="markPageRead">{{ __($scope.'mark_page') }}</x-filament::link>
                        @endif
                    </div>
                @endif
                <div class="platform-monitor-table">
                    <table class="w-full text-sm">
                        <thead><tr>
                            @foreach (['notice', 'severity', 'state', 'count', 'last_seen', 'details'] as $column)
                                <th scope="col" class="p-2 text-start">{{ __($scope.$column) }}</th>
                            @endforeach
                        </tr></thead>
                        <tbody class="divide-y divide-gray-200 dark:divide-gray-800">
                            @forelse ($alerts as $alert)
                                <tr wire:key="alert-{{ $alert->id }}">
                                    <th class="p-2" scope="row">
                                        @if ($unreadIds->has($alert->id))<span class="platform-monitor-unread" role="img" aria-label="{{ __($scope.'unread_indicator') }}">●</span>@endif
                                        {{ \App\Services\PlatformMonitoring\MonitorCatalog::label($alert->key) }}
                                        <span class="platform-monitor-sub">{{ __($scope.(str_starts_with($alert->key, 'external:') ? 'external' : 'local')) }} · #{{ $alert->id }}</span>
                                    </th>
                                    <td class="p-2"><x-filament::badge :color="$color($alert->severity)">{{ __($scope.'states.'.$alert->severity) }}</x-filament::badge></td>
                                    <td class="p-2"><x-filament::badge :color="$color($alert->status)">{{ __($scope.'states.'.$alert->status) }}</x-filament::badge></td>
                                    <td class="p-2">{{ $alert->details['count'] ?? '—' }}</td>
                                    <td class="p-2">{{ $alert->last_seen_at }}</td>
                                    <td class="p-2"><x-filament::button size="sm" color="gray" wire:click="openAlert({{ $alert->id }})"
                                        :aria-label="__($scope.'diagnose').' #'.$alert->id">{{ __($scope.'diagnose') }}</x-filament::button></td>
                                </tr>
                            @empty
                                <tr><td colspan="6" class="p-4 text-gray-500">{{ __($scope.'empty') }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <div class="mt-4">{{ $alerts->links() }}</div>
            </x-filament::section>
        @elseif ($activeTab === 'business')
            <x-filament::section :heading="__($scope.'business_tab')" :description="__($scope.'existing_description')">
                <div class="platform-monitor-table">
                    <table>
                        <thead>
                            <tr>
                                <th scope="col">{{ __($scope.'business_tab') }}</th>
                                <th scope="col" class="platform-monitor-business-number">{{ __($scope.'business_count') }}</th>
                                <th scope="col" class="platform-monitor-business-action">{{ __($scope.'business_action') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($businessItems as $item)
                                <tr>
                                    <th scope="row">{{ $item['label'] }}</th>
                                    <td class="platform-monitor-business-number">
                                        <x-filament::badge :color="$item['count'] > 0 ? 'warning' : 'gray'">{{ $item['count'] }}</x-filament::badge>
                                    </td>
                                    <td class="platform-monitor-business-action">
                                        <x-filament::link :href="$item['url']" :aria-label="__($scope.'details').' · '.$item['label']">{{ __($scope.'details') }}</x-filament::link>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </x-filament::section>
        @elseif ($activeTab === 'delivery')
            <x-filament::section :heading="__($scope.'sscpay_delivery')" :description="__($scope.'delivery_help')">
                <div class="platform-monitor-controls">
                    <x-filament::badge :color="$deliveryConfigured ? 'success' : 'gray'">{{ __($scope.($deliveryConfigured ? 'delivery_ready' : 'delivery_pending')) }}</x-filament::badge>
                    <x-filament::link :href="\App\Filament\Resources\SystemConfigResource::getUrl('index', [
                        'search' => \App\Support\PlatformMonitoringSettings::TELEGRAM_GROUP_BINDING,
                        'filters' => ['group' => ['value' => 'group:platform_monitoring']],
                    ])">{{ __($scope.'settings.telegram_group_binding') }}</x-filament::link>
                    <label class="platform-monitor-check platform-monitor-mark" title="{{ __($scope.'delivery_failed_help') }}">
                        <x-filament::input.checkbox wire:model.live="deliveryFailedOnly" />{{ __($scope.'delivery_failed_only') }}
                    </label>
                    <span class="platform-monitor-sub" role="status">{{ __($scope.'result_count', ['count' => $deliveries->total()]) }}</span>
                </div>
                <div class="platform-monitor-table">
                    <table class="w-full text-sm">
                        <thead><tr>
                            @foreach (['monitor', 'alert_state', 'delivery_event', 'delivery_status', 'attempts', 'last_failure', 'delivery_time'] as $column)
                                <th scope="col" class="p-2 text-start">{{ __($scope.$column) }}</th>
                            @endforeach
                        </tr></thead>
                        <tbody class="divide-y divide-gray-200 dark:divide-gray-800">
                            @forelse ($deliveries as $delivery)
                                @php
                                    $failed = ! $delivery->sent_at && $delivery->attempts >= \App\Services\PlatformMonitoring\OpsDelivery::MAX_ATTEMPTS;
                                    $stopped = in_array($delivery->key, \App\Services\PlatformMonitoring\MonitorCatalog::RETIRED_BACKUP_KEYS, true);
                                @endphp
                                <tr wire:key="delivery-{{ $delivery->id }}">
                                    <td class="p-2">
                                        <x-filament::link :href="\App\Filament\Pages\PlatformMonitoring::getUrl(['tab' => 'alerts', 'state' => 'all', 'alert' => $delivery->alert_id])">
                                            {{ \App\Services\PlatformMonitoring\MonitorCatalog::label($delivery->key) }} #{{ $delivery->alert_id }}
                                        </x-filament::link>
                                    </td>
                                    <td class="p-2"><x-filament::badge :color="$color($delivery->alert_status)">{{ __($scope.'states.'.$delivery->alert_status) }}</x-filament::badge></td>
                                    <td class="p-2">{{ __($scope.'states.'.$delivery->event) }}</td>
                                    <td class="p-2">
                                        <x-filament::badge :color="$delivery->sent_at ? 'success' : ($failed ? 'danger' : 'gray')">
                                            {{ __($scope.($delivery->sent_at ? 'sent' : ($failed ? 'failed' : ($stopped ? 'delivery_stopped' : 'pending')))) }}
                                        </x-filament::badge>
                                    </td>
                                    <td class="p-2">
                                        {{ $delivery->attempts }}
                                        <span class="platform-monitor-sub">{{ __($scope.'delivery_retries', ['count' => max(0, $delivery->attempts - 1)]) }}</span>
                                    </td>
                                    <td class="p-2">{{ $delivery->failure_reason ? __($scope.'delivery_errors.'.$delivery->failure_reason) : '—' }}</td>
                                    <td class="p-2">
                                        @if ($delivery->sent_at)
                                            {{ __($scope.'sent') }} · {{ $delivery->sent_at }}
                                        @elseif ($deliveryConfigured && ! $failed && ! $stopped)
                                            {{ __($scope.($delivery->attempts ? 'next_retry' : 'available_at')) }} · {{ $delivery->available_at }}
                                        @else
                                            —
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="7" class="p-4 text-gray-500">{{ __($scope.($deliveryFailedOnly ? 'delivery_no_failures' : 'empty')) }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <div class="mt-4">{{ $deliveries->links() }}</div>
            </x-filament::section>
        @endif

        @include('filament.platform-monitoring.alert-detail')
    </div>
</x-filament-panels::page>
