import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const view = readFileSync(new URL('../../resources/views/filament/resources/checkout-link-resource/country-picker.blade.php', import.meta.url), 'utf8');
const state = view.match(/x-data="({[\s\S]*?})"/)[1]
    .replace('$wire.$entangle(@js($getStatePath()))', 'initial')
    .replace('@js($getOptions())', 'groups');
const groups = {
    欧洲: { DE: '德国 · Germany (DE)', FR: '法国 · France (FR)', IT: '意大利 · Italy (IT)' },
    亚洲: { JP: '日本 · Japan (JP)' },
};

function picker(initial = [], options = groups) {
    return vm.runInNewContext(`(${state})`, { initial, groups: options });
}

test('整洲全选保留其他洲，逐项取消后可以补选或整洲移除', () => {
    const field = picker(['JP', 'DE']);
    const europe = Object.keys(groups.欧洲);
    field.setChecked(europe, true);
    assert.deepEqual([...field.selected], ['JP', 'DE', 'FR', 'IT']);
    assert.equal(field.count('欧洲'), 3);

    field.setChecked(['DE'], false);
    field.setChecked(['FR'], false);
    assert.deepEqual([...field.selected], ['JP', 'IT']);
    assert.equal(field.count('欧洲'), 1);

    field.setChecked(europe, true);
    assert.equal(field.selected.length, 4);
    field.setChecked(europe, false);
    assert.deepEqual([...field.selected], ['JP']);
    assert.equal(field.count('欧洲'), 0);
    assert.equal(field.count('亚洲'), 1);
});

test('搜索只改变可见项，仍可全选该洲或单独取消搜索到的国家', () => {
    const field = picker(null);
    assert.equal(field.count('欧洲'), 0);
    for (const term of ['德国', ' Germany ', 'de']) {
        field.search = term;
        assert.deepEqual(Object.keys(field.matching('欧洲')), ['DE']);
        assert.equal(field.hasMatches('亚洲'), false);
    }
    field.setChecked(Object.keys(field.groups.欧洲), true);
    assert.equal(field.count('欧洲'), 3);
    field.setChecked(['DE'], false);
    field.search = '';
    assert.deepEqual([...field.selected], ['FR', 'IT']);
    assert.equal(field.hasMatches('亚洲'), true);
});

test('折叠后显示少数已选或排除的地区，整洲选中和清空时不显示例外', () => {
    const field = picker(['DE', 'JP']);
    assert.equal(field.preview('欧洲').excluded, false);
    assert.deepEqual([...field.preview('欧洲').names], ['德国']);
    assert.equal(field.preview('亚洲'), null);

    field.setChecked(['FR'], true);
    assert.equal(field.preview('欧洲').excluded, true);
    assert.deepEqual([...field.preview('欧洲').names], ['意大利']);

    field.setChecked(['IT'], true);
    assert.equal(field.preview('欧洲'), null);
    field.selection = [];
    assert.equal(field.preview('欧洲'), null);
});

test('选择和排除项都超过三项时只保留计数，英文摘要保留完整国名', () => {
    const field = picker(['DE', 'FR', 'IT', 'AT'], {
        Europe: {
            DE: 'Germany (DE)', FR: 'France (FR)', IT: 'Italy (IT)', AT: 'Austria (AT)',
            IE: 'Ireland (IE)', GB: 'United Kingdom (GB)', ES: 'Spain (ES)', PT: 'Portugal (PT)',
        },
    });
    assert.equal(field.preview('Europe'), null);
    field.setChecked(['IE'], true);
    assert.deepEqual([...field.preview('Europe').names], ['United Kingdom', 'Spain', 'Portugal']);
});
