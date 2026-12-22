import assert from 'node:assert/strict';
import test from 'node:test';
import { load, runtime, settle, shared, visitPage, window } from './support/inertia-app.mjs';

const modules = await load({ page: 'Pages/Calendar/Index.vue', failures: 'Composables/serverErrors.js' });
const id = n => `0f3b2c1a-0000-4000-8000-00000000000${n}`;
const post = (n, extra = {}) => ({
    id: id(n), brand_id: 'marca-1', brand_name: 'Marca uno', text: `Publicación número ${n}`, has_notes: false, status: 'programada', status_label: 'Programada',
    editable: true, can_publish_now: true, approval_status: null, approval_signature: null, series_id: null, can_retry: true, retry_blocked: null, has_manual: true, manual_pending: false,
    targets: [{ network: 'facebook', network_label: 'Facebook', account_name: 'Página', content_type: 'facebook_text', content_label: 'Texto', status: 'programada', status_label: 'Programada', error_message: null, status_note: null, external_url: null, manual: false, manual_pending: false }],
    scheduled_at: '2026-12-10T09:00:00Z', local_date: `2026-12-1${n}`, local_time: '10:00', local_datetime: `2026-12-1${n}T10:00`, ...extra,
});
const props = (view, items, extra = {}) => ({
    view, date: '2026-12-10', from: '2026-12-01', to: '2026-12-31', timezone: 'Europe/Madrid', prev: '2026-11-10', next: '2027-01-10', today: '2026-12-10',
    items, undated: [], truncated: false, brands: [{ id: 'marca-1', name: 'Marca uno', timezone: 'Europe/Madrid' }], networks: [{ value: 'facebook', label: 'Facebook' }],
    filters: { brand_id: 'marca-1', network: null, status: null, q: null }, views: [], active_view: null, marketing_dates: [], feed: { active: false, url: null, generated_at: null }, ...extra,
});
const open = (t, view, items, { respond, ...extra } = {}) => visitPage(t, { modules, page: modules.page.default, props: props(view, items, extra), url: '/calendario', routeName: 'calendar.index', respond });
const publish = async (view, label) => {
    await view.click(label);
    await view.click(view.button('Publicar ahora', document.querySelector('[data-testid="publish-now-confirm"]')));
};
const sending = view => view.all('[role="status"]').filter(node => node.textContent.trim() === 'Enviando…').length;
const event = (node, type) => { node.dispatchEvent(new window.Event(type, { bubbles: true, cancelable: true })); return settle(); };

for (const [name, answer] of Object.entries({ 'un error 500': { status: 500, html: '<h1>Error</h1>' }, 'un corte de red': { offline: true } })) {
    test(`tras ${name} al publicar, la tarjeta deja de decir «Enviando…»`, async t => {
        const view = await open(t, 'list', [post(1)], { respond: () => answer });
        t.after(modules.failures.installServerErrors({ showTraces: false }));
        await publish(view, 'Publicar ahora «Publicación número 1» (2026-12-11 10:00)');
        assert.equal(new URL(view.requests[0].url).pathname, `/posts.publish-now/${id(1)}`);
        assert.equal(sending(view), 0);
    });
}

test('cada envío estrena sus vueltas de sondeo y al agotarse se libera la tarjeta', async t => {
    const view = await open(t, 'list', [post(1), post(2)]);
    const flush = async () => { for (let i = 0; i < 12; i++) await new Promise(resolve => setImmediate(resolve)); await runtime.nextTick(); };
    t.mock.timers.enable({ apis: ['setTimeout', 'setInterval'] });
    const press = async label => {
        view.button(label).click();
        await flush();
        view.button('Publicar ahora', document.querySelector('[data-testid="publish-now-confirm"]')).click();
        await flush();
    };
    const wait = async rounds => { for (let i = 0; i < rounds; i++) { t.mock.timers.tick(4000); await flush(); } };
    await press('Publicar ahora «Publicación número 1» (2026-12-11 10:00)');
    await wait(12);
    assert.equal(sending(view), 1);
    await press('Publicar ahora «Publicación número 2» (2026-12-12 10:00)');
    await wait(12);
    assert.equal(sending(view), 2);
    await wait(6);
    assert.equal(sending(view), 0);
});

