import assert from 'node:assert/strict';
import test from 'node:test';
import { load, runtime, settle, visitPage } from './support/inertia-app.mjs';
import { mockApi } from './support/composer.mjs';

const modules = await load({
    ai: 'Components/Studio/StudioAiPanel.vue', image: 'Components/Studio/StudioImageJob.vue', collab: 'Components/Studio/StudioCollabPanel.vue',
    composer: 'Composables/useAiStatus.js', layers: 'Studio/layers.js',
}, { 'Components/Composer/MediaLibraryPicker.vue': '<template><div /></template>' });
const host = (component, props) => ({ setup() { modules.composer.provideAiStatus?.(); return () => runtime.h(component, props); } });
const show = (t, component, props) => visitPage(t, { modules, page: host(component, props) });
const flush = async () => { for (let i = 0; i < 25; i++) await new Promise(resolve => setImmediate(resolve)); await runtime.nextTick(); };

const aiStatus = {
    configured: true, quota: null, text: { enabled: true, vision: true, remaining: 5 },
    providers: [{ id: 'openai', name: 'OpenAI', configured: true, remaining: 5, capabilities: ['generate'], models: [] }],
};
const aiProps = { brandId: 'marca-1', designId: 'dis-1', revision: 1, isTemplate: true, assets: [{ id: 'img-1', kind: 'image', name: 'Foto' }], active: true };

test('«Crear diseño» no crea dos diseños con un doble clic', async t => {
    const pending = Promise.withResolvers();
    const calls = mockApi(t, {
        'ai.status': aiStatus.text, 'studio.ai.status': aiStatus,
        'studio.ai-text': { result: { revision: 1, rows: [{ item: 'Café', fields: { titulo: 'Café' } }] } },
        'studio.designs.instantiate': () => pending.promise,
    });
    const view = await show(t, modules.ai.default, aiProps);
    const list = view.find('#ai-list');
    await view.fill(list, 'Café');
    await view.click(list.parentElement.querySelector('button'));
    const create = view.button('Crear diseño');
    await view.click(create);
    await view.click(create);
    assert.equal(calls.filter(call => call.name === 'studio.designs.instantiate').length, 1);
    assert.equal(create.disabled, true);
    pending.resolve({ design: { id: 'nuevo' } });
    await settle();
    assert.ok(view.button('Abrir diseño creado'));
});

test('el seguimiento de una imagen de IA se espacia y se detiene si el servidor no responde', async t => {
    let failing = true;
    const calls = mockApi(t, {
        'ai.status': aiStatus.text, 'studio.ai.status': aiStatus,
        'studio.ai-jobs.store': { job: { id: 'job-1', kind: 'generate', status: 'queued', output_assets: [] } },
        'studio.ai-jobs.show': () => failing ? { status: 500, message: 'Fallo temporal' } : { job: { id: 'job-1', kind: 'generate', status: 'ready', output_assets: [{ id: 'img-9', name: 'Nueva', kind: 'image', preview_url: '/x' }] } },
    });
    const view = await show(t, modules.ai.default, aiProps);
    const polls = () => calls.filter(call => call.name === 'studio.ai-jobs.show').length;
    await view.fill(view.all('textarea')[0], 'Una taza de café');
    t.mock.timers.enable({ apis: ['setTimeout'] });
    view.all('button').find(button => /^Generar/.test(button.textContent.trim()) && !button.disabled).click();
    await flush();
    for (let i = 0; i < 10; i++) { t.mock.timers.tick(1500); await flush(); }
    assert.ok(polls() > 1 && polls() < 6, `${polls()} consultas en 15 s`);
    for (let i = 0; i < 80; i++) { t.mock.timers.tick(15000); await flush(); }
    const stopped = polls();
    for (let i = 0; i < 10; i++) { t.mock.timers.tick(15000); await flush(); }
    assert.equal(polls(), stopped);

    failing = false;
    view.button('Volver a consultar').click();
    await flush();
    t.mock.timers.tick(1500);
    await flush();
    assert.equal(polls(), stopped + 1);
    assert.match(view.text(), /Listo/);
});

test('quitar el fondo sigue consultando mientras se procesa y permite reintentar tras un error', async t => {
    const answers = [{ job: { id: 'job-1', status: 'processing' } }, { status: 500, message: 'Sin conexión con el servicio.' }, { job: { id: 'job-1', status: 'ready', output_asset: { id: 'img-2', preview_url: '/img-2' } } }];
    const created = Promise.withResolvers();
    const calls = mockApi(t, { 'studio.image-jobs.store': () => created.promise, 'studio.image-jobs.show': () => answers.shift() });
    const view = await show(t, modules.image.default, { brandId: 'marca-1', sourceId: 'img-1', sourceName: 'Foto', requestToken: 1 });
    t.mock.timers.enable({ apis: ['setTimeout'] });
    const wait = async ms => { t.mock.timers.tick(ms); await flush(); };
    created.resolve({ job: { id: 'job-1', status: 'queued' } });
    await flush();
    await wait(1500);
    assert.match(view.text(), /Separando el sujeto/);
    await wait(3000);
    assert.match(view.text(), /Sin conexión con el servicio/);
    view.button('Volver a consultar imagen').click();
    await flush();
    await wait(1500);
    assert.ok(view.button('Añadir imagen sin fondo'));
    assert.equal(calls.filter(call => call.name === 'studio.image-jobs.show').length, 3);
});

