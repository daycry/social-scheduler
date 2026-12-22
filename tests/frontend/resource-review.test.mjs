import assert from 'node:assert/strict';
import test from 'node:test';
import { inertia, load, runtime, settle, visitPage, window } from './support/inertia-app.mjs';
import { mockApi } from './support/composer.mjs';

// Gestor de Recursos montado de verdad: volver atrás, salir con subidas, arrastre, lotes, menú de cada archivo y vistas previas.
const modules = await load({ page: 'Pages/Resources/Index.vue', polling: 'Composables/useThumbnailPolling.js', list: 'Composables/useResourcePage.js', filters: 'Composables/useResourceFilters.js' });
const asset = (id, name, extra = {}) => ({
    id, name, kind: 'image', mime: 'image/png', size: 10, status: 'listo', width: 10, height: 10, preview_url: `/ver/${id}`, thumbnail_url: `/mini/${id}`,
    resource_thumbnail_url: `/mini/${id}`, thumbnail_pending: false, download_url: `/bajar/${id}`, created_at: null, ...extra,
});
const folders = [{ id: 'verano', name: 'Verano', parent_id: null, files: 0 }];
const pageProps = (media) => ({ brand: { id: 'marca-1', name: 'Marca uno' }, initial: { media, folders, imports: [], has_more: false, next_cursor: null, quota: { used: 1, limit: 10 } }, filters: {}, limits: { image: 1048576, video: 536870912 }, drivePicker: null, giphy: { enabled: false } });
const open = (t, media, extra) => visitPage(t, { modules, page: modules.page.default, props: pageProps(media), url: '/brands.resources.index/marca-1', routeName: 'brands.resources.index', routeParams: { brand: 'marca-1' }, ...extra });
const fire = (target, type, init = {}) => {
    const event = new window.Event(type, { bubbles: true, cancelable: true });
    for (const [key, value] of Object.entries({ dataTransfer: { types: [], files: [], setData() {} }, ...init })) Object.defineProperty(event, key, { value });
    target.dispatchEvent(event);
    return event;
};
const files = { types: ['Files'], files: [] };
const dialog = () => document.querySelector('dialog[open]');

test('la entrada del historial no guarda el listado, para que volver atrás lo pida de nuevo', async t => {
    mockApi(t);
    await open(t, [asset('a', 'a.png')]);
    assert.equal(window.history.state.page.props.initial.media, undefined);
    assert.deepEqual(window.history.state.page.props.initial.folders, folders);
});

test('volver a pulsar «Recursos» con una subida en curso pregunta antes de cancelarla', async t => {
    const upload = Promise.withResolvers();
    mockApi(t, { 'brands.resources.upload': () => upload.promise });
    const view = await open(t, [asset('a', 'a.png')]);
    const input = view.find('input[type="file"]');
    Object.defineProperty(input, 'files', { value: [new File(['a'], 'b.png', { type: 'image/png' })] });
    input.dispatchEvent(new window.Event('change', { bubbles: true }));
    await settle();
    inertia.router.visit('/brands.resources.index/marca-1');
    await settle();
    assert.match(document.querySelector('[data-testid="unsaved-guard"]')?.textContent ?? '', /archivos subiendo/);
    assert.equal(view.requests.length, 0);
    // Una recarga que conserva la página no la desmonta: no pregunta.
    document.querySelector('[data-testid="unsaved-guard"] button').click();
    await settle();
    inertia.router.reload();
    await settle();
    assert.equal(view.requests.length, 1);
    upload.resolve({ status: 422, message: 'No' });
    await settle();
});

test('el aviso al soltar nombra la carpeta abierta cuando el puntero ya no está sobre otra', async t => {
    mockApi(t);
    const view = await open(t, [asset('a', 'a.png')]);
    const hint = () => view.text().match(/Suelta los archivos para subirlos a ([^.]*?) (?=Raíz|Verano|Marca)/)?.[0] ?? view.text();
    fire(view.find('ul[aria-label="Subcarpetas"] button'), 'dragover', { dataTransfer: files });
    await settle();
    assert.match(hint(), /subirlos a Verano/);
    fire(view.find('ul[aria-label="Archivos"]'), 'dragover', { dataTransfer: files });
    await settle();
    assert.doesNotMatch(hint(), /subirlos a Verano/);
});

