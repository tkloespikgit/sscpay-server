import { test } from 'node:test';
import assert from 'node:assert/strict';
import { chmodSync, linkSync, mkdtempSync, readFileSync, rmSync, statSync, symlinkSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { journalPath } from '../src/core/local-file.js';

test('the private journal survives restart and refuses hard-linked records or redirected recovery files',
    { skip: process.platform === 'win32' }, t => {
        const dir = mkdtempSync(join(tmpdir(), 'sscpay-storage-'));
        t.after(() => rmSync(dir, { recursive: true, force: true }));
        const file = journalPath(dir);
        assert.equal(statSync(file).mode & 0o077, 0);
        writeFileSync(file, 'original');
        assert.equal(readFileSync(journalPath(dir), 'utf8'), 'original');
        chmodSync(dirname(file), 0o755);
        assert.throws(() => journalPath(dir));
        chmodSync(dirname(file), 0o700);
        for (const suffix of ['-wal', '-shm', '-journal']) {
            symlinkSync(file, file + suffix);
            assert.throws(() => journalPath(dir));
            rmSync(file + suffix);
        }
        linkSync(file, join(dir, 'other'));
        assert.throws(() => journalPath(dir));
        assert.equal(readFileSync(file, 'utf8'), 'original');
    });
