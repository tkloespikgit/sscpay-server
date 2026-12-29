@extends('checkout.layout')

@section('title', __('checkout.page_title', ['title' => $link->title]))

@section('content')
    @if (session('checkout_error'))
        <div role="alert" class="border-b border-red-200 bg-red-50 px-5 py-4 text-sm text-red-800">
            {{ session('checkout_error') }}
        </div>
    @endif

    <form method="POST" action="{{ route('checkout.store', ['slug' => $link->slug]) }}" id="checkout-form"
          data-validation='@json(__("checkout.validation"))'
          data-us-zip="{{ __('shipping_address.US.zip', [], 'en') }}"
          data-ca-zip="{{ __('shipping_address.CA.zip', [], 'en') }}"
          @class(['checkout-form checkout-shell', 'checkout-shell--no-summary' => ! $link->isFixedAmount()]) novalidate>
        @csrf
        <input type="hidden" name="form_token" value="{{ $formToken }}">

        {{-- 保持蜜罐为普通文本输入，真人不可见且不会进入键盘焦点顺序。 --}}
        <div class="absolute left-[-9999px] h-0 w-0 overflow-hidden" aria-hidden="true">
            <label>Company website<input type="text" name="company_website" tabindex="-1" autocomplete="off"></label>
        </div>

        <div class="checkout-fields">
            <h2 class="checkout-title">{{ __('checkout.sections.checkout') }}</h2>

            @if (filled($link->customer_notice))
                <div class="mb-5 rounded-lg bg-slate-50 px-4 py-3 text-sm leading-6 wrap-anywhere whitespace-pre-line text-slate-700" role="note">{{ $link->customer_notice }}</div>
            @endif

            <section>
                <h3 class="checkout-heading">{{ __('checkout.sections.contact') }}</h3>
                <div class="checkout-grid checkout-contact">
                    @include('checkout.partials.field', ['name' => 'first_name', 'autocomplete' => 'given-name'])
                    @include('checkout.partials.field', ['name' => 'last_name', 'autocomplete' => 'family-name'])
                    @include('checkout.partials.field', [
                        'name' => 'email',
                        'type' => 'email',
                        'autocomplete' => 'email',
                        'placeholder' => __('checkout.placeholders.email'),
                    ])
                    <div class="min-w-0">
                        <label for="phone" class="checkout-label">{{ __('checkout.fields.phone') }}</label>
                        <input type="tel" id="phone" name="phone" autocomplete="tel" required
                               value="{{ old('phone') }}" placeholder="{{ __('checkout.placeholders.phone') }}"
                               data-recommended-country="{{ $recommendedPhoneCountry }}"
                               data-allowed-countries='@json($phoneCountries)'
                               @error('phone') aria-invalid="true" aria-describedby="phone-error" @enderror
                               class="checkout-input">
                        @include('checkout.partials.error', ['name' => 'phone'])
                        <noscript><p class="mt-1.5 text-xs text-slate-600">{{ __('checkout.help.phone') }}</p></noscript>
                    </div>
                </div>
            </section>

            <section>
                <h3 class="checkout-heading">{{ __('checkout.sections.shipping') }}</h3>
                <div class="checkout-grid">
                    @include('checkout.partials.location', [
                        'name' => 'country',
                        'autocomplete' => 'country',
                        'placeholderKey' => 'select_country',
                        'emptyKey' => 'no_countries',
                    ])
                    @include('checkout.partials.field', [
                        'name' => 'address_line1',
                        'autocomplete' => 'address-line1',
                        'span' => true,
                        'placeholder' => __('checkout.placeholders.address_line1'),
                        'help' => $googleMapsKey ? __('checkout.help.address_autocomplete') : null,
                    ])
                    <details class="checkout-apartment col-span-full" @if (filled(old('address_line2')) || $errors->has('address_line2')) open @endif>
                        <summary>
                            <svg class="size-4" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" aria-hidden="true">
                                <path d="M4 10h12M10 4v12"/>
                            </svg>
                            {{ __('checkout.actions.add_address_line') }}
                        </summary>
                        @include('checkout.partials.field', ['name' => 'address_line2', 'required' => false, 'autocomplete' => 'address-line2'])
                    </details>
                    @if ($googleMapsKey)
                        @include('checkout.partials.field', ['name' => 'state', 'required' => false, 'autocomplete' => 'address-level1'])
                        @include('checkout.partials.field', ['name' => 'city', 'autocomplete' => 'address-level2'])
                    @else
                        @include('checkout.partials.location', [
                            'name' => 'state',
                            'autocomplete' => 'address-level1',
                            'placeholderKey' => 'select_country_first',
                            'emptyKey' => 'no_states',
                        ])
                        @include('checkout.partials.location', [
                            'name' => 'city',
                            'autocomplete' => 'address-level2',
                            'placeholderKey' => 'select_state_first',
                            'emptyKey' => 'no_cities',
                        ])
                    @endif
                    @include('checkout.partials.field', [
                        'name' => 'zip',
                        'required' => in_array(old('country', $recommendedCountry), ['US', 'CA'], true),
                        'autocomplete' => 'postal-code',
                        'span' => true,
                    ])
                </div>
            </section>
        </div>

        <div class="checkout-sidebar">
            <div class="checkout-sidebar-content">
                @if ($link->isFixedAmount())
                    @include('checkout.partials.order-summary')
                @else
                    <section class="checkout-summary">
                        <label for="amount" class="checkout-heading">{{ __('checkout.fields.amount') }}</label>
                        <div class="relative mt-3">
                            <input type="text" inputmode="decimal" id="amount" name="amount"
                                   value="{{ old('amount') }}" required
                                   data-min="{{ $link->min_amount }}" data-max="{{ $link->max_amount }}"
                                   placeholder="{{ __('checkout.placeholders.amount') }}"
                                   aria-describedby="amount-help @error('amount') amount-error @enderror"
                                   @error('amount') aria-invalid="true" @enderror
                                   class="checkout-input tabular-nums">
                            <span class="pointer-events-none absolute inset-y-0 end-3 flex items-center text-sm font-medium text-slate-600">{{ $link->currency }}</span>
                        </div>
                        <p id="amount-help" class="mt-2 text-xs text-slate-600">
                            {{ __('checkout.help.amount_range', [
                                'min' => $link->currency.' '.number_format((float) $link->min_amount, 2),
                                'max' => $link->currency.' '.number_format((float) $link->max_amount, 2),
                            ]) }}
                        </p>
                        @include('checkout.partials.error', ['name' => 'amount'])
                    </section>
                @endif

                <div class="checkout-payment">
                    @if ($paymentGroups->isNotEmpty())
                        @php
                            // 回填原选择，仅剩一个可选组时预选，多个组必须由客户自己选择。
                            $preselectedGroupId = filled(old('payment_group_id'))
                                ? (string) old('payment_group_id')
                                : ($paymentGroups->count() === 1 ? (string) $paymentGroups->first()->id : null);
                        @endphp
                        <fieldset aria-describedby="payment_group_id-error">
                            <legend class="checkout-heading">{{ __('checkout.sections.payment_method') }}</legend>
                            <div @class(['checkout-choices', 'grid-cols-2' => $paymentGroups->count() < 3, 'grid-cols-3' => $paymentGroups->count() >= 3])>
                                @foreach ($paymentGroups as $group)
                                    @php
                                        $groupLogo = $group->logoUrl() ?: $link->logoUrl();
                                        $groupId = 'payment_group_'.$group->id;
                                    @endphp
                                    <label for="{{ $groupId }}" class="checkout-payment-option">
                                        <input type="radio" id="{{ $groupId }}" name="payment_group_id"
                                               value="{{ $group->id }}" class="sr-only" required
                                               @checked($preselectedGroupId === (string) $group->id)>
                                        @if ($groupLogo)
                                            <img src="{{ $groupLogo }}" draggable="false"
                                                 alt="{{ \App\Models\PaymentGroup::LOGO_PRESETS[$group->logo_path] ?? $group->group_name }}">
                                        @else
                                            <span class="px-1 py-2 text-center text-sm font-semibold wrap-anywhere">{{ $group->group_name }}</span>
                                        @endif
                                        <svg class="checkout-payment-check" viewBox="0 0 20 20" fill="none" aria-hidden="true">
                                            <path d="m5.5 10 3 3 6-6" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/>
                                        </svg>
                                    </label>
                                @endforeach
                            </div>
                            @include('checkout.partials.error', ['name' => 'payment_group_id'])
                        </fieldset>
                    @endif

                    @if ($turnstileSiteKey)
                        <div class="cf-turnstile" data-sitekey="{{ $turnstileSiteKey }}" data-theme="light"></div>
                        @error('cf-turnstile-response')
                            <p class="checkout-error">{{ $message }}</p>
                        @enderror
                    @endif

                    @error('form_token')
                        <p class="checkout-error">{{ $message }}</p>
                    @enderror

                    @if ($googleMapsKey)
                        <p id="checkout-address-error" class="checkout-error" role="alert"
                           data-message="{{ __('checkout.validation.address_unconfirmed') }}"
                           data-changed="{{ __('checkout.validation.form_changed') }}" hidden></p>
                    @endif

                    <button type="submit" id="checkout-submit"
                            data-pay-label="{{ __('checkout.actions.pay') }}"
                            data-submitting-label="{{ __('checkout.actions.submitting') }}"
                            class="checkout-primary">
                        {{ __('checkout.actions.pay') }}
                    </button>
                </div>
            </div>
        </div>
    </form>
