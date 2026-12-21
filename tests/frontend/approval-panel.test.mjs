import assert from 'node:assert/strict';
import test from 'node:test';
import { load, runtime, visitPage } from './support/inertia-app.mjs';

const modules = await load({ panel: 'Components/Composer/ApprovalPanel.vue' }, {
    'Composables/useComposer.js': 'export const useComposerContext = () => globalThis.composerContext;',
});

function openPanel(t, post, respond) {
    globalThis.composerContext = {
        post: runtime.computed(() => post), form: runtime.reactive({ requires_approval: false }), editable: runtime.computed(() => true),
    };
    return visitPage(t, { modules, page: modules.panel.default, respond });
}

for (const [status, label] of [['pendiente', 'Pendiente de aprobación'], ['aprobado', 'Aprobado'], ['rechazado', 'Rechazado']]) {
    test(`una publicación en estado ${status} muestra ese estado`, async t => {
        const view = await openPanel(t, { id: 'post-1', approval_status: status, approval_comment: 'Cambia la foto' });
        assert.equal(view.find('[data-testid="approval-status"]')?.textContent.includes(label), true);
        assert.doesNotMatch(view.text(), /no requiere aprobación/);
        assert.equal(view.find('[data-testid="approval-comment"]')?.textContent, status === 'rechazado' ? 'Cambia la foto' : undefined);
    });
}

test('pedir la aprobación envía el identificador de la publicación', async t => {
    const calls = [];
    t.mock.method(globalThis, 'fetch', async url => { calls.push(String(url)); return Response.json({}); });
    const view = await openPanel(t, { id: 'post-1', approval_status: null });
    await view.click('Pedir aprobación');
    assert.deepEqual(calls, ['/workflow.approval.request/post-1']);
    assert.equal(view.button('Pedir aprobación').disabled, false);
});

test('si la petición falla, el motivo se muestra y el botón vuelve a estar disponible', async t => {
    t.mock.method(globalThis, 'fetch', async () => Response.json({ message: 'No hay aprobadores.' }, { status: 422 }));
    const view = await openPanel(t, { id: 'post-1', approval_status: 'rechazado' });
    await view.click('Volver a pedir aprobación');
    assert.equal(view.find('[role="alert"]').textContent, 'No hay aprobadores.');
    assert.equal(view.button('Volver a pedir aprobación').disabled, false);
});
