import assert from 'node:assert/strict';
import test from 'node:test';
import { compileScript, parse } from '@vue/compiler-sfc';
import * as Vue from 'vue';
import { selectResources } from '../../resources/js/lib/resourceTree.js';
import { useResourceFilters } from '../../resources/js/Composables/useResourceFilters.js';
import * as media from '../../resources/js/lib/media.js';
import { HttpError } from '../../resources/js/lib/http.js';
import { useResourceTree } from '../../resources/js/Composables/useResourceTree.js';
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
    for (const path of ['Index', 'ResourceBrowser']) assert.match(resourceTemplate(path), /Cargar más/);
    for (const path of ['ResourceCard', 'ResourceBrowser']) assert.match(resourceTemplate(path), /<MediaThumbnail/);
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

function openManager(send, refresh = async () => {}, document = { getElementById: () => null }) {
    const source = readFileSync(new URL('../../resources/js/Pages/Resources/Index.vue', import.meta.url), 'utf8');
    const script = compileScript(parse(source).descriptor, { id: 'resource-manager' })
        .content.replace(/^import .*?;$/gm, '')
        .replace('export default', 'return');
    const window = new EventTarget(),
        mounts = [],
        exits = [],
        visits = [],
        addresses = [];
    const components = Object.fromEntries(
        ['Head', 'AuthenticatedLayout', 'DialogShell', 'FlashBanner', 'Icon', 'UnsavedGuard', 'FolderBranch', 'ResourceCard',
            'ResourceDetail', 'ResourceFilters', 'ResourceUploadRows'].map((name) => [name, {}]),
    );
    const deps = {
        ...components,
        ...media,
        document,
        window,
        localStorage: { getItem: () => null, setItem() {} },
        useResourceTree,
        useResourceFilters,
        useLoadMore: () => Vue.ref(null),
        useThumbnailPolling() {},
        useMediaImports: () => ({ track() {} }),
        MediaImportSources: {},
        MediaImportStatus: {},
        usePage: () => ({ props: { shell: { brands: [] } } }),
        useResourceUploads: (rows, brand, linked, idle) =>
            resourceQueue(
                rows,
                async (file) => ({ id: file.name }),
                async (asset, folder) => {
                    await send('POST', 'brands.resources.action', { action: 'attach', media_id: asset.id, parent_id: folder });
                    linked(asset, folder);
                },
                async () => {},
                idle,
            ),
        selectResources,
        router: { visit: (url) => visits.push(url), replace: ({ url }) => addresses.push(url) },
        ref: Vue.ref,
        reactive: Vue.reactive,
        computed: Vue.computed,
        watch: Vue.watch,
        nextTick: Vue.nextTick,
        onMounted: (cb) => mounts.push(cb),
        onBeforeUnmount: (cb) => exits.push(cb),
        route: (name) => name,
        requestJson: (method, url, { json } = {}) => send(method, url, json),
        useResourcePage: () => ({
            assets: Vue.ref([{ id: 'cartel', name: 'Cartel.png' }]),
            loading: Vue.ref(false),
            error: Vue.ref(''),
            cursor: Vue.ref(null),
            refresh,
            search() {},
            abort: () => {},
        }),
    };
    const vm = new Function(...Object.keys(deps), script)(...Object.values(deps)).setup(
        { brand: { id: 'marca' }, filters: {}, limits: {}, initial: { folders: [], media: [] } },
        { expose() {} },
    );
    mounts.forEach((fn) => fn());
    return { vm, window, visits, addresses, close: () => exits.forEach((fn) => fn()) };
}

test('la carpeta abierta queda en la dirección al momento y lo que se escribe en la búsqueda, al terminar', async () => {
    const { vm, addresses, close } = openManager(async () => {});
    vm.select('verano');
    await Vue.nextTick();
    const opened = ['brands.resources.index', 'brands.resources.index?folder_id=verano'];
    assert.deepEqual(addresses, opened);
    vm.filterChanged('search', 'taza');
    await Vue.nextTick();
    assert.deepEqual(addresses, opened);
    close();
});

