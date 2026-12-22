import assert from 'node:assert/strict';
import { afterEach, test } from 'node:test';
import { load, runtime, settle, visitPage, inertia } from './support/inertia-app.mjs';

const modules = await load({
    layout: 'Layouts/AuthenticatedLayout.vue', composer: 'Layouts/ComposerLayout.vue', dialog: 'Components/ServerFailureDialog.vue',
    errors: 'Composables/serverErrors.js', polling: 'Composables/reloadProps.js', creation: 'Composables/useStudioCreation.js', library: 'Pages/Library/Index.vue', studio: 'Pages/Studio/Index.vue',
});
const { router, useForm } = inertia;
let uninstall;
afterEach(() => { uninstall?.(); modules.errors.serverFailure.value = null; modules.errors.actionError.value = ''; });

function open(t, respond, { page, pages, layout = modules.layout.default, showTraces, props, resolve } = {}) {
    uninstall = modules.errors.installServerErrors({ showTraces });
    return visitPage(t, {
        modules, beside: [modules.dialog.default], respond, pages, props, resolve,
        page: page ?? { render: () => runtime.h(layout, null, { default: () => [
            runtime.h('button', { onClick: () => router.post('/publicar', {}, { preserveScroll: true }) }, 'Publicar'),
            runtime.h('button', { onClick: () => { void modules.polling.reloadProps(['posts'])(new AbortController().signal); } }, 'Sondear'),
            runtime.h('button', { onClick: () => router.reload({ only: ['posts'] }) }, 'Actualizar estado'),
            runtime.h('button', { onClick: () => useForm({ text: '' }).post('/formulario') }, 'Formulario'),
        ] }) },
    });
}
const dialog = () => document.querySelector('[data-testid="server-failure"]');
const banner = view => view.find('[data-testid="action-error"]').textContent.trim();

for (const layout of ['layout', 'composer']) {
    test(`el motivo del rechazo de una acción sin formulario se anuncia en la página (${layout})`, async t => {
        const reply = { props: { errors: { access: 'Define una contraseña antes de publicar.', pages: 'Falta una imagen.' } } };
        const view = await open(t, () => reply, { layout: modules[layout].default });
        await view.click('Publicar');
        assert.match(banner(view), /Define una contraseña antes de publicar\. Falta una imagen\./);
        assert.equal(view.all('[data-testid="action-error"] [role="alert"]').some(node => node.textContent.includes('Define una contraseña')), true);
        await view.click('Cerrar error');
        assert.equal(banner(view), '');
    });
}

test('sin mensajes, los avisos no ocupan sitio y su región sigue lista para anunciar', async t => {
    for (const layout of ['layout', 'composer']) {
        const view = await open(t, () => ({}), { layout: modules[layout].default });
        for (const banner of view.all('[data-testid="action-error"], [data-testid="flash"]')) {
            assert.equal(banner.className, 'sr-only');
            assert.ok(banner.querySelector('[role="alert"]'));
        }
        uninstall();
    }
});

test('la siguiente acción retira el error anterior', async t => {
    let failing = true;
    const view = await open(t, () => failing ? { props: { errors: { id: 'La red no responde.' } } } : {});
    await view.click('Publicar');
    assert.match(banner(view), /La red no responde/);
    failing = false;
    await view.click('Publicar');
    assert.equal(banner(view), '');
});

test('los errores de un formulario no se repiten en el aviso general', async t => {
    const view = await open(t, () => ({ props: { errors: { text: 'Escribe un texto.' } } }));
    await view.click('Formulario');
    assert.equal(banner(view), '');
});

for (const [status, title, detail] of [
    [403, 'No tienes permiso', /no puede hacer esto/], [404, 'No se ha encontrado', /ya no existe/], [419, 'La sesión ha caducado', /Recarga la página/],
    [429, 'Demasiados intentos', /Espera 12 segundos/], [500, 'No se pudo completar la acción', /en el servidor/], [503, 'Servicio no disponible', /mantenimiento/],
]) {
    test(`una respuesta ${status} se explica en un diálogo en español sin mostrar la página recibida`, async t => {
        const view = await open(t, () => ({ status, html: '<h1>Server Error at /srv/app/secret.php</h1>', headers: { 'retry-after': '12' } }));
        await view.click('Publicar');
        assert.equal(dialog().getAttribute('role'), 'alertdialog');
        assert.equal(dialog().querySelector('h2').textContent, title);
        assert.match(dialog().textContent, detail);
        assert.doesNotMatch(document.body.innerHTML, /secret\.php/);
        assert.equal([...dialog().querySelectorAll('button')].some(button => button.textContent === 'Recargar la página'), status === 419);
        await view.click(view.button('Cerrar', dialog()));
        assert.equal(dialog(), null);
    });
}

