import assert from 'node:assert/strict';
import test from 'node:test';
import { checkoutEmailAccepted, installCheckoutValidation } from '../../resources/js/checkout-validation.js';

test('插件会拒绝的邮箱在页面规则中同样不通过', () => {
    for (const email of ['name@gmail', 'a@b.c', '用户@gmail.com', '"john"@gmail.com', 'john@gmail..com', 'john@-example.com']) {
        assert.equal(checkoutEmailAccepted(email), false, email);
    }
    for (const email of ['john@example.com', 'john+tag@gmail.com']) {
        assert.equal(checkoutEmailAccepted(email), true, email);
    }
});

test('预检先于提交按钮和地址核对，聚焦首错，改正后可提交且不重复提交', t => {
    const email = {
        name: 'email',
        value: 'name@gmail',
        setAttribute(name, value) { this[name] = value; },
        removeAttribute(name) { delete this[name]; },
        closest() { return null; },
        scrollIntoView() {},
        focus() { this.focused = true; },
    };
    const error = { id: 'email-error', hidden: true, dataset: { errorFor: 'email' } };
    const button = { disabled: false };
    const phone = { value: '030123456' };
    const country = { options: [{ value: 'DE' }], dataset: { stateRules: '{}' } };
    const handlers = {};
    const form = {
        dataset: { validation: JSON.stringify({ email_invalid: 'Enter a valid email address' }) },
        querySelector(selector) {
            return { '#checkout-submit': button, '#country': country, '#phone': phone }[selector];
        },
        querySelectorAll(selector) {
            if (selector === '[data-error-for]') return [error];
            return selector.includes('"email"') ? [email] : [];
        },
        addEventListener(name, callback, options) {
            if (name === 'submit') assert.equal(options.capture, true);
            handlers[name] = callback;
        },
    };
    t.mock.method(globalThis, 'FormData', function () {
        return Object.entries({
            email: email.value, phone: phone.value, first_name: 'John', last_name: 'Doe',
            address_line1: 'Main Street 123', city: 'Berlin', country: 'DE',
        });
    });
    installCheckoutValidation(form, { isValidNumber: () => true, getNumber: () => '+4930123456' });
    function submit() {
        const event = {
            preventDefault() { this.prevented = true; },
            stopImmediatePropagation() { this.stopped = true; },
        };
        handlers.submit(event);
        assert.equal(event.stopped, event.prevented);
        return !event.prevented;
    }

    assert.equal(submit(), false);
    assert.equal(button.disabled, false);
    assert.equal(email.focused, true);
    assert.equal(email['aria-invalid'], 'true');
    assert.equal(email['aria-describedby'], 'email-error');
    assert.equal(error.hidden, false);
    assert.equal(error.textContent, 'Enter a valid email address');
    assert.equal(phone.value, '030123456');

    email.value = 'john@example.com';
    handlers.input({ target: email });
    assert.equal(error.hidden, true);
    assert.equal(email['aria-invalid'], undefined);
    assert.equal(submit(), true);
    assert.equal(phone.value, '+4930123456');

    button.disabled = true;
    assert.equal(submit(), false);
});
