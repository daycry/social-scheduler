import assert from 'node:assert/strict';
import test from 'node:test';
import { window } from './support/dom.mjs';
import { load, runtime, settle, visitPage } from './support/inertia-app.mjs';

const modules = await load({
    goals: 'Pages/Goals/Index.vue', webhooks: 'Pages/Webhooks/Index.vue', texts: 'Pages/SavedTexts/Index.vue', campaigns: 'Pages/Campaigns/Index.vue',
    crud: 'Composables/useCrudForm.js',
});
const document = window.document;
const brand = { id: 'marca-1', name: 'Marca uno', timezone: 'Europe/Madrid' };
const pagination = { current_page: 1, last_page: 1, per_page: 20, total: 2 };
const goal = (id, name) => ({
    id, name, kind: 'milestone', metric: 'followers', threshold: 500, social_account_id: null, account_name: null, account_requires_reconnection: false,
    enabled: true, mail_enabled: false, last_evaluated_at: null, last_value: null, last_period: null, last_expires_at: null,
});
const webhook = (id, name) => ({ id, name, url: 'https://receptor.example.test', events: ['post.published'], enabled: true, last_delivery: null });
const text = (id, title) => ({ id, title, kind: 'fragmento', body: `Cuerpo de ${title}`, brand_id: null, brand: null });
const campaign = (id, name) => ({ id, name, color: '#112233', starts_on: null, ends_on: null, archived: false, posts_count: 0, show_url: null });

const screens = {
    Objetivos: {
        page: 'goals', field: '#goal-name', route: 'goals', edit: '«Uno»', other: '«Dos»',
        props: { brands: [brand], brand, accounts: [], kinds: { milestone: 'Hito' }, metrics: { followers: 'Seguidores' }, limits: { min_integer: 1, min_decimal: 0.01, max: { milestone: 1000000 } }, pagination, goals: [goal('uno', 'Uno'), goal('dos', 'Dos')] },
    },
    Webhooks: {
        page: 'webhooks', field: '#webhook-name', route: 'webhooks', edit: 'Uno', other: 'Dos',
        props: { brands: [brand], brand, events: { 'post.published': 'Publicada' }, delivery_states: {}, max_per_user: 10, pagination, webhooks: [webhook('uno', 'Uno'), webhook('dos', 'Dos')] },
    },
    'Textos guardados': {
        page: 'texts', field: 'form input[type="text"]', route: 'saved-texts', edit: 'Uno', other: 'Dos',
        props: { brands: [brand], kinds: { fragmento: 'Fragmento' }, texts: [text('uno', 'Uno'), text('dos', 'Dos')] },
    },
    Campañas: {
        page: 'campaigns', field: '[data-testid="campaign-name"]', route: 'campaigns', edit: 'Uno', other: 'Dos',
        props: { brand, campaigns: [campaign('uno', 'Uno'), campaign('dos', 'Dos')] },
    },
};

