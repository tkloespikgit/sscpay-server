<div>
    <div style="margin-bottom: 1rem;">
        <p>{{ __('admin.dashboard.details.'.$metric) }} · {{ $range }}</p>
        @if ($dimensions !== [])
            <p>{{ implode(' · ', $dimensions) }}</p>
        @endif
        @php
            $liveNote = $completedOnly ? 'live_note' : (auth()->user()?->isPlatformStaff() ? 'manager_live_note' : 'merchant_live_note');
        @endphp
        <small style="color: var(--gray-500);">{{ __('admin.dashboard.details.'.$liveNote) }}</small>
    </div>

    @if ($orders->isEmpty())
        <p>{{ __($completedOnly ? 'admin.dashboard.details.empty' : 'admin.dashboard.details.manager_empty') }}</p>
    @else
        <div style="overflow-x: auto;">
            <table style="width: 100%; border-collapse: collapse; font-size: .875rem;">
                <thead>
                    <tr>
                        @foreach (['order_no', 'merchant_order_no', 'merchant', 'application', 'payment_method', 'status', 'amount'] as $column)
                            <th scope="col" style="text-align: start; white-space: nowrap; padding: .5rem;">{{ __('admin.dashboard.details.columns.'.$column) }}</th>
                        @endforeach
                        <th scope="col" style="text-align: start; white-space: nowrap; padding: .5rem;">{{ __('admin.dashboard.details.date_'.$metric) }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($orders as $order)
                        @php
                            $eventTime = match ($metric) {
                                'paid' => $order->paid_at ?? $order->created_at,
                                'failed' => $order->failed_at ?? $order->created_at,
                                default => $order->created_at,
                            };
                        @endphp
                        <tr style="border-top: 1px solid var(--gray-200);">
                            <td style="padding: .5rem;">
                                <a href="{{ \App\Filament\Resources\OrderResource::getUrl('view', ['record' => $order]) }}" style="color: var(--primary-600); text-decoration: underline;">
                                    {{ $order->order_no }}
                                </a>
                            </td>
                            <td style="padding: .5rem;">{{ $order->merchant_order_no ?: '—' }}</td>
                            <td style="padding: .5rem;">{{ $order->merchant?->name ?? '—' }}</td>
                            <td style="padding: .5rem;">{{ $order->application?->name ?? '—' }}</td>
                            <td style="padding: .5rem;">{{ $order->paymentMethod?->method_name ?? ($order->payment_method ?: '—') }}</td>
                            <td style="padding: .5rem;">{{ __('admin.order.statuses.'.$order->status) }}</td>
                            <td style="padding: .5rem; white-space: nowrap;">{{ $order->converted_amount === null ? '—' : '$'.number_format((float) $order->converted_amount, 2) }}</td>
                            <td style="padding: .5rem; white-space: nowrap;">{{ $eventTime?->format('Y-m-d H:i:s') ?? '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @if ($orders->currentPage() > 1 || $orders->hasMorePages())
        <div style="display: flex; gap: .5rem; margin-top: 1rem;">
            <x-filament::button size="sm" color="gray" :disabled="$orders->onFirstPage()" wire:click="changeDashboardOrderPage(-1)" wire:loading.attr="disabled">
                {{ __('admin.dashboard.details.previous_page') }}
            </x-filament::button>
            <x-filament::button size="sm" color="gray" :disabled="! $orders->hasMorePages()" wire:click="changeDashboardOrderPage(1)" wire:loading.attr="disabled">
                {{ __('admin.dashboard.details.next_page') }}
            </x-filament::button>
        </div>
    @endif
</div>
