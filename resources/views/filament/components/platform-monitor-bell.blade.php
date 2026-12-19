<div @if ($visible) wire:poll.30s="refreshAlerts" @endif>
    @if ($visible)
        <x-filament::dropdown placement="bottom-end" width="sm">
            <x-slot name="trigger">
                <x-filament::icon-button
                    :icon="$pending ? 'heroicon-o-bell-alert' : 'heroicon-o-bell'"
                    :label="$pending ? __('platform_monitoring.bell.pending') : __('platform_monitoring.alerts')"
                    :color="$pending ? 'warning' : 'gray'"
                    :badge="$count > 0 ? $count : null"
                    badge-color="warning"
                    class="platform-monitor-bell-trigger"
                    :data-pending="$pending ? 'true' : 'false'"
                />
            </x-slot>
            <x-filament::dropdown.list>
                <x-filament::dropdown.list.item
                    tag="a"
                    :href="$url"
                    icon="heroicon-o-bell"
                    :badge="$unreadAlertCount"
                    :badge-tooltip="__('platform_monitoring.unread_indicator')"
                >
                    {{ __('platform_monitoring.alerts') }}
                </x-filament::dropdown.list.item>
                @foreach ($recent as $alert)
                    <x-filament::dropdown.list.item
                        tag="a"
                        :href="$url.'&alert='.$alert->id"
                        :badge="__('platform_monitoring.states.'.$alert->status)"
                        :badge-color="$alert->resolved_at ? 'success' : 'warning'"
                    >
                        <span class="platform-monitor-bell-row-title" @if ($unreadPreviewIds->has($alert->id)) data-unread="true" @endif>
                            @if ($unreadPreviewIds->has($alert->id))
                                <span class="fi-sr-only">{{ __('platform_monitoring.unread_indicator') }}</span>
                            @endif
                            {{ \App\Services\PlatformMonitoring\MonitorCatalog::label($alert->key) }}
                        </span>
                    </x-filament::dropdown.list.item>
                @endforeach
            </x-filament::dropdown.list>
            <x-filament::dropdown.list>
                <x-filament::dropdown.list.item tag="a" :href="$businessUrl" icon="heroicon-o-clipboard-document-list">
                    {{ __('platform_monitoring.business_tab') }}
                </x-filament::dropdown.list.item>
                @foreach ($businessItems as $item)
                    <x-filament::dropdown.list.item tag="a" :href="$item['url']" :badge="$item['count']" :badge-color="$item['color']">
                        <span class="platform-monitor-bell-row-title">{{ $item['label'] }}</span>
                    </x-filament::dropdown.list.item>
                @endforeach
                @foreach ($recentDisputes as $event)
                    <x-filament::dropdown.list.item
                        tag="a"
                        :href="\App\Filament\Resources\OrderDisputeEventResource::getUrl('view', ['record' => $event], panel: 'admin')"
                    >
                        <span class="platform-monitor-bell-row-title">
                            <x-filament::icon icon="heroicon-o-chat-bubble-left" aria-hidden="true" />
                            {{ $event->event_no }}
                        </span>
                    </x-filament::dropdown.list.item>
                @endforeach
            </x-filament::dropdown.list>
        </x-filament::dropdown>
    @endif
</div>