test('un conflicto que responde en JSON muestra su propio mensaje', async t => {
    const view = await open(t, () => ({ status: 409, html: { message: 'El contenido ha cambiado desde que lo revisaste.' } }));
    await view.click('Publicar');
    assert.match(dialog().textContent, /El contenido ha cambiado/);
});

test('un corte de red se avisa, pero no durante un sondeo en segundo plano', async t => {
    const view = await open(t, () => ({ offline: true }));
    await view.click('Sondear');
    assert.equal(dialog(), null);
    await view.click('Publicar');
    assert.match(dialog().textContent, /Revisa tu conexión/);
});

test('un sondeo que recibe un error interno no abre ningún diálogo', async t => {
    const view = await open(t, () => ({ status: 500, html: '<h1>Error</h1>' }));
    await view.click('Sondear');
    assert.equal(dialog(), null);
    assert.equal(document.querySelector('iframe'), null);
});

for (const [name, answer, detail] of [['un error interno', { status: 500, html: '<h1>Error</h1>' }, /en el servidor/], ['un corte de red', { offline: true }, /Revisa tu conexión/]]) {
    test(`una recarga pedida por la persona avisa de ${name}`, async t => {
        const view = await open(t, () => answer);
        await view.click('Actualizar estado');
        assert.match(dialog().textContent, detail);
    });
}

test('el fallo de un sondeo durante una acción no se atribuye a la acción, y el de la acción sí se avisa', async t => {
    const pending = Promise.withResolvers();
    const view = await open(t, request => request.method === 'post' ? pending.promise : { status: 500, html: '<h1>Error</h1>' });
    await view.click('Publicar');
    await view.click('Sondear');
    assert.equal(view.requests.length, 2);
    assert.equal(dialog(), null);
    pending.resolve({ status: 500, html: '<h1>Error</h1>' });
    await settle();
    assert.match(dialog().textContent, /en el servidor/);
});

test('las miniaturas pendientes del Estudio se piden en segundo plano: si el servidor falla, no se interrumpe a nadie', async t => {
    const wait = globalThis.setTimeout;
    let poll;
    t.mock.method(globalThis, 'setTimeout', (callback, delay, ...rest) => delay === 8000 ? void (poll = callback) : wait(callback, delay, ...rest));
    const design = { id: 'd1', name: 'Diseño', thumbnail_status: 'pending', width: 1080, height: 1080, updated_at: '2026-12-10T10:00:00Z', access: {}, tags: [] };
    const view = await open(t, () => ({ status: 500, html: '<h1>Error</h1>' }), { page: modules.studio.default, props: { brand: { id: 'marca-1', name: 'Marca uno', timezone: 'Europe/Madrid' }, designs: { designs: [design], total: 1, has_more: false, next_cursor: null }, folders: [], filters: {}, templateKit: {} } });
    poll();
    await settle();
    assert.equal(view.requests.length, 1);
    assert.equal(dialog(), null);
});

test('si no se puede descargar el editor de un diseño recién creado, solo lo explica su propio aviso, que ofrece recargar', async t => {
    let creation;
    const page = { setup() {
        creation = modules.creation.useStudioCreation({
            getBrandId: () => 'marca-1', save: async () => ({ href: '/editor', message: 'Diseño creado.' }), router, busy: runtime.ref(false), error: runtime.ref(''),
        });
        return () => runtime.h('button', { onClick: () => creation.create() }, 'Crear');
    } };
    const view = await open(t, () => ({ component: 'Studio/Editor', url: '/editor' }), {
        page, resolve: (component, name) => name === 'Studio/Editor' ? modules.errors.announceDownload(Promise.reject(new TypeError('Failed to fetch dynamically imported module'))) : component,
    });
    await view.click('Crear');
    assert.match(creation.openDesignError.value, /No se pudo abrir el editor.*recarga la página/);
    assert.equal(dialog(), null);
});

for (const [name, answer] of [['un corte de red', { offline: true }], ['un error interno', { status: 500, html: '<h1>Error</h1>' }]]) {
    test(`abrir un diseño recién creado explica ${name} en su propio aviso, sin un diálogo encima`, async t => {
        let creation;
        const page = { setup() {
            creation = modules.creation.useStudioCreation({
                getBrandId: () => 'marca-1', save: async () => ({ href: '/editor', message: 'Diseño creado.' }), router, busy: runtime.ref(false), error: runtime.ref(''),
            });
            return () => runtime.h('button', { onClick: () => creation.create() }, 'Crear');
        } };
        const view = await open(t, () => answer, { page });
        await view.click('Crear');
        assert.match(creation.openDesignError.value, /No se pudo abrir el editor/);
        assert.equal(dialog(), null);
    });
}

