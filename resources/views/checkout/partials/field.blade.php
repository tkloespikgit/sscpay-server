{{--
    落地页表单的通用输入框。

    $name        字段名，同时用作 id / name / 翻译键（checkout.fields.{name}）
    $type        input type，默认 text
    $required    是否必填，默认 true（只影响前端的 required 属性，
                 真正的必填校验一律以 CreateCheckoutOrderRequest 为准）
    $span        是否占满两列
    $autocomplete / $placeholder / $help  可选
--}}
@php
    $type ??= 'text';
    $required ??= true;
    $span ??= false;
    $autocomplete ??= null;
    $placeholder ??= null;
    $help ??= null;
@endphp

<div @class(['min-w-0', 'col-span-full' => $span])>
    <label for="{{ $name }}" @class(['checkout-label', 'sr-only' => $name === 'address_line2'])>
        {{ __('checkout.fields.'.$name) }}
        @if ($name === 'zip')
            <span id="zip-required" aria-hidden="true" @if (! $required) hidden @endif>*</span>
            <span class="font-normal text-slate-500">{{ __('checkout.fields.optional') }}</span>
        @endif
    </label>
    <input
        type="{{ $type }}"
        id="{{ $name }}"
        name="{{ $name }}"
        value="{{ old($name) }}"
        @if ($required) required @endif
        @if ($autocomplete) autocomplete="{{ $autocomplete }}" @endif
        @if ($placeholder) placeholder="{{ $placeholder }}" @endif
        @if ($errors->has($name))
            aria-invalid="true" aria-describedby="{{ $name }}-error"
        @elseif ($help)
            aria-describedby="{{ $name }}-help"
        @endif
        class="checkout-input">

    @include('checkout.partials.error')
    @if ($help)
        <p id="{{ $name }}-help" class="mt-1.5 text-xs text-slate-600">{{ $help }}</p>
    @endif
</div>