test('los atajos seleccionan, respetan Intro en los botones y conservan la edición de texto', () => {
    const { vm } = openManager(async () => ({ uses: [] }));
    vm.assets.value = [
        { id: 'a', name: 'A' },
        { id: 'b', name: 'B' },
    ];
    const trigger = { focus() {}, closest: () => null };
    const key = (key, extra = {}) =>
        vm.fileKey({ key, target: trigger, currentTarget: trigger, preventDefault() {}, ...extra }, vm.assets.value[0]);
    assert.equal(typeof vm.fileKey, 'function');
    key('a', { metaKey: true });
    assert.deepEqual(vm.selection.value.ids, ['a', 'b']);
    key('Escape', { target: { closest: () => ({}) } });
    assert.deepEqual(vm.selection.value.ids, ['a', 'b']);
    key('Escape');
    assert.deepEqual(vm.selection.value.ids, []);
    key('ArrowRight');
    assert.deepEqual(vm.selection.value.ids, ['b']);
    key('Enter', { target: { closest: (selector) => (selector === 'button, a' ? {} : null) } });
    assert.equal(vm.detail.value, null);
    key('F2');
    assert.equal(vm.editor.value.action, 'rename_media');
    key('Delete');
    assert.equal(vm.batchDialog.value.operation, 'unlink');
});

test('pulsar el nombre de una tarjeta enfoca su selección para el siguiente atajo', () => {
    let focus;
    const { vm } = openManager(async () => {}, undefined, {
        getElementById: (id) => ({
            focus: () => {
                focus = id;
            },
        }),
    });
    assert.equal(typeof vm.pickCard, 'function');
    vm.pickCard(vm.assets.value[0], { target: { closest: () => null } });
    assert.deepEqual(vm.selection.value.ids, ['cartel']);
    assert.equal(focus, 'select-cartel');
});

test('el texto recent se conserva como búsqueda aunque sea el orden por defecto', () => {
    const { vm } = openManager(async () => {});
    vm.filters.search = 'recent';
    vm.filters.sort = 'recent';
    assert.deepEqual(vm.parameters.value, { search: 'recent' });
});

test('el lote mixto recupera solo el archivo protegido y lo mantiene seleccionado', async () => {
    let finish;
    const { vm } = openManager(
        () =>
            new Promise((resolve) => {
                finish = resolve;
            }),
    );
    vm.assets.value = [
        { id: 'a', name: 'Alba' },
        { id: 'b', name: 'Bosque' },
    ];
    vm.selectAll();
    vm.prepareBatch('unlink', { currentTarget: { isConnected: false } });
    const batch = vm.runBatch(vm.batchDialog.value);
    assert.deepEqual(vm.assets.value, []);
    assert.equal(vm.batchDialog.value.operation, 'unlink');
    finish({
        succeeded: 1,
        failed: 1,
        results: [
            { id: 'a', status: 409, reason: 'Diseño vigente' },
            { id: 'b', status: 200, reason: null },
        ],
    });
    await batch;
    assert.deepEqual(
        vm.assets.value.map((a) => a.id),
        ['a'],
    );
    assert.deepEqual(vm.selection.value.ids, ['a']);
    assert.equal(vm.batchDialog.value, null);
    assert.equal(vm.message.value, '1 archivo quitado.');
    assert.equal(vm.problem.value, '1 archivo no ha cambiado:');
    assert.deepEqual(
        vm.outcomes.value.map((r) => [r.name, r.reason]),
        [['Alba', 'Diseño vigente']],
    );
});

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
    assert.equal(vm.problem.value, 'Conflicto al renombrar');
    const move = vm.mutate({ action: 'move_media', item, parent: 'carpeta' });
    assert.equal(vm.assets.value.length, 0);
    reject(Error('Destino eliminado'));
    await move;
    assert.equal(vm.assets.value[0].id, 'cartel');
    assert.equal(vm.problem.value, 'Destino eliminado');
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

const transfer = (types = []) => ({ types, files: [], setData() {} });

