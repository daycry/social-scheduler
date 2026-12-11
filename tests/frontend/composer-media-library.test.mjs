import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { compileScript, parse } from '@vue/compiler-sfc';
import * as Vue from 'vue';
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

async function openLibrary(filterAsset, searchResponse) {
    const mounted = [];
    const beforeUnmount = [];
    const calls = [];
    const dependencies = {
        computed: Vue.computed,
        ref: Vue.ref,
        BaseDialog: {},
        MediaThumbnail: {},
        onMounted: (callback) => mounted.push(callback),
        onBeforeUnmount: (callback) => beforeUnmount.push(callback),
        route: (name, brandId) => `${name}/${brandId}`,
        studioRequest: async (method, url, body, { signal }) => {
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
        'studioRequest',
        pageSource.replace(/^import .*?;$/gm, '').replace('export function', 'return function'),
    )(Vue.ref, dependencies.studioRequest);
    const subject = loadComponent('Composer/MediaLibraryPicker.vue', dependencies);
    const state = subject.setup({ brandId: 42, selectedIds: [], filterAsset }, { expose() {}, emit() {} });
    await mounted[0]();
    return { state, calls, beforeUnmount, render: subject.render };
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
    state.query.value = 'cart';
    assert.deepEqual(
        state.visibleAssets.value.map((asset) => asset.id),
        [5, 7],
    );
    state.searchChanged();
    state.query.value = 'carte';
    state.searchChanged();
    await new Promise((resolve) => setTimeout(resolve, 350));
    assert.equal(calls.length, 2);
    assert.match(calls[1].url, /search=carte/);
    assert.deepEqual(
        state.visibleAssets.value.map((asset) => asset.id),
        [5, 7],
    );
    state.query.value = 'clip';
    state.searchChanged();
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
    const { state } = await openLibrary((asset) => asset.kind === 'image');
    assert.deepEqual(
        state.visibleAssets.value.map((asset) => asset.id),
        [5],
    );
});

async function renderLibrary() {
    const { state, render } = await openLibrary();
    const app = Vue.createSSRApp({
        render,
        setup: () => ({ ...state, selectedIds: [], returnFocusTo: null }),
    });
    app.component('BaseDialog', {
        inheritAttrs: false,
        render() {
            return this.$slots.default();
        },
    });
    app.component('MediaThumbnail', loadComponent('MediaThumbnail.vue', Vue));
    return renderToString(app);
}

test('el selector carga el póster diferido, mantiene la etiqueta y excluye el audio', async () => {
    const html = await renderLibrary();
    assert.match(html, /<img\b[^>]*src="\/marca\/poster"[^>]*loading="lazy"/);
    assert.match(html, /Vídeo · 7 s/);
    assert.doesNotMatch(html, /<video\b|<audio\b|Música|src="\/marca\/video/);
    for (const [button] of html.matchAll(/<button\b[^>]*>[\s\S]*?<\/button>/g)) {
        assert.doesNotMatch(button, /<audio\b/);
    }
});

test('un error de imagen retira el derivado y conserva el tipo y la duración', () => {
    const component = loadComponent('MediaThumbnail.vue', Vue);
    for (const [kind, fallback] of [
        ['image', 'Imagen no disponible'],
        ['video', 'Vídeo'],
    ]) {
        const props = { asset: { kind, thumbnail_url: '/marca/mini', duration: 7 } };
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
            assert.ok(render().some((node) => typeof node.children === 'string' && node.children.includes('7 s')));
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
        app.component('MediaThumbnail', loadComponent('MediaThumbnail.vue', Vue));
        for (const name of ['OpenStudioImage', 'AttachmentResourceStatus']) app.component(name, { render: () => null });
        const html = await renderToString(app);
        assert.match(html, /src="\/media\/7\/thumbnail"/);
        assert.match(html, /Vídeo · 7 s/);
        assert.doesNotMatch(html, /\/original/);
        assert.ok(suffix ? html.includes(`aria-label="Quitar el archivo 1${suffix}"`) : />Quitar<\/button>/.test(html));
        for (const action of ['Subir', 'Bajar'])
            assert.ok(html.includes(`aria-label="${action} el archivo 1${suffix}"`));
    });
}
