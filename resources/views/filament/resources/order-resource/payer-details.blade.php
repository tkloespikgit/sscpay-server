<div style="display:grid;gap:1.25rem">
    @forelse ($snapshots as $snapshot)
        <div wire:key="payer-snapshot-{{ $snapshot->id }}" style="display:grid;gap:.5rem">
            <p>
                <strong>{{ $snapshot->provider === 'paypal' ? 'PayPal' : 'Stripe' }}</strong>
                · {{ $snapshot->receipt->source_type === 'webhook'
                    ? $snapshot->receipt->event_type
                    : __('admin.order.payer_details.sources.'.$snapshot->receipt->lookup_component) }}
                · {{ \Illuminate\Support\Carbon::parse($snapshot->observed_at, 'UTC')->timezone(config('app.timezone'))->format('Y-m-d H:i:s T') }}
                @if ($snapshot->receipt->source_type === 'webhook')
                    <x-filament::link tag="button" type="button" wire:click="mountAction('viewPayerWebhook', { receiptId: '{{ (int) $snapshot->receipt_id }}' })">
                        {{ __('admin.order.payer_details.view_webhook') }}
                    </x-filament::link>
                @endif
            </p>
            <dl style="display:grid;gap:.75rem;grid-template-columns:repeat(auto-fit,minmax(min(100%,15rem),1fr))">
                @foreach (__('admin.order.payer_details.fields') as $field => $label)
                    @php
                        $value = $snapshot->getAttribute($field);
                    @endphp
                    @if (filled($value))
                        <div>
                            <dt>{{ $label }}</dt>
                            <dd style="font-weight:500;overflow-wrap:anywhere">
                                @if (is_array($value))
                                    @php
                                        $ordered = array_replace(array_fill_keys([
                                            'address_line_1', 'line1', 'address_line_2', 'line2', 'admin_area_2', 'city',
                                            'admin_area_1', 'state', 'postal_code', 'country_code', 'country',
                                        ], null), $value);
                                    @endphp
                                    {{ collect($ordered)->flatten()->filter(fn ($part) => is_scalar($part) && filled($part))->implode(', ') }}
                                @else
                                    {{ $value }}
                                @endif
                            </dd>
                        </div>
                    @endif
                @endforeach
            </dl>
        </div>
    @empty
        <p>{{ __('admin.order.payer_details.no_details') }}</p>
    @endforelse
    @include('filament.resources.order-resource.payer-details-pagination', [
        'paginator' => $snapshots, 'label' => __('admin.order.payer_details.section'),
    ])

    <div style="display:grid;gap:.5rem">
        <h4 style="font-weight:600">{{ __('admin.order.payer_details.webhooks') }}</h4>
        <ul style="display:grid;gap:.5rem">
            @forelse ($webhooks as $webhook)
                <li wire:key="payer-webhook-{{ $webhook->id }}" style="display:flex;flex-wrap:wrap;gap:.5rem 1rem;align-items:baseline;overflow-wrap:anywhere">
                    <span>{{ __('admin.order.payer_details.receipt', ['id' => $webhook->id]) }}</span>
                    <span>{{ $webhook->event_type }} @if ($webhook->provider_event_id) · {{ $webhook->provider_event_id }} @endif</span>
                    <span>{{ \Illuminate\Support\Carbon::parse($webhook->observed_at, 'UTC')->timezone(config('app.timezone'))->format('Y-m-d H:i:s T') }}</span>
                    <x-filament::link tag="button" type="button" wire:click="mountAction('viewPayerWebhook', { receiptId: '{{ (int) $webhook->id }}' })">
                        {{ __('admin.order.payer_details.view_webhook') }}
                    </x-filament::link>
                </li>
            @empty
                <li>{{ __('admin.order.payer_details.no_webhooks') }}</li>
            @endforelse
        </ul>
        @include('filament.resources.order-resource.payer-details-pagination', [
            'paginator' => $webhooks, 'label' => __('admin.order.payer_details.webhooks'),
        ])
    </div>
</div>
