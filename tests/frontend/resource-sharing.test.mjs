import assert from 'node:assert/strict';
import test from 'node:test';
import { load, visitPage } from './support/inertia-app.mjs';
import { mockApi } from './support/composer.mjs';

// «Añadir a otra marca» desde la selección y desde el detalle, con el gestor de Recursos montado de verdad.
const modules = await load({ page: 'Pages/Resources/Index.vue' });
const media = ['a', 'b'].map((id) => ({ id, name: `${id}.png`, kind: 'image', mime: 'image/png', size: 10, status: 'listo', thumbnail_pending: false }));
const brands = [{ id: 'marca-1', name: 'Marca uno' }, { id: 'marca-2', name: 'Marca dos' }];
const open = (t, own = brands, filters = {}) => visitPage(t, {
    modules, page: modules.page.default, url: '/brands.resources.index/marca-1', routeName: 'brands.resources.index', routeParams: { brand: 'marca-1' },
    props: {
        shell: { brands: own }, brand: brands[0], filters, limits: { image: 1, video: 1, audio: 1, pdf: 1 }, drivePicker: null, giphy: { enabled: false },
        initial: { media, folders: [], imports: [], has_more: false, next_cursor: null, quota: { used: 1, limit: 10 } },
    },
});
const dialog = () => [...document.querySelectorAll('dialog[open]')].at(-1);

test('el lote se añade a la marca elegida, en su raíz, y sigue en la actual', async t => {
    const calls = mockApi(t, { 'brands.resources.batch': { results: [{ id: 'a', status: 200, reason: null }, { id: 'b', status: 404, reason: 'Recurso o carpeta no disponible.' }], succeeded: 1, failed: 1 }, 'brands.resources.index': { media, folders: [], imports: [] } });
    const view = await open(t);
    await view.click('Seleccionar visibles');
    await view.click('Añadir a otra marca');
    const brand = dialog().querySelector('select');
    assert.deepEqual([...brand.options].map((option) => option.textContent.trim()), ['Elige una marca', 'Marca dos']);
    assert.equal(brand.required, true);
    assert.match(dialog().textContent, /raíz de los Recursos de la marca que elijas/);
    await view.fill(brand, 'marca-2');
    await view.submit(dialog().querySelector('form'));
    const [call] = calls.filter((item) => item.name === 'brands.resources.batch');
    assert.match(call.url, /marca-2/);
    assert.deepEqual(call.body, { operation: 'attach', media_ids: ['a', 'b'], parent_id: null });
    assert.match(view.text(), /1 archivo añadido a Marca dos\./);
    assert.match(view.text(), /b\.png: Recurso o carpeta no disponible\./);
    assert.equal(view.all('[aria-label="Archivos"] > li').length, 2);
});

test('el detalle también lo ofrece; con la marca por elegir', async t => {
    mockApi(t, { 'brands.resources.uses': { uses: [], total: 0 } });
    const view = await open(t);
    await view.click('a.png');
    await view.click(view.button('Añadir a otra marca', dialog()));
    assert.match(document.querySelector('dialog[aria-labelledby="batch-title"]').textContent, /Elige una marca/);
});

test('con una sola marca no se ofrece', async t => {
    mockApi(t, { 'brands.resources.uses': { uses: [], total: 0 } });
    const view = await open(t, [brands[0]]);
    await view.click('Seleccionar visibles');
    assert.equal(view.button('Añadir a otra marca'), undefined);
    await view.click('a.png');
    assert.equal(view.button('Añadir a otra marca', dialog()), undefined);
});
