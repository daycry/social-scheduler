import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { compileScript, compileTemplate, parse } from '@vue/compiler-sfc';
import * as Vue from 'vue';
import { ANIMATION_DEFAULT_EASING, ANIMATION_LIMITS } from '../../resources/js/Studio/object-animation.js';
import presets from '../../resources/js/Studio/format-presets.json' with { type: 'json' };
import { STUDIO_RESIZE_MODES } from '../../resources/js/Studio/resize-modes.js';

function compile(component) {
    const source = readFileSync(new URL(`../../resources/js/Components/${component}.vue`, import.meta.url), 'utf8');
    const { descriptor } = parse(source);
    const script = descriptor.scriptSetup
        ? compileScript(descriptor, { id: component, inlineTemplate: true })
        : compileTemplate({ id: component, filename: `${component}.vue`, source: descriptor.template.content });
    assert.deepEqual(script.errors ?? [], []);
    const code = (script.content ?? script.code)
        .replace(/^import\s+\{([^}]+)\}\s+from ['"]([^'"]+)['"];?\r?$/gm,
            (_, names, module) => `const {${names.replace(/\bas\b/g, ':')}} = ${module === 'vue' ? 'vue' : 'imports'};`)
        .replace(/^import (\w+) from ['"][^'"]+['"];?\r?$/gm, (_, name) => `const ${name} = imports.${name};`)
        .replace('export default', 'return')
        .replace('export function render', 'function render');
    return new Function('vue', 'imports', 'document', 'Node', 'HTMLElement',
        code + (descriptor.scriptSetup ? '' : '\nreturn { render };'));
}

function mount(t, component, props, slots, imports) {
    const document = new EventTarget();
    class HostNode extends EventTarget {
        constructor(tag, text) {
            super();
            this.tag = tag;
            this.text = text;
            this.children = [];
            this.props = {};
            this.style = {};
            this.ownerDocument = document;
        }

        focus() {
            document.activeElement = this;
        }

        contains(other) {
            return elements(this).includes(other);
        }

        querySelector() {
            return elements(this).find(child => child.tag === 'button');
        }

        get options() {
            return this.children.filter(child => child.tag === 'option');
        }
    }
    const create = (tag, text) => Vue.markRaw(new HostNode(tag, text));
    const root = create('root');
    document.activeElement = null;
    const renderer = Vue.createRenderer({
        createElement: create,
        createText: value => create('text', value),
        createComment: value => create('comment', value),
        setText: (n, value) => { n.text = value; },
        setElementText: (n, value) => { n.text = value; n.children = []; },
        parentNode: n => n.parent,
        nextSibling: n => n.parent?.children[n.parent.children.indexOf(n) + 1],
        insert(n, parent, anchor) {
            if (n.parent) n.parent.children.splice(n.parent.children.indexOf(n), 1);
            const at = parent.children.indexOf(anchor);
            parent.children.splice(at < 0 ? parent.children.length : at, 0, n);
            n.parent = parent;
        },
        remove(n) {
            if (n.parent) n.parent.children.splice(n.parent.children.indexOf(n), 1);
            n.parent = null;
        },
        patchProp(n, key, prev, value) {
            n.props[key] = key.startsWith('on') && Array.isArray(value)
                ? event => value.forEach(listener => listener(event))
                : value;
        },
    });
    const route = () => '/studio';
    const vue = { ...Vue, Transition: (_, { slots }) => slots.default() };
    const instantiate = (name, dependencies) => compile(name)(vue, dependencies, document, HostNode, HostNode);
    const app = renderer.createApp({ render: () => Vue.h(instantiate(component, imports?.(instantiate)), props, slots) });
    app.config.globalProperties.route = route;
    app.mount(root);
    t.after(() => app.unmount());

    const find = predicate => elements(root).find(predicate);
    return { document, root, find };
}

function elements(node) {
    return [node, ...node.children.flatMap(elements)];
}

function textContent(node) {
    return (node.text ?? '') + node.children.map(textContent).join('');
}

test('object slide labels distinguish the direction of motion from the entrance origin', (t) => {
    const { find } = mount(t, 'Studio/ObjectAnimationFields', {}, {}, () => ({ ANIMATION_DEFAULT_EASING, ANIMATION_LIMITS }));
    for (const [direction, movement, origin] of [
        ['up', 'arriba', 'abajo'], ['down', 'abajo', 'arriba'],
        ['left', 'la izquierda', 'la derecha'], ['right', 'la derecha', 'la izquierda'],
    ]) {
        const option = (phase) => elements(find(node => node.props['data-testid'] === `animation-${phase}-type`))
            .find(node => node.tag === 'option' && node.props.value === `slide_${direction}`);
        assert.equal(textContent(option('in')), `Deslizar hacia ${movement} (entra desde ${origin})`);
        assert.equal(textContent(option('out')), `Deslizar hacia ${movement}`);
    }
});

const passthroughDialog = (_, { slots }) => slots.default();

