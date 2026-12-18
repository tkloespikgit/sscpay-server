<x-filament::tabs :label="__('platform_monitoring.title')">
    @foreach (['overview', 'queues', 'alerts', 'delivery'] as $key)
        @if ($monitoringTab === 'telegram')
            <x-filament::tabs.item tag="a" :href="\App\Filament\Pages\PlatformMonitoring::getUrl($key === 'overview' ? [] : ['tab' => $key])">
                {{ __('platform_monitoring.'.$key) }}
            </x-filament::tabs.item>
        @else
            <x-filament::tabs.item :active="$monitoringTab === $key || ($key === 'alerts' && $monitoringTab === 'business')" wire:click="selectTab('{{ $key }}')">
                {{ __('platform_monitoring.'.$key) }}
            </x-filament::tabs.item>
        @endif
    @endforeach

    <x-filament::tabs.item
        tag="a"
        :active="$monitoringTab === 'telegram'"
        :href="\App\Filament\Pages\TelegramNotificationRoutes::getUrl()"
        :aria-current="$monitoringTab === 'telegram' ? 'page' : null"
    >
        {{ __('platform_monitoring.telegram') }}
    </x-filament::tabs.item>
</x-filament::tabs>
