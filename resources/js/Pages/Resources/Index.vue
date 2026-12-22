<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import BaseDialog from '@/Components/BaseDialog.vue';
import FlashBanner from '@/Components/FlashBanner.vue';
import Icon from '@/Components/Icon.vue';
import MediaImportSources from '@/Components/MediaImportSources.vue';
import MediaImportStatus from '@/Components/MediaImportStatus.vue';
import UnsavedGuard from '@/Components/UnsavedGuard.vue';
import { useLoadMore } from '@/Composables/useLoadMore';
import { useMediaImports } from '@/Composables/useMediaImports';
import { useResourceFilters } from '@/Composables/useResourceFilters';
import { useResourcePage } from '@/Composables/useResourcePage';
import { useResourceTree } from '@/Composables/useResourceTree';
import { useResourceUploads } from '@/Composables/useResourceUploads';
import { useThumbnailPolling } from '@/Composables/useThumbnailPolling';
import { count, formatBytes, resourceTypes } from '@/lib/media';
import { selectResources } from '@/lib/resourceTree';
import { studioRequest } from '@/Studio/api';
import FolderBranch from './FolderBranch.vue';
import ResourceCard from './ResourceCard.vue';
import ResourceDetail from './ResourceDetail.vue';
import ResourceFilters from './ResourceFilters.vue';
import ResourceUploadRows from './ResourceUploadRows.vue';

const props = defineProps({ brand: Object, initial: Object, filters: Object, limits: Object, drivePicker: Object, giphy: Object });
const url = () => route('brands.resources.index', props.brand.id);

// Carpetas y filtros
const selected = ref(props.filters.scope === 'unclassified' ? 'unclassified' : (props.filters.folder_id ?? 'root'));
const unclassified = computed(() => selected.value === 'unclassified');
const folders = ref(props.initial.folders ?? []);
const quota = ref(props.initial.quota);
const { nodes, folderName, ancestors, path, expanded, tree, focused, focusNode, toggle, keydown } = useResourceTree(folders, selected, select, true);
const {
    filters, active: hasFilters, everywhere, folder: selectedFolder, parameters, change: changeFilter, reset, narrow,
} = useResourceFilters(selected, props.filters);
const subfolders = computed(() =>
    hasFilters.value || unclassified.value ? [] : folders.value.filter((folder) => (folder.parent_id ?? null) === selectedFolder.value),
);

// Mensajes: lo que ha ido bien se anuncia y lo que ha fallado se muestra como error.
const message = ref('');
const problem = ref('');
const outcomes = ref([]);
function clearMessages() {
    message.value = '';
    problem.value = '';
    outcomes.value = [];
}

// Listado
const { assets, cursor, loading, error, refresh, more, abort, search, updateThumbnails } = useResourcePage(
    url,
    () => parameters.value,
    props.initial,
    (result) => {
        const visible = new Set(assets.value.map((item) => item.id));
        selection.value.ids = selection.value.ids.filter((id) => visible.has(id));
        if (!visible.has(selection.value.anchor)) selection.value.anchor = null;
        if (result.folders) {
            folders.value = result.folders;
            if (!nodes.value.some((node) => node.id === focused.value)) focusNode(selected.value);
        }
        if (result.quota) quota.value = result.quota;
        if (result.imports) imports.track(result.imports);
    },
    (failure) => {
        if (![404, 409].includes(failure.status) || !selectedFolder.value) return;
        select('root');
        problem.value = 'La carpeta que tenías abierta ya no existe.';
    },
);
const sentinel = useLoadMore(() => (error.value || saving.value ? undefined : more()));
useThumbnailPolling(assets, updateThumbnails);
const saving = ref(false);
let refreshAfterChange = false;
let linkedSinceRefresh = new Set();
function refreshView(retain = false) {
    if (saving.value) {
        refreshAfterChange = true;
        return;
    }
    const added = linkedSinceRefresh;
    linkedSinceRefresh = new Set();
    return refresh(retain, added);
}
function reload() {
    clearSelection();
    assets.value = [];
    cursor.value = null;
    abort();
    refreshView();
}
function select(id) {
    focusNode(id);
    const narrowed = hasFilters.value && everywhere.value;
    if (narrowed) narrow();
    if (selected.value === id && !narrowed) return;
    selected.value = id;
    clearMessages();
    reload();
}
function filterChanged(key, value) {
    changeFilter(key, value);
    clearSelection();
    clearMessages();
    if (saving.value) {
        abort();
        cursor.value = null;
        refreshAfterChange = true;
    } else search();
}
function resetFilters() {
    reset();
    filterChanged('search', '');
}
function searchIn(all) {
    everywhere.value = all;
    reload();
}

// La dirección guarda la carpeta y los filtros para poder recargar o volver atrás, y nunca el listado, que al volver se pide de
// nuevo. La vista se recuerda en el navegador.
let addressTimer;
function rememberAddress() {
    const query = new URLSearchParams(parameters.value).toString();
    router.replace({
        url: url() + (query ? '?' + query : ''),
        preserveScroll: true,
        preserveState: true,
        props: (current) => ({ ...current, filters: { ...parameters.value }, initial: { folders: folders.value, quota: quota.value } }),
    });
}
watch(parameters, (now, before) => {
    clearTimeout(addressTimer);
    if (now.search === before.search) rememberAddress();
    else addressTimer = setTimeout(rememberAddress, 400);
});
const mode = ref('grid');
const viewKey = 'ss.resources.view';
function setMode(value) {
    mode.value = value;
    localStorage.setItem(viewKey, value);
}

