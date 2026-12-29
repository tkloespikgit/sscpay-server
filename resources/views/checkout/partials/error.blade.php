<p id="{{ $name }}-error" data-error-for="{{ $name }}" class="checkout-error" aria-live="polite"
   @if (! $errors->has($name)) hidden @endif>{{ $errors->first($name) }}</p>