test('batch export keeps the default sizes selected and excludes another preset of the same size', (t) => {
    const { find } = mount(t, 'Studio/BatchExportDialog', { document: { pages: [{ id: 'one' }] } }, {}, () => ({
        presets,
        STUDIO_RESIZE_MODES,
        StudioDialog: passthroughDialog,
        createStudioExportClient: () => ({}),
        createExportMonitor: () => ({ stop() {} }),
    }));
    const checkbox = key => find(node => node.props.type === 'checkbox' && node.props.value === key);
    assert.deepEqual(
        ['instagram_square', 'instagram_feed', 'instagram_story'].map(key => Boolean(checkbox(key).checked)),
        [true, true, true],
    );
    assert.equal(checkbox('instagram_reel').props.disabled, true);
    assert.equal(checkbox('instagram_carousel').props.disabled, true);
    assert.equal(checkbox('x_post').props.disabled, false);
});

test('variants respect the server limit when there are more than twelve presets', async (t) => {
    const { find } = mount(t, 'Studio/VariantsDialog', { modelValue: true }, {}, () => ({
        presets, STUDIO_RESIZE_MODES, StudioDialog: passthroughDialog,
    }));
    for (const preset of presets.slice(0, 12)) {
        const checkbox = find(node => node.tag === 'input' && node.props.value === preset.key);
        assert.ok(Array.isArray(checkbox._modelValue), `mounted checkbox ${preset.key}`);
        checkbox.value = preset.key;
        checkbox.checked = true;
        checkbox.dispatchEvent(new Event('change'));
        await Vue.nextTick();
    }
    const extra = find(node => node.props.value === presets[12].key);
    assert.equal(extra.props.disabled, true);
    assert.equal(find(node => node.props.value === presets[0].key).props.disabled, false);
});

test('the preset picker writes both dimensions and offers every format key', (t) => {
    const sizes = [];
    const { find } = mount(t, 'Studio/FormatPresetSelect', {
        width: 1100, height: 1900,
        'onUpdate:width': value => sizes.push(value), 'onUpdate:height': value => sizes.push(value),
    }, {}, () => ({ presets }));
    const select = find(node => node.tag === 'select');
    assert.deepEqual(select.children.filter(node => node.tag === 'option').map(node => node.props.value), ['', ...presets.map(preset => preset.key)]);
    select.props.onChange({ target: { value: 'instagram_reel' } });
    assert.deepEqual(sizes, [1080, 1920]);
});

test('dropdown dismisses an outside pointer click without a viewport overlay or background action', async (t) => {
    const { root, document, find } = mount(t, 'Dropdown', {}, {
        trigger: ({ open }) => Vue.h('button', { 'aria-expanded': open }, 'Abrir'),
        content: () => Vue.h('button', {}, 'Destino'),
    });
    const trigger = find(n => n.props['aria-expanded'] === false);
    const boundary = trigger.parent.parent;
    trigger.parent.props.onClick();
    await Vue.nextTick();
    assert.equal(trigger.props['aria-expanded'], true);
    assert.equal(elements(root).some(n => n.props.class?.includes('fixed inset-0')), false, 'there is no full-screen overlay');

    const inside = Object.assign(new Event('click', { cancelable: true }), {
        detail: 1,
        composedPath: () => [trigger, trigger.parent, boundary],
    });
    assert.equal(document.dispatchEvent(inside), true);
    assert.equal(trigger.props['aria-expanded'], true);

    for (const type of ['pointerdown', 'click']) {
        const outside = Object.assign(new Event(type, { cancelable: true }), {
            detail: 1,
            composedPath: () => [],
        });
        assert.equal(document.dispatchEvent(outside), false, `${type} is consumed on dismiss`);
    }
    await Vue.nextTick();
    assert.equal(trigger.props['aria-expanded'], false);

    trigger.parent.props.onClick();
    await Vue.nextTick();
    const middleClick = Object.assign(new Event('auxclick', { cancelable: true }), {
        button: 1,
        detail: 0,
        composedPath: () => [],
    });
    assert.equal(document.dispatchEvent(middleClick), false, 'middle click cannot open the background link');
    await Vue.nextTick();
    assert.equal(trigger.props['aria-expanded'], false);
});

test('dropdown restores the trigger on Escape and follows keyboard focus outside', async (t) => {
    const { document, find } = mount(t, 'Dropdown', {}, {
        trigger: ({ open }) => Vue.h('button', { 'aria-expanded': open }, 'Abrir'),
        content: () => Vue.h('button', {}, 'Destino'),
    });
    const trigger = find(n => n.props['aria-expanded'] === false);
    const boundary = trigger.parent.parent;
    const destination = find(n => n.tag === 'button' && textContent(n) === 'Destino');
    trigger.parent.props.onClick();
    await Vue.nextTick();
    destination.focus();

    const escape = Object.assign(new Event('keydown', { cancelable: true }), { key: 'Escape' });
    document.dispatchEvent(escape);
    await Vue.nextTick();
    assert.equal(trigger.props['aria-expanded'], false);
    assert.equal(document.activeElement === trigger, true, 'Escape returns focus to the trigger');

    trigger.parent.props.onClick();
    await Vue.nextTick();
    assert.equal(typeof boundary.props.onFocusout, 'function', 'the menu closes when tabbing out');
    boundary.props.onFocusout({ relatedTarget: new destination.constructor('button') });
    await Vue.nextTick();
    assert.equal(trigger.props['aria-expanded'], false);
});