// Subidas
const input = ref(null);
const rows = reactive([]);
const uploading = computed(() => rows.some((row) => ['pendiente', 'subiendo', 'vinculando'].includes(row.state)));
const queue = useResourceUploads(rows, props.brand.id, (asset) => linkedSinceRefresh.add(asset.id), () => refreshView(true));
async function enqueue(files, folder) {
    problem.value = '';
    try {
        await queue.add(Array.from(files), folder);
    } catch (failure) {
        problem.value = failure.message;
    }
}
function uploadInput(event) {
    enqueue(event.target.files, selectedFolder.value);
    event.target.value = '';
}

// Importaciones: siguen en el servidor aunque se salga de la página
const importing = ref(false);
const imports = useMediaImports({
    destination: () => ({ brand_id: props.brand.id, folder_id: selectedFolder.value }),
    onReady: (asset, { folder_id: folder }) => {
        linkedSinceRefresh.add(asset.id);
        message.value = `«${asset.name}» se ha importado en ${folderName(folder)}.`;
        refreshView(true);
    },
});

// Arrastre: archivos del equipo, una carpeta del árbol o los archivos seleccionados
const incoming = ref(false);
const draggedOver = ref(null);
let dragged = null;
let unfold;
const carriesFiles = (event) => Boolean(event.dataTransfer?.types.includes('Files'));
function startDrag(event, content, trigger) {
    dragged = content;
    event.dataTransfer.effectAllowed = 'move';
    event.dataTransfer.setData('text/plain', '');
    opener.value = trigger;
}
function dragFile(event, item) {
    const ids = selection.value.ids.includes(item.id) ? [...selection.value.ids] : [item.id];
    startDrag(event, { ids }, document.getElementById('select-' + item.id));
}
function overNode(event, id) {
    if (!dragged && !carriesFiles(event)) return;
    event.preventDefault();
    if (draggedOver.value === id) return;
    draggedOver.value = id;
    clearTimeout(unfold);
    unfold = setTimeout(() => expanded.add(id), 700);
}
function leaveNode() {
    clearTimeout(unfold);
    draggedOver.value = null;
}
function endDrag() {
    leaveNode();
    dragged = null;
    incoming.value = false;
}
function drop(event, destination) {
    const content = dragged;
    endDrag();
    if (destination === 'unclassified') {
        problem.value = 'Elige una carpeta de la marca como destino.';
        return;
    }
    const parent = destination === 'root' ? null : destination;
    if (event.dataTransfer.files.length) return enqueue(event.dataTransfer.files, parent);
    if (!content) return;
    if (content.folder) {
        if ((content.folder.parent_id ?? null) === parent) return;
        if (ancestors(destination).some((node) => node.id === content.folder.id)) {
            problem.value = 'Una carpeta no puede moverse dentro de sí misma.';
            return;
        }
        return mutate({ action: 'move_folder', item: content.folder, parent });
    }
    if (!unclassified.value && !hasFilters.value && parent === selectedFolder.value) return;
    const [id] = content.ids;
    if (content.ids.length === 1 && !unclassified.value) return mutate({ action: 'move_media', item: assets.value.find((asset) => asset.id === id), parent });
    return runBatch({ operation: unclassified.value ? 'attach' : 'move', ids: content.ids, parent, opener: opener.value });
}
function windowDragover(event) {
    // Las carpetas aceptan el arrastre (`overNode`); fuera de ellas ya no hay ninguna de destino.
    if (!event.defaultPrevented) leaveNode();
    if (!carriesFiles(event)) return;
    event.preventDefault();
    incoming.value = !unclassified.value;
}
function windowDragleave(event) {
    if (event.relatedTarget) return;
    leaveNode();
    incoming.value = false;
}
function fileDrop(event) {
    if (event.defaultPrevented || !event.dataTransfer?.files.length) return endDrag();
    event.preventDefault();
    drop(event, selected.value);
}

