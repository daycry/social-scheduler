import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { load, runtime, settle, visitPage, inertia } from './support/inertia-app.mjs';

const modules = await load({ sessionRoutes: 'lib/sessionRoutes.js' });
const { router } = inertia;
const CALENDAR = { uri: 'calendar', methods: ['GET', 'HEAD'] };

async function open(t, routes, answer) {
    const config = { url: 'http://localhost', port: null, defaults: {}, routes };
    t.after(modules.sessionRoutes.installSessionRoutes(config));
    const seen = [];
    const headers = [];
    const kept = [];
    const stop = router.on('before', ({ detail: { visit } }) => headers.push({ ...visit.headers }));
    t.after(stop);
    await visitPage(t, {
        modules, page: { render: () => runtime.h('p', 'Acceso') },
        pages: { Panel: { setup() { seen.push(Object.keys(config.routes)); const page = inertia.usePage(); return () => { kept.push('sessionRoutes' in page.props); return runtime.h('p', 'Panel'); }; } } },
        respond: () => ({ component: 'Panel', url: '/dashboard', props: answer }),
    });
    router.post('/login');
    await settle();
    return { config, headers, seen, kept };
}

test('al entrar en la cuenta, las rutas que faltaban están antes de pintar la página', async t => {
    const { config, headers, seen, kept } = await open(t, { login: { uri: 'login' } }, { sessionRoutes: { 'calendar.index': CALENDAR, logout: { uri: 'logout' } } });

    assert.equal(headers[0]['X-Guest-Routes'], '1');
    assert.deepEqual(seen, [['login', 'calendar.index', 'logout']]);
    assert.deepEqual(config.routes['calendar.index'], CALENDAR);
    assert.deepEqual(kept, [false]); // no se queda en el historial

    router.get('/otra');
    await settle();
    assert.equal(headers[1]['X-Guest-Routes'], undefined);
});

test('una página abierta con sesión ya tiene sus rutas y no las pide', async t => {
    const { headers } = await open(t, { logout: { uri: 'logout' }, 'calendar.index': CALENDAR }, {});

    assert.equal(headers[0]['X-Guest-Routes'], undefined);
});

test('con solo las rutas públicas, volver a una página privada la pide de nuevo; con sesión, no', t => {
    const { window } = globalThis;
    const config = { routes: {} };
    let reloads = 0;
    let seen = 0;
    const privatePage = { page: { props: { auth: { user: { id: 'u1' } } } } };
    const go = state => window.dispatchEvent(Object.assign(new window.Event('popstate'), { state }));
    window.history.replaceState(privatePage, '');
    t.after(modules.sessionRoutes.installSessionRoutes(config, { reload: () => reloads++ }));
    const inertiaListener = () => seen++;
    window.addEventListener('popstate', inertiaListener);
    t.after(() => window.removeEventListener('popstate', inertiaListener));
    assert.equal(window.history.state, null, 'el documento recién servido sin sesión no usa la página guardada');

    go(privatePage);
    assert.deepEqual([reloads, seen], [1, 0]);
    go({ page: { props: { auth: { user: null } } } });
    go(null);
    assert.deepEqual([reloads, seen], [1, 2]);

    config.routes.logout = { uri: 'logout' };
    go(privatePage);
    assert.deepEqual([reloads, seen], [1, 3]);
});

test('la aplicación instala las rutas de sesión antes que Inertia', () => {
    const app = readFileSync(new URL('../../resources/js/app.js', import.meta.url), 'utf8');
    const installed = app.indexOf('\ninstallSessionRoutes(Ziggy);');
    assert.ok(installed > 0 && installed < app.indexOf('\ncreateInertiaApp('));
});
