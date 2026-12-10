<div style="display:flex;gap:.5rem;align-items:center">
    <strong>{{ __('admin.order.stats.heading') }}</strong>
    <x-filament::button
        size="sm"
        color="gray"
        wire:click="toggleOrderSummary"
        aria-expanded="{{ $expanded ? 'true' : 'false' }}"
        aria-controls="order-list-summary"
    >
        {{ __($expanded ? 'admin.order.stats.hide_summary' : 'admin.order.stats.show_summary') }}
    </x-filament::button>
</div>
