<x-filament::tabs :label="__('platform_monitoring.alert_handling')">
    @foreach (['alerts' => 'system_alerts', 'business' => 'business_tab', 'delivery' => 'delivery'] as $key => $label)
        @php
            $badge = match ($key) {
                'alerts' => $activeAlertCount ?? null,
                'business' => $businessTodoCount ?? null,
                default => null,
            };
        @endphp
        <x-filament::tabs.item :active="$monitoringTab === $key" :badge="$badge" :badge-color="$badge ? 'warning' : 'gray'"
            wire:click="selectTab('{{ $key }}')">
            {{ __('platform_monitoring.'.$label) }}
        </x-filament::tabs.item>
    @endforeach

</x-filament::tabs>
