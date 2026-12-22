import assert from 'node:assert/strict';
import test from 'node:test';
import { groupBy } from '../../resources/js/lib/groupBy.js';

test('agrupa leyendo cada elemento una sola vez y conserva el orden', () => {
    const items = [{ id: 1, day: 'b' }, { id: 2, day: 'a' }, { id: 3, day: 'b' }];
    let reads = 0;
    const groups = groupBy(items, item => { reads++; return item.day; });
    assert.equal(reads, items.length);
    assert.deepEqual([...groups], [['b', [items[0], items[2]]], ['a', [items[1]]]]);
    assert.equal(groups.get('sin elementos'), undefined);
});
