@if ($selected)
    <dialog class="platform-monitor-drawer" wire:key="details-{{ $selected->id }}" wire:ignore.self
        x-data x-init="$nextTick(() => { if (!$el.open) $el.showModal() })"
        x-on:click.self="$el.close()" x-on:close="$wire.closeAlert()"
        aria-labelledby="platform-monitor-detail-title">
        <div class="platform-monitor-drawer-head">
            <div>
                <div class="platform-monitor-links">
                    <x-filament::badge :color="$color($selected->severity)">{{ __($scope.'states.'.$selected->severity) }}</x-filament::badge>
                    <x-filament::badge :color="$color($selected->status)">{{ __($scope.'states.'.$selected->status) }}</x-filament::badge>
                </div>
                <h2 id="platform-monitor-detail-title">{{ \App\Services\PlatformMonitoring\MonitorCatalog::label($selected->key) }}</h2>
                <span class="platform-monitor-sub">#{{ $selected->id }} · {{ __($scope.(str_starts_with($selected->key, 'external:') ? 'external' : 'local')) }}</span>
            </div>
            <x-filament::icon-button icon="heroicon-m-x-mark" color="gray" :label="__($scope.'close')" x-on:click="$el.closest('dialog').close()" autofocus />
        </div>
        <div class="platform-monitor-drawer-body">
            @php
                $externalAlert = str_starts_with($selected->key, 'external:');
                [$alertType, $alertQueue, $alertTask] = array_pad(explode(':', $externalAlert ? substr($selected->key, 9) : $selected->key, 3), 3, null);
                $queueTarget = in_array($alertType, ['queue', 'worker'], true) ? $alertQueue.($alertTask ? '-'.$alertTask : '') : null;
                $exchangeAlert = in_array($selected->key, [\App\Services\PlatformMonitoring\ExchangeRateReadings::FETCH, \App\Services\PlatformMonitoring\ExchangeRateReadings::FRESHNESS], true);
                $rule = match (true) {
                    $externalAlert => __($scope.'rules.external'),
                    $alertType === 'queue' => __($scope.'rules.queue', [
                        'warning' => $age(\App\Services\PlatformMonitoring\QueueReadings::WARNING_WAIT_SECONDS),
                        'critical' => $age(\App\Services\PlatformMonitoring\QueueReadings::CRITICAL_WAIT_SECONDS),
                        'runtime' => $age((int) config('platform-monitoring.worker_timeouts.'.$alertQueue)),
                    ]),
                    $alertType === 'worker' => __($scope.'rules.worker', ['timeout' => $age(\App\Services\PlatformMonitoring\QueueReadings::probeTimeout($alertQueue))]),
                    in_array($selected->key, \App\Services\PlatformMonitoring\MonitorCatalog::BUSINESS, true) => __($scope.'rules.backlog', [
                        'warning' => $age(\App\Services\PlatformMonitoring\BusinessReadings::WARNING_WAIT_SECONDS),
                        'critical' => $age(\App\Services\PlatformMonitoring\BusinessReadings::CRITICAL_WAIT_SECONDS),
                    ]),
                    $selected->key === \App\Services\PlatformMonitoring\ExchangeRateReadings::FRESHNESS => __($scope.'rules.freshness', [
                        'warning' => $age(\App\Services\PlatformMonitoring\ExchangeRateReadings::WARNING_SECONDS),
                        'critical' => $age(\App\Services\PlatformMonitoring\ExchangeRateReadings::CRITICAL_SECONDS),
                    ]),
                    $selected->key === \App\Services\PlatformMonitoring\ExchangeRateReadings::FETCH => __($scope.'rules.fetch'),
                    default => null,
                };
                $timeline = collect($selected->history)->map(fn ($entry) => [
                    'time' => \Illuminate\Support\Carbon::parse($entry['at'])->setTimezone(config('app.timezone')),
                    'label' => __($scope.'states.'.$entry['event']),
                ])->concat($selectedDeliveries->whereNotNull('sent_at')->map(fn ($delivery) => [
                    'time' => \Illuminate\Support\Carbon::parse($delivery->sent_at, config('app.timezone')),
                    'label' => __($scope.'delivery_timeline', ['event' => __($scope.'states.'.$delivery->event)]),
                ]))->sortByDesc('time');
            @endphp
            @include('filament.platform-monitoring.alert-diagnosis')
            @if ($orderImpact !== null)
                @include('filament.platform-monitoring.alert-order-impact')
            @endif
            @if ($paymentDiscrepancies !== null)
                @include('filament.platform-monitoring.alert-payment-discrepancies')
            @endif
            @include('filament.platform-monitoring.alert-ai-diagnosis')

            <p class="platform-monitor-sub">{{ __($scope.'diagnosis.alert_snapshot', ['time' => $selected->last_seen_at]) }}</p>
            @if (isset($selected->details['count']) || isset($selected->details['currency_codes']) || isset($selected->details['seconds']) || isset($selected->details['stage']))
                <div class="platform-monitor-summary">
                    @if (isset($selected->details['currency_codes']))
                        <strong>{{ __($scope.'summary_currencies', ['count' => count($selected->details['currency_codes'])]) }}</strong>
                    @elseif (isset($selected->details['count']))
                        <strong>{{ __($scope.'summary_count', ['count' => $selected->details['count']]) }}</strong>
                    @endif
                    @if (isset($selected->details['seconds']))
                        <span>{{ __($scope.'wait') }} · {{ $age($selected->details['seconds']) }}</span>
                    @endif
                    @if (isset($selected->details['stage']))
                        <span>{{ __($scope.'stages.'.$selected->details['stage']) }}</span>
                    @endif
                </div>
            @endif
            @if ($rule)
                <p class="platform-monitor-source-note"><strong>{{ __($scope.'rule') }}</strong> · {{ $rule }}</p>
            @endif
            <dl class="platform-monitor-detail-meta">
                <div><dt>{{ __($scope.'state') }}</dt><dd>{{ __($scope.'states.'.$selected->status) }}</dd></div>
                <div><dt>{{ __($scope.'stage') }}</dt><dd>{{ isset($selected->details['stage']) ? __($scope.'stages.'.$selected->details['stage']) : '—' }}</dd></div>
                <div><dt>{{ __($scope.'count') }}</dt><dd>{{ $selected->details['count'] ?? '—' }}</dd></div>
                <div><dt>{{ __($scope.'wait') }}</dt><dd>{{ $age($selected->details['seconds'] ?? null) }}</dd></div>
                <div><dt>{{ __($scope.'times') }}</dt><dd>{{ $selected->occurrences }}</dd></div>
                <div><dt>{{ __($scope.'assignee') }}</dt><dd>{{ $selected->assignee?->name ?? __($scope.'unassigned') }}</dd></div>
                @if (array_key_exists('last_success_at', $selected->details))
                    <div><dt>{{ __($scope.'backup_last_success') }}</dt><dd>{{ $selected->details['last_success_at'] ?? '—' }}</dd></div>
                @endif
                @if (array_key_exists('currency_codes', $selected->details))
                    <div><dt>{{ __($scope.'exchange_affected') }}</dt><dd>{{ implode(', ', $selected->details['currency_codes']) ?: __($scope.'exchange_none') }}</dd></div>
                    <div><dt>{{ __($scope.'exchange_last_update') }}</dt><dd>{{ $selected->details['last_exchange_update'] ?? '—' }}</dd></div>
                @endif
                @foreach (($selected->details['currencies'] ?? []) as $currency => $reading)
                    <div><dt>{{ $currency }} · {{ __($scope.'exchange_last_update') }}</dt><dd>{{ $reading['last_updated'] ?? '—' }} · {{ $age($reading['seconds']) }}</dd></div>
                @endforeach
                @foreach (($selected->details['networks'] ?? []) as $network => $reading)
                    <div><dt>{{ $network }}</dt><dd>{{ $reading['count'] }} · {{ $age($reading['seconds']) }}</dd></div>
                @endforeach
            </dl>
            <h3>{{ __($scope.'history') }}</h3>
            <ol class="platform-monitor-timeline">
                @foreach ($timeline as $entry)
                    <li><time datetime="{{ $entry['time']->toIso8601String() }}">{{ $entry['time']->toDateTimeString() }}</time>{{ $entry['label'] }}</li>
                @endforeach
            </ol>
            @if ($externalAlert)
                <p class="platform-monitor-source-note">{{ __($scope.'external_alert_delivery') }}</p>
            @endif
            @if ($selectedDeliveries->isNotEmpty())
                <div class="platform-monitor-incident-deliveries">
                    <h3>{{ __($scope.'sscpay_delivery') }}</h3>
                    @php $stopped = in_array($selected->key, \App\Services\PlatformMonitoring\MonitorCatalog::RETIRED_BACKUP_KEYS, true); @endphp
                    @foreach ($selectedDeliveries as $delivery)
                        @php $failed = ! $delivery->sent_at && $delivery->attempts >= \App\Services\PlatformMonitoring\OpsDelivery::MAX_ATTEMPTS; @endphp
                        <div class="platform-monitor-links">
                            <span>{{ __($scope.'states.'.$delivery->event) }}</span>
                            <x-filament::badge :color="$delivery->sent_at ? 'success' : ($failed ? 'danger' : 'gray')">
                                {{ __($scope.($delivery->sent_at ? 'sent' : ($failed ? 'failed' : ($stopped ? 'delivery_stopped' : 'pending')))) }}
                            </x-filament::badge>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>
        @if ($selected->status === 'open' && ! in_array($selected->key, \App\Services\PlatformMonitoring\MonitorCatalog::RETIRED_BACKUP_KEYS, true))
            <footer class="platform-monitor-drawer-actions platform-monitor-links">
                <x-filament::button wire:click="claimAlert({{ $selected->id }})">{{ __($scope.'claim') }}</x-filament::button>
            </footer>
        @endif
    </dialog>
@endif
