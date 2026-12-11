@php
    use Filament\Support\Facades\FilamentColor;
    use Filament\Support\View\Components\ButtonComponent;

    $order = $getRecord();
    $primaryButtonClasses = FilamentColor::getComponentClasses(ButtonComponent::make(), 'primary');
    $references = [
        'order_no' => $order->order_no,
        'merchant_order_no' => $order->merchant_order_no,
        'transaction_id' => $order->transaction_id,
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
    @foreach ($references as $field => $value)
        @if (filled($value))
            <button
                type="button"
                @class([
                    'fi-ta-text-description' => $field === 'merchant_order_no',
                    'fi-ta-text-item fi-size-sm' => $field !== 'merchant_order_no',
                ])
                title="{{ __("admin.order.columns.$field") }}"
                aria-label="{{ __("admin.order.columns.$field") }} {{ $value }}"
                data-copy-value="{{ $value }}"
                style="display: inline-flex; align-items: center; align-self: flex-start; gap: 0.375rem; cursor: pointer; text-align: start;"
                x-on:click.stop="copy($el.dataset.copyValue).then(message => $tooltip(message, { theme: $store.theme, timeout: 2000 }))"
            >
                <x-filament::badge
                    size="sm"
                    :color="$field === 'order_no' && $order->activeDisputeEvent ? 'danger' : 'gray'"
                    style="flex: none; min-inline-size: max-content;"
                >
                    {{ __("admin.order.reference_badges.$field") }}
                </x-filament::badge>
                <span
                    @class($field === 'transaction_id' ? $primaryButtonClasses : [])
                    @style([
                        'color: light-dark(black, white)' => $field === 'order_no',
                        'color: light-dark(var(--bg), var(--dark-bg))' => $field === 'transaction_id',
                    ])
                >
                    {{ mb_strlen($value) > 32 ? mb_substr($value, 0, 10).'…'.mb_substr($value, -12) : $value }}
                </span>
            </button>
        @endif
    @endforeach
</div>
