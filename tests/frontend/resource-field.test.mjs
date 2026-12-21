import assert from 'node:assert/strict';
import test from 'node:test';
import { inertia, load, settle, visitPage, window } from './support/inertia-app.mjs';
import { mockApi } from './support/composer.mjs';

// SmartLinks, Sitios, el avatar de la marca y Canva eligen archivos con el mismo selector de Recursos (N-RE-15).
const modules = await load({ smartlinks: 'Pages/SmartLinks/Index.vue', site: 'Pages/Sites/Edit.vue', brand: 'Pages/Brands/Form.vue', canva: 'Pages/Canva/Index.vue' });
const brand = { id: 'marca-1', name: 'Marca uno', timezone: 'Europe/Madrid' };
const asset = (id, name, kind = 'image') => ({
    id, name, kind, mime: kind === 'image' ? 'image/png' : 'video/mp4', size: 10, status: 'listo', width: 100, height: 100,
    preview_url: `/ver/${id}`, thumbnail_url: `/mini/${id}`, resource_thumbnail_url: `/mini/${id}`, folder_id: null,
});
// El selector se pinta en un diálogo del `body`, fuera de la página.
const inDialog = (view, text) => view.button(text, document.body);
const page = (...media) => ({ media, folders: [], has_more: false, next_cursor: null });
const group = (view, name) => view.all('[role="group"]').find(node => node.getAttribute('aria-label') === name);
const inside = (view, name, text) => [...group(view, name).querySelectorAll('button')].find(node => node.textContent.trim().startsWith(text));
async function choose(view, field, action, name) {
    await view.click(inside(view, field, action));
    await settle(12);
    await view.click(inDialog(view, `Añadir ${name}`));
    await settle();
}

const block = (id, media) => ({ id, type: 'image', label: 'Oferta', url: 'https://example.test', media_id: media, data: null, visible_from: '', visible_until: '', visibility: 'visible' });
const smartlink = (extra = {}) => ({
    brand, stats: { views: 0, clicks: 0, subscribers: 0 }, images: [asset('a1', 'avatar.png'), asset('b1', 'bloque.png')],
    link: { id: 'l1', slug: 'x', title: 'X', bio: '', avatar_media_id: 'a1', theme_color: '#123456', theme_mode: 'light', published: true, public_url: '/', blocks: [block('b-1', 'b1'), block('b-2', null)] },
    defaults: { theme_color: '#123456', theme_mode: 'light', max_blocks: 20, timezone: 'Europe/Madrid' }, subscribers: [], short_links: [], social_networks: [], ...extra,
});

test('SmartLinks muestra lo elegido con miniatura y nombre, y lo cambia desde Recursos', async t => {
    const calls = mockApi(t, { 'brands.resources.index': page(asset('n1', 'nueva.png'), asset('v1', 'clip.mp4', 'video')) });
    const view = await visitPage(t, { modules, page: modules.smartlinks.default, routeName: 'smartlinks.index', props: smartlink() });
    assert.match(group(view, 'Avatar').textContent, /avatar\.png/);
    assert.equal(group(view, 'Avatar').querySelector('img').getAttribute('src'), '/mini/a1');
    assert.match(group(view, 'Imagen del bloque 1').textContent, /bloque\.png/);
    assert.equal(calls.length, 0, 'el selector solo se pide al abrirlo');

    await choose(view, 'Avatar', 'Cambiar', 'nueva.png');
    assert.match(calls[0].url, /brands\.resources\.index\/marca-1\?.*context_kind=image/);
    assert.match(group(view, 'Avatar').textContent, /nueva\.png/);
    assert.equal(view.find('[data-testid="smartlink-preview"] img').getAttribute('src'), '/ver/n1');

    await choose(view, 'Imagen del bloque 2', 'Elegir de Recursos', 'nueva.png');
    await view.click(inside(view, 'Imagen del bloque 1', 'Quitar'));
    await view.submit(view.find('form'));
    const sent = view.requests[0].data;
    assert.equal(sent.avatar_media_id, 'n1');
    assert.deepEqual(sent.blocks.map(item => item.media_id), [null, 'n1']);
});

test('el selector del SmartLink no ofrece vídeos', async t => {
    mockApi(t, { 'brands.resources.index': page(asset('n1', 'nueva.png'), asset('v1', 'clip.mp4', 'video')) });
    const view = await visitPage(t, { modules, page: modules.smartlinks.default, routeName: 'smartlinks.index', props: smartlink() });
    await view.click(inside(view, 'Avatar', 'Cambiar'));
    await settle(12);
    assert.ok(inDialog(view, 'Añadir nueva.png'));
    assert.equal(inDialog(view, 'Añadir clip.mp4'), undefined);
});