test('el aviso de una acción rechazada no acompaña a la página anterior', async t => {
    const view = await open(t, request => request.method === 'get' ? { url: new URL(request.url).pathname } : { url: '/segunda', props: { errors: { id: 'La red no responde.' } } });
    for (const url of ['/primera', '/segunda']) {
        router.visit(url);
        await settle();
    }
    await view.click('Publicar');
    assert.match(banner(view), /La red no responde/);
    window.history.back();
    await new Promise(resolve => setTimeout(resolve, 50));
    await settle();
    assert.equal(window.location.pathname, '/primera');
    assert.equal(banner(view), '');
});

test('si no se puede descargar el código de una página, se explica y se ofrece recargar', async t => {
    const view = await open(t, () => ({ component: 'Otra', url: '/otra' }), {
        resolve: (component, name) => name === 'Otra' ? modules.errors.announceDownload(Promise.reject(new TypeError('Failed to fetch dynamically imported module'))) : component,
    });
    router.visit('/otra', { onFinish: () => {} });
    await settle();
    assert.equal(dialog().querySelector('h2').textContent, 'No se pudo abrir');
    assert.ok(view.button('Recargar la página', dialog()));
});

test('«Usar» una plantilla solo crea un borrador aunque se pulse dos veces y muestra el motivo si falla', async t => {
    const pending = Promise.withResolvers();
    const template = { id: 't1', name: 'Oferta', text: 'Hola', brand_id: 'marca-1', media: [], targets: [] };
    const view = await open(t, () => pending.promise, { page: modules.library.default, props: { brand: { id: 'marca-1', name: 'Marca uno' }, templates: [template], pagination: { has_more: false, cursor: null, next_cursor: null }, csrfToken: 'x' } });
    const use = () => view.all('button').find(button => /^(Usar|Creando…) la plantilla Oferta$/.test(button.textContent));
    use().click();
    await settle(2);
    assert.equal(use().disabled, true);
    use().click();
    pending.resolve({ props: { errors: { template: 'La plantilla ya no es válida.' } } });
    await settle();
    assert.equal(view.requests.length, 1);
    assert.match(banner(view), /La plantilla ya no es válida/);
    assert.equal(use().disabled, false);
});

test('una página de la aplicación con estado de error se pinta en lugar de abrir el diálogo', async t => {
    const view = await open(t, () => ({ status: 400, component: 'Consentimiento', url: '/oauth/authorize', props: {} }), {
        page: { render: () => runtime.h('button', { onClick: () => useForm({}).post('/confirm-password') }, 'Confirmar') },
        pages: { Consentimiento: { render: () => runtime.h('p', 'El cliente no está registrado') } },
    });
    await view.click('Confirmar');
    assert.match(view.text(), /El cliente no está registrado/);
    assert.equal(dialog(), null);
});

const newVersion = () => ({ status: 409, html: '', headers: { 'x-inertia-location': 'http://localhost/', 'x-inertia-version': 'nueva' } });

test('con una versión nueva publicada, un sondeo ofrece recargar una sola vez', async t => {
    const view = await open(t, newVersion);
    await view.click('Sondear');
    assert.match(dialog().textContent, /Hay una versión nueva/);
    assert.ok(view.button('Recargar la página', dialog()));
    await view.click(view.button('Cerrar', dialog()));
    await view.click('Sondear');
    assert.equal(dialog(), null);
});

test('con una versión nueva publicada, una recarga pedida por la persona avisa siempre', async t => {
    const view = await open(t, newVersion);
    for (let time = 0; time < 2; time++) {
        await view.click('Actualizar estado');
        assert.match(dialog().textContent, /Hay una versión nueva/);
        await view.click(view.button('Cerrar', dialog()));
    }
});

test('un sondeo lento no deshace en pantalla el resultado de una acción posterior', async t => {
    const slow = Promise.withResolvers();
    const view = await open(t, request => request.method === 'post' ? { props: { posts: 'nuevo' } } : slow.promise, {
        props: { posts: 'viejo' },
        page: { props: ['posts'], render() { return [
            runtime.h('i', this.posts),
            runtime.h('button', { onClick: () => { void modules.polling.reloadProps(['posts'])(new AbortController().signal); } }, 'Sondear'),
            runtime.h('button', { onClick: () => router.post('/publicar', {}, { preserveState: true }) }, 'Publicar'),
        ]; } },
    });
    await view.click('Sondear');
    await view.click('Publicar');
    slow.resolve({ props: { posts: 'viejo' } });
    await settle();
    assert.equal(view.find('i').textContent, 'nuevo');
});

test('un error de programación en una visita silenciosa no se oculta', () => {
    const { onNetworkError } = modules.errors.silent({});
    assert.equal(onNetworkError(new TypeError('fallo de código')), true);
});
