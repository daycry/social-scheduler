import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { compileScript, parse } from '@vue/compiler-sfc';
import {useResourceFilters} from '../../resources/js/Composables/useResourceFilters.js';
import * as media from '../../resources/js/lib/media.js';
import {useResourceTree} from '../../resources/js/Composables/useResourceTree.js';
import * as Vue from 'vue';
import { providePickerUploads, usePickerUploads } from '../../resources/js/Composables/useResourceUploads.js';
import { mediaMime } from '../../resources/js/lib/http.js';
import { renderToString } from '@vue/server-renderer';

function loadComponent(path, dependencies = {}) {
    const source = readFileSync(new URL('../../resources/js/Components/' + path, import.meta.url), 'utf8');
    const { descriptor } = parse(source);
    const script = compileScript(descriptor, { id: path })
        .content.replace(/^import .*?;\r?$/gm, '')
        .replace('export default', 'return');
    const component = new Function(...Object.keys(dependencies), script)(...Object.values(dependencies));
    return {
        ...component,
        setup: (props, context) => ({ ...component.setup(props, context) }),
        render: Vue.compile(descriptor.template.content),
    };
}

async function openLibrary(filterAsset, searchResponse, brandId = 42) {
    const mounted = [];
    const beforeUnmount = [];
    const calls = [];
    const dependencies = {
        mediaMime,
        computed: Vue.computed,
        ref: Vue.ref,
        reactive: Vue.reactive, watch: Vue.watch, Icon: {}, useResourceTree, useResourceFilters, useThumbnailPolling() {}, ...media, ResourceFilters:{}, FolderBranch:{}, ResourceUploadRows:{}, usePickerUploads: () => ({ rows: [], queue: {}, detach() {} }),
        DialogShell: {},
        MediaThumbnail: {},
        onMounted: (callback) => mounted.push(callback),
        onBeforeUnmount: (callback) => beforeUnmount.push(callback),
        route: (name, brandId) => `${name}/${brandId}`,
        requestJson: async (method, url, { json: body, signal }) => {
            calls.push({ method, url, body, signal });
            if (searchResponse && url.includes('search=')) return searchResponse(url);
            return {
                has_more: calls.length === 1,
                next_cursor: calls.length === 1 ? 'segunda' : null,
                media: [
                    { id: 5, kind: 'image', name: 'Cartel' },
                    { id: 6, kind: 'audio', name: 'Música', preview_url: '/marca/audio' },
                    {
                        id: 7,
                        kind: 'video',
                        name: 'Anuncio',
                        preview_url: '/marca/video',
                        thumbnail_url: '/media/7/thumbnail',
                        resource_thumbnail_url: '/marca/poster',
                        duration: 7,
                    },
                    { id: 8, kind: 'pdf', name: 'Contrato' },
                ],
            };
        },
    };
    const pageSource = readFileSync(
        new URL('../../resources/js/Composables/useResourcePage.js', import.meta.url),
        'utf8',
    );
    dependencies.useResourcePage = new Function(
        'ref',
        'requestJson',
        pageSource.replace(/^import .*?;$/gm, '').replace('export function', 'return function'),
    )(Vue.ref, dependencies.requestJson);
    const subject = loadComponent('../Pages/Resources/ResourceBrowser.vue', dependencies);
    const state = subject.setup({ scope:'picker', brandId, selectedIds: [], filterAsset }, { expose() {}, emit() {} });
    await mounted[0]();
    return { subject, state, calls, beforeUnmount, render: subject.render };
}

