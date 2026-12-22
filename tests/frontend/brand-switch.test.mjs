import assert from 'node:assert/strict';
import test from 'node:test';
import { load, runtime, visitPage } from './support/inertia-app.mjs';

const modules = await load({ layout: 'Layouts/AuthenticatedLayout.vue' });
const page = { render: () => runtime.h(modules.layout.default, null, { default: () => 'Contenido' }) };

/** Página de partida → dirección a la que lleva elegir «Marca dos» (`marca-2`). */
const cases = {
    'importar un CSV': ['brands.posts.import.show', { brand: 'marca-1' }, '/brands/marca-1/posts/import', '/brands.posts.import.show/marca-2'],
    'editar la marca': ['brands.edit', { brand: 'marca-1' }, '/brands/marca-1/edit', '/brands.edit/marca-2'],
    'conexiones': ['brands.connections.index', { brand: 'marca-1' }, '/brands/marca-1/connections', '/brands.connections.index/marca-2'],
    'una pestaña de la marca': ['brands.show', { brand: 'marca-1', tab: 'identity' }, '/brands/marca-1?tab=identity', '/brands.show/marca-2/identity'],
    'el detalle de una campaña': ['campaigns.show', { id: 'campaña' }, '/campaigns/c1', '/campaigns.index/marca-2'],
    'el editor de un sitio': ['sites.edit', { site: 'sitio' }, '/sites/s1', '/sites.index/marca-2'],
    'el aviso manual de una publicación': ['posts.manual.show', { post: 'p1' }, '/posts/p1/manual', '/calendar.index/marca-2'],
    'un listado con filtros': ['calendar.index', {}, '/calendar?view=list&brand_id=marca-1', '/calendar?view=list&brand_id=marca-2'],
};

for (const [name, [routeName, routeParams, url, expected]] of Object.entries(cases)) {
    test(`cambiar de marca desde ${name} lleva a la marca elegida`, async t => {
        const view = await visitPage(t, { modules, page, url, routeName, routeParams });
        await view.click('Cambiar de marca');
        await view.click(view.all('button.dropdown-item').find(item => item.textContent.includes('Marca dos')));
        const target = new URL(view.requests[0].url, 'http://localhost');
        assert.equal(target.pathname + target.search, expected);
    });
}
