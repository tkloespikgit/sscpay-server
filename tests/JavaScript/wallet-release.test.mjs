import assert from 'node:assert/strict';
import { webcrypto } from 'node:crypto';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = readFileSync(new URL('../../resources/js/wallet-release.js', import.meta.url), 'utf8')
    .replace("import '../css/wallet-release.css';", '');
const bundle = 'sscpay-wallet-signed-1.2.3.zip';

function page(send) {
    const listeners = {};
    const messages = { wrong_version: 'mismatch', network: 'check release', cancelled: 'cancelled', invalid: 'rejected' };
    const elements = new Map();
    const get = (selector) => {
        if (!elements.has(selector)) elements.set(selector, {
            files: [], setAttribute() {}, classList: { toggle() {} },
            addEventListener(type, handler) { listeners[type] = handler; },
        });
        return elements.get(selector);
    };
    const form = {
        action: '/admin/wallet-release/upload', querySelector: get,
        dataset: { version: '1.2.3', chunk: '4', max: '50', messages: JSON.stringify(messages) },
        addEventListener(type, handler) { listeners[type] = handler; },
    };
    let refreshed = false;
    vm.runInNewContext(source, {
        document: { querySelectorAll: () => [form] }, window: { location: { reload() { refreshed = true; } } },
        FormData: class extends FormData { constructor() { super(); } },
        AbortController, crypto: webcrypto, fetch: send, setTimeout: callback => callback(),
    });
    return {
        select(name) {
            get('input[type=file]').files = [new File(['abcdefghi'], name)];
            listeners.change();
        },
        submit: () => listeners.submit({ preventDefault() {} }),
        cancel: () => listeners.click(),
        status: () => get('[role=status]').textContent,
        refreshed: () => refreshed,
    };
}

test('only the deployed signed bundle may start an upload', async () => {
    let sent = 0;
    const ui = page(() => { sent++; });
    for (const name of ['credentials.zip', 'sscpay-wallet-signed-1.2.2.zip', 'SSCPay-Wallet-1.2.3-darwin-arm64.zip']) {
        ui.select(name);
        await ui.submit();
        assert.equal(ui.status(), 'mismatch');
    }
    assert.equal(sent, 0);
});

test('sends sequential slices and retries only the affected chunk when a response is lost or the publisher is busy', async () => {
    const chunks = [];
    const ids = new Set();
    const ui = page(async (url, { body }) => {
        const offset = Number(body.get('offset'));
        ids.add(body.get('upload'));
        chunks.push([offset, await body.get('chunk').text()]);
        if (chunks.length === 2) throw Error('dropped');
        if (chunks.length === 4) return Response.json({ status: 'busy' }, { status: 409 });
        return Response.json(offset === 8 ? { status: 'published', version: '1.2.3' } : { status: 'uploading', offset: offset + 4 });
    });
    ui.select(bundle);
    await ui.submit();
    assert.deepEqual(chunks, [[0, 'abcd'], [4, 'efgh'], [4, 'efgh'], [8, 'i'], [8, 'i']]);
    assert.equal(ids.size, 1);
    assert.equal(ui.refreshed(), true);
});

test('never replays an uncertain publication or reports a rejected signature as a success', async () => {
    for (const outcome of ['rejected', 'check release']) {
        let calls = 0;
        const ui = page(async () => {
            calls++;
            if (calls < 3) return Response.json({ status: 'uploading', offset: calls * 4 });
            if (outcome === 'check release') throw Error('lost final reply');
            return Response.json({ status: 'invalid' }, { status: 422 });
        });
        ui.select(bundle);
        await ui.submit();
        assert.equal(calls, 3);
        assert.equal(ui.status(), outcome);
        assert.equal(ui.refreshed(), false);
    }
});

test('cancel stops the active request and prevents further chunks', async () => {
    let calls = 0;
    const ui = page(async (url, { signal }) => {
        calls++;
        ui.cancel();
        signal.throwIfAborted();
    });
    ui.select(bundle);
    await ui.submit();
    assert.equal(calls, 1);
    assert.equal(ui.status(), 'cancelled');
    assert.equal(ui.refreshed(), false);
});
