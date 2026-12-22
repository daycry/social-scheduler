import assert from 'node:assert/strict';
import test from 'node:test';
import { load, settle, visitPage, window } from './support/inertia-app.mjs';
import { composerProps, mockApi } from './support/composer.mjs';

// Los botones que se repiten en una lista deben decir sobre qué elemento actúan y no ofrecer movimientos imposibles.
const modules = await load({ composer: 'Pages/Posts/Compose.vue', autolists: 'Pages/Autolists/Index.vue', inbox: 'Pages/Inbox/Index.vue', site: 'Pages/Sites/Edit.vue', smartlinks: 'Pages/SmartLinks/Index.vue', uploader: 'Components/MediaUploader.vue' });

const accessibleName = node => {
    if (node.hasAttribute('aria-label')) return node.getAttribute('aria-label');
    const copy = node.cloneNode(true);
    for (const icon of copy.querySelectorAll('[aria-hidden="true"]')) icon.remove();
    return copy.textContent.replace(/\s+/g, ' ').trim();
};
const repeated = scope => {
    const names = [...scope.querySelectorAll('button')].map(accessibleName);
    return [...new Set(names.filter((name, i) => names.indexOf(name) !== i))];
};
const asset = (id, name) => ({ id, name, kind: 'imagen', status: 'listo', width: 100, height: 100, preview_url: `/m/${id}`, url: `/m/${id}` });

test('los archivos del compositor nombran sus botones y no se mueven más allá de los extremos', async t => {
    mockApi(t, { 'brands.posts.validate': { ok: true } });
    const view = await visitPage(t, { modules, page: modules.composer.default, routeName: 'brands.posts.create', props: composerProps({ initialMedia: [asset('m1', 'uno.png'), asset('m2', 'dos.png'), asset('m3', 'tres.png')] }) });
    const button = name => view.all('button').find(node => accessibleName(node) === name);
    for (const name of ['Quitar el archivo 1', 'Quitar el archivo 3']) assert.ok(button(name), name);
    assert.equal(button('Subir el archivo 1').disabled, true);
    assert.equal(button('Bajar el archivo 3').disabled, true);
    assert.equal(button('Bajar el archivo 1').disabled, false);

    button('Subir el archivo 2').focus();
    await view.click(button('Subir el archivo 2'));
    assert.equal(accessibleName(document.activeElement), 'Bajar el archivo 1', 'el foco sigue al archivo movido');
});

test('los controles de las autolistas dicen a qué lista o contenido pertenecen', async t => {
    const list = (id, name) => ({ id, name, active: true, recycle: false, rss_url: null, rss_error: null, rss_checked_at: null, last_generated_at: null, cursor: 0, targets: [], skipped: [], slots: [{ day: 1, time: '10:00' }],
        items: [{ id: `${id}-1`, label: `Consejo ${name}`, is_template: false }, { id: `${id}-2`, label: `Receta ${name}`, is_template: false }] });
    const view = await visitPage(t, { modules, page: modules.autolists.default, routeName: 'autolists.index', props: { brand: { id: 'marca-1', name: 'Marca uno', timezone: 'Europe/Madrid' }, templates: [], autolists: [list('l1', 'Lunes'), list('l2', 'Verano')],
        accounts: [{ id: 'a1', name: 'Página', network: 'facebook', network_label: 'Facebook', content_types: [{ value: 'facebook_text', label: 'Texto' }] }] } });
    await view.click('Añadir franja');
    assert.deepEqual(repeated(view.element), []);
});

test('los comentarios del inbox nombran a su autor en cada acción', async t => {
    const comment = (id, author) => ({ id, author, network: 'instagram', text: 'Hola', commented_at: '2026-12-20T23:30:00Z', read: true, hidden: false, closed: false, can_hide: true, assigned_user_id: null, labels: ['duda'], notes: [], is_reply: false, account: 'Cuenta', post_text: null, post_url: null, my_replies: [] });
    const view = await visitPage(t, { modules, page: modules.inbox.default, routeName: 'inbox.index', props: {
        brand: { id: 'marca-1', name: 'Marca uno', timezone: 'Europe/Madrid' }, unread_count: 0, filters: { network: null, status: null, assigned: null, label: null, unread: false, hidden: null, has_notes: false },
        comments: { data: [comment('c1', 'Ana'), comment('c2', 'Berto')], prev_page_url: null, next_page_url: null }, accounts: [{ id: 'a1', brand_id: 'marca-1', network: 'instagram', name: 'Cuenta', can_read: true }], saved_replies: [],
    } });
    assert.deepEqual(repeated(view.element), []);
});

