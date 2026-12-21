import assert from 'node:assert/strict';
import test from 'node:test';
import { inertia, load, settle, visitPage, window } from './support/inertia-app.mjs';
import { composerProps, mockApi } from './support/composer.mjs';

const modules = await load({ page: 'Pages/Posts/Compose.vue' });
const open = (t, { respond, ...props } = {}) => visitPage(t, { modules, page: modules.page.default, props: composerProps(props), url: '/redactar', routeName: 'brands.posts.create', respond });
const menuItem = (view, label) => view.all('[role="menuitem"]').find(item => item.textContent.trim() === label);
const network = view => view.all('button').find(button => button.getAttribute('aria-label')?.startsWith('Facebook') || /Página uno/.test(button.textContent));
const dialog = name => document.querySelector(`[data-testid="${name}"]`);
const imported = (status, extra = {}) => ({ asset: { id: 'img-1', name: 'foto.jpg', kind: 'image', status, bytes: 10, total: 100, runs: 1, ...extra } });

test('una importación en curso impide guardar y avisa al salir', async t => {
    mockApi(t, { 'media.import-url': imported('pendiente'), 'media.show': imported('pendiente') });
    const view = await open(t);
    await view.fill('#media-import-url', 'https://example.test/foto.jpg');
    await view.click('Importar');
    assert.equal(menuItem(view, 'Guardar borrador').disabled, true);
    assert.equal(menuItem(view, 'Guardar como plantilla').disabled, true);
    assert.match(view.find('[data-testid="uploading-note"]').textContent, /importación/);
    inertia.router.visit('/calendario');
    await settle();
    assert.match(dialog('unsaved-guard').textContent, /importándose/);
    assert.equal(view.requests.length, 0);

    await view.click(view.button('Seguir editando', dialog('unsaved-guard')));
    await view.click('Cancelar la importación de foto.jpg');
    assert.equal(menuItem(view, 'Guardar borrador').disabled, false);
});

test('mientras se pide la importación de un GIF tampoco se guarda', async t => {
    const pending = Promise.withResolvers();
    mockApi(t, { 'media.import-url': () => pending.promise, 'media.show': imported('pendiente') });
    const view = await open(t);
    await view.fill('#media-import-url', 'https://example.test/foto.jpg');
    await view.click('Importar');
    assert.equal(menuItem(view, 'Guardar borrador').disabled, true);
    pending.resolve({ status: 422, message: 'Ese enlace no es una imagen.' });
    await settle();
    assert.equal(menuItem(view, 'Guardar borrador').disabled, false);
    assert.match(view.find('[data-testid="media-import-error"]').textContent, /no es una imagen/);
});

test('«Publicar ahora» pide confirmación antes de enviar', async t => {
    mockApi(t);
    const view = await open(t);
    await view.click(network(view));
    await view.fill('textarea', 'Texto de prueba');
    await view.click('Más acciones de publicación');
    await view.click(menuItem(view, 'Publicar ahora'));
    assert.equal(view.requests.length, 0);
    assert.match(dialog('publish-now-confirm').textContent, /Texto de prueba.*Facebook/s);
    await view.click(view.button('Cancelar', dialog('publish-now-confirm')));
    assert.equal(dialog('publish-now-confirm'), null);
    assert.equal(view.requests.length, 0);

    await view.click(menuItem(view, 'Publicar ahora'));
    await view.click(view.button('Publicar ahora', dialog('publish-now-confirm')));
    assert.equal(view.requests.length, 1);
    assert.equal(view.requests[0].data.publish_now, true);
});

test('«Ir» abre el texto común aunque esté abierta la pestaña de una red', async t => {
    mockApi(t, { 'brands.posts.validate': { status: 422, errors: { text: ['El texto no puede quedar vacío.'] } } });
    const view = await open(t);
    await view.click(network(view));
    await view.click('Editar por red');
    await view.click(view.all('[role="tab"]').at(-1));
    assert.equal(view.find('#text'), null);
    await new Promise(resolve => setTimeout(resolve, 600));
    await view.click('Ir al control con el error: El texto no puede quedar vacío.');
    assert.equal(document.activeElement.id, 'text');
});

const press = async (target, key, options = {}) => { target.dispatchEvent(new window.KeyboardEvent('keydown', { key, bubbles: true, cancelable: true, ...options })); await settle(); };
const pointer = async target => { target.dispatchEvent(new window.MouseEvent('pointerdown', { bubbles: true, cancelable: true })); await settle(); };

for (const [name, opener, dialog] of [
    ['emoji', 'Insertar emoji', 'Selector de emoji'],
    ['textos guardados', 'Textos guardados', 'Textos guardados'],
    ['hashtags', 'Hashtags', 'Hashtags sugeridos'],
    ['fecha y hora', 'Elegir fecha y hora', 'Elegir fecha y hora'],
]) {
    test(`el desplegable de ${name} atrapa el foco, y Escape y un clic fuera lo cierran`, async t => {
        mockApi(t, { 'brands.posts.validate': { ok: true }, 'brands.hashtags': { available: false, reason: 'Sin histórico', min_uses: 2, tags: [] } });
        const view = await open(t);
        const panel = () => view.find(`[role="dialog"][aria-label="${dialog}"]`);
        await view.click(opener);
        assert.ok(panel().contains(document.activeElement), 'el foco entra');
        const items = [...panel().querySelectorAll('a[href], button, input, select')].filter(el => !el.disabled && el.tabIndex >= 0);
        items.at(-1).focus();
        await press(items.at(-1), 'Tab');
        assert.equal(document.activeElement, items[0]);
        await press(items[0], 'Tab', { shiftKey: true });
        assert.equal(document.activeElement, items.at(-1));
        await press(document.activeElement, 'Escape');
        assert.equal(panel(), null);
        assert.equal(document.activeElement, view.button(opener), 'el foco vuelve al botón');

        await view.click(opener);
        await pointer(panel());
        assert.ok(panel(), 'un clic dentro no lo cierra');
        await pointer(view.find('#text'));
        assert.equal(panel(), null, 'un clic fuera lo cierra');
    });
}

test('un emoji se inserta en el cursor del texto', async t => {
    mockApi(t, { 'brands.posts.validate': { ok: true } });
    const view = await open(t);
    await view.fill('#text', 'Hola mundo');
    view.find('#text').setSelectionRange(4, 4);
    await view.click('Insertar emoji');
    await view.fill('#emoji-search', 'fuego');
    await view.click('Fuego');
    assert.equal(view.find('#text').value, 'Hola🔥 mundo');
    assert.equal(view.find('[data-testid="emoji-picker"]'), null);
});
