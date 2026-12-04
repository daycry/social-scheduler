import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { compileScript, parse } from '@vue/compiler-sfc';
import { computed, reactive } from 'vue';
import * as document from '../../resources/js/Studio/document.js';
import * as fontWeights from '../../resources/js/Studio/font-weights.js';
import * as fonts from '../../resources/js/Studio/fonts.js';

const source = readFileSync(new URL('../../resources/js/Components/Studio/Inspector.vue', import.meta.url), 'utf8');

function inspector() {
    const { descriptor } = parse(source);
    const compiled = compileScript(descriptor, { id: 'studio-inspector-test' }).content
        .replace(/^import [\s\S]*? from ['"][^'"]+['"];?\r?$/gm, '').replace('export default', 'return');
    const vars = { computed, ...document, ...fontWeights, ...fonts };
    const component = new Function(...Object.keys(vars), compiled)(...Object.values(vars));
    const patches = [];
    const props = reactive({ selection: [{ type: 'text', fontFamily: 'Arial' }], fonts: [
        { id: '01938900-0000-7000-8000-000000000001', family: 'Atlas', status: 'ready', style: 'normal', weight: 300 },
        { id: '01938900-0000-7000-8000-000000000002', family: 'Atlas', status: 'ready', style: 'normal', weight: 800 },
        { id: '01938900-0000-7000-8000-000000000003', family: 'Atlas', status: 'ready', style: 'normal', weight: 900, archived_at: '2026-12-03' },
        { id: '01938900-0000-7000-8000-000000000004', family: 'Other', status: 'ready', style: 'normal', weight: 400 },
    ] });
    return { props, patches, state: component.setup(props, { expose() {}, emit: (event, patch) => patches.push([event, patch]) }) };
}

test('inspector chooses a private family without pinning a file and starts at its nearest regular weight', () => {
    const { patches, state } = inspector();
    state.chooseFont('family:Atlas');
    assert.deepEqual(patches, [['patch', { font_id: null, fontFamily: 'Atlas', fontWeight: 300 }]]);
});

test('inspector retains the current system weight and uses it to choose the nearest brand weight', () => {
    const { props, patches, state } = inspector();
    props.selection[0] = { type: 'text', fontFamily: 'Arial', fontWeight: 700 };
    state.chooseFont('local:Inter');
    state.chooseFont('family:Atlas');
    assert.deepEqual(patches, [
        ['patch', { font_id: null, fontFamily: 'Inter', fontWeight: 700 }],
        ['patch', { font_id: null, fontFamily: 'Atlas', fontWeight: 800 }],
    ]);
});

test('inspector offers all system weights and only active weights of the selected private family', () => {
    const { props, patches, state } = inspector();
    assert.deepEqual(state.weightChoices?.value, [100, 200, 300, 400, 500, 600, 700, 800, 900]);
    assert.equal(state.weightValue.value, 400);
    props.selection[0] = { type: 'text', fontFamily: 'Atlas', font_id: '01938900-0000-7000-8000-000000000001', fontWeight: 300 };
    assert.deepEqual(state.weightChoices.value, [300, 800]);
    state.chooseWeight('800');
    assert.deepEqual(patches, [['patch', { font_id: null, fontWeight: 800 }]]);
});

test('inspector keeps library weights available for a family shared with the brand', () => {
    const { props, patches, state } = inspector();
    props.fonts.push({ id: '01938900-0000-7000-8000-000000000005', family: 'Inter', status: 'ready', style: 'normal', weight: 700 });
    state.chooseFont('family:Inter');
    assert.deepEqual(patches, [['patch', { font_id: null, fontFamily: 'Inter', fontWeight: 400 }]]);
    props.selection[0] = { type: 'text', fontFamily: 'Inter', fontWeight: 400 };
    assert.deepEqual(state.weightChoices.value, [100, 200, 300, 400, 500, 600, 700, 800, 900]);
});

test('inspector can set and clear the original image masks', () => {
    const { props, patches, state } = inspector();
    props.selection[0] = { type: 'image', width: 64, height: 40 };
    for (const type of ['ellipse', 'rounded_rect', 'none']) state.chooseMask(type);
    assert.deepEqual(patches, [
        ['patch', { mask: { type: 'ellipse' } }],
        ['patch', { mask: { type: 'rounded_rect', radius: 20 } }],
        ['patch', { mask: null }],
    ]);
});

test('inspector emits valid default masks for a video layer', () => {
    const { props, patches, state } = inspector();
    props.selection[0] = { type: 'video', width: 64, height: 40 };
    for (const type of ['path', 'star', 'polygon', 'heart']) state.chooseMask(type);
    assert.deepEqual(patches, [
        ['patch', { mask: { type: 'path', d: 'M0 0 H64 V40 H0 Z' } }],
        ['patch', { mask: { type: 'star', points: 5, innerRadius: 0.5 } }],
        ['patch', { mask: { type: 'polygon', sides: 6 } }],
        ['patch', { mask: { type: 'heart' } }],
    ]);
});

test('inspector changes one perspective axis and can return a layer to flat', () => {
    const { props, patches, state } = inspector();
    props.selection[0] = { type: 'text', perspective: { rotateX: 0, rotateY: -30 } };
    state.patchPerspective('rotateX', '12.5');
    state.patchPerspective('rotateY', '0');
    assert.deepEqual(patches, [
        ['patch', { perspective: { rotateX: 12.5, rotateY: -30 } }],
        ['patch', { perspective: null }],
    ]);
});
