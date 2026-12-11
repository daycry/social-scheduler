<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import FolderBranch from './FolderBranch.vue';
import ResourceFilters from './ResourceFilters.vue';
import ResourceUploadRows from './ResourceUploadRows.vue';
import MediaThumbnail from '@/Components/MediaThumbnail.vue';
import { useResourceTree } from '@/Composables/useResourceTree';
import { useResourcePage } from '@/Composables/useResourcePage';
import { mediaMime } from '@/lib/http';
import { usePickerUploads } from '@/Composables/useResourceUploads';

const props = defineProps({
    brandId: String,
    scope: { type: String, default: 'picker' },
    selectedIds: { type: Array, default: () => [] },
    kind: String,
    filterAsset: Function,
    emptyMessage: String,
    disabled: Boolean,
    initialFocus: Boolean,
    readUrl: String,
});
const emit = defineEmits(['select', 'uploaded']);
const studio = computed(() => props.scope === 'studio');
const fixedKind = computed(() => props.kind || (props.filterAsset ? 'image' : null));
const kinds = computed(() => {
    if (fixedKind.value) return [fixedKind.value];
    return studio.value ? ['image', 'video', 'audio'] : ['image', 'video'];
});
const selected = ref('root');
const folders = ref([]);
const filters = reactive({});
const message = ref('');
const input = ref(null);
const { nodes, tree, expanded, focused, focusNode, keydown, toggle, folderName, path } = useResourceTree(
    folders,
    selected,
    select,
);
const uploaded = new Set();
const { assets, cursor, loading, error, refresh, more, abort, search } = useResourcePage(
    () => props.readUrl || route('brands.resources.index', props.brandId),
    () => ({
        scope: props.scope,
        ...filters,
        ...(fixedKind.value ? { kind: fixedKind.value } : {}),
        ...(selected.value === 'root' ? {} : { folder_id: selected.value }),
    }),
    {},
    (result) => {
        if (result.folders) folders.value = result.folders;
        for (const asset of assets.value) {
            if (uploaded.delete(asset.id)) emit('uploaded', asset);
        }
    },
);
const visibleAssets = computed(() =>
    assets.value.filter(
        (asset) => kinds.value.includes(asset.kind) && (!props.filterAsset || props.filterAsset(asset)),
    ),
);
function select(id) {
    focusNode(id);
    if (selected.value === id) return;
    selected.value = id;
    refresh();
}
function filterChanged(key, value) {
    if (value) filters[key] = value;
    else delete filters[key];
    if (key === 'search') search();
    else refresh();
}
function resetFilters() {
    for (const key of Object.keys(filters)) delete filters[key];
    refresh();
}
const { rows, queue, detach } = usePickerUploads(
    props.brandId,
    (asset) => uploaded.add(asset.id),
    () => refresh(true, uploaded),
);
const uploading = computed(() => rows.some(row => ['pendiente', 'subiendo', 'vinculando'].includes(row.state)));
defineExpose({ uploading });
async function upload(event) {
    const files = Array.from(event.target.files);
    event.target.value = '';
    message.value = '';
    try {
        if (files.some((file) => !kinds.value.includes(mediaMime(file).split('/')[0]))) {
            throw new Error('Elige archivos de un tipo admitido en este selector.');
        }
        await queue.add(files, selected.value === 'root' ? null : selected.value);
    } catch (failure) {
        message.value = failure.message;
    }
}
onMounted(refresh);
onBeforeUnmount(() => {
    abort();
    detach();
});
</script>
<template>
    <div class="min-w-0 space-y-3">
        <ResourceFilters
            :filters="{ ...filters, kind: fixedKind || filters.kind }"
            :active="!!Object.keys(filters).length"
            :kinds="kinds"
            :search-label="studio ? 'Buscar recursos' : 'Buscar archivos'"
            :shared="!!readUrl"
            :initial-focus="initialFocus"
            @change="filterChanged"
            @reset="resetFilters"
        />
        <ul v-if="!readUrl" ref="tree" role="tree" aria-label="Carpetas de Recursos" @keydown="keydown">
            <FolderBranch
                :nodes="nodes"
                :level="1"
                :expanded="expanded"
                :focused="focused"
                :selected="selected"
                @focus-node="focused = $event"
                @toggle="toggle"
                @select="select"
            />
        </ul>
        <div v-if="!readUrl">
            <button type="button" class="btn-secondary" @click="input.click()"
                >Subir a {{ folderName(selected) }}</button
            >
            <input
                ref="input"
                type="file"
                multiple
                tabindex="-1"
                class="sr-only"
                :aria-label="studio ? 'Subir recursos de marca' : 'Subir archivos a la carpeta'"
                :accept="kinds.map((kind) => kind + '/*').join(',')"
                @change="upload"
            />
            <ResourceUploadRows :rows="rows" :queue="queue" :folder-name="folderName" />
            <p v-if="message" role="alert">{{ message }}</p>
        </div>
        <p v-if="error" role="alert"
            >{{ error }} <button type="button" class="link" @click="cursor ? more() : refresh()">Reintentar</button></p
        >
        <p v-else-if="loading" role="status">Cargando archivos…</p>
        <p v-else-if="!visibleAssets.length" role="status">{{
            filters.search ? 'No hay archivos con ese nombre.' : emptyMessage || 'Esta carpeta está vacía.'
        }}</p>
        <ul
            aria-label="Archivos de la carpeta"
            v-if="visibleAssets.length"
            @scroll="
                (event) => {
                    const el = event.currentTarget;
                    if (el.scrollTop + el.clientHeight >= el.scrollHeight - 16) more();
                }
            "
            class="mt-3 grid max-h-72 grid-cols-2 gap-3 overflow-y-auto sm:grid-cols-3"
        >
            <li v-for="asset in visibleAssets" :key="asset.id" class="min-w-0">
                <button
                    type="button"
                    :aria-label="selectedIds.includes(asset.id) ? `${asset.name}, ya añadido` : `Añadir ${asset.name}`"
                    :disabled="disabled || selectedIds.includes(asset.id)"
                    class="w-full overflow-hidden rounded-lg border border-control-border text-left disabled:opacity-60"
                    @click="emit('select', asset)"
                >
                    <MediaThumbnail :asset="asset" resource class="w-full" />
                    <span class="block break-words p-2 text-sm">{{ asset.name }}</span>
                    <span
                        v-if="!readUrl && 'folder_id' in asset"
                        class="block px-2 pb-2 text-xs"
                        >{{ path(asset.folder_id ?? 'root') }}</span
                    >
                </button>
                <slot name="actions" :asset="asset" />
            </li>
        </ul>
        <button v-if="cursor" type="button" class="btn-secondary mt-3" :disabled="loading" @click="more"
            >Cargar más</button
        >
    </div>
</template>
