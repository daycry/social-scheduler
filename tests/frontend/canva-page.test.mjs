import assert from 'node:assert/strict';
import test from 'node:test';
import { load, settle, visitPage } from './support/inertia-app.mjs';
import { mockApi } from './support/composer.mjs';

const modules = await load({ page: 'Pages/Canva/Index.vue' });
const available = { available: true, reason: null };

test('los campos de una plantilla de Canva que llegan tarde no sustituyen a los de la elegida', async t => {
    const slow = Promise.withResolvers();
    const dataset = name => ({ fields: [{ name, type: 'text', supported: true }] });
    mockApi(t, {
        'canva.designs.index': { items: [], continuation: null }, 'media.index': { media: [] },
        'canva.templates.index': { items: [{ id: 'A', title: 'Plantilla A' }, { id: 'B', title: 'Plantilla B' }], continuation: null },
        'canva.templates.dataset': ({ url }) => url.endsWith('/A') ? slow.promise : dataset('titular_b'),
    });
    const view = await visitPage(t, { modules, page: modules.page.default, routeName: 'canva.index', routeParams: { brand: 'marca-1' }, props: {
        brand: { id: 'marca-1', name: 'Marca uno' }, focus: null, jobs: [], documents: { media: [], has_more: false, next_cursor: null },
        canva: { configured: true, connected: true, status: 'active', features: ['exports', 'send', 'brand_templates', 'autofill'].map(key => ({ key, label: key, ...available })) },
    } });
    const pick = title => `Rellenar ${title}`;
    await view.click(pick('Plantilla A'));
    await view.click(pick('Plantilla B'));
    assert.match(view.element.innerHTML, /titular_b/);
    slow.resolve(dataset('titular_a'));
    await settle();
    assert.match(view.element.innerHTML, /titular_b/);
    assert.doesNotMatch(view.element.innerHTML, /titular_a/);
});
