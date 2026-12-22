import assert from 'node:assert/strict';
import test from 'node:test';
import { count, formatBytes, formatDuration } from '../../resources/js/lib/media.js';

test('los tamaños, las duraciones y los recuentos se leen en castellano', () => {
    assert.equal(formatBytes(2_516_582), '2,4 MB');
    assert.equal(formatBytes(20 * 1024 ** 3), '20 GB');
    assert.equal(formatDuration(7), '0:07');
    assert.equal(formatDuration(3725), '1:02:05');
    assert.equal(count(1, 'archivo', 'archivos'), '1 archivo');
    assert.equal(count(0, 'archivo', 'archivos'), '0 archivos');
});
