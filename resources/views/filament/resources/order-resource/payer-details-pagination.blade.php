@if ($paginator->hasPages())
    <nav aria-label="{{ $label }} · {{ __('filament::components/pagination.label') }}" style="display:flex;align-items:center;gap:1rem">
        @unless ($paginator->onFirstPage())
            <x-filament::link tag="button" type="button" rel="prev" wire:click="previousPage('{{ $paginator->getPageName() }}')">
                {{ __('filament::components/pagination.actions.previous.label') }}
            </x-filament::link>
        @endunless
        <span>{{ __('admin.order.payer_details.page', ['page' => $paginator->currentPage()]) }}</span>
        @if ($paginator->hasMorePages())
            <x-filament::link tag="button" type="button" rel="next" wire:click="nextPage('{{ $paginator->getPageName() }}')">
                {{ __('filament::components/pagination.actions.next.label') }}
            </x-filament::link>
        @endif
    </nav>
@endif
