import { test } from 'node:test';
import assert from 'node:assert/strict';
import { LinuxSession } from '../src/linux-session.js';

const output = ['Id=4', 'Class=user', 'User=1001', 'Type=wayland', 'Remote=no', 'Active=yes',
    'State=active', 'LockedHint=no', 'Seat=seat0'].join('\n');

test('the local Linux desktop must be active, unlocked and bound to this user and session', () => {
    let answer = output;
    const guard = new LinuxSession(1001, () => answer);
    assert.ok(guard.active());
    for (const [from, to] of [['LockedHint=no', 'LockedHint=yes'], ['Active=yes', 'Active=no'], ['Id=4', 'Id=5'],
        ['Remote=no', 'Remote=yes'], ['Class=user', 'Class=greeter'], ['Type=wayland', 'Type=tty'],
        ['User=1001', 'User=1002'], ['State=active', 'State=closing'], ['\nSeat=seat0', ''], ['LockedHint=no\n', '']] as const) {
        answer = output.replace(from, to);
        assert.equal(guard.active(), false, to);
        assert.equal(guard.active(true), to === 'LockedHint=yes', to);
    }
    answer = output.replace('wayland', 'x11');
    assert.ok(guard.active());
    assert.equal(new LinuxSession(0, () => output.replace('1001', '0')).active(), false);
});

test('unattended checks accept a locked local session without unlocking manual transfers or trusting another seat', () => {
    let answer = output.replace('LockedHint=no', 'LockedHint=yes');
    const guard = new LinuxSession(1001, () => answer);
    assert.ok(guard.active(true));
    assert.equal(guard.active(), false);
    answer = answer.replace('Id=4', 'Id=9');
    assert.equal(guard.active(true), false);
    answer = output.replace('seat0', 'seat1');
    assert.equal(guard.active(true), false);
    answer = output.replace('LockedHint=no', 'LockedHint=unknown');
    assert.equal(guard.active(true), false);
    answer = output;
    assert.ok(guard.active());
});

test('missing logind, timeout, ambiguous and incomplete state cannot authorize a transfer', () => {
    assert.equal(new LinuxSession(1001, () => { throw new Error('timeout'); }).active(), false);
    for (const reply of ['', 'LockedHint=no', output + '\nLockedHint=no', output + '\nId=6']) {
        assert.equal(new LinuxSession(1001, () => reply).active(), false);
        assert.equal(new LinuxSession(1001, () => reply).active(true), false);
    }
});