test('sacar el puntero de la ventana no cancela el arrastre de un archivo propio', async t => {
    const calls = mockApi(t);
    const view = await open(t, [asset('a', 'a.png')]);
    fire(view.find('ul[aria-label="Archivos"] li'), 'dragstart');
    fire(window, 'dragleave', { relatedTarget: null });
    const folder = view.find('ul[aria-label="Subcarpetas"] button');
    assert.equal(fire(folder, 'dragover').defaultPrevented, true);
    fire(folder, 'drop');
    await settle();
    assert.deepEqual(calls.find(call => call.name === 'brands.resources.action')?.body, { action: 'move_media', media_id: 'a', parent_id: 'verano' });
});

test('«Usar en publicación» con un archivo no publicable dice el motivo y conserva la selección válida', async t => {
    mockApi(t, { 'brands.resources.batch': { succeeded: 1, failed: 1, results: [{ id: 'a', status: 200, reason: null }, { id: 'p', status: 409, reason: 'Solo puedes publicar imágenes y vídeos listos.' }] } });
    const view = await open(t, [asset('a', 'a.png'), asset('p', 'tarifas.pdf', { kind: 'pdf' })]);
    await view.click('Seleccionar a.png');
    await view.click('Seleccionar tarifas.pdf');
    await view.click('Usar en publicación');
    assert.doesNotMatch(view.text(), /undefined/);
    assert.match(view.text(), /1 archivo no se puede usar en una publicación:.*tarifas\.pdf: Solo puedes publicar/);
    assert.deepEqual(view.all('ul[aria-label="Archivos"] [aria-pressed="true"]').map(node => node.getAttribute('aria-label')), ['Seleccionar a.png']);
});

test('Escape cierra el menú de un archivo sin tocar la selección, y al cerrar un diálogo el foco vuelve a su botón', async t => {
    mockApi(t, { 'brands.resources.uses': { uses: [], total: 0 } });
    const view = await open(t, [asset('a', 'a.png')]);
    await view.click('Seleccionar a.png');
    const trigger = view.button('Acciones de a.png');
    const press = (node, key) => node.dispatchEvent(new window.KeyboardEvent('keydown', { key, bubbles: true, cancelable: true }));
    await view.click(trigger);
    const option = [...trigger.closest('li').querySelectorAll('.dropdown-item')].find(node => node.textContent === 'Renombrar');
    option.focus();
    press(option, 'Escape');
    await settle();
    assert.equal(trigger.getAttribute('aria-expanded'), 'false');
    assert.equal(view.button('Seleccionar a.png').getAttribute('aria-pressed'), 'true');

    for (const [name, close] of [['Renombrar', 'Cancelar'], ['Quitar de esta marca', 'Cancelar'], ['Ver detalle', 'Cerrar']]) {
        await view.click(trigger);
        const item = [...trigger.closest('li').querySelectorAll('.dropdown-item')].find(node => node.textContent === name);
        item.focus();
        await view.click(item);
        await settle(12);
        await view.click(view.button(close, dialog()));
        await settle();
        assert.equal(document.activeElement, trigger, `el foco tras «${name}»`);
    }
});

test('un lote que falla entero no pierde la recarga pendiente ni deja a la vista lo que ya no existe', async t => {
    let answer = { status: 404, results: [{ id: 'a', status: 404, reason: 'Recurso o carpeta no disponible.' }], succeeded: 0, failed: 1 };
    const calls = mockApi(t, { 'brands.resources.batch': () => answer, 'brands.resources.index': { media: [], folders, has_more: false, next_cursor: null } });
    const view = await open(t, [asset('a', 'a.png')]);
    const listed = () => calls.filter(call => call.name === 'brands.resources.index').length;
    await view.click('Seleccionar a.png');
    await view.click('Quitar de esta marca');
    await view.click(view.button('Confirmar', dialog()));
    await settle(12);
    assert.equal(listed(), 1);
    assert.equal(view.button('Seleccionar a.png'), undefined);
    assert.match(view.text(), /Recurso o carpeta no disponible/);
});