@endsection

@push('scripts')
    <script>
        (() => {
            const details = document.getElementById('checkout-order-details');
            if (!details) return;
            const desktop = window.matchMedia('(min-width: 48rem)');
            const update = () => { details.open = desktop.matches; };
            update();
            desktop.addEventListener('change', update);
        })();
    </script>
    @vite('resources/js/checkout.js')
    @if ($turnstileSiteKey)
        <script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
    @endif

    <script>
        document.getElementById('checkout-form').addEventListener('submit', function () {
            const button = document.getElementById('checkout-submit');
            button.disabled = true;
            button.textContent = button.dataset.submittingLabel;
        });
    </script>

    <script data-checkout-postcode>
        (() => {
            const country = document.getElementById('country');
            const zip = document.getElementById('zip');
            const marker = document.getElementById('zip-required');
            let previousCountry = country.value;
            const updatePostcode = () => {
                if (country.value !== previousCountry) zip.value = '';
                previousCountry = country.value;
                zip.required = ['US', 'CA'].includes(country.value);
                marker.hidden = !zip.required;
            };
            country.addEventListener('change', updatePostcode);
            updatePostcode();
        })();
    </script>

    @if ($googleMapsKey)
        <script>
            // Google Places 自动填充。选中一个地址后把各字段拆开回填。
            // PayPal admin_area_1 按国家映射；admin_area_2 是城镇，不是 Google 同名行政层级。
            // 注意 country 取的是 short_name（ISO alpha-2），而不是 long_name
            // ——orders.shipping_country 是 char(2)，填 "Germany" 会被截断成 "Ge"。
            function initCheckoutAutocomplete() {
                const input = document.getElementById('address_line1');
                const countrySelect = document.getElementById('country');
                if (!input || !countrySelect || !window.google?.maps?.places) return;

                const allowedCountries = Array.from(countrySelect.options)
                    .map((option) => option.value).filter(Boolean);
                if (!allowedCountries.length) return;

                const stateRules = JSON.parse(countrySelect.dataset.stateRules);
                const normalizeName = (value) => (value || '').normalize('NFD')
                    .replace(/[\u0300-\u036f]/g, '').trim().toLowerCase();
                const normalizeState = (country, longName, shortName) => {
                    const rules = stateRules[country];
                    if (!rules) return longName;
                    for (const candidate of [longName, shortName]) {
                        if (!candidate) continue;
                        const needle = normalizeName(candidate);
                        for (const [value, names] of Object.entries(rules)) {
                            if ([value, ...names].some((name) => normalizeName(name) === needle)) return value;
                        }
                    }
                    // 无法识别时交给客户纠正，服务端会拒绝无效省州，不能猜代码。
                    return '';
                };

                // 旧版组件最多同时限制 5 个国家；跟随国家选择可覆盖任意数量的可选国家。
                const searchCountry = () => allowedCountries.includes(countrySelect.value)
                    ? countrySelect.value : allowedCountries[0];
                let previousCountry = searchCountry();
                const stateInput = document.getElementById('state');
                stateInput.required = Boolean(stateRules[previousCountry]);

                const autocomplete = new google.maps.places.Autocomplete(input, {
                    fields: ['address_components'],
                    types: ['address'],
                    componentRestrictions: { country: searchCountry() },
                });

                countrySelect.addEventListener('change', () => {
                    const country = searchCountry();
                    if (country !== previousCountry) {
                        for (const id of ['city', 'state']) document.getElementById(id).value = '';
                    }
                    previousCountry = country;
                    stateInput.required = Boolean(stateRules[country]);
                    autocomplete.setComponentRestrictions({ country });
                });

                autocomplete.addListener('place_changed', function () {
                    const place = autocomplete.getPlace();
                    if (!place.address_components) return;

                    const get = (type, form = 'long_name') => {
                        const part = place.address_components.find((c) => c.types.includes(type));
                        return part ? part[form] : '';
                    };

                    const placeCountry = get('country', 'short_name').toUpperCase();
                    // 旧建议或异常结果不能回填到另一个国家，更不能越过链接的国家白名单。
                    if (!allowedCountries.includes(placeCountry) || placeCountry !== searchCountry()) return;

                    const streetNumber = get('street_number');
                    const route = get('route');
                    // 门牌号在前还是路名在前因国家而异，这里统一用 "路名 门牌号"
                    // 之外的顺序都交给客户自己微调——强行按国家规则拼反而更容易出错。
                    input.value = [route, streetNumber].filter(Boolean).join(' ').trim() || input.value;

                    // 英国使用邮政城镇和 county；意大利 PayPal 需要 province 而非 region。
                    const stateType = ['GB', 'IT'].includes(placeCountry)
                        ? 'administrative_area_level_2' : 'administrative_area_level_1';
                    document.getElementById('city').value = placeCountry === 'GB'
                        ? get('postal_town') || get('locality')
                        : get('locality') || get('postal_town');
                    // 缺失的省州、邮编也要清空，不能沿用上一次所选地址的值。
                    document.getElementById('state').value = normalizeState(placeCountry,
                        get(stateType), get(stateType, 'short_name'));
                    countrySelect.value = placeCountry;
                    countrySelect.dispatchEvent(new Event('change', { bubbles: true }));
                    const postalCode = get('postal_code');
                    const suffix = get('postal_code_suffix');
                    document.getElementById('zip').value = placeCountry === 'US' && /^\d{5}$/.test(postalCode) && /^\d{4}$/.test(suffix)
                        ? `${postalCode}-${suffix}` : postalCode;
                });

                // 在地址框里按回车会触发表单提交，而此时客户往往只是想选中
                // 下拉里的建议项——拦掉回车的默认行为。
                input.addEventListener('keydown', function (event) {
                    if (event.key === 'Enter') event.preventDefault();
                });
            }

            function checkoutAddressQuery() {
                return ['address_line1', 'city', 'state', 'zip', 'country']
                    .map((id) => document.getElementById(id)?.value?.trim())
                    .filter(Boolean)
                    .join(', ');
            }

            function checkoutAddressIsStreetLevel(result, country) {
                if (!result || result.partial_match) return false;
                const components = result.address_components || [];
                const foundCountry = components.find((component) => component.types?.includes('country'));
                if (!foundCountry || foundCountry.short_name.toUpperCase() !== country) return false;

                return components.some((component) => component.types?.includes('route')
                    || component.types?.includes('street_number'));
            }

            function verifyCheckoutAddress() {
                const country = document.getElementById('country')?.value?.trim().toUpperCase();
                const street = document.getElementById('address_line1')?.value?.trim();
                const Geocoder = window.google?.maps?.Geocoder;
                if (!country || !street || !Geocoder) return Promise.resolve(false);

                return new Promise((resolve) => {
                    new Geocoder().geocode({
                        address: checkoutAddressQuery(),
                        componentRestrictions: { country },
                    }, (results, status) => {
                        resolve(status === 'OK' && (results || []).some((result) => checkoutAddressIsStreetLevel(result, country)));
                    });
                });
            }

            const checkoutForm = document.getElementById('checkout-form');
            if (checkoutForm) {
                let revision = 0;
                const markChanged = () => { revision += 1; };
                checkoutForm.addEventListener('input', markChanged);
                checkoutForm.addEventListener('change', markChanged);
                checkoutForm.addEventListener('submit', function (event) {
                    if (checkoutForm.dataset.addressChecking === '1') {
                        event.preventDefault();
                        return;
                    }
                    event.preventDefault();
                    checkoutForm.dataset.addressChecking = '1';
                    const button = document.getElementById('checkout-submit');
                    const error = document.getElementById('checkout-address-error');
                    button.disabled = true;
                    button.textContent = button.dataset.submittingLabel;
                    if (error) {
                        error.hidden = true;
                        error.textContent = '';
                    }
                    const submittedRevision = revision;
                    verifyCheckoutAddress().catch(() => false).then((confirmed) => {
                        checkoutForm.dataset.addressChecking = '';
                        if (!confirmed || submittedRevision !== revision) {
                            button.disabled = false;
                            button.textContent = button.dataset.payLabel;
                            if (error) {
                                error.hidden = false;
                                error.textContent = submittedRevision !== revision ? error.dataset.changed : error.dataset.message;
                            }
                            return;
                        }
                        checkoutForm.submit();
                    });
                });
            }
        </script>
        <script async defer
                src="https://maps.googleapis.com/maps/api/js?key={{ $googleMapsKey }}&libraries=places&language=en&callback=initCheckoutAutocomplete"></script>
    @else
        <script>
            (() => {
                const country = document.getElementById('country');
                const stateSelect = document.getElementById('state-select');
                const stateManual = document.getElementById('state-manual');
                const citySelect = document.getElementById('city-select');
                const cityManual = document.getElementById('city-manual');
                const oldState = @json(old('state'));
                const oldCity = @json(old('city'));
                const manualValue = '__manual__';
                let requestId = 0;
                const refreshPicker = (select) => select.dispatchEvent(new Event('checkout-options-updated'));

                const options = (select, values, placeholder) => {
                    select.replaceChildren(new Option(placeholder, ''));
                    values.forEach(value => select.add(new Option(value, value)));
                    select.add(new Option(@json(__('checkout.placeholders.enter_manually')), manualValue));
                    select.disabled = false;
                    refreshPicker(select);
                };
                const manual = (select, input, enabled) => {
                    select.hidden = enabled;
                    if (enabled) select.disabled = true;
                    input.hidden = !enabled;
                    input.disabled = !enabled;
                    select.dispatchEvent(new CustomEvent('checkout-picker-mode', { detail: { manual: enabled } }));
                };
                const fetchItems = async (url) => {
                    const response = await fetch(url, { headers: { Accept: 'application/json' } });
                    if (!response.ok) throw new Error('Location lookup failed');
                    return response.json();
                };

                async function loadCities(selected = '') {
                    const current = ++requestId;
                    citySelect.replaceChildren(new Option(@json(__('checkout.placeholders.select_state_first')), ''));
                    citySelect.disabled = true;
                    refreshPicker(citySelect);
                    cityManual.value = selected;
                    manual(citySelect, cityManual, false);
                    if (!stateSelect.value || stateSelect.value === manualValue) {
                        manual(citySelect, cityManual, true);
                        return;
                    }
                    try {
                        const url = new URL(@json(route('checkout.locations.cities', absolute: false)), window.location.href);
                        url.searchParams.set('country', country.value);
                        url.searchParams.set('state', stateSelect.value);
                        const { cities } = await fetchItems(url);
                        if (current !== requestId) return;
                        if (!cities.length) throw new Error('No cities');
                        options(citySelect, cities, @json(__('checkout.placeholders.select_city')));
                        citySelect.value = cities.includes(selected) ? selected : '';
                        refreshPicker(citySelect);
                        if (selected && !cities.includes(selected)) {
                            citySelect.value = manualValue;
                            manual(citySelect, cityManual, true);
                        }
                    } catch (_) {
                        if (current === requestId) manual(citySelect, cityManual, true);
                    }
                }

                async function loadStates(selected = '', selectedCity = '') {
                    ++requestId;
                    stateSelect.replaceChildren(new Option(@json(__('checkout.placeholders.select_country_first')), ''));
                    stateSelect.disabled = true;
                    refreshPicker(stateSelect);
                    stateManual.value = selected;
                    manual(stateSelect, stateManual, false);
                    citySelect.replaceChildren(new Option(@json(__('checkout.placeholders.select_state_first')), ''));
                    citySelect.disabled = true;
                    refreshPicker(citySelect);
                    manual(citySelect, cityManual, false);
                    if (!country.value) return;
                    const current = requestId;
                    try {
                        const url = new URL(@json(route('checkout.locations.states', absolute: false)), window.location.href);
                        url.searchParams.set('country', country.value);
                        const { states } = await fetchItems(url);
                        if (current !== requestId) return;
                        if (!states.length) throw new Error('No states');
                        options(stateSelect, states, @json(__('checkout.placeholders.select_state')));
                        stateSelect.value = states.includes(selected) ? selected : '';
                        refreshPicker(stateSelect);
                        if (selected && !states.includes(selected)) {
                            stateSelect.value = manualValue;
                            manual(stateSelect, stateManual, true);
                        }
                        await loadCities(selectedCity);
                    } catch (_) {
                        if (current === requestId) {
                            manual(stateSelect, stateManual, true);
                            cityManual.value = selectedCity;
                            manual(citySelect, cityManual, true);
                        }
                    }
                }

                country.addEventListener('change', () => {
                    stateManual.value = '';
                    cityManual.value = '';
                    loadStates();
                });
                stateSelect.addEventListener('change', () => {
                    stateManual.value = '';
                    cityManual.value = '';
                    manual(stateSelect, stateManual, stateSelect.value === manualValue);
                    loadCities();
                });
                citySelect.addEventListener('change', () => {
                    cityManual.value = '';
                    manual(citySelect, cityManual, citySelect.value === manualValue);
                });
                loadStates(oldState || '', oldCity || '');
            })();
        </script>
    @endif
@endpush
