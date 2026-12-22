import assert from 'node:assert/strict';
import test from 'node:test';
import { load, runtime, visitPage } from './support/inertia-app.mjs';

const modules = await load({ manual: 'Pages/Posts/Manual.vue', codes: 'Pages/Profile/Partials/TwoFactorForm.vue' });
const target = { target_id: 't1', network: 'instagram', network_label: 'Instagram', account_name: 'Cuenta', content_type: 'instagram_story', content_label: 'Story', text: 'Texto para copiar', first_comment: null, media: [], status: 'programada', published: false };

test('el aviso manual dice que el texto no se ha copiado', async t => {
    const view = await visitPage(t, { modules, page: modules.manual.default, props: { post: { id: 'p1', text: 'Texto', targets: [target], scheduled_at_local: '2026-12-10T10:00', timezone: 'Europe/Madrid' }, brand: { id: 'marca-1', name: 'Marca uno' }, targets: [target] } });
    await view.click('[data-testid="manual-copy"]');
    assert.match(view.text(), /No se ha podido copiar/);
});

test('los códigos de recuperación no se dan por copiados si el portapapeles falla', async t => {
    const view = await visitPage(t, { modules, page: { render: () => runtime.h(modules.codes.default, { twoFactor: { enabled: true, pending: false }, recoveryCodes: ['aaaa-bbbb', 'cccc-dddd'] }) } });
    await view.click('Copiar códigos');
    assert.match(view.text(), /No se ha podido copiar/);
});
