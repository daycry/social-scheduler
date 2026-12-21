import assert from 'node:assert/strict';
import test from 'node:test';
import { load, visitPage } from './support/inertia-app.mjs';
import { mockApi } from './support/composer.mjs';

const modules = await load({ page: 'Pages/Reports/Index.vue' });

test('el periodo de una plantilla no pierde un día al cruzar el cambio de hora', async t => {
    const previous = process.env.TZ;
    process.env.TZ = 'Europe/Madrid';
    t.after(() => { if (previous === undefined) delete process.env.TZ; else process.env.TZ = previous; });
    mockApi(t);
    const view = await visitPage(t, { modules, page: modules.page.default, routeName: 'reports.index', props: {
        pagination: { has_more: false, next_cursor: null, limit: 20, cursor: null }, brands: [{ id: 'marca-1', name: 'Marca uno', timezone: 'Europe/Madrid' }], reports: [], polling: false,
        defaults: { brand_id: 'marca-1', from: '2026-11-01', to: '2026-11-10', compare: 'none' }, schedules: [], blockTypes: ['kpis'],
        templates: [{ id: 'p1', brand_id: 'marca-1', name: 'Mensual', blocks: [], range_days: 30, compare: 'none' }],
    } });
    const picker = view.all('select').find(select => [...select.options].some(option => option.value === 'p1'));
    await view.fill(picker, 'p1');
    await view.click('Cargar plantilla');
    assert.equal(view.all('input[type="date"]')[0].value, '2026-10-12');
});