for (const [name, screen] of Object.entries(screens)) {
    const open = (t, options = {}) => visitPage(t, { modules, page: modules[screen.page].default, props: screen.props, ...options });

    test(`${name}: abrir otro elemento con cambios sin guardar pregunta antes`, async t => {
        let discard = false;
        const view = await open(t, { confirm: () => discard });
        await view.click(`Editar ${screen.edit}`);
        assert.equal(view.find(screen.field).value, 'Uno');
        assert.equal(document.activeElement, view.find(screen.field), 'el foco va al formulario');
        assert.equal(view.asked.length, 0, 'sin cambios no se pregunta');
        await view.fill(screen.field, 'Uno retocado');

        await view.click(`Editar ${screen.other}`);
        assert.equal(view.asked.length, 1);
        assert.equal(view.find(screen.field).value, 'Uno retocado', 'cancelar conserva lo escrito');

        discard = true;
        await view.click(`Editar ${screen.other}`);
        assert.equal(view.find(screen.field).value, 'Dos');
    });

    test(`${name}: guardar envía la edición y deja el formulario listo para crear otro`, async t => {
        const view = await open(t);
        await view.click(`Editar ${screen.edit}`);
        await view.fill(screen.field, 'Uno nuevo');
        await view.submit(view.find('form'));
        const [request] = view.requests;
        assert.equal(request.method, 'put');
        assert.equal(request.url, `http://localhost/${screen.route}.update/uno`);
        assert.equal(request.data.name ?? request.data.title, 'Uno nuevo');
        assert.equal(view.find(screen.field).value, '');

        await view.click(`Editar ${screen.other}`);
        assert.equal(view.asked.length, 0, 'lo guardado ya no es un cambio pendiente');
    });

    test(`${name}: eliminar lo que se está editando vacía el formulario`, async t => {
        const view = await open(t);
        await view.click(`Editar ${screen.edit}`);
        await view.click(`Eliminar ${screen.edit}`);
        assert.equal(view.asked.length, 1);
        assert.equal(view.requests[0].method, 'delete');
        assert.equal(view.requests[0].url, `http://localhost/${screen.route}.destroy/uno`);
        assert.equal(view.find(screen.field).value, '');
    });

    test(`${name}: un rechazo conserva lo escrito y sigue editando`, async t => {
        const view = await open(t, { respond: () => ({ props: { errors: { [screen.page === 'texts' ? 'title' : 'name']: 'Ese nombre ya existe.' } } }) });
        await view.click(`Editar ${screen.edit}`);
        await view.fill(screen.field, 'Repetido');
        await view.submit(view.find('form'));
        assert.equal(view.find(screen.field).value, 'Repetido');
        assert.match(view.text(), /Ese nombre ya existe/);
        await view.submit(view.find('form'));
        assert.equal(view.requests.at(-1).method, 'put');
    });

    test(`${name}: eliminar otro elemento conserva lo que se está editando`, async t => {
        const view = await open(t);
        await view.click(`Editar ${screen.edit}`);
        await view.fill(screen.field, 'Uno retocado');
        await view.click(`Eliminar ${screen.other}`);
        assert.equal(view.requests[0].url, `http://localhost/${screen.route}.destroy/dos`);
        assert.equal(view.find(screen.field).value, 'Uno retocado');
        await view.submit(view.find('form'));
        assert.equal(view.requests[1].url, `http://localhost/${screen.route}.update/uno`);
    });

    test(`${name}: los errores de un elemento no pasan al siguiente`, async t => {
        const view = await open(t, { respond: () => ({ props: { errors: { [screen.page === 'texts' ? 'title' : 'name']: 'Ese nombre ya existe.' } } }) });
        await view.click(`Editar ${screen.edit}`);
        await view.submit(view.find('form'));
        assert.match(view.find('form').textContent, /Ese nombre ya existe/);
        await view.click(`Editar ${screen.other}`);
        assert.equal(view.find(screen.field).value, 'Dos');
        assert.doesNotMatch(view.find('form').textContent, /Ese nombre ya existe/);
    });

    test(`${name}: mientras guarda o elimina no se envía otra vez`, async t => {
        let release;
        const view = await open(t, { respond: () => new Promise(resolve => { release = () => resolve({}); }) });
        await view.click(`Editar ${screen.edit}`);
        await view.submit(view.find('form'));
        await view.submit(view.find('form'));
        assert.equal(view.requests.length, 1);
        release();
        await settle();

        await view.click(`Eliminar ${screen.other}`);
        await view.submit(view.find('form'));
        assert.deepEqual(view.requests.map(request => request.method), ['put', 'delete']);
        assert.equal(view.button(`Eliminar ${screen.other}`).disabled, true);
        release();
        await settle();
        assert.equal(view.button(`Eliminar ${screen.other}`).disabled, false);
    });
}

test('mientras la pantalla hace otra cosa, el formulario no edita, guarda ni elimina', async t => {
    const locked = runtime.ref(true);
    let crud;
    const view = await visitPage(t, { modules, page: { setup() {
        crud = modules.crud.useCrudForm({
            defaults: () => ({ name: '' }), values: item => ({ name: item.name }), locked, removal: () => ({ message: '¿Eliminar?' }),
            urls: { store: () => '/crear', update: id => `/editar/${id}`, destroy: id => `/eliminar/${id}` },
        });
        return () => runtime.h('p', 'Página');
    } } });
    const act = async () => { await crud.edit({ id: 'uno', name: 'Uno' }); crud.submit(); await crud.remove({ id: 'uno' }); await settle(); };
    await act();
    assert.equal(crud.editing.value, null);
    assert.equal(view.requests.length, 0);
    locked.value = false;
    await act();
    assert.equal(view.requests[0].url.endsWith('/editar/uno'), true);
});
