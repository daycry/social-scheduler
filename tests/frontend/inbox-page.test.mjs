import assert from 'node:assert/strict';
import test from 'node:test';
import { load, visitPage } from './support/inertia-app.mjs';

const modules = await load({ page: 'Pages/Inbox/Index.vue' });
const comment = (id, author) => ({
    id, author, network: 'instagram', text: `Hola de ${author}`, commented_at: '2026-12-20T23:30:00Z', read: true, hidden: false, closed: false, can_hide: true,
    assigned_user_id: null, labels: [], notes: [], is_reply: false, account: 'Cuenta', post_text: null, post_url: null, my_replies: [],
});
const pageProps = {
    brand: { id: 'marca-1', name: 'Marca uno', timezone: 'Europe/Madrid' }, unread_count: 0,
    filters: { network: null, status: null, assigned: null, label: null, unread: false, hidden: null, has_notes: false },
    comments: { data: [comment('c1', 'Ana'), comment('c2', 'Berto')], prev_page_url: null, next_page_url: null },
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
