import assert from 'node:assert/strict';
import test from 'node:test';
import { load, visitPage } from './support/inertia-app.mjs';

const modules = await load({ page: 'Pages/Brands/Index.vue' });

test('eliminar una marca explica qué se pierde antes de confirmar', async t => {
    const view = await visitPage(t, { modules, page: modules.page.default, routeName: 'brands.index', confirm: () => false, props: { brands: [{ id: 'marca-1', name: 'Marca uno', timezone: 'Europe/Madrid', avatar_url: null }] } });
    await view.click('Eliminar la marca Marca uno');
    assert.match(view.asked[0].message, /Marca uno.*cuentas conectadas.*publicaciones.*programadas.*no se puede deshacer/is);
    assert.equal(view.requests.length, 0);
});
