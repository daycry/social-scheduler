import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import test from 'node:test';
import { window } from './support/dom.mjs';
import { load, settle, visitPage } from './support/inertia-app.mjs';
import { h, ref } from 'vue';

const modules = await load({ shell: 'Components/DialogShell.vue' });
const document = window.document;
const dialog = () => document.querySelector('dialog');

async function open(t, props = {}) {
    const visible = ref(false);
    const page = {
        setup: () => () => h('main', [
            h('button', { onClick: () => { visible.value = true; } }, 'Abrir'),
            h(modules.shell.default, { title: 'Nueva carpeta', ...props, open: visible.value, onClose: () => { visible.value = false; } },
                () => h('p', 'Contenido')),
        ]),
    };
    const view = await visitPage(t, { modules, page });
    view.button('Abrir').focus();
    await view.click('Abrir');
    await settle();
    return view;
}

test('la carcasa nombra el diálogo con su título y el cierre devuelve el foco', async t => {
    const view = await open(t);
    assert.equal(dialog().getAttribute('aria-label'), 'Nueva carpeta');
    assert.equal(dialog().querySelector('h2').textContent, 'Nueva carpeta');
    await view.click(document.querySelector('dialog [aria-label="Cerrar nueva carpeta"]'));
    await settle();
    assert.equal(dialog().open, false);
    assert.equal(document.activeElement, view.button('Abrir'));
});

test('Escape cierra el diálogo salvo mientras no se puede cerrar', async t => {
    await open(t, { closeable: false });
    const escape = () => dialog().dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }));
    escape();
    await settle();
    assert.equal(dialog().open, true);
    assert.equal(document.querySelector('dialog button').disabled, true);
});

test('una confirmación solo ofrece sus propias respuestas', async t => {
    await open(t, { role: 'alertdialog' });
    assert.equal(dialog().getAttribute('role'), 'alertdialog');
    assert.equal(dialog().querySelector('button'), null);
});

test('un diálogo que se lee antes de actuar abre con el foco en el título', async t => {
    await open(t, { focusTitle: true, eyebrow: 'Paso 1' });
    assert.equal(document.activeElement, dialog().querySelector('h2'));
    assert.match(dialog().textContent, /Paso 1/);
});

test('solo la búsqueda y la presentación usan el motor de diálogo sin la carcasa común', () => {
    const root = new URL('../../resources/js/', import.meta.url);
    const direct = readdirSync(root, { recursive: true })
        .filter(name => name.endsWith('.vue') && readFileSync(new URL(name.replaceAll('\\', '/'), root), 'utf8').includes('<BaseDialog'))
        .map(name => name.split(/[\\/]/).at(-1)).sort();
    assert.deepEqual(direct, ['CommandPalette.vue', 'DialogShell.vue', 'PresentationDialog.vue']);
});