// Cambios en una carpeta o un archivo
const editor = ref(null);
const name = ref('');
const target = ref('');
const opener = ref(null);
const titles = {
    create_folder: 'Nueva carpeta',
    rename_folder: 'Renombrar carpeta',
    rename_media: 'Renombrar archivo',
    move_folder: 'Mover carpeta a…',
    move_media: 'Mover archivo a…',
    delete_folder: 'Borrar carpeta',
};
const done = {
    create_folder: 'Carpeta creada.',
    rename_folder: 'Carpeta renombrada.',
    rename_media: 'Archivo renombrado.',
    move_folder: 'Carpeta movida.',
    move_media: 'Archivo movido.',
    delete_folder: 'Carpeta borrada. Se ha conservado su contenido.',
};
const targets = computed(() =>
    folders.value.filter((folder) => editor.value?.action !== 'move_folder' || !ancestors(folder.id).some((node) => node.id === editor.value.item.id)),
);
function openEditor(action, item, event) {
    opener.value = event.currentTarget;
    editor.value = { action, item, error: '' };
    name.value = action.startsWith('rename') ? item.name : '';
    target.value = '';
}
function openFolderEditor(action, event) {
    openEditor(action, folders.value.find((folder) => folder.id === selected.value), event);
}
const change = (data) => studioRequest('POST', route('brands.resources.action', props.brand.id), data);
async function mutate({ action, item, parent, label }) {
    if (saving.value) return;
    if (loading.value) {
        abort();
        refreshAfterChange = true;
    }
    saving.value = true;
    clearMessages();
    const source = selected.value;
    const payload = { action };
    if (action.endsWith('_media')) payload.media_id = item.id;
    else if (item) payload.folder_id = item.id;
    if (['move_media', 'move_folder', 'create_folder'].includes(action)) payload.parent_id = parent;
    if (label !== undefined) payload.name = label;
    if (action === 'delete_folder') payload.confirmed = true;
    const before = { name: item?.name, parent: item?.parent_id };
    const index = assets.value.findIndex((asset) => asset.id === item?.id);
    const leaves = action === 'move_media' && !hasFilters.value && parent !== selectedFolder.value;
    if (action.startsWith('rename')) item.name = label;
    if (action === 'move_folder') item.parent_id = parent;
    if (leaves && index >= 0) assets.value.splice(index, 1);
    let failed = false;
    try {
        await change(payload);
        editor.value = null;
        if (action === 'create_folder') expanded.add(selected.value);
        if (action === 'delete_folder' && selected.value === item.id) {
            clearSelection();
            selected.value = item.parent_id ?? 'root';
            focusNode(selected.value);
        }
        if (action === 'move_folder') for (const node of ancestors(parent ?? 'root')) expanded.add(node.id);
        if (action === 'move_media') detail.value = null;
        if (leaves) selection.value.ids = selection.value.ids.filter((id) => id !== item.id);
        if (action !== 'rename_folder' && action !== 'move_folder' && (action !== 'rename_media' || filters.search || filters.sort === 'name'))
            refreshAfterChange = true;
        message.value = done[action];
    } catch (failure) {
        failed = true;
        if (action.startsWith('rename')) item.name = before.name;
        if (action === 'move_folder') item.parent_id = before.parent;
        if (leaves && index >= 0 && source === selected.value && !assets.value.some((asset) => asset.id === item.id))
            assets.value.splice(index, 0, item);
        // Otra pestaña ha cambiado el árbol: se vuelve a pedir para no repetir el mismo error.
        if ([404, 409].includes(failure.status)) refreshAfterChange = true;
        if (editor.value) editor.value.error = failure.message;
        else problem.value = failure.message;
    } finally {
        saving.value = false;
        if (refreshAfterChange) {
            refreshAfterChange = false;
            await refreshView(selected.value === source);
        }
    }

    await nextTick();
    if (editor.value || saving.value || detail.value) return;
    if (
        !nodes.value.some((node) => node.id === focused.value) ||
        (!failed && ['delete_folder', 'move_folder'].includes(action)) ||
        selected.value !== source
    ) {
        focusNode(selected.value);
    } else if (opener.value?.isConnected) {
        const doc = opener.value.ownerDocument;
        if (!doc || doc.activeElement === doc.body || doc.activeElement === opener.value) opener.value.focus();
    } else if (item && assets.value.some((asset) => asset.id === item.id)) focusFile(item.id);
    else focusNode(selected.value);
}
function submit() {
    const { action, item } = editor.value;
    editor.value.error = '';
    return mutate({
        action,
        item,
        parent: action === 'create_folder' ? selectedFolder.value : target.value || null,
        label: action.startsWith('rename') || action === 'create_folder' ? name.value.trim() : undefined,
    });
}

