<div id="order-list-summary" @if (! $summary) hidden @endif>
    @if ($summary)
        <p style="padding:.625rem 1.25rem 0;font-size:.8125rem;color:inherit;opacity:.75">{{ __('admin.order.stats.summary_scope') }}</p>
        @include('filament.tables.order-currency-stats', $summary)
    @endif
</div>
