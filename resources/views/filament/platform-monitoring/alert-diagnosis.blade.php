<section class="platform-monitor-diagnosis" aria-labelledby="platform-monitor-diagnosis-title">
    <h3 id="platform-monitor-diagnosis-title">{{ __($scope.'diagnosis.title') }}</h3>
    <p class="platform-monitor-diagnosis-cause">{{ __($scope.'diagnosis.'.$diagnosis['reason'].'.reason', ['queue' => $diagnosis['queue']]) }}</p>

    @if ($diagnosis['evidence'] !== [])
        <ul class="platform-monitor-diagnosis-evidence" aria-label="{{ __($scope.'diagnosis.evidence') }}">
            @foreach ($diagnosis['evidence'] as $observation)
                <li>
                    <span>{{ \App\Services\PlatformMonitoring\MonitorCatalog::label($observation['key']) }}
                        · {{ __($scope.(str_starts_with($observation['key'], 'external:') ? 'external' : 'local')) }}</span>
                    <x-filament::badge :color="$color($observation['status'])">
                        {{ __($scope.'states.'.$observation['status']) }}
                    </x-filament::badge>
                    <time class="platform-monitor-sub">{{ $observation['time'] }}</time>
                </li>
            @endforeach
        </ul>
    @endif

    <p class="platform-monitor-diagnosis-next">
        <strong>{{ __($scope.'diagnosis.next') }}</strong>
        {{ __($scope.'diagnosis.'.$diagnosis['reason'].'.check', ['queue' => $diagnosis['queue']]) }}
    </p>
    <div class="platform-monitor-links">
        @if ($queueTarget)
            <x-filament::link :href="\App\Filament\Pages\PlatformMonitoring::getUrl(['tab' => 'queues', 'queue' => $alertQueue]).'#queue-'.$queueTarget">
                {{ __($scope.($alertTask ? 'view_queue_task' : 'queues')) }}
            </x-filament::link>
        @elseif ($exchangeAlert)
            <x-filament::link :href="\App\Filament\Pages\ExchangeRateTrends::getUrl()">{{ __($scope.'exchange_trends') }}</x-filament::link>
        @elseif ($selected->key === 'settlement')
            <x-filament::link :href="\App\Filament\Resources\OrderSettlementResource::getUrl()">
                {{ __('settlement.model_label_plural') }}
            </x-filament::link>
        @elseif ($selected->key === 'fund-freeze')
            <x-filament::link :href="\App\Filament\Resources\MerchantFundFreezeResource::getUrl()">
                {{ __('settlement.reserve.model_label_plural') }}
            </x-filament::link>
        @endif
        <x-filament::link :href="\App\Filament\Pages\LogViewer::getUrl(['alert' => $selected->id])">{{ __($scope.'logs') }}</x-filament::link>
    </div>
</section>
