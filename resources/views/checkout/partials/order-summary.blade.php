@php
    $total = number_format((float) $link->fixed_amount, 2);
    $singleItem = $link->items->count() === 1;
@endphp

<section class="checkout-summary" aria-label="{{ __('checkout.sections.order_summary') }}">
    @if ($link->items->isNotEmpty())
        <details id="checkout-order-details" open>
            <summary class="checkout-summary-toggle checkout-heading">
                <span class="flex min-w-0 items-center gap-2">
                    <span class="summary-expanded">{{ __('checkout.sections.order_summary') }}</span>
                    <span class="summary-collapsed truncate">
                        {{ $singleItem ? $link->items->first()->product_name : __('checkout.sections.order_summary') }}
                    </span>
                    <svg class="size-4 shrink-0" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true">
                        <path d="m5 7.5 5 5 5-5" />
                    </svg>
                </span>
                <span class="summary-collapsed text-sm tabular-nums">{{ $link->currency }} {{ $total }}</span>
            </summary>

            <ul class="mt-4 grid gap-4">
                @foreach ($link->items as $item)
                    <li @class(['flex items-center gap-3', 'flex-wrap' => $singleItem])>
                        @if ($item->imageUrl())
                            <img src="{{ $item->imageUrl() }}" alt="" @class([
                                'shrink-0 rounded-lg bg-white object-contain',
                                'h-28 w-full sm:h-32' => $singleItem,
                                'size-14' => ! $singleItem,
                            ])>
                        @endif
                        <div class="min-w-0 flex-1">
                            <p class="font-semibold wrap-anywhere">{{ $item->product_name }}</p>
                            <p class="mt-0.5 text-xs text-slate-600">{{ __('checkout.summary.quantity', ['count' => $item->quantity]) }}</p>
                        </div>
                        <p class="text-[0.8125rem] font-semibold tabular-nums">
                            {{ $link->currency }} {{ number_format((float) $item->totalPrice(), 2) }}
                        </p>
                    </li>
                @endforeach
            </ul>

            <dl class="checkout-tally">
                <div>
                    <dt>{{ __('checkout.summary.subtotal') }}</dt>
                    <dd>{{ $link->currency }} {{ number_format((float) $link->itemsSubtotal(), 2) }}</dd>
                </div>
                @if (bccomp((string) $link->shipping_fee, '0', 2) !== 0)
                    <div>
                        <dt>{{ __('checkout.summary.shipping') }}</dt>
                        <dd>{{ $link->currency }} {{ number_format((float) $link->shipping_fee, 2) }}</dd>
                    </div>
                @endif
                @if (bccomp((string) $link->tax, '0', 2) !== 0)
                    <div>
                        <dt>{{ __('checkout.summary.tax') }}</dt>
                        <dd>{{ $link->currency }} {{ number_format((float) $link->tax, 2) }}</dd>
                    </div>
                @endif
                @if (bccomp((string) $link->discount, '0', 2) !== 0)
                    <div class="text-emerald-700">
                        <dt>{{ __('checkout.summary.discount') }}</dt>
                        <dd>−{{ $link->currency }} {{ number_format((float) $link->discount, 2) }}</dd>
                    </div>
                @endif
            </dl>
        </details>
    @else
        <h2 class="checkout-heading">{{ __('checkout.sections.order_summary') }}</h2>
    @endif

    <div class="checkout-total">
        <span>{{ __('checkout.summary.total') }}</span>
        <span class="flex flex-wrap items-baseline justify-end gap-x-2">
            <span class="text-xs font-medium text-slate-600">{{ $link->currency }}</span>
            <span class="text-2xl font-bold tracking-tight wrap-anywhere tabular-nums">{{ $total }}</span>
        </span>
    </div>
</section>
