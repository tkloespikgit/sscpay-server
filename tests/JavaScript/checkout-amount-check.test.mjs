import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const view = readFileSync(new URL('../../resources/views/filament/resources/checkout-link-resource/amount-check.blade.php', import.meta.url), 'utf8');
const state = view.match(/x-data="({[\s\S]*?})"/)[1];
const makePanel = () => vm.runInNewContext(`(${state})`);

function preview(values) {
    const data = Object.freeze({ amount_mode: 'fixed', shipping_fee: 0, tax: 0, discount: 0, ...values });
    return { ...makePanel().preview(data) };
}

test('无商品和费用时按模式预览固定金额或输入区间', () => {
    assert.deepEqual(preview({ fixed_amount: '12' }), { state: 'amount', amount: '12.00' });
    assert.deepEqual(preview({ amount_mode: 'range', min_amount: '0.5', max_amount: '99' }), {
        state: 'range', amount: '0.50 – 99.00',
    });
});

test('添加、修改和删除商品时自动更新合计，删除最后一项恢复手填草稿', () => {
    const panel = makePanel();
    const items = {
        'record-10': { unit_price: '0.10', quantity: '3' },
        'new-item': { unit_price: '9007199254740.92', quantity: 1 },
    };
    const draft = { amount_mode: 'fixed', fixed_amount: '15.00', shipping_fee: '1.02', tax: '.01', discount: '1.02' };
    panel.update(draft);
    draft.items = items;
    assert.equal(panel.update(draft).state, 'calculated');
    assert.equal(draft.fixed_amount, '9007199254741.23');
    delete items['new-item'];
    panel.update(draft);
    assert.equal(draft.fixed_amount, '0.31');
    items['record-10'].quantity = 4;
    draft.discount = '0.50';
    panel.update(draft);
    assert.equal(draft.fixed_amount, '0.93');
    delete items['record-10'];
    panel.update(draft);
    assert.equal(draft.fixed_amount, '15.00');
});

test('编辑已有明细时不沿用旧总额，未填完或合计无效时清空只读金额', () => {
    const panel = makePanel();
    const draft = { amount_mode: 'fixed', fixed_amount: '100', items: [{ unit_price: '2.55', quantity: 2 }], shipping_fee: 0, tax: 0, discount: 0 };
    panel.update(draft);
    assert.equal(draft.fixed_amount, '5.10');
    draft.discount = '5.11';
    assert.equal(panel.update(draft).state, 'nonpositive');
    assert.equal(draft.fixed_amount, null);
    draft.items[0].unit_price = '';
    assert.equal(panel.update(draft).state, 'incomplete');
    assert.equal(draft.fixed_amount, null);
    draft.items = [];
    panel.update(draft);
    assert.equal(draft.fixed_amount, null);
});

test('金额小数位、数量和商品小计不合法时不生成固定金额', () => {
    for (const unit_price of ['0.125', '1e2', '-2', '1,20']) {
        assert.equal(preview({ items: [{ unit_price, quantity: 2 }] }).state, 'incomplete');
    }
    assert.equal(preview({ items: [{ unit_price: '0.01', quantity: '2147483648' }] }).state, 'incomplete');
    assert.equal(preview({ items: [{ unit_price: '5000000000000.00', quantity: 2 }], discount: '1.00' }).state, 'overflow');
    assert.equal(preview({ items: [{ unit_price: '9999999999999.99', quantity: 1 }], tax: '0.01' }).state, 'overflow');
});

test('区间模式含费用或商品时提示切换固定金额', () => {
    assert.deepEqual(preview({ amount_mode: 'range', shipping_fee: '2' }), { state: 'fixed_required', amount: '2.00' });
    assert.equal(preview({ amount_mode: 'range', items: [{ unit_price: '0', quantity: '1' }] }).state, 'fixed_required');
});

test('未添加商品时保留手填金额，单独列费用时不提示计算成功', () => {
    const data = { amount_mode: 'fixed', fixed_amount: '3.00', shipping_fee: '3.00', tax: 0, discount: 0 };
    const panel = makePanel();
    assert.equal(panel.update(data).state, 'fees_only');
    data.shipping_fee = '5.00';
    assert.equal(panel.update(data).state, 'mismatch');
    assert.equal(data.fixed_amount, '3.00');
});

test('编辑中缺少价格、费用或有效数量时避免展示错误的合计', () => {
    for (const row of [{ quantity: '1' }, { unit_price: '10', quantity: '' }, { unit_price: '2', quantity: '1.5' }]) {
        assert.deepEqual(preview({ items: [row] }), { state: 'incomplete', amount: '—' });
    }
    assert.equal(preview({ tax: '' }).state, 'incomplete');
});
