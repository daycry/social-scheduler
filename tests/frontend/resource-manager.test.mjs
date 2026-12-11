import assert from 'node:assert/strict';
import test from 'node:test';
import { compileScript, parse } from '@vue/compiler-sfc';
import * as Vue from 'vue';
import { resourceQueue } from '../../resources/js/lib/resourceQueue.js';
import { readFileSync } from 'node:fs';
import { setImmediate } from 'node:timers/promises';

test('la cola limita el lote y las transferencias y reintenta solo el vínculo', async () => {
    const { resourceQueue } = await import('../../resources/js/lib/resourceQueue.js');
    let active = 0,
        peak = 0,
        uploads = 0,
        rejectLink = true;
    const queue = resourceQueue(
        [],
        async (file) => {
            uploads++;
            peak = Math.max(peak, ++active);
            await setImmediate();
            active--;
            return { id: file.name };
        },
        async (asset) => {
            if (asset.id === '0' && rejectLink) throw Error('Vínculo pendiente');
        },
        async () => {},
    );
    const files = Array.from({ length: 50 }, (_, i) => ({ name: String(i) }));
    assert.throws(() => queue.add([...files, files[0]], null), /50/);
    await queue.add(files, 'carpeta');
    assert.equal(peak, 3);
    assert.equal(queue.rows[0].error, 'Vínculo pendiente');
    rejectLink = false;
    await queue.retry(queue.rows[0]);
    assert.equal(uploads, 50);
    assert.equal(queue.rows[0].state, 'listo');
});

test('la navegación de teclado del árbol recorre solo los nodos visibles', async () => {
    const { treeKey } = await import('../../resources/js/lib/resourceTree.js');
    const nodes = [
        { id: 'root', name: 'Recursos', parent: null },
        { id: 'a', name: 'Campañas', parent: 'root' },
        { id: 'b', name: 'Verano', parent: 'a' },
        { id: 'u', name: 'Sin clasificar', parent: null },
    ];
    const expanded = new Set(['root']);
    assert.equal(treeKey(nodes, expanded, 'a', 'ArrowDown'), 'u');
    assert.equal(treeKey(nodes, expanded, 'a', 'ArrowRight'), 'a');
    assert.equal(treeKey(nodes, expanded, 'a', 'ArrowRight'), 'b');
    assert.equal(treeKey(nodes, expanded, 'b', 'ArrowLeft'), 'a');
    assert.equal(treeKey(nodes, expanded, 'a', 'End'), 'u');
    assert.equal(treeKey(nodes, expanded, 'u', 'Home'), 'root');
    assert.equal(treeKey(nodes, expanded, 'root', 'v'), 'b');
});

test('el gestor y el selector ofrecen carga incremental y miniaturas derivadas', () => {
    for (const path of ['Pages/Resources/Index.vue', 'Components/Composer/MediaLibraryPicker.vue']) {
        const source = readFileSync(new URL('../../resources/js/' + path, import.meta.url), 'utf8');
        assert.match(source, /Cargar más/);
        assert.match(source, /MediaThumbnail/);
    }
});

test('cancelar durante la reserva recupera su UUID y libera cuota sin enviar un PUT', async () => {
    const { resourceQueue } = await import('../../resources/js/lib/resourceQueue.js');
    const { uploadMedia } = await import('../../resources/js/lib/http.js');
    const released = [],
        requests = [];
    let ticket;
    const queue = resourceQueue(
        [],
        (file, options) =>
            uploadMedia(file, {
                ...options,
                storeUrl: '/media',
                fetchImpl: async (url, init) => {
                    requests.push(url);
                    if (url !== '/media') throw Error('PUT inesperado');
                    await new Promise((resolve, reject) => {
                        ticket = resolve;
                        init.signal?.addEventListener('abort', () => reject(init.signal.reason));
                    });
                    return new Response(
                        JSON.stringify({ asset: { id: 'reserva' }, upload: { mode: 'local', url: '/bytes' } }),
                    );
                },
            }),
        async () => {
            throw Error('Vínculo inesperado');
        },
        async (id) => {
            released.push(id);
        },
    );
    const finished = queue.add([new File(['a'], 'a.png', { type: 'image/png' })], null);
    queue.cancel(queue.rows[0]);
    ticket();
    await finished;
    assert.deepEqual(requests, ['/media']);
    assert.deepEqual(released, ['reserva']);
    assert.equal(queue.rows[0].state, 'cancelado');
    assert.equal(queue.rows[0].error, 'Subida cancelada.');
});