const comment = { id: 'c1', parent_id: null, page_id: 'p1', element_id: 'el_9f8e7d', body: 'Más grande', author_name: 'Ana', created_at: '2026-12-01T23:30:00Z', resolved: false };
const collabProps = {
    designId: 'dis-1', access: { is_owner: true, can_comment: true }, timezone: 'Pacific/Auckland', pageId: 'p1', elementId: 'el_9f8e7d',
    pages: [{ id: 'p1', name: 'Portada', elements: [{ id: 'el_9f8e7d', label: 'Título principal' }] }],
};

test('los comentarios nombran la capa y usan la zona de la marca, también al caducar un enlace', async t => {
    const calls = mockApi(t, {
        'studio.comments.index': { comments: [comment, { ...comment, id: 'c2', element_id: 'el_borrado' }] }, 'studio.shares.index': { shares: [] }, 'studio.links.index': { links: [] }, 'studio.versions.index': { versions: [] },
        'studio.links.store': { link: { id: 'l1', url: 'http://localhost/d/x' } },
    });
    const view = await show(t, modules.collab.default, collabProps);
    assert.match(view.text(), /Portada · Título principal/);
    assert.match(view.text(), /Portada · elemento eliminado/);
    assert.doesNotMatch(view.text(), /el_9f8e7d|el_borrado/);
    assert.match(view.text(), /2 dic,? 12:30/);

    await view.fill('#collab-link-expires', '2026-12-20');
    await view.submit(view.find('#collab-link-expires').closest('form'));
    const { body } = calls.find(call => call.name === 'studio.links.store');
    assert.equal(body.expires_at, '2026-12-20T10:59:59.000Z');
});

test('si el portapapeles falla, el texto alternativo lo dice', async t => {
    mockApi(t, { 'ai.status': aiStatus.text, 'studio.ai.status': aiStatus, 'studio.ai-text': { result: { alt: 'Una taza' } } });
    const view = await show(t, modules.ai.default, aiProps);
    await view.fill('#ai-alt-source', 'img-1');
    await view.click('Sugerir texto alternativo');
    await view.click('Copiar');
    assert.match(view.text(), /No se ha podido copiar/);
});

test('los comentarios de una capa agrupada la nombran', async t => {
    mockApi(t, { 'studio.comments.index': { comments: [comment] }, 'studio.shares.index': { shares: [] }, 'studio.links.index': { links: [] }, 'studio.versions.index': { versions: [] } });
    const pages = modules.layers.commentPages({ pages: [{ id: 'p1', name: '', elements: [{ id: 'g1', type: 'group', name: 'Cabecera', elements: [{ id: 'g2', type: 'group', name: 'Titular', elements: [{ id: 'el_9f8e7d', type: 'text', name: 'Precio' }] }] }] }] });
    const view = await show(t, modules.collab.default, { ...collabProps, pages });
    assert.match(view.text(), /Página 1 · Precio/);
    assert.doesNotMatch(view.text(), /elemento eliminado/);
});

test('cada hilo conserva su propia respuesta y enviar una no vacía la otra', async t => {
    let sent = Promise.withResolvers();
    const calls = mockApi(t, {
        'studio.comments.index': { comments: [comment, { ...comment, id: 'c2', author_name: 'Berto' }] }, 'studio.shares.index': { shares: [] }, 'studio.links.index': { links: [] }, 'studio.versions.index': { versions: [] },
        'studio.comments.store': () => sent.promise,
    });
    const view = await show(t, modules.collab.default, collabProps);
    const reply = index => view.all('button').filter(button => button.textContent.trim().startsWith('Responder'))[index];
    const box = id => view.find(`#collab-reply-${id}`);
    await view.click(reply(0));
    await view.fill(box('c1'), 'Para Ana');
    await view.click(reply(1));
    assert.equal(box('c2').value, '');
    await view.fill(box('c2'), 'Para Berto');
    await view.click(reply(0));
    assert.equal(box('c1').value, 'Para Ana');
    await view.submit(box('c1').closest('form'));
    await view.click(reply(1));
    sent.resolve({});
    await settle();
    assert.equal(calls.find(call => call.name === 'studio.comments.store').body.body, 'Para Ana');
    assert.equal(box('c2').value, 'Para Berto');
    await view.click(reply(0));
    assert.equal(box('c1').value, '');

    // Lo que se escribe en el mismo hilo mientras se envía tampoco se pierde; si no se escribe nada, la caja se cierra.
    await view.click(reply(1));
    for (const [written, left] of [['Para Berto, y algo más', 'Para Berto, y algo más'], [null, undefined]]) {
        sent = Promise.withResolvers();
        await view.submit(box('c2').closest('form'));
        if (written) await view.fill(box('c2'), written);
        sent.resolve({});
        await settle();
        assert.equal(box('c2')?.value, left);
    }
});
