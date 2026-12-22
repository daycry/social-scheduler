import test from 'node:test';
import assert from 'node:assert/strict';
import { blankDocument, cloneDocument, duplicatePage, findPage, newElement, selectPages, validateDocument, StudioDocumentError, shadowLayers, withShadowLayer, addShadowLayer, removeShadowLayer, withGradientType } from '../../resources/js/Studio/document.js';

test('document model references require UUID strings in visual media, fonts, charts and audio', () => {
    const document = blankDocument();
    const uuid = '01938900-0000-7000-8000-000000000001';
    document.schema_version = 2;
    document.timeline = {
        fps: 30,
        audio_tracks: [{ id: 'music', asset_id: uuid, start: 0, duration: 1 }],
        captions: { style: { font_id: uuid }, cues: [] },
    };
    document.pages[0].elements = [
        newElement('image', { asset_id: uuid }),
        newElement('text', { font_id: uuid }),
        newElement('chart', {
            chart: {
                binding: { dataset: { id: uuid, revision: 1, sha256: 'a'.repeat(64) }, category_column: 'category', series_columns: ['value'] },
                style: { font_id: uuid },
            },
        }),
    ];
    const paths = [
        'pages.0.elements.0.asset_id',
        'pages.0.elements.1.font_id',
        'pages.0.elements.2.chart.binding.dataset.id',
        'pages.0.elements.2.chart.style.font_id',
        'timeline.audio_tracks.0.asset_id',
        'timeline.captions.style.font_id',
    ];
    const validated = validateDocument(document);
    for (const path of paths) {
        const keys = path.split('.');
        assert.equal(keys.reduce((value, key) => value[key], validated), uuid);
        const invalid = structuredClone(document);
        const field = keys.pop();
        keys.reduce((value, key) => value[key], invalid)[field] = 123;
        assert.throws(() => validateDocument(invalid), /UUID/);
    }
});

