@php
    use Filament\Support\Colors\Color;

    $order = $getRecord();
    $references = [
        [
            'label' => __('admin.order.columns.order_no'),
            'value' => $order->order_no,
            'class' => 'fi-ta-text-item fi-size-sm',
            'color' => $order->activeDisputeEvent ? 'light-dark(var(--danger-700), var(--danger-300))' : null,
        ],
        [
            'label' => __('admin.order.columns.merchant_order_no'),
            'value' => $order->merchant_order_no,
            'class' => 'fi-ta-text-description',
            'color' => 'light-dark('.Color::Teal[700].', '.Color::Teal[300].')',
        ],
        [
            'label' => __('admin.order.columns.transaction_id'),
            'value' => $order->transaction_id,
            'class' => 'fi-ta-text-description',
            'color' => 'light-dark(var(--info-700), var(--info-300))',
        ],
    ];
@endphp

<div
    class="fi-ta-text fi-ta-text-has-descriptions"
    x-data="{
        async copy(value) {
            try {
                await navigator.clipboard.writeText(value)

                return @js(__('filament::components/copyable.messages.copied'))
            } catch {
                return @js(__('crypto.order.copy_failed'))
            }
        },
    }"
>
    @foreach ($references as $reference)
        @if (filled($reference['value']))
            <button
                type="button"
                class="{{ $reference['class'] }}"
                title="{{ $reference['label'] }}"
                aria-label="{{ $reference['label'] }} {{ $reference['value'] }}"
                data-copy-value="{{ $reference['value'] }}"
                style="align-self: flex-start; cursor: pointer; text-align: start;{{ $reference['color'] ? ' color: '.$reference['color'].';' : '' }}"
                x-on:click.stop="copy($el.dataset.copyValue).then(message => $tooltip(message, { theme: $store.theme, timeout: 2000 }))"
            >
                {{ $reference['value'] }}
            </button>
        @endif
    @endforeach
</div>
