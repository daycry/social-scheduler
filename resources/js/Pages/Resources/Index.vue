<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import BaseDialog from '@/Components/BaseDialog.vue';
import MediaThumbnail from '@/Components/MediaThumbnail.vue';
import { useResourcePage } from '@/Composables/useResourcePage';
import { studioRequest } from '@/Studio/api';
import { fieldErrorDetails, uploadMedia } from '@/lib/http';
import { resourceQueue } from '@/lib/resourceQueue';
import { treeKey, selectResources } from '@/lib/resourceTree';
import ResourceDetail from './ResourceDetail.vue';
import ResourceFilters from './ResourceFilters.vue';
import FolderBranch from './FolderBranch.vue';

const props = defineProps({ brand: Object, initial: Object, filters: Object });
const selected = ref(props.filters.scope === 'unclassified' ? 'unclassified' : (props.filters.folder_id ?? 'root'));
const focused = ref(selected.value);
const selectedFolder = computed(() => (['root', 'unclassified'].includes(selected.value) ? null : selected.value));
const unclassified = computed(() => selected.value === 'unclassified');
const folders = ref(props.initial.folders ?? []);
const breadcrumb = ref(props.initial.path ?? []);
const nodes = computed(() => [
    { id: 'root', name: 'Raíz de la marca', parent: null },
    ...folders.value.map((f) => ({ id: f.id, name: f.name, parent: f.parent_id ?? 'root' })),
    { id: 'unclassified', name: 'Sin clasificar', parent: null },
]);
const folderName = (id) => nodes.value.find((n) => n.id === (id ?? 'root'))?.name ?? 'Carpeta';
const ancestors = (id) => {
    const names = [];
    let node = nodes.value.find((n) => n.id === id);
    while (node && names.length < 7) {
        names.unshift(node);
        node = nodes.value.find((n) => n.id === node.parent);
    }
    return names;
};
const path = (id) =>
    ancestors(id)
        .map((node) => node.name)
        .join(' / ');
const expanded = reactive(new Set(['root']));
for (
    let node = nodes.value.find((n) => n.id === selected.value);
    node?.parent;
    node = nodes.value.find((n) => n.id === node.parent)
)
    expanded.add(node.parent);
const tree = ref(null),
    input = ref(null);
const mode = ref('grid'),
    draggedOver = ref(null),
    message = ref(''),
    saving = ref(false);
const quota = ref(props.initial.quota);
const url = () => route('brands.resources.index', props.brand.id);
const filterKeys = ['search', 'kind', 'sort', 'date_from', 'date_to', 'min_size', 'max_size', 'unused', 'origin'];
const filters = reactive(Object.fromEntries(filterKeys.map((key) => [key, props.filters[key] ?? ''])));
filters.unused = [true, 1, '1'].includes(filters.unused) ? '1' : '';
const queryFilters = computed(() =>
    Object.fromEntries(
        Object.entries(filters).filter(
            ([key, value]) => value !== '' && value != null && value !== false && !(key === 'sort' && value === 'recent'),
        ),
    ),
);
const hasFilters = computed(() => Object.keys(queryFilters.value).length > 0);
const { assets, cursor, loading, error, refresh, more, abort, search } = useResourcePage(
    url,
    () => ({
        ...queryFilters.value,
        ...(unclassified.value
            ? { scope: 'unclassified' }
            : selectedFolder.value
              ? { folder_id: selectedFolder.value }
              : {}),
    }),
    props.initial,
    (result) => {
        const visible = new Set(assets.value.map((item) => item.id));
        selection.value.ids = selection.value.ids.filter((id) => visible.has(id));
        if (!visible.has(selection.value.anchor)) selection.value.anchor = null;
        if (result.folders) {
            folders.value = result.folders;
            if (!nodes.value.some((node) => node.id === focused.value)) focusNode(selected.value);
        }
        if (result.path) breadcrumb.value = result.path;
        if (result.quota) quota.value = result.quota;
    },
);
const formatter = new Intl.NumberFormat('es', { maximumFractionDigits: 1 });
function formatBytes(bytes) {
    const units = ['B', 'KB', 'MB', 'GB', 'TB'];
    let value = bytes ?? 0;
    let unit = 0;
    while (value >= 1024 && unit < units.length - 1) {
        value /= 1024;
        unit++;
    }
    return formatter.format(value) + ' ' + units[unit];
}
const change = (data) => studioRequest('POST', route('brands.resources.action', props.brand.id), data);
function focusNode(id) {
    focused.value = id;
    nextTick(() => tree.value?.querySelector('[data-node="' + id + '"]')?.focus());
}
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
function select(id) {
    focusNode(id);
    if (selected.value !== id) {
        clearSelection();
        selected.value = id;
        assets.value = [];
        cursor.value = null;
        abort();
        refreshView();
    }
}
function toggle(id) {
    if (expanded.has(id)) expanded.delete(id);
    else expanded.add(id);
    focusNode(id);
}
let buffer = '',
    lastKey = 0;