test('audio controls use native labels and group a selected track’s editable fields', (t) => {
    const { find } = mount(t, 'Studio/AudioTrackPanel', {
        tracks: [{ id: 'music', asset_id: 1, start: 0, duration: 12, playbackRate: 1, trimStart: 0, volume: 0.8 }],
        assets: [{ id: 1, name: 'Música', duration: 12 }],
        duration: 12, fps: 30, time: 0, selectedId: 'music', disabled: true,
    });
    const group = find(n => n.tag === 'fieldset');
    assert.ok(group, 'the selected audio settings are grouped with a native fieldset');
    assert.equal(group.props.disabled, true);
    assert.match(textContent(group.children[0]), /Controles de audio: Música/);
    for (const label of elements(group).filter(n => n.tag === 'label')) {
        const input = elements(label).find(n => n.tag === 'input');
        assert.ok(textContent(label).trim(), 'the native wrapping label supplies the accessible name');
        assert.equal(input.props['aria-label'], undefined);
        assert.equal(input.props.class?.includes('field') ?? false, input.props.type === 'number');
    }
});

test('the editor publish action uses the common button and keeps its native behavior', async (t) => {
    let published = 0;
    const { find } = mount(t, 'Studio/EditorToolbar', {
        name: 'Diseño', brand: { id: 1 }, status: 'Guardado', revision: 1, active: true,
        isOwner: true, ready: true, publishPending: true, onPublish: () => { published++; },
    }, undefined, instantiate => ({
        Icon: () => Vue.h('span'),
        Link: () => Vue.h('a'),
        PrimaryButton: instantiate('PrimaryButton'),
    }));
    const button = find(n => n.tag === 'button' && textContent(n) === 'Usar en publicación');
    assert.ok(button, 'the primary action renders a native button');
    for (const name of ['Deshacer', 'Rehacer']) {
        const history = find(n => n.tag === 'button' && n.props['aria-label'] === name);
        assert.equal(history.props.class, 'btn-tool text-sm');
    }
    assert.match(button.props.class, /\bbtn-primary\b/);
    assert.equal(button.props.type, 'button');
    assert.equal(button.props['aria-busy'], true);
    assert.equal(button.props.disabled, false, 'loading keeps the button focusable');
    button.props.onClick();
    await Vue.nextTick();
    assert.equal(published, 1);
});

test('Guardar ahora espera a que el lienzo termine de insertar el recurso', t => {
    const { find } = mount(t, 'Studio/EditorToolbar', { brand: { id: 1 }, active: true, ready: true, busy: true }, {}, instantiate => ({
        Icon: () => Vue.h('span'), Link: () => Vue.h('a'), PrimaryButton: instantiate('PrimaryButton'),
    }));
    const save = find(n => n.tag === 'button' && textContent(n) === 'Guardar ahora');
    assert.equal(save.props.disabled, true);
});

test('cada fila lista del lote permite guardar, publicar y descargar su exportación', async t => {
    const calls = [];
    const result = ['a', 'b', 'c'].map(id => ({ id, status: 'ready', download_url: '/archivo/' + id }));
    const doc = { pages: [{ id: 'one' }] };
    globalThis.route = () => '/lote';
    t.after(() => { delete globalThis.route; });
    const { root, find } = mount(t, 'Studio/BatchExportDialog', { document: doc, prepare: async () => ({document: doc, revision: 1}) }, {}, instantiate => ({
        ExportDownload: instantiate('Studio/ExportDownload', { createDateFormatter: () => String }),
        presets, STUDIO_RESIZE_MODES, StudioDialog: passthroughDialog,
        studioRequest: async () => ({ exports: result }),
        createStudioExportClient: () => ({ saveResources: async id => calls.push(id) }),
        createExportMonitor: () => ({ start() {}, stop() {} }),
    }));
    await find(n => n.tag === 'form').props.onSubmit({preventDefault() {}});
    await Vue.nextTick();
    const rows = elements(root).filter(n => n.tag === 'li');
    assert.equal(rows.length, 3);
    const second = elements(rows[1]);
    const save = second.find(n => n.tag === 'button' && textContent(n) === 'Guardar en Recursos');
    assert.ok(save);
    await save.props.onClick();
    assert.deepEqual(calls, ['b']);
    assert.ok(second.some(n => n.tag === 'button' && textContent(n) === 'Usar en publicación'));
    assert.ok(second.some(n => n.tag === 'a' && n.props.href === '/archivo/b'));
});