test('los elementos de los bloques de un sitio y de un SmartLink se distinguen', async t => {
    const page = { key: 'aaaa0001', slug: 'inicio', title: 'Inicio', menu: true, blocks: [
        { key: 'b1', type: 'gallery', items: [{ media_id: null, alt: '' }, { media_id: null, alt: '' }] }, { key: 'b2', type: 'faq', title: '', items: [{ q: '', a: '' }, { q: '', a: '' }] },
        { key: 'b3', type: 'poll', question: '', options: ['Sí', 'No', 'Quizá'] }, { key: 'b4', type: 'poll', question: '', options: ['A', 'B', 'C'] }, { key: 'b5', type: 'gallery', items: [{ media_id: null, alt: '' }] }, { key: 'b6', type: 'faq', title: '', items: [{ q: '', a: '' }] },
    ] };
    const site = await visitPage(t, { modules, page: modules.site.default, routeName: 'sites.edit', routeParams: { site: 's1' }, props: {
        site: { id: 's1', slug: 'x', title: 'X', description: '', theme_source: 'custom', theme_color: '#123456', theme_mode: 'light', revision: 1, published_revision: 0, is_published: false, published_at: null, dirty: false, noindex: false, access_mode: 'public', has_password: false, public_url: '/', preview_url: '/p', pages: [page] },
        theme: { accent: '#123456', on_accent: '#ffffff' }, brand: { id: 'marca-1', name: 'Marca uno' }, tokens: [], new_token: null, stats: { total: 0, today: 0, last_7_days: 0, by_page: {}, daily: [] }, messages: [], images: [], exports: [], limits: { pages: 10, blocks: 30, gallery: 12, faq: 20, poll_options: 6 },
    } });
    assert.deepEqual(site.all('[data-testid="block"]').flatMap(repeated), []);
    assert.deepEqual(repeated({ querySelectorAll: selector => site.all(`[data-testid="block"] ${selector}`) }), []);

    const social = id => ({ id, type: 'social', label: '', url: '', media_id: null, data: { items: [{ network: 'instagram', url: 'https://a.test' }, { network: 'instagram', url: 'https://b.test' }] }, visible_from: '', visible_until: '', visibility: 'visible' });
    const links = await visitPage(t, { modules, page: modules.smartlinks.default, routeName: 'smartlinks.index', props: {
        brand: { id: 'marca-1', name: 'Marca uno' }, stats: { views: 0, clicks: 0, subscribers: 0 }, images: [], defaults: { theme_color: '#123456', theme_mode: 'light', max_blocks: 20, timezone: 'Europe/Madrid' }, subscribers: [], short_links: [], social_networks: ['instagram'],
        link: { id: 'l1', slug: 'x', title: 'X', bio: '', avatar_media_id: null, theme_color: '#123456', theme_mode: 'light', published: true, public_url: '/', blocks: [social('b1'), social('b2')] },
    } });
    assert.deepEqual(repeated({ querySelectorAll: selector => links.all(`[data-testid="block"] ${selector}`) }), []);
});

test('un fallo de subida se anuncia', async t => {
    mockApi(t, { 'media.uploads.store': { status: 422, message: 'El archivo es demasiado grande.' }, 'media.store': { status: 422, message: 'El archivo es demasiado grande.' } });
    const view = await visitPage(t, { modules, page: modules.uploader.default, props: { brandId: 'marca-1' } });
    const input = view.find('input[type="file"]');
    Object.defineProperty(input, 'files', { value: [new window.File(['x'], 'foto.png', { type: 'image/png' })] });
    input.dispatchEvent(new window.Event('change', { bubbles: true }));
    for (let i = 0; i < 5; i++) await settle();
    assert.ok(view.find('[role="alert"]')?.textContent.trim());
});
