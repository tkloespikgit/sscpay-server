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
                [$alertType, $alertQueue] = array_pad(explode(':', $externalAlert ? substr($selected->key, 9) : $selected->key, 3), 2, null);
                $queueUrl = \App\Filament\Pages\PlatformMonitoring::queueUrlForMonitor($selected->key);
                $latestEvidence = collect($diagnosis['evidence'])->sortByDesc('time')->first();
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
            <dl class="platform-monitor-summary">
                <div>
                    <dt>{{ __($scope.'assignee') }}</dt>
                    <dd>{{ $selected->assignee?->name ?? __($scope.'unassigned') }}</dd>
                </div>
                <div>
                    <dt>{{ __($scope.'affected') }}</dt>
                    <dd>
                        @if (($orderImpact['state'] ?? null) === 'available')
                            {{ __($scope.'impact.distinct_orders', ['count' => $orderImpact['orders'].(! empty($orderImpact['sampled']) ? '+' : '')]) }}
                        @elseif (isset($selected->details['currency_codes']))
                            {{ __($scope.'summary_currencies', ['count' => count($selected->details['currency_codes'])]) }}
                        @elseif (isset($selected->details['count']))
                            {{ __($scope.'summary_count', ['count' => $selected->details['count']]) }}
                        @else
                            —
                        @endif
                    </dd>
                    @if (($orderImpact['state'] ?? null) === 'available')
                        <span class="platform-monitor-sub">{{ __($scope.'impact.current_as_of', ['time' => $orderImpact['as_of']]) }}</span>
                    @elseif (isset($selected->details['count']) || isset($selected->details['currency_codes']))
                        <span class="platform-monitor-sub">{{ __($scope.'historical_snapshot') }}</span>
                    @endif
                </div>
                <div>
                    <dt>{{ __($scope.'latest_evidence') }}</dt>
                    <dd><time>{{ $latestEvidence['time'] ?? $selected->last_seen_at }}</time></dd>
                    @if ($latestEvidence !== null)
                        <span class="platform-monitor-sub">{{ \App\Services\PlatformMonitoring\MonitorCatalog::label($latestEvidence['key']) }} · {{ __($scope.'states.'.$latestEvidence['status']) }}</span>
                    @else
                        <span class="platform-monitor-sub">{{ __($scope.'historical_snapshot') }}</span>
                    @endif
                </div>
            </dl>
            <nav class="platform-monitor-links" aria-label="{{ __($scope.'alert_shortcuts') }}">
                @if ($orderImpact !== null || $paymentDiscrepancies !== null)
                    <x-filament::link href="#platform-monitor-affected-orders">{{ __($scope.'impact.title') }}</x-filament::link>
                @endif
                @if ($queueUrl !== null)
                    <x-filament::link :href="$queueUrl">{{ __($scope.'view_queue_task') }}</x-filament::link>
                @endif
                <x-filament::link :href="\App\Filament\Pages\LogViewer::getUrl(['alert' => $selected->id])">{{ __($scope.'logs') }}</x-filament::link>
                <x-filament::link href="#platform-monitor-alert-delivery">{{ __($scope.'alert_delivery') }}</x-filament::link>
            </nav>

            @include('filament.platform-monitoring.alert-diagnosis')
            @include('filament.platform-monitoring.alert-delivery')
            @if ($orderImpact !== null)
                @include('filament.platform-monitoring.alert-order-impact')
            @endif
            @if ($paymentDiscrepancies !== null)
                @include('filament.platform-monitoring.alert-payment-discrepancies')
            @endif
            @include('filament.platform-monitoring.alert-ai-diagnosis')

            @if ($rule)
                <p class="platform-monitor-source-note"><strong>{{ __($scope.'rule') }}</strong> · {{ $rule }}</p>
            @endif
            <dl class="platform-monitor-detail-meta">
                <div><dt>{{ __($scope.'stage') }}</dt><dd>{{ isset($selected->details['stage']) ? __($scope.'stages.'.$selected->details['stage']) : '—' }}</dd></div>
                <div><dt>{{ __($scope.'count') }}</dt><dd>{{ $selected->details['count'] ?? '—' }}</dd></div>
                <div><dt>{{ __($scope.'wait') }}</dt><dd>{{ $age($selected->details['seconds'] ?? null) }}</dd></div>
                <div><dt>{{ __($scope.'times') }}</dt><dd>{{ $selected->occurrences }}</dd></div>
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
        </div>
        @if ($selected->status === 'open' && ! in_array($selected->key, \App\Services\PlatformMonitoring\MonitorCatalog::RETIRED_BACKUP_KEYS, true))
            <footer class="platform-monitor-drawer-actions platform-monitor-links">
                <x-filament::button wire:click="claimAlert({{ $selected->id }})">{{ __($scope.'claim') }}</x-filament::button>
            </footer>
        @endif
    </dialog>
@endif