function openManager(send, refresh = async () => {}) {
    const source = readFileSync(new URL('../../resources/js/Pages/Resources/Index.vue', import.meta.url), 'utf8');
    const script = compileScript(parse(source).descriptor, { id: 'resource-manager' })
        .content.replace(/^import .*?;$/gm, '')
        .replace('export default', 'return');
    const window = new EventTarget(),
        mounts = [],
        exits = [];
    const components = { Head: {}, AuthenticatedLayout: {}, BaseDialog: {}, MediaThumbnail: {}, FolderBranch: {} };
    const deps = {
        ...components,
        ref: Vue.ref,
        reactive: Vue.reactive,
        computed: Vue.computed,
        nextTick: Vue.nextTick,
        window,
        onMounted: (cb) => mounts.push(cb),
        onBeforeUnmount: (cb) => exits.push(cb),
        route: (name) => name,
        studioRequest: send,
        resourceQueue,
        fieldErrorDetails: () => '',
        treeKey: () => null,
        uploadMedia: async (file) => ({ id: file.name }),
        useResourcePage: () => ({
            assets: Vue.ref([{ id: 'cartel', name: 'Cartel.png' }]),
            loading: Vue.ref(false),
            cursor: Vue.ref(null),
            refresh,
            abort: () => {},
        }),
    };
    const vm = new Function(...Object.keys(deps), script)(...Object.values(deps)).setup(
        { brand: { id: 'marca' }, filters: {}, initial: { folders: [] } },
        { expose() {} },
    );
    mounts.forEach((fn) => fn());
    return { vm, window, close: () => exits.forEach((fn) => fn()) };
}

test('mover y renombrar son optimistas y restauran estado, foco y anuncio tras conflicto', async () => {
    let reject;
    const { vm } = openManager(
        () =>
            new Promise((_, no) => {
                reject = no;
            }),
    );
    const item = vm.assets.value[0];
    let focusCount = 0;
    vm.opener.value = {
        isConnected: true,
        focus() {
            focusCount++;
        },
    };
    const rename = vm.mutate({ action: 'rename_media', item, label: 'Nuevo.png' });
    assert.equal(item.name, 'Nuevo.png');
    reject(Error('Conflicto al renombrar'));
    await rename;
    assert.equal(item.name, 'Cartel.png');
    assert.equal(vm.message.value, 'Conflicto al renombrar');
    const move = vm.mutate({ action: 'move_media', item, parent: 'carpeta' });
    assert.equal(vm.assets.value.length, 0);
    reject(Error('Destino eliminado'));
    await move;
    assert.equal(vm.assets.value[0].id, 'cartel');
    assert.equal(vm.message.value, 'Destino eliminado');
    assert.equal(focusCount, 2);
});

test('soltar archivos fuera del panel principal usa la carpeta seleccionada y limpia el listener al salir', async () => {
    const requests = [];
    const { vm, window, close } = openManager(async (_method, _url, data) => {
        requests.push(data);
    });
    vm.selected.value = 'seleccionada';
    function drop() {
        const event = new Event('drop', { cancelable: true });
        Object.defineProperty(event, 'dataTransfer', { value: { types: ['Files'], files: [{ name: 'Tono.wav' }] } });
        window.dispatchEvent(event);
        return event.defaultPrevented;
    }
    assert.equal(drop(), true);
    await setImmediate();
    assert.deepEqual(requests, [{ action: 'attach', media_id: 'Tono.wav', parent_id: 'seleccionada' }]);
    close();
    assert.equal(drop(), false);
});

test('tecleo incremental conserva la primera coincidencia del prefijo', async () => {
    const { treeKey } = await import('../../resources/js/lib/resourceTree.js');
    const nodes = ['Casa', 'Campo'].map((name) => ({ id: name, name, parent: null }));
    assert.equal(treeKey(nodes, new Set(), 'Casa', 'ca'), 'Casa');
});

test('borrar la carpeta enfocada devuelve el foco al árbol', async () => {
    const { vm } = openManager(async () => {});
    vm.folders.value = [];
    vm.selected.value = vm.focused.value = 'borrada';
    let target;
    vm.tree.value = {
        querySelector: (selector) => ({
            focus: () => {
                target = selector;
            },
        }),
    };
    vm.opener.value = {
        isConnected: true,
        focus: () => {
            target = 'Borrar carpeta';
        },
    };
    await vm.mutate({ action: 'delete_folder', item: { id: 'borrada', parent_id: null } });
    await Vue.nextTick();
    assert.equal(vm.focused.value, 'root');
    assert.equal(target, '[data-node="root"]');
});

test('un arrastre de puntero mueve el archivo a la carpeta bajo el puntero', async () => {
    const calls = [];
    const { vm } = openManager(async (_method, _url, data) => calls.push(data));
    const target = { closest: () => ({ dataset: { node: 'destino' } }) };
    const source = { closest: () => null, querySelector: () => null };
    vm.startFileDrag(
        { button: 0, pointerId: 7, target: source, currentTarget: source, clientX: 120, clientY: 680 },
        vm.assets.value[0],
    );
    vm.endFileDrag({ pointerId: 7, clientX: 110, clientY: 230, target });
    await setImmediate();
    assert.deepEqual(calls, [{ action: 'move_media', media_id: 'cartel', parent_id: 'destino' }]);
});

