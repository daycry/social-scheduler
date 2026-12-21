import assert from 'node:assert/strict';
import test from 'node:test';
import { load, settle, visitPage } from './support/inertia-app.mjs';

const modules = await load({ page: 'Pages/Inbox/Index.vue' });
const comment = (id, author) => ({
    id, author, network: 'instagram', text: `Hola de ${author}`, commented_at: '2026-12-20T23:30:00Z', read: true, hidden: false, closed: false, can_hide: true,
    assigned_user_id: null, labels: [], notes: [], is_reply: false, account: 'Cuenta', post_text: null, post_url: null, my_replies: [],
});
const pageProps = {
    brand: { id: 'marca-1', name: 'Marca uno', timezone: 'Europe/Madrid' }, unread_count: 0,
    filters: { network: null, status: null, assigned: null, label: null, unread: false, hidden: null, has_notes: false },
    comments: { data: [comment('c1', 'Ana'), comment('c2', 'Berto')], prev_page_url: null, next_page_url: '/inbox?page=2' },
    accounts: [{ id: 'a1', brand_id: 'marca-1', network: 'instagram', name: 'Cuenta', can_read: true }],
    saved_replies: [{ id: 'r1', title: 'Gracias', body: 'Gracias por escribir' }],
};
const open = (t, respond) => visitPage(t, { modules, page: modules.page.default, props: pageProps, routeName: 'inbox.index', respond });
const row = (view, author) => view.all('li').find(item => item.textContent.includes(`Hola de ${author}`));
const box = (view, author) => row(view, author).querySelector('textarea[placeholder="Escribe tu respuesta…"]');
const answer = (view, author) => row(view, author).querySelector('[data-testid="reply-toggle"]');

test('cada comentario conserva su propio borrador y se envía el texto de su caja', async t => {
    const view = await open(t);
    await view.click(answer(view, 'Ana'));
    await view.fill(box(view, 'Ana'), 'Respuesta para Ana');
    await view.click(answer(view, 'Berto'));
    assert.equal(box(view, 'Ana').value, 'Respuesta para Ana');
    assert.equal(box(view, 'Berto').value, '');
    await view.fill(box(view, 'Berto'), 'Respuesta para Berto');
    await view.submit(box(view, 'Ana').closest('form'));
    assert.deepEqual(view.requests.map(({ url, data }) => [url.split('/').at(-1), data.text]), [['c1', 'Respuesta para Ana']]);
    assert.equal(box(view, 'Ana'), null);
    assert.equal(box(view, 'Berto').value, 'Respuesta para Berto');
});

test('cerrar la caja no pierde el borrador', async t => {
    const view = await open(t);
    await view.click(answer(view, 'Ana'));
    await view.fill(box(view, 'Ana'), 'A medias');
    await view.click(answer(view, 'Ana'));
    assert.equal(box(view, 'Ana'), null);
    await view.click(answer(view, 'Ana'));
    assert.equal(box(view, 'Ana').value, 'A medias');
});

test('un error de envío solo aparece en la respuesta afectada', async t => {
    const view = await open(t, () => ({ props: { errors: { text: 'La red ha rechazado el texto.' } } }));
    await view.click(answer(view, 'Ana'));
    await view.click(answer(view, 'Berto'));
    await view.fill(box(view, 'Ana'), 'Hola');
    await view.submit(box(view, 'Ana').closest('form'));
    assert.match(row(view, 'Ana').textContent, /La red ha rechazado el texto/);
    assert.doesNotMatch(row(view, 'Berto').textContent, /La red ha rechazado el texto/);
});

test('una respuesta guardada se aplica solo a su caja y se puede guardar la actual', async t => {
    const view = await open(t);
    await view.click(answer(view, 'Ana'));
    await view.click(answer(view, 'Berto'));
    await view.fill(row(view, 'Berto').querySelector('[data-testid="saved-select"]'), 'r1');
    assert.equal(box(view, 'Berto').value, 'Gracias por escribir');
    assert.equal(box(view, 'Ana').value, '');
    await view.click(row(view, 'Berto').querySelector('[data-testid="save-current"]'));
    assert.deepEqual(view.requests[0].data, { title: 'Gracias por escribir', body: 'Gracias por escribir' });
});

