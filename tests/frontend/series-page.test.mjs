import assert from 'node:assert/strict';
import test from 'node:test';
import { load, visitPage } from './support/inertia-app.mjs';
import { mockApi } from './support/composer.mjs';

const modules = await load({ page: 'Pages/Series/Index.vue' });
const brand = (id, timezone) => ({ id, name: id, timezone, accounts: [{ id: `cuenta-${id}`, name: 'Cuenta', network: 'facebook', network_label: 'Facebook', content_types: [{ value: 'facebook_text', label: 'Texto' }] }] });
const props = { series: [], brands: [brand('marca-0', 'America/Los_Angeles'), brand('marca-1', 'Pacific/Auckland')] };

test('una serie nueva empieza hoy en la zona de la marca activa y el formulario se vacía al crearla', async t => {
    t.mock.timers.enable({ apis: ['Date'], now: new Date('2026-12-10T22:30:00Z') });
    const calls = mockApi(t, { 'workflow.series.store': { series: { generated: 4 } } });
    const view = await visitPage(t, { modules, page: modules.page.default, props, routeName: 'series.index' });
    assert.equal(view.find('#s-brand').value, 'marca-1');
    assert.equal(view.find('#s-start').value, '2026-12-11');
    await view.fill('#s-brand', 'marca-0');
    assert.equal(view.find('#s-start').value, '2026-12-10');
    await view.fill('#s-start', '2026-12-20');
    await view.fill('#s-brand', 'marca-1');
    assert.equal(view.find('#s-start').value, '2026-12-20'); // la fecha elegida a mano se respeta

    await view.fill('#s-text', 'Receta de la semana');
    await view.submit(view.find('#s-text').closest('form'));
    assert.equal(calls[0].body.text, 'Receta de la semana');
    assert.equal(view.find('#s-text').value, '');
    assert.equal(view.find('#s-brand').value, 'marca-1');
    assert.match(view.text(), /Serie creada con 4 publicaciones/);
});