test('the composer lists brand previews, searches by name and cancels loading when closed', async () => {
    const pending = new Map();
    const { state, calls, beforeUnmount } = await openLibrary(
        undefined,
        (url) =>
            new Promise((resolve) =>
                pending.set(new URL(url, 'https://example.test').searchParams.get('search'), resolve),
            ),
    );
    assert.deepEqual(
        calls.map(({ method, url }) => ({ method, url })),
        [{ method: 'GET', url: 'brands.resources.index/42?scope=picker' }],
    );
    assert.deepEqual(
        state.visibleAssets.value.map((asset) => asset.id),
        [5, 7],
    );
    state.filters.search = 'cart';
    assert.deepEqual(
        state.visibleAssets.value.map((asset) => asset.id),
        [5, 7],
    );
    state.filterChanged('search', state.filters.search);
    state.filters.search = 'carte';
    state.filterChanged('search', state.filters.search);
    await new Promise((resolve) => setTimeout(resolve, 350));
    assert.equal(calls.length, 2);
    assert.match(calls[1].url, /search=carte/);
    assert.deepEqual(
        state.visibleAssets.value.map((asset) => asset.id),
        [5, 7],
    );
    state.filters.search = 'clip';
    state.filterChanged('search', state.filters.search);
    assert.equal(calls[1].signal.aborted, true);
    await new Promise((resolve) => setTimeout(resolve, 350));
    pending.get('clip')({ media: [{ id: 9, kind: 'video', name: 'Clip' }], next_cursor: null });
    await new Promise(setImmediate);
    pending.get('carte')({ media: [{ id: 5, kind: 'image', name: 'Cartel' }], next_cursor: null });
    await new Promise(setImmediate);
    assert.deepEqual(
        state.visibleAssets.value.map((asset) => asset.id),
        [9],
    );
    beforeUnmount[0]();
    assert.equal(calls.at(-1).signal.aborted, true);
});

test('el selector continúa el cursor una sola vez y elimina UUID repetidos', async () => {
    const { state, calls } = await openLibrary();
    await Promise.all([state.more(), state.more()]);
    assert.equal(calls.length, 2);
    assert.match(calls[1].url, /cursor=segunda/);
    assert.equal(state.assets.value.length, 4);
});

test('identity pickers retain their image filter', async () => {
    const { state, calls } = await openLibrary((asset) => asset.kind === 'image');
    const query = new URL(calls[0].url, 'https://example.test').searchParams;
    assert.equal(query.get('context_kind'), 'image');
    assert.equal(query.has('kind'), false);
    assert.deepEqual(
        state.visibleAssets.value.map((asset) => asset.id),
        [5],
    );
});

async function renderLibrary() {
    const { state, render } = await openLibrary();
    const app = Vue.createSSRApp({
        render,
        setup: () => ({ ...state, scope:'picker', selectedIds: [], returnFocusTo: null }),
    });
    app.component('DialogShell', {
        inheritAttrs: false,
        render() {
            return this.$slots.default();
        },
    });
    app.component('Icon', { render: () => null });
    app.component('MediaThumbnail', loadComponent('MediaThumbnail.vue', { ...Vue, ...media, Icon: { render: () => null } }));
    return renderToString(app);
}

