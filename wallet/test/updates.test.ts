import assert from 'node:assert/strict';
import test from 'node:test';
import type { UpdateStatus } from '../src/contracts.js';
import type { UpdateDevice, UpdateMetadata } from '../src/core/update-download.js';
import { WalletUpdates } from '../src/core/updates.js';
import { SyncStore } from '../src/core/sync-store.js';

function fixture() {
    const status: UpdateStatus[] = [];
    const calls: string[] = [];
    const device = { origin: 'https://site.example.test', key: 'LOCAL-KEY', token: 'LOCAL-TOKEN' };
    const release: UpdateMetadata = { version: '1.0.1', platform: 'linux-x64', sha256: 'abc', file: 'archive',
        manifest: 'signed', signature: 'signature', bytes: 128 };
    const options = { approved: false, valid: true, ready: true, remaining: 0, devices: [device] as UpdateDevice[],
        failLaunch: false, invalidate: false, cancelWhileWaiting: false, cancelWhilePreparing: false, source: device.origin };
    const updates: WalletUpdates = new WalletUpdates({
        async check(current) {
            calls.push('check-' + current.origin);
            if (options.source === current.origin) return release;
        },
        async clean() { calls.push('clean'); },
        async download(_, data, __, progress) {
            calls.push('download');
            progress?.(64, 128);
            return { ...data, path: 'PRIVATE-PATH' };
        },
        async verify() {
            calls.push('verify');
            if (!options.valid) throw new Error(device.token);
        },
    }, {
        async *devices() { yield* options.devices; },
        publish(state) { status.push(state); },
        async confirm() { calls.push('confirm'); return options.approved; },
        canInstall() { return options.ready; },
        pending() { return options.remaining-- > 0; },
        async prepare() {
            calls.push('prepare');
            if (options.invalidate) options.remaining = 1;
            if (options.cancelWhilePreparing) updates.cancel();
            return {
                launch() {
                    if (options.failLaunch) throw new Error('installer failed');
                    calls.push('launch');
                },
                cancel() { calls.push('discard'); },
            };
        },
        mark(version) { calls.push('mark-' + version); },
        clear() { calls.push('clear'); },
        quit() { calls.push('quit'); },
    }, async () => {
        calls.push('wait');
        if (options.cancelWhileWaiting) updates.cancel();
    });
    return { updates, options, calls, release, status, device };
}

test('periodic check downloads in the background and waits for both the install button and native consent', async () => {
    const { updates, calls, options, status, device } = fixture();
    updates.start('1.0.0');
    await new Promise(resolve => setImmediate(resolve));
    updates.poll();
    assert.deepEqual(calls, ['check-' + device.origin, 'clean', 'download']);
    assert.equal(updates.status.phase, 'ready');
    assert.ok(status.some(s => s.percent === 50));
    assert.equal((await updates.command('later')).phase, 'later');
    assert.equal((await updates.command('show')).phase, 'ready');
    await updates.command('install');
    assert.deepEqual(calls.slice(3), ['confirm']);
    options.approved = true;
    options.remaining = 2;
    await Promise.all([updates.command('install'), updates.command('install')]);
    assert.deepEqual(calls.slice(4), ['confirm', 'wait', 'wait', 'verify', 'check-' + device.origin,
        'prepare', 'mark-1.0.1', 'launch', 'quit']);
    assert.doesNotMatch(JSON.stringify(status), /PRIVATE-PATH|LOCAL-|signature|https:/);
});

test('first-time pairing, missing sites and deferred reminders never grant permission to install', async t => {
    t.mock.timers.enable({ apis: ['Date'], now: Date.UTC(2026, 11, 23) });
    const { updates, calls, options, device } = fixture();
    options.devices = [];
    assert.equal((await updates.command('check')).phase, 'unpaired');
    assert.equal(calls.length, 0);
    options.devices = [{ ...device, origin: 'https://empty.example.test' }, device];
    await updates.command('check');
    assert.equal(calls.at(-1), 'download');
    await updates.command('later');
    t.mock.timers.tick(6 * 3600000);
    updates.poll();
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(updates.status.phase, 'ready');
    assert.equal(calls.filter(c => c === 'download').length, 2);
    options.approved = true;
    options.source = options.devices[0]!.origin;
    assert.equal((await updates.command('install')).reason, 'changed');
    assert.ok(!calls.includes('prepare'));
});

test('busy wallet, revoked device, changed release and tampered cache all fail closed before launch', async () => {
    for (const cause of ['busy', 'revoked', 'changed', 'tamper', 'race', 'helper']) {
        const { updates, calls, options, release } = fixture();
        await updates.command('check');
        options.approved = true;
        if (cause === 'busy') options.ready = false;
        if (cause === 'revoked') options.devices = [];
        if (cause === 'changed') release.manifest = 'other';
        if (cause === 'tamper') options.valid = false;
        if (cause === 'race') options.invalidate = true;
        if (cause === 'helper') options.failLaunch = true;
        const status = await updates.command('install');
        assert.equal(status.phase, cause === 'busy' ? 'ready' : 'failed');
        assert.ok(!calls.includes('launch') && !calls.includes('quit'), cause);
        assert.equal(calls.includes('discard'), ['race', 'helper'].includes(cause));
        assert.doesNotMatch(JSON.stringify(status), /LOCAL-TOKEN/);
    }
});

test('cancelling during settlement or preparation never leaves an installer armed and requires fresh approval', async () => {
    for (const waiting of [true, false]) {
        const { updates, calls, options } = fixture();
        options.approved = true;
        options.remaining = 1;
        options.cancelWhileWaiting = waiting;
        options.cancelWhilePreparing = !waiting;
        await updates.command('check');
        await updates.command('install');
        assert.equal(updates.status.phase, 'ready');
        assert.equal(calls.includes('discard'), !waiting);
        assert.ok(!calls.includes('launch'));
        options.approved = false;
        await updates.command('install');
        assert.equal(calls.at(-1), 'confirm');
    }
});

test('settlement timeout resumes ordinary scheduling without triggering an install', async t => {
    const { updates, calls, options } = fixture();
    options.remaining = 3;
    options.approved = true;
    let now = 0;
    t.mock.method(performance, 'now', () => now += 16 * 60000);
    await updates.command('check');
    assert.equal((await updates.command('install')).reason, 'pending');
    assert.equal(updates.draining, false);
    assert.ok(!calls.includes('prepare'));
});

test('the restart marker is informational, consumed once and never grants permission to relaunch', t => {
    const store = new SyncStore(':memory:');
    t.after(() => store.close());
    for (const expected of ['1.0.0', '1.0.1']) {
        const { updates, calls } = fixture();
        store.markUpdate(expected);
        updates.start('1.0.0', store.takeUpdate());
        assert.equal(store.takeUpdate(), undefined);
        assert.equal(updates.status.phase, expected === '1.0.0' ? 'updated' : 'incomplete');
        assert.deepEqual(calls, []);
    }
});
