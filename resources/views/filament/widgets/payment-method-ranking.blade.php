<x-filament-widgets::widget>
    <x-filament::section>
        <x-slot name="heading">{{ __('admin.dashboard.ranking.heading') }}</x-slot>

        <x-slot name="afterHeader">
            <x-filament::tabs :label="__('admin.dashboard.ranking.heading')">
                @foreach ($metrics as $option)
                    <x-filament::tabs.item :active="$metric === $option" wire:click="selectMetric('{{ $option }}')" wire:loading.attr="disabled">
                        {{ __('admin.dashboard.ranking.'.$option) }}
                    </x-filament::tabs.item>
                @endforeach
            </x-filament::tabs>
        </x-slot>

        @if ($rows === [])
            <p>{{ __('admin.order_stats.empty') }}</p>
        @else
            <div style="overflow-x: auto;">
                <table style="width: 100%; border-collapse: collapse; font-size: .875rem;">
                    <thead>
                        <tr style="text-align: start; border-bottom: 1px solid var(--gray-200);">
                            <th scope="col" style="text-align: start; padding: .5rem;">{{ __('admin.order_stats.filters.payment_method') }}</th>
                            <th scope="col" style="text-align: end; padding: .5rem;">{{ __('admin.dashboard.ranking.'.$metric) }}</th>
                            <th scope="col" style="text-align: end; padding: .5rem;">{{ __('admin.dashboard.ranking.share') }}</th>
                            @if ($metric === 'failed')
                                <th scope="col" style="text-align: end; padding: .5rem;" title="{{ __('admin.dashboard.ranking.failure_rate_hint') }}">{{ __('admin.dashboard.ranking.failure_rate') }}</th>
                                <th scope="col" style="text-align: end; padding: .5rem;">{{ __('admin.dashboard.success_rate.terminal_orders') }}</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr style="border-bottom: 1px solid var(--gray-200);">
                                <th scope="row" style="min-width: 6rem; padding: .5rem; text-align: start; font-weight: 500;">
                                    @if ($row['id'] > 0 && $canOpenReport)
                                        <button
                                            type="button"
                                            x-data
                                            x-on:click="$dispatch('dashboard-ranking-selected', { report: 'payment_method', id: {{ $row['id'] }} })"
                                            style="text-align: start; color: var(--primary-600); cursor: pointer;"
                                        >{{ $row['name'] }}</button>
                                    @else
                                        {{ $row['name'] }}
                                    @endif
                                    @if (filled($row['code']))
                                        <small style="display: block; color: var(--gray-500); overflow-wrap: anywhere;">{{ $row['code'] }}</small>
                                    @endif
                                    <div aria-hidden="true" style="margin-top: .35rem; height: .25rem; border-radius: .25rem; background: var(--gray-200);">
                                        <div style="height: 100%; border-radius: inherit; width: {{ round(100 * $row['value'] / $rows[0]['value'], 2) }}%; background: {{ $metric === 'failed' ? 'var(--danger-400)' : 'var(--success-500)' }};"></div>
                                    </div>
                                </th>
                                <td style="text-align: end; padding: .5rem;">{{ $metric === 'amount' ? '$'.number_format($row['value'], 2) : number_format($row['value']) }}</td>
                                <td style="text-align: end; padding: .5rem;">{{ number_format($row['share'], 1) }}%</td>
                                @if ($metric === 'failed')
                                    <td style="text-align: end; padding: .5rem;">{{ $row['failure_rate'] === null ? '—' : number_format($row['failure_rate'], 1).'%' }}</td>
                                    <td style="text-align: end; padding: .5rem;">{{ number_format($row['terminal']) }}</td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
