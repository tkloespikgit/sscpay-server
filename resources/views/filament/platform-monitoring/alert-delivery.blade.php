<section id="platform-monitor-alert-delivery" tabindex="-1" class="platform-monitor-incident-deliveries" aria-labelledby="platform-monitor-alert-delivery-title">
    <h3 id="platform-monitor-alert-delivery-title">{{ __($scope.'alert_delivery') }}</h3>

    @if ($externalAlert)
        @php
            $provider = \App\Services\PlatformMonitoring\ExternalMonitorProvider::tryFrom((string) ($selected->details['provider'] ?? ''));
            $providerOptions = \App\Services\PlatformMonitoring\ExternalMonitorProvider::options();
        @endphp
        <p>{{ __($scope.'external_delivery_source', ['provider' => $providerOptions[$provider?->value] ?? __($scope.'unknown_provider')]) }}</p>
        <p class="platform-monitor-sub">{{ __($scope.'external_alert_delivery') }}</p>
        <div class="platform-monitor-links">
            @foreach ($provider ? [$provider] : \App\Services\PlatformMonitoring\ExternalMonitorProvider::cases() as $entry)
                <x-filament::link :href="$entry->dashboardUrl()" target="_blank" rel="noopener noreferrer">
                    {{ __($scope.'open_external_monitor', ['provider' => $providerOptions[$entry->value]]) }}
                </x-filament::link>
            @endforeach
        </div>
    @endif

    @if (! $externalAlert || $selectedDeliveries->isNotEmpty())
        <p class="platform-monitor-sub">{{ __($scope.'sscpay_delivery') }}</p>
        @php
            $stopped = in_array($selected->key, \App\Services\PlatformMonitoring\MonitorCatalog::RETIRED_BACKUP_KEYS, true);
            $failureLabels = __($scope.'delivery_errors');
        @endphp
        @forelse ($selectedDeliveries as $delivery)
            @php
                $deliveryStatus = match (true) {
                    $delivery->sent_at !== null => 'sent',
                    $delivery->attempts >= \App\Services\PlatformMonitoring\OpsDelivery::MAX_ATTEMPTS => 'failed',
                    $stopped => 'delivery_stopped',
                    $delivery->attempts > 0 => 'delivery_waiting_retry',
                    default => 'pending',
                };
                $deliveryColor = match ($deliveryStatus) {
                    'sent' => 'success',
                    'failed' => 'danger',
                    'delivery_waiting_retry' => 'warning',
                    default => 'gray',
                };
            @endphp
            <article class="platform-monitor-delivery-entry" wire:key="alert-delivery-{{ $delivery->id }}">
                <div class="platform-monitor-links">
                    <strong>{{ __($scope.'states.'.$delivery->event) }}</strong>
                    <x-filament::badge :color="$deliveryColor">{{ __($scope.$deliveryStatus) }}</x-filament::badge>
                </div>
                <dl>
                    <div>
                        <dt>{{ __($scope.'delivery_retry_count') }}</dt>
                        <dd>{{ __($scope.'delivery_retries', ['count' => max(0, $delivery->attempts - 1)]) }}</dd>
                    </div>
                    <div>
                        <dt>{{ __($scope.'last_failure') }}</dt>
                        <dd>{{ $delivery->failure_reason === null ? '—' : ($failureLabels[$delivery->failure_reason] ?? $failureLabels['internal']) }}</dd>
                    </div>
                    @if ($deliveryStatus === 'sent' || $deliveryStatus === 'delivery_waiting_retry')
                        <div>
                            <dt>{{ __($scope.($deliveryStatus === 'sent' ? 'delivery_time' : 'next_retry')) }}</dt>
                            <dd><time>{{ $delivery->sent_at ?? $delivery->available_at }}</time></dd>
                        </div>
                    @endif
                </dl>
            </article>
        @empty
            <p class="platform-monitor-sub">{{ __($scope.'alert_delivery_empty') }}</p>
        @endforelse
    @endif
</section>
