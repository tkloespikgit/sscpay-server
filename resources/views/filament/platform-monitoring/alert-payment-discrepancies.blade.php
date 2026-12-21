<section id="platform-monitor-affected-orders" tabindex="-1" aria-labelledby="platform-monitor-payment-discrepancies-title" class="platform-monitor-order-impact">
    <h3 id="platform-monitor-payment-discrepancies-title">{{ __($scope.'impact.title') }}</h3>
    <p class="platform-monitor-sub">{{ $selected->details['channel'] ?? '—' }}</p>
    <x-filament::badge color="info">{{ __($scope.'result_count', ['count' => $paymentDiscrepancies->total()]) }}</x-filament::badge>

    <div class="platform-monitor-table platform-monitor-impact-table">
        <table>
            <thead>
                <tr>
                    <th scope="col">{{ __($scope.'impact.order_numbers') }}</th>
                    <th scope="col">{{ __($scope.'impact.merchant') }}</th>
                    <th scope="col">{{ __($scope.'payment_discrepancy.platform_status') }}</th>
                    <th scope="col">{{ __($scope.'payment_discrepancy.gateway_status') }}</th>
                    <th scope="col">{{ __($scope.'payment_discrepancy.checked_at') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($paymentDiscrepancies as $row)
                    @php
                        $snapshot = json_decode($row->monitor_snapshot, true);
                        $platformStatus = $snapshot['platform_status'];
                    @endphp
                    <tr wire:key="payment-difference-{{ $row->id }}">
                        <td>
                            @if ($row->deleted_at === null)
                                <x-filament::link :href="\App\Filament\Resources\OrderResource::getUrl('view', ['record' => $row->order_id])">{{ $row->order_no }}</x-filament::link>
                            @else
                                {{ $row->order_no }}
                            @endif
                            <span class="platform-monitor-sub">{{ $row->merchant_order_no }}</span>
                            <span class="platform-monitor-sub">
                                <x-filament::link :href="\App\Filament\Pages\LogViewer::getUrl(['order' => $row->order_no])"
                                    :aria-label="__($scope.'logs').' · '.$row->order_no">{{ __($scope.'logs') }}</x-filament::link>
                            </span>
                        </td>
                        <td>{{ $row->merchant ?? '—' }}</td>
                        <td>
                            {{ \Illuminate\Support\Facades\Lang::has('admin.order.statuses.'.$platformStatus) ? __('admin.order.statuses.'.$platformStatus) : $platformStatus }}
                            <span class="platform-monitor-sub">{{ __($scope.'payment_discrepancy.'.($snapshot['platform_paid'] ? 'paid' : 'unpaid')) }}</span>
                        </td>
                        <td>
                            {{ $row->gateway_status === 'paid' ? __($scope.'payment_discrepancy.gateway_paid') : __('admin.order.statuses.'.$row->gateway_status) }}
                            <span class="platform-monitor-sub">{{ $row->gateway_reference }}</span>
                            @if ($row->gateway_updated_at)
                                <time class="platform-monitor-sub">{{ $row->gateway_updated_at }}</time>
                            @endif
                            @if ($row->resolved_at && $row->original_gateway_status !== $row->gateway_status)
                                <span class="platform-monitor-sub">{{ __($scope.'payment_discrepancy.original_gateway_status', [
                                    'status' => $row->original_gateway_status === 'paid' ? __($scope.'payment_discrepancy.gateway_paid') : __('admin.order.statuses.'.$row->original_gateway_status),
                                ]) }}</span>
                            @endif
                        </td>
                        <td>
                            <time>{{ $row->checked_at }}</time>
                            <span class="platform-monitor-sub">{{ __($scope.'first_seen') }} · {{ $row->first_seen_at }}</span>
                            @if ($row->resolved_at)
                                <span class="platform-monitor-sub">{{ __($scope.'states.resolved') }} · {{ $row->resolved_at }}</span>
                            @elseif ($row->recheck_at === null)
                                <span class="platform-monitor-sub">{{ __($scope.'payment_discrepancy.recheck_unavailable') }}</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    @if ($paymentDiscrepancies->lastPage() > 1)
        <div class="platform-monitor-links">
            <x-filament::button size="xs" color="gray" :disabled="$paymentDiscrepancies->onFirstPage()"
                wire:click="selectImpactPage({{ $paymentDiscrepancies->currentPage() - 1 }})">{{ __('filament::components/pagination.actions.previous.label') }}</x-filament::button>
            <span class="platform-monitor-sub">{{ __($scope.'impact.page', ['page' => $paymentDiscrepancies->currentPage(), 'last' => $paymentDiscrepancies->lastPage()]) }}</span>
            <x-filament::button size="xs" color="gray" :disabled="! $paymentDiscrepancies->hasMorePages()"
                wire:click="selectImpactPage({{ $paymentDiscrepancies->currentPage() + 1 }})">{{ __('filament::components/pagination.actions.next.label') }}</x-filament::button>
        </div>
    @endif
</section>
