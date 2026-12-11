<label data-dispute-unread-filter style="display: inline-flex; align-items: center; gap: 0.5rem; font-size: 0.875rem; cursor: pointer;">
    <x-filament::input.checkbox
        :checked="$checked"
        wire:change="setUnreadRepliesFilter($event.target.checked)"
        wire:loading.attr="disabled"
        wire:target="setUnreadRepliesFilter"
    />
    {{ __('admin.order_dispute_event.unread.only') }}
</label>
