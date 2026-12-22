@once
    <style>
        .order-crypto-quotes { display: grid; gap: .75rem; }
        .order-crypto-quote { border: 1px solid color-mix(in oklab, currentColor 18%, transparent); border-radius: .75rem; }
        .order-crypto-quote summary { cursor: pointer; padding: .75rem 1rem; }
        .order-crypto-quote summary > span { display: inline-flex; flex-wrap: wrap; align-items: baseline; gap: .25rem .75rem; padding-inline-start: .25rem; }
        .order-crypto-quote summary:focus-visible, .order-crypto-copy:focus-visible { outline: 2px solid currentColor; outline-offset: 3px; }
        .order-crypto-quote-body { display: grid; gap: 1rem; padding: .75rem 1rem 1rem; border-top: 1px solid color-mix(in oklab, currentColor 13%, transparent); }
        .order-crypto-fields { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 11rem), 1fr)); gap: .75rem 1rem; }
        .order-crypto-fields dt { font-size: .8125rem; font-weight: 600; }
        .order-crypto-fields dd { margin: .25rem 0 0; min-width: 0; overflow-wrap: anywhere; }
        .order-crypto-address, .order-crypto-hash { grid-column: 1 / -1; }
        .order-crypto-event { border-top: 1px solid color-mix(in oklab, currentColor 13%, transparent); padding-top: .75rem; }
        .order-crypto-review { display: block; margin: .35rem 0 0 1.15rem; font-size: .8125rem; }
        .order-crypto-copy-feedback { margin-inline-start: .5rem; font-size: .8125rem; }
        .order-crypto-copy { margin-inline-start: .5rem; text-decoration: underline; cursor: pointer; }
    </style>
@endonce

@php
    $cryptoColor = function (?string $color, string $text): string {
        $safe = e($text);

        return in_array($color, ['#047857', '#b91c1c', 'oklch(0.828 0.189 84.429)'], true)
            ? '<span style="color:'.$color.';font-weight:600">'.$safe.'</span>'
            : $safe;
    };
@endphp

<div
    class="order-crypto-quotes"
    x-data="{
        async copy(value) {
            try {
                await navigator.clipboard.writeText(value)
                return @js(__('crypto.order.copied'))
            } catch {
                return @js(__('crypto.order.copy_failed'))
            }
        }
    }"
