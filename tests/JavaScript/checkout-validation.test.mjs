import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { validateCheckout } from '../../resources/js/checkout-validation.js';

const states = JSON.parse(readFileSync(new URL('../../resources/data/paypal-address-states.json', import.meta.url), 'utf8'));
const messages = {
    required: 'Required', too_long: 'Max :max', amount_invalid: 'Invalid amount', amount_range: 'Out of range',
    country_required: 'Choose country', city_required: 'Choose city', state_invalid: 'Invalid state',
    phone_invalid: 'Invalid phone', phone_needs_country_code: 'Country code required',
    usZip: 'Invalid ZIP', caZip: 'Invalid postal code', payment_method_required: 'Choose payment method',
};
const customer = {
    first_name: 'John', last_name: 'Doe', email: 'john@example.com', phone: '+1 (650) 253-0000',
    address_line1: '1600 Amphitheatre Parkway', city: 'Mountain View', country: 'US', state: 'CA', zip: '94043',
};
function errors(fields, options = {}) {
    return validateCheckout({ ...customer, ...fields }, {
        messages, countries: ['US', 'CA', 'DE', 'CN'], states, groups: [], ...options,
    }).errors;
}

test('区间金额只接受正的十进制数，分位和上下限按原值比较', () => {
    const options = { amount: { min: '10.01', max: '50.02' } };
    for (const amount of ['10.01', ' 10.1 ', '011', '25', '50.02']) {
        assert.deepEqual(errors({ amount }, options), {}, amount);
    }
    for (const amount of ['10.00', '50.03', '9999999999999.99']) {
        assert.equal(errors({ amount }, options).amount, messages.amount_range, amount);
    }
    for (const amount of ['', '  ', '0.00', '-12', '10.001', '10.000', '1e1', '2E+1', '1,234', '1 2', '10USD',
        'Infinity', 'NaN', '0x10', '10..1', '10000000000000.00']) {
        assert.equal(errors({ amount }, options).amount, messages.amount_invalid, amount);
    }
    assert.deepEqual(errors({ amount: '.01' }, { amount: { min: '0.01', max: '0.01' } }), {});
    assert.deepEqual(errors({ amount: '9999999999999.99' }, { amount: { min: '0.01', max: '9999999999999.99' } }), {});
});

test('固定金额不读取客户金额，仅展示支付组时要求选中可用的组', () => {
    assert.deepEqual(errors({ amount: 'invalid' }), {});
    const options = { groups: ['4', '5'] };
    assert.equal(errors({}, options).payment_group_id, messages.payment_method_required);
    assert.equal(errors({ payment_group_id: '6' }, options).payment_group_id, messages.payment_method_required);
    assert.deepEqual(errors({ payment_group_id: '4' }, options), {});
});

test('姓名和地址忽略首尾空白，按字符数检查长度', () => {
    for (const name of ['first_name', 'last_name', 'email', 'phone', 'address_line1']) {
        assert.equal(errors({ [name]: ' \t ' })[name], messages.required, name);
    }
    assert.equal(errors({ address_line2: 'a'.repeat(256) }).address_line2, 'Max 255');
    assert.equal(errors({ last_name: '李'.repeat(101) }).last_name, 'Max 100');
    assert.deepEqual(errors({ first_name: '𠮷'.repeat(100), address_line2: '' }), {});
});

test('电话工具未加载时保留可由服务器解析的国际号码，拒绝非法字符和错误号码', () => {
    const loading = { isValidNumber() { throw new Error('loading'); } };
    assert.deepEqual(errors({}, { iti: loading }), {});
    assert.equal(errors({ phone: '6502530000' }, { iti: loading }).phone, messages.phone_needs_country_code);
    assert.equal(errors({ phone: '+1abc234567890' }).phone, messages.phone_invalid);
    assert.equal(errors({ phone: '++1234' }).phone, messages.phone_invalid);
    assert.equal(errors({ phone: '+1' }).phone, messages.phone_invalid);
    assert.equal(errors({}, { iti: { isValidNumber: () => false } }).phone, messages.phone_invalid);
});

test('限定国家、州和城市，手动录入支持州全称、非拉丁名称及可选省州', () => {
    assert.equal(errors({ country: 'FR' }).country, messages.country_required);
    assert.deepEqual(errors({ country: '', state: '', city: '' }), { country: messages.country_required });
    assert.equal(errors({ state: '   ' }).state, messages.state_invalid);
    assert.equal(errors({ state: 'ON' }).state, messages.state_invalid);
    assert.equal(errors({ city: '__manual__' }).city, messages.city_required);
    assert.equal(errors({ city: ' ' }).city, messages.city_required);
    assert.deepEqual(errors({ country: 'DE', state: '', zip: '' }), {});
    assert.deepEqual(errors({ state: 'california' }), {});
    assert.deepEqual(errors({ country: 'CN', state: '北京市', zip: '' }), {});
});

test('美加邮编按服务端支持的简写和标准格式检查，其他国家仍可留空', () => {
    for (const zip of ['94043', '94043-0123', '940430123']) assert.deepEqual(errors({ zip }), {});
    for (const zip of ['', '9404', '94043-12', 'ABCDE']) assert.equal(errors({ zip }).zip, messages.usZip);
    const canada = { country: 'CA', state: 'Ontario' };
    for (const zip of ['K1A 0B1', 'k1a0b1']) assert.deepEqual(errors({ ...canada, zip }), {});
    for (const zip of ['', '99504', 'D1A 0B1']) assert.equal(errors({ ...canada, zip }).zip, messages.caZip);
});
