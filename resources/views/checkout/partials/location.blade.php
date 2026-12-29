@php
    $isCountry = $name === 'country';
    $selectId = $isCountry ? 'country' : $name.'-select';
    $placeholder = __('checkout.placeholders.'.$placeholderKey);
@endphp

<div id="{{ $name }}-picker" @class(['relative min-w-0', 'col-span-full' => $isCountry])>
    <label for="{{ $selectId }}" class="checkout-label">{{ __('checkout.fields.'.$name) }}</label>
    <div class="country-input-wrap">
        <input id="{{ $name }}-search" type="search" autocomplete="off" hidden
               placeholder="{{ $placeholder }}" role="combobox" aria-autocomplete="list" aria-expanded="false"
               aria-controls="{{ $name }}-options" class="checkout-input"
               @error($name) aria-invalid="true" aria-describedby="{{ $name }}-error" @enderror>
        <span class="country-chevron" aria-hidden="true" hidden>
            <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7">
                <path d="m5 7.5 5 5 5-5" />
            </svg>
        </span>
    </div>
    <select id="{{ $selectId }}" name="{{ $name }}" autocomplete="{{ $autocomplete }}"
            @if ($isCountry) required data-state-rules='@json(\App\Support\CheckoutAddress::stateRules())' @endif
            @if ($name === 'city') disabled required @endif
            @error($name) aria-invalid="true" aria-describedby="{{ $name }}-error" @enderror
            class="checkout-input">
        <option value="">{{ $placeholder }}</option>
        @if ($isCountry)
            @foreach ($countries as $code => $countryName)
                <option value="{{ $code }}" @selected(old('country', $recommendedCountry) === $code)>{{ $countryName }}</option>
            @endforeach
        @endif
    </select>
    <div id="{{ $name }}-options" role="listbox" hidden
         data-empty-label="{{ __('checkout.placeholders.'.$emptyKey) }}" class="country-options"></div>
    @unless ($isCountry)
        <input id="{{ $name }}-manual" name="{{ $name }}" type="text" maxlength="100" autocomplete="{{ $autocomplete }}"
               value="{{ old($name) }}" hidden disabled @required($name === 'city')
               @error($name) aria-invalid="true" aria-describedby="{{ $name }}-error" @enderror
               class="checkout-input" placeholder="{{ __('checkout.placeholders.enter_'.$name) }}">
    @endunless
    @include('checkout.partials.error')
</div>
