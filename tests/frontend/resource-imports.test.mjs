import assert from 'node:assert/strict';
import test from 'node:test';
import { load, settle, visitPage } from './support/inertia-app.mjs';
import { mockApi } from './support/composer.mjs';

// Importar desde URL en el gestor de Recursos montado de verdad: destino, progreso, motivo del fallo y llegada del archivo.
const modules = await load({ page: 'Pages/Resources/Index.vue' });
const folders = [{ id: 'verano', name: 'Verano', parent_id: null, files: 0 }];
const media = [{ id: 'a', name: 'a.png', kind: 'image', mime: 'image/png', size: 10, status: 'listo', thumbnail_pending: false }];
const pageProps = (imports = [], filters = {}) => ({
    brand: { id: 'marca-1', name: 'Marca uno' }, filters, limits: { image: 1, video: 1, audio: 1, pdf: 1 }, drivePicker: null, giphy: { enabled: true },
    initial: { media, folders, imports, has_more: false, next_cursor: null, quota: { used: 1, limit: 10 } },
});
const open = (t, props) => visitPage(t, { modules, page: modules.page.default, props, url: '/brands.resources.index/marca-1', routeName: 'brands.resources.index', routeParams: { brand: 'marca-1' } });
const pending = { id: 'i1', name: 'foto.png', status: 'pendiente', bytes: 0, total: 100, runs: 1, error: null, created_at: new Date().toISOString() };

test('importar guarda en la carpeta abierta y, al terminar, el archivo aparece', async t => {
    const realTimeout = globalThis.setTimeout;
    t.mock.method(globalThis, 'setTimeout', (callback, ms = 0, ...rest) => realTimeout(callback, ms / 50, ...rest)); // el sondeo espera 2 s
    const downloaded = Promise.withResolvers();
    const calls = mockApi(t, {
        'media.import-url': { asset: pending },
        'media.show': () => downloaded.promise,
        'brands.resources.index': { media: [{ ...media[0], id: 'i1', name: 'foto.png' }, ...media], folders, imports: [], next_cursor: null },
    });
    const view = await open(t, pageProps([], { folder_id: 'verano' }));
    assert.equal(view.find('[data-testid="media-import"]').closest('[hidden], [style*="none"]') !== null, true);
    await view.click('Importar');
    await view.fill('#media-import-url', 'https://example.test/foto.png');
    await view.click(view.button('Importar', view.find('[data-testid="media-import"]')));
    assert.deepEqual(calls.find((call) => call.name === 'media.import-url').body, { url: 'https://example.test/foto.png', brand_id: 'marca-1', folder_id: 'verano' });
    assert.match(view.find('[data-testid="media-import-item"]').textContent, /Importando foto\.png en Verano/);
    downloaded.resolve({ asset: { ...pending, status: 'listo' } });
    await new Promise((resolve) => realTimeout(resolve, 120));
    await settle();
    assert.equal(view.find('[data-testid="media-import-item"]'), null);
    assert.match(view.find('[aria-label="Archivos"]').textContent, /foto\.png/);
    assert.match(view.find('main').textContent, /«foto\.png» se ha importado en Verano\./);
});

test('las importaciones que ya conoce el servidor se ven con su motivo y se pueden descartar', async t => {
    const calls = mockApi(t, { 'media.show': { asset: pending } });
    const view = await open(t, pageProps([{ ...pending, folder_id: 'verano' }, { ...pending, id: 'i2', name: 'rota.png', status: 'invalido', error: 'El servidor respondió 404.', folder_id: null }]));
    const rows = [...document.querySelectorAll('[data-testid="media-import-item"]')];
    assert.match(rows[0].textContent, /Importando foto\.png en Verano/);
    assert.match(rows[1].textContent, /No se pudo importar rota\.png: El servidor respondió 404\./);
    await view.click('Descartar');
    assert.deepEqual(calls.filter((call) => call.method === 'DELETE').map((call) => call.url), ['/media.destroy/i2']);
    assert.equal(document.querySelectorAll('[data-testid="media-import-item"]').length, 1);
});

test('una importación descartada no reaparece con una recarga pedida antes', async t => {
    const refreshed = Promise.withResolvers();
    mockApi(t, { 'brands.resources.index': () => refreshed.promise });
    const broken = { ...pending, status: 'invalido', error: 'El servidor respondió 404.', folder_id: null };
    const view = await open(t, pageProps([broken]));
    await view.fill('select[id$="-sort"]', 'name');
    await view.click('Descartar');
    refreshed.resolve({ media, folders, imports: [broken], next_cursor: null });
    await settle(12);
    assert.equal(view.find('[data-testid="media-import-item"]'), null);
});