>
    <h3>{{ __('crypto.order.quotes_and_transfers') }}</h3>

    @foreach ($groups as $group)
        <details
            class="order-crypto-quote"
            wire:key="crypto-quote-{{ $group['id'] }}"
            x-data="{ expanded: @js($group['expanded']) }"
            x-on:toggle="expanded = $el.open"
            x-bind:open="expanded"
            @if ($group['expanded']) open @endif
        >
            <summary>
                <span>
                    <strong>{{ $group['title'] }}</strong>
                    <span aria-label="{{ __('crypto.order.quote_status') }}">{!! $cryptoColor($group['status_color'], $group['status']) !!}</span>
                    <span>{{ __('crypto.order.quoted_amount') }} {{ $group['quoted'] }}</span>
                    <span>{{ $group['transfer_summary'] }}</span>
                    @if ($group['sweeps'])
                        <span>{{ trans_choice('crypto.order.sweep_count', count($group['sweeps'])) }}</span>
                    @endif
                </span>
                @if ($group['review_summary'])
                    <small class="order-crypto-review">{{ $group['review_summary'] }}</small>
                @endif
            </summary>

            <div class="order-crypto-quote-body">
                <dl class="order-crypto-fields">
                    <div class="order-crypto-address">
                        <dt>{{ __('crypto.order.receive_address') }}</dt>
                        <dd x-data="{ feedback: '' }">
                            <code>{{ $group['address'] ?? '—' }}</code>
                            @if ($group['address'])
                                <button type="button" class="order-crypto-copy" x-on:click="feedback = await copy(@js($group['address']))">{{ __('crypto.order.copy') }}</button>
                                <span class="order-crypto-copy-feedback" role="status" x-text="feedback"></span>
                            @endif
                        </dd>
                    </div>
                    <div>
                        <dt>{{ __('crypto.review.expires_at') }}</dt>
                        <dd>{{ $group['expires'] }}</dd>
                    </div>
                    @if ($group['reason'] !== null)
                        <div>
                            <dt>{{ __('crypto.finance.fields.review_reason') }}</dt>
                            <dd>{{ $group['reason'] }}</dd>
                        </div>
                    @endif
                </dl>

                @forelse ($group['events'] as $event)
                    <dl class="order-crypto-fields order-crypto-event">
                        <div class="order-crypto-hash">
                            <dt>{{ __('crypto.finance.fields.transaction_hash') }}</dt>
                            <dd x-data="{ feedback: '' }">
                                <code>{{ $event['hash'] }}</code>
                                <button type="button" class="order-crypto-copy" x-on:click="feedback = await copy(@js($event['hash']))">{{ __('crypto.order.copy') }}</button>
                                <span class="order-crypto-copy-feedback" role="status" x-text="feedback"></span>
                            </dd>
                        </div>
                        <div>
                            <dt>{{ __('crypto.order.trade_amount') }}</dt>
                            <dd>{{ $event['amount'] }}</dd>
                        </div>
                        <div>
                            <dt>{{ __('crypto.finance.fields.chain_status') }}</dt>
                            <dd>{!! $cryptoColor($event['status_color'], $event['status']) !!}</dd>
                        </div>
                        <div>
                            <dt>{{ __('crypto.order.block_time') }}</dt>
                            <dd>{{ $event['block_time'] }}</dd>
                        </div>
                        <div>
                            <dt>{{ __('crypto.order.confirmations') }}</dt>
                            <dd>{{ $event['confirmations'] }}</dd>
                        </div>
                        <div>
                            <dt>{{ __('crypto.order.chain_verified_at') }}</dt>
                            <dd>{{ $event['verified'] }}</dd>
                        </div>
                        @if ($event['last_checked'] !== null)
                            <div>
                                <dt>{{ __('crypto.order.last_checked') }}</dt>
                                <dd>{{ $event['last_checked'] }}</dd>
                            </div>
                        @endif
                        @if ($event['next_check'] !== null)
                            <div>
                                <dt>{{ __('crypto.order.next_check') }}</dt>
                                <dd>{{ $event['next_check'] }}</dd>
                            </div>
                        @endif
                        <div>
                            <dt>{{ __('crypto.order.chain_confirmed_at') }}</dt>
                            <dd>{{ $event['confirmed'] }}</dd>
                        </div>
                    </dl>
                @empty
                    <p>{{ __('crypto.order.no_transfers') }}</p>
                @endforelse

                @if ($group['sweeps'])
                    <div class="order-crypto-event">
                        <h4><strong>{{ __('crypto.order.sweeps') }}</strong></h4>
                        <small>{{ __('crypto.order.sweeps_help') }}</small>
                    </div>
                    @foreach ($group['sweeps'] as $sweep)
                        <dl class="order-crypto-fields order-crypto-event">
                            <div>
                                <dt>{{ __('crypto.order.sweep_amount') }}</dt>
                                <dd>{{ $sweep['amount'] }}</dd>
                            </div>
                            <div>
                                <dt>{{ __('crypto.order.sweep_time') }}</dt>
                                <dd>{{ $sweep['confirmed'] }}</dd>
                            </div>
                            <div class="order-crypto-hash">
                                <dt>{{ __('crypto.order.sweep_hash') }}</dt>
                                <dd x-data="{ feedback: '' }">
                                    <code>{{ $sweep['hash'] }}</code>
                                    <button type="button" class="order-crypto-copy" x-on:click="feedback = await copy(@js($sweep['hash']))">{{ __('crypto.order.copy') }}</button>
                                    <span class="order-crypto-copy-feedback" role="status" x-text="feedback"></span>
                                </dd>
                            </div>
                        </dl>
                    @endforeach
                @endif
            </div>
        </details>
    @endforeach
</div>
