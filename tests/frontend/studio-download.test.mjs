import assert from 'node:assert/strict';
import { test } from 'node:test';
import { downloadBlob } from '../../resources/js/Studio/download.js';

test('Studio downloads sanitize the filename and revoke the URL after the browser starts the download', t => {
    const calls = [];
    const anchor = { click: () => calls.push('click'), remove: () => calls.push('remove') };
    t.mock.method(URL, 'createObjectURL', () => 'blob:studio');
    const revoke = t.mock.method(URL, 'revokeObjectURL', () => {});
    t.mock.timers.enable({ apis: ['setTimeout'] });
    globalThis.document = {
        createElement: () => anchor,
        body: { append: () => calls.push('append') },
    };
    t.after(() => { delete globalThis.document; });

    downloadBlob(new Blob(['test']), 'Diseño/a:b\n.pdf');

    assert.equal(anchor.download, 'Diseño_a_b_.pdf');
    assert.equal(anchor.href, 'blob:studio');
    assert.deepEqual(calls, ['append', 'click', 'remove']);
    assert.equal(revoke.mock.callCount(), 0);
    t.mock.timers.tick(999);
    assert.equal(revoke.mock.callCount(), 0);
    t.mock.timers.tick(1);
    assert.equal(revoke.mock.callCount(), 1);
    assert.deepEqual(revoke.mock.calls[0].arguments, ['blob:studio']);
});
