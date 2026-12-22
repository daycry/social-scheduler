import assert from 'node:assert/strict';
import test from 'node:test';
import { inertia, load, settle, visitPage } from './support/inertia-app.mjs';

const modules = await load({ page: 'Pages/Sites/Edit.vue' });
const site = {
    id: 'sitio-1', slug: 'marca-uno', title: 'Marca uno', description: '', theme_source: 'custom', theme_color: '#123456', theme_mode: 'light', revision: 1, published_revision: 1,
    is_published: true, published_at: '2026-12-01T09:00:00Z', dirty: false, noindex: false, access_mode: 'public', has_password: false, public_url: 'http://localhost/s/marca-uno', preview_url: 'http://localhost/sites/sitio-1/preview',
    pages: [{ key: 'aaaa0001', slug: 'inicio', title: 'Inicio', menu: true, blocks: [{ key: 'bbbb0001', type: 'heading', text: 'Hola', level: 2 }] }],
};
const pageProps = {
    site, theme: { accent: '#123456', on_accent: '#ffffff' }, brand: { id: 'marca-1', name: 'Marca uno' }, tokens: [], new_token: null, stats: { total: 0, today: 0, last_7_days: 0, by_page: {}, daily: [] },
    messages: [], images: [], exports: [], limits: { pages: 10, blocks: 30, gallery: 12, faq: 20, poll_options: 6 },
};
const open = (t, extra = {}) => visitPage(t, { modules, page: modules.page.default, props: pageProps, url: '/sites/sitio-1', routeName: 'sites.edit', routeParams: { site: 'sitio-1' }, ...extra });
const guard = () => document.querySelector('[data-testid="unsaved-guard"]');

test('salir del editor de un sitio con cambios sin guardar pide confirmación', async t => {
    const view = await open(t);
    await view.click('Sitios');
    assert.equal(guard(), null);
    assert.equal(view.requests.length, 1);

    await view.fill('[data-testid="site-title"]', 'Otro título');
    inertia.router.visit('/calendar');
    await settle();
    assert.match(guard().textContent, /sin guardar en este sitio/);
    assert.equal(view.requests.length, 1);
    await view.click(view.button('Salir sin guardar', guard()));
    assert.equal(view.requests.length, 2);
});

test('paginar los mensajes del sitio no se toma por una salida', async t => {
    const view = await open(t);
    await view.fill('[data-testid="site-title"]', 'Otro título');
    inertia.router.get('/sites/sitio-1', { messages_page: 2 }, { preserveState: true, only: ['messages'] });
    await settle();
    assert.equal(guard(), null);
    assert.equal(view.requests.length, 1);
});

test('despublicar un sitio pide confirmación', async t => {
    let accept = false;
    const view = await open(t, { confirm: () => accept });
    await view.click('Despublicar');
    assert.equal(view.asked[0]?.confirmLabel, 'Despublicar sitio');
    assert.equal(view.requests.length, 0);
    accept = true;
    await view.click('Despublicar');
    assert.equal(view.requests.length, 1);
});

test('lo que se escribe mientras se guarda el sitio no se pierde ni se da por guardado', async t => {
    const pending = Promise.withResolvers();
    const view = await open(t, { respond: () => pending.promise });
    await view.fill('[data-testid="site-title"]', 'Otro título');
    await view.submit(view.find('form'));
    const description = view.all('textarea')[0];
    await view.fill(description, 'Escrita durante el guardado');
    pending.resolve({ props: { ...structuredClone(pageProps), site: { ...structuredClone(site), title: 'Otro título saneado', revision: 2 } } });
    await settle();
    assert.equal(view.find('[data-testid="site-title"]').value, 'Otro título saneado');
    assert.equal(description.value, 'Escrita durante el guardado');
    inertia.router.visit('/calendar');
    await settle();
    assert.ok(guard(), 'queda pendiente de guardar');
});

test('un bloque nuevo recibe su clave aunque se añadan otros o se cambie el orden mientras se guarda', async t => {
    const pending = Promise.withResolvers();
    const view = await open(t, { respond: () => pending.promise });
    await view.click('[data-testid="add-text"]');
    await view.click('Añadir página');
    await view.submit(view.find('form'));
    const [first, second] = view.requests[0].data.pages;
    assert.equal(first.blocks[1].key, undefined);
    await view.click('[data-testid="add-heading"]');
    await view.click('[data-testid="page-tab-0"]');
    await view.click('Subir bloque 2');
    pending.resolve({ props: { ...structuredClone(pageProps), site: { ...structuredClone(site), revision: 2, pages: [{ ...first, blocks: [first.blocks[0], { ...first.blocks[1], key: 'bbbb0002' }] }, second] } } });
    await settle();
    await view.submit(view.find('form'));
    assert.deepEqual(view.requests[1].data.pages.map(page => page.blocks.map(({ key, type }) => [key, type])), [[['bbbb0002', 'text'], ['bbbb0001', 'heading']], [[undefined, 'heading']]]);
});

test('si lo guardado trae menos páginas, se vuelve a la primera', async t => {
    const view = await open(t, { respond: () => ({ props: { site: { ...structuredClone(site), revision: 2 } } }) });
    await view.click('Añadir página');
    await view.submit(view.find('form'));
    assert.deepEqual(view.all('[data-testid="page-tabs"] button').map(tab => tab.getAttribute('aria-pressed')).filter(Boolean), ['true']);
    assert.equal(view.find('[data-testid="page-title"]').value, 'Inicio');
});

test('una respuesta ajena al guardado no toca lo que se está editando', async t => {
    const view = await open(t, { respond: () => ({ props: { site: { ...structuredClone(site), revision: 2 } } }) });
    await view.fill('[data-testid="site-title"]', 'Otro título');
    await view.click('Despublicar');
    assert.equal(view.find('[data-testid="site-title"]').value, 'Otro título');
});

test('«Salir» con cambios sin guardar pide confirmación y, al aceptar, cierra la sesión', async t => {
    const view = await open(t);
    await view.fill('[data-testid="site-title"]', 'Otro título');
    const logout = async () => { await view.click('Menú de usuario'); await view.click('Salir'); };
    await logout();
    assert.equal(view.requests.length, 0);
    await view.click(view.button('Seguir editando', guard()));
    assert.equal(view.find('[data-testid="site-title"]').value, 'Otro título');
    await logout();
    await view.click(view.button('Salir sin guardar', guard()));
    assert.deepEqual(view.requests.map(({ method, url }) => [method, new URL(url, 'http://localhost').pathname]), [['post', '/logout']]);
});
