import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { ref } from 'vue';

test('la búsqueda agrupa teclas, conserva resultados y descarta la respuesta anterior', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout'] });
    const source = readFileSync(new URL('../../resources/js/Composables/useResourcePage.js', import.meta.url), 'utf8');
    const requests = [];
    const create = new Function(
        'ref',
        'studioRequest',
        source.replace(/^import .*?;$/gm, '').replace('export function', 'return function'),
    )(ref, (_method, url, _body, { signal }) => new Promise((resolve) => requests.push({ url, signal, resolve })));
    let search = 'a';
    const page = create(
        () => '/recursos',
        () => ({ search }),
        { media: [{ id: 'previo' }], next_cursor: 'viejo' },
    );
    assert.equal(typeof page.search, 'function');
    page.search();
    search = 'ab';
    page.search();
    t.mock.timers.tick(250);
    assert.equal(requests.length, 1);
    search = 'abc';
    page.search();
    assert.equal(requests[0].signal.aborted, true);
    assert.equal(page.cursor.value, null);
    assert.deepEqual(page.assets.value, [{ id: 'previo' }]);
    t.mock.timers.tick(250);
    assert.equal(requests[1].url, '/recursos?search=abc');
    requests[1].resolve({ media: [{ id: 'nuevo' }], next_cursor: null });
    await Promise.resolve();
    requests[0].resolve({ media: [], next_cursor: null });
    await Promise.resolve();
    assert.deepEqual(page.assets.value, [{ id: 'nuevo' }]);
});

test('volver al filtro inicial durante el debounce solicita solo una primera página', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout'] });
    const source = readFileSync(new URL('../../resources/js/Composables/useResourcePage.js', import.meta.url), 'utf8');
    const create = new Function(
        'ref',
        'studioRequest',
        source.replace(/^import .*?;$/gm, '').replace('export function', 'return function'),
    )(ref, async (_, url) => {
        urls.push(url);
        return { media: [{ id: 'uno' }], next_cursor: urls.length === 1 ? 'siguiente' : null };
    });
    let text = '';
    const urls = [];
    const page = create(
        () => '/archivos',
        () => ({ search: text }),
        { media: [{ id: 'uno' }, { id: 'dos' }], next_cursor: 'antiguo' },
    );
    text = 'ráfaga';
    page.search();
    text = '';
    page.search();
    t.mock.timers.tick(250);
    await Promise.resolve();
    await Promise.resolve();
    assert.deepEqual(urls, ['/archivos?search=']);
});

test('la selección por intervalo y modificador conserva el orden de incorporación', async () => {
    const helpers = await import('../../resources/js/lib/resourceTree.js');
    assert.equal(typeof helpers.selectResources, 'function');
    const ids = ['a', 'b', 'c', 'd'];
    const pick = (selection, id, modifiers = {}) => helpers.selectResources(selection, ids, id, modifiers);
    let s = pick({ ids: [], anchor: null }, 'd');
    s = pick(s, 'a', { ctrlKey: true });
    s = pick(s, 'c', { shiftKey: true, metaKey: true });
    assert.deepEqual(s.ids, ['d', 'a', 'b', 'c']);
    assert.deepEqual(pick(s, 'a', { metaKey: true }).ids, ['d', 'b', 'c']);
});
