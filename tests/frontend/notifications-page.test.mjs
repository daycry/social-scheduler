import assert from 'node:assert/strict';
import test from 'node:test';
import { load, visitPage } from './support/inertia-app.mjs';

const modules = await load({ page: 'Pages/Notifications/Index.vue' });

test('el aviso de una autolista dice qué pasa y lleva a las autolistas', async t => {
    const notification = { id: 'n1', type: 'autolist_failed', url: 'http://localhost/autolists', message: 'La lista «Ofertas» no ha podido publicar.', read_at: null, created_at: '2026-12-20T10:00:00Z' };
    const view = await visitPage(t, { modules, page: modules.page.default, props: { notifications: [notification], pagination: { has_more: false, cursor: null, next_cursor: null } }, routeName: 'notifications.index' });
    assert.match(view.text(), /Una autolista necesita atención/);
    assert.equal(view.button('Ver autolistas').getAttribute('href'), 'http://localhost/autolists');
});