test('la selección para acciones en lote se limita a los comentarios visibles', async t => {
    const view = await open(t, request => request.method === 'get'
        ? { props: { filters: { ...pageProps.filters, unread: true }, comments: { data: [comment('c2', 'Berto'), comment('c3', 'Carla')], prev_page_url: null, next_page_url: null } } }
        : {});
    for (const author of ['Ana', 'Berto']) await view.click(row(view, author).querySelector('[data-testid="select-comment"]'));
    assert.match(view.find('[data-testid="batch-bar"]').textContent, /2 seleccionados/);
    await view.click(view.all('input[type="checkbox"]').find(input => input.closest('label')?.textContent.includes('Solo no leídos')));
    assert.match(view.find('[data-testid="batch-bar"]').textContent, /1 seleccionados/);
    await view.click('[data-testid="batch-close"]');
    assert.deepEqual(view.requests.at(-1).data, { action: 'close', ids: ['c2'] });
});

test('mientras se envía una respuesta no se puede lanzar otra acción que la interrumpa', async t => {
    const pending = Promise.withResolvers();
    const view = await open(t, () => pending.promise);
    for (const author of ['Ana', 'Berto']) {
        await view.click(answer(view, author));
        await view.fill(box(view, author), `Respuesta para ${author}`);
    }
    await view.click(row(view, 'Berto').querySelector('[data-testid="select-comment"]'));
    const send = author => [...row(view, author).querySelectorAll('button')].find(button => button.textContent.startsWith('Enviar respuesta'));
    send('Ana').focus();
    await view.click(send('Ana'));
    await view.click(send('Berto'));
    // Todo lo que inicia una visita queda deshabilitado; lo que solo cambia la pantalla, no.
    const local = /^(Responder|Añadir nota interna)/;
    const enabled = view.all('main button, main select, main input[type="checkbox"]').filter(node => !node.disabled && !local.test(node.textContent.trim()));
    assert.deepEqual([...new Set(enabled.map(node => node.dataset.testid))].sort(), ['saved-select', 'select-all', 'select-comment']);
    assert.equal(box(view, 'Berto').disabled, false, 'se puede seguir escribiendo');
    await view.click('Siguientes');
    assert.deepEqual(view.requests.map(({ url }) => new URL(url).pathname), ['/inbox.reply/c1']);

    pending.resolve({});
    await settle();
    assert.equal(box(view, 'Ana'), null);
    await view.click(send('Berto'));
    assert.deepEqual(view.requests.map(({ url }) => new URL(url).pathname), ['/inbox.reply/c1', '/inbox.reply/c2']);
});

test('al terminar una acción el foco sigue en el control que la lanzó', async t => {
    const view = await open(t);
    const button = row(view, 'Ana').querySelector('[data-testid="toggle-close"]');
    button.focus();
    await view.click(button);
    assert.equal(document.activeElement, row(view, 'Ana').querySelector('[data-testid="toggle-close"]'));
});

test('filtrar la bandeja conserva los borradores de los comentarios que dejan de verse', async t => {
    const only = (...authors) => ({ props: { comments: { data: pageProps.comments.data.filter(c => authors.includes(c.author)), prev_page_url: null, next_page_url: null } } });
    const answers = [only('Berto'), only('Ana', 'Berto')];
    const view = await open(t, () => answers.shift());
    await view.click(answer(view, 'Ana'));
    await view.fill(box(view, 'Ana'), 'A medias');
    const unread = () => view.find('[data-testid="filter-has-notes"]');
    await view.click(unread());
    assert.equal(row(view, 'Ana'), undefined);
    await view.click(unread());
    assert.equal(box(view, 'Ana').value, 'A medias');
});
