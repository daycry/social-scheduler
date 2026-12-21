import assert from 'node:assert/strict';
import test from 'node:test';
import { load, runtime, visitPage } from './support/inertia-app.mjs';
import { mockApi } from './support/composer.mjs';

const notice = 'La descarga ha caducado. El archivo sigue en Recursos.';
const modules = await load({ panel: 'Components/Studio/NativeExportJobs.vue', batch: 'Components/Studio/BatchExportDialog.vue' });
const job = (id, extra) => ({ id, revision: 1, format: 'png', status: 'ready', error: null, media_ids: [], progress: null, download_url: null, download_expires_at: null, download_notice: null, ...extra });
const jobs = [
    job('vieja', { download_notice: notice }),
    job('nueva', { download_url: '/descarga', download_expires_at: '2027-01-20T12:00:00Z' }),
    job('eterna', { download_url: '/siempre' }),
];
const check = ([old, recent, forever]) => {
    assert.ok(old.textContent.includes(notice));
    assert.equal(old.querySelector('a'), null);
    assert.equal(recent.querySelector('a').getAttribute('href'), '/descarga');
    assert.match(recent.textContent, /Disponible hasta el 20 ene 2027/);
    assert.equal(forever.querySelector('a').getAttribute('href'), '/siempre');
    assert.doesNotMatch(forever.textContent, /Disponible hasta|caducado/);
};

test('la lista de exportaciones dice hasta cuándo se puede descargar cada una o por qué ya no', async t => {
    mockApi(t, { 'studio.exports.index': { exports: jobs, pagination: { current_page: 1, last_page: 1 } } });
    const view = await visitPage(t, { modules, page: { render: () => runtime.h(modules.panel.default, { active: true, designId: 'd1', format: 'pdf', prepare: async () => ({}) }) } });
    check(jobs.map(({ id }) => view.find(`[aria-label="Exportación ${id}"]`)));
});

test('un lote que reutiliza exportaciones dice lo mismo de cada formato', async t => {
    mockApi(t, { 'studio.exports.batch': { exports: jobs, created: 0, reused: 3 }, 'studio.exports.index': { exports: jobs, pagination: { current_page: 1, last_page: 1 } } });
    const design = { width: 100, height: 100, pages: [{ id: 'one', name: 'Uno' }] };
    const view = await visitPage(t, { modules, page: { render: () => runtime.h(modules.batch.default, { modelValue: true, designId: 'd1', document: design, prepare: async () => ({ document: design, revision: 1 }) }) } });
    const dialog = document.querySelector('dialog');
    await view.submit(dialog.querySelector('form'));
    check([...dialog.querySelectorAll('li')].filter(node => node.textContent.includes('Lista')));
});