test('arrastrar un archivo de la selección mueve la selección entera y soltarla donde ya está no hace nada', async () => {
    const calls = [];
    const { vm } = openManager(async (_method, url, data) => {
        calls.push([url, data]);
        return { succeeded: 2, failed: 0, results: ['a', 'b'].map((id) => ({ id, status: 200, reason: null })) };
    });
    vm.assets.value = ['a', 'b', 'c'].map((id) => ({ id, name: id }));
    vm.selection.value = { ids: ['a', 'b'], anchor: 'a' };
    const drag = (item) => vm.dragFile({ dataTransfer: transfer() }, item);
    drag(vm.assets.value[0]);
    vm.drop({ dataTransfer: transfer() }, 'root');
    assert.deepEqual(calls, []);
    drag(vm.assets.value[0]);
    await vm.drop({ dataTransfer: transfer() }, 'destino');
    assert.deepEqual(calls.pop(), ['brands.resources.batch', { operation: 'move', media_ids: ['a', 'b'], parent_id: 'destino' }]);
    assert.equal(vm.message.value, '2 archivos movidos.');
    vm.assets.value = [{ id: 'c', name: 'c' }];
    drag(vm.assets.value[0]);
    await vm.drop({ dataTransfer: transfer() }, 'destino');
    assert.deepEqual(calls.pop(), ['brands.resources.action', { action: 'move_media', media_id: 'c', parent_id: 'destino' }]);
});

test('en «Sin clasificar» se añaden y borran varios archivos a la vez', async () => {
    const calls = [];
    const { vm } = openManager(async (_method, _url, data) => {
        calls.push(data);
        return { results: data.media_ids.map((id) => ({ id, status: 200, reason: null })) };
    });
    vm.selected.value = 'unclassified';
    vm.assets.value = ['a', 'b'].map((id) => ({ id, name: id }));
    assert.deepEqual(vm.operations.value, ['attach', 'delete']);
    vm.selectAll();
    vm.prepareBatch('delete', { currentTarget: null });
    await vm.runBatch(vm.batchDialog.value);
    await vm.runBatch({ operation: 'attach', ids: ['a'], parent: 'logos' });
    assert.deepEqual(calls, [
        { operation: 'delete', media_ids: ['a', 'b'], scope: 'unclassified' },
        { operation: 'attach', media_ids: ['a'], parent_id: 'logos' },
    ]);
});

test('el diálogo sigue abierto con lo escrito y el motivo cuando falla el guardado', async () => {
    let failure = new HttpError('Ya existe una carpeta con ese nombre.', 422);
    const { vm } = openManager(async () => {
        if (failure) throw failure;
    });
    vm.openEditor('create_folder', null, { currentTarget: null });
    vm.name.value = 'Fotos';
    await vm.submit();
    assert.equal(vm.editor.value.error, 'Ya existe una carpeta con ese nombre.');
    assert.equal(vm.name.value, 'Fotos');
    failure = null;
    await vm.submit();
    assert.equal(vm.editor.value, null);
    assert.equal(vm.message.value, 'Carpeta creada.');
});

