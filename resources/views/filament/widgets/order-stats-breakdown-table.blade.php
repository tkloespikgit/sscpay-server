{{--
    订单统计看板的分组明细表。

    样式走 Filament 自带的 fi-* 类 + inline style，不写新的 Tailwind 类名——
    本项目没有自定义 Filament 主题（不跑 Tailwind 构建），新类名不会被编译进样式表。
--}}
<x-filament-widgets::widget>
    <x-filament::section>
        <x-slot name="heading">
            {{ $heading }}
        </x-slot>

        <x-slot name="description">
            {{ $timezoneNotice }}
        </x-slot>

        @if ($rows->isEmpty())
            <p style="color: rgb(113 113 122); font-size: 0.875rem;">
                {{ __('admin.order_stats.empty') }}
            </p>
        @else
            <div style="overflow-x: auto;">
                <table style="width: 100%; border-collapse: collapse; font-size: 0.875rem;">
                    <thead>
                        <tr style="text-align: left; border-bottom: 1px solid rgba(0, 0, 0, 0.1);">
                            <th style="padding: 0.5rem 0.75rem; font-weight: 600;">{{ $dimensionLabel }}</th>
                            @if ($channelOwners !== null)
                                <th scope="col" style="padding: .5rem .75rem; text-align: start;">{{ __('admin.payment_method.fields.merchant_or_owner') }}</th>
                            @endif
                            @foreach (['paid', 'failed', 'refunded', 'chargeback'] as $metric)
                                <th style="padding: 0.5rem 0.75rem; font-weight: 600; text-align: right;">
                                    {{ __('admin.order_stats.metrics.'.$metric) }}
                                </th>
                            @endforeach
                            @if ($drillDownReport !== null)
                                <th scope="col" style="padding: .5rem .75rem; text-align: start;">{{ __('admin.dashboard.details.actions') }}</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr style="border-bottom: 1px solid rgba(0, 0, 0, 0.05);">
                                <td style="padding: 0.5rem 0.75rem;">
                                    {{ $row->dimension_label }}
                                    @if (filled($row->dimension_code ?? null))
                                        <div x-data>
                                            <button type="button" data-code="{{ $row->dimension_code }}"
                                                style="color: var(--gray-500); font-size: .75rem; cursor: pointer;"
                                                x-on:click="navigator.clipboard?.writeText($el.dataset.code).then(() => $tooltip(@js(__('filament::components/copyable.messages.copied')), { timeout: 2000 })).catch(() => $tooltip(@js(__('crypto.order.copy_failed')), { timeout: 2000 }))"
                                            >{{ $row->dimension_code }}</button>
                                        </div>
                                    @endif
                                </td>
                                @if ($channelOwners !== null)
                                    @php($channel = $channelOwners->get((int) $row->dimension_id))
                                    <td style="padding: .5rem .75rem;">
                                        @if ($channel?->isSystemLevel())
                                            <x-filament::badge color="gray">
                                                {{ $channel->owner?->name ?? __('admin.payment_method.columns.system_level') }}
                                            </x-filament::badge>
                                        @else
                                            {{ $channel?->merchant?->name ?? '—' }}
                                        @endif
                                    </td>
                                @endif
                                @foreach (['paid', 'failed', 'refunded', 'chargeback'] as $metric)
                                    <td style="padding: 0.5rem 0.75rem; text-align: right;">
                                        <span style="font-weight: 600;">${{ number_format((float) $row->{$metric.'_amount'}, 2) }}</span>
                                        <span style="color: rgb(113 113 122);">
                                            / {{ number_format((int) $row->{$metric.'_orders'}) }}
                                        </span>
                                    </td>
                                @endforeach
                                @if ($drillDownReport !== null)
                                    <td style="padding: .5rem .75rem; white-space: nowrap;">
                                        <button type="button" x-data
                                            x-on:click="$dispatch('dashboard-order-detail', { metric: 'created', report: @js($drillDownReport), id: {{ (int) $row->dimension_id }} })"
                                            style="color: var(--primary-600); cursor: pointer; font-weight: 600;"
                                        >{{ __('admin.dashboard.details.view_orders') }}</button>
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <p style="margin-top: 0.75rem; color: rgb(113 113 122); font-size: 0.75rem;">
                {{ __('admin.order_stats.amount_order_hint') }}
            </p>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