test('un lote que falla con un 500 hace la recarga que quedó pendiente mientras se enviaba', async t => {
    const answer = Promise.withResolvers();
    const calls = mockApi(t, { 'brands.resources.batch': () => answer.promise, 'brands.resources.index': { media: [asset('a', 'a.png'), asset('n', 'nueva.png')], folders, imports: [], has_more: false, next_cursor: null } });
    const view = await open(t, [asset('a', 'a.png')]);
    await view.click('Seleccionar a.png');
    await view.click('Quitar de esta marca');
    await view.click(view.button('Confirmar', dialog()));
    const sort = [...view.all('select')].find(node => [...node.options].some(option => option.value === 'name'));
    const before = sort.value;
    await view.fill(sort, 'name');
    await view.fill(sort, before);
    assert.equal(calls.some(call => call.name === 'brands.resources.index'), false);
    answer.resolve({ status: 500, results: [{ id: 'a', status: 500, reason: 'Error interno al procesar el archivo.' }], succeeded: 0, failed: 1 });
    await settle(12);
    assert.equal(calls.filter(call => call.name === 'brands.resources.index').length, 1);
    assert.ok(view.button('Seleccionar nueva.png'));
});

test('las vistas previas pendientes se consultan por archivo y una nueva reinicia los intentos', async t => {
    const requests = [];
    mockApi(t, { recursos: ({ url }) => { requests.push(url); return { media: [asset('b', 'b.png')] }; } });
    const list = modules.list.useResourcePage(() => '/recursos/x', () => ({ folder_id: 'verano' }), { media: [asset('a', 'a.png'), asset('b', 'b.png', { thumbnail_pending: true, thumbnail_url: null })] });
    await list.updateThumbnails(new AbortController().signal);
    assert.deepEqual([...new URL(requests[0], 'http://x').searchParams], [['folder_id', 'verano'], ['ids[]', 'b'], ['limit', '50']]);
    assert.equal(list.assets.value[1].thumbnail_pending, false);

    const tick = async (ms) => { t.mock.timers.tick(ms); for (let i = 0; i < 20; i++) await Promise.resolve(); };
    t.mock.timers.enable({ apis: ['setTimeout'] });
    const assets = runtime.ref([asset('a', 'a.png', { thumbnail_pending: true })]);
    let asked = 0;
    const host = document.createElement('div');
    const app = runtime.createApp({ setup() { modules.polling.useThumbnailPolling(assets, async () => { asked++; }); return () => null; } });
    app.mount(host);
    for (let i = 0; i < 20; i++) await tick(30000);
    assert.equal(asked, 10);
    assets.value = [asset('n', 'nueva.png', { thumbnail_pending: true }), ...assets.value];
    await runtime.nextTick();
    await tick(4000);
    assert.equal(asked, 11);
    app.unmount();
});

test('un tamaño mínimo de 0 no cuenta como filtro ni se envía', () => {
    for (const zero of [0, '0']) {
        const { filters, active, parameters } = modules.filters.useResourceFilters(runtime.ref('verano'));
        filters.min_size = zero;
        assert.equal(active.value, false);
        assert.deepEqual(parameters.value, { folder_id: 'verano' });
    }
});

test('«Descargar» no navega: no dispara el aviso de salida con subidas en curso', async t => {
    mockApi(t, { 'brands.resources.uses': { uses: [], total: 0 } });
    const view = await open(t, [asset('a', 'a.png')]);
    assert.ok(view.find('a[href="/bajar/a"]').hasAttribute('download'));
    await view.click('a.png');
    await settle(12);
    assert.ok(dialog().querySelector('a[href="/bajar/a"]').hasAttribute('download'));
});

test('Recursos dice el tamaño máximo de cada tipo antes de subir', async t => {
    mockApi(t);
    const view = await open(t, []);
    assert.match(view.text(), /Imágenes hasta 1 MB, vídeos hasta 512 MB/);
});