// Selección y lotes
const selection = ref({ ids: [], anchor: null });
const detail = ref(null);
const detailOpener = ref(null);
const batchDialog = ref(null);
const batchOpener = ref(null); // sobrevive al diálogo: se lee al cerrarlo
// Las demás marcas propias, que pueden compartir un archivo sin duplicarlo.
const page = usePage();
const otherBrands = computed(() => (page.props.shell?.brands ?? []).filter((brand) => brand.id !== props.brand.id));
const batches = {
    compose: { title: 'Usar en publicación' },
    share: {
        title: 'Añadir a otra marca', one: 'archivo añadido', many: 'archivos añadidos',
        help: 'Quedarán en la raíz de los Recursos de la marca que elijas y seguirán en esta. El archivo es el mismo y cuenta una sola vez en tu espacio.',
    },
    attach: { title: 'Añadir a esta marca', one: 'archivo añadido', many: 'archivos añadidos', help: '' },
    move: { title: 'Mover a…', one: 'archivo movido', many: 'archivos movidos', help: '' },
    unlink: {
        title: 'Quitar de esta marca', one: 'archivo quitado', many: 'archivos quitados',
        help: 'Los archivos originales se conservan. Si ninguna otra marca los usa, quedarán en «Sin clasificar».',
    },
    delete: {
        title: 'Borrar el archivo', one: 'archivo borrado', many: 'archivos borrados',
        help: 'Se borra de todas las marcas y no se puede deshacer. Las publicaciones ya publicadas dejarán de mostrarlo en la aplicación. Lo que siga en uso no se borra.',
    },
};
const batchTitle = (operation, ids) => (operation === 'delete' && ids.length > 1 ? 'Borrar los archivos' : batches[operation].title);
const operations = computed(() =>
    unclassified.value ? ['attach', 'delete'] : ['compose', 'move', ...(otherBrands.value.length ? ['share'] : []), 'unlink', 'delete'],
);
const selectedText = computed(() => count(selection.value.ids.length, 'seleccionado', 'seleccionados'));
const statusText = computed(() => {
    if (loading.value) return 'Cargando recursos…';
    if (message.value) return message.value;
    return hasFilters.value ? count(assets.value.length, 'archivo visible', 'archivos visibles') + '.' : '';
});
const listError = computed(() => [error.value, problem.value].filter(Boolean).join(' '));
function clearSelection() {
    selection.value = { ids: [], anchor: null };
}
function pick(item, event, alternate = false) {
    if (saving.value) return;
    selection.value = selectResources(
        selection.value,
        assets.value.map((asset) => asset.id),
        item.id,
        alternate ? { ctrlKey: true, shiftKey: event.shiftKey } : event,
    );
}
function pickCard(item, event) {
    if (saving.value || event.target.closest('button, a, input')) return;
    pick(item, event);
    focusFile(item.id);
}
function selectAll() {
    selection.value = { ids: assets.value.map((asset) => asset.id), anchor: assets.value[0]?.id };
}
function openDetail(item, event) {
    clearMessages();
    detailOpener.value = event.currentTarget;
    detail.value = item;
}
function openCard(item, event) {
    if (!event.target.closest('button, a, input')) openDetail(item, { currentTarget: document.getElementById('select-' + item.id) });
}
function studio() {
    const item = detail.value;
    if (saving.value || !item) return;
    if (uploading.value) {
        problem.value = 'Espera a que terminen las subidas para abrir el Estudio.';
        return;
    }
    saving.value = true;
    router.post(
        route('studio.designs.from-image', props.brand.id),
        { media_id: item.id, request_key: crypto.randomUUID() },
        {
            onFinish: () => {
                saving.value = false;
            },
        },
    );
}
function focusFile(id) {
    const button = document.getElementById('select-' + id);
    if (button) button.focus();
    else focusNode(selected.value);
}
function fileKey(event, item) {
    if (event.target.closest('input,textarea,select,[contenteditable="true"]') || saving.value) return;
    // Con el menú del archivo abierto, las teclas son del menú.
    if (event.target.closest('[data-actions]')?.querySelector('[aria-expanded="true"]')) return;
    const ids = assets.value.map((asset) => asset.id);
    const key = event.key;
    if (key === 'Enter' && event.target.closest('button, a')) return;
    if ((event.ctrlKey || event.metaKey) && key.toLowerCase() === 'a') selectAll();
    else if (key === 'Escape') clearSelection();
    else if (key === 'F2' && !unclassified.value) openEditor('rename_media', item, { currentTarget: event.target });
    else if (key === 'Delete' || key === 'Backspace')
        prepareBatch(
            unclassified.value ? 'delete' : 'unlink',
            { currentTarget: event.target },
            selection.value.ids.length ? selection.value.ids : [item.id],
        );
    else if (key.startsWith('Arrow')) {
        const grid = event.target.closest('ul');
        const columns = mode.value === 'grid' && grid ? getComputedStyle(grid).gridTemplateColumns.split(' ').length : 1;
        const step = { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -columns, ArrowDown: columns }[key];
        const id = ids[Math.min(ids.length - 1, Math.max(0, ids.indexOf(item.id) + step))];
        if (event.shiftKey && !selection.value.anchor) selection.value.anchor = item.id;
        if ((!event.ctrlKey && !event.metaKey) || event.shiftKey) pick({ id }, event);
        focusFile(id);
    } else return;
    event.preventDefault();
}
function prepareBatch(operation, event, ids = selection.value.ids) {
    if (saving.value || !ids.length) return;
    clearMessages();
    if (ids.length > 50) {
        problem.value = 'Selecciona un máximo de 50 archivos por lote.';
        return;
    }
    const batch = { operation, ids: [...ids], opener: event.currentTarget, parent: '', brand: '', error: '' };
    batchOpener.value = batch.opener;
    if (operation === 'compose') runBatch(batch);
    else batchDialog.value = batch;
}
/** Lo que pasó con el lote: los fallos se listan con su motivo, salvo en un solo archivo, donde el motivo basta. */
function report(operation, results, brand) {
    const failures = results.filter((row) => row.status !== 200);
    const { one, many } = batches[operation];
    if (results.length === 1 && failures.length) {
        problem.value = failures[0].reason;
        return;
    }
    if (operation === 'compose') problem.value = count(failures.length, 'archivo no se puede usar en una publicación:', 'archivos no se pueden usar en una publicación:');
    else {
        message.value = count(results.length - failures.length, one, many) + (operation === 'share' ? ` a ${brand}` : '') + '.';
        if (!failures.length) return;
        problem.value = count(failures.length, 'archivo no ha cambiado:', 'archivos no han cambiado:');
    }
    outcomes.value = failures;
}
async function runBatch({ operation, ids, parent, brand, opener: trigger }) {
    if (saving.value) return;
    const before = [...assets.value];
    const source = JSON.stringify(parameters.value);
    const names = new Map(before.map((asset) => [asset.id, asset.name]));
    if (loading.value) refreshAfterChange = true;
    abort();
    saving.value = true;
    clearMessages();
    const removes = ['unlink', 'delete', 'attach'].includes(operation) || (operation === 'move' && !hasFilters.value && (parent || null) !== selectedFolder.value);
    if (removes) assets.value = before.filter((item) => !ids.includes(item.id));
    let result;
    let failureText = '';
    try {
        result = await studioRequest('POST', route('brands.resources.batch', brand || props.brand.id), {
            operation: operation === 'share' ? 'attach' : operation,
            media_ids: ids,
            ...(['move', 'attach', 'share'].includes(operation) ? { parent_id: parent || null } : {}),
            ...(operation === 'delete' && unclassified.value ? { scope: 'unclassified' } : {}),
        });
    } catch (failure) {
        result = failure.data?.results ? failure.data : null;
        failureText = failure.message;
    } finally {
        saving.value = false;
    }
    const here = source === JSON.stringify(parameters.value);
    const successes = new Set((result?.results ?? []).filter((row) => row.status === 200).map((row) => row.id));
    if (here && removes) assets.value = before.filter((item) => !successes.has(item.id));
    if (!result) {
        if (batchDialog.value) batchDialog.value.error = failureText;
        else problem.value = failureText;
        if (refreshAfterChange) {
            refreshAfterChange = false;
            await refreshView(here);
        }
        await nextTick();
        if (trigger?.isConnected && trigger.closest?.('dialog')?.open) trigger.focus();
        return;
    }
    batchDialog.value = null;
    if (result.url) {
        router.visit(result.url);
        return;
    }
    if (here) {
        report(
            operation,
            result.results.map((row) => ({ ...row, name: names.get(row.id) ?? row.id })),
            otherBrands.value.find((item) => item.id === brand)?.name,
        );
        // Tras un cambio queda seleccionado lo que falló; para publicar, lo que sirve.
        const composing = operation === 'compose' && successes.size > 0;
        selection.value = { ids: ids.filter((id) => successes.has(id) === composing), anchor: null };
        if (operation !== 'share' && detail.value && successes.has(detail.value.id)) detail.value = null;
    }
    const stale = refreshAfterChange || result.results.some((row) => [404, 409].includes(row.status));
    refreshAfterChange = false;
    if (stale || (successes.size && !['compose', 'share'].includes(operation)) || !here) await refreshView(here);
    await nextTick();
    if (!here || detail.value) return;
    if (selection.value.ids.length) focusFile(selection.value.ids[0]);
    else if (trigger?.isConnected && !trigger.disabled) trigger.focus();
    else focusFile(assets.value[0]?.id);
}

