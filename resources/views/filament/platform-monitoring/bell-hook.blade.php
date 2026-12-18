@if (\App\Filament\Pages\PlatformMonitoring::canAccess() && \App\Support\PlatformMonitoringSettings::enabled())
    @once
        <style>
            .platform-monitor-bell-row-title {
                position: relative;
                display: block;
                padding-inline-start: 1rem;
                overflow: hidden;
                text-overflow: ellipsis;
                white-space: nowrap;
            }
            .platform-monitor-bell-row-title[data-unread="true"]::before,
            .platform-monitor-bell-row-title > .fi-icon {
                position: absolute;
                inset-inline-start: 0;
                inset-block-start: 50%;
                transform: translateY(-50%);
            }
            .platform-monitor-bell-row-title[data-unread="true"]::before {
                content: "";
                width: .4375rem;
                height: .4375rem;
                border-radius: 50%;
                background-color: var(--primary-600);
            }
            .dark .platform-monitor-bell-row-title[data-unread="true"]::before {
                background-color: var(--primary-400);
            }
            .platform-monitor-bell-row-title > .fi-icon {
                width: .75rem;
                height: .75rem;
                color: var(--gray-500);
            }
            .platform-monitor-bell-trigger[data-pending="true"] > .fi-icon {
                transform-box: fill-box;
                transform-origin: 50% 20%;
                animation: platform-monitor-bell-swing 2.8s ease-in-out infinite;
            }
            @keyframes platform-monitor-bell-swing {
                0%, 35%, 100% { transform: none; }
                6% { transform: rotate(24deg) scale(1.12); }
                12% { transform: rotate(-24deg) scale(1.12); }
                18% { transform: rotate(18deg) scale(1.08); }
                24% { transform: rotate(-16deg) scale(1.05); }
                30% { transform: rotate(8deg); }
            }
            @media (prefers-reduced-motion: reduce) {
                .platform-monitor-bell-trigger[data-pending="true"] > .fi-icon { animation: none; }
            }
        </style>
    @endonce
    @livewire(\App\Livewire\PlatformMonitorBell::class)
@endif
