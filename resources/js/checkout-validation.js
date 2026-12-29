function checkoutEmailTrim(value, mask) {
    let start = 0;
    let end = value.length;
    while (start < end && mask.includes(value[start])) start += 1;
    while (end > start && mask.includes(value[end - 1])) end -= 1;
    return value.slice(start, end);
}

export function checkoutEmailAccepted(email) {
    const byteLength = typeof TextEncoder === 'function' ? new TextEncoder().encode(email).length : email.length;
    if (typeof email !== 'string' || byteLength < 6 || email.indexOf('@', 1) === -1) return false;
    const at = email.indexOf('@');
    const local = email.slice(0, at);
    const domain = email.slice(at + 1);
    if (!/^[a-zA-Z0-9!#$%&'*+\/=?^_`{|}~.\-]+$/.test(local)) return false;
    if (/\.{2,}/.test(domain) || checkoutEmailTrim(domain, ' \t\n\r\0\v.') !== domain) return false;
    const labels = domain.split('.');
    if (labels.length < 2) return false;
    return labels.every((label) => checkoutEmailTrim(label, ' \t\n\r\0\v-') === label && /^[a-z0-9-]+$/i.test(label));
}

// Compare whole cents without rounding customer input or the decimal(15,2) limits.
function cents(text) {
    if (!/^(?:\d+(?:\.\d{1,2})?|\.\d{1,2})$/.test(text)) return null;
    const [whole, fraction = ''] = text.split('.');
    const digits = whole.replace(/^0+/, '');
    if (digits.length > 13) return null;
    return BigInt(digits || '0') * 100n + BigInt(fraction.padEnd(2, '0'));
}

function stateAccepted(value, rules) {
    const normalize = name => name.normalize('NFD').replace(/[\u0300-\u036f]/g, '').trim().toLowerCase();
    const needle = normalize(value);
    return Object.entries(rules).some(([code, names]) =>
        [code, ...names].some(name => normalize(name) === needle));
}

function internationalNumber(value, iti) {
    if (!/^\+?[\d\s().-]+$/.test(value)) return null;
    try {
        const valid = iti?.isValidNumber();
        if (valid === false) return null;
        if (valid) return iti.getNumber();
    } catch {
        // The optional phone utilities can still be loading. Keep server validation available.
    }
    return value;
}

const limits = {
    first_name: 100, last_name: 100, email: 255, phone: 30,
    address_line1: 255, address_line2: 255, state: 100, city: 100, zip: 20,
};

export function validateCheckout(data, { amount, groups, countries, states, messages, iti }) {
    const errors = {};
    const fields = {};
    for (const [name, max] of Object.entries(limits)) {
        fields[name] = (data[name] || '').trim();
        if (Array.from(fields[name]).length > max) errors[name] = messages.too_long.replace(':max', max);
    }
    for (const name of ['first_name', 'last_name', 'email', 'phone', 'address_line1']) {
        if (!fields[name]) errors[name] = messages.required;
    }
    if (!errors.email && !checkoutEmailAccepted(fields.email)) errors.email = messages.email_invalid;
    const phone = internationalNumber(fields.phone, iti);
    if (!errors.phone) {
        if (!phone?.startsWith('+')) {
            errors.phone = phone ? messages.phone_needs_country_code : messages.phone_invalid;
        } else if (!/^\+[1-9]\d{3,14}$/.test(phone.replace(/[\s().-]/g, ''))) {
            errors.phone = messages.phone_invalid;
        }
    }

    const country = data.country;
    if (!countries.includes(country)) {
        errors.country = messages.country_required;
    } else {
        if (fields.state === '__manual__' || (states[country] && !stateAccepted(fields.state, states[country]))) {
            errors.state = messages.state_invalid;
        }
        if (!fields.city || fields.city === '__manual__') errors.city = messages.city_required;
        if (country === 'US' && !/^\d{5}(?:-?\d{4})?$/.test(fields.zip)) errors.zip = messages.usZip;
        if (country === 'CA' && !/^[ABCEGHJKLMNPRSTVXY]\d[ABCEGHJKLMNPRSTVWXYZ] ?\d[ABCEGHJKLMNPRSTVWXYZ]\d$/i.test(fields.zip)) {
            errors.zip = messages.caZip;
        }
    }

    if (amount) {
        const value = cents((data.amount || '').trim());
        if (value === null || value <= 0n) {
            errors.amount = messages.amount_invalid;
        } else if (value < cents(amount.min) || value > cents(amount.max)) {
            errors.amount = messages.amount_range;
        }
    }
    if (groups.length && !groups.includes(data.payment_group_id)) {
        errors.payment_group_id = messages.payment_method_required;
    }
    return { errors, phone };
}

export function installCheckoutValidation(form, iti) {
    const button = form.querySelector('#checkout-submit');
    const country = form.querySelector('#country');
    const rules = {
        amount: form.querySelector('#amount')?.dataset,
        groups: Array.from(form.querySelectorAll('[name="payment_group_id"]'), input => input.value),
        countries: Array.from(country.options, option => option.value).filter(Boolean),
        states: JSON.parse(country.dataset.stateRules),
        messages: { ...JSON.parse(form.dataset.validation), usZip: form.dataset.usZip, caZip: form.dataset.caZip },
        iti,
    };
    const feedback = new Map(Array.from(form.querySelectorAll('[data-error-for]'), element => [element.dataset.errorFor, element]));

    function setError(name, message) {
        const error = feedback.get(name);
        if (!error) return;
        error.hidden = !message;
        error.textContent = message || '';
        const controls = form.querySelectorAll('[name="' + name + '"], #' + name + '-search');
        for (const input of controls) {
            const help = form.querySelector('#' + name + '-help');
            const ids = [help?.id, message && error.id].filter(Boolean);
            if (ids.length) input.setAttribute('aria-describedby', ids.join(' '));
            else input.removeAttribute('aria-describedby');
            if (message) input.setAttribute('aria-invalid', 'true');
            else input.removeAttribute('aria-invalid');
        }
        return Array.from(controls).find(input => !input.hidden && !input.disabled);
    }

    function clearError(event) {
        const name = event.target.name;
        if (feedback.has(name) && !feedback.get(name).hidden) setError(name);
        if (name === 'country') ['state', 'city', 'zip'].forEach(field => setError(field));
        if (name === 'state') setError('city');
    }
    form.addEventListener('input', clearError);
    form.addEventListener('change', clearError);

    // Capture runs before the processing button and asynchronous Google verification.
    form.addEventListener('submit', event => {
        if (!button.disabled) {
            const { errors, phone } = validateCheckout(Object.fromEntries(new FormData(form)), rules);
            let firstInvalid = errors.amount && window.matchMedia('(width < 48rem)').matches
                ? form.querySelector('#amount') : null;
            for (const name of feedback.keys()) {
                const control = setError(name, errors[name]);
                if (errors[name]) firstInvalid ??= control;
            }
            if (!Object.keys(errors).length) {
                form.querySelector('#phone').value = phone;
                return;
            }
            if (firstInvalid) {
                const details = firstInvalid.closest('details');
                if (details) details.open = true;
                firstInvalid.scrollIntoView({ block: 'center' });
                firstInvalid.focus({ preventScroll: true });
            }
        }
        event.preventDefault();
        event.stopImmediatePropagation();
    }, { capture: true });
}