test('volver al origen mientras se guarda un movimiento carga la carpeta al confirmar', async () => {
    let finish;
    const views = [];
    const { vm } = openManager(
        () =>
            new Promise((resolve) => {
                finish = resolve;
            }),
        async () => views.push(vm.selected.value),
    );
    const moving = vm.mutate({ action: 'move_media', item: vm.assets.value[0], parent: 'destino' });
    vm.select('destino');
    vm.select('root');
    finish();
    await moving;
    assert.equal(views.at(-1), 'root');
});

test('el último vínculo refresca una vez la vista del lote', async () => {
    let finish;
    const folders = [];
    const { vm } = openManager(
        async (_method, _url, data) => {
            assert.equal(data.parent_id, 'carteles');
            if (data.media_id === 'Interior.png')
                await new Promise((resolve) => {
                    finish = resolve;
                });
        },
        async () => folders.push(vm.selected.value),
    );
    vm.selected.value = 'carteles';
    const batch = vm.enqueue([{ name: 'Portada.png' }, { name: 'Interior.png' }], 'carteles');
    await setImmediate();
    assert.deepEqual(folders, []);
    assert.equal(vm.rows[0].state, 'listo');
    assert.equal(vm.rows[1].state, 'vinculando');
    finish();
    await batch;
    assert.deepEqual(folders, ['carteles']);
});

test('al promover contenido el foco ya está en el padre mientras se recarga su lista', async () => {
    let finish;
    const { vm } = openManager(
        async () => {},
        () =>
            new Promise((resolve) => {
                finish = resolve;
            }),
    );
    vm.folders.value = [
        { id: 'padre', parent_id: null, name: 'Padre' },
        { id: 'hija', parent_id: 'padre', name: 'Hija' },
    ];
    vm.selected.value = vm.focused.value = 'hija';
    let focus;
    vm.tree.value = {
        querySelector: (selector) => ({
            focus: () => {
                focus = selector;
            },
        }),
    };
    const pending = vm.mutate({ action: 'delete_folder', item: vm.folders.value[1] });
    await setImmediate();
    assert.equal(vm.selected.value, 'padre');
    assert.equal(focus, '[data-node="padre"]');
    finish();
    await pending;
});

test('cancelar durante complete libera el archivo confirmado y el reintento vuelve a subirlo', async () => {
    let complete;
    const releases = [],
        links = [];
    let uploads = 0;
    const queue = resourceQueue(
        [],
        async (_file, { onInitiated }) => {
            const id = String(++uploads);
            onInitiated(id);
            if (uploads === 1)
                await new Promise((resolve) => {
                    complete = resolve;
                });
            return { id };
        },
        async (asset) => {
            links.push(asset.id);
        },
        async (id) => {
            releases.push(id);
        },
    );
    const batch = queue.add([{ name: 'uno.png' }], null);
    queue.cancel(queue.rows[0]);
    complete();
    await batch;
    assert.deepEqual(releases, ['1']);
    assert.equal(queue.rows[0].asset, null);
    await queue.retry(queue.rows[0]);
    assert.deepEqual(links, ['2']);
});

test('refrescar una vista con dos páginas reconstruye el cursor y conserva su profundidad', async () => {
    const source = readFileSync(new URL('../../resources/js/Composables/useResourcePage.js', import.meta.url), 'utf8');
    const pageFactory = new Function(
        'ref',
        'studioRequest',
        source.replace(/^import .*?;$/gm, '').replace('export function', 'return function'),
    );
    const pages = [
        { media: [{ id: 2 }], next_cursor: 'antiguo' },
        { media: [{ id: 3 }], next_cursor: 'nuevo' },
        { media: [{ id: 1 }], next_cursor: 'última' },
        { media: [{ id: 2 }], next_cursor: 'continuar' },
    ];
    const urls = [];
    const usePage = pageFactory(Vue.ref, async (_, url) => {
        urls.push(url);
        return pages.shift();
    });
    const page = usePage(
        () => '/recursos',
        () => ({}),
        { media: [{ id: 1 }], next_cursor: 'segunda' },
    );
    await page.more();
    await page.refresh(true, new Set([3]));
    assert.deepEqual(
        page.assets.value.map((a) => a.id),
        [3, 1, 2],
    );
    assert.equal(page.cursor.value, 'continuar');
    assert.match(urls[2], /cursor=nuevo/);
});

test('el fallo del vínculo refresca la cuota del archivo ya transferido', async () => {
    let count = 0;
    const { vm } = openManager(
        async () => {
            throw Error('Vínculo pendiente');
        },
        async () => {
            count++;
        },
    );
    await vm.enqueue([{ name: 'foto.png' }], null);
    assert.equal(vm.rows[0].state, 'error');
    assert.equal(count, 1);
});
