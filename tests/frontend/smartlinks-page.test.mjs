import assert from 'node:assert/strict';
import test from 'node:test';
import { inertia, load, settle, visitPage } from './support/inertia-app.mjs';

const modules = await load({ page: 'Pages/SmartLinks/Index.vue' });
const brand = { id: 'marca-1', name: 'Marca uno' };
const block = (id, label) => ({ id, type: 'link', label, url: `https://example.test/${id}`, media_id: null, data: null, visible_from: '', visible_until: '', visibility: 'visible' });
const link = (blocks) => ({ id: 'link-1', slug: 'marca-uno', title: 'Marca uno', bio: '', avatar_media_id: null, theme_color: '#123456', theme_mode: 'light', published: true, public_url: 'http://localhost/l/marca-uno', blocks });
const pageProps = {
    brand, link: link([block('b1', 'Tienda'), block('b2', 'Blog')]), stats: { views: 0, clicks: 0, subscribers: 0 }, images: [],
    defaults: { theme_color: '#123456', theme_mode: 'light', max_blocks: 20, timezone: 'Europe/Madrid' },
    subscribers: [], short_links: [{ id: 's1', code: 'abc', url: 'https://example.test', label: null, active: true, today: 0, last_7_days: 0, total: 0, daily: [], short_url: 'http://localhost/s/abc' }],
    social_networks: ['instagram'],
};
const labels = view => view.all('[data-testid="block-label"]').map(field => field.value);
const open = (t, respond, extra) => visitPage(t, { modules, page: modules.page.default, props: pageProps, routeName: 'smartlinks.index', respond, ...extra });

test('un error de validación al guardar conserva los bloques editados y los nuevos', async t => {
    const view = await open(t, () => ({ props: { ...structuredClone(pageProps), errors: { slug: 'Esa dirección ya está en uso.' } } }));
    await view.fill('[data-testid="block-label"]', 'Tienda de invierno');
    await view.click('Añadir enlace');
    await view.submit(view.find('form'));
    assert.match(view.text(), /Esa dirección ya está en uso/);
    assert.deepEqual(labels(view), ['Tienda de invierno', 'Blog', '']);
});

test('acortar un enlace en la misma página no toca los bloques sin guardar', async t => {
    const view = await open(t, () => ({ props: structuredClone(pageProps) }));
    await view.fill('[data-testid="block-label"]', 'Tienda de invierno');
    await view.fill('#short-url', 'https://example.test/oferta');
    await view.submit(view.find('[data-testid="short-links"] form'));
    assert.equal(view.requests[0].url.endsWith('/shortlinks.store'), true);
    assert.deepEqual(labels(view), ['Tienda de invierno', 'Blog']);
});

test('tras guardar se adoptan los identificadores y el orden que devuelve el servidor', async t => {
    const saved = { ...structuredClone(pageProps), link: link([block('b1', 'Tienda'), block('b2', 'Blog'), block('b3', 'Nuevo')]) };
    const view = await open(t, () => ({ props: saved }));
    await view.click('Añadir enlace');
    await view.submit(view.find('form'));
    assert.deepEqual(labels(view), ['Tienda', 'Blog', 'Nuevo']);
    await view.submit(view.find('form'));
    assert.deepEqual(view.requests[1].data.blocks.map(item => item.id), ['b1', 'b2', 'b3']);
});

test('cambiar de página con bloques sin guardar pide confirmación', async t => {
    const view = await open(t);
    await view.fill('[data-testid="block-label"]', 'Tienda de invierno');
    inertia.router.visit('/calendar');
    await settle();
    assert.match(document.querySelector('[data-testid="unsaved-guard"]').textContent, /sin guardar en tu SmartLink/);
    assert.equal(view.requests.length, 0);
});

test('mientras se guarda no se puede lanzar otra acción que interrumpa el guardado', async t => {
    const pending = Promise.withResolvers();
    const view = await open(t, () => pending.promise, { props: { ...structuredClone(pageProps), stats: { ...pageProps.stats, subscribers: 1 }, subscribers: [{ id: 'u1', email: 'ana@example.test', created_at: '2026-12-01T10:00:00Z' }] } });
    const actions = () => ['Guardar', 'Eliminar SmartLink', 'Acortar', 'Desactivar', 'Eliminar'].map(name => {
        const buttons = view.all('button').filter(node => node.textContent.trim() === name);
        assert.ok(buttons.length, name);
        return buttons.every(button => button.disabled);
    });
    assert.deepEqual(actions(), [false, false, false, false, false]);
    await view.submit(view.find('form'));
    assert.deepEqual(actions(), [true, true, true, true, true]);
    pending.resolve({ props: structuredClone(pageProps) });
    await settle();
    assert.equal(view.all('button').find(node => node.textContent.trim() === 'Guardar').disabled, false);
});

test('lo que se escribe mientras se guarda no se pierde ni se da por guardado', async t => {
    const pending = Promise.withResolvers();
    const view = await open(t, () => pending.promise);
    await view.fill('[data-testid="block-label"]', 'Tienda de invierno');
    await view.submit(view.find('form'));
    const title = view.all('label').find(node => node.textContent.trim() === 'Título').querySelector('input');
    await view.fill(title, 'Título escrito durante el guardado');
    pending.resolve({ props: { ...structuredClone(pageProps), link: { ...link([block('b1', 'Tienda de invierno'), block('b2', 'Blog')]), slug: 'marca-uno-2' } } });
    await settle();
    assert.equal(title.value, 'Título escrito durante el guardado');
    assert.equal(view.find('#sl-slug').value, 'marca-uno-2', 'lo que no se ha tocado sí adopta lo guardado');
    inertia.router.visit('/calendar');
    await settle();
    assert.ok(document.querySelector('[data-testid="unsaved-guard"]'), 'queda pendiente de guardar');
});

test('un bloque nuevo recibe su identificador aunque se edite otro mientras se guarda, y no pierde el foco', async t => {
    const pending = Promise.withResolvers();
    const view = await open(t, () => pending.promise);
    await view.click('Añadir enlace');
    await view.submit(view.find('form'));
    await view.click('Subir bloque 3');
    const field = view.all('[data-testid="block-label"]')[1];
    field.focus();
    await view.fill(field, 'Nuevo');
    pending.resolve({ props: { ...structuredClone(pageProps), link: link([block('b1', 'Tienda'), block('b2', 'Blog'), block('b3', '')]) } });
    await settle();
    assert.equal(document.activeElement, field, 'se sigue escribiendo en el mismo campo');
    await view.submit(view.find('form'));
    assert.deepEqual(view.requests[1].data.blocks.map(({ id, label }) => [id, label]), [['b1', 'Tienda'], ['b3', 'Nuevo'], ['b2', 'Blog']]);
});

test('tras eliminar el SmartLink se puede crear otro desde cero', async t => {
    const view = await open(t, request => request.method === 'delete' ? { props: { ...structuredClone(pageProps), link: null, stats: null } } : {});
    await view.click('Eliminar SmartLink');
    assert.deepEqual(labels(view), []);
    await view.submit(view.find('form'));
    assert.deepEqual(view.requests.at(-1).data.blocks, []);
    assert.equal(view.requests.at(-1).data.slug, '');
});
