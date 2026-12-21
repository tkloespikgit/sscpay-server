<x-filament::tabs :label="__('platform_monitoring.title')">
    @foreach (['overview', 'alerts', 'queues'] as $key)
        @php
            $active = $monitoringTab === $key || ($key === 'alerts' && in_array($monitoringTab, ['business', 'delivery'], true));
        @endphp
        <x-filament::tabs.item
            tag="a"
            :active="$active"
            :href="\App\Filament\Pages\PlatformMonitoring::getUrl($key === 'overview' ? [] : ['tab' => $key])"
            :aria-current="$active ? 'page' : null"
        >
            {{ __('platform_monitoring.'.($key === 'alerts' ? 'alert_handling' : $key)) }}
        </x-filament::tabs.item>
    @endforeach
    <x-filament::tabs.item tag="a" :active="$monitoringTab === 'telegram'" :aria-current="$monitoringTab === 'telegram' ? 'page' : null"
        :href="\App\Filament\Pages\TelegramNotificationRoutes::getUrl()">
        {{ __('platform_monitoring.telegram') }}
    </x-filament::tabs.item>
</x-filament::tabs>
