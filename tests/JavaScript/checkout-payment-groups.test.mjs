import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const view = readFileSync(new URL('../../resources/views/filament/resources/checkout-link-resource/payment-group-panel.blade.php', import.meta.url), 'utf8');
const state = view.match(/x-data="({[\s\S]*?})"/)[1]
    .replace('$wire.$entangle(@js($getStatePath()))', 'initial')
    .replace('@js($choices)', 'choices')
    .replace('@js($pickerId)', '"group-picker"');

function picker(initial = []) {
    const choices = [
        { id: 4, name: 'PayPal', key: 'standard' },
        { id: 8, name: '信用卡', key: 'card_usd' },
        { id: 12, name: 'USDT', key: 'crypto' },
    ];
    const panel = vm.runInNewContext(`(${state})`, { initial, choices });
    panel.$dispatch = () => {};
    return panel;
}

test('先选再搜，完成后只添加可用组，按选择顺序保留一个默认组', () => {
    const panel = picker(null);
    panel.openPicker();
    panel.search = ' 信用 ';
    assert.deepEqual(panel.matches.map(group => group.id), [8]);
    panel.pending = ['8'];
    panel.search = ' STANDARD ';
    assert.deepEqual(panel.matches.map(group => group.id), [4]);
    panel.pending.push('4', 8, '99');
    assert.equal(panel.rows.length, 0);

    panel.addPending();

    assert.deepEqual(Array.from(panel.rows, row => ({ ...row })), [
        { id: 8, is_default: true },
        { id: 4, is_default: false },
    ]);
    panel.openPicker();
    assert.deepEqual(panel.matches.map(group => group.id), [12]);
});

test('取消待选项后再次打开，原有选择和默认组不变', () => {
    const original = [{ id: 4, is_default: true }];
    const panel = picker(original);
    panel.openPicker();
    panel.pending.push('8');
    panel.search = 'card';

    panel.openPicker();

    assert.equal(panel.pending.length, 0);
    assert.equal(panel.search, '');
    assert.deepEqual(panel.selection, original);
});

test('切换默认组、移除旧默认组、清空再添加后始终只保留一个默认组', () => {
    const panel = picker([{ id: 4, is_default: true }]);
    panel.pending = [8, 12];
    panel.addPending();
    assert.equal(panel.isDefault(4), true);
    assert.equal(panel.isDefault(8), false);

    panel.makeDefault(8);
    assert.equal(panel.isDefault(4), false);
    assert.equal(panel.isDefault(8), true);
    panel.remove(8);
    assert.equal(panel.isDefault(4), true);
    assert.equal(panel.isDefault(12), false);
    panel.remove(4);
    panel.remove(12);
    assert.equal(panel.rows.length, 0);
    panel.pending = [12];
    panel.addPending();
    assert.equal(panel.isDefault(12), true);
});
