<x-dynamic-component :component="$getFieldWrapperView()" :field="$field" label-tag="div">
    @once
        <style>
            .pg-logo-picker { container-type: inline-size; }
            .pg-logo-options { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: .625rem; }
            @container (max-width: 20rem) {
                .pg-logo-options { grid-template-columns: repeat(2, minmax(0, 1fr)); }
                .pg-logo-options .pg-logo-option:last-child:nth-child(odd) { grid-column: 1 / -1; min-height: 2.75rem; }
            }
            .pg-logo-option {
                display: grid; place-items: center; position: relative; min-height: 3.5rem; padding: .375rem;
                background: white; border: 1px solid var(--gray-300); border-radius: .625rem;
                font-size: .8125rem; font-weight: 500; text-align: center; color: var(--gray-800);
            }
            .pg-logo-option img { width: 100%; max-width: 8rem; height: auto; }
            .pg-logo-option input { position: absolute; inset: 0; width: 100%; height: 100%; opacity: 0; cursor: pointer; }
            .pg-logo-option:hover { border-color: var(--primary-500); }
            .pg-logo-option:has(:checked) { border-color: var(--primary-600); box-shadow: 0 0 0 1px var(--primary-600); }
            .pg-logo-option:has(:checked)::after {
                content: '✓' / ''; position: absolute; inset-block-start: -.375rem; inset-inline-end: -.375rem;
                width: 1rem; line-height: 1rem; border-radius: 50%; background: var(--primary-600); color: white;
                font-size: .6875rem; font-weight: bold; pointer-events: none;
            }
            .pg-logo-option:has(:focus-visible) { outline: 2px solid var(--primary-500); outline-offset: 3px; }
        </style>
    @endonce

    <div class="pg-logo-picker">
        <div class="pg-logo-options" role="radiogroup" aria-labelledby="{{ $getId() }}-label">
            @foreach ($getOptions() as $value => $label)
                <label class="pg-logo-option">
                    <input type="radio" name="{{ $getId() }}" value="{{ $value }}" @disabled($isDisabled())
                           {{ $applyStateBindingModifiers('wire:model') }}="{{ $getStatePath() }}">
                    @if ($value === 'none' || $value === 'upload')
                        <span>{{ $label }}</span>
                    @else
                        <img src="{{ asset($value) }}" alt="{{ $label }}" width="320" height="120" draggable="false">
                    @endif
                </label>
            @endforeach
        </div>
    </div>
</x-dynamic-component>