test('un sitio elige la imagen de un bloque y añade varias a la galería de una vez', async t => {
    mockApi(t, { 'brands.resources.index': page(asset('n1', 'uno.png'), asset('n2', 'dos.png')) });
    const view = await visitPage(t, { modules, page: modules.site.default, routeName: 'sites.edit', routeParams: { site: 's1' }, props: {
        site: { id: 's1', slug: 'x', title: 'X', description: '', theme_source: 'custom', theme_color: '#123456', theme_mode: 'light', revision: 1, published_revision: 0, is_published: false, published_at: null, dirty: false, noindex: false, access_mode: 'public', has_password: false, public_url: '/', preview_url: '/p',
            pages: [{ key: 'p1', slug: 'inicio', title: 'Inicio', menu: true, blocks: [{ key: 'b1', type: 'image', media_id: null, alt: '', caption: '' }, { key: 'b2', type: 'gallery', items: [{ media_id: 'g1', alt: 'Antigua' }] }] }] },
        theme: { accent: '#123456', on_accent: '#ffffff' }, brand, tokens: [], new_token: null, stats: { total: 0, today: 0, last_7_days: 0, by_page: {}, daily: [] }, messages: [], images: [asset('g1', 'antigua.png')], exports: [], limits: { pages: 10, blocks: 30 },
    } });
    assert.match(group(view, 'Imagen 1 de la galería 2').textContent, /antigua\.png/);
    await choose(view, 'Imagen del bloque 1', 'Elegir de Recursos', 'uno.png');

    await view.click('Añadir imágenes al bloque 2');
    await settle(12);
    await view.click(inDialog(view, 'Seleccionar dos.png'));
    await view.click(inDialog(view, 'Seleccionar uno.png'));
    await view.click(inDialog(view, 'Añadir 2 archivos'));
    await view.submit(view.find('form'));
    const [image, gallery] = view.requests[0].data.pages[0].blocks;
    assert.equal(image.media_id, 'n1');
    assert.deepEqual(gallery.items, [{ media_id: 'g1', alt: 'Antigua' }, { media_id: 'n2', alt: '' }, { media_id: 'n1', alt: '' }]);
});

test('la imagen de la marca se elige al editarla; al crearla se explica cuándo', async t => {
    mockApi(t, { 'brands.resources.index': page(asset('n1', 'logo.png')) });
    const edit = await visitPage(t, { modules, page: modules.brand.default, routeName: 'brands.edit', props: { brand: { ...brand, description: '' }, avatar: asset('viejo', 'viejo.png') } });
    await edit.submit(edit.find('form'));
    assert.equal(edit.requests[0].data.avatar_media_id, 'viejo', 'guardar otro campo conserva la imagen');
    await choose(edit, 'Imagen de la marca', 'Cambiar', 'logo.png');
    await edit.submit(edit.find('form'));
    assert.equal(edit.requests[1].data.avatar_media_id, 'n1');

    const create = await visitPage(t, { modules, page: modules.brand.default, routeName: 'brands.create', props: { brand: null } });
    assert.equal(group(create, 'Imagen de la marca'), undefined);
    assert.match(create.text(), /Podrás elegir su imagen/);
});

test('Canva envía el archivo elegido en Recursos', async t => {
    const calls = mockApi(t, {
        'canva.designs.index': { items: [], continuation: null },
        'brands.resources.index': page(asset('v1', 'clip.mp4', 'video')), 'canva.uploads.store': { job: { id: 'j1', kind: 'upload', status: 'ready', title: 'clip.mp4', media: [] } },
    });
    const view = await visitPage(t, { modules, page: modules.canva.default, routeName: 'canva.index', routeParams: { brand: 'marca-1' }, props: {
        brand, focus: null, canva: { configured: true, connected: true, status: 'active', jobs: [], features: [{ key: 'send', label: 'Enviar', available: true, reason: null }] },
    } });
    assert.equal(calls.some(call => call.name === 'media.index'), false);
    assert.equal(view.button('Enviar a Canva').disabled, true);
    await choose(view, 'Archivo de Recursos', 'Elegir de Recursos', 'clip.mp4');
    await view.submit(view.button('Enviar a Canva').closest('form'));
    assert.deepEqual(calls.find(call => call.name === 'canva.uploads.store').body, { media_id: 'v1' });
});

for (const [name, options, field] of [
    ['la edición de la marca', () => ({ page: modules.brand.default, routeName: 'brands.edit', props: { brand: { ...brand, description: '' }, avatar: null } }), 'Imagen de la marca'],
    ['Canva', () => ({ page: modules.canva.default, routeName: 'canva.index', routeParams: { brand: 'marca-1' }, props: { brand, focus: null, canva: { configured: true, connected: true, status: 'active', jobs: [], features: [{ key: 'send', label: 'Enviar', available: true, reason: null }] } } }), 'Archivo de Recursos'],
]) {
    test(`salir de ${name} con una subida del selector en curso pregunta antes de cancelarla`, async t => {
        const upload = Promise.withResolvers();
        mockApi(t, { 'canva.designs.index': { items: [], continuation: null }, 'brands.resources.index': page(), 'brands.resources.upload': () => upload.promise });
        const view = await visitPage(t, { modules, ...options() });
        await view.click(inside(view, field, 'Elegir de Recursos'));
        await settle(12);
        const input = document.querySelector('dialog input[type="file"]');
        Object.defineProperty(input, 'files', { value: [new File(['a'], 'b.png', { type: 'image/png' })] });
        input.dispatchEvent(new window.Event('change', { bubbles: true }));
        await settle();
        const save = view.button('Guardar');
        if (save) assert.equal(save.disabled, true);
        inertia.router.visit('/dashboard');
        await settle();
        assert.match(document.querySelector('[data-testid="unsaved-guard"]')?.textContent ?? '', /archivos subiendo/);
        assert.equal(view.requests.length, 0);
        upload.resolve({ status: 422, message: 'No' });
        await settle();
        if (save) assert.equal(save.disabled, false);
    });
}