test('la fecha de la lista se aplica al salir del campo, no con cada cambio parcial', async t => {
    const view = await open(t, 'list', [post(1)]);
    const field = view.find('input[type="datetime-local"]');
    for (const value of ['2026-12-02T10:00', '2026-12-21T10:00']) {
        await view.fill(field, value);
        await event(field, 'change');
    }
    assert.equal(view.requests.length, 0);
    await event(field, 'blur');
    assert.deepEqual(view.requests.map(request => request.data), [{ scheduled_at: '2026-12-21T10:00' }]);
    assert.equal(field.value, '2026-12-11T10:00'); // el servidor no la aceptó: vuelve la guardada

    await view.fill(field, '');
    await event(field, 'blur');
    assert.equal(view.requests.length, 1);
    assert.equal(field.value, '2026-12-11T10:00');
});

test('una tarjeta soltada fuera del calendario no se reprograma con el siguiente objeto que se suelte', async t => {
    const view = await open(t, 'month', [post(1)]);
    const card = view.find('article');
    await event(card, 'dragstart');
    await event(card, 'dragend');
    await event(view.all('.grid-cols-7')[1].children[0], 'drop');
    assert.equal(view.requests.length, 0);

    await event(card, 'dragstart');
    await event(view.all('.grid-cols-7')[1].children[0], 'drop');
    assert.equal(view.requests.length, 1);
});

for (const view of ['week', 'month', 'list']) {
    test(`en la vista ${view} ningún control se anuncia con un identificador interno`, async t => {
        const page = await open(t, view, [post(1)], { undated: [post(2, { local_date: null, local_time: null, local_datetime: null, scheduled_at: null, text: '' })] });
        const names = page.all('[aria-label]').map(node => node.getAttribute('aria-label'));
        assert.ok(names.some(name => name.includes('«Publicación número 1» (2026-12-11 10:00)')));
        if (view === 'list') assert.ok(names.includes('Seleccionar «Sin texto» (Sin fecha)'));
        assert.deepEqual(names.filter(name => /[0-9a-f]{8}-/.test(name)), []);
    });
}

test('los filtros y las vistas guardadas muestran las etiquetas de estados y redes, no su valor interno', async t => {
    const view = await open(t, 'list', [post(1)], {
        shell: { ...shared.shell, networks: [{ value: 'facebook', label: 'Facebook' }] },
        views: [{ id: 'v1', name: 'Fallos', filters: { network: 'facebook', status: 'fallida', view: 'list' }, is_default: false }],
    });
    const options = [...view.find('select[aria-label="Estado"]').options].map(option => option.textContent.trim());
    assert.deepEqual(options, ['Todos los estados', 'Borrador', 'Programada', 'Publicando', 'Procesando', 'Publicada', 'Con error']);
    await view.click('[data-testid="views-open"]');
    assert.match(view.find('[data-testid="view-row"]').textContent, /Facebook · Con error · lista/);
});

test('vaciar la búsqueda con la «×» quita el filtro', async t => {
    const view = await open(t, 'list', [post(1)], { filters: { brand_id: 'marca-1', network: null, status: null, q: 'oferta' } });
    const search = view.find('input[type="search"]');
    search.value = '';
    await event(search, 'search');
    assert.equal(view.requests.length, 1);
    assert.doesNotMatch(view.requests[0].url, /q=/);
});

