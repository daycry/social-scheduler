import assert from 'node:assert/strict';
import test from 'node:test';
import { load, visitPage } from './support/inertia-app.mjs';

const modules = await load({ goals: 'Pages/Goals/Index.vue', webhooks: 'Pages/Webhooks/Index.vue' });
const pagination = { has_more: false, next_cursor: null, limit: 20, cursor: null };
const brands = [{ id: 'marca-1', name: 'Marca uno', timezone: 'Pacific/Auckland' }, { id: 'marca-2', name: 'Marca dos', timezone: 'Europe/Madrid' }];
const screens = {
    goals: { route: 'goals.index', picker: '#goals-brand', name: '#goal-name', empty: 'Aún no hay objetivos', remove: 'Eliminar «Hito»', props: {
        goals: [], accounts: [], kinds: { milestone: 'Hito', drop: 'Caída', token_expiry: 'Caducidad' }, metrics: { followers: 'Seguidores', engagement: 'Interacción' },
        limits: { min_integer: 1, min_decimal: 0.01, max: { milestone: 10, drop: 100, token_expiry: 60 } },
    }, item: { goals: [{ id: 'g1', name: 'Hito', kind: 'milestone', metric: 'followers', threshold: 5, social_account_id: null, enabled: true, mail_enabled: false, account_name: null, account_requires_reconnection: false, last_value: null, last_period: null, last_evaluated_at: null, last_expires_at: null }] } },
    webhooks: { route: 'webhooks.index', picker: '#webhooks-brand', name: '#webhook-name', empty: 'Aún no hay webhooks', remove: 'Eliminar Receptor', props: {
        webhooks: [], events: { 'post.published': 'Publicada' }, delivery_states: { delivered: 'Entregado' }, max_per_user: 5,
    }, item: { webhooks: [{ id: 'w1', name: 'Receptor', url: 'https://hooks.example.test', events: ['post.published'], enabled: true, last_delivery: { status: 'delivered', attempts: 1, http_status: 200, reason: null, next_attempt_at: null, updated_at: '2026-12-10T22:30:00Z' } }] } },
};
const open = (t, key, props = {}, options = {}) => visitPage(t, { modules, page: modules[key].default, routeName: screens[key].route, props: { brands, brand: brands[0], pagination, ...screens[key].props, ...props }, ...options });

for (const [key, screen] of Object.entries(screens)) {
    test(`${key}: cambiar de marca pide confirmación si hay cambios y deja la marca actual al cancelar`, async t => {
        const view = await open(t, key, {}, { confirm: () => false });
        await view.fill(screen.name, 'Sin guardar');
        await view.fill(screen.picker, 'marca-2');
        assert.equal(view.asked.length, 1);
        assert.equal(view.requests.length, 0);
        assert.equal(view.find(screen.picker).value, 'marca-1');
        assert.equal(view.find(screen.name).value, 'Sin guardar');
    });

    test(`${key}: sin cambios, elegir otra marca abre su lista`, async t => {
        const view = await open(t, key);
        await view.fill(screen.picker, 'marca-2');
        assert.equal(view.asked.length, 0);
        assert.match(view.requests[0].url, /brand_id=marca-2/);
    });

    test(`${key}: el estado vacío y el botón de eliminar son los de toda la aplicación`, async t => {
        const empty = await open(t, key);
        assert.match(empty.text(), new RegExp(screen.empty));
        const view = await open(t, key, screen.item);
        assert.ok(view.button(screen.remove).classList.contains('btn-danger-outline'));
    });
}

test('las fechas de entrega de un webhook usan la zona de la marca', async t => {
    const view = await open(t, 'webhooks', screens.webhooks.item);
    assert.match(view.text(), /Actualizado: 11\/12\/26, 11:30/);
});