test('line and path defaults are visible strokes while explicit styles remain unchanged', () => {
    for (const type of ['line', 'path']) {
        const element = newElement(type);
        assert.match(element.stroke, /^#[0-9a-f]{6}$/i);
        assert.ok(element.strokeWidth > 0);
        assert.equal(element.fill, '#00000000');
        const custom = newElement(type, { fill: '#ff0000', stroke: '', strokeWidth: 0 });
        assert.equal(custom.fill, '#ff0000');
        assert.equal(custom.stroke, '');
        assert.equal(custom.strokeWidth, 0);
        const document = blankDocument();
        document.pages[0].elements.push({ id: `default_${type}`, type, ...(type === 'path' ? { path: element.path } : {}) });
        assert.equal(validateDocument(document).pages[0].elements[0].stroke, element.stroke);
        assert.equal(validateDocument(document).pages[0].elements[0].strokeWidth, element.strokeWidth);
    }
});

test('blank document uses requested dimensions and independent page identities', () => {
    const first = blankDocument(1080, 1920);
    const second = blankDocument(1080, 1920);
    assert.equal(first.schema_version, 1);
    assert.equal(first.width, 1080);
    assert.equal(first.height, 1920);
    assert.equal(first.pages.length, 1);
    assert.deepEqual(first.pages[0].elements, []);
    assert.notEqual(first.pages[0].id, second.pages[0].id);
    assert.deepEqual(validateDocument(first), first);
});

test('clone and duplicate page replace every nested id without sharing mutable state', () => {
    const doc = blankDocument();
    const group = newElement('group', { elements: [newElement('text', { text: 'Árbol 👩‍🚀' })] });
    doc.pages[0].elements.push(group);
    const cloned = cloneDocument(doc, { newIds: true });
    const copy = duplicatePage(doc.pages[0]);
    assert.notEqual(cloned.pages[0].id, doc.pages[0].id);
    assert.notEqual(cloned.pages[0].elements[0].elements[0].id, group.elements[0].id);
    assert.notEqual(copy.elements[0].id, group.id);
    cloned.pages[0].elements[0].elements[0].text = 'Otro';
    assert.equal(group.elements[0].text, 'Árbol 👩‍🚀');
});

test('page selection preserves explicit order and rejects absent or repeated ids', () => {
    const doc = blankDocument();
    doc.pages.push(duplicatePage(doc.pages[0]));
    const ids = doc.pages.map(p => p.id);
    assert.deepEqual(selectPages(doc, [...ids].reverse()).map(p => p.id), [...ids].reverse());
    assert.equal(findPage(doc, ids[0]).id, ids[0]);
    assert.throws(() => selectPages(doc, ['missing']), StudioDocumentError);
    assert.throws(() => selectPages(doc, [ids[0], ids[0]]), StudioDocumentError);
});

test('validator rejects nonfinite geometry, duplicate ids, external image URLs and excessive nesting', () => {
    for (const modify of [
        d => { d.width = 9000; },
        d => { d.pages[0].elements = [newElement('rect', { x: Infinity })]; },
        d => { const e = newElement('rect'); d.pages[0].elements = [e, structuredClone(e)]; },
        d => { d.pages[0].elements = [newElement('image', { asset_id: '01938900-0000-7000-8000-000000000001', src: 'https://untrusted.invalid/image.png' })]; },
        d => { let e = newElement('rect'); for (let i = 0; i < 10; i++) e = newElement('group', { elements: [e] }); d.pages[0].elements = [e]; },
    ]) {
        const doc = blankDocument();
        modify(doc);
        assert.throws(() => validateDocument(doc), StudioDocumentError);
    }
});

test('validation preserves gradients, filters, affine transforms and vector paths', () => {
    const doc = blankDocument();
    doc.pages[0].background = { type: 'linear', angle: 45, stops: [{ offset: 0, color: '#ffffff' }, { offset: 1, color: '#7c3aed' }] };
    doc.pages[0].elements = [newElement('image', { asset_id: '01938900-0000-7000-8000-000000000019', skewX: 12, filters: { brightness: 0.2, saturation: -0.4, grayscale: true } }), newElement('path', { path: [['M', 0, 0], ['Q', 25, 10, 50, 50], ['Z']] })];
    const result = validateDocument(doc);
    assert.deepEqual(result.pages[0].background, doc.pages[0].background);
    assert.equal(result.pages[0].elements[0].filters.saturation, -0.4);
    assert.equal(result.pages[0].elements[0].skewX, 12);
    assert.deepEqual(result.pages[0].elements[1].path, doc.pages[0].elements[1].path);
});

test('server-valid shadow offsets and ten thousand vector commands can reopen in the editor', () => {
    const document = blankDocument();
    document.pages[0].elements.push(newElement('rect', { shadow: { color: '#00000080', blur: 500, offsetX: 2000, offsetY: -2000 } }));
    document.pages[0].elements.push(newElement('path', { path: Array.from({ length: 10000 }, (_, i) => ['L', i, i]) }));
    assert.equal(validateDocument(document).pages[0].elements[0].shadow.offsetX, 2000);
    assert.equal(validateDocument(document).pages[0].elements[1].path.length, 10000);
});

test('radial gradients default their geometry and reject values outside the server contract', () => {
    const stops = [{ offset: 0, color: '#00c9a755' }, { offset: 1, color: '#04060f' }];
    const document = blankDocument();
    document.pages[0].background = { type: 'radial', stops };
    document.pages[0].elements = [newElement('rect', { fill: { type: 'radial', cx: 0.25, cy: 1, r: 2, stops } })];
    const result = validateDocument(document);
    assert.deepEqual(result.pages[0].background, { type: 'radial', cx: 0.5, cy: 0.5, r: 0.5, stops });
    assert.deepEqual(result.pages[0].elements[0].fill, { type: 'radial', cx: 0.25, cy: 1, r: 2, stops });
    for (const fill of [{ type: 'radial', cx: 1.5, stops }, { type: 'radial', r: 0, stops }, { type: 'radial', angle: 45, stops }, { type: 'linear', r: 0.5, stops }, { type: 'conic', stops }]) {
        document.pages[0].elements[0].fill = fill;
        assert.throws(() => validateDocument(document), StudioDocumentError, JSON.stringify(fill));
    }
});

test('a shadow is one object or a list of up to four stacked shadows', () => {
    const glow = { color: '#00ff88cc', blur: 24, offsetX: 0, offsetY: 0 };
    const document = blankDocument();
    document.pages[0].elements = [newElement('rect', { shadow: [glow, { color: '#00ff8866', blur: 80 }] }), newElement('rect', { shadow: glow })];
    const [stacked, single] = validateDocument(document).pages[0].elements;
    assert.deepEqual(stacked.shadow, [glow, { color: '#00ff8866', blur: 80, offsetX: 0, offsetY: 0 }]);
    assert.deepEqual(single.shadow, glow);
    for (const shadow of [[], Array(5).fill(glow), [glow, { color: 'red' }]]) {
        document.pages[0].elements[0].shadow = shadow;
        assert.throws(() => validateDocument(document), StudioDocumentError);
    }
});

test('inspector shadow edits keep the stored shape and the four-layer limit', () => {
    const one = { color: '#00ff88', blur: 20, offsetX: 0, offsetY: 0 };
    assert.deepEqual(shadowLayers(null), []);
    assert.deepEqual(shadowLayers(one), [one]);
    assert.deepEqual(withShadowLayer(one, 0, { blur: 30 }), { ...one, blur: 30 });
    const two = addShadowLayer(one);
    assert.equal(two.length, 2);
    assert.deepEqual(two[0], one);
    assert.deepEqual(withShadowLayer(two, 1, { color: '#ff2d9b' })[1].color, '#ff2d9b');
    assert.deepEqual(withShadowLayer(two, 1, { color: '#ff2d9b' })[0], one);
    let four = two;
    for (let i = 0; i < 5; i++) four = addShadowLayer(four);
    assert.equal(four.length, 4);
    assert.deepEqual(removeShadowLayer(two, 1), one);
    assert.equal(removeShadowLayer(four, 0).length, 3);
});

test('switching gradient type keeps the colour stops', () => {
    const stops = [{ offset: 0, color: '#00c9a7' }, { offset: 1, color: '#04060f' }];
    assert.deepEqual(withGradientType({ type: 'linear', angle: 90, stops }, 'radial'), { type: 'radial', cx: 0.5, cy: 0.5, r: 0.5, stops });
    assert.deepEqual(withGradientType({ type: 'radial', cx: 0.2, cy: 0.2, r: 1, stops }, 'linear'), { type: 'linear', angle: 45, stops });
    const same = { type: 'radial', cx: 0.2, cy: 0.2, r: 1, stops };
    assert.deepEqual(withGradientType(same, 'radial'), same);
});

test('a minimally trimmed short video shares the server end validation', () => {
    const document = blankDocument();
    document.pages[0].elements.push(newElement('video', { asset_id: '01938900-0000-7000-8000-000000000001', trimStart: 2, trimEnd: 2.0001 }));
    assert.equal(validateDocument(document).pages[0].elements[0].trimEnd, 2.0001);
});

test('text limits count Unicode code points like the server rather than UTF-16 code units', () => {
    const document = blankDocument();
    document.pages[0].elements.push(newElement('text', { text: '🌿'.repeat(10000) }));
    assert.equal(validateDocument(document).pages[0].elements[0].text, '🌿'.repeat(10000));
    document.pages[0].elements[0].text += '🌿';
    assert.throws(() => validateDocument(document), StudioDocumentError);
});

test('el documento conserva el último kit aplicado y rechaza uno mal formado, en las dos versiones', () => {
    const kit = { palette: ['#000000', '#FFFFFF'], roles: ['#ffffff', '#f97316', '#000000', '#f97316'], deduced: true };
    const timeline = { fps: 30, audio_tracks: [] };
    for (const version of [{}, { schema_version: 2, timeline }]) {
        const document = { ...blankDocument(), ...version };
        assert.equal(Object.hasOwn(validateDocument(document), 'kit'), false);
        assert.deepEqual(validateDocument({ ...document, kit }).kit, kit);
        for (const change of [{ palette: [] }, { palette: ['rojo'] }, { palette: Array(51).fill('#000000') }, { roles: ['#000000'] }, { deduced: 1 }, { deduced: undefined }, { otro: true }]) {
            assert.throws(() => validateDocument({ ...document, kit: { ...kit, ...change } }), StudioDocumentError);
        }
        for (const invalid of [null, 'kit', []]) assert.throws(() => validateDocument({ ...document, kit: invalid }), StudioDocumentError);
    }
});