test('el menú de vistas atrapa el foco y se cierra con un clic fuera, salvo en su propia confirmación', async t => {
    const view = await open(t, 'list', [post(1)], { views: [{ id: 'v1', name: 'Fallos', filters: { view: 'list' }, is_default: false }] });
    const menu = () => view.find('[data-testid="views-menu"]');
    const pointer = target => event(target, 'pointerdown');
    await view.click('[data-testid="views-open"]');
    assert.ok(menu().contains(document.activeElement));
    const items = [...menu().querySelectorAll('button, input')].filter(el => !el.disabled);
    items.at(-1).focus();
    items.at(-1).dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Tab', bubbles: true, cancelable: true }));
    assert.equal(document.activeElement, items[0]);
    const confirmation = document.body.appendChild(document.createElement('dialog'));
    t.after(() => confirmation.remove());
    confirmation.setAttribute('open', '');
    await pointer(confirmation);
    assert.ok(menu(), 'responder a «¿Eliminar la vista?» no cierra el menú');
    await pointer(document.body);
    assert.equal(menu(), null);
});

test('publicar dos tarjetas seguidas no vuelve a ofrecer la primera, que el servidor puede haber aceptado', async t => {
    const answers = [Promise.withResolvers(), Promise.withResolvers()];
    let calls = 0;
    const view = await open(t, 'list', [post(1), post(2)], { respond: request => request.method === 'post' ? answers[calls++].promise : { props: { items: [post(1, { status: 'publicada', can_publish_now: false }), post(2)] } } });
    await publish(view, 'Publicar ahora «Publicación número 1» (2026-12-11 10:00)');
    t.mock.timers.enable({ apis: ['setTimeout', 'setInterval'] });
    const flush = async () => { for (let i = 0; i < 12; i++) await new Promise(resolve => setImmediate(resolve)); await runtime.nextTick(); };
    view.button('Publicar ahora «Publicación número 2» (2026-12-12 10:00)').click();
    await flush();
    view.button('Publicar ahora', document.querySelector('[data-testid="publish-now-confirm"]')).click();
    await flush();
    assert.equal(calls, 2);
    assert.equal(sending(view), 2, 'la primera sigue «Enviando…»');
    t.mock.timers.tick(4000); // el sondeo trae su estado real
    await flush();
    assert.equal(sending(view), 1);
});

test('el rechazo de una tarjeta no libera otra que sigue enviándose', async t => {
    const answers = [Promise.withResolvers(), Promise.withResolvers()];
    let calls = 0;
    const view = await open(t, 'list', [post(1), post(2)], { respond: () => answers[calls++].promise });
    await publish(view, 'Publicar ahora «Publicación número 1» (2026-12-11 10:00)');
    await publish(view, 'Publicar ahora «Publicación número 2» (2026-12-12 10:00)');
    assert.equal(sending(view), 2);
    answers[1].resolve({ props: { flash: { success: null, error: 'La publicación 2 no se puede publicar.' } } });
    await settle();
    assert.equal(view.button('Publicar ahora «Publicación número 1» (2026-12-11 10:00)'), undefined, 'la primera puede estar publicándose');
    assert.ok(view.button('Publicar ahora «Publicación número 2» (2026-12-12 10:00)'));
    assert.equal(sending(view), 1);
});

test('Escape cierra el menú de vistas aunque el foco se haya perdido, pero no con un diálogo encima', async t => {
    const view = await open(t, 'list', [post(1)], { views: [{ id: 'v1', name: 'Fallos', filters: { view: 'list' }, is_default: false }] });
    const menu = () => view.find('[data-testid="views-menu"]');
    const escape = async () => { document.body.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true })); await settle(); };
    await view.click('[data-testid="views-open"]');
    await view.click('[data-testid="view-rename"]');
    assert.equal(document.activeElement, view.find('[data-testid="view-rename-input"]'));
    await view.click(view.button('Cancelar', menu()));
    assert.equal(document.activeElement, view.find('[data-testid="view-rename"]'));

    document.activeElement.blur();
    const modal = document.body.appendChild(document.createElement('dialog'));
    t.after(() => modal.remove());
    modal.setAttribute('open', '');
    await escape();
    assert.ok(menu());
    modal.removeAttribute('open');
    await escape();
    assert.equal(menu(), null);
    assert.equal(document.activeElement, view.find('[data-testid="views-open"]'));
});

