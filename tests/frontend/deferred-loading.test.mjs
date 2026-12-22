import assert from 'node:assert/strict';
import { existsSync, readFileSync, statSync } from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { load, runtime, settle, visitPage, window } from './support/inertia-app.mjs';
import { composerProps, mockApi } from './support/composer.mjs';

const modules = await load({ deferred: 'Composables/useDeferredDialog.js', errors: 'Composables/serverErrors.js', composer: 'Pages/Posts/Compose.vue' });
const { deferred, errors, composer } = modules;
const { h } = runtime;
const source = fileURLToPath(new URL('../../resources/js/', import.meta.url));

/** Ficheros de resources/js que se descargan sí o sí con `file`: sus `import` estáticos, y los de estos. */
function staticImports(file, seen = new Set()) {
    if (seen.has(file)) return seen;
    seen.add(file);
    if (!/\.(js|vue)$/.test(file)) return seen;
    for (const [, name] of readFileSync(path.join(source, file), 'utf8').matchAll(/^(?:import|export)\s(?:[^'";]*?\sfrom\s)?['"]([^'"]+)['"]/gm)) {
        if (!/^(@\/|\.)/.test(name)) continue;
        const base = name.startsWith('@/') ? name.slice(2) : path.posix.join(path.posix.dirname(file), name);
        const target = [base, `${base}.js`, `${base}.vue`].find(candidate => existsSync(path.join(source, candidate)) && statSync(path.join(source, candidate)).isFile());
        if (target) staticImports(target, seen);
    }
    return seen;
}

test('el arranque de la aplicación no descarga el catálogo de fuentes del Estudio', () => {
    assert.deepEqual([...staticImports('app.js')].filter(file => file.startsWith('Studio/')), []);
    assert.match(readFileSync(path.join(source, 'app.js'), 'utf8'), /announceDownload\(\s*resolvePageComponent\(/);
    const assets = 'Studio/font-library-assets.js';
    for (const page of ['Pages/Studio/Editor.vue', 'Pages/Studio/Review.vue']) assert.ok(staticImports(page).has(assets), `${page} dibuja texto y necesita las fuentes`);
    assert.match(readFileSync(path.join(source, 'Studio/previews.js'), 'utf8'), /import\('\.\/font-library-assets\.js'\)/);
});

test('el compositor descarga sus diálogos al pedirlos', () => {
    const files = staticImports('Pages/Posts/Compose.vue');
    for (const file of ['Components/Composer/MediaLibraryPicker.vue', 'Components/Composer/GifPicker.vue', 'Components/Composer/UtmModal.vue', 'Components/Composer/emojiData.js', 'Pages/Resources/ResourceBrowser.vue'])
        assert.equal(files.has(file), false, file);
});

async function host(t, download) {
    let dialog;
    const element = document.body.appendChild(document.createElement('div'));
    const app = runtime.createApp({ setup() {
        dialog = deferred.useDeferredDialog(download);
        return () => [h('button', { onClick: dialog.show }, 'Abrir'), dialog.component && dialog.open ? h(dialog.component) : null];
    } });
    app.mount(element);
    let mounted = true;
    const unmount = () => { if (mounted) app.unmount(); mounted = false; };
    t.after(() => { unmount(); element.remove(); errors.serverFailure.value = null; });
    return { dialog, element, unmount, button: element.querySelector('button') };
}
const module = { default: { render: () => h('dialog', { open: true }, 'Contenido') } };

test('un diálogo diferido se muestra ya completo y el botón conserva el foco mientras llega', async t => {
    const download = Promise.withResolvers();
    const load = t.mock.fn(() => download.promise);
    const { dialog, element, button } = await host(t, load);
    dialog.prepare();
    assert.equal(load.mock.callCount(), 1);
    button.focus();
    button.click();
    await settle();
    assert.equal(dialog.open, false);
    assert.equal(element.querySelector('dialog'), null);
    assert.equal(document.activeElement, button);
    download.resolve(module);
    await settle();
    assert.equal(element.querySelector('dialog').textContent, 'Contenido');
    assert.equal(load.mock.callCount(), 1, 'adelantar la descarga no la repite');
});

test('cancelar o salir antes de que llegue no abre el diálogo', async t => {
    const download = Promise.withResolvers();
    const { dialog, unmount } = await host(t, () => download.promise);
    dialog.show();
    dialog.close();
    download.resolve(module);
    await settle();
    assert.equal(dialog.open, false);
    dialog.show();
    unmount();
    await settle();
    assert.equal(dialog.open, false);
});

test('si la descarga falla se avisa y se puede reintentar', async t => {
    const replies = [Promise.reject(new TypeError('sin red')), Promise.reject(new TypeError('sin red')), Promise.resolve(module)];
    replies.forEach(reply => reply.catch(() => {}));
    const { dialog } = await host(t, () => replies.shift());
    dialog.prepare();
    await settle();
    assert.equal(errors.serverFailure.value, null, 'adelantar la descarga no molesta');
    await dialog.show();
    assert.equal(errors.serverFailure.value.reload, true);
    assert.equal(dialog.open, false);
    await dialog.show();
    assert.equal(dialog.open, true);
});

test('los diálogos del compositor devuelven el foco al botón que los abrió', async t => {
    mockApi(t, { 'brands.posts.validate': { ok: true }, 'gifs.search': { results: [], next_offset: null } });
    const view = await visitPage(t, { modules, page: composer.default, props: composerProps(), url: '/redactar', routeName: 'brands.posts.create' });
    for (const [opener, title] of [['Enlace con UTM', 'Generar enlace con UTM'], ['GIF', 'Buscar un GIF']]) {
        if (!view.button(opener)) await view.click('Añadir archivos');
        view.button(opener).focus();
        await view.click(opener);
        await settle();
        const dialog = document.querySelector(`dialog[aria-label="${title}"]`);
        assert.ok(dialog?.open, title);
        dialog.dispatchEvent(new window.Event('cancel', { cancelable: true }));
        await settle();
        assert.equal(document.activeElement, view.button(opener), title);
    }
});