function keydown(event) {
    if (event.ctrlKey || event.altKey || event.metaKey) return;
    let key = event.key;
    if (key === 'Enter' || key === ' ') {
        event.preventDefault();
        select(focused.value);
        return;
    }
    if (key.length === 1) {
        buffer = Date.now() - lastKey < 600 ? buffer + key : key;
        lastKey = Date.now();
        key = buffer;
    } else if (!['ArrowDown', 'ArrowUp', 'ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(key)) return;
    event.preventDefault();
    focusNode(treeKey(nodes.value, expanded, focused.value, key));
}

const rows = reactive([]);
const statusText = computed(() => {
    const listStatus = loading.value ? 'Cargando recursos…' : hasFilters.value ? assets.value.length + ' archivos visibles.' : '';
    const queueError = rows.findLast((row) => row.error)?.error;
    return [error.value || message.value || listStatus, queueError].filter(Boolean).join(' ');
});
let uploadsChanged = false;
const queue = resourceQueue(
    rows,
    async (file, options, folder) => {
        const asset = await uploadMedia(file, {
            ...options,
            storeUrl: route('brands.resources.upload', {
                brand: props.brand.id,
                ...(folder ? { folder_id: folder } : {}),
            }),
            errorDetails: fieldErrorDetails,
        });
        uploadsChanged = true;
        return asset;
    },
    async (asset, folder) => {
        await change({ action: 'attach', media_id: asset.id, parent_id: folder });
        linkedSinceRefresh.add(asset.id);
        uploadsChanged = true;
        message.value = 'Archivo añadido a ' + folderName(folder) + '.';
    },
    async (id) => {
        await studioRequest('DELETE', route('media.destroy', id));
        uploadsChanged = true;
    },
    async () => {
        if (uploadsChanged) {
            uploadsChanged = false;
            await refreshView(true);
        }
    },
);
async function enqueue(files, folder) {
    try {
        await queue.add(Array.from(files), folder);
    } catch (failure) {
        message.value = failure.message;
    }
}
function uploadInput(event) {
    enqueue(event.target.files, selectedFolder.value);
    event.target.value = '';
}
const nativeFileDrag = ref(false);
let fileDrag = null;
function startFileDrag(event, item) {
    if (
        nativeFileDrag.value ||
        unclassified.value ||
        saving.value ||
        event.button !== 0 ||
        event.target.closest('button, a, input')
    )
        return;
    fileDrag = {
        item,
        pointer: event.pointerId,
        x: event.clientX,
        y: event.clientY,
        opener: event.currentTarget.querySelector('button'),
    };
}
function dragDestination(event) {
    if (
        !fileDrag ||
        fileDrag.pointer !== event.pointerId ||
        Math.hypot(event.clientX - fileDrag.x, event.clientY - fileDrag.y) < 6
    )
        return null;
    const element = event.target.ownerDocument?.elementFromPoint(event.clientX, event.clientY) ?? event.target;
    return element.closest('[data-node]')?.dataset.node ?? null;
}
function trackFileDrag(event) {
    if (fileDrag) draggedOver.value = dragDestination(event);
}
function cancelFileDrag() {
    fileDrag = null;
    draggedOver.value = null;
}
function endFileDrag(event) {
    if (!fileDrag || fileDrag.pointer !== event.pointerId) return;
    const id = dragDestination(event);
    const { item, opener: button } = fileDrag;
    cancelFileDrag();
    if (id && id !== 'unclassified' && id !== selected.value) {
        opener.value = button;
        mutate({ action: 'move_media', item, parent: id === 'root' ? null : id });
    }
}
function drag(event, item, folder = false) {
    event.dataTransfer.setData('application/x-resource', JSON.stringify({ id: item.id, folder }));
    event.dataTransfer.effectAllowed = 'move';
    opener.value = folder
        ? event.currentTarget.closest('[role="treeitem"]')
        : document.getElementById('action-' + item.id);
}
function drop(event, id) {
    draggedOver.value = null;
    if (id === 'unclassified') {
        message.value = 'Elige una carpeta de la marca como destino.';
        return;
    }
    const parent = id === 'root' ? null : id;
    if (event.dataTransfer.files.length) return enqueue(event.dataTransfer.files, parent);
    const raw = event.dataTransfer.getData('application/x-resource');
    if (!raw) return;
    let data;
    try {
        data = JSON.parse(raw);
    } catch {
        message.value = 'El elemento arrastrado no es válido.';
        return;
    }
    const item = (data.folder ? folders.value : assets.value).find((i) => i.id === data.id);
    if (data.folder && ancestors(id).some((node) => node.id === data.id)) {
        message.value = 'Una carpeta no puede moverse dentro de sí misma.';
        return;
    }
    if (item) mutate({ action: data.folder ? 'move_folder' : 'move_media', item, parent });
}

const editor = ref(null),
    name = ref(''),
    target = ref(''),
    opener = ref(null);
function openEditor(action, item, event) {
    opener.value = event.currentTarget;
    editor.value = { action, item };
    name.value = action.startsWith('rename') ? item.name : '';
    target.value = '';
}
const titles = {
    create_folder: 'Nueva carpeta',
    rename_folder: 'Renombrar carpeta',
    rename_media: 'Renombrar archivo',
    move_folder: 'Mover carpeta a…',
    move_media: 'Mover a…',
    delete_folder: 'Borrar carpeta',
};
const targets = computed(() =>
    folders.value.filter((f) => {
        if (editor.value?.action !== 'move_folder') return true;
        let node = f;
        while (node) {
            if (node.id === editor.value.item.id) return false;
            node = folders.value.find((other) => other.id === node.parent_id);
        }
        return true;
    }),
);
async function mutate({ action, item, parent, label }) {
    if (saving.value) return;
    if (loading.value) {
        abort();
        refreshAfterChange = true;
    }
    saving.value = true;
    message.value = '';
    const source = selected.value;
    const payload = { action };
    if (action.endsWith('_media') || action === 'attach') payload.media_id = item.id;
    else if (item) payload.folder_id = item.id;
    if (['attach', 'move_media', 'move_folder', 'create_folder'].includes(action)) payload.parent_id = parent;
    if (label !== undefined) payload.name = label;
    if (action === 'delete_folder') payload.confirmed = true;
    const oldName = item?.name,
        oldParent = item?.parent_id;
    const index = assets.value.findIndex((a) => a.id === item?.id);
    const remove = (action === 'move_media' && parent !== selectedFolder.value) || action === 'attach';
    editor.value = null;
    if (action.startsWith('rename')) item.name = label;
    if (action === 'move_folder') item.parent_id = parent;
    if (remove && index >= 0) assets.value.splice(index, 1);
    try {
        await change(payload);
        if (action === 'create_folder') expanded.add(selected.value);
        if (action === 'delete_folder' && selected.value === item.id) {
            clearSelection();
            selected.value = item.parent_id ?? 'root';
            focusNode(selected.value);
        }
        if (action === 'move_folder') for (const node of ancestors(parent ?? 'root')) expanded.add(node.id);
        if (action === 'move_folder' || action === 'rename_folder')
            breadcrumb.value = ancestors(selected.value).slice(1);
        if (remove) selection.value.ids = selection.value.ids.filter((id) => id !== item.id);
        if (action === 'rename_media' && (filters.search || filters.sort === 'name')) refreshAfterChange = true;
        if (['create_folder', 'delete_folder', 'attach'].includes(action)) refreshAfterChange = true;
        message.value =
            action === 'delete_folder' ? 'Carpeta borrada. Se ha conservado su contenido.' : 'Cambio guardado.';
    } catch (failure) {
        if (action.startsWith('rename')) item.name = oldName;
        if (action === 'move_folder') item.parent_id = oldParent;
        if (remove && source === selected.value && !assets.value.some((a) => a.id === item.id))
            assets.value.splice(index, 0, item);
        message.value = failure.message;
    } finally {
        saving.value = false;
        if (refreshAfterChange) {
            refreshAfterChange = false;
            await refreshView(selected.value === source);
        }
    }

    await nextTick();
    if (editor.value || saving.value) return;
    if (
        !nodes.value.some((node) => node.id === focused.value) ||
        ['delete_folder', 'move_folder'].includes(action) ||
        selected.value !== source
    ) {
        focusNode(selected.value);
    } else if (opener.value?.isConnected) {
        const doc = opener.value.ownerDocument;
        if (!doc || doc.activeElement === doc.body || doc.activeElement === opener.value) opener.value.focus();
    } else if (item && index >= 0 && assets.value.some((a) => a.id === item.id)) {
        document.getElementById('action-' + item.id)?.focus();
    } else focusNode(selected.value);
}
function submit() {
    const { action, item } = editor.value;
    mutate({
        action,
        item,
        parent: action === 'create_folder' ? selectedFolder.value : target.value || null,
        label: action.startsWith('rename') || action === 'create_folder' ? name.value.trim() : undefined,
    });
}
const selection = ref({ ids: [], anchor: null });
const detail = ref(null),
    detailOpener = ref(null),
    batchDialog = ref(null),
    outcomes = ref([]);
const batchTitles = {
    move: 'Mover selección',
    unlink: 'Quitar de esta marca',
    delete: 'Borrar el archivo',
    compose: 'Usar en publicación',
};
function clearSelection() {
    selection.value = { ids: [], anchor: null };
    outcomes.value = [];
    message.value = '';
}
function filterChanged(key, value) {
    filters[key] = value;
    clearSelection();
    if (saving.value) {
        abort();
        cursor.value = null;
        refreshAfterChange = true;
    } else search();
}
function resetFilters() {
    for (const key of filterKeys) filters[key] = '';
    filterChanged('search', '');
}
function pick(item, event, toggle = false) {
    if (unclassified.value || saving.value) return;
    selection.value = selectResources(
        selection.value,
        assets.value.map((a) => a.id),
        item.id,
        toggle ? { ctrlKey: true, shiftKey: event.shiftKey } : event,
    );
}
function pickCard(item, event) {
    if (unclassified.value || saving.value || event.target.closest('button, a, input')) return;
    pick(item, event);
    focusFile(item.id);
}
function selectAll() {
    selection.value = { ids: assets.value.map((a) => a.id), anchor: assets.value[0]?.id };
}
function openDetail(item, event) {
    message.value = '';
    detailOpener.value = event.currentTarget;
    detail.value = item;
}
function studio() {
    const item = detail.value;
    if (saving.value || !item) return;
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
    const ids = assets.value.map((a) => a.id);
    const key = event.key;
    if (key === 'Enter' && event.target.closest('button, a')) return;
    if ((event.ctrlKey || event.metaKey) && key.toLowerCase() === 'a') selectAll();
    else if (key === 'Escape') clearSelection();
    else if (key === 'F2') openEditor('rename_media', item, { currentTarget: event.target });
    else if (key === 'Delete' || key === 'Backspace')
        prepareBatch(
            'unlink',
            { currentTarget: event.target },
            selection.value.ids.length ? selection.value.ids : [item.id],
        );
    else if (key.startsWith('Arrow')) {
        const grid = event.target.closest('ul');
        const columns =
            mode.value === 'grid' && grid ? getComputedStyle(grid).gridTemplateColumns.split(' ').length : 1;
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
    if (ids.length > 50) {
        message.value = 'Selecciona un máximo de 50 archivos por lote.';
        return;
    }
    batchDialog.value = { operation, ids: [...ids], opener: event.currentTarget, parent: '' };
    if (operation === 'compose') runBatch();
}
async function runBatch() {
    if (saving.value || !batchDialog.value) return;
    const { operation, ids, parent, opener: trigger } = batchDialog.value;
    const before = [...assets.value],
        source = selected.value,
        query = JSON.stringify(queryFilters.value);
    const names = new Map(before.map((a) => [a.id, a.name]));
    if (loading.value) refreshAfterChange = true;
    abort();
    saving.value = true;
    const removes =
        operation === 'unlink' ||
        operation === 'delete' ||
        (operation === 'move' && (parent || null) !== selectedFolder.value);
    if (removes) assets.value = before.filter((item) => !ids.includes(item.id));
    outcomes.value = [];
    batchDialog.value = null;
    let result;
    try {
        result = await studioRequest('POST', route('brands.resources.batch', props.brand.id), {
            operation,
            media_ids: ids,
            ...(operation === 'move' ? { parent_id: parent || null } : {}),
        });
    } catch (failure) {
        result = failure.data?.results ? failure.data : null;
        if (!result) message.value = failure.message;
    } finally {
        saving.value = false;
    }
    const here = source === selected.value && query === JSON.stringify(queryFilters.value);
    const successes = new Set((result?.results ?? []).filter((r) => r.status === 200).map((r) => r.id));
    if (here) {
        if (removes) assets.value = before.filter((item) => !successes.has(item.id));
        if (result) {
            outcomes.value = result.results.map((r) => ({ ...r, name: names.get(r.id) ?? r.id }));
            message.value = result.succeeded + ' completados · ' + result.failed + ' fallidos.';
            selection.value = { ids: ids.filter((id) => !successes.has(id)), anchor: null };
        }
    }
    if (result?.url) {
        router.visit(result.url);
        return;
    }
    if (refreshAfterChange || removes || !here) {
        refreshAfterChange = false;
        await refreshView(here);
    }
    await nextTick();
    if (!here) return;
    if (detail.value) {
        if (trigger?.isConnected && trigger.closest?.('dialog')?.open) trigger.focus();
        return;
    }
    if (selection.value.ids.length && removes) focusFile(selection.value.ids[0]);
    else if (trigger?.isConnected && !trigger.disabled) trigger.focus();
    else focusFile(selection.value.ids[0] ?? assets.value[0]?.id);
}
function scroll(event) {
    const el = event.currentTarget;
    if (el.scrollTop + el.clientHeight >= el.scrollHeight - 24 && !error.value && !saving.value) more();
}
function fileDragover(event) {
    if (event.dataTransfer?.types.includes('Files')) event.preventDefault();
}
function fileDrop(event) {
    if (!event.dataTransfer?.files.length || event.defaultPrevented) return;
    event.preventDefault();
    drop(event, selected.value);
}
onMounted(() => {
    nativeFileDrag.value = window.matchMedia?.('(pointer: fine)').matches ?? false;
    window.addEventListener('pointermove', trackFileDrag);
    window.addEventListener('pointerup', endFileDrag);
    window.addEventListener('pointercancel', cancelFileDrag);
    window.addEventListener('blur', cancelFileDrag);
    window.addEventListener('dragover', fileDragover);
    window.addEventListener('drop', fileDrop);
});
onBeforeUnmount(() => {
    window.removeEventListener('pointermove', trackFileDrag);
    window.removeEventListener('pointerup', endFileDrag);
    window.removeEventListener('pointercancel', cancelFileDrag);
    window.removeEventListener('blur', cancelFileDrag);
    window.removeEventListener('dragover', fileDragover);
    window.removeEventListener('drop', fileDrop);
    abort();
    rows.forEach(queue.cancel);
});
</script>
<template>
    <Head :title="'Recursos · ' + brand.name" />
    <AuthenticatedLayout>
        <template #header
            ><div class="min-w-0"
                ><p class="text-sm text-foreground-secondary">{{ brand.name }}</p
                ><h1 class="text-2xl font-bold text-foreground-strong">Recursos</h1></div
            ></template
        >
        <div
            class="grid min-w-0 gap-4 lg:grid-cols-[15rem_minmax(0,1fr)]"
            @dragover.prevent
            @drop.prevent.stop="drop($event, selected)"
        >
            <aside class="card min-w-0 self-start p-3">
                <h2 class="mb-2 font-semibold">Carpetas</h2>
                <ul ref="tree" role="tree" aria-label="Carpetas de Recursos" @keydown="keydown">
                    <FolderBranch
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
                        @over-node="(id) => (draggedOver = id)"
                        @drag-node="(event, item) => drag(event, item, true)"
                    />
                </ul>
                <div v-if="!unclassified" class="mt-3 flex flex-wrap gap-2 border-t border-control-border pt-3">
                    <button class="btn-secondary" @click="openEditor('create_folder', null, $event)"
                        >Nueva carpeta</button
                    >
                    <template v-if="selectedFolder"
                        ><button
                            v-for="action in ['rename_folder', 'move_folder', 'delete_folder']"
                            :key="action"
                            class="link text-sm"
                            @click="
                                openEditor(
                                    action,
                                    folders.find((f) => f.id === selected),
                                    $event,
                                )
                            "
                            >{{ titles[action] }}</button
                        ></template
                    >
                </div>
            </aside>
            <section class="min-w-0 space-y-3">
                <header class="flex flex-wrap items-end justify-between gap-2"
                    ><div class="min-w-0"
                        ><h2 class="break-words text-xl font-semibold">{{ folderName(selected) }}</h2
                        ><p v-if="selectedFolder" class="break-words text-xs text-foreground-muted">{{
                            breadcrumb.map((f) => f.name).join(' / ')
                        }}</p></div
                    >
                    <span v-if="quota" class="text-sm text-foreground-secondary"
                        >{{ formatBytes(quota.used) }} de {{ formatBytes(quota.limit) }} usados</span
                    >
                </header>
                <div
                    v-if="!unclassified"
                    class="flex flex-wrap items-center justify-between gap-3 rounded-xl border-2 border-dashed border-control-border bg-surface p-4 motion-safe:transition-colors"
                    @dragover.prevent="draggedOver = selected"
                    @dragleave="draggedOver = null"
                    :class="draggedOver === selected ? 'bg-accent-soft' : ''"
                >
                    <div class="min-w-0"
                        ><p class="font-semibold">Arrastra archivos aquí</p
                        ><p class="break-words text-sm text-foreground-secondary"
                            >Hasta 50 archivos en {{ folderName(selected) }}.</p
                        ></div
                    >
                    <button class="btn-primary" @click="input.click()">Subir archivos</button>
                    <input
                        ref="input"
                        type="file"
                        multiple
                        class="sr-only"
                        tabindex="-1"
                        aria-label="Seleccionar archivos"
                        @change="uploadInput"
                    />
                </div>
                <ul v-if="rows.length" aria-label="Subidas" class="card divide-y divide-control-border p-3">
                    <li v-for="(row, i) in rows" :key="i" class="flex flex-wrap items-center gap-2 py-2 text-sm"
                        ><span class="min-w-0 flex-1 break-all"
                            >{{ row.file.name }} · {{ folderName(row.destination) }}</span
                        ><span>{{ row.state }}</span>
                        <progress
                            v-if="row.state === 'subiendo'"
                            :aria-label="'Progreso de ' + row.file.name"
                            :value="row.progress"
                            max="100"
                            class="max-w-20"
                        />
                        <button
                            v-if="['pendiente', 'subiendo'].includes(row.state)"
                            class="link"
                            @click="queue.cancel(row)"
                            >Cancelar</button
                        >
                        <button v-if="['error', 'cancelado'].includes(row.state)" class="link" @click="queue.retry(row)"
                            >Reintentar</button
                        >
                        <span v-if="row.error" class="w-full break-words text-danger">{{
                            row.error
                        }}</span>
                    </li>
                </ul>
                <ResourceFilters
                    :filters="filters"
                    :active="hasFilters"
                    @change="filterChanged"
                    @reset="resetFilters"
                />
                <details v-if="!unclassified" class="text-sm"
                    ><summary class="cursor-pointer">Atajos de teclado y selección</summary>
                    <p class="mt-2"
                        >Clic para seleccionar, Mayús para un intervalo y Ctrl/Cmd para añadir o quitar. En pantalla
                        táctil, pulsa Seleccionar en cada tarjeta. Ctrl/Cmd+A selecciona los archivos cargados. Usa las
                        flechas para navegar y Ctrl/Cmd + flechas para mover el foco conservando la selección. Intro
                        activa el botón enfocado. F2 renombra, Supr o Retroceso (también Cmd+Retroceso) quita de esta
                        marca y Esc limpia la selección.</p
                    >
                </details>
                <div
                    v-if="selection.ids.length"
                    class="card flex flex-wrap items-center gap-2 p-3"
                    role="toolbar"
                    aria-label="Acciones de selección"
                >
                    <strong>{{ selection.ids.length }} seleccionados</strong>
                    <button
                        v-for="(label,op) in batchTitles"
                        :key="op"
                        class="btn-secondary"
                        :disabled="saving"
                        @click="prepareBatch(op,$event)"
                        >{{label}}</button
                    >
                    <button class="link" @click="clearSelection">Limpiar selección</button>
                </div>
                <div class="flex flex-wrap gap-2"
                    ><button
                        v-for="view in [
                            ['grid', 'Cuadrícula'],
                            ['list', 'Lista'],
                        ]"
                        :key="view[0]"
                        class="btn-secondary"
                        :aria-pressed="mode === view[0]"
                        @click="mode = view[0]"
                        >{{ view[1] }}</button
                    ><button
                        v-if="!unclassified && assets.length"
                        class="link text-sm"
                        :disabled="saving"
                        @click="selectAll"
                        >Seleccionar visibles</button
                    ></div
                >
                <div :role="detail ? undefined : 'status'" class="text-sm text-foreground-secondary"
                    >{{ statusText
                    }}<span v-if="selection.ids.length" class="sr-only">{{ selection.ids.length }} seleccionados.</span>
                    <ul v-if="outcomes.length" class="max-h-44 overflow-auto"
                        ><li v-for="row in outcomes" :key="row.id" class="break-words"
                            >{{row.name}} · {{row.reason || 'Completado'}}</li
                        ></ul
                    ></div
                >
                <div v-if="error">
                    <button class="link" @click="cursor ? more() : refresh(true)">Reintentar</button></div
                >
                <div v-else-if="!assets.length && !loading" class="card p-6 text-center"
                    ><h3 class="font-semibold">{{
                        hasFilters ? 'No hay coincidencias' : unclassified ? 'No hay archivos sin clasificar' : 'Esta carpeta está vacía'
                    }}</h3>
                    <button v-if="hasFilters" class="link mt-2" @click="resetFilters"
                        >Mostrar todos los archivos</button
                    >
                    <button v-else-if="!unclassified" class="link mt-2" @click="input.click()"
                        >Subir el primer archivo</button
                    ><button v-else class="link mt-2" @click="select('root')">Volver a la raíz</button>
                </div>
                <div class="max-h-[65vh] overflow-y-auto" @scroll.passive="scroll">
                    <ul
                        aria-label="Archivos"
                        :class="mode === 'grid' ? 'grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3' : 'space-y-1'"
                    >
                        <li
                            v-for="asset in assets"
                            :key="asset.id"
                            @keydown="!unclassified && fileKey($event,asset)"
                            @click="pickCard(asset, $event)"
                            :draggable="nativeFileDrag && !unclassified"
                            @pointerdown="startFileDrag($event, asset)"
                            @dragstart="nativeFileDrag && !unclassified ? drag($event, asset) : $event.preventDefault()"
                            @dragend="cancelFileDrag"
                            class="card min-w-0 select-none p-3"
                            :class="[mode === 'list' ? 'flex flex-wrap items-center gap-3' : '', selection.ids.includes(asset.id) ? 'ring-2 ring-accent bg-accent-soft' : '']"
                        >
                            <MediaThumbnail
                                :asset="asset"
                                resource
                                :class="mode === 'list' ? 'w-16 shrink-0' : 'mb-2'"
                            />
                            <div class="min-w-0 flex-1"
                                ><p
                                    class="break-all font-medium"
                                    :class="{ 'touch-none cursor-grab': !unclassified }"
                                    >{{ asset.name }}</p
                                ><p class="text-xs text-foreground-secondary"
                                    >{{
                                        { image: 'Imagen', video: 'Vídeo', audio: 'Audio', pdf: 'Documento PDF' }[
                                            asset.kind
                                        ]
                                    }}
                                    · {{ formatBytes(asset.size) }}</p
                                ></div
                            >
                            <div class="mt-2 flex flex-wrap gap-3 text-sm"
                                ><button
                                    v-if="!unclassified"
                                    :id="'select-'+asset.id"
                                    class="link"
                                    :aria-label="'Seleccionar '+asset.name"
                                    :aria-pressed="selection.ids.includes(asset.id)"
                                    data-select-resource
                                    @click="pick(asset,$event,true)"
                                    >Seleccionar</button
                                >
                                <button class="link" @click="openDetail(asset,$event)">Ver detalle</button>
                                <button
                                    v-if="unclassified"
                                    :id="'action-' + asset.id"
                                    class="link"
                                    :disabled="saving"
                                    @click="
                                        opener = $event.currentTarget;
                                        mutate({ action: 'attach', item: asset, parent: null });
                                    "
                                    >Añadir a esta marca</button
                                >
                                <template v-else
                                    ><button
                                        :id="'action-' + asset.id"
                                        class="link"
                                        type="button"
                                        @click="openEditor('move_media', asset, $event)"
                                        >Mover a…</button
                                    ><button
                                        class="link"
                                        type="button"
                                        @click="openEditor('rename_media', asset, $event)"
                                        >Renombrar</button
                                    ></template
                                >
                            </div>
                        </li>
                    </ul>
                    <button v-if="cursor" class="btn-secondary my-3" :disabled="loading" @click="more"
                        >Cargar más</button
                    >
                </div>
            </section>
        </div>
        <ResourceDetail
            v-if="detail"
            :key="detail.id"
            :asset="detail"
            :brand="brand.id"
            :linked="!unclassified"
            :opener="detailOpener"
            :size="formatBytes(detail.size)"
            :message="message"
            :busy="saving"
            @close="detail=null"
            @compose="prepareBatch('compose',{currentTarget:$event},[detail.id])"
            @studio="studio"
        />
        <BaseDialog
            :open="!!batchDialog && batchDialog.operation!=='compose'"
            :return-focus-to="batchDialog?.opener"
            aria-labelledby="batch-title"
            class="card w-full max-w-md p-5"
            @close="batchDialog=null"
        >
            <form v-if="batchDialog" class="space-y-4" @submit.prevent="runBatch">
                <h2 id="batch-title" class="text-lg font-bold">{{batchTitles[batchDialog.operation]}}</h2>
                <p>{{batchDialog.ids.length}} archivos seleccionados.</p>
                <label v-if="batchDialog.operation==='move'"
                    >Carpeta de destino<select v-model="batchDialog.parent" class="field w-full"
                        ><option value="">Raíz de la marca</option
                        ><option v-for="f in folders" :key="f.id" :value="f.id">{{path(f.id)}}</option></select
                    ></label
                >
                <p
                    v-else
                    >{{batchDialog.operation==='unlink'?'Se conservarán los originales y sus vínculos en otras marcas.':'Se eliminarán los originales que estén libres de uso. Esta acción es irreversible.'}}</p
                >
                <div class="flex flex-wrap justify-end gap-2"
                    ><button type="button" class="btn-secondary" data-dialog-initial-focus @click="batchDialog=null"
                        >Cancelar</button
                    ><button class="btn-primary">Confirmar</button></div
                >
            </form>
        </BaseDialog>
        <BaseDialog
            :open="!!editor"
            :return-focus-to="opener"
            aria-labelledby="resource-dialog-title"
            class="m-auto w-[calc(100vw_-_2rem)] max-w-md rounded-xl bg-surface p-5 text-foreground shadow-xl backdrop:bg-overlay-strong/50"
            @close="editor = null"
        >
            <form v-if="editor" class="space-y-4" @submit.prevent="submit"
                ><h2 id="resource-dialog-title" class="text-lg font-semibold">{{ titles[editor.action] }}</h2>
                <label v-if="editor.action.startsWith('move')" class="block"
                    >Carpeta de destino<select v-model="target" data-dialog-initial-focus class="field w-full"
                        ><option value="">Raíz</option
                        ><option v-for="f in targets" :key="f.id" :value="f.id">{{ path(f.id) }}</option></select
                    ></label
                >
                <p v-else-if="editor.action === 'delete_folder'"
                    >Los archivos y las subcarpetas pasarán a la carpeta superior.</p
                >
                <label v-else class="block"
                    >Nombre<input
                        v-model="name"
                        required
                        :maxlength="editor.action === 'rename_media' ? 200 : 150"
                        data-dialog-initial-focus
                        class="field w-full"
                /></label>
                <p v-if="editor.action === 'rename_media'" class="text-sm"
                    >El nombre cambia en todas las marcas y publicaciones que usan este archivo.</p
                >
                <div class="flex flex-wrap justify-end gap-2"
                    ><button type="button" class="btn-secondary" @click="editor = null">Cancelar</button
                    ><button class="btn-primary" type="submit" :disabled="saving">{{
                        editor.action === 'delete_folder' ? 'Confirmar borrado' : 'Guardar'
                    }}</button></div
                >
            </form>
        </BaseDialog>
    </AuthenticatedLayout>
</template>