test('semana y mes colocan cada publicación en su celda, en orden, y con su propia tarjeta', async t => {
    const items = [
        post(1, { local_time: '10:00', local_datetime: '2026-12-11T10:00' }),
        post(2, { local_date: '2026-12-11', local_time: '10:45', approval_status: 'pendiente', series_id: 'serie', has_notes: true }),
        post(3, { local_time: '00:15' }),
    ];
    const texts = node => [...node.querySelectorAll('article')].map(card => card.querySelector('.text-foreground.line-clamp-1, .text-foreground.line-clamp-2').textContent.trim());
    const filled = view => view.all('.border-l').map(texts).filter(cards => cards.length);
    const marketing_dates = [{ date: '2026-12-11', name: 'Día señalado' }, { date: '2026-12-11', name: 'Otro día' }];

    const week = await open(t, 'week', items, { from: '2026-12-07', to: '2026-12-13', marketing_dates });
    // La semana recorre las horas de arriba abajo.
    assert.deepEqual(filled(week), [['Publicación número 3'], ['Publicación número 1', 'Publicación número 2']]);
    assert.equal(week.all('[data-testid="marketing-date"]').length, 2);
    const marked = week.all('article')[2];
    assert.deepEqual([...marked.querySelectorAll('[data-testid]')].map(node => node.dataset.testid), ['approval-badge', 'series-badge', 'notes-indicator']);

    const month = await open(t, 'month', items, { marketing_dates });
    assert.deepEqual(filled(month), [['Publicación número 1', 'Publicación número 2'], ['Publicación número 3']]);
    assert.equal(month.all('[data-testid="marketing-date"]').length, 2);
});

test('en la semana, arrastrar una tarjeta a otra franja la reprograma a esa hora', async t => {
    const locked = post(3, { editable: false, can_publish_now: false });
    const view = await open(t, 'week', [post(1), locked]);
    const card = n => view.all('article').find(node => node.textContent.includes(`Publicación número ${n}`));
    assert.equal(card(1).getAttribute('draggable'), 'true');
    assert.equal(card(3).getAttribute('draggable'), 'false');
    const own = card(1).parentElement;
    const nextDay = own.nextElementSibling;

    await event(card(3), 'dragstart');
    await event(nextDay, 'drop');
    await event(card(1), 'dragstart');
    await event(own, 'drop');
    assert.equal(view.requests.length, 0, 'ni una bloqueada ni la que vuelve a su sitio');

    await event(card(1), 'dragstart');
    await event(nextDay, 'drop');
    assert.equal(view.requests.length, 1);
    assert.equal(new URL(view.requests[0].url).pathname, `/posts.reschedule/${id(1)}`);
    assert.deepEqual(view.requests[0].data, { scheduled_at: '2026-12-12T10:00' });
});

test('las acciones masivas llevan una clave que se repite solo al reenviar el mismo lote', async t => {
    const sent = [];
    t.mock.method(globalThis, 'fetch', async (url, init) => {
        sent.push({ url, key: new Headers(init.headers).get('Idempotency-Key'), body: JSON.parse(init.body) });
        if (sent.length === 1) throw new TypeError('Failed to fetch');
        return Response.json({ ok: 1, failed: 0, results: [] });
    });
    const view = await open(t, 'list', [post(1)]);
    await view.click('[aria-label="Seleccionar «Publicación número 1» (2026-12-11 10:00)"]');
    const run = () => view.click('[data-testid="batch-run"]');
    await run();
    assert.match(view.find('[data-testid="batch-error"]').textContent, /No se pudo conectar/);
    await run();
    await view.fill('[data-testid="batch-days"]', '2');
    await run();
    assert.deepEqual(sent.map(request => request.body.shift_days), [1, 1, 2]);
    assert.match(sent[0].key, /^web-.{8,}/);
    assert.equal(sent[1].key, sent[0].key);
    assert.notEqual(sent[2].key, sent[0].key);
});