const listeners = { dragover: windowDragover, dragleave: windowDragleave, drop: fileDrop, dragend: endDrag };
onMounted(() => {
    if (localStorage.getItem(viewKey) === 'list') mode.value = 'list';
    if (props.initial.media) {
        imports.track(props.initial.imports);
        rememberAddress();
    } else refresh();
    for (const [type, listener] of Object.entries(listeners)) window.addEventListener(type, listener);
});
onBeforeUnmount(() => {
    for (const [type, listener] of Object.entries(listeners)) window.removeEventListener(type, listener);
    clearTimeout(addressTimer);
    clearTimeout(unfold);
    abort();
    rows.forEach(queue.cancel);
});
</script>
<template>
    <Head :title="'Recursos · ' + brand.name" />
    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="min-w-0">
                    <p class="text-sm text-foreground-secondary">{{ brand.name }}</p>
                    <h1 class="text-2xl font-bold text-foreground-strong">Recursos</h1>
                </div>
                <div class="flex flex-wrap items-center gap-3">
                    <p v-if="quota" class="text-sm text-foreground-secondary"
                        >{{ formatBytes(quota.used) }} de {{ formatBytes(quota.limit) }} usados</p
                    >
                    <template v-if="!unclassified">
                        <button type="button" class="btn-primary" @click="input.click()"
                            ><Icon name="upload" class="h-4 w-4" />Subir archivos</button
                        >
                        <button
                            type="button"
                            class="btn-secondary"
                            :aria-expanded="importing"
                            aria-controls="resource-import"
                            @click="importing = !importing"
                            >Importar</button
                        >
                    </template>
                    <input
                        ref="input"
                        type="file"
                        multiple
                        class="sr-only"
                        tabindex="-1"
                        aria-label="Seleccionar archivos"
                        :accept="resourceTypes.join(',')"
                        @change="uploadInput"
                    />
                </div>
            </div>
        </template>
        <p v-if="!unclassified" class="mb-3 text-sm text-foreground-secondary"
            >Imágenes hasta {{ formatBytes(limits.image) }}, vídeos hasta {{ formatBytes(limits.video) }}, audios hasta
            {{ formatBytes(limits.audio) }} y PDF hasta {{ formatBytes(limits.pdf) }}.</p
        >
        <div v-show="importing && !unclassified" id="resource-import" class="card mb-3 p-4">
            <MediaImportSources :imports="imports" :drive-picker="drivePicker" :giphy="giphy.enabled" />
            <p class="mt-1 text-xs text-foreground-muted"
                >Se guardará en {{ path(selectedFolder ?? 'root') }}. Puedes salir de la página mientras se descarga.</p
            >
        </div>
        <MediaImportStatus
            :class="imports.items.value.length || imports.error.value ? 'mb-3' : ''"
            :imports="imports"
            :folder-name="folderName"
        />
        <div class="grid min-w-0 gap-4 lg:grid-cols-[15rem_minmax(0,1fr)]">
            <aside class="card min-w-0 self-start p-3">
                <h2 class="mb-2 font-semibold">Carpetas</h2>
                <ul ref="tree" role="tree" aria-label="Carpetas de Recursos" @keydown="keydown">
                    <FolderBranch
                        movable
                        :nodes="nodes"
                        :level="1"
                        :expanded="expanded"
                        :selected="selected"
                        :focused="focused"
                        :dragged-over="draggedOver"
                        @focus-node="(id) => (focused = id)"
                        @toggle="toggle"
                        @select="select"
                        @drop-node="drop"
                        @over-node="overNode"
                        @drag-node="
                            (event, node) =>
                                startDrag(
                                    event,
                                    { folder: folders.find((folder) => folder.id === node.id) },
                                    event.currentTarget.closest('[role=treeitem]'),
                                )
                        "
                        @drag-end="endDrag"
                    />
                </ul>
                <div v-if="!unclassified" class="mt-3 flex flex-wrap gap-2 border-t border-control-border pt-3">
                    <button type="button" class="btn-secondary" @click="openEditor('create_folder', null, $event)"
                        >Nueva carpeta</button
                    >
                    <template v-if="selectedFolder">
                        <button
                            v-for="action in ['rename_folder', 'move_folder', 'delete_folder']"
                            :key="action"
                            type="button"
                            class="link text-sm"
                            @click="openFolderEditor(action, $event)"
                            >{{ titles[action] }}</button
                        >
                    </template>
                </div>
            </aside>
            <section class="relative min-w-0 space-y-3" aria-labelledby="resource-folder">
                <div
                    v-if="incoming"
                    class="pointer-events-none absolute inset-0 z-20 grid place-items-start justify-center rounded-xl border-2 border-dashed border-focus bg-accent-soft/90 p-10"
                    aria-hidden="true"
                >
                    <p class="text-lg font-semibold text-accent-strong"
                        >Suelta los archivos para subirlos a {{ folderName(draggedOver ?? selected) }}</p
                    >
                </div>
                <h2 id="resource-folder" class="break-words text-xl font-semibold">{{
                    hasFilters && (everywhere || !selectedFolder) && !unclassified ? 'Resultados en toda la marca' : path(selected)
                }}</h2>
                <ResourceUploadRows :rows="rows" :folder-name="folderName" :queue="queue" />
                <ResourceFilters
                    :filters="filters"
                    :active="hasFilters"
                    :folder="selectedFolder ? folderName(selected) : undefined"
                    :everywhere="everywhere"
                    @change="filterChanged"
                    @reset="resetFilters"
                    @scope="searchIn"
                >
                    <div role="group" aria-label="Vista" class="flex shrink-0 gap-1">
                        <button
                            v-for="[value, label, icon] in [
                                ['grid', 'Cuadrícula', 'grid'],
                                ['list', 'Lista', 'list'],
                            ]"
                            :key="value"
                            type="button"
                            class="btn-toggle h-10 w-10 px-0"
                            :aria-label="label"
                            :title="label"
                            :aria-pressed="mode === value"
                            @click="setMode(value)"
                            ><Icon :name="icon" class="h-5 w-5"
                        /></button>
                    </div>
                </ResourceFilters>
                <div
                    v-if="selection.ids.length"
                    class="card sticky top-2 z-10 flex flex-wrap items-center gap-2 p-3"
                    role="toolbar"
                    aria-label="Acciones de selección"
                >
                    <strong class="mr-2">{{ selectedText }}</strong>
                    <button
                        v-for="operation in operations"
                        :key="operation"
                        type="button"
                        :class="operation === 'delete' ? 'btn-danger-outline' : operation === operations[0] ? 'btn-primary' : 'btn-secondary'"
                        :disabled="saving"
                        @click="prepareBatch(operation, $event)"
                        >{{ batchTitle(operation, selection.ids) }}</button
                    >
                    <button type="button" class="link" @click="clearSelection">Limpiar selección</button>
                </div>
                <div class="space-y-3" :class="detail ? 'invisible' : ''">
                    <FlashBanner :error="listError">
                        <template #error>
                            <ul
                                v-if="outcomes.length"
                                aria-label="Archivos sin cambiar"
                                class="max-h-44 list-disc overflow-auto pl-5"
                            >
                                <li v-for="row in outcomes" :key="row.id" class="break-words"
                                    >{{ row.name }}: {{ row.reason }}</li
                                >
                            </ul>
                            <button v-if="error" type="button" class="link" @click="cursor ? more() : refresh(true)"
                                >Reintentar</button
                            >
                        </template>
                    </FlashBanner>
                    <p role="status" class="text-sm text-foreground-secondary"
                        >{{ statusText
                        }}<span v-if="selection.ids.length" class="sr-only"> {{ selectedText }}.</span></p
                    >
                </div>
                <ul
                    v-if="subfolders.length"
                    aria-label="Subcarpetas"
                    class="grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-4"
                >
                    <li v-for="folder in subfolders" :key="folder.id" class="min-w-0">
                        <button
                            type="button"
                            class="card flex w-full min-w-0 items-center gap-3 p-3 text-left hover:bg-surface-hover"
                            :class="draggedOver === folder.id ? 'bg-accent-soft ring-2 ring-accent' : ''"
                            @click="select(folder.id)"
                            @dragover="overNode($event, folder.id)"
                            @drop.prevent.stop="drop($event, folder.id)"
                        >
                            <Icon name="folder" class="h-6 w-6 shrink-0 text-accent" />
                            <span class="min-w-0">
                                <span class="block break-words font-medium">{{ folder.name }}</span>
                                <span class="block text-xs text-foreground-secondary">{{
                                    count(folder.files, 'archivo', 'archivos')
                                }}</span>
                            </span>
                        </button>
                    </li>
                </ul>
                <div v-if="!assets.length && !loading && !error" class="card p-6 text-center">
                    <template v-if="hasFilters">
                        <h3 class="font-semibold">No hay coincidencias</h3>
                        <button type="button" class="link mt-2" @click="resetFilters"
                            >Mostrar todos los archivos</button
                        >
                    </template>
                    <template v-else-if="unclassified">
                        <h3 class="font-semibold">No hay archivos sin clasificar</h3>
                        <button type="button" class="link mt-2" @click="select('root')">Volver a la raíz</button>
                    </template>
                    <template v-else>
                        <h3 class="font-semibold">{{
                            subfolders.length ? 'No hay archivos sueltos en esta carpeta' : 'Esta carpeta está vacía'
                        }}</h3>
                        <p class="mt-1 text-sm text-foreground-secondary"
                            >Arrastra aquí tus archivos o elígelos de tu equipo.</p
                        >
                        <button type="button" class="link mt-2" @click="input.click()">{{
                            folders.length ? 'Subir archivos aquí' : 'Subir el primer archivo'
                        }}</button>
                    </template>
                </div>
                <ul
                    v-if="assets.length"
                    aria-label="Archivos"
                    :class="mode === 'grid' ? 'grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-4' : 'space-y-1'"
                >
                    <ResourceCard
                        v-for="asset in assets"
                        :key="asset.id"
                        :asset="asset"
                        :selected="selection.ids.includes(asset.id)"
                        :list="mode === 'list'"
                        :linked="!unclassified"
                        :busy="saving"
                        :location="'folder_id' in asset ? path(asset.folder_id ?? 'root') : undefined"
                        draggable="true"
                        @keydown="fileKey($event, asset)"
                        @click="pickCard(asset, $event)"
                        @dblclick="openCard(asset, $event)"
                        @dragstart="dragFile($event, asset)"
                        @dragend="endDrag"
                        @toggle="pick(asset, $event, true)"
                        @open="openDetail(asset, $event)"
                        @edit="(action, event) => openEditor(action, asset, event)"
                        @batch="(operation, event) => prepareBatch(operation, event, [asset.id])"
                    />
                </ul>
                <div v-if="cursor" ref="sentinel" class="text-center">
                    <button type="button" class="btn-secondary" :disabled="loading" @click="more">Cargar más</button>
                </div>
                <div v-if="assets.length" class="flex flex-wrap items-start gap-x-6 gap-y-2 text-sm">
                    <button type="button" class="link" :disabled="saving" @click="selectAll"
                        >Seleccionar visibles</button
                    >
                    <details class="min-w-0 flex-1">
                        <summary class="cursor-pointer">Atajos de teclado y selección</summary>
                        <p class="mt-2 text-foreground-secondary"
                            >Clic para seleccionar, doble clic para ver el detalle, Mayús para un intervalo y Ctrl/Cmd
                            para añadir o quitar. Arrastra la selección a una carpeta para moverla. Ctrl/Cmd+A
                            selecciona los archivos cargados. Usa las flechas para navegar y Ctrl/Cmd + flechas para
                            mover el foco conservando la selección. F2 renombra, Supr o Retroceso quita de esta marca y
                            Esc limpia la selección.</p
                        >
                    </details>
                </div>
            </section>
        </div>
        <ResourceDetail
            v-if="detail"
            :key="detail.id"
            :asset="detail"
            :brand="brand.id"
            :linked="!unclassified"
            :shareable="otherBrands.length > 0"
            :opener="detailOpener"
            :folder="unclassified ? undefined : path('folder_id' in detail ? (detail.folder_id ?? 'root') : selected)"
            :message="message"
            :problem="problem"
            :busy="saving"
            @close="detail = null"
            @edit="(action, event) => openEditor(action, detail, event)"
            @batch="(operation, event) => prepareBatch(operation, event, [detail.id])"
            @studio="studio"
        />
        <BaseDialog
            :open="!!batchDialog"
            :return-focus-to="batchOpener"
            aria-labelledby="batch-title"
            class="m-auto w-[calc(100vw_-_2rem)] max-w-md rounded-xl bg-surface p-5 text-foreground shadow-xl backdrop:bg-overlay-strong/50"
            @close="batchDialog = null"
        >
            <form v-if="batchDialog" class="space-y-4" @submit.prevent="runBatch(batchDialog)">
                <h2
                    id="batch-title"
                    class="text-lg font-semibold"
                    >{{ batchTitle(batchDialog.operation, batchDialog.ids) }}</h2
                >
                <p>{{
                    batchDialog.ids.length === 1
                        ? assets.find((asset) => asset.id === batchDialog.ids[0])?.name
                        : count(batchDialog.ids.length, 'archivo', 'archivos')
                }}</p>
                <label v-if="['move', 'attach'].includes(batchDialog.operation)" class="block"
                    >Carpeta de destino<select v-model="batchDialog.parent" class="field w-full"
                        ><option value="">Raíz de la marca</option
                        ><option
                            v-for="folder in folders"
                            :key="folder.id"
                            :value="folder.id"
                            >{{ path(folder.id) }}</option
                        ></select
                    ></label
                >
                <template v-else>
                    <label v-if="batchDialog.operation === 'share'" class="block"
                        >Marca<select v-model="batchDialog.brand" class="field w-full" required
                            ><option value="" disabled>Elige una marca</option
                            ><option
                                v-for="item in otherBrands"
                                :key="item.id"
                                :value="item.id"
                                >{{ item.name }}</option
                            ></select
                        ></label
                    >
                    <p class="text-sm text-foreground-secondary">{{ batches[batchDialog.operation].help }}</p>
                </template>
                <p
                    v-if="batchDialog.error"
                    role="alert"
                    class="break-words text-sm text-danger"
                    >{{ batchDialog.error }}</p
                >
                <div class="flex flex-wrap justify-end gap-2">
                    <button type="button" class="btn-secondary" data-dialog-initial-focus @click="batchDialog = null"
                        >Cancelar</button
                    >
                    <button
                        :class="batchDialog.operation === 'delete' ? 'btn-danger' : 'btn-primary'"
                        :disabled="saving"
                        >{{
                        saving ? 'Un momento…' : 'Confirmar'
                        }}</button
                    >
                </div>
            </form>
        </BaseDialog>
        <BaseDialog
            :open="!!editor"
            :return-focus-to="opener"
            aria-labelledby="resource-dialog-title"
            class="m-auto w-[calc(100vw_-_2rem)] max-w-md rounded-xl bg-surface p-5 text-foreground shadow-xl backdrop:bg-overlay-strong/50"
            @close="editor = null"
        >
            <form v-if="editor" class="space-y-4" @submit.prevent="submit">
                <h2 id="resource-dialog-title" class="text-lg font-semibold">{{ titles[editor.action] }}</h2>
                <label v-if="editor.action.startsWith('move')" class="block"
                    >Carpeta de destino<select v-model="target" data-dialog-initial-focus class="field w-full"
                        ><option value="">Raíz de la marca</option
                        ><option
                            v-for="folder in targets"
                            :key="folder.id"
                            :value="folder.id"
                            >{{ path(folder.id) }}</option
                        ></select
                    ></label
                >
                <p v-else-if="editor.action === 'delete_folder'"
                    >Se borrará «{{ editor.item.name }}». Sus archivos y subcarpetas pasarán a la carpeta superior.</p
                >
                <label v-else class="block"
                    >Nombre<input
                        v-model="name"
                        data-dialog-initial-focus
                        required
                        :maxlength="editor.action === 'rename_media' ? 200 : 150"
                        class="field w-full"
                        :aria-invalid="!!editor.error || undefined"
                        aria-describedby="resource-dialog-error"
                /></label>
                <p v-if="editor.action === 'rename_media'" class="text-sm text-foreground-secondary"
                    >El nombre cambia en todas las marcas y publicaciones que usan este archivo.</p
                >
                <p
                    id="resource-dialog-error"
                    role="alert"
                    class="break-words text-sm text-danger"
                    >{{ editor.error }}</p
                >
                <div class="flex flex-wrap justify-end gap-2">
                    <button
                        type="button"
                        class="btn-secondary"
                        :data-dialog-initial-focus="editor.action === 'delete_folder' || undefined"
                        @click="editor = null"
                        >Cancelar</button
                    >
                    <button
                        :class="editor.action === 'delete_folder' ? 'btn-danger' : 'btn-primary'"
                        :disabled="saving"
                        >{{
                        editor.action === 'delete_folder' ? 'Borrar carpeta' : 'Guardar'
                        }}</button
                    >
                </div>
            </form>
        </BaseDialog>
        <UnsavedGuard
            :transferring="uploading"
            transfer-warning="Hay archivos subiendo. Si sales ahora, se cancelarán las subidas en curso."
        />
    </AuthenticatedLayout>
</template>
