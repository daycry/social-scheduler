import assert from 'node:assert/strict';
import { afterEach, test } from 'node:test';
import { load, runtime, settle, visitPage, inertia } from './support/inertia-app.mjs';

const modules = await load({
    layout: 'Layouts/AuthenticatedLayout.vue', composer: 'Layouts/ComposerLayout.vue', dialog: 'Components/ServerFailureDialog.vue',
    errors: 'Composables/serverErrors.js', library: 'Pages/Library/Index.vue',
});
const { router, useForm } = inertia;
let uninstall;
afterEach(() => { uninstall?.(); modules.errors.serverFailure.value = null; modules.errors.actionError.value = ''; });

function open(t, respond, { page, layout = modules.layout.default, showTraces, props } = {}) {
    uninstall = modules.errors.installServerErrors({ showTraces });
    return visitPage(t, {
        modules, beside: [modules.dialog.default], respond, props,
        page: page ?? { render: () => runtime.h(layout, null, { default: () => [
            runtime.h('button', { onClick: () => router.post('/publicar', {}, { preserveScroll: true }) }, 'Publicar'),
            runtime.h('button', { onClick: () => router.reload({ only: ['posts'] }) }, 'Sondear'),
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