test('el selector carga el póster diferido, mantiene la etiqueta y excluye el audio', async () => {
    const html = await renderLibrary();
    assert.match(html, /<img\b[^>]*src="\/marca\/poster"[^>]*loading="lazy"/);
    assert.match(html, /Vídeo · 0:07/);
    assert.doesNotMatch(html, /<video\b|<audio\b|Música|src="\/marca\/video/);
    for (const [button] of html.matchAll(/<button\b[^>]*>[\s\S]*?<\/button>/g)) {
        assert.doesNotMatch(button, /<audio\b/);
    }
});

test('un error de imagen retira el derivado y conserva el tipo y la duración', () => {
    const component = loadComponent('MediaThumbnail.vue', { ...Vue, ...media, Icon: { render: () => null } });
    for (const [kind, fallback] of [
        ['image', 'Imagen no disponible'],
        ['video', 'Vídeo'],
    ]) {
        const props = { square: false, plain: false, asset: { kind, thumbnail_url: '/marca/mini', duration: 7 } };
        const state = Vue.proxyRefs({ ...component.setup(props, { expose() {} }), ...props });
        const nodes = (vnode) => [vnode, ...(Array.isArray(vnode?.children) ? vnode.children.flatMap(nodes) : [])];
        const render = () => nodes(component.render(state, []));
        const img = render().find((node) => node.type === 'img');
        assert.equal(typeof img?.props.onError, 'function');
        img.props.onError();
        assert.equal(
            render().some((node) => node.type === 'img'),
            false,
        );
        assert.ok(render().some((node) => typeof node.children === 'string' && node.children.includes(fallback)));
        if (kind === 'video')
            assert.ok(render().some((node) => typeof node.children === 'string' && node.children.includes('0:07')));
    }
});

for (const [component, suffix] of [
    ['MediaSection', ''],
    ['TargetMediaPanel', ' de Instagram'],
]) {
    test(`la fila de ${component} usa la miniatura del adjunto y expone las acciones`, async () => {
        const source = readFileSync(
            new URL(`../../resources/js/Components/Composer/${component}.vue`, import.meta.url),
            'utf8',
        );
        const row = parse(source).descriptor.template.content.match(/<li\s[\s\S]*?<\/li>/)[0];
        const asset = {
            id: 7,
            name: 'Clip',
            kind: 'video',
            duration: 7,
            thumbnail_url: '/media/7/thumbnail',
            preview_url: '/original',
            resource_thumbnail_url: '/marca/poster',
        };
        const app = Vue.createSSRApp({
            template: row,
            setup: () => ({
                form: { media: [7] },
                target: { media: [{ id: 7 }] },
                mediaById: () => asset,
                name: () => asset.name,
                previewOf: () => '/original',
                editable: true,
                row: { label: 'Instagram' },
                meta: {},
                brand: { id: 42 },
                csrfToken: '',
            }),
        });
        app.component('MediaThumbnail', loadComponent('MediaThumbnail.vue', { ...Vue, ...media, Icon: { render: () => null } }));
        for (const name of ['OpenStudioImage', 'AttachmentResourceStatus']) app.component(name, { render: () => null });
        const html = await renderToString(app);
        assert.match(html, /src="\/media\/7\/thumbnail"/);
        assert.match(html, /Vídeo · 0:07/);
        assert.doesNotMatch(html, /\/original/);
        assert.ok(suffix ? html.includes(`aria-label="Quitar el archivo 1${suffix}"`) : />Quitar<\/button>/.test(html));
        for (const action of ['Subir', 'Bajar'])
            assert.ok(html.includes(`aria-label="${action} el archivo 1${suffix}"`));
    });
}

test('una búsqueda de la marca anterior no entrega resultados al nuevo selector', async () => {
    let finish;
    const old = await openLibrary(undefined, () => new Promise(resolve => { finish = resolve; }), 'marca-a');
    old.state.filterChanged('search', 'pendiente');
    await new Promise(resolve => setTimeout(resolve, 300));
    old.beforeUnmount[0]();
    const current = await openLibrary(undefined, undefined, 'marca-b');
    finish({ media: [{ id: 'ajeno', kind: 'image' }], next_cursor: null });
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(old.calls.at(-1).signal.aborted, true);
    assert.ok(current.calls[0].url.includes('marca-b'));
    for (const selector of [old, current]) assert.ok(!selector.state.assets.value.some(asset => asset.id === 'ajeno'));
    current.beforeUnmount[0]();
});

test('el selector pide confirmación si se cierra o elige con una subida activa', async () => {
    let accepted = false;
    const events = [];
    const component = loadComponent('Composer/MediaLibraryPicker.vue', {
        ...Vue, DialogShell: {}, ResourceBrowser: {}, useConfirm: () => async () => accepted,
    });
    const picker = component.setup({}, {expose() {}, emit: (...args) => events.push(args)});
    assert.equal(typeof picker.finish, 'function');
    picker.browser.value = { uploading: true };
    await picker.finish('close');
    await picker.finish('select', { id: 'elegido' });
    assert.deepEqual(events, []);
    accepted = true;
    await picker.finish('close');
    assert.deepEqual(events, [['close']]);
});

test('remontar un panel conserva la transferencia, la carpeta y la fila de la cola de la página', async t => {
    let release, current;
    const pending = new Promise(resolve => { release = resolve; });
    const mounted = Vue.ref(true);
    let uploading;
    const links = [];
    globalThis.route = name => '/' + name;
    t.after(() => { delete globalThis.route; });
    t.mock.method(globalThis, 'fetch', async (url, init) => {
        if (url === '/brands.resources.upload') {
            await pending;
            return Response.json({asset: {id: 'archivo'}, upload: {mode: 'single', url: '/bytes'}});
        }
        if (url === '/bytes') return new Response(null);
        if (url === '/media.complete') return Response.json({asset: {id: 'archivo', status: 'listo'}});
        assert.equal(url, '/brands.resources.action');
        links.push(JSON.parse(init.body));
        return Response.json({});
    });

    const received = [];
    const panel = {
        setup() {
            current = usePickerUploads('marca', asset => received.push(asset.id), () => {});
            Vue.onBeforeUnmount(current.detach);
            return () => Vue.h('div');
        },
    };
    const renderer = Vue.createRenderer({
        createElement: () => ({}), createComment: () => ({}), insert() {}, remove() {},
        parentNode: () => null, nextSibling: () => null,
    });
    const app = renderer.createApp({
        setup() {
            ({ uploading } = providePickerUploads() ?? {});
            return () => mounted.value ? Vue.h(panel) : null;
        },
    });
    app.mount({});
    t.after(() => app.unmount());
    const work = current.queue.add([new File(['imagen'], 'cartel.png')], 'subcarpeta');
    assert.equal(uploading?.value, true);
    mounted.value = false;
    await Vue.nextTick();
    mounted.value = true;
    await Vue.nextTick();
    assert.equal(current.rows[0].state, 'subiendo');
    release();
    await work;
    assert.equal(current.rows[0].state, 'listo');
    assert.equal(uploading.value, false);
    assert.deepEqual(received, ['archivo']);
    assert.deepEqual(links, [{action: 'attach', media_id: 'archivo', parent_id: 'subcarpeta'}]);
});

test('se pide confirmación al salir durante una subida con el formulario limpio', () => {
    const props = Vue.reactive({ dirty: false, transferring: true, place: 'en esta publicación' });
    const guard = loadComponent('UnsavedGuard.vue', {
        ...Vue, DialogShell: {}, router: {}, setBackHandler() {}, onMounted() {}, onBeforeUnmount() {},
        history: { go: delta => assert.equal(delta, 1) },
        window: { location: new URL('https://example.test/compose') }, document: { activeElement: {} },
    }).setup(props, { expose() {} });
    const visit = { detail: { visit: { method: 'get', url: '/studio', only: [] } } };
    const prevented = [];
    assert.equal(guard.onBefore(visit), false);
    guard.onBeforeUnload({ preventDefault: () => prevented.push('unload') });
    guard.onPopState({ stopImmediatePropagation: () => prevented.push('back') });
    assert.deepEqual(prevented, ['unload', 'back']);
    props.transferring = false;
    assert.equal(guard.onBefore(visit), undefined);
});

test('la selección múltiple entrega los archivos juntos y en el orden en que se eligieron', async () => {
    const { subject, state } = await openLibrary();
    const chosen = [];
    const picker = subject.setup(
        { scope: 'picker', brandId: 42, selectedIds: [], multiple: true },
        { expose() {}, emit: (...args) => chosen.push(args) },
    );
    const [first, , third] = state.assets.value;
    picker.choose(third);
    picker.choose(first);
    assert.deepEqual(chosen, []);
    assert.deepEqual(picker.chosen.value.map((asset) => asset.id), [third.id, first.id]);
    assert.equal(picker.assetLabel(first), 'Seleccionar Cartel');
    picker.choose(third);
    assert.deepEqual(picker.chosen.value.map((asset) => asset.id), [first.id]);
});
