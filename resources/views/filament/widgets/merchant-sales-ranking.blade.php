<x-filament-widgets::widget>
    <x-filament::section>
        <x-slot name="heading">{{ __('admin.dashboard.ranking.merchant_heading') }}</x-slot>
        <x-slot name="description">{{ $description }}</x-slot>

        @if ($canOpenReport)
            <x-slot name="afterHeader">
                <x-filament::link
                    tag="button"
                    x-data
                    x-on:click="$dispatch('dashboard-ranking-selected', { report: 'merchant' })"
                >{{ __('admin.dashboard.ranking.view_merchant_report') }}</x-filament::link>
            </x-slot>
        @endif

        @if ($rows === [])
            <p>{{ __('admin.order_stats.empty') }}</p>
        @else
            <ol>
                @foreach ($rows as $row)
                    @php
                        $amount = $row['amount_usd'];
                        $leaderAmount = $rows[0]['amount_usd'];
                        $barWidth = $leaderAmount > 0 ? round(100 * max(0, $amount) / $leaderAmount, 2) : 0;
                        $share = $total > 0 ? 100 * $amount / $total : 0;
                    @endphp

                    <li style="border-top: 1px solid color-mix(in srgb, currentColor 12%, transparent);">
                        <div style="position: relative; display: grid; min-height: 2.75rem; grid-template-columns: minmax(0, 1.3fr) minmax(0, 1fr) max-content 3.4rem; align-items: center; gap: .5rem; padding: .5rem 0; font-size: .875rem;">
                            @if ($canOpenReport)
                                <button
                                    type="button"
                                    style="text-align: start; font-weight: 500; overflow-wrap: anywhere; cursor: pointer;"
                                    x-data
                                    x-on:click="$dispatch('dashboard-ranking-selected', { report: 'merchant', id: {{ $row['merchant_id'] }} })"
                                >
                                    {{ $row['merchant_name'] }}
                                    <span aria-hidden="true" style="position: absolute; inset: 0;"></span>
                                </button>
                            @else
                                <span style="font-weight: 500; overflow-wrap: anywhere;">{{ $row['merchant_name'] }}</span>
                            @endif
                            <span aria-hidden="true" style="height: .375rem; overflow: hidden; border-radius: 999px; background: rgba(139, 120, 223, .16);">
                                <span style="display: block; height: 100%; border-radius: inherit; width: {{ $barWidth }}%; background: #8b78df;"></span>
                            </span>
                            <strong style="text-align: end; white-space: nowrap; font-variant-numeric: tabular-nums;">${{ number_format($amount, 2) }}</strong>
                            <span style="text-align: end; white-space: nowrap; font-variant-numeric: tabular-nums; opacity: .72;">{{ number_format($share, 1) }}%</span>
                        </div>
                    </li>
                @endforeach
            </ol>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
