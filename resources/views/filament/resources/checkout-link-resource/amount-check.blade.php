@include('filament.resources.checkout-link-resource.form-styles')

{{-- 用整数分即时更新只读金额，保存时 ValidatesCheckoutLinkAmounts 会独立重算。 --}}
<div
    class="cl-amount-check"
    role="status"
    x-data="{
        wasAutomatic: null,
        manualAmount: null,
        maxCents: 999999999999999n,
        cents(raw) {
            const text = String(raw ?? '').trim().replace(/^0+(?=\d)/, '');
            if (!/^(?:\d{1,13}(?:\.\d{0,2})?|\.\d{1,2})$/.test(text)) return null;
            const [whole, decimal = ''] = text.split('.');
            return BigInt(whole || '0') * 100n + BigInt(decimal.padEnd(2, '0'));
        },
        format(cents) {
            if (cents === null) return '—';
            const value = cents < 0n ? -cents : cents;
            return (cents < 0n ? '−' : '') + (value / 100n) + '.' + String(value % 100n).padStart(2, '0');
        },
        preview(data) {
            const rows = Object.values(data.items ?? {});
            const fees = [data.shipping_fee, data.tax, data.discount].map(value => this.cents(value));
            if (fees.includes(null)) return { state: 'incomplete', amount: '—' };
            if (!rows.length && fees.every(value => value === 0n)) {
                if (data.amount_mode === 'range') {
                    return { state: 'range', amount: this.format(this.cents(data.min_amount)) + ' – ' + this.format(this.cents(data.max_amount)) };
                }
                return { state: 'amount', amount: this.format(this.cents(data.fixed_amount)) };
            }
            let subtotal = 0n;
            for (const item of rows) {
                const price = this.cents(item?.unit_price);
                if (price === null || !/^[1-9]\d{0,9}$/.test(item?.quantity) || BigInt(item.quantity) > 2147483647n) {
                    return { state: 'incomplete', amount: '—' };
                }
                subtotal += price * BigInt(item.quantity);
            }
            const total = subtotal + fees[0] + fees[1] - fees[2];
            if (subtotal > this.maxCents || total > this.maxCents) return { state: 'overflow', amount: '—' };
            const amount = this.format(total);
            if (data.amount_mode === 'range') return { state: 'fixed_required', amount };
            if (total <= 0n) return { state: 'nonpositive', amount };
            if (rows.length) return { state: 'calculated', amount };
            return { state: total === this.cents(data.fixed_amount) ? 'fees_only' : 'mismatch', amount };
        },
        update(data) {
            const automatic = data.amount_mode === 'fixed' && Object.keys(data.items ?? {}).length > 0;
            if (automatic && this.wasAutomatic === false) this.manualAmount = data.fixed_amount;
            if (!automatic && this.wasAutomatic) data.fixed_amount = this.manualAmount;
            this.wasAutomatic = automatic;
            const result = this.preview(data);
            if (automatic) data.fixed_amount = result.state === 'calculated' ? result.amount : null;
            return result;
        },
        result: {},
    }"
    x-effect="result = update($wire.data)"
    x-bind:data-state="result.state"
    x-bind:class="{ 'cl-amount-error': ['fees_only', 'mismatch', 'fixed_required', 'incomplete', 'nonpositive', 'overflow'].includes(result.state) }"
    x-cloak
>
    <span class="cl-amount-note">
        <x-filament::icon icon="heroicon-o-check-circle" x-show="result.state === 'calculated'" />
        <x-filament::icon icon="heroicon-o-exclamation-circle" class="cl-amount-warning" />
        <span x-text="(@js(__('admin.checkout_link.amount_check')))[result.state]"></span>
    </span>
    <strong>
        <span class="fi-sr-only" x-show="['fees_only', 'calculated', 'mismatch', 'fixed_required'].includes(result.state)">{{ __('admin.checkout_link.amount_check.total') }}</span>
        <span x-text="$wire.data.currency"></span>
        <span x-text="result.amount"></span>
    </strong>
</div>