test('un filtro abarca toda la marca hasta que se elige una carpeta', () => {
    const { vm } = openManager(async () => {});
    vm.folders.value = [{ id: 'logos', name: 'Logos', parent_id: null }, { id: 'fotos', name: 'Fotos', parent_id: null }];
    vm.select('logos');
    assert.deepEqual(vm.parameters.value, { folder_id: 'logos' });
    vm.filterChanged('search', 'cartel');
    assert.deepEqual(vm.parameters.value, { search: 'cartel' });
    vm.select('logos');
    assert.deepEqual(vm.parameters.value, { search: 'cartel', folder_id: 'logos' });
    vm.searchIn(true);
    assert.deepEqual(vm.parameters.value, { search: 'cartel' });
    vm.resetFilters();
    assert.deepEqual(vm.parameters.value, { folder_id: 'logos' });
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
        'requestJson',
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

test('Seleccionar alterna el archivo sin modificadores y conserva el resto', () => {
    const { vm } = openManager(async () => {});
    const a = { id: 'a' },
        b = { id: 'b' };
    vm.assets.value = [a, b];
    for (const asset of [a, b, a]) vm.pick(asset, {}, true);
    assert.deepEqual(vm.selection.value.ids, ['b']);
});

test('Retroceso con o sin Cmd prepara quitar de la marca', () => {
    const { vm } = openManager(async () => {});
    for (const metaKey of [true, false]) {
        vm.batchDialog.value = null;
        vm.fileKey(
            { key: 'Backspace', metaKey, target: { closest: () => null }, preventDefault() {} },
            vm.assets.value[0],
        );
        assert.equal(vm.batchDialog.value?.operation, 'unlink');
    }
});

test('un fallo de compose conserva el foco del diálogo', async () => {
    const { vm } = openManager(async () => {
        throw Error('Sin conexión');
    });
    let outside = 0;
    vm.detail.value = vm.assets.value[0];
    vm.batchDialog.value = {
        operation: 'compose',
        ids: ['cartel'],
        opener: { isConnected: true, focus: () => outside++ },
    };
    const batch = vm.batchDialog.value;
    vm.batchDialog.value = null;
    await vm.runBatch(batch);
    assert.equal(vm.problem.value, 'Sin conexión');
    assert.equal(outside, 0);
});

const resourceTemplate = (file) =>
    readFileSync(new URL('../../resources/js/Pages/Resources/' + file + '.vue', import.meta.url), 'utf8');
test('los nueve filtros renderizan etiquetas exactas unidas a sus controles', async () => {
    const { renderToString } = await import('vue/server-renderer');
    const { descriptor } = parse(resourceTemplate('ResourceFilters'));
    const script = compileScript(descriptor, { id: 'resource-filters' })
        .content.replace(/^import .*?;$/gm, '')
        .replace('export default', 'return');
    const filters = new Function('computed', 'ref', 'useId', script)(Vue.computed, Vue.ref, Vue.useId);
    const component = { ...filters, setup: (props, context) => ({ ...filters.setup(props, context) }), template: descriptor.template.content };
    const html = await renderToString(Vue.createSSRApp(component, { filters: { min_size: 5242880 }, active: false }));
    assert.match(html, /value="5"/);
    const expected = {
        search: 'Buscar por nombre',
        kind: 'Tipo',
        sort: 'Orden',
        date_from: 'Desde',
        date_to: 'Hasta',
        min_size: 'Tamaño mínimo (MB)',
        max_size: 'Tamaño máximo (MB)',
        unused: 'Sin usar',
        origin: 'Exportado del Estudio',
    };
    for (const [field, label] of Object.entries(expected)) {
        const id = html.match(new RegExp('<label for="([^"]+-' + field + ')"'))?.[1];
        assert.ok(id, field);
        assert.match(html, new RegExp('<label for="' + id + '"[^>]*>' + label.replace(/[()]/g, '\\$&') + '</label>'), label);
        assert.equal(html.match(new RegExp('<(?:input|select) [^>]*\\bid="' + id + '"', 'g'))?.length, 1, id);
    }
});
test('la barra de acciones comparte el anuncio de selección con los resultados', () => {
    const template = resourceTemplate('Index');
    assert.match(template, /role="toolbar"/);
    assert.doesNotMatch(template, /<strong aria-live/);
    assert.match(template, /Ctrl\/Cmd\s*\+\s*flechas/i);
});
test('el detalle nombra la creación de diseño a partir de la imagen', () => {
    const template = resourceTemplate('ResourceDetail');
    assert.ok(template.includes('Crear diseño con esta imagen'));
});

test('un fallo de subida queda en la lista, se reintenta con los demás y lo terminado se retira', async () => {
    let rejects = true;
    const { vm } = openManager(async () => {
        if (rejects) throw Error('Conflicto de prueba');
    });
    await vm.enqueue([{ name: 'Cartel.png' }, { name: 'Fondo.png' }], null);
    assert.deepEqual(vm.rows.map((row) => row.error), ['Conflicto de prueba', 'Conflicto de prueba']);
    vm.queue.clearFinished();
    assert.equal(vm.rows.length, 2);
    rejects = false;
    await vm.queue.retryFailed();
    assert.deepEqual(vm.rows.map((row) => row.state), ['listo', 'listo']);
    vm.queue.clearFinished();
    assert.equal(vm.rows.length, 0);
});

function mountDetail(httpOk = true, fetch = async () => ({ ok: httpOk })) {
    const source = resourceTemplate('ResourceDetail');
    const script = compileScript(parse(source).descriptor, { id: 'resource-detail' })
        .content.replace(/^import .*?;$/gm, '')
        .replace('export default', 'return');
    let mounted;
    const deps = {
        DialogShell: {},
        StatusBadge: {},
        Link: {},
        ...media,
        createDateFormatter: () => String,
        requestJson: async () => ({ uses: [], total: 0 }),
        route: () => '/usos',
        ref: Vue.ref,
        onBeforeUnmount() {},
        onMounted: (cb) => (mounted = cb),
        fetch,
    };
    const vm = new Function(...Object.keys(deps), script)(...Object.values(deps)).setup(
        { asset: { mime: 'audio/mpeg', preview_url: '/archivo.mp3' } },
        { expose() {} },
    );
    vm.player.value = {};
    mounted();
    return vm;
}

test('el reproductor intenta cualquier formato: canPlayType rechaza los .mov que el navegador sí reproduce', () => {
    const vm = mountDetail();
    assert.equal(vm.player.value.src, '/archivo.mp3');
    assert.equal(vm.playback.value, '');
});

test('el reproductor distingue un error HTTP de un formato que no puede decodificar', async () => {
    const missing = mountDetail(false);
    await missing.mediaError({ target: { error: { code: 4 } } });
    assert.match(missing.playback.value, /conexión/);
    const intact = mountDetail();
    await intact.mediaError({ target: { error: { code: 4 } } });
    assert.match(intact.playback.value, /códec/);
    await intact.mediaError({ target: { error: { code: 2 } } });
    assert.match(intact.playback.value, /conexión/);
});

test('el diagnóstico pide solo el primer byte y descarta el cuerpo aunque el servidor ignore Range', async () => {
    let request, cancelled = false;
    const vm = mountDetail(true, async (url, options) => {
        request = { url, ...options };
        return { ok: true, body: { cancel: async () => { cancelled = true; } } };
    });
    await vm.mediaError({ target: { error: { code: 4 } } });
    assert.equal(request.url, '/archivo.mp3');
    assert.equal(request.method, 'GET');
    assert.equal(new Headers(request.headers).get('Range'), 'bytes=0-0');
    assert.equal(cancelled, true);
    assert.match(vm.playback.value, /códec/);
});

test('un fallo temporal de validación conserva el audio y reintenta sin subir sus bytes', async () => {
    let transfers = 0, released = 0;
    const queue = resourceQueue([], async (_file, options) => {
        transfers++;
        options.onInitiated('audio');
        throw Object.assign(new Error('Validación pendiente'), {resume: async () => ({id:'audio'})});
    }, async () => {}, async () => { released++; });
    await queue.add([{name:'voz.wav'}], 'campaña');
    await queue.retry(queue.rows[0]);
    assert.equal(queue.rows[0].state,'listo');
    assert.equal(transfers,1);
    assert.equal(released,0);
});

test('al superar el límite por minuto la cola espera lo que pide el servidor y sigue sola', async () => {
    const waits = [];
    let calls = 0;
    const queue = resourceQueue(
        [],
        async (file) => {
            if (++calls === 1) throw Object.assign(new HttpError('Demasiadas peticiones', 429), { retryAfter: 7 });
            return { id: file.name };
        },
        async () => {},
        async () => {},
        () => {},
        async (ms) => {
            waits.push(ms);
        },
    );
    await queue.add([{ name: 'a' }, { name: 'b' }, { name: 'c' }, { name: 'd' }], null);
    assert.deepEqual(waits, [7000]);
    assert.deepEqual(queue.rows.map((row) => row.state), ['listo', 'listo', 'listo', 'listo']);
});
