import assert from 'node:assert/strict';
import test from 'node:test';
import { load, runtime, visitPage } from './support/inertia-app.mjs';
import { mockApi } from './support/composer.mjs';

const notice = 'El archivo de descarga ha caducado y ya no está disponible. Vuelve a exportar el diseño para descargarlo.';
const modules = await load({ panel: 'Components/Studio/NativeExportJobs.vue' });

test('una exportación con la descarga caducada dice el motivo en lugar del enlace', async t => {
    const job = { revision: 1, format: 'pdf', status: 'ready', error: null, media_ids: [], progress: null };
    mockApi(t, { 'studio.exports.index': { exports: [
        { ...job, id: 'vieja', download_url: null, download_notice: notice },
        { ...job, id: 'nueva', download_url: '/descarga', download_notice: null },
    ], pagination: { current_page: 1, last_page: 1 } } });
    const view = await visitPage(t, { modules, page: { render: () => runtime.h(modules.panel.default, { active: true, designId: 'd1', format: 'pdf', prepare: async () => ({}) }) } });
    const [old, recent] = ['vieja', 'nueva'].map(id => view.all(`[aria-label="Exportación ${id}"]`)[0]);
    assert.ok(old.textContent.includes(notice));
    assert.equal(old.querySelector('a'), null);
    assert.equal(recent.textContent.includes('caducado'), false);
    assert.equal(recent.querySelector('a').getAttribute('href'), '/descarga');
});
