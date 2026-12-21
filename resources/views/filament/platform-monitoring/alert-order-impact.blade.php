<section id="platform-monitor-affected-orders" tabindex="-1" class="platform-monitor-order-impact" aria-labelledby="platform-monitor-order-impact-title">
    <h3 id="platform-monitor-order-impact-title">{{ __($scope.'impact.title') }}</h3>

    @if ($orderImpact['state'] !== 'available')
        <p class="platform-monitor-source-note">{{ __($scope.'impact.'.$orderImpact['state']) }}</p>
    @else
        @php
            $countSuffix = ! empty($orderImpact['sampled']) ? '+' : '';
        @endphp
        <div class="platform-monitor-links">
            <x-filament::badge color="gray">{{ __($scope.'impact.tasks', ['count' => $orderImpact['total'].$countSuffix]) }}</x-filament::badge>
            <x-filament::badge color="info">{{ __($scope.'impact.distinct_orders', ['count' => $orderImpact['orders'].$countSuffix]) }}</x-filament::badge>
        </div>
        <p class="platform-monitor-sub">{{ __($scope.'impact.current_as_of', ['time' => $orderImpact['as_of']]) }}</p>

        @if (! empty($orderImpact['sampled']))
            <p class="platform-monitor-source-note">{{ __($scope.'impact.sample_limit') }}</p>
        @endif

        @if ($orderImpact['rows'] === [])
            <p class="platform-monitor-source-note">{{ __($scope.'impact.empty') }}</p>
        @else
            <div class="platform-monitor-table platform-monitor-impact-table">
                <table>
                    <thead>
                        <tr>
                            <th scope="col">{{ __($scope.'impact.order_numbers') }}</th>
                            <th scope="col">{{ __($scope.'impact.merchant') }}</th>
                            <th scope="col">{{ __($scope.'impact.step') }}</th>
                            <th scope="col">{{ __($scope.'impact.since') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($orderImpact['rows'] as $row)
                            <tr>
                                <td>
                                    @if ($row['order_id'] !== null)
                                        @php $resource = $row['combined'] ? \App\Filament\Resources\CombinedOrders\CombinedOrderResource::class : \App\Filament\Resources\OrderResource::class; @endphp
                                        <x-filament::link :href="$resource::getUrl('view', ['record' => $row['order_id']])">{{ $row['order_no'] }}</x-filament::link>
                                        @if ($row['merchant_order_no'])
                                            <span class="platform-monitor-sub">{{ $row['merchant_order_no'] }}</span>
                                        @endif
                                        @if (filled($row['order_no']))
                                            <span class="platform-monitor-sub">
                                                <x-filament::link :href="\App\Filament\Pages\LogViewer::getUrl(['order' => $row['order_no']])"
                                                    :aria-label="__($scope.'logs').' · '.$row['order_no']">{{ __($scope.'logs') }}</x-filament::link>
                                            </span>
                                        @endif
                                    @else
                                        <span>{{ __($scope.'impact.no_order') }}</span>
                                    @endif
                                    @if ($row['task_id'] !== null)
                                        <span class="platform-monitor-sub">{{ __($scope.'impact.record_id', ['id' => $row['task_id']]) }}</span>
                                    @endif
                                </td>
                                <td>{{ $row['merchant'] ?? '—' }}</td>
                                <td>
                                    {{ __($scope.'impact.steps.'.$row['stage']) }}
                                    @if (isset($row['attempt_number']))
                                        <span class="platform-monitor-sub">{{ __($scope.'impact.attempt', ['count' => $row['attempt_number']]) }}</span>
                                    @elseif (in_array($row['accounting_type'] ?? null, ['paid', 'refund', 'chargeback'], true))
                                        <span class="platform-monitor-sub">{{ __($scope.'impact.accounting_types.'.$row['accounting_type']) }}</span>
                                    @endif
                                </td>
                                <td>
                                    <time>{{ $row['since'] }}</time>
                                    @if ($row['retry_at'])
                                        <span class="platform-monitor-sub">{{ __($scope.'impact.retry_at', ['time' => $row['retry_at']]) }}</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        @if ($orderImpact['last_page'] > 1)
            <div class="platform-monitor-links">
                <x-filament::button size="xs" color="gray" :disabled="$orderImpact['page'] <= 1"
                    wire:click="selectImpactPage({{ $orderImpact['page'] - 1 }})">{{ __('filament::components/pagination.actions.previous.label') }}</x-filament::button>
                <span class="platform-monitor-sub">{{ __($scope.'impact.page', ['page' => $orderImpact['page'], 'last' => $orderImpact['last_page']]) }}</span>
                <x-filament::button size="xs" color="gray" :disabled="$orderImpact['page'] >= $orderImpact['last_page']"
                    wire:click="selectImpactPage({{ $orderImpact['page'] + 1 }})">{{ __('filament::components/pagination.actions.next.label') }}</x-filament::button>
            </div>
        @endif
    @endif
</section>
