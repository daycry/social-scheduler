import assert from 'node:assert/strict';
import test from 'node:test';
import { inertia, load, runtime, visitPage } from './support/inertia-app.mjs';

const modules = await load({ recent: 'Components/Reports/ReportsRecent.vue' });

test('report polling refreshes rows and their cursor and total in the same visit', async (t) => {
    const reload = t.mock.method(inertia.router, 'reload', (options) => options.onFinish());
    t.mock.timers.enable({ apis: ['setTimeout'] });
    const page = { render: () => runtime.h(modules.recent.default, { reports: [], pagination: { next: null, prev: null, total: 0 }, polling: true }) };
    const visit = visitPage(t, { modules, page });
    // `settle` espera con temporizadores: aquí avanzan a mano hasta el primer sondeo (4 s).
    for (let i = 0; i < 20 && reload.mock.callCount() === 0; i++) {
        await new Promise((resolve) => setImmediate(resolve));
        t.mock.timers.tick(i > 12 ? 4000 : 1);
    }
    t.mock.timers.reset();
    await visit;
    assert.deepEqual(new Set(reload.mock.calls[0].arguments[0].only), new Set(['reports', 'polling', 'pagination']));
});
